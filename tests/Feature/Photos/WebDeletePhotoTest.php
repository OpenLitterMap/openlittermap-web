<?php

namespace Tests\Feature\Photos;

use App\Actions\Photos\DeletePhotoAction;
use App\Jobs\DeletePhotoFiles;
use App\Models\Photo;
use App\Models\Users\User;
use App\Services\Metrics\MetricsService;
use App\Services\Redis\RedisKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WebDeletePhotoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
        Storage::fake('bbox');
    }

    public function test_cleanup_retry_completes_after_partial_storage_failure_without_a_photo_row(): void
    {
        Storage::disk('bbox')->put('preview.jpg', 'preview');
        $job = new DeletePhotoFiles('already-removed.jpg', 'preview.jpg');
        $job->handle(app(DeletePhotoAction::class));
        $job->handle(app(DeletePhotoAction::class));
        Storage::disk('bbox')->assertMissing('preview.jpg');
    }

    public function test_delayed_metrics_do_not_invalidate_an_owner_deletion(): void
    {
        $owner = User::factory()->create();
        $photo = Photo::factory()->for($owner)->awaitingAdminReview()->create(['xp' => 5]);
        $revision = $this->actingAs($owner)->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $this->travel(3)->seconds();
        app(MetricsService::class)->processPhoto($photo);
        $this->postJson('/api/profile/photos/delete', ['photoid' => $photo->id, 'revision' => $revision])->assertOk();
        $this->assertDatabaseMissing('photos', ['id' => $photo->id]);
    }

    public function test_row_failure_rolls_back_metrics_and_leaves_files_for_retry(): void
    {
        $user = User::factory()->create(['xp' => 0]);
        $photo = Photo::factory()->for($user)->awaitingAdminReview()->create(['xp' => 10]);
        app(MetricsService::class)->processPhoto($photo);
        Storage::disk('s3')->put($photo->filename, 'original');
        $xp = $user->refresh()->xp;
        $stats = RedisKeys::stats(RedisKeys::user($user->id));
        $this->assertGreaterThan(0, $xp);
        $this->assertEquals($xp, Redis::hGet($stats, 'xp'));

        $fail = true;
        Photo::deleting(function (Photo $deleting) use ($photo, &$fail): void {
            if ($fail && $deleting->is($photo)) {
                throw new \RuntimeException('Simulated row delete failure');
            }
        });
        $this->actingAs($user)->postJson('/api/profile/photos/delete', ['photoid' => $photo->id])->assertStatus(500);
        $this->assertEquals($xp, $user->refresh()->xp);
        $this->assertEquals($xp, Redis::hGet($stats, 'xp'));
        Storage::disk('s3')->assertExists($photo->filename);

        $fail = false;
        $this->postJson('/api/profile/photos/delete', ['photoid' => $photo->id])->assertOk();
        $this->assertEquals(0, $user->refresh()->xp);
        $this->assertEquals(0, (int) Redis::hGet($stats, 'xp'));
    }

    public function test_storage_failure_after_commit_only_retries_file_cleanup(): void
    {
        Queue::fake([DeletePhotoFiles::class]);
        $owner = User::factory()->create(['xp' => 50]);
        $photo = Photo::factory()->for($owner)->create(['processed_at' => now(), 'processed_xp' => 20]);
        $level = DB::transactionLevel();
        $cleanupLevel = null;
        $this->partialMock(DeletePhotoAction::class)->shouldReceive('deleteFiles')->once()->andReturnUsing(function () use (&$cleanupLevel): void {
            $cleanupLevel = DB::transactionLevel();
            throw new \RuntimeException('Storage offline');
        });
        $this->actingAs($owner)->postJson('/api/profile/photos/delete', ['photoid' => $photo->id])->assertOk();
        $this->assertDatabaseMissing('photos', ['id' => $photo->id]);
        $this->assertSame($level, $cleanupLevel);
        Queue::assertPushed(DeletePhotoFiles::class, fn ($job) => $job->filename === $photo->filename);
        $this->postJson('/api/profile/photos/delete', ['photoid' => $photo->id])->assertNotFound();
        $this->assertEquals(30, $owner->refresh()->xp);
    }

    public function test_user_can_delete_own_photo_via_profile(): void
    {
        $user = User::factory()->create();

        // Put files on fake S3/bbox disks
        $filepath = '2026/01/01/test-image.jpg';
        Storage::disk('s3')->put($filepath, 'photo-content');
        Storage::disk('bbox')->put($filepath, 'photo-content');

        $photo = Photo::factory()->create([
            'user_id' => $user->id,
            'filename' => $filepath,
            'five_hundred_square_filepath' => $filepath,
        ]);

        $this->actingAs($user)
            ->post('/api/profile/photos/delete', ['photoid' => $photo->id])
            ->assertOk();

        $this->assertDatabaseMissing('photos', ['id' => $photo->id]);

        Storage::disk('s3')->assertMissing($filepath);
        Storage::disk('bbox')->assertMissing($filepath);
    }

    public function test_user_cannot_delete_another_users_photo(): void
    {
        $owner = User::factory()->create();
        $photo = Photo::factory()->create(['user_id' => $owner->id]);

        $anotherUser = User::factory()->create();

        $this->actingAs($anotherUser)
            ->post('/api/profile/photos/delete', ['photoid' => $photo->id])
            ->assertForbidden();

        $this->assertDatabaseHas('photos', ['id' => $photo->id, 'deleted_at' => null]);
    }

    public function test_delete_decrements_user_xp(): void
    {
        $user = User::factory()->create(['xp' => 50]);
        $photo = Photo::factory()->create([
            'user_id' => $user->id,
            'processed_at' => now(),
            'processed_xp' => 20,
            'processed_tags' => json_encode(['objects' => [1 => 3]]),
        ]);

        $this->actingAs($user)
            ->post('/api/profile/photos/delete', ['photoid' => $photo->id])
            ->assertOk();

        $user->refresh();
        $this->assertEquals(30, $user->xp);
    }

    public function test_delete_unprocessed_photo_does_not_decrement_xp(): void
    {
        $user = User::factory()->create(['xp' => 5]);
        $photo = Photo::factory()->create([
            'user_id' => $user->id,
            'processed_at' => null,
        ]);

        $this->actingAs($user)
            ->post('/api/profile/photos/delete', ['photoid' => $photo->id])
            ->assertOk();

        $user->refresh();
        $this->assertEquals(5, $user->xp);
    }

    public function test_processed_photo_is_hard_deleted_with_metrics_reversed(): void
    {
        $user = User::factory()->create(['xp' => 10]);
        $photo = Photo::factory()->create([
            'user_id' => $user->id,
            'processed_at' => now(),
            'processed_xp' => 3,
            'processed_tags' => json_encode(['objects' => ['butts' => 1]]),
        ]);

        $this->actingAs($user)
            ->post('/api/profile/photos/delete', ['photoid' => $photo->id])
            ->assertOk();

        $this->assertDatabaseMissing('photos', ['id' => $photo->id]);
        $this->assertNull(Photo::withTrashed()->find($photo->id));

        $user->refresh();
        $this->assertEquals(7, $user->xp);
    }

    public function test_unprocessed_photo_is_hard_deleted(): void
    {
        $user = User::factory()->create();
        $photo = Photo::factory()->create([
            'user_id' => $user->id,
            'processed_at' => null,
        ]);

        $this->actingAs($user)
            ->post('/api/profile/photos/delete', ['photoid' => $photo->id])
            ->assertOk();

        $this->assertDatabaseMissing('photos', ['id' => $photo->id]);
        $this->assertNull(Photo::withTrashed()->find($photo->id));
    }

    public function test_photo_tags_are_cascade_deleted(): void
    {
        $user = User::factory()->create();
        $photo = Photo::factory()->create(['user_id' => $user->id]);

        // Create a photo_tag manually
        \DB::table('photo_tags')->insert([
            'photo_id' => $photo->id,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('photo_tags', ['photo_id' => $photo->id]);

        $this->actingAs($user)
            ->post('/api/profile/photos/delete', ['photoid' => $photo->id])
            ->assertOk();

        $this->assertDatabaseMissing('photos', ['id' => $photo->id]);
        $this->assertDatabaseMissing('photo_tags', ['photo_id' => $photo->id]);
    }
}
