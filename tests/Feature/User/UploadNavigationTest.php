<?php

namespace Tests\Feature\User;

use App\Actions\Photos\ApprovePhotosAction;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Teams\TeamType;
use App\Models\Users\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UploadNavigationTest extends TestCase
{
    public function test_anchor_locates_the_correct_page_with_tied_dates(): void
    {
        $owner = User::factory()->create();
        $rows = Photo::factory()->count(5)->for($owner)->create(['created_at' => now()->startOfDay()]);
        $page = $this->actingAs($owner)->getJson('/api/v3/user/photos?per_page=2&view=untagged&anchor='.$rows[1]->id)
            ->assertOk()->assertJsonPath('pagination.current_page', 2);
        $this->assertSame([$rows[2]->id, $rows[1]->id], array_column($page->json('photos'), 'id'));
    }

    public function test_another_owners_anchor_cannot_select_a_foreign_photo(): void
    {
        $owner = User::factory()->create();
        $mine = Photo::factory()->for($owner)->create();
        $other = Photo::factory()->create();
        $this->actingAs($owner)->getJson('/api/v3/user/photos?anchor='.$other->id)
            ->assertOk()->assertJsonPath('photos.0.id', $mine->id)->assertJsonCount(1, 'photos');
    }

    public function test_grid_stats_are_filtered_while_the_backlog_counts_all_real_uploads(): void
    {
        $owner = User::factory()->create();
        Photo::factory()->for($owner)->create(['filename' => '/assets/verified.jpg']);
        Photo::factory()->for($owner)->create();
        Photo::factory()->for($owner)->awaitingAdminReview()->create(['total_tags' => 3]);
        $this->actingAs($owner)->getJson('/api/v3/user/photos?view=tagged&include_stats=1')
            ->assertOk()->assertJsonPath('totalUploads', 2)->assertJsonPath('leftToTag', 1)
            ->assertJsonPath('stats', ['totalPhotos' => 1, 'leftToTag' => 0, 'totalTags' => 3, 'taggedPercentage' => 100]);
        $this->getJson('/api/v3/user/photos?tag=cup&picked_up=true')->assertJsonPath('leftToTag', 1)
            ->assertJsonPath('pagination.total', 0)->assertJsonMissingPath('stats');
    }

    public function test_unfiltered_grid_uses_one_aggregate_for_pagination_and_statistics(): void
    {
        $owner = User::factory()->create();
        Photo::factory()->count(3)->for($owner)->create();
        $this->actingAs($owner);
        DB::enableQueryLog();
        $this->getJson('/api/v3/user/photos?include_stats=1&view=all&per_page=1')
            ->assertOk()->assertJsonPath('pagination.total', 3)->assertJsonPath('stats.totalPhotos', 3);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, array_filter($queries, fn ($q) => preg_match('/^select count\(.*from .photos./i', $q['query'])));
    }

    public function test_backlog_updates_when_photo_count_stays_constant(): void
    {
        $owner = User::factory()->create();
        $photo = Photo::factory()->for($owner)->create();
        $this->actingAs($owner)->getJson('/api/v3/user/photos/stats')->assertJsonPath('leftToTag', 1);
        $photo->update(['summary' => ['tags' => []]]);
        $this->getJson('/api/v3/user/photos/stats')->assertJsonPath('leftToTag', 0);
        $this->getJson('/api/v3/user/photos?view=untagged')->assertJsonPath('pagination.total', 0);
    }

    public function test_invalid_view_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v3/user/photos?view=invalid')
            ->assertUnprocessable()->assertJsonValidationErrors('view');
    }

    public function test_date_only_end_includes_the_whole_day_in_list_and_stats(): void
    {
        $owner = User::factory()->create();
        $last = Photo::factory()->for($owner)->create(['datetime' => '2026-01-05 23:59:59']);
        Photo::factory()->for($owner)->create(['datetime' => '2026-01-06 00:00:00']);
        $this->actingAs($owner);
        $url = '/api/v3/user/photos';
        $filter = '?date_from=2026-01-05&date_to=2026-01-05';
        $this->getJson($url.$filter)->assertOk()->assertJsonCount(1, 'photos')
            ->assertJsonPath('photos.0.id', $last->id)->assertJsonPath('leftToTag', 2);
        $this->getJson($url.'/stats'.$filter)->assertOk()->assertJsonPath('leftToTag', 1);
    }

    public function test_pending_view_includes_school_and_eligible_community_photos(): void
    {
        $owner = User::factory()->create(['prevent_others_tagging_my_photos' => false]);
        $school = Team::factory()->create(['type_id' => TeamType::firstOrCreate(['team' => 'school'])->id]);
        $photo = Photo::factory()->for($owner)->awaitingAdminReview();
        $photo->create(['is_public' => false]);
        $photo->create();
        $photo->create(['team_id' => $school->id, 'verified' => 1]);
        $this->actingAs($owner)->getJson('/api/v3/user/photos?view=pending')->assertOk()->assertJsonCount(2, 'photos')
            ->assertJsonPath('photos.0.status', 'teacher_pending')->assertJsonPath('photos.1.status', 'pending');
    }

    public function test_opted_out_photo_is_unverified_and_outside_review(): void
    {
        $owner = User::factory()->create(['prevent_others_tagging_my_photos' => true]);
        Photo::factory()->for($owner)->awaitingAdminReview()->create();
        $this->actingAs($owner)->getJson('/api/v3/user/photos?view=pending')->assertJsonCount(0, 'photos');
        $this->getJson('/api/v3/user/photos')->assertJsonPath('photos.0.status', 'unverified');
    }

    public function test_verified_view_includes_private_later_stages(): void
    {
        $owner = User::factory()->create();
        Photo::factory()->for($owner)->awaitingAdminReview()->create(['verified' => 5, 'is_public' => false]);
        $this->actingAs($owner)->getJson('/api/v3/user/photos?view=verified')->assertJsonPath('photos.0.status', 'verified');
    }

    public function test_later_stages_preserve_the_bulk_approval_time(): void
    {
        $owner = User::factory()->create(['prevent_others_tagging_my_photos' => false]);
        $photo = Photo::factory()->for($owner)->awaitingAdminReview()->create();
        app(ApprovePhotosAction::class)->run(Photo::awaitingAdminReview()->whereKey($photo->id));
        $date = $photo->refresh()->approved_at;
        $this->assertNotNull($date);
        $this->travel(1)->hour();
        $photo->update(['verified' => 4]);
        $this->assertTrue($date->equalTo($photo->refresh()->approved_at));
    }

    public function test_reset_clears_the_date_until_a_new_approval(): void
    {
        $photo = Photo::factory()->awaitingAdminReview()->create(['verified' => 2]);
        $date = $photo->approved_at;
        $this->travel(1)->hour();
        $photo->resetTagSummary();
        $this->assertNull($photo->refresh()->approved_at);
        $photo->update(['verified' => 2]);
        $this->assertTrue($date->lessThan($photo->refresh()->approved_at));
        $photo->update(['verified' => 0]);
        $this->assertNull($photo->refresh()->approved_at);
    }

    public function test_owner_revision_rejects_replacement_after_visibility_change(): void
    {
        $owner = User::factory()->create();
        $photo = Photo::factory()->for($owner)->awaitingAdminReview()->create();
        $this->actingAs($owner);
        $revision = $this->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $photo->update(['is_public' => false]);
        $this->putJson('/api/v3/tags', ['photo_id' => $photo->id, 'tags' => [], 'revision' => $revision])
            ->assertConflict();
        $this->assertNotNull($photo->refresh()->summary);
    }

    public function test_owner_revision_rejects_deletion_after_visibility_change(): void
    {
        $owner = User::factory()->create();
        $photo = Photo::factory()->for($owner)->awaitingAdminReview()->create();
        $revision = $this->actingAs($owner)->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $photo->update(['is_public' => false]);
        $this->postJson('/api/profile/photos/delete', ['photoid' => $photo->id, 'revision' => $revision])
            ->assertConflict();
        $this->assertNotNull($photo->fresh());
    }

    public function test_legacy_replacement_without_revision_still_works(): void
    {
        $owner = User::factory()->create();
        $photo = Photo::factory()->for($owner)->awaitingAdminReview()->create();
        $this->actingAs($owner);
        $this->putJson('/api/v3/tags', ['photo_id' => $photo->id, 'tags' => []])->assertOk();
        $this->assertNull($photo->refresh()->summary);
    }
}
