<?php

namespace Tests\Feature\Tags;

use App\Events\Littercoin\LittercoinMined;
use App\Events\TagsVerifiedByAdmin;
use App\Jobs\EvaluateUserAchievements;
use App\Listeners\Littercoin\RewardLittercoin;
use App\Models\Littercoin;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Photo;
use App\Models\Users\User;
use App\Services\Redis\RedisKeys;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LittercoinProgressTest extends TestCase
{
    private User $admin;
    private User $owner;
    private Photo $photo;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create()->assignRole('superadmin');
        $this->owner = User::factory()->create(['verification_required' => true]);
        $this->photo = Photo::factory()->awaitingAdminReview()->create(['user_id' => $this->owner->id]);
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

        // Clearing and tagging again is a new contribution, so the same photo can earn a second coin.
        $this->putJson('/api/v3/tags', ['photo_id' => $photo->id, 'tags' => []])->assertOk();
        Redis::hset($key, 'littercoin_progress', 99);
        $this->postJson('/api/v3/tags', $payload)->assertOk();
        $this->assertSame(0, $this->owner->littercoin_progress);
        $this->assertDatabaseCount('littercoins', 2);
        Event::assertDispatchedTimes(LittercoinMined::class, 2);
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

    public function test_retry_after_a_failed_coin_write_still_awards_when_another_contribution_arrived(): void
    {
        Event::fake([LittercoinMined::class]);
        $event = fn (Photo $photo) => new TagsVerifiedByAdmin($photo->id, $this->owner->id, $photo->country_id, null, rewardEligible: true);
        $other = $event(Photo::factory()->create(['user_id' => $this->owner->id]));
        $listener = new RewardLittercoin();
        Redis::hset(RedisKeys::stats(RedisKeys::user($this->owner->id)), 'littercoin_progress', 99);
        $fail = true;
        Littercoin::creating(function () use (&$fail, $listener, $other): void {
            if ($fail) {
                $fail = false;
                // Another worker records a contribution between the increment and the failed write.
                $listener->handle($other);
                throw new \RuntimeException('Coin write failed');
            }
        });

        try {
            $listener->handle($event($this->photo));
            $this->fail('The first write should fail.');
        } catch (\RuntimeException) {
        }
        $listener->handle($event($this->photo));

        $this->assertSame(1, Littercoin::count());
        $this->assertSame(1, $this->owner->littercoin_progress);
        Event::assertDispatchedTimes(LittercoinMined::class, 1);
    }
}
