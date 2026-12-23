<?php

namespace Tests\Feature\Admin;

use App\Enums\VerificationStatus;
use App\Events\TagsVerifiedByAdmin;
use App\Jobs\EvaluateUserAchievements;
use App\Jobs\ProcessPhotoApprovals;
use App\Jobs\SendPhotoApprovalEmail;
use App\Mail\PhotoApprovalsCompleted;
use App\Models\EmailSuppression;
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
            'lon', 'tile_key', 'is_public', 'processed_at', 'processed_fp', 'processed_xp', 'processed_tags', 'created_at', 'xp']);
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

    private function pagePayload(): array
    {
        $filters = ['user_id' => $this->owner->id, 'country_id' => $this->photo->country_id];
        $rows = $this->getJson('/api/admin/photos?'.http_build_query($filters))->assertOk()->json('photos.data');

        return $filters + ['photos' => array_map(fn ($row) => [
            'id' => $row['id'], 'revision' => $row['page_revision'],
        ], $rows)];
    }

    public function test_page_accepts_only_the_displayed_twenty_and_leaves_trust_and_other_countries_alone(): void
    {
        $this->backlog(25);
        $otherCountry = Photo::factory()->awaitingAdminReview()->create(['user_id' => $this->owner->id]);
        $this->photo->update(['five_hundred_square_filepath' => 'https://example.test/preview.jpg']);
        $this->getJson("/api/admin/photos?photo_id={$this->photo->id}")
            ->assertJsonPath('photos.data.0.preview_url', 'https://example.test/preview.jpg');
        $ownerXp = $this->owner->fresh()->xp;
        $payload = $this->pagePayload();
        $this->assertCount(20, $payload['photos']);
        Event::fake([TagsVerifiedByAdmin::class]);
        Bus::fake([SendPhotoApprovalEmail::class, ProcessPhotoApprovals::class]);

        $this->postJson("$this->url/page", $payload)->assertOk()->assertExactJson(['approved' => 20, 'skipped' => 0]);
        $this->postJson("$this->url/page", $payload)->assertOk()->assertExactJson(['approved' => 0, 'skipped' => 20]);
        $this->assertSame(37, (int) $this->admin->fresh()->xp);
        $this->assertSame(37, (int) Redis::zscore(RedisKeys::xpRanking(RedisKeys::global()), $this->admin->id));
        $this->assertSame(37, (int) Redis::hget(RedisKeys::stats(RedisKeys::user($this->admin->id)), 'xp'));
        $this->assertSame($ownerXp, $this->owner->fresh()->xp);
        $this->assertTrue($this->owner->fresh()->verification_required);
        $this->assertSame(20, Photo::whereKey(array_column($payload['photos'], 'id'))
            ->where('verified', VerificationStatus::ADMIN_APPROVED->value)->count());
        $this->assertDatabaseHas('admin_action_logs', ['action' => 'photo_approval.page', 'admin_id' => $this->admin->id]);

        $last = $this->pagePayload();
        $this->assertCount(6, $last['photos']);
        $this->postJson("$this->url/page", $last)->assertOk()->assertJsonPath('approved', 6);
        $this->assertSame($otherCountry->id, Photo::awaitingAdminReview()->where('user_id', $this->owner->id)->sole()->id);
        $this->assertDatabaseCount('photo_approval_runs', 0);
        Event::assertNotDispatched(TagsVerifiedByAdmin::class);
        Bus::assertNotDispatched(SendPhotoApprovalEmail::class);
        Bus::assertNotDispatched(ProcessPhotoApprovals::class);
    }

    public function test_page_skips_changed_or_ineligible_photos_without_substituting_a_new_row(): void
    {
        $this->backlog(20);
        $payload = $this->pagePayload();
        $ids = array_column($payload['photos'], 'id');
        $unseen = Photo::where('user_id', $this->owner->id)->whereNotIn('id', $ids)->sole();
        PhotoTag::where('photo_id', $ids[0])->update(['quantity' => 4]);
        Photo::whereKey($ids[1])->update(['is_public' => false]);
        Photo::whereKey($ids[2])->update(['five_hundred_square_filepath' => 'changed.jpg']);
        Photo::whereKey($ids[3])->update(['country_id' => Photo::factory()->create()->country_id]);
        $this->postJson("$this->url/page", $payload)->assertOk()->assertExactJson(['approved' => 16, 'skipped' => 4]);
        $this->assertSame(0, Photo::whereKey([$unseen->id, ...array_slice($ids, 0, 4)])
            ->where('verified', VerificationStatus::ADMIN_APPROVED->value)->count());
    }

    public function test_invalid_page_cannot_fall_back_to_approving_a_whole_user(): void
    {
        $this->backlog(1);
        $payload = $this->pagePayload();
        $item = $payload['photos'][0];
        $other = Photo::factory()->awaitingAdminReview()->create();
        $this->postJson("$this->url/page", ['user_id' => $this->owner->id])->assertUnprocessable();
        $oversized = PHP_INT_MAX.'0';
        $this->postJson("/api/admin/users/$oversized/photo-approvals/page", ['user_id' => $oversized] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson("$this->url/page", ['user_id' => $other->user_id] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        foreach ([[], [$item, $item], [['id' => $item['id']]], [$item, ['id' => $other->id] + $item],
            array_map(fn ($id) => ['id' => $id] + $item, range(1, 21))] as $invalid) {
            $this->postJson("$this->url/page", ['photos' => $invalid] + $payload)->assertUnprocessable();
        }
        Bus::fake([ProcessPhotoApprovals::class]);
        $this->confirm($this->preview(2));
        $this->postJson("$this->url/page", $payload)->assertConflict();
        $this->assertSame(2, Photo::awaitingAdminReview()->where('user_id', $this->owner->id)->count());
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
        foreach (['page', 'preview', "$id/confirm", "$id/resume", "$id/finish", "$id/retry-mail"] as $path) {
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

    #[TestWith(['Info@OpenLitterMap.com', 'info@openlittermap.com'])]
    #[TestWith([null, null])]
    #[TestWith(['', null])]
    #[TestWith(['invalid@8', null])]
    #[TestWith(['TEST@example.org', null])]
    #[TestWith(['blocked@example.org', null])]
    public function test_approval_email_copies_only_a_distinct_sendable_owner(?string $address, ?string $expectedCc): void
    {
        config(['mail.owner_email' => $address]);
        EmailSuppression::suppress('blocked@example.org', 'bounced', 'ses');
        Bus::fake([SendPhotoApprovalEmail::class]);
        $id = $this->preview();
        $this->confirm($id);
        (new SendPhotoApprovalEmail($id))->handle();

        Mail::assertSentCount(1);
        Mail::assertSent(PhotoApprovalsCompleted::class, function ($mail) use ($expectedCc) {
            $this->assertSame(['test@example.org'], array_column($mail->to, 'address'));
            $this->assertSame($expectedCc ? [$expectedCc] : [], array_column($mail->cc, 'address'));
            return true;
        });
    }

    public function test_suppressed_or_invalid_recipient_is_skipped_at_send_time(): void
    {
        config(['mail.owner_email' => 'info@openlittermap.com']);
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

    #[TestWith(['verify'])]
    #[TestWith(['approve-all'])]
    #[TestWith(['bulk run'])]
    public function test_approval_replaces_a_tile_left_over_from_before_the_photo_moved(string $path): void
    {
        Bus::fake([EvaluateUserAchievements::class]);
        $stale = app(ClusteringService::class)->computeTileKey($this->photo->lat + 1, $this->photo->lon);
        DB::table('photos')->where('id', $this->photo->id)->update(['tile_key' => $stale]);

        match ($path) {
            'verify' => $this->postJson('/api/admin/verify', ['photoId' => $this->photo->id])->assertOk(),
            'approve-all' => $this->postJson("/api/admin/users/{$this->owner->id}/approve-all")->assertOk(),
            'bulk run' => $this->confirm($this->preview()),
        };

        $tile = app(ClusteringService::class)->computeTileKey($this->photo->lat, $this->photo->lon);
        $this->assertNotEquals($stale, $tile);
        $this->assertSame(VerificationStatus::ADMIN_APPROVED, $this->photo->refresh()->verified);
        $this->assertEquals($tile, $this->photo->tile_key);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $tile]);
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

    public function test_admin_approval_of_a_public_photo_marks_no_tile(): void
    {
        $this->assertNotNull($this->photo->tile_key);
        DB::table('dirty_tiles')->delete();

        $this->postJson('/api/admin/verify', ['photoId' => $this->photo->id])->assertOk();

        $this->assertSame(VerificationStatus::ADMIN_APPROVED, $this->photo->fresh()->verified);
        $this->assertDatabaseCount('dirty_tiles', 0);
    }

    public function test_one_tile_uses_one_approval_update(): void
    {
        $this->backlog(99);
        $id = $this->preview(100);
        DB::enableQueryLog();
        try {
            $this->confirm($id);
            $updates = collect(DB::getQueryLog())->pluck('query')->filter(fn ($query) =>
                str_starts_with($query, 'update `photos`') && str_contains($query, 'verified')
            );
            $this->assertCount(1, $updates);
            $this->assertEquals(100, PhotoApprovalRun::find($id)->approved);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_backlog_finishes_in_batches_with_one_notification_and_recovers_a_lost_job(): void
    {
        // 237 photos: two full batches of 100 and a final batch of 37.
        $this->backlog(236);
        // Use an isolated Redis queue and consume serialized jobs in this process with fake mail.
        config(['queue.default' => 'redis', 'queue.connections.redis.queue' => 'approval-test-'.uniqid()]);
        $queue = Queue::connection('redis');
        $id = $this->preview(237);
        $this->confirm($id);
        $this->assertTrue($this->owner->fresh()->verification_required);
        for ($batch = 1; $batch <= 3; $batch++) {
            $job = $queue->pop();
            $this->assertSame(ProcessPhotoApprovals::class, $job?->resolveName());
            $job->fire();
            $this->assertSame(min($batch * 100, 237), PhotoApprovalRun::find($id)->approved);
            Mail::assertNothingSent();
            if ($batch === 1) {
                // A lost next job must be recoverable while other review requests remain usable.
                $queue->pop()->delete();
                DB::table('photo_approval_runs')->where('id', $id)->update(['updated_at' => now()->subMinutes(4)]);
                $this->artisan('photos:recover-approvals')->assertSuccessful();
                $this->getJson("/api/admin/photos?user_id={$this->owner->id}")
                    ->assertJsonPath('photos.total', 137)->assertJsonPath('approval_run.approved', 100);
            }
        }
        $this->assertDatabaseHas('photo_approval_runs', ['id' => $id, 'version' => 4, 'approved' => 237]);
        $this->assertEquals(254, $this->admin->fresh()->xp);
        Mail::assertNothingSent();
        $mail = $queue->pop();
        $this->assertSame(SendPhotoApprovalEmail::class, $mail?->resolveName());
        $mail->fire();
        Mail::assertSentCount(1);
        $this->assertSame(0, $queue->size());
    }
}
