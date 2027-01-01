<?php

namespace App\Services\Tags;

use App\Models\Photo;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

final class ReviewTags
{
    public const array RELATIONS = ['photoTags.category', 'photoTags.object', 'photoTags.extraTags.extraTag'];

    public const array UPLOAD_RELATIONS = [...self::RELATIONS, 'photoTags.type'];

    /** Never issue a page approval for an empty or incomplete grid tile. */
    public static function pageRevision(Photo $photo, array $tags): ?string
    {
        if (! $photo->filename || ! self::hasCompleteTags($tags)) {
            return null;
        }

        return hash('sha256', json_encode([
            self::approvalRevision($photo, $tags), $photo->filename, $photo->five_hundred_square_filepath,
            $photo->country_id, $photo->state_id, $photo->created_at,
        ], JSON_THROW_ON_ERROR));
    }

    private static function hasCompleteTags(array $tags): bool
    {
        if (! $tags) {
            return false;
        }
        foreach ($tags as $tag) {
            $extras = $tag['extra_tags'] ?? [];
            if ($tag['quantity'] < 1 || (! isset($tag['object']) && (! $extras || $tag['category_litter_object_id']))) {
                return false;
            }
            foreach ($extras as $extra) {
                if (empty($extra['tag']['key'])) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function approvalRevision(Photo $photo, array $tags): string
    {
        return hash('sha256', json_encode([
            self::revision($photo, $tags), $photo->summary, $photo->xp,
        ], JSON_THROW_ON_ERROR));
    }

    // Include the tag contents because edits can share the same updated_at second.
    public static function revision(Photo $photo, array $tags): string
    {
        return hash('sha256', json_encode([
            $photo->id, $photo->user_id, $photo->team_id, $photo->updated_at,
            $photo->verified, $photo->is_public, $photo->team_approved_at, $tags,
        ], JSON_THROW_ON_ERROR));
    }

    /** Check publication under the same lock as the write, including for legacy clients. */
    public static function lockForAdmin(Request $request): Photo
    {
        // A queue revision refers to a pending photo. A page refresh alone cannot
        // distinguish a removed photo from one that just moved to another page.
        if ($request->has('revision')) {
            $photo = Photo::awaitingAdminReview()->lockForUpdate()->find($request->photoId);
            if (! $photo) {
                throw new HttpResponseException(response()->json([
                    'success' => false,
                    'code' => 'photo_left_queue',
                    'message' => 'This photo is no longer in the review queue.',
                ], 409));
            }
            self::checkRevision($request, $photo);

            return $photo;
        }

        $photo = Photo::lockForUpdate()->findOrFail($request->photoId);
        if (! $photo->is_public) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'This photo is unavailable for admin review.',
            ], 422));
        }

        return $photo;
    }

    /** Called with the photo locked. Older clients do not send a revision. */
    public static function checkRevision(Request $request, Photo $photo): void
    {
        if ($request->has('revision')) {
            $photo->load(self::RELATIONS);
            abort_if(
                $request->input('revision') !== self::revision($photo, self::forPhoto($photo)),
                409, 'This photo has changed. Review the latest tags before continuing.'
            );
            $photo->unsetRelation('photoTags');
        }
    }

    public static function forPhoto(Photo $photo, bool $upload = false): array
    {
        $newTags = [];

        foreach ($photo->photoTags->sortBy('id') as $photoTag) {
            $tag = [
                'id' => $photoTag->id,
                'category_litter_object_id' => $photoTag->category_litter_object_id,
                'litter_object_type_id' => $photoTag->litter_object_type_id,
                'quantity' => $photoTag->quantity,
                'picked_up' => $photoTag->picked_up,
            ];

            if ($photoTag->category) {
                $tag['category'] = [
                    'id' => $photoTag->category->id,
                    'key' => $photoTag->category->key,
                ];
            }

            if ($photoTag->object) {
                $tag['object'] = [
                    'id' => $photoTag->object->id,
                    'key' => $photoTag->object->key,
                ];
            }

            if ($upload) {
                // Preserve the v3 owner response for unresolved category/object pairs.
                if (! isset($tag['category'], $tag['object'])) {
                    unset($tag['category'], $tag['object']);
                    $tag['category_litter_object_id'] = null;
                }
                $tag['picked_up'] = $photoTag->picked_up === null ? null : (bool) $photoTag->picked_up;
                if ($photoTag->type) {
                    $tag['type'] = ['id' => $photoTag->type->id, 'key' => $photoTag->type->key];
                }
            }

            $extraTags = [];
            foreach ($photoTag->extraTags->sortBy('id') as $extra) {
                $extraTag = [
                    'type' => $extra->tag_type,
                    'quantity' => $extra->quantity,
                ];

                if ($extra->extraTag) {
                    $extraTag['tag'] = [
                        'id' => $extra->extraTag->id,
                        'key' => $extra->extraTag->key,
                    ];
                }

                $extraTags[] = $extraTag;
            }

            if (! empty($extraTags)) {
                $tag['extra_tags'] = $extraTags;
            }

            $newTags[] = $tag;
        }

        return $newTags;
    }
}
