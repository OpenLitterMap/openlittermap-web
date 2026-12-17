<?php

namespace App\Actions\Tags;

use App\Enums\VerificationStatus;
use App\Enums\XpScore;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Litter\Tags\BrandList;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\CategoryObject;
use App\Models\Litter\Tags\CustomTagNew;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\Materials;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Models\Users\User;
use App\Services\Metrics\MetricsService;
use App\Services\Tags\ResolveLitterObject;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AddTagsToPhotoAction
{
    public function __construct() {}

    /**
     * Add tags to a photo, generate summary, calculate XP, and handle verification.
     *
     * After this runs:
     * - photo_tags + extra_tags rows exist
     * - photo.summary JSON is populated
     * - photo.xp is set
     * - If trusted user → TagsVerifiedByAdmin fires → MetricsService processes everything
     *
     * @throws \Exception
     */
    public function run(int $userId, int $photoId, array $tags, bool $skipVerification = false): array
    {
        return DB::transaction(function () use ($userId, $photoId, $tags, $skipVerification) {
            $photoTags = $this->addTagsToPhoto($userId, $photoId, $tags);

            // Generate summary JSON + XP — MetricsService reads from these
            $photo = Photo::find($photoId);
            $photo->generateSummary();
            $photo->refresh();

            // Handle verification + dispatch TagsVerifiedByAdmin if trusted.
            // Admin controllers pass skipVerification=true because they handle
            // verification and metrics themselves (atomic approve + event/processPhoto).
            if (! $skipVerification) {
                $this->updateVerification($userId, $photo);
            }

            return $photoTags;
        });
    }

    /**
     * Create PhotoTag records with extra tags (materials, brands, custom tags).
     *
     * - Accept a CLO ID, object/category fields, or standalone extras.
     * - Example: { category_litter_object_id: 111, quantity: 2 }.
     *
     * @throws \Exception
     */
    protected function addTagsToPhoto(int $userId, int $photoId, array $tags): array
    {
        $photoTags = [];

        foreach ($tags as $tag) {
            // Detect payload format
            if (isset($tag['category_litter_object_id'])) {
                $photoTags[] = $this->createPhotoTagFromClo($userId, $photoId, $tag);
            } elseif ($this->isExtraTagOnly($tag)) {
                $photoTags[] = $this->createExtraTagOnly($userId, $photoId, $tag);
            } else {
                $photoTags[] = $this->createPhotoTagFromObject($userId, $photoId, $tag);
            }
        }

        return $photoTags;
    }

    /**
     * Check if this tag payload contains only extra tags (no object).
     */
    protected function isExtraTagOnly(array $tag): bool
    {
        return (! empty($tag['brand_only']) && isset($tag['brand']))
            || (! empty($tag['material_only']) && isset($tag['material']))
            || (! empty($tag['custom']) && isset($tag['key']));
    }

    /**
     * Create a PhotoTag with no object — only extra tags (brand, material, or custom tag).
     */
    protected function createExtraTagOnly(int $userId, int $photoId, array $tag): PhotoTag
    {
        $quantity = max(1, (int) ($tag['quantity'] ?? 1));
        $pickedUp = $tag['picked_up'] ?? null;

        $photoTag = PhotoTag::create([
            'photo_id' => $photoId,
            'quantity' => $quantity,
            'picked_up' => $pickedUp,
        ]);

        if (! empty($tag['brand_only']) && isset($tag['brand'])) {
            $brandModel = BrandList::find($tag['brand']['id']);
            if (! $brandModel) {
                throw new \Exception("Brand {$tag['brand']['key']} not found.");
            }
            $brandQuantity = $tag['brand']['quantity'] ?? $quantity;
            if (! is_numeric($brandQuantity) || (int) $brandQuantity < 1) {
                throw ValidationException::withMessages(['tags' => 'Invalid brand quantity.']);
            }
            $photoTag->attachExtraTags([['id' => $brandModel->id, 'quantity' => (int) $brandQuantity]], 'brand');
        } elseif (! empty($tag['material_only']) && isset($tag['material'])) {
            $materialModel = Materials::find($tag['material']['id']);
            if (! $materialModel) {
                throw new \Exception("Material with ID {$tag['material']['id']} not found.");
            }
            $photoTag->attachExtraTags([['id' => $materialModel->id]], 'material');
        } elseif (! empty($tag['custom']) && isset($tag['key'])) {
            $this->attachCustomTags($userId, $photoTag, [$tag['key']]);
        }

        // Attach additional extras on custom/brand/material-only tags
        if (! empty($tag['brands'])) {
            $this->attachBrands($photoTag, $tag['brands']);
        }
        if (! empty($tag['materials'])) {
            $this->attachMaterials($photoTag, $tag['materials']);
        }
        if (! empty($tag['custom_tags'])) {
            $this->attachCustomTags($userId, $photoTag, $tag['custom_tags']);
        }

        return $photoTag;
    }

    /**
     * - Create a PhotoTag from category_litter_object_id and attach its extras.
     * - Follow a retired object's replacement before saving.
     * - Example: { category_litter_object_id: 111, quantity: 2 }.
     *
     * @throws \Exception
     */
    protected function createPhotoTagFromClo(int $userId, int $photoId, array $tag): PhotoTag
    {
        [$clo, $typeId] = app(ResolveLitterObject::class)->fromClo(
            (int) $tag['category_litter_object_id'],
            isset($tag['litter_object_type_id']) ? (int) $tag['litter_object_type_id'] : null
        );
        $cloId = $clo->id;
        $quantity = max(1, (int) ($tag['quantity'] ?? 1));
        $pickedUp = $tag['picked_up'] ?? null;

        // Create the PhotoTag
        $photoTag = PhotoTag::create([
            'photo_id' => $photoId,
            'category_litter_object_id' => $cloId,
            'category_id' => $clo->category_id,
            'litter_object_id' => $clo->litter_object_id,
            'litter_object_type_id' => $typeId,
            'quantity' => $quantity,
            'picked_up' => $pickedUp,
        ]);

        // Attach materials
        $this->attachMaterials($photoTag, $tag['materials'] ?? []);

        // Attach brands
        $this->attachBrands($photoTag, $tag['brands'] ?? []);

        // Attach custom tags
        $this->attachCustomTags($userId, $photoTag, $tag['custom_tags'] ?? []);

        return $photoTag;
    }

    /**
     * - Web editors can send object and category separately instead of category_litter_object_id.
     * - Example: { object: "plasticBags", category_id: 8, quantity: 2 }.
     * - Resolve retired objects before creating the observation.
     *
     * @throws \Exception
     */
    protected function createPhotoTagFromObject(int $userId, int $photoId, array $tag): PhotoTag
    {
        [$category, $object, $quantity, $pickedUp] = $this->resolveTag($tag);

        if (! $object) {
            throw ValidationException::withMessages(['tags' => 'Unknown litter object.']);
        }
        if ($object->retired_at !== null) {
            [$clo, $typeId] = app(ResolveLitterObject::class)->resolve(
                $object, $category?->id,
                isset($tag['litter_object_type_id']) ? (int) $tag['litter_object_type_id'] : null
            );
            $tag['category_litter_object_id'] = $clo->id;
            $tag['litter_object_type_id'] = $typeId;

            return $this->createPhotoTagFromClo($userId, $photoId, $tag);
        }
        if (! $category) {
            throw ValidationException::withMessages(['tags' => 'Category does not contain object.']);
        }

        // Resolve CLO from category + object
        $clo = null;
        if ($category && $object) {
            $clo = CategoryObject::where('category_id', $category->id)
                ->where('litter_object_id', $object->id)
                ->first();

            if (! $clo) {
                throw ValidationException::withMessages([
                    'tags' => [[
                        'msg' => 'Category does not contain object',
                        'category' => $category->key,
                        'object' => $object->key,
                    ]],
                ]);
            }
        }

        $photoTag = PhotoTag::create([
            'photo_id' => $photoId,
            'category_litter_object_id' => $clo?->id,
            'category_id' => $clo?->category_id,
            'litter_object_id' => $clo?->litter_object_id,
            'quantity' => $quantity,
            'picked_up' => $pickedUp,
        ]);

        // TODO: Re-enable CheckLocationTypeAward when badge system is ready
        // if ($object?->key === 'bags_litter' && $pickedUp) {
        //     $this->checkLocationTypeAward->checkLandUseAward($userId, $photoTag);
        // }

        // Custom tag as primary (legacy format: { custom: true, key: "..." })
        if (isset($tag['custom']) && $tag['custom'] && isset($tag['key'])) {
            $customTagModel = CustomTagNew::firstOrCreate(['key' => $tag['key']]);

            if ($customTagModel->wasRecentlyCreated) {
                $customTagModel->created_by = $userId;
                $customTagModel->save();
            }

            $photoTag->attachExtraTags([['id' => $customTagModel->id]], 'custom_tag');
        }

        // Materials as extra tags
        if (! empty($tag['materials'])) {
            $materialExtras = collect($tag['materials'])->map(fn($m) => [
                'id' => is_array($m) ? $m['id'] : $m,
            ])->all();

            $photoTag->attachExtraTags($materialExtras, 'material');
        }

        // Custom tags as extra tags
        if (! empty($tag['custom_tags'])) {
            $this->attachCustomTags($userId, $photoTag, $tag['custom_tags']);
        }

        // Brands as extra tags
        if (! empty($tag['brands'])) {
            $brandExtras = collect($tag['brands'])->map(fn($b) => [
                'id' => $b['id'],
                'quantity' => $b['quantity'] ?? 1,
            ])->all();

            $photoTag->attachExtraTags($brandExtras, 'brand');
        }

        return $photoTag;
    }

    /**
     * Attach material extras to a PhotoTag.
     */
    protected function attachMaterials(PhotoTag $photoTag, array $materialIds): void
    {
        if (empty($materialIds)) {
            return;
        }

        $extras = [];
        foreach ($materialIds as $materialId) {
            $id = is_array($materialId) ? $materialId['id'] : $materialId;

            if (! Materials::where('id', $id)->exists()) {
                throw new \Exception("Material with ID {$id} not found.");
            }

            $extras[] = ['id' => $id];
        }

        $photoTag->attachExtraTags($extras, 'material');
    }

    /**
     * Attach brand extras to a PhotoTag.
     */
    protected function attachBrands(PhotoTag $photoTag, array $brands): void
    {
        if (empty($brands)) {
            return;
        }

        $extras = [];
        foreach ($brands as $brandData) {
            $id = is_array($brandData) ? $brandData['id'] : $brandData;
            $qty = is_array($brandData) ? ($brandData['quantity'] ?? 1) : 1;

            if (! BrandList::where('id', $id)->exists()) {
                throw new \Exception("Brand with ID {$id} not found.");
            }

            $extras[] = ['id' => $id, 'quantity' => $qty];
        }

        $photoTag->attachExtraTags($extras, 'brand');
    }

    /**
     * Attach custom tag extras to a PhotoTag.
     */
    protected function attachCustomTags(int $userId, PhotoTag $photoTag, array $customTags): void
    {
        if (empty($customTags)) {
            return;
        }

        $extras = [];
        foreach ($customTags as $customTagData) {
            $customTagKey = is_array($customTagData)
                ? ($customTagData['key'] ?? '')
                : $customTagData;

            // Sanitize and accept — strip HTML, trim, cap to the key column length
            // (custom_tags_new.key is varchar(255)). Punctuation like & . ' / is
            // legitimate in brand/product names, so there is no allowlist and no throw.
            $cleanTag = mb_substr(trim(strip_tags($customTagKey)), 0, 255);

            // Skip empties instead of throwing — one cosmetically-bad custom tag
            // must never abort the whole POST or roll back the user's valid tags.
            if ($cleanTag === '') {
                continue;
            }

            $customTagModel = CustomTagNew::firstOrCreate(['key' => $cleanTag]);

            if ($customTagModel->wasRecentlyCreated) {
                $customTagModel->created_by = $userId;
                $customTagModel->save();
            }

            $extras[] = ['id' => $customTagModel->id];
        }

        $photoTag->attachExtraTags($extras, 'custom_tag');
    }


    /**
     * Resolve category and object from tag input (legacy format).
     * Accepts either { id: int } or string key for both.
     * - Preserve an explicit category.
     * - Otherwise prefer an existing other CLO, then a sole category; reject ambiguity.
     */
    protected function resolveTag(array $tag): array
    {
        $category = null;
        $object = null;

        if (isset($tag['category_id'])) {
            $category = Category::find($tag['category_id']);
        } elseif (isset($tag['category'])) {
            $category = is_array($tag['category']) && isset($tag['category']['id'])
                ? Category::find($tag['category']['id'])
                : Category::where('key', $tag['category'])->first();
        }

        if (isset($tag['object'])) {
            $object = is_array($tag['object']) && isset($tag['object']['id'])
                ? LitterObject::find($tag['object']['id'])
                : LitterObject::where('key', $tag['object'])->first();

            if ($object && $object->retired_at === null && ! $category
                && ! isset($tag['category_id']) && ! isset($tag['category'])) {
                [$clo] = app(ResolveLitterObject::class)->resolve($object, null);
                $category = $clo->category;
            }
        }

        if ((isset($tag['category_id']) || isset($tag['category'])) && ! $category) {
            throw ValidationException::withMessages(['tags' => 'Unknown category.']);
        }

        return [
            $category,
            $object,
            max(1, (int) ($tag['quantity'] ?? 1)),
            $tag['picked_up'] ?? null,
        ];
    }

    /**
     * Calculate XP from PhotoTag records using XpScore enum multipliers.
     *
     * Upload=5, Object=1 (special objects override), Brand=3, Material=2, CustomTag=1.
     * Materials and custom tags use the parent tag's quantity (set membership).
     * Brands use their own independent quantity.
     */
    protected function calculateXp(array $photoTags): int
    {
        $xp = 0; // Tag XP only — upload XP is awarded separately by UploadPhotoController

        foreach ($photoTags as $photoTag) {
            // Object XP — only if there's an actual object
            $objectKey = $photoTag->object?->key;
            if ($objectKey) {
                $typeKey = $photoTag->type?->key;
                $objectXp = XpScore::getObjectXp($objectKey, $typeKey);
                $xp += $photoTag->quantity * $objectXp;
            }

            // Reload extra tags if not already loaded
            if (! $photoTag->relationLoaded('extraTags')) {
                $photoTag->load('extraTags');
            }

            foreach ($photoTag->extraTags as $extraTag) {
                $xp += match ($extraTag->tag_type) {
                    'brand'      => $extraTag->quantity * XpScore::Brand->xp(),
                    'material'   => $photoTag->quantity * XpScore::Material->xp(),
                    'custom_tag' => $photoTag->quantity * XpScore::CustomTag->xp(),
                    default      => $extraTag->quantity,
                };
            }
        }

        return $xp;
    }

    protected function updateVerification(int $userId, Photo $photo): void
    {
        // School review belongs to the photo's team, regardless of who tagged it.
        if ($photo->team_id && $photo->team?->isSchool()) {
            if ($photo->team_approved_at === null) {
                $photo->is_public = false;
                $photo->verification = 0.1;
                $photo->verified = VerificationStatus::VERIFIED;
            } else {
                // Replacing tags preserves the teacher's decision and awards no new credit.
                $photo->verified = VerificationStatus::ADMIN_APPROVED;
            }
            $photo->save();

            if ($photo->team_approved_at && $photo->is_public && $photo->processed_at) {
                app(MetricsService::class)->processPhoto($photo);
            }

            return;
        }

        if (User::findOrFail($userId)->verification_required) {
            $photo->verification = 0.1;
        } else {
            $photo->verification = 1;
            $photo->verified = VerificationStatus::ADMIN_APPROVED;
        }
        $photo->save();

        // Community contributions count towards the leaderboard even while awaiting review.
        event(new TagsVerifiedByAdmin(
            $photo->id,
            $photo->user_id,
            $photo->country_id,
            $photo->state_id,
            $photo->city_id,
            $photo->team_id,
            rewardEligible: true,
        ));
    }
}
