<?php

namespace Tests\Feature\Admin;

use App\Enums\VerificationStatus;
use App\Events\Littercoin\LittercoinMined;
use App\Events\TagsVerifiedByAdmin;
use App\Jobs\EvaluateUserAchievements;
use App\Jobs\ProcessPhotoApprovals;
use App\Jobs\SendPhotoApprovalEmail;
use App\Listeners\Littercoin\RewardLittercoin;
use App\Mail\PhotoApprovalsCompleted;
use App\Models\EmailSuppression;
use App\Models\Littercoin;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Models\PhotoApprovalRun;
use App\Models\Users\User;
use App\Services\Auth\AdminTwoFactor;
use App\Services\Clustering\ClusteringService;
use App\Services\Metrics\MetricsService;
use App\Services\Redis\RedisKeys;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

class PhotoApprovalRunTest extends TestCase
{
    private User $admin;
    private User $owner;
    private Photo $photo;
    private string $url;
    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['xp' => 17])->assignRole('superadmin');
        $this->owner = User::factory()->create(['verification_required' => true, 'email' => 'Test@Example.org']);
        $this->photo = Photo::factory()->awaitingAdminReview()->create(['user_id' => $this->owner->id]);
        $this->url = "/api/admin/users/{$this->owner->id}/photo-approvals";
        $revision = $this->actingAsAdmin($this->admin)->getJson("/api/admin/photos?photo_id={$this->photo->id}")
            ->assertOk()->json('photos.data.0.revision');
        $this->payload = ['photo_id' => $this->photo->id, 'revision' => $revision];
    }

    private function preview(int $total = 1): int
    {
        return $this->postJson("$this->url/preview", $this->payload)->assertOk()
            ->assertJsonPath('total', $total)->json('id');
    }

    private function confirm(int $id): void
    {
        $this->postJson("$this->url/$id/confirm", $this->payload)->assertAccepted();
    }

    private function process(int $id, int $version): void
    {
        app()->call([new ProcessPhotoApprovals($id, $version), 'handle']);
    }

    private function backlog(int $extra): void
    {
        $category = Category::firstOrCreate(['key' => 'smoking']);
        $object = LitterObject::firstOrCreate(['key' => 'cigarette_butt']);
        $clo = $this->getCloId($category->id, $object->id);
        $this->photo->update(['summary' => ['tags' => [[
            'category_id' => $category->id, 'object_id' => $object->id, 'quantity' => 3,
        ]]], 'xp' => 3]);
        app(MetricsService::class)->processPhoto($this->photo);
        $row = $this->photo->fresh()->only(['user_id', 'country_id', 'state_id', 'filename', 'model', 'datetime', 'lat',
            'lon', 'is_public', 'processed_at', 'processed_fp', 'processed_xp', 'processed_tags', 'created_at', 'xp']);
        $row['summary'] = json_encode($this->photo->summary);
        $row['verified'] = 1;
        foreach (array_chunk(array_fill(0, $extra, $row), 500) as $chunk) {
            DB::table('photos')->insert($chunk);
        }
        foreach (Photo::where('user_id', $this->owner->id)->pluck('id')->chunk(500) as $ids) {
            DB::table('photo_tags')->insert($ids->map(fn ($id) => [
                'photo_id' => $id, 'category_litter_object_id' => $clo, 'category_id' => $category->id,
                'litter_object_id' => $object->id, 'quantity' => 3, 'picked_up' => true,
            ])->all());
        }
        $this->payload['revision'] = $this->getJson("/api/admin/photos?photo_id={$this->photo->id}")
            ->json('photos.data.0.revision');
    }

    public function test_snapshot_crosses_pages_and_skips_concurrent_changes_without_replaying_rewards(): void
    {
        $this->backlog(611);
        $ids = Photo::where('user_id', $this->owner->id)->orderBy('id')->pluck('id');
        $originalXp = $this->owner->fresh()->xp;
        $key = RedisKeys::stats(RedisKeys::user($this->owner->id));
        Redis::hset($key, 'littercoin_progress', 88);
        $tag = PhotoTag::where('photo_id', $ids[4])->sole();
        $old = Photo::factory()->create(['user_id' => $this->owner->id, 'summary' => null, 'verified' => 0, 'is_public' => true]);
        $id = $this->preview(612);
        Photo::whereKey($ids->slice(1, 3)->all())->update(['verified' => 2]);
        $tag->update(['quantity' => 5]);
        DB::table('photos')->where('id', $ids[5])->update(['summary' => '{"tags":[{"quantity":7}]}']);
        $old->update(['summary' => ['tags' => []]]);
        $new = Photo::factory()->awaitingAdminReview()->create(['user_id' => $this->owner->id]);
        Event::fake([TagsVerifiedByAdmin::class]);
        Bus::fake([EvaluateUserAchievements::class]);
        $this->confirm($id);
        $this->confirm($id);
        $this->process($id, 1);
        (new SendPhotoApprovalEmail($id))->handle();

        $this->getJson("$this->url/$id")->assertOk()->assertJson([
            'state' => 'completed', 'approved' => 607, 'skipped' => 5, 'mail_status' => 'accepted',
        ]);
        $this->assertSame(607, \App\Models\AdminActionLog::where('action', 'photo_approval.completed')->sole()->meta['xp']);
        $this->assertTrue(PhotoApprovalRun::find($id)->granted_trust);
        $this->assertSame(607, DB::table('photo_approval_items')->where('outcome', 'approved')->count());
        $this->assertSame(624, (int) $this->admin->fresh()->xp);
        $this->assertSame(624, (int) Redis::zscore(RedisKeys::xpRanking(RedisKeys::global()), $this->admin->id));
        $this->assertSame(88, (int) Redis::hget($key, 'littercoin_progress'));
        $this->assertSame($originalXp, $this->owner->fresh()->xp);
        $this->assertFalse($this->owner->fresh()->verification_required);
        $this->assertSame(4, Photo::awaitingAdminReview()->whereKey([$old->id, $new->id, $ids[4], $ids[5]])->count());
        $this->assertDatabaseHas('admin_action_logs', ['action' => 'photo_approval.completed', 'admin_id' => $this->admin->id]);
        Event::assertNotDispatched(TagsVerifiedByAdmin::class);
        Bus::assertNotDispatched(EvaluateUserAchievements::class);
        Mail::assertSentCount(1);
        Mail::assertSent(PhotoApprovalsCompleted::class, function ($mail) {
            $mail->assertHasSubject('Your OpenLitterMap account has been updated');
            $mail->assertSeeInHtml('607 of your data points');
            $mail->assertSeeInHtml('OpenLitterAI');
            $mail->assertSeeInHtml('2027');
            return $mail->newlyTrusted && $mail->hasTo('test@example.org');
        });
    }

    public function test_missing_and_stale_metrics_dirty_tiles_and_only_eligible_photos(): void
    {
        Bus::fake([EvaluateUserAchievements::class]);
        $stale = Photo::factory()->awaitingAdminReview()->create([
            'user_id' => $this->owner->id, 'lat' => $this->photo->lat, 'lon' => $this->photo->lon,
        ]);
        app(MetricsService::class)->processPhoto($stale);
        $stale->update(['xp' => 13]);
        foreach ([['summary' => null], ['verified' => 2], ['is_public' => false], ['deleted_at' => now()]] as $attrs) {
            Photo::factory()->awaitingAdminReview()->create($attrs + ['user_id' => $this->owner->id]);
        }
        Photo::factory()->awaitingAdminReview()->create();
        $id = $this->preview(2);
        $this->confirm($id);
        $this->photo->refresh();
        $this->assertNotNull($this->photo->processed_at);
        $this->assertGreaterThan(13, $stale->fresh()->processed_xp);
        $tile = app(ClusteringService::class)->computeTileKey($this->photo->lat, $this->photo->lon);
        $this->assertEquals($tile, $this->photo->tile_key);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $tile, 'attempts' => 0]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertDatabaseHas('clusters', ['tile_key' => $tile, 'zoom' => 16, 'point_count' => 2]);
        $this->assertSame(VerificationStatus::ADMIN_APPROVED, $this->photo->verified);
        $this->postJson('/api/admin/reset-tags', ['photoId' => $this->photo->id])->assertOk();
        $this->assertNotNull($this->photo->fresh()->summary);
        $this->assertSame($this->owner->verified, $this->owner->fresh()->verified);
        Bus::assertDispatchedTimes(EvaluateUserAchievements::class, 1);
        $this->getJson("/api/admin/photos?user_id={$this->owner->id}")->assertJsonPath('photos.total', 0)
            ->assertJsonPath('approval_run.id', $id)->assertJsonPath('approval_run.approved', 2);
    }

    public function test_empty_snapshot_or_all_skipped_never_grants_trust_or_sends_mail(): void
    {
        $id = $this->preview();
        $this->photo->update(['is_public' => false]);
        $this->confirm($id);
        $this->getJson("$this->url/$id")->assertJsonPath('skipped', 1)->assertJsonPath('mail_status', 'skipped');
        $this->postJson("$this->url/preview", $this->payload)->assertJsonPath('total', 0);
        $this->assertTrue($this->owner->fresh()->verification_required);
        $this->assertEquals(17, $this->admin->fresh()->xp);
        Mail::assertNothingSent();
    }

    public function test_preview_bound_to_actor_photo_trust_expiry_and_fresh_second_factor(): void
    {
        $id = $this->preview();
        $this->postJson("$this->url/$id/confirm", ['photo_id' => 99999])->assertConflict();
        $other = User::factory()->create()->assignRole('superadmin');
        $this->actingAsAdmin($other)->postJson("$this->url/$id/confirm", $this->payload)->assertNotFound();
        $this->actingAsAdmin($this->admin);
        app(AdminTwoFactor::class)->forget();
        $this->postJson("$this->url/$id/confirm", $this->payload)->assertForbidden();
        $this->actingAsAdmin($this->admin);
        $this->owner->update(['verification_required' => false]);
        $this->postJson("$this->url/$id/confirm", $this->payload)->assertConflict();
        $this->owner->refresh()->update(['verification_required' => true]);
        $this->travel(11)->minutes();
        $this->actingAsAdmin($this->admin)->postJson("$this->url/$id/confirm", $this->payload)->assertConflict();
        $this->artisan('photos:recover-approvals')->assertSuccessful();
        $this->assertDatabaseCount('photo_approval_runs', 0);
        $this->assertTrue($this->owner->fresh()->verification_required);
    }

    public function test_normal_admin_cannot_preview_start_resume_read_or_retry(): void
    {
        $id = $this->preview();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->actingAsAdmin(User::factory()->create()->assignRole('admin'));
        foreach (['preview', "$id/confirm", "$id/resume", "$id/finish", "$id/retry-mail"] as $path) {
            $this->postJson("$this->url/$path", $this->payload)->assertForbidden();
        }
        $this->getJson("$this->url/$id")->assertForbidden();
    }

    public function test_partial_run_resumes_only_outstanding_work_and_stops_on_revocation(): void
    {
        Bus::fake([ProcessPhotoApprovals::class]);
        $this->backlog(100);
        $id = $this->preview(101);
        $other = User::factory()->create()->assignRole('superadmin');
        $this->actingAsAdmin($other);
        $otherId = $this->preview(101);
        $this->actingAsAdmin($this->admin);
        $this->confirm($id);
        $this->confirm($id);
        Bus::assertDispatchedTimes(ProcessPhotoApprovals::class, 1);
        $this->actingAsAdmin($other)->postJson("$this->url/$otherId/confirm", $this->payload)->assertNotFound();
        $this->postJson("$this->url/preview", $this->payload)->assertConflict();
        $this->process($id, 1);
        $this->process($id, 1);
        $this->assertEquals(117, $this->admin->fresh()->xp);
        $this->owner->refresh()->update(['verification_required' => true]);
        $this->process($id, 2);
        $this->getJson("$this->url/$id")->assertJsonPath('pause_reason', 'trust_changed')->assertJsonPath('approved', 100);
        $this->assertTrue($this->owner->fresh()->verification_required);
        $this->postJson("$this->url/$id/resume")->assertForbidden();
        $this->actingAsAdmin($this->admin)->postJson("$this->url/$id/resume")->assertConflict();
        $this->owner->update(['verification_required' => false]);
        $this->postJson("$this->url/$id/resume")->assertAccepted();
        $this->admin->removeRole('superadmin');
        $this->process($id, 3);
        $this->assertSame('authority_revoked', PhotoApprovalRun::find($id)->pause_reason);
        Mail::assertNothingSent();
        $this->admin->assignRole('superadmin');
        $this->actingAsAdmin($this->admin)->postJson("$this->url/$id/resume")->assertAccepted();
        $this->process($id, 4);
        $this->assertEquals(118, $this->admin->fresh()->xp);
        Mail::assertSentCount(1);
    }

    public function test_recovery_and_exhausted_worker_retry_cannot_repeat_an_approval(): void
    {
        Bus::fake([ProcessPhotoApprovals::class]);
        $id = $this->preview();
        $this->confirm($id);
        $this->travel(4)->minutes();
        $this->artisan('photos:recover-approvals')->assertSuccessful();
        Bus::assertDispatchedTimes(ProcessPhotoApprovals::class, 2);
        $this->travel(1)->minute();
        $this->artisan('photos:recover-approvals')->assertSuccessful();
        Bus::assertDispatchedTimes(ProcessPhotoApprovals::class, 2);
        $this->travel(3)->minutes();
        $this->artisan('photos:recover-approvals')->assertSuccessful();
        Bus::assertDispatchedTimes(ProcessPhotoApprovals::class, 3);
        (new ProcessPhotoApprovals($id, 1))->failed(new \RuntimeException());
        $this->getJson("$this->url/$id")->assertJsonPath('pause_reason', 'worker_failed');
        $this->postJson("$this->url/$id/resume")->assertAccepted();
        $this->process($id, 2);
        (new ProcessPhotoApprovals($id, 1))->failed(new \RuntimeException());
        $this->getJson("$this->url/$id")->assertJsonPath('state', 'completed');
        $this->assertEquals(18, $this->admin->fresh()->xp);
    }

    public function test_stalled_mail_dispatch_also_waits_between_recovery_attempts(): void
    {
        Bus::fake([SendPhotoApprovalEmail::class]);
        $id = $this->preview();
        $this->confirm($id);
        $this->travel(4)->minutes();
        $this->artisan('photos:recover-approvals')->assertSuccessful();
        $this->travel(1)->minute();
        $this->artisan('photos:recover-approvals')->assertSuccessful();
        Bus::assertDispatchedTimes(SendPhotoApprovalEmail::class, 2);
        $this->assertSame('queued', PhotoApprovalRun::find($id)->mail_status);
    }

    public function test_previously_trusted_or_revoked_after_completion_gets_count_only_at_current_address(): void
    {
        Bus::fake([SendPhotoApprovalEmail::class]);
        $this->owner->update(['verification_required' => false]);
        $id = $this->preview();
        $this->confirm($id);
        $this->owner->update(['email' => 'Current@Example.org', 'name' => '']);
        (new SendPhotoApprovalEmail($id))->handle();
        Mail::assertSent(PhotoApprovalsCompleted::class, function ($mail) {
            $mail->assertHasSubject('Your OpenLitterMap data points have been approved');
            $mail->assertSeeInHtml('Hi there');
            $mail->assertSeeInHtml('one of your data points');
            $mail->assertDontSeeInHtml('trusted contributor');
            return ! $mail->newlyTrusted && $mail->hasTo('current@example.org');
        });
        $this->assertDatabaseMissing('admin_action_logs', ['action' => 'user.trust_changed']);
    }

    public function test_late_revocation_does_not_make_an_inaccurate_trust_claim(): void
    {
        Bus::fake([SendPhotoApprovalEmail::class]);
        $id = $this->preview();
        $this->confirm($id);
        $this->owner->refresh()->update(['verification_required' => true]);
        (new SendPhotoApprovalEmail($id))->handle();
        Mail::assertSent(PhotoApprovalsCompleted::class, fn ($mail) => ! $mail->newlyTrusted);
    }

    public function test_suppressed_or_invalid_recipient_is_skipped_at_send_time(): void
    {
        Bus::fake([SendPhotoApprovalEmail::class]);
        $id = $this->preview();
        $this->confirm($id);
        EmailSuppression::suppress('TEST@example.org', 'complained', 'ses');
        (new SendPhotoApprovalEmail($id))->handle();
        $this->getJson("$this->url/$id")->assertJsonPath('mail_status', 'skipped');
        $this->owner->update(['email' => 'invalid@8']);
        $this->assertFalse(\App\Support\EmailAddress::isSendable('invalid@8'));
        PhotoApprovalRun::whereKey($id)->update(['mail_status' => 'queued']);
        (new SendPhotoApprovalEmail($id))->handle();
        $this->getJson("$this->url/$id")->assertJsonPath('mail_status', 'skipped');
        Mail::assertNothingSent();
    }

    public function test_retry_only_a_confirmed_rejection_and_never_repeat_approval(): void
    {
        Bus::fake([SendPhotoApprovalEmail::class]);
        $id = $this->preview();
        $this->confirm($id);
        $job = new SendPhotoApprovalEmail($id);
        $mail = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new UnexpectedResponseException('Rejected', 550));
        $job->handle();
        $this->getJson("$this->url/$id")->assertJsonPath('mail_status', 'failed');
        $this->postJson("$this->url/$id/retry-mail")->assertAccepted();
        $this->postJson("$this->url/$id/retry-mail")->assertConflict();
        Mail::swap($mail);
        $job->handle();
        $job->handle();
        Mail::assertSentCount(1);
        $this->assertEquals(18, $this->admin->fresh()->xp);
        $this->getJson("$this->url/$id")->assertJsonPath('mail_status', 'accepted');
    }

    public function test_unknown_transport_outcome_is_not_resent_by_worker_or_reviewer(): void
    {
        Bus::fake([SendPhotoApprovalEmail::class]);
        $id = $this->preview();
        $this->confirm($id);
        $job = new SendPhotoApprovalEmail($id);
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('Timeout'));
        $job->handle();
        $this->postJson("$this->url/$id/retry-mail")->assertConflict();
        $job->handle();
        $this->getJson("$this->url/$id")->assertJsonPath('mail_status', 'unknown');
    }

    #[TestWith(['postJson'])]
    #[TestWith(['putJson'])]
    public function test_only_initial_tagging_advances_redis_progress(string $method): void
    {
        Bus::fake([EvaluateUserAchievements::class]);
        $cat = Category::firstOrCreate(['key' => 'smoking']);
        $object = LitterObject::firstOrCreate(['key' => 'cigarette_butt']);
        $payload = ['photo_id' => $this->photo->id, 'tags' => [[
            'category_litter_object_id' => $this->getCloId($cat->id, $object->id), 'quantity' => 3,
        ]]];
        $this->photo->update(['summary' => null]);
        $key = RedisKeys::stats(RedisKeys::user($this->owner->id));
        Redis::hset($key, 'littercoin_progress', 82);
        $this->assertSame(82, $this->owner->littercoin_progress);
        $this->actingAs($this->owner)->$method('/api/v3/tags', $payload)->assertOk();
        $this->assertSame(83, $this->owner->littercoin_progress);
        $payload['tags'][0]['quantity'] = 7;
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->actingAsAdmin($this->admin)->postJson('/api/admin/verify', ['photoId' => $this->photo->id])
            ->assertOk()->assertJsonPath('approved', true);
        $this->assertSame(83, $this->owner->littercoin_progress);
        $this->assertEquals(83, Redis::hget($key, 'littercoin_progress'));
        Photo::factory()->awaitingAdminReview()->create(['user_id' => $this->owner->id]);
        $this->postJson("/api/admin/users/{$this->owner->id}/approve-all")->assertOk()->assertJsonPath('approved_count', 1);
        $this->assertSame(83, $this->owner->littercoin_progress);
        $this->assertDatabaseCount('littercoins', 0);
    }

    public function test_another_superadmin_can_end_a_paused_run_without_undoing_revocation(): void
    {
        Bus::fake([ProcessPhotoApprovals::class]);
        $this->backlog(100);
        $id = $this->preview(101);
        $this->confirm($id);
        $this->postJson("$this->url/$id/finish")->assertConflict();
        $this->process($id, 1);
        $this->owner->refresh()->update(['verification_required' => true]);
        $this->process($id, 2);
        $other = User::factory()->create()->assignRole('superadmin');
        $this->actingAsAdmin($other)->postJson("$this->url/$id/finish")->assertAccepted();
        $this->postJson("$this->url/$id/finish")->assertConflict();
        $this->assertDatabaseHas('photo_approval_runs', [
            'id' => $id, 'active_user_id' => null, 'approved' => 100, 'skipped' => 1,
        ]);
        $this->assertDatabaseHas('admin_action_logs', [
            'action' => 'photo_approval.finished_early', 'admin_id' => $other->id,
        ]);
        $this->assertTrue($this->owner->fresh()->verification_required);
        $this->assertEquals(117, $this->admin->fresh()->xp);
        Mail::assertSentCount(1);
        Mail::assertSent(PhotoApprovalsCompleted::class, fn ($mail) => $mail->approved === 100 && ! $mail->newlyTrusted);
    }

    public function test_superseded_preview_and_stale_selected_photo_cannot_be_confirmed(): void
    {
        $id = $this->preview();
        $this->preview();
        $this->postJson("$this->url/$id/confirm", $this->payload)->assertNotFound();
        $this->postJson("$this->url/preview", ['revision' => str_repeat('0', 64)] + $this->payload)->assertConflict();
        $this->assertTrue($this->owner->fresh()->verification_required);
        Mail::assertNothingSent();
    }

    public function test_only_the_hundredth_contribution_records_a_coin_and_its_photo(): void
    {
        Event::fake([LittercoinMined::class]);
        Bus::fake([EvaluateUserAchievements::class]);
        $key = RedisKeys::stats(RedisKeys::user($this->owner->id));
        Redis::hset($key, 'littercoin_progress', 99);
        $tags = [['custom' => true, 'key' => 'example', 'quantity' => 5]];
        $this->actingAs($this->owner);

        // An existing photo has no separate reward record. Editing it must not mint a coin.
        $this->putJson('/api/v3/tags', ['photo_id' => $this->photo->id, 'tags' => $tags])->assertOk();
        $this->assertSame(99, $this->owner->littercoin_progress);
        $this->assertDatabaseCount('littercoins', 0);

        $photo = Photo::factory()->create(['user_id' => $this->owner->id, 'summary' => null, 'verified' => 0]);
        $payload = ['photo_id' => $photo->id, 'tags' => $tags];
        $this->postJson('/api/v3/tags', $payload)->assertOk();
        $this->assertSame(0, $this->owner->littercoin_progress);
        $this->assertDatabaseHas('littercoins', ['user_id' => $this->owner->id, 'photo_id' => $photo->id]);
        $this->postJson('/api/v3/tags', $payload)->assertOk()->assertJsonPath('already_tagged', true);
        $this->assertSame(0, $this->owner->littercoin_progress);
        $this->assertDatabaseCount('littercoins', 1);
        Event::assertDispatchedTimes(LittercoinMined::class, 1);
    }

    public function test_failed_coin_write_leaves_the_counter_ready_to_retry(): void
    {
        $key = RedisKeys::stats(RedisKeys::user($this->owner->id));
        Redis::hset($key, 'littercoin_progress', 99);
        Littercoin::creating(fn () => throw new \RuntimeException('Coin write failed'));
        $event = new TagsVerifiedByAdmin($this->photo->id, $this->owner->id, $this->photo->country_id, null, rewardEligible: true);

        $this->expectExceptionMessage('Coin write failed');
        try {
            (new RewardLittercoin())->handle($event);
        } finally {
            $this->assertSame(99, $this->owner->littercoin_progress);
        }
    }

    public function test_stale_admin_actions_cannot_remove_a_just_approved_photo_or_its_metrics(): void
    {
        $this->confirm($this->preview());
        $this->postJson('/api/admin/reset-tags', [
            'photoId' => $this->photo->id, 'revision' => $this->payload['revision'],
        ])->assertConflict();
        $this->postJson('/api/admin/destroy', [
            'photoId' => $this->photo->id, 'revision' => $this->payload['revision'],
        ])->assertConflict();
        $this->assertNotNull($this->photo->fresh()->processed_at);
        $this->assertFalse($this->photo->fresh()->trashed());
        $this->assertEquals(18, $this->admin->fresh()->xp);
    }

    public function test_single_and_users_panel_approval_refresh_tiles_without_scheduling_rewards(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $second = Photo::factory()->awaitingAdminReview()->create(['user_id' => $this->owner->id]);
        $this->postJson('/api/admin/verify', ['photoId' => $this->photo->id])->assertOk();
        $this->postJson("/api/admin/users/{$this->owner->id}/approve-all")->assertOk();
        foreach ([$this->photo, $second] as $photo) {
            $tile = app(ClusteringService::class)->computeTileKey($photo->lat, $photo->lon);
            $this->assertEquals($tile, $photo->fresh()->tile_key);
            $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $tile, 'attempts' => 0]);
        }
        \Illuminate\Support\Facades\Queue::assertNotPushed(\Illuminate\Events\CallQueuedListener::class,
            fn ($job) => $job->class === \App\Listeners\Littercoin\RewardLittercoin::class);
    }

    public function test_preview_reads_the_backlog_before_locking_and_one_tile_uses_one_approval_update(): void
    {
        $this->backlog(99);
        DB::enableQueryLog();
        try {
            $id = $this->preview(100);
            $sql = collect(DB::getQueryLog())->pluck('query');
            $read = $sql->search(fn ($query) => str_contains($query, 'from `photo_tags' . chr(96)));
            $lock = $sql->search(fn ($query) => str_contains($query, 'from `users' . chr(96)) && str_contains($query, 'for update'));
            $this->assertNotFalse($read);
            $this->assertNotFalse($lock);
            $this->assertLessThan($lock, $read);

            DB::flushQueryLog();
            $this->confirm($id);
            $updates = collect(DB::getQueryLog())->pluck('query')->filter(fn ($query) =>
                str_starts_with($query, 'update `photos' . chr(96)) && str_contains($query, 'verified')
            );
            $this->assertCount(1, $updates);
            $this->assertEquals(100, PhotoApprovalRun::find($id)->approved);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_large_backlog_finishes_in_fifty_batches_with_one_notification(): void
    {
        $this->backlog(4999);
        // Use an isolated Redis queue and consume serialized jobs in this process with fake mail.
        config(['queue.default' => 'redis', 'queue.connections.redis.queue' => 'approval-test-'.uniqid()]);
        $queue = Queue::connection('redis');
        $start = microtime(true);
        $id = $this->preview(5000);
        $previewed = microtime(true);
        $this->confirm($id);
        $confirmed = microtime(true);
        $this->assertTrue($this->owner->fresh()->verification_required);
        $longest = 0;
        for ($i = 0; $i < 50; $i++) {
            $job = $queue->pop();
            $this->assertSame(ProcessPhotoApprovals::class, $job?->resolveName());
            $batchStart = microtime(true);
            $job->fire();
            $longest = max($longest, microtime(true) - $batchStart);
            if ($i === 24) {
                // A lost next job must be recoverable while other review requests remain usable.
                $queue->pop()->delete();
                DB::table('photo_approval_runs')->where('id', $id)->update(['updated_at' => now()->subMinutes(4)]);
                $this->artisan('photos:recover-approvals')->assertSuccessful();
                $this->getJson("/api/admin/photos?user_id={$this->owner->id}")
                    ->assertJsonPath('photos.total', 2500)->assertJsonPath('approval_run.approved', 2500);
            }
        }
        $this->assertDatabaseHas('photo_approval_runs', ['id' => $id, 'version' => 51, 'approved' => 5000]);
        $this->assertEquals(5017, $this->admin->fresh()->xp);
        Mail::assertNothingSent();
        $mail = $queue->pop();
        $this->assertSame(SendPhotoApprovalEmail::class, $mail?->resolveName());
        $mail->fire();
        Mail::assertSentCount(1);
        $this->assertSame(0, $queue->size());
        if (getenv('QUEUE_BENCHMARK')) {
            printf("Preview %.2fs, confirm %.3fs, Redis batches %.2fs, longest job %.3fs\n",
                $previewed - $start, $confirmed - $previewed, microtime(true) - $confirmed, $longest);
        }
    }
}
