<?php

namespace Tests\Feature\Admin;

use App\Enums\VerificationStatus;
use App\Jobs\RunTagMigration;
use App\Models\Litter\Tags\BrandList;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\CategoryObject;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\LitterObjectType;
use App\Models\Litter\Tags\Materials;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Models\TagMigrationRun;
use App\Models\Users\User;
use App\Services\Metrics\MetricsService;
use App\Services\Redis\RedisKeys;
use App\Services\Tags\GeneratePhotoSummaryService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\ProvisioningPlan;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminTagsTest extends TestCase
{
    private const URL = '/api/admin/tags';
    private User $admin;
    private Category $category;
    private LitterObject $old;
    private LitterObject $new;
    private PhotoTag $tag;
    private string $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->environment = $this->app['env'];
        Queue::fake();
        Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create()->assignRole('superadmin');
        $this->actingAsAdmin($this->admin);
        $this->category = Category::factory()->create(['key' => 'softdrinks']);
        $this->old = LitterObject::factory()->create(['key' => 'water_bottle']);
        $this->new = LitterObject::factory()->create(['key' => 'bottle']);
        $link = CategoryObject::create(['category_id' => $this->category->id, 'litter_object_id' => $this->new->id]);
        $link->types()->attach(LitterObjectType::factory()->create(['key' => 'water'])->id);
        $this->tag = $this->observation($this->old, $this->category);
    }

    protected function tearDown(): void
    {
        $this->app['env'] = $this->environment;
        parent::tearDown();
    }

    private function observation(LitterObject $object, Category $category, bool $public = false): PhotoTag
    {
        return PhotoTag::create([
            'photo_id' => Photo::factory()->create(['is_public' => $public, 'verified' => VerificationStatus::ADMIN_APPROVED])->id,
            'category_id' => $category->id, 'litter_object_id' => $object->id, 'quantity' => 3,
        ]);
    }

    private function preview(): string
    {
        $this->app['env'] = 'local';

        return $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('passed', true)->json('preview');
    }

    #[TestWith(['admin'])]
    #[TestWith(['helper'])]
    public function test_superadmin_only(string $role): void
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $this->actingAsAdmin(User::factory()->create()->assignRole($role));
        $this->get('/admin/tags')->assertRedirect('/');
        $this->getJson(self::URL)->assertForbidden();
        $this->getJson(self::URL.'/samples')->assertForbidden();
        $this->postJson(self::URL.'/preview')->assertForbidden();
        $this->postJson(self::URL.'/migrations')->assertForbidden();
    }

    public function test_catalogue_and_held_rows_show_full_impact_and_only_public_samples(): void
    {
        $marine = Category::factory()->create(['key' => 'marine']);
        $this->observation($this->new, $marine, true);
        $this->observation($this->new, $this->category);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('apply_enabled', false)
            ->assertJsonPath('catalogue.0.types.0', 'water')->assertJsonPath('catalogue.0.records', 1)
            ->assertJsonFragment(['status' => 'ready'])->assertJsonFragment(['status' => 'keep_key']);
        $this->postJson(self::URL.'/preview', ['source_id' => $this->new->id])
            ->assertOk()->assertJsonCount(1, 'samples')->assertJsonPath('row.records', 2)
            ->assertJsonPath('row.broken', 1)->assertJsonPath('preview', null);
        $this->postJson(self::URL.'/migrations', ['old' => 'bottle', 'new' => 'water_bottle'])->assertUnprocessable();
    }

    #[TestWith(['bagsLitter', 'xp_review'])]
    #[TestWith(['icedTea_can', 'taxonomy_review'])]
    #[TestWith(['iceTea_bottle', 'taxonomy_review'])]
    #[TestWith(['gloves', 'needs_category_move'])]
    #[TestWith(['glass_jar', 'disputed'])]
    #[TestWith(['other_example', 'review'])]
    public function test_no_apply_for_held_keys(string $key, string $status): void
    {
        $this->app['env'] = 'local';
        $this->old->update(['key' => $key]);
        $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id, 'new' => 'bottle'])
            ->assertOk()->assertJsonPath('row.status', $status)->assertJsonPath('preview', null);
    }

    public function test_bags_of_litter_recommends_civic_but_remains_on_xp_hold(): void
    {
        $this->app['env'] = 'local';
        $this->category->update(['key' => 'other']);
        $this->old->update(['key' => 'bagsLitter']);
        $this->new->update(['key' => 'bags_litter']);
        $civic = Category::factory()->create(['key' => 'civic']);
        CategoryObject::create(['category_id' => $civic->id, 'litter_object_id' => $this->new->id]);
        $request = ['source_id' => $this->old->id];
        $this->postJson(self::URL.'/preview', $request)->assertOk()
            ->assertJsonPath('row.source_category', 'other')->assertJsonPath('row.destination_category', 'civic')
            ->assertJsonPath('row.new', 'bags_litter')->assertJsonPath('row.status', 'xp_review')
            ->assertJsonPath('row.move_locked', true)->assertJsonPath('row.xp_delta', 9)
            ->assertJsonPath('passed', false)->assertJsonPath('preview', null);
        $this->postJson(self::URL.'/preview', $request + [
            'move' => ['category' => 'civic', 'object' => 'other'],
        ])->assertUnprocessable();
        $this->assertSame($this->category->id, $this->tag->fresh()->category_id);
        Queue::assertNothingPushed();
    }

    public function test_one_missing_destination_blocks_a_shared_source(): void
    {
        $this->old->update(['key' => 'brokenglass']);
        $this->new->update(['key' => 'broken_glass']);
        $this->observation($this->old, Category::factory()->create(['key' => 'alcohol']));
        $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])->assertOk()
            ->assertJsonPath('row.status', 'destination_missing')->assertJsonPath('passed', false)
            ->assertJsonCount(2, 'row.categories')->assertJsonPath('row.records', 2);
    }

    public function test_one_apply_preserves_other_and_marine_balloons(): void
    {
        $this->app['env'] = 'local';
        $this->category->update(['key' => 'other']);
        $this->old->update(['key' => 'balloons']);
        $this->new->update(['key' => 'balloon']);
        $otherLink = CategoryObject::sole();
        $marine = Category::factory()->create(['key' => 'marine']);
        $marineTag = $this->observation($this->old, $marine);

        $token = $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('row.status', 'ready')->assertJsonPath('passed', true)
            ->assertJsonPath('row.prepare_links', ['marine'])->assertJsonPath('row.records', 2)->json('preview');
        $this->assertDatabaseCount('category_litter_object', 1);
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])->assertAccepted()->json('id');
        app()->call([new RunTagMigration($id), 'handle']);

        $this->getJson(self::URL.'/migrations/'.$id)->assertOk()->assertJsonPath('state', 'succeeded');
        $this->assertDatabaseCount('category_litter_object', 2);
        $marineLink = CategoryObject::where('category_id', $marine->id)->sole();
        $this->assertEqualsCanonicalizing(['plastic', 'latex'], $marineLink->materials->pluck('key')->all());
        foreach ([[$this->tag, $otherLink], [$marineTag, $marineLink]] as [$tag, $link]) {
            $this->assertDatabaseHas('photo_tags', [
                'id' => $tag->id, 'category_id' => $tag->category_id, 'quantity' => 3,
                'litter_object_id' => $this->new->id, 'category_litter_object_id' => $link->id,
            ]);
        }
    }

    #[TestWith(['crisp_small', 'small', false])]
    #[TestWith(['crisp_small', 'small', true])]
    #[TestWith(['crisp_large', 'large', true])]
    public function test_crisp_packet_size_is_preserved_on_apply(string $source, string $size, bool $typeExists): void
    {
        $this->app['env'] = 'local';
        $this->category->update(['key' => 'food']);
        $this->old->update(['key' => $source]);
        $this->new->update(['key' => 'crisp_packet']);
        $foodLink = CategoryObject::sole();
        $otherSize = LitterObjectType::factory()->create(['key' => $size === 'small' ? 'large' : 'small']);
        $foodLink->types()->sync([$otherSize->id]);
        $otherLink = CategoryObject::create([
            'category_id' => Category::factory()->create(['key' => 'coffee'])->id, 'litter_object_id' => $this->new->id,
        ]);
        if ($typeExists) {
            LitterObjectType::factory()->create(['key' => $size]);
        }
        $original = $this->observation($this->new, $this->category);
        $original->update(['category_litter_object_id' => $foodLink->id]);
        $token = $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('passed', true)->assertJsonPath('row.status', 'ready')
            ->assertJsonPath('row.new', 'crisp_packet')->assertJsonPath('row.type', $size)
            ->assertJsonPath('row.xp_delta', 0)
            ->assertJsonPath('row.prepare_type', true)->assertJsonPath('row.records', 1)->json('preview');
        $this->assertSame($typeExists, LitterObjectType::where('key', $size)->exists());
        $this->assertFalse($foodLink->types()->where('key', $size)->exists());
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])->assertAccepted()->json('id');
        app()->call([new RunTagMigration($id), 'handle']);
        $this->getJson(self::URL.'/migrations/'.$id)->assertJsonPath('state', 'succeeded');
        $type = LitterObjectType::where('key', $size)->sole();
        $this->assertEqualsCanonicalizing(['small', 'large'], $foodLink->types->pluck('key')->all());
        $this->assertFalse($otherLink->types->contains($type));
        $this->assertSame($type->id, $this->old->fresh()->merged_into_type_id);
        $this->assertDatabaseHas('photo_tags', [
            'id' => $this->tag->id, 'quantity' => 3, 'category_id' => $this->category->id,
            'category_litter_object_id' => $foodLink->id, 'litter_object_id' => $this->new->id,
            'litter_object_type_id' => $type->id,
        ]);
        $this->assertNull($original->fresh()->litter_object_type_id);
    }

    public function test_unapproved_type_cannot_be_created_from_the_command(): void
    {
        $this->artisan('olm:migrate-tag', [
            'old' => 'water_bottle', 'new' => 'bottle', '--type' => 'crisp', '--prepare-type' => true, '--apply' => true,
        ])->expectsOutputToContain('Type preparation is not approved')->assertFailed();
        $this->assertDatabaseMissing('litter_object_types', ['key' => 'crisp']);
        $this->assertNull($this->old->fresh()->retired_at);
    }

    public function test_one_apply_prepares_straw_links_and_preserves_both_categories_on_the_same_photo(): void
    {
        $this->app['env'] = 'local';
        $this->old->update(['key' => 'straws']);
        $this->new->update(['key' => 'straw']);
        $marine = Category::factory()->create(['key' => 'marine']);
        $alcohol = Category::factory()->create(['key' => 'alcohol']);
        $marineTag = PhotoTag::create([
            'photo_id' => $this->tag->photo_id, 'category_id' => $marine->id,
            'litter_object_id' => $this->old->id, 'quantity' => 2, 'picked_up' => true,
        ]);
        $softdrinksLink = CategoryObject::sole();
        $token = $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('row.status', 'ready')->assertJsonPath('passed', true)
            ->assertJsonPath('row.prepare_links', ['marine', 'alcohol'])
            ->assertJsonPath('row.records', 2)->assertJsonPath('photos', 1)->json('preview');
        Queue::assertNothingPushed();
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])->assertAccepted()->json('id');
        Queue::assertPushed(RunTagMigration::class, 1);
        $this->assertDatabaseCount('category_litter_object', 1);
        $this->assertNull($this->old->fresh()->retired_at);

        app()->call([new RunTagMigration($id), 'handle']);
        $this->getJson(self::URL.'/migrations/'.$id)->assertJsonPath('state', 'succeeded')
            ->assertJsonPath('result.items', 5)->assertJsonPath('result.photos', 1)->assertJsonPath('result.remaining', 0);
        $this->assertNotNull($this->old->fresh()->retired_at);
        $this->assertDatabaseCount('category_litter_object', 3);
        foreach ([$marine, $alcohol] as $category) {
            $link = CategoryObject::where('category_id', $category->id)->where('litter_object_id', $this->new->id)->sole();
            $this->assertEqualsCanonicalizing(['plastic', 'paper', 'metal', 'bamboo'], $link->materials->pluck('key')->all());
        }
        $this->assertDatabaseHas('photo_tags', [
            'id' => $this->tag->id, 'category_id' => $this->category->id, 'quantity' => 3,
            'litter_object_id' => $this->new->id, 'category_litter_object_id' => $softdrinksLink->id,
        ]);
        $this->assertDatabaseHas('photo_tags', [
            'id' => $marineTag->id, 'category_id' => $marine->id, 'quantity' => 2, 'picked_up' => true,
            'litter_object_id' => $this->new->id, 'category_litter_object_id' => CategoryObject::where('category_id', $marine->id)->sole()->id,
        ]);
        $this->assertDatabaseMissing('photo_tags', ['category_id' => $alcohol->id]);
    }

    public function test_link_preparation_is_restricted_to_the_reviewed_mapping(): void
    {
        $this->artisan('olm:migrate-tag', [
            'old' => 'water_bottle', 'new' => 'bottle', '--prepare-link' => ['alcohol'], '--apply' => true,
        ])->expectsOutputToContain('Link preparation is not approved')->assertFailed();
        $this->assertDatabaseCount('category_litter_object', 1);
        $this->assertNull($this->old->fresh()->retired_at);
    }

    public function test_sample_pages_show_five_distinct_public_verified_photos_without_confirming(): void
    {
        $this->observation($this->old, $this->category, true)->photo->update(['filename' => '/assets/verified.jpg']);
        $visible = collect();
        for ($i = 0; $i < 11; $i++) {
            if ($i === 5) {
                $this->observation($this->old, $this->category, true)->photo->update([
                    'five_hundred_square_filepath' => 'https://olm.test/assets/verified.jpg',
                ]);
            }
            $visible->push($this->observation($this->old, $this->category, true)->photo_id);
        }
        PhotoTag::create([
            'photo_id' => $visible[5], 'category_id' => $this->category->id,
            'litter_object_id' => $this->old->id, 'quantity' => 2,
        ]);
        $this->observation($this->old, $this->category, true)->photo->update(['verified' => VerificationStatus::UNVERIFIED]);
        $this->observation($this->old, $this->category, true)->photo->delete();
        $url = self::URL.'/samples?source_id='.$this->old->id.'&page=';
        $first = $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('photos', 16)->assertJsonCount(5, 'samples')->assertJsonPath('sample_pagination.total', 11)
            ->assertJsonPath('sample_pagination.last_page', 3)->json('samples');
        $second = $this->getJson($url.'2')->assertOk()->assertJsonCount(5, 'samples')
            ->assertJsonPath('sample_pagination.from', 6)->assertJsonPath('sample_pagination.to', 10)
            ->assertJsonCount(2, 'samples.0.changes')->assertJsonPath('samples.0.xp_after', 5)
            ->assertJsonMissingPath('preview')->assertJsonMissingPath('output')->json('samples');
        $last = $this->getJson($url.'3')->assertOk()->assertJsonCount(1, 'samples')->json('samples');
        $this->assertSame($visible->all(), array_column([...$first, ...$second, ...$last], 'id'));
        $this->assertSame($first, $this->getJson($url.'1')->assertOk()->json('samples'));
        $this->getJson($url.'0')->assertUnprocessable();
        $this->getJson($url.'4')->assertConflict();
        Queue::assertNothingPushed();
    }

    public function test_preview_scores_each_photo_once_and_matches_the_applied_summary(): void
    {
        $photo = $this->tag->photo;
        $photo->update(['is_public' => true, 'xp' => 17]);
        $this->tag->update(['picked_up' => true]);
        $this->tag->attachExtraTags([['id' => Materials::factory()->create()->id]], 'material');
        $this->tag->attachExtraTags([['id' => BrandList::factory()->create()->id, 'quantity' => 2]], 'brand');
        PhotoTag::create([
            'photo_id' => $photo->id, 'category_id' => $this->category->id,
            'litter_object_id' => $this->old->id, 'quantity' => 1, 'picked_up' => false,
        ]);
        PhotoTag::create([
            'photo_id' => $photo->id, 'category_id' => $this->category->id,
            'litter_object_id' => $this->new->id, 'quantity' => 4,
        ]);
        $this->observation($this->old, $this->category)->photo->update(['xp' => 3]);
        $this->app['env'] = 'local';
        $token = $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])->assertOk()
            ->assertJsonPath('photos', 2)->assertJsonCount(1, 'samples')
            ->assertJsonPath('impact.with_other_tags', 1)->assertJsonPath('impact.xp_changed', 1)
            ->assertJsonPath('impact.xp_delta', 18)->assertJsonPath('samples.0.id', $photo->id)
            ->assertJsonPath('samples.0.xp_before', 17)->assertJsonPath('samples.0.xp_after', 35)
            ->assertJsonPath('samples.0.other_records', 1)->assertJsonCount(2, 'samples.0.changes')
            ->assertJsonPath('samples.0.changes.0.picked_up', true)
            ->assertJsonPath('samples.0.changes.0.quantity', 3)->json('preview');
        $this->assertSame(17, $photo->fresh()->xp);
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])->assertAccepted()->json('id');
        app()->call([new RunTagMigration($id), 'handle']);
        $this->assertSame(35, $photo->fresh()->xp);
        $this->getJson(self::URL.'/migrations/'.$id)->assertOk()
            ->assertJsonPath('result.records', 3)->assertJsonPath('result.photos', 2)
            ->assertJsonPath('result.items', 7)->assertJsonPath('result.remaining', 0);
    }

    public function test_facemask_moves_only_the_unlinked_sanitary_pair_and_records_both_categories(): void
    {
        $this->old->update(['key' => 'facemask']);
        $this->category->update(['key' => 'sanitary']);
        $medical = Category::factory()->create(['key' => 'medical']);
        $mask = LitterObject::factory()->create(['key' => 'face_mask']);
        $clo = $this->getCloId($medical->id, $mask->id);
        $existing = $this->observation($mask, $medical);
        $existing->update(['category_litter_object_id' => $clo]);
        $before = $existing->fresh()->getRawOriginal();
        $token = $this->preview();
        $this->assertSame($this->old->id, $this->tag->fresh()->litter_object_id);
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])
            ->assertAccepted()->assertJsonPath('source_category', 'sanitary')->assertJsonPath('destination_category', 'medical')
            ->assertJsonPath('remaining', 1)->json('id');
        app()->call([new RunTagMigration($id), 'handle']);
        $this->getJson(self::URL.'/migrations/'.$id)->assertJsonPath('state', 'succeeded');
        $this->assertDatabaseHas('photo_tags', [
            'id' => $this->tag->id, 'category_id' => $medical->id, 'litter_object_id' => $mask->id,
            'category_litter_object_id' => $clo, 'quantity' => 3,
        ]);
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertNull($this->old->fresh()->retired_at);
        $this->assertSame($medical->id, $this->tag->photo->summary['tags'][0]['category_id']);
        $this->getJson(self::URL)->assertJsonCount(0, 'rows')->assertJsonPath('history.0.source_category', 'sanitary');
    }

    public function test_move_accepts_a_selected_link_and_type_only_for_reviewed_source_categories(): void
    {
        $move = ['category' => 'medical', 'object' => 'bottle', 'type' => 'water'];
        $payload = ['source_id' => $this->old->id, 'move' => $move];
        $this->postJson(self::URL.'/preview', $payload)->assertUnprocessable();
        $this->category->update(['key' => 'sanitary']);
        $this->old->update(['key' => 'facemask']);
        $this->app['env'] = 'local';
        $this->postJson(self::URL.'/preview', $payload)->assertOk()->assertJsonPath('preview', null);
        $medical = Category::factory()->create(['key' => 'medical']);
        $link = CategoryObject::create(['category_id' => $medical->id, 'litter_object_id' => $this->new->id]);
        $this->postJson(self::URL.'/preview', $payload)->assertOk()->assertJsonPath('preview', null);
        $type = LitterObjectType::where('key', 'water')->sole();
        $link->types()->attach($type->id);
        $token = $this->postJson(self::URL.'/preview', $payload)->assertOk()->assertJsonPath('passed', true)->json('preview');
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])
            ->assertAccepted()->assertJsonPath('new_key', 'bottle')->assertJsonPath('type_key', 'water')->json('id');
        app()->call([new RunTagMigration($id), 'handle']);
        $this->assertSame($link->id, $this->tag->fresh()->category_litter_object_id);
        $this->assertSame($type->id, $this->tag->fresh()->litter_object_type_id);
    }

    public function test_shared_object_move_keeps_other_categories_and_rejects_conflicting_retries(): void
    {
        $this->old->update(['key' => 'gloves']);
        $this->category->update(['key' => 'sanitary']);
        $medical = Category::factory()->create(['key' => 'medical']);
        $clo = $this->getCloId($medical->id, $this->old->id);
        $existing = $this->observation($this->old, $medical, true);
        $existing->update(['category_litter_object_id' => $clo]);
        $before = $existing->fresh()->getRawOriginal();
        $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('row.records', 1)->assertJsonPath('row.excluded_records', 1)
            ->assertJsonCount(0, 'samples')->assertJsonPath('photos', 1);
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $this->preview()])
            ->assertAccepted()->assertJsonPath('remaining', 1)->json('id');
        app()->call([new RunTagMigration($id), 'handle']);
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertNull($this->old->fresh()->retired_at);
        $this->assertSame($clo, $this->tag->fresh()->category_litter_object_id);
        $args = ['old' => 'gloves', 'new' => 'gloves', '--from-category' => 'sanitary',
            '--to-category' => 'medical', '--apply' => true];
        $this->artisan('olm:migrate-tag', $args)->expectsOutput('Already applied: no source observations or quick tags remain.')->assertSuccessful();
        $this->observation($this->old, $this->category);
        $this->getJson(self::URL)->assertJsonPath('rows.0.status', 'resume')->assertJsonPath('rows.0.move_locked', true);
        $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id,
            'move' => ['category' => 'medical', 'object' => 'bottle']])->assertConflict();
        $this->artisan('olm:migrate-tag', $args)->assertSuccessful();
        $this->assertDatabaseCount('tag_category_moves', 1);
    }

    public function test_preparing_random_litter_unlocks_the_review_without_migrating_observations(): void
    {
        $this->old->update(['key' => 'randomLitter']);
        $this->category->update(['key' => 'other']);
        $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('row.status', 'destination_missing')
            ->assertJsonPath('output', null)->assertJsonPath('preview', null);

        $migration = require database_path('migrations/2026_12_23_000002_prepare_random_litter_destination.php');
        $migration->up();
        $migration->up();
        $object = LitterObject::active()->where('key', 'random_litter')->sole();
        $link = CategoryObject::where('category_id', $this->category->id)->where('litter_object_id', $object->id)->sole();
        $this->getJson(self::URL)->assertJsonPath('rows.0.status', 'ready')
            ->assertJsonPath('rows.0.new', 'random_litter')->assertJsonPath('rows.0.xp_delta', 0);
        $token = $this->preview();
        $this->assertNull($this->old->fresh()->retired_at);
        $this->assertSame($this->old->id, $this->tag->fresh()->litter_object_id);
        Queue::assertNothingPushed();

        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])->assertAccepted()->json('id');
        app()->call([new RunTagMigration($id), 'handle']);
        $this->assertSame('succeeded', TagMigrationRun::find($id)->state);
        $this->assertSame($link->id, $this->tag->fresh()->category_litter_object_id);
        $this->assertSame(3, $this->tag->fresh()->quantity);
    }

    public function test_only_the_recorded_replacement_can_resume_an_interrupted_migration(): void
    {
        $this->old->update(['retired_at' => now(), 'merged_into_id' => $this->new->id]);
        $this->getJson(self::URL)->assertJsonPath('rows.0.status', 'review')->assertJsonCount(0, 'completed');
        $this->old->update(['merged_into_type_id' => LitterObjectType::where('key', 'water')->value('id')]);
        $this->getJson(self::URL)->assertJsonPath('rows.0.status', 'resume');
        $this->assertNotEmpty($this->preview());
    }

    public function test_queued_runs_remain_read_only_and_recovery_requires_an_explicit_action(): void
    {
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $this->preview()])->assertAccepted()->json('id');
        $path = self::URL.'/migrations/'.$id;
        $this->travel(15)->minutes();
        $this->getJson($path)->assertJsonPath('state', 'queued');
        TagMigrationRun::find($id)->update(['state' => 'running']);
        $this->postJson($path.'/recover')->assertConflict();
        $this->travel(3)->hours();
        $this->actingAsAdmin($this->admin);
        $this->getJson($path)->assertJsonPath('state', 'running');
        $this->postJson($path.'/recover')->assertOk()->assertJsonPath('state', 'failed');
        $this->assertNull($this->old->fresh()->retired_at);
    }

    public function test_confirmation_is_local_expiring_and_bound_to_the_reviewer_and_data(): void
    {
        $payload = ['preview' => $this->preview()];
        $this->app['env'] = 'production';
        $this->postJson(self::URL.'/migrations', $payload)->assertForbidden();
        $this->app['env'] = 'local';
        $this->actingAsAdmin(User::factory()->create()->assignRole('superadmin'));
        $this->postJson(self::URL.'/migrations', $payload)->assertForbidden();
        $this->actingAsAdmin($this->admin);
        $this->postJson(self::URL.'/migrations', ['preview' => 'forged'])->assertUnprocessable();
        $this->tag->update(['picked_up' => true]);
        $this->postJson(self::URL.'/migrations', $payload)->assertConflict();
        $payload['preview'] = $this->preview();
        $this->travel(11)->minutes();
        $this->postJson(self::URL.'/migrations', $payload)->assertConflict();
        Queue::assertNothingPushed();
    }

    public function test_local_web_migration_updates_the_mysql_snapshot_and_leaves_cached_metrics_alone(): void
    {
        $photo = $this->tag->photo;
        app(GeneratePhotoSummaryService::class)->run($photo);
        app(MetricsService::class)->processPhoto($photo);
        $photo->refresh();
        $original = $photo->processed_fp;
        $objects = RedisKeys::objects(RedisKeys::global());
        $this->assertEquals(3, Redis::hget($objects, $this->old->id));
        $token = $this->preview();
        $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonMissingPath('baseline');
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $token])->assertAccepted()->json('id');
        app()->call([new RunTagMigration($id), 'handle']);

        $run = TagMigrationRun::findOrFail($id);
        $this->assertSame('succeeded', $run->state);
        $this->assertStringContainsString('Local MySQL only.', $run->output);
        $this->assertNotSame($original, $photo->refresh()->processed_fp);
        $this->assertSame([$this->new->id => 3], json_decode($photo->processed_tags, true)['objects']);
        $this->assertSame($this->new->id, $photo->summary['tags'][0]['object_id']);
        $this->assertEquals(3, Redis::hget($objects, $this->old->id));
        $this->assertEquals(0, Redis::hget($objects, $this->new->id));
    }

    public function test_mysql_only_is_local_only(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('olm:migrate-tag', [
            'old' => $this->old->key, 'new' => $this->new->key, '--mysql-only' => true, '--apply' => true,
        ])->expectsOutputToContain('available locally only')->assertFailed();
        $this->assertNull($this->old->fresh()->retired_at);
    }

    #[TestWith(['local', true])]
    #[TestWith(['staging', false])]
    #[TestWith(['production', false])]
    public function test_only_local_web_previews_allow_confirmation(string $environment, bool $enabled): void
    {
        $this->app['env'] = $environment;
        $this->getJson(self::URL)->assertOk()->assertJsonPath('apply_enabled', $enabled);
        $preview = $this->postJson(self::URL.'/preview', ['source_id' => $this->old->id])
            ->assertOk()->assertJsonPath('passed', true)->json('preview');
        $this->assertSame($enabled, is_string($preview) && $preview !== '');
        Queue::assertNothingPushed();
    }

    public function test_horizon_runs_one_dedicated_tag_worker_only_locally(): void
    {
        $plan = ProvisioningPlan::get('test');
        $worker = $plan->optionsFor('local', 'tag-migrations');
        $this->assertSame('tag-migrations', $worker->connection);
        $this->assertSame('tag-migrations', $worker->queue);
        $this->assertSame(1, $worker->maxProcesses);
        $this->assertSame(RunTagMigration::TIMEOUT, $worker->timeout);
        $this->assertLessThan(config('queue.connections.tag-migrations.retry_after'), $worker->timeout);
        $this->assertNull($plan->optionsFor('production', 'tag-migrations'));
        $this->assertNull($plan->optionsFor('staging', 'tag-migrations'));
    }

    public function test_confirm_is_idempotent_and_worker_runs_existing_command(): void
    {
        $first = ['preview' => $this->preview()];
        $next = ['preview' => $this->preview()];
        $id = $this->postJson(self::URL.'/migrations', $first)->assertAccepted()->assertJsonPath('remaining', 1)->json('id');
        $this->postJson(self::URL.'/migrations', $first)->assertAccepted()->assertJsonPath('id', $id);
        $this->postJson(self::URL.'/migrations', $next)->assertConflict();
        Queue::assertPushedOn('tag-migrations', RunTagMigration::class);
        Queue::assertPushed(RunTagMigration::class, 1);
        $this->assertNull($this->old->fresh()->retired_at);
        app()->call([new RunTagMigration($id), 'handle']);
        $this->getJson(self::URL.'/migrations/'.$id)->assertOk()->assertJsonPath('state', 'succeeded');
        $this->assertSame($this->new->id, $this->tag->fresh()->litter_object_id);
        $this->assertSame('water', $this->tag->fresh()->type->key);
        $this->assertDatabaseHas('admin_action_logs', ['action' => 'tag_migration.succeeded', 'admin_id' => $this->admin->id]);
        $this->getJson(self::URL)->assertJsonCount(0, 'rows')->assertJsonCount(1, 'completed')->assertJsonCount(1, 'history');
    }

    #[TestWith(['cancel'])]
    #[TestWith(['revoke'])]
    #[TestWith(['change'])]
    #[TestWith(['production'])]
    public function test_worker_refuses_outdated_work(string $reason): void
    {
        $id = $this->postJson(self::URL.'/migrations', ['preview' => $this->preview()])->assertAccepted()->json('id');
        match ($reason) {
            'cancel' => $this->postJson(self::URL.'/migrations/'.$id.'/recover')->assertOk(),
            'revoke' => $this->admin->removeRole('superadmin'),
            'change' => $this->tag->update(['quantity' => 6]),
            'production' => $this->app['env'] = 'production',
        };
        app()->call([new RunTagMigration($id), 'handle']);
        $this->assertNull($this->old->fresh()->retired_at);
        $this->assertNull(TagMigrationRun::find($id)->active);
    }
}
