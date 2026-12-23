<?php

namespace Tests\Feature\Admin;

use App\Enums\VerificationStatus;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Photo;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminReviewOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $regularUser;
    protected Country $country;
    protected Country $countryB;
    protected State $state;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->country = Country::factory()->create(['shortcode' => 'IE', 'country' => 'Ireland']);
        $this->countryB = Country::factory()->create(['shortcode' => 'US', 'country' => 'United States']);
        $this->state = State::factory()->create([
            'country_id' => $this->country->id,
            'state' => 'Cork',
        ]);

        $this->admin = User::factory()->create();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin->assignRole('admin');

        $this->regularUser = User::factory()->create();
    }

    private function createPendingPhoto(array $overrides = []): Photo
    {
        return Photo::factory()->awaitingAdminReview()->create($overrides + [
            'user_id' => $this->regularUser->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
        ]);
    }

    public function test_review_overview_counts_only_eligible_photos_and_uses_utc_age_boundaries(): void
    {
        $this->regularUser->update(['verification_required' => false]);
        $this->admin->update(['verification_required' => true]);
        $this->travelTo(now('UTC')->setDate(2026, 12, 18)->setTime(12, 0));
        foreach ([0, 1, 6, 7, 29, 30, 89, 90] as $days) {
            $this->createPendingPhoto(['created_at' => now('UTC')->subDays($days)->startOfDay()]);
        }
        $this->createPendingPhoto([
            'country_id' => $this->countryB->id, 'user_id' => $this->admin->id,
            'created_at' => '2026-12-17 23:59:59', 'verified' => VerificationStatus::UNVERIFIED,
        ]);
        $optedOut = User::factory()->create(['prevent_others_tagging_my_photos' => true]);
        $this->createPendingPhoto(['user_id' => $optedOut->id]);
        $this->createPendingPhoto(['is_public' => false]);
        $this->createPendingPhoto(['summary' => null]);
        $this->createPendingPhoto(['verified' => VerificationStatus::ADMIN_APPROVED]);
        $this->createPendingPhoto()->delete();

        $result = $this->actingAsAdmin($this->admin)->getJson('/api/admin/review-overview')
            ->assertOk()->assertJsonPath('total_pending', 9)->assertJsonPath('total', 9)
            ->assertJsonPath('people', 2)->assertJsonPath('ages.1.date_from', '2026-12-12')
            ->assertJsonPath('ages.1.date_to', '2026-12-17')
            ->assertJsonPath('contributors.0.id', $this->regularUser->id)
            ->assertJsonPath('contributors.0.is_trusted', true)
            ->assertJsonPath('contributors.1.is_trusted', false)
            ->assertJsonMissingPath('contributors.0.verification_required')
            ->assertJsonMissingPath('contributors.0.email')
            ->assertJsonPath('locations.0.name', 'Ireland')->json();
        $this->assertSame(['Today', '1–6 days', '7–29 days', '30–89 days', '90+ days'], array_column($result['ages'], 'label'));
        $this->assertSame([1, 3, 2, 2, 1], array_column($result['ages'], 'total'));
        $this->assertEquals([1, 8, 0, 0], array_column($result['bands'], 'total'));

        $this->getJson('/api/admin/review-overview?country_id='.$this->countryB->id)
            ->assertOk()->assertJsonPath('locations.0.id', null)->assertJsonPath('locations.0.total', 1);
    }

    public function test_overview_selection_agrees_with_queue_and_preserves_global_backlog_bands(): void
    {
        $photo = $this->createPendingPhoto();
        $this->createPendingPhoto(['country_id' => $this->countryB->id]);
        $query = '?country_id='.$photo->country_id.'&state_id='.$photo->state_id.'&user_id='.$photo->user_id;
        $matches = $this->actingAsAdmin($this->admin)->getJson('/api/admin/photos'.$query)->json('photos.total');
        $this->getJson('/api/admin/review-overview'.$query)
            ->assertOk()->assertJsonPath('total', $matches)->assertJsonPath('total_pending', 2)
            ->assertJsonPath('bands.1.total', 1)->assertJsonPath('locations.0.name', 'Cork');
        $this->getJson('/api/admin/review-overview?state_id='.$photo->state_id)->assertUnprocessable();
    }

    public function test_overview_requires_admin_and_handles_an_empty_queue(): void
    {
        $url = '/api/admin/review-overview';
        $this->actingAs($this->regularUser)->getJson($url)->assertForbidden();
        Role::firstOrCreate(['name' => 'helper', 'guard_name' => 'web']);
        $this->regularUser->assignRole('helper');
        $this->actingAs($this->regularUser)->getJson($url)->assertForbidden();
        $this->actingAsAdmin($this->admin)->getJson($url)->assertOk()
            ->assertJsonPath('total', 0)->assertJsonPath('people', 0)
            ->assertJsonPath('locations', [])->assertJsonPath('contributors', []);
    }

    public function test_future_upload_days_and_missing_dates_are_distinct(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 18)->setTime(12, 0));
        $this->createPendingPhoto(['created_at' => '2026-12-18 23:59:59']);
        $this->createPendingPhoto(['created_at' => '2026-12-19 00:00:00']);
        $this->createPendingPhoto(['created_at' => null]);

        $this->actingAsAdmin($this->admin)->getJson('/api/admin/review-overview')
            ->assertOk()->assertJsonPath('total', 3)->assertJsonPath('ages.0.total', 1)
            ->assertJsonPath('future', 1)->assertJsonPath('undated', 1);
    }

    public function test_all_contributors_are_ranked_by_matching_count_then_id(): void
    {
        $users = User::factory()->count(11)->create();
        $ids = $users->modelKeys();
        foreach ($ids as $id) {
            $this->createPendingPhoto(['user_id' => $id]);
        }
        $this->createPendingPhoto(['user_id' => $ids[10]]);

        $result = $this->actingAsAdmin($this->admin)->getJson('/api/admin/review-overview')
            ->assertOk()->assertJsonPath('people', 11)->assertJsonCount(11, 'contributors')
            ->assertJsonPath('contributors.10.username', $users[9]->username)
            ->assertJsonPath('bands.0.people', 10)->assertJsonPath('bands.1.people', 1)
            ->assertJsonPath('bands.1.label', '2–10')->json();
        $this->assertSame([$ids[10], ...array_slice($ids, 0, 10)], array_column($result['contributors'], 'id'));

        $this->createPendingPhoto(['user_id' => $this->admin->id, 'country_id' => $this->countryB->id]);
        $this->getJson('/api/admin/review-overview?include_total=0&country_id='.$this->country->id)
            ->assertOk()->assertJsonPath('contributors', $result['contributors'])
            ->assertJsonPath('total', 12)->assertJsonPath('total_pending', null)
            ->assertJsonPath('bands', $result['bands']);
    }

    public function test_date_and_contributor_filters_apply_to_state_drill_down_and_age_ranges(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 18)->setTime(12, 0));
        $match = ['created_at' => '2026-12-12 00:00:00'];
        $this->createPendingPhoto($match);
        $this->createPendingPhoto(['created_at' => '2026-12-11 23:59:59']);
        $this->createPendingPhoto(['created_at' => '2026-12-13 00:00:00']);
        $this->createPendingPhoto($match + ['user_id' => $this->admin->id]);
        $this->createPendingPhoto($match + ['country_id' => $this->countryB->id]);
        $this->createPendingPhoto(['created_at' => '2026-12-12 17:30:00', 'state_id' => null]);

        $query = "?country_id={$this->country->id}&user_id={$this->regularUser->id}&date_from=2026-12-12&date_to=2026-12-12";
        $this->actingAsAdmin($this->admin)->getJson('/api/admin/review-overview'.$query)
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('ages.1.total', 2)
            ->assertJsonPath('contributors.0.oldest', '2026-12-12 00:00:00')
            ->assertJsonPath('contributors.0.latest', '2026-12-12 17:30:00')
            ->assertJsonCount(2, 'locations')->assertJsonFragment(['name' => 'Cork', 'total' => 1]);
        $query .= '&state_id='.$this->state->id;
        $this->getJson('/api/admin/review-overview'.$query)->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('ages.1.total', 1)->assertJsonPath('ages.2.total', 0);
        $this->getJson('/api/admin/photos'.$query)->assertOk()->assertJsonPath('photos.total', 1);
    }

    public function test_unknown_location_rows_open_exactly_the_matching_queue(): void
    {
        $this->createPendingPhoto();
        $unknown = $this->createPendingPhoto(['country_id' => null]);
        $noState = $this->createPendingPhoto(['state_id' => null]);
        $foreign = State::factory()->create(['country_id' => $this->countryB->id]);
        $mismatch = $this->createPendingPhoto(['state_id' => $foreign->id]);

        $this->actingAsAdmin($this->admin);
        foreach ([
            'missing_location=country' => [$unknown->id],
            "country_id={$this->country->id}&missing_location=state" => [$noState->id, $mismatch->id],
        ] as $query => $ids) {
            $this->getJson('/api/admin/review-overview?'.$query)->assertOk()
                ->assertJsonPath('total', count($ids))->assertJsonCount(1, 'locations')
                ->assertJsonPath('locations.0.id', null)->assertJsonPath('locations.0.total', count($ids));
            $rows = $this->getJson('/api/admin/photos?'.$query)->assertOk()->json('photos.data');
            $this->assertEqualsCanonicalizing($ids, array_column($rows, 'id'));
        }
    }

    public function test_empty_optional_filters_are_ignored_and_conflicting_locations_rejected(): void
    {
        $this->createPendingPhoto();
        $this->actingAsAdmin($this->admin);
        $country = $this->country->id;
        foreach (['/api/admin/photos', '/api/admin/review-overview'] as $url) {
            $this->getJson($url.'?country_id=&state_id=&date_from=&date_to=&user_id=&photo_id=&missing_location=')
                ->assertOk()->assertJsonPath($url === '/api/admin/photos' ? 'photos.total' : 'total', 1);
            foreach ([
                'missing_location=city', 'missing_location=state', 'country_id=999999',
                "missing_location=country&country_id=$country",
                "missing_location=state&country_id=$country&state_id={$this->state->id}",
            ] as $query) {
                $this->getJson($url.'?'.$query)->assertUnprocessable();
            }
        }
    }
}
