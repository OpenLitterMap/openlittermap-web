<?php

namespace Tests\Feature\Api\Photos;

use App\Actions\Locations\ReverseGeocodeLocationAction;
use App\Enums\XpScore;
use App\Exceptions\GeocodingException;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Teams\TeamType;
use App\Models\Users\User;
use App\Services\Redis\RedisKeys;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\Doubles\Actions\Locations\FakeReverseGeocodingAction;
use Tests\TestCase;

class UploadPhotoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->swap(
            ReverseGeocodeLocationAction::class,
            (new FakeReverseGeocodingAction())->withAddress([
                'house_number' => '10735',
                'road' => 'Carlisle Pike',
                'city' => 'Latimore Township',
                'county' => 'Adams County',
                'state' => 'Pennsylvania',
                'postcode' => '17324',
                'country' => 'United States of America',
                'country_code' => 'us',
                'suburb' => 'unknown',
            ])
        );
    }

    public function test_geocoding_provider_rate_limit_allows_retry_without_orphaned_uploads(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');
        config(['services.location.secret' => 'test-only-geocode-key']);
        $handler = new MockHandler([
            new Response(429, ['Retry-After' => '12'], 'Too many requests'),
            new Response(200, [], '{"address":{"country_code":"ie","country":"Ireland"},"display_name":"Ireland"}'),
        ]);
        $this->swap(ReverseGeocodeLocationAction::class, new ReverseGeocodeLocationAction(
            new Client(['handler' => HandlerStack::create($handler)])
        ));
        $this->actingAs(User::factory()->create());
        $upload = fn () => $this->postJson('/api/v3/upload', [
            'photo' => UploadedFile::fake()->image('photo.jpg'),
            'lat' => 51.9, 'lon' => -8.5, 'date' => '2026-03-01 12:00:00',
        ]);

        $upload()->assertStatus(503)->assertHeader('Retry-After', '12')
            ->assertJsonPath('error', 'geocoding_failed')->assertDontSee('test-only-geocode-key');
        Storage::disk('s3')->assertDirectoryEmpty('/');
        Storage::disk('bbox')->assertDirectoryEmpty('/');
        $this->assertDatabaseCount('photos', 0);
        $upload()->assertOk()->assertJsonPath('country', 'Ireland');
        $this->assertDatabaseCount('photos', 1);
    }

    public function test_geocoding_no_match_does_not_request_a_retry(): void
    {
        $handler = new MockHandler([new Response(404)]);
        $this->swap(ReverseGeocodeLocationAction::class, new ReverseGeocodeLocationAction(
            new Client(['handler' => HandlerStack::create($handler)])
        ));

        $this->actingAs(User::factory()->create())->postJson('/api/v3/upload', [
            'photo' => UploadedFile::fake()->image('photo.jpg'),
            'lat' => 51.9, 'lon' => -8.5, 'date' => '2026-03-01 12:00:00',
        ])->assertStatus(422)->assertHeaderMissing('Retry-After')->assertJsonPath('error', 'geocoding_failed');
    }

    public function test_geocoding_provider_connection_error_does_not_expose_the_request_url(): void
    {
        $url = 'https://example.test/?key=test-only-geocode-key';
        $handler = new MockHandler([new ConnectException("Connection failed for $url", new Request('GET', $url))]);
        $action = new ReverseGeocodeLocationAction(new Client(['handler' => HandlerStack::create($handler)]));

        try {
            $action->run(51.9, -8.5);
            $this->fail('The failed request must not be cached as a location.');
        } catch (GeocodingException $e) {
            $this->assertStringNotContainsString('test-only-geocode-key', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertSame(30, $e->retryAfter);
            $this->assertSame(3, $handler->getLastOptions()['connect_timeout']);
            $this->assertSame(10, $handler->getLastOptions()['timeout']);
        }
    }

    public function test_web_upload_returns_photo_id(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => true]);

        // Web route uses auth:api,web — web guard works
        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ]);

        $response->assertOk();
        $response->assertJsonStructure([
            'success', 'photo_id', 'lat', 'lon',
            'city', 'state', 'country', 'display_name',
            'xp_awarded', 'user_xp_total',
        ]);

        $photoId = $response->json('photo_id');
        $this->assertDatabaseHas('photos', [
            'id' => $photoId,
            'user_id' => $user->id,
            'platform' => 'web',
        ]);

        $this->assertEquals(XpScore::Upload->xp(), $response->json('xp_awarded'));
        $this->assertEquals(XpScore::Upload->xp(), $user->fresh()->xp);
        $this->assertNotNull($response->json('city'));
        $this->assertNotNull($response->json('state'));
        $this->assertNotNull($response->json('country'));
    }

    public function test_upload_attaches_photo_to_active_team(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $teamType = TeamType::create(['team' => 'community', 'price' => 0]);
        $team = Team::factory()->create(['type_id' => $teamType->id]);

        $user = User::factory()->create([
            'active_team' => $team->id,
            'picked_up' => true,
        ]);
        $team->users()->attach($user->id);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ]);

        $response->assertOk();

        $photo = Photo::find($response->json('photo_id'));
        $this->assertEquals($team->id, $photo->team_id);
    }

    public function test_upload_without_active_team_has_null_team_id(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['active_team' => null, 'picked_up' => true]);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ]);

        $response->assertOk();

        $photo = Photo::find($response->json('photo_id'));
        $this->assertNull($photo->team_id);
    }

    public function test_web_upload_duplicate_returns_existing_id_idempotently(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => true]);
        $file = new UploadedFile(
            storage_path('framework/testing/img_with_exif.JPG'),
            'photo.jpg',
            'image/jpeg',
            null,
            true
        );

        // First upload succeeds
        $first = $this->actingAs($user)->postJson('/api/v3/upload', ['photo' => $file]);
        $first->assertOk();
        $photoId = $first->json('photo_id');

        // Second upload of same photo (same EXIF datetime) returns the existing id
        $second = $this->actingAs($user)->postJson('/api/v3/upload', ['photo' => $file]);
        $second->assertOk();
        $second->assertJson([
            'success' => true,
            'photo_id' => $photoId,
            'already_uploaded' => true,
            'tagged' => false,
            'xp_awarded' => 0,
        ]);

        // Pure lookup: no second photo row created
        $this->assertEquals(1, Photo::where('user_id', $user->id)->count());
    }

    // ---------------------------------------------------------------
    // Mobile upload (explicit coordinates)
    // ---------------------------------------------------------------

    public function test_mobile_upload_with_explicit_coordinates(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => true]);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 40.053,
            'lon' => -77.154,
            'date' => '2026-03-01 12:00:00',
        ]);

        $response->assertOk();
        $response->assertJsonStructure(['success', 'photo_id']);

        $photo = Photo::find($response->json('photo_id'));
        $this->assertEquals(40.053, $photo->lat);
        $this->assertEquals(-77.154, $photo->lon);
        $this->assertEquals('mobile', $photo->platform);
    }

    public function test_mobile_upload_with_unix_timestamp(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => true]);
        $timestamp = now()->timestamp;

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 51.8754,
            'lon' => -8.5138,
            'date' => $timestamp,
        ]);

        $response->assertOk();

        $photo = Photo::find($response->json('photo_id'));
        $this->assertEquals($timestamp, $photo->datetime->timestamp);
    }

    public function test_mobile_upload_with_picked_up(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => false]);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 40.053,
            'lon' => -77.154,
            'date' => '2026-03-01 14:00:00',
            'picked_up' => true,
        ]);

        $response->assertOk();

        $photo = Photo::find($response->json('photo_id'));
        // picked_up=true → remaining=false
        $this->assertFalse((bool) $photo->remaining);
    }

    public function test_mobile_upload_rejects_zero_coordinates(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 0,
            'lon' => 0,
            'date' => '2026-03-01 12:00:00',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('lat');
    }

    public function test_mobile_upload_duplicate_by_explicit_date_returns_existing_id(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['xp' => 0]);
        $date = '2026-03-01 15:30:00';

        // First upload
        $first = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 40.053,
            'lon' => -77.154,
            'date' => $date,
        ]);
        $first->assertOk();
        $photoId = $first->json('photo_id');
        $xpAfterFirst = $user->fresh()->xp;

        // Second upload with same date returns the existing id, no new XP/photo
        $second = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 40.053,
            'lon' => -77.154,
            'date' => $date,
        ]);
        $second->assertOk();
        $second->assertJson([
            'success' => true,
            'photo_id' => $photoId,
            'already_uploaded' => true,
            'tagged' => false,
        ]);

        // Q6: duplicate awards no further XP and creates no second row
        $this->assertEquals($xpAfterFirst, $user->fresh()->xp);
        $this->assertEquals(1, Photo::where('user_id', $user->id)->count());
    }

    public function test_duplicate_upload_reports_tagged_true_when_photo_has_summary(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => true]);
        $date = '2026-03-02 09:00:00';

        $payload = [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 40.053,
            'lon' => -77.154,
            'date' => $date,
        ];

        $first = $this->actingAs($user)->postJson('/api/v3/upload', $payload);
        $first->assertOk();

        // Simulate the photo already being tagged (summary present)
        Photo::find($first->json('photo_id'))->update(['summary' => ['totals' => ['litter' => 1]]]);

        $second = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
            'lat' => 40.053,
            'lon' => -77.154,
            'date' => $date,
        ]);
        $second->assertOk();
        $second->assertJson(['already_uploaded' => true, 'tagged' => true]);
    }

    // ---------------------------------------------------------------
    // User photos per_page parameter
    // ---------------------------------------------------------------

    public function test_user_photos_per_page_parameter(): void
    {
        $user = User::factory()->create();

        // Create 15 photos
        Photo::factory()->count(15)->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)->getJson('/api/v3/user/photos?per_page=50');

        $response->assertOk();
        $this->assertEquals(50, $response->json('pagination.per_page'));
        $this->assertCount(15, $response->json('photos')); // All 15 fit in one page
    }

    public function test_user_photos_per_page_capped_at_100(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/api/v3/user/photos?per_page=500');

        $response->assertOk();
        $this->assertEquals(100, $response->json('pagination.per_page'));
    }

    public function test_user_photos_default_per_page_is_8(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/api/v3/user/photos');

        $response->assertOk();
        $this->assertEquals(8, $response->json('pagination.per_page'));
    }

    // ---------------------------------------------------------------
    // Upload XP and enriched response
    // ---------------------------------------------------------------

    public function test_upload_awards_correct_xp(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['xp' => 100, 'picked_up' => true]);

        $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ])->assertOk();

        $this->assertEquals(100 + XpScore::Upload->xp(), $user->fresh()->xp);
    }

    public function test_upload_writes_metrics_for_leaderboard(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['xp' => 50, 'picked_up' => true]);

        $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ])->assertOk();

        // Upload writes to metrics table so user appears on time-filtered leaderboards
        $this->assertDatabaseHas('metrics', [
            'timescale' => 0, // all-time
            'location_type' => 0,
            'location_id' => 0,
            'user_id' => $user->id,
            'xp' => XpScore::Upload->xp(),
            'uploads' => 1,
        ]);
    }

    public function test_upload_returns_location_data(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => true]);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ]);

        $response->assertOk();
        $this->assertIsFloat($response->json('lat'));
        $this->assertIsFloat($response->json('lon'));
        $this->assertIsString($response->json('city'));
        $this->assertIsString($response->json('state'));
        $this->assertIsString($response->json('country'));
    }

    public function test_duplicate_upload_response_shape(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $user = User::factory()->create(['picked_up' => true]);
        $file = new UploadedFile(
            storage_path('framework/testing/img_with_exif.JPG'),
            'photo.jpg',
            'image/jpeg',
            null,
            true
        );

        // First upload succeeds
        $this->actingAs($user)->postJson('/api/v3/upload', ['photo' => $file])->assertOk();

        // Second upload returns the idempotent duplicate contract
        $response = $this->actingAs($user)->postJson('/api/v3/upload', ['photo' => $file]);
        $response->assertOk();
        $response->assertJsonStructure([
            'success', 'photo_id', 'already_uploaded', 'tagged',
        ]);
    }

    // ---------------------------------------------------------------
    // Upload metrics gate: school vs private-by-choice
    // ---------------------------------------------------------------

    public function test_school_team_photo_defers_upload_xp(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $schoolType = TeamType::firstOrCreate(
            ['team' => 'school'],
            ['team' => 'school']
        );

        $team = Team::factory()->create([
            'type_id' => $schoolType->id,
            'type_name' => 'school',
        ]);

        $user = User::factory()->create([
            'active_team' => $team->id,
            'picked_up' => true,
        ]);
        $team->users()->attach($user->id);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ]);

        $response->assertOk();

        // School photos defer XP — no immediate award
        $this->assertEquals(0, $response->json('xp_awarded'));
        $this->assertEquals(0, $user->fresh()->xp);

        // Photo should be private
        $photo = Photo::find($response->json('photo_id'));
        $this->assertFalse((bool) $photo->is_public);
    }

    // ---------------------------------------------------------------
    // public_photos user default
    // ---------------------------------------------------------------

    public function test_upload_uses_user_public_photos_default(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');
        $user = User::factory()->create(['picked_up' => true, 'public_photos' => false]);
        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(storage_path('framework/testing/img_with_exif.JPG'), 'photo.jpg', 'image/jpeg', null, true),
        ]);
        $response->assertOk();
        $photo = Photo::find($response->json('photo_id'));
        $this->assertFalse((bool) $photo->is_public);
    }

    public function test_upload_request_is_public_overrides_user_default(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');
        $user = User::factory()->create(['picked_up' => true, 'public_photos' => false]);
        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(storage_path('framework/testing/img_with_exif.JPG'), 'photo.jpg', 'image/jpeg', null, true),
            'is_public' => true,
        ]);
        $response->assertOk();
        $photo = Photo::find($response->json('photo_id'));
        $this->assertTrue((bool) $photo->is_public);
    }

    public function test_school_team_overrides_user_public_photos_true(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');
        $schoolType = TeamType::firstOrCreate(['team' => 'school'], ['team' => 'school']);
        $team = Team::factory()->create(['type_id' => $schoolType->id, 'type_name' => 'school']);
        $user = User::factory()->create(['active_team' => $team->id, 'picked_up' => true, 'public_photos' => true]);
        $team->users()->attach($user->id);
        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(storage_path('framework/testing/img_with_exif.JPG'), 'photo.jpg', 'image/jpeg', null, true),
        ]);
        $response->assertOk();
        $photo = Photo::find($response->json('photo_id'));
        $this->assertFalse((bool) $photo->is_public);
        $this->assertEquals(0, $response->json('xp_awarded'));
    }

    public function test_user_leaving_school_team_uses_own_default(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');
        $user = User::factory()->create(['active_team' => null, 'picked_up' => true, 'public_photos' => false]);
        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(storage_path('framework/testing/img_with_exif.JPG'), 'photo.jpg', 'image/jpeg', null, true),
        ]);
        $response->assertOk();
        $photo = Photo::find($response->json('photo_id'));
        $this->assertFalse((bool) $photo->is_public);
        $this->assertEquals(\App\Enums\XpScore::Upload->xp(), $response->json('xp_awarded'));
    }

    public function test_upload_succeeds_when_geocoding_returns_no_state_or_city(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        // Override with an address that has no state or city keys
        $this->swap(
            ReverseGeocodeLocationAction::class,
            (new FakeReverseGeocodingAction())->withAddress([
                'country' => 'Maldives',
                'country_code' => 'mv',
            ])
        );

        $user = User::factory()->create(['picked_up' => true]);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ]);

        $response->assertOk();

        $photo = Photo::find($response->json('photo_id'));
        $this->assertNotNull($photo);
        $this->assertNotNull($photo->country_id);
        $this->assertNull($photo->state_id);
        $this->assertNull($photo->city_id);
    }

    public function test_non_school_team_photo_gets_immediate_upload_xp(): void
    {
        Storage::fake('s3');
        Storage::fake('bbox');

        $communityType = TeamType::firstOrCreate(
            ['team' => 'community'],
            ['team' => 'community', 'price' => 0]
        );

        $team = Team::factory()->create([
            'type_id' => $communityType->id,
            'type_name' => 'community',
        ]);

        $user = User::factory()->create([
            'active_team' => $team->id,
            'picked_up' => true,
        ]);
        $team->users()->attach($user->id);

        $response = $this->actingAs($user)->postJson('/api/v3/upload', [
            'photo' => new UploadedFile(
                storage_path('framework/testing/img_with_exif.JPG'),
                'photo.jpg',
                'image/jpeg',
                null,
                true
            ),
        ]);

        $response->assertOk();

        // Community team photos get immediate XP
        $this->assertEquals(XpScore::Upload->xp(), $response->json('xp_awarded'));
        $this->assertEquals(XpScore::Upload->xp(), $user->fresh()->xp);

        // Photo should be public
        $photo = Photo::find($response->json('photo_id'));
        $this->assertTrue((bool) $photo->is_public);
    }
}
