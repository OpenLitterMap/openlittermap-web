<?php

namespace Tests\Feature\Admin;

use App\Actions\Tags\AddTagsToPhotoAction;
use App\Events\SchoolDataApproved;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Litter\Tags\BrandList;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\CategoryObject;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\LitterObjectType;
use App\Models\Litter\Tags\Materials;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Teams\TeamType;
use App\Models\Users\User;
use App\Services\Tags\ReviewTags;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReviewTagRoundTripTest extends TestCase
{
    use RefreshDatabase;

    public static function queues(): array
    {
        return ['admin' => [false], 'facilitator' => [true]];
    }

    #[DataProvider('queues')]
    public function test_api_editor_and_save_preserve_each_observation(bool $school): void
    {
        Event::fake([TagsVerifiedByAdmin::class, SchoolDataApproved::class]);
        $reviewer = User::factory()->create();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $reviewer->assignRole('admin');
        $team = Team::factory()->create([
            'leader' => $reviewer->id,
            'type_id' => TeamType::firstOrCreate(['team' => 'school'])->id,
        ]);
        $team->users()->attach($reviewer->id);
        $photo = Photo::factory()->create([
            'user_id' => User::factory()->create()->id, 'verified' => 1,
            'is_public' => ! $school, 'team_id' => $school ? $team->id : null,
            'datetime' => '2026-03-31 23:59:59',
        ]);
        $category = Category::firstOrCreate(['key' => 'smoking']);
        $object = LitterObject::firstOrCreate(['key' => 'cigarette_butt']);
        $category->litterObjects()->syncWithoutDetaching([$object->id]);
        $clo = CategoryObject::findOrFail($this->getCloId($category->id, $object->id));
        $type = LitterObjectType::firstOrCreate(['key' => 'test_type'], ['name' => 'Test type']);
        $clo->types()->syncWithoutDetaching([$type->id]);
        $brand = BrandList::firstOrCreate(['key' => 'review_brand']);
        $material = Materials::firstOrCreate(['key' => 'plastic']);
        $extras = [
            'brands' => [['id' => $brand->id, 'quantity' => 7]],
            'materials' => [$material->id],
            'custom_tags' => ['second tag'],
        ];
        app(AddTagsToPhotoAction::class)->run($photo->user_id, $photo->id, [
            ['category_litter_object_id' => $clo->id, 'litter_object_type_id' => $type->id, 'quantity' => 2, 'picked_up' => false] + $extras,
            ['brand_only' => true, 'brand' => ['id' => $brand->id], 'quantity' => 3, 'picked_up' => true],
            ['material_only' => true, 'material' => ['id' => $material->id], 'quantity' => 4, 'picked_up' => null],
            ['custom' => true, 'key' => 'custom only', 'quantity' => 5],
            ['custom' => true, 'key' => 'mixed', 'quantity' => 6] + $extras,
            ['material_only' => true, 'material' => ['id' => $material->id], 'quantity' => 2, 'brands' => $extras['brands']],
            ['brand_only' => true, 'brand' => ['id' => $brand->id, 'quantity' => 8], 'quantity' => 3],
        ], skipVerification: true);
        $photo->refresh();
        $url = $school ? "/api/teams/photos?team_id={$team->id}&status=pending&date_to=2026-03-31" : '/api/admin/photos';
        $school ? $this->actingAs($reviewer) : $this->actingAsAdmin($reviewer);
        $row = $this->getJson($url)->assertOk()->assertJsonCount(7, 'photos.data.0.new_tags')
            ->json('photos.data.0');

        $editor = $this->reopenInEditor($row);
        $payload = ['revision' => $row['revision'], 'tags' => $editor['tags']];
        if ($school) {
            $endpoint = "/api/teams/photos/{$photo->id}/tags";
            $this->patchJson($endpoint, ['tags' => [['brand_only' => true, 'quantity' => 1]]])->assertUnprocessable();
            $response = $this->patchJson($endpoint, $payload)->assertOk();
            $this->patchJson($endpoint, $payload)->assertConflict();
            Event::assertNotDispatched(TagsVerifiedByAdmin::class);
            $approval = ['photo_ids' => [$photo->id], 'team_id' => $team->id];
            $this->postJson('/api/teams/photos/approve', $approval + ['revision' => $row['revision']])->assertConflict();
            $this->postJson('/api/teams/photos/approve', $approval + ['revision' => $response->json('photo.revision')])
                ->assertOk()->assertJsonPath('approved_count', 1);
        } else {
            $this->postJson('/api/admin/contentsupdatedelete', $payload + ['photoId' => $photo->id])
                ->assertOk()->assertJsonPath('approved', true);
        }
        Event::assertDispatchedTimes(TagsVerifiedByAdmin::class, 1);
        $normalize = static function (array $tags): array {
            foreach ($tags as &$tag) {
                unset($tag['id']);
                sort($tag['extra_tags']);
            }

            return $tags;
        };
        $fresh = $photo->fresh();
        $this->assertSame($normalize($row['new_tags']), $normalize(ReviewTags::forPhoto($fresh)));
        // The summary query may return rows in index order. Match by observation.
        $summary = collect($fresh->summary['tags']);
        $this->assertCount(7, $summary);
        $this->assertFalse($summary->sole('object_id', $object->id)['picked_up']);
        $this->assertTrue($summary->sole(fn ($tag) => ($tag['brands'][$brand->id] ?? null) === 3)['picked_up']);
        $this->assertNull($summary->sole('quantity', 4)['picked_up']);
        $this->assertCount(5, $summary->whereStrict('picked_up', null));
        $this->assertSame($photo->xp, $fresh->xp);
        $this->assertSame($editor['xp'], $fresh->xp);
        $this->assertSame($photo->total_brands, $fresh->total_brands);
    }

    public function test_upload_edit_preserves_observations_details_pickup_and_typed_xp(): void
    {
        Event::fake([TagsVerifiedByAdmin::class]);
        $owner = User::factory()->create();
        $photo = Photo::factory()->create(['user_id' => $owner->id, 'verified' => 0, 'summary' => null]);
        $category = Category::firstOrCreate(['key' => 'food']);
        $cup = $this->getCloId($category->id, LitterObject::firstOrCreate(['key' => 'cup'])->id);
        $lid = $this->getCloId($category->id, LitterObject::firstOrCreate(['key' => 'lid'])->id);
        $brand = BrandList::firstOrCreate(['key' => 'example']);
        $material = Materials::firstOrCreate(['key' => 'plastic']);
        $tags = [
            ['category_litter_object_id' => $cup, 'quantity' => 2, 'picked_up' => true],
            ['category_litter_object_id' => $lid, 'quantity' => 1, 'picked_up' => null],
            ['brand_only' => true, 'brand' => ['id' => $brand->id], 'quantity' => 3, 'picked_up' => false,
                'materials' => [$material->id], 'custom_tags' => ['label']],
            ['material_only' => true, 'material' => ['id' => $material->id], 'quantity' => 4, 'picked_up' => null,
                'brands' => [['id' => $brand->id, 'quantity' => 7]], 'custom_tags' => ['fragment']],
            ['custom' => true, 'key' => 'first', 'quantity' => 2, 'picked_up' => null],
            ['custom' => true, 'key' => 'second', 'quantity' => 5, 'picked_up' => false],
        ];
        $dumping = Category::firstOrCreate(['key' => 'dumping']);
        $clo = CategoryObject::findOrFail($this->getCloId($dumping->id, LitterObject::firstOrCreate(['key' => 'dumping'])->id));
        $types = [];
        foreach (['small' => 2, 'medium' => 1, 'large' => 1] as $key => $quantity) {
            $type = LitterObjectType::firstOrCreate(['key' => $key], ['name' => ucfirst($key)]);
            $clo->types()->syncWithoutDetaching([$type->id]);
            $types[] = $type->only('id', 'key');
            $tags[] = ['category_litter_object_id' => $clo->id, 'litter_object_type_id' => $type->id,
                'quantity' => $quantity, 'picked_up' => false];
        }

        $this->actingAs($owner)->postJson('/api/v3/tags', ['photo_id' => $photo->id, 'tags' => $tags])->assertOk();
        $url = "/api/v3/user/photos?id={$photo->id}";
        $row = $this->getJson($url)->assertOk()->json('photos.0');
        $this->assertTrue($row['picked_up']);
        $observations = collect($row['new_tags']);
        $this->assertTrue($observations->sole('category_litter_object_id', $cup)['picked_up']);
        $this->assertNull($observations->sole('category_litter_object_id', $lid)['picked_up']);
        $this->assertCount(3, $observations->whereStrict('picked_up', null));
        $this->assertCount(5, $observations->whereStrict('picked_up', false));
        $editor = $this->reopenInEditor($row, $types);
        $this->assertSame(13 + 18 + 33 + 7 + 95, $editor['xp']);
        $this->assertSame($row['xp'], $editor['xp']);
        $this->putJson('/api/v3/tags', ['photo_id' => $photo->id, 'tags' => $editor['tags']])->assertOk();
        $saved = $this->getJson($url)->assertOk()->json('photos.0');
        $this->assertTrue($saved['picked_up']);
        $this->assertSame($row['xp'], $saved['xp']);
        $this->assertSame($row['summary'], $saved['summary']);
        $this->assertSame($editor, $this->reopenInEditor($saved, $types));
    }

    private function reopenInEditor(array $photo, array $types = []): array
    {
        $process = new Process(['node', '--input-type=module', '-e', <<<'JS'
            import { readFileSync } from 'node:fs';
            import { hydrateReviewTags, buildReviewPayload } from './resources/js/composables/tagging/tagSerializer.js';
            import { calculateTotalXp, getHeaderBreakdown } from './resources/js/composables/tagging/xpCalculator.js';
            const { photo, types } = JSON.parse(readFileSync(0, 'utf8'));
            const tags = hydrateReviewTags(photo, { types });
            const headerXp = getHeaderBreakdown(tags).reduce((sum, line) => sum + line.xp, 0);
            process.stdout.write(JSON.stringify({tags: buildReviewPayload(tags), xp: calculateTotalXp(tags), headerXp}));
            JS], base_path());
        $process->setInput(json_encode(compact('photo', 'types'), JSON_THROW_ON_ERROR))->mustRun();

        $editor = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($editor['xp'], $editor['headerXp']);

        return $editor;
    }
}
