<?php

namespace Tests\Feature\Map\Points;

use Tests\TestCase;
use App\Services\Clustering\ClusteringService;
use App\Enums\CategoryKey;
use App\Enums\VerificationStatus;
use App\Models\Photo;
use App\Models\Users\User;
use App\Models\Teams\Team;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\BrandList;
use App\Models\Litter\Tags\CustomTagNew;
use App\Models\Litter\Tags\Materials;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Litter\Tags\PhotoTagExtraTags;
use Database\Seeders\Tags\GenerateTagsSeeder;
use Database\Seeders\Tags\GenerateBrandsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class PointsTest extends TestCase
{
    use RefreshDatabase;

    private $endpoint = '/api/points';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // Seed the database with tags and brands
        $this->seed([
            GenerateTagsSeeder::class,
            GenerateBrandsSeeder::class
        ]);

        // Ensure any existing photos have correct geom values
        // This handles any photos created before triggers were set up
        DB::statement("
            UPDATE photos
            SET geom = ST_SRID(POINT(lon, lat), 4326)
            WHERE lon IS NOT NULL AND lat IS NOT NULL
        ");
    }

    #[Test]
    public function it_returns_geojson_feature_collection(): void
    {
        // Create test photo
        $photo = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.420,
            'verified' => 2,
            'datetime' => '2024-06-15 10:00:00',
            'model' => 'iphone',
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => [
                    'left' => 4.400,
                    'bottom' => 52.140,
                    'right' => 4.440,
                    'top' => 52.150
                ]
            ]));

        $response->assertOk()
            ->assertJsonStructure([
                'type',
                'features' => [
                    '*' => [
                        'type',
                        'geometry' => ['type', 'coordinates'],
                        'properties'
                    ]
                ],
                'meta' => ['total', 'per_page', 'page']
            ])
            ->assertJson([
                'type' => 'FeatureCollection'
            ]);
    }

    #[Test]
    public function it_returns_coordinates_in_correct_geojson_order(): void
    {
        // Create photo with known coordinates
        $photo = Photo::factory()->create([
            'lat' => 52.3676,
            'lon' => 4.9041,
            'verified' => 2,
            'datetime' => now()
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => [
                    'left' => 4.9,
                    'bottom' => 52.36,
                    'right' => 4.91,
                    'top' => 52.37
                ]
            ]));

        $response->assertOk();

        $feature = $response->json('features.0');

        // GeoJSON spec requires [longitude, latitude] order
        $this->assertEquals(4.9041, $feature['geometry']['coordinates'][0]);
        $this->assertEquals(52.3676, $feature['geometry']['coordinates'][1]);
    }

    #[Test]
    public function it_filters_photos_by_bounding_box(): void
    {
        // Create photos inside and outside bbox
        $inside1 = Photo::factory()->create(['lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $inside2 = Photo::factory()->create(['lat' => 52.146, 'lon' => 4.421, 'datetime' => now()]);
        $outside1 = Photo::factory()->create(['lat' => 52.160, 'lon' => 4.420, 'datetime' => now()]); // North
        $outside2 = Photo::factory()->create(['lat' => 52.145, 'lon' => 4.450, 'datetime' => now()]); // East
        $outside3 = Photo::factory()->create(['lat' => 52.130, 'lon' => 4.420, 'datetime' => now()]); // South
        $outside4 = Photo::factory()->create(['lat' => 52.145, 'lon' => 4.390, 'datetime' => now()]); // West

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => [
                    'left' => 4.410,
                    'bottom' => 52.140,
                    'right' => 4.430,
                    'top' => 52.150
                ]
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');

        $this->assertCount(2, $ids);
        $this->assertTrue($ids->contains($inside1->id));
        $this->assertTrue($ids->contains($inside2->id));
        $this->assertFalse($ids->contains($outside1->id));
        $this->assertFalse($ids->contains($outside2->id));
    }

    #[Test]
    public function it_filters_photos_by_categories(): void
    {
        // Get categories from seeded data
        $smoking = Category::where('key', CategoryKey::Smoking->value)->first();
        $alcohol = Category::where('key', CategoryKey::Alcohol->value)->first();

        // Get litter objects from seeded data
        $cigarettes = LitterObject::where('key', 'butts')->first();
        $bottles = LitterObject::where('key', 'bottle')->first();

        // Create photos with tags
        $photoSmoking = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $photoAlcohol = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);
        $photoFood = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.422, 'datetime' => now()]);

        // Create PhotoTags
        PhotoTag::create([
            'photo_id' => $photoSmoking->id,
            'category_id' => $smoking->id,
            'litter_object_id' => $cigarettes->id,
            'category_litter_object_id' => $this->getCloId($smoking->id, $cigarettes->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        PhotoTag::create([
            'photo_id' => $photoAlcohol->id,
            'category_id' => $alcohol->id,
            'litter_object_id' => $bottles->id,
            'category_litter_object_id' => $this->getCloId($alcohol->id, $bottles->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'categories' => ['smoking']
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($photoSmoking->id));
    }

    #[Test]
    public function it_filters_photos_by_date_range(): void
    {
        $old = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => '2023-01-15 10:00:00'
        ]);

        $inRange = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.421,
            'datetime' => '2024-06-15 10:00:00'
        ]);

        $recent = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.422,
            'datetime' => '2025-01-15 10:00:00'
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'from' => '2024-01-01',
                'to' => '2024-12-31'
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');

        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($inRange->id));
    }

    #[Test]
    public function it_filters_photos_by_username(): void
    {
        $user1 = User::factory()->create([
            'username' => 'johndoe',
            'show_username_maps' => true
        ]);

        $user2 = User::factory()->create([
            'username' => 'janedoe',
            'show_username_maps' => true
        ]);

        $user3 = User::factory()->create([
            'username' => 'hidden',
            'show_username_maps' => false
        ]);

        $photo1 = Photo::factory()->create([
            'user_id' => $user1->id,
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => now()
        ]);

        $photo2 = Photo::factory()->create([
            'user_id' => $user2->id,
            'lat' => 52.145,
            'lon' => 4.421,
            'datetime' => now()
        ]);

        $photo3 = Photo::factory()->create([
            'user_id' => $user3->id,
            'lat' => 52.145,
            'lon' => 4.422,
            'datetime' => now()
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'username' => 'johndoe'
            ]));

        $response->assertOk();

        $features = $response->json('features');

        $this->assertCount(1, $features);
        $this->assertEquals($photo1->id, $features[0]['properties']['id']);
    }

    #[Test]
    public function test_the_username_filter_does_not_match_safeguarded_team_photos(): void
    {
        $student = User::factory()->create([
            'username' => 'student_one',
            'show_username_maps' => true,
        ]);
        $team = Team::factory()->create(['safeguarding' => true]);

        $photo = Photo::factory()->create([
            'user_id' => $student->id,
            'team_id' => $team->id,
            'lat' => 52.145,
            'lon' => 4.420,
            'verified' => 2,
            'is_public' => true,
            'datetime' => now(),
        ]);

        $query = [
            'zoom' => 17,
            'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
        ];

        $filtered = $this->getJson($this->endpoint . '?' . http_build_query($query + ['username' => 'student_one']));
        $filtered->assertOk();
        $this->assertCount(0, $filtered->json('features'));

        $unfiltered = $this->getJson($this->endpoint . '?' . http_build_query($query));
        $unfiltered->assertOk();
        $this->assertCount(1, $unfiltered->json('features'));
        $this->assertEquals($photo->id, $unfiltered->json('features.0.properties.id'));
        $this->assertNull($unfiltered->json('features.0.properties.username'));
    }

    #[Test]
    public function it_respects_user_privacy_settings(): void
    {
        $userPublic = User::factory()->create([
            'name' => 'John Public',
            'username' => 'johnpublic',
            'show_name_maps' => true,
            'show_username_maps' => true
        ]);

        $userPrivate = User::factory()->create([
            'name' => 'Jane Private',
            'username' => 'janeprivate',
            'show_name_maps' => false,
            'show_username_maps' => false
        ]);

        Photo::factory()->create([
            'user_id' => $userPublic->id,
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => now()
        ]);

        Photo::factory()->create([
            'user_id' => $userPrivate->id,
            'lat' => 52.145,
            'lon' => 4.421,
            'datetime' => now()
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();

        $features = $response->json('features');

        // Check public user
        $publicFeature = collect($features)->firstWhere('properties.username', 'johnpublic');
        $this->assertEquals('John Public', $publicFeature['properties']['name']);
        $this->assertEquals('johnpublic', $publicFeature['properties']['username']);

        // Check private user
        $privateFeature = collect($features)->firstWhere('properties.username', null);
        $this->assertNull($privateFeature['properties']['name']);
        $this->assertNull($privateFeature['properties']['username']);
    }

    #[Test]
    public function it_does_not_expose_filename_in_points_response(): void
    {
        $photo = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.420,
            'verified' => 2,
            'filename' => 'should-not-appear.jpg',
            'datetime' => now()
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();

        $feature = collect($response->json('features'))->firstWhere('properties.id', $photo->id);
        $this->assertArrayNotHasKey('filename', $feature['properties']);
    }

    #[Test]
    public function it_calculates_picked_up_status_correctly(): void
    {
        // picked_up is derived from the first tag (summary), not photos.remaining.
        $pickedUp = Photo::factory()->create([
            'verified' => 2,
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => now(),
            'summary' => ['tags' => [['picked_up' => true]]],
        ]);

        $notPickedUp = Photo::factory()->create([
            'verified' => 2,
            'lat' => 52.145,
            'lon' => 4.421,
            'datetime' => now(),
            'summary' => ['tags' => [['picked_up' => false]]],
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();

        $features = collect($response->json('features'));

        $picked = $features->firstWhere('properties.id', $pickedUp->id);
        $this->assertTrue($picked['properties']['picked_up']);

        $notPicked = $features->firstWhere('properties.id', $notPickedUp->id);
        $this->assertFalse($notPicked['properties']['picked_up']);
    }

    #[Test]
    public function it_uses_first_tag_picked_up_not_photo_remaining(): void
    {
        // Regression: the popup must reflect the tag's picked_up, not the deprecated
        // photo-level photos.remaining. Here the photo-level value says "not picked up"
        // (remaining=true) but the tag says picked up — the API must return true.
        $photo = Photo::factory()->create([
            'verified' => 2,
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => now(),
            'remaining' => true, // deprecated photo-level — must be ignored
            'summary' => ['tags' => [['picked_up' => true]]],
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();

        $feature = collect($response->json('features'))->firstWhere('properties.id', $photo->id);
        $this->assertTrue($feature['properties']['picked_up']);
    }

    #[Test]
    public function it_paginates_results(): void
    {
        // Create 10 photos
        for ($i = 0; $i < 10; $i++) {
            Photo::factory()->create([
                'lat' => 52.145,
                'lon' => 4.420 + ($i * 0.001),
                'datetime' => now()->subDays($i) // Different datetimes for ordering
            ]);
        }

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'per_page' => 5
            ]));

        $response->assertOk();

        $this->assertCount(5, $response->json('features'));
        $this->assertEquals(10, $response->json('meta.total'));
        $this->assertEquals(5, $response->json('meta.per_page'));
        $this->assertEquals(1, $response->json('meta.page'));
    }

    #[Test]
    public function it_enforces_maximum_per_page_limit(): void
    {
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'per_page' => 1000
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    #[Test]
    public function it_validates_required_parameters(): void
    {
        $response = $this->getJson($this->endpoint);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['zoom', 'bbox.left', 'bbox.bottom', 'bbox.right', 'bbox.top']);
    }

    #[Test]
    public function it_validates_zoom_range(): void
    {
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 10, // Below minimum
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['zoom']);
    }

    #[Test]
    public function it_validates_bbox_ordering(): void
    {
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => [
                    'left' => 4.43,  // Left > Right (invalid)
                    'bottom' => 52.14,
                    'right' => 4.41,
                    'top' => 52.15
                ]
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['bbox']);
    }

    #[Test]
    public function it_rejects_overly_large_bbox_at_high_zoom(): void
    {
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => [
                    'left' => 0,     // 10° wide
                    'bottom' => 50,
                    'right' => 10,
                    'top' => 60      // 10° tall = 100 sq degrees
                ]
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['bbox']);
    }

    #[Test]
    public function it_validates_categories_exist_in_database(): void
    {
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'categories' => ['invalid_category']
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['categories.0']);
    }

    #[Test]
    public function it_caches_responses_for_public_requests(): void
    {
        Photo::factory()->create(['lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);

        $params = [
            'zoom' => 17,
            'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
        ];

        // First request
        $response1 = $this->getJson($this->endpoint . '?' . http_build_query($params));
        $response1->assertOk();
        $count1 = count($response1->json('features'));

        // Modify database (should not affect cached response)
        Photo::factory()->create(['lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);

        // Second request (should be cached)
        $response2 = $this->getJson($this->endpoint . '?' . http_build_query($params));
        $response2->assertOk();
        $count2 = count($response2->json('features'));

        // Should return same number of features (cached)
        $this->assertSame($count1, $count2);
    }

    #[Test]
    public function it_does_not_cache_username_filtered_requests(): void
    {
        $user = User::factory()->create([
            'username' => 'testuser',
            'show_username_maps' => true
        ]);

        Photo::factory()->create([
            'user_id' => $user->id,
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => now()
        ]);

        $params = [
            'zoom' => 17,
            'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
            'username' => 'testuser'
        ];

        // First request
        $response1 = $this->getJson($this->endpoint . '?' . http_build_query($params));
        $this->assertCount(1, $response1->json('features'));

        // Add another photo
        Photo::factory()->create([
            'user_id' => $user->id,
            'lat' => 52.145,
            'lon' => 4.421,
            'datetime' => now()->subMinute()
        ]);

        // Second request (should not be cached)
        $response2 = $this->getJson($this->endpoint . '?' . http_build_query($params));
        $this->assertCount(2, $response2->json('features'));
    }

    #[Test]
    public function it_handles_edge_cases_for_coordinates(): void
    {
        // Test near edge of bounding box (slightly inside to account for boundary exclusion)
        $nearEdge = Photo::factory()->create([
            'lat' => 52.14999, // Just inside top edge
            'lon' => 4.42999,   // Just inside right edge
            'datetime' => now()
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertTrue($ids->contains($nearEdge->id));
    }

    #[Test]
    public function it_includes_team_information(): void
    {
        $team = Team::factory()->create(['name' => 'Cleanup Crew']);
        $photo = Photo::factory()->create([
            'team_id' => $team->id,
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => now()
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();

        $feature = $response->json('features.0');
        $this->assertEquals('Cleanup Crew', $feature['properties']['team']);
    }

    #[Test]
    public function it_includes_comprehensive_metadata(): void
    {
        Photo::factory()->count(5)->create([
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => '2024-06-15 10:00:00'
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'per_page' => 3,
                'from' => '2024-01-01',
                'to' => '2024-12-31'
            ]));

        $response->assertOk()
            ->assertJsonStructure([
                'meta' => [
                    'bbox',
                    'zoom',
                    'page',
                    'per_page',
                    'total',
                    'from',
                    'to',
                    'generated_at'
                ]
            ]);

        $meta = $response->json('meta');
        $this->assertEquals([4.41, 52.14, 4.43, 52.15], $meta['bbox']);
        $this->assertEquals(17, $meta['zoom']);
        $this->assertEquals('2024-01-01', $meta['from']);
        $this->assertEquals('2024-12-31', $meta['to']);
    }

    #[Test]
    public function it_rejects_null_coordinates_on_insert(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        // Either lat or lon NULL should fail since geom cannot be NULL
        Photo::factory()->create(['lat' => null, 'lon' => 4.420, 'datetime' => now()]);
    }

    #[Test]
    public function it_is_publicly_accessible_without_authentication(): void
    {
        Photo::factory()->create(['lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('features'));
    }

    #[Test]
    public function it_filters_photos_by_litter_objects(): void
    {
        // Get categories and objects from seeded data
        $smoking = Category::where('key', CategoryKey::Smoking->value)->first();
        $cigarettes = LitterObject::where('key', 'butts')->first();
        $bottles = LitterObject::where('key', 'bottle')->first();

        // Create photos
        $photo1 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $photo2 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);

        // Create PhotoTags
        PhotoTag::create([
            'photo_id' => $photo1->id,
            'category_id' => $smoking->id,
            'litter_object_id' => $cigarettes->id,
            'category_litter_object_id' => $this->getCloId($smoking->id, $cigarettes->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        PhotoTag::create([
            'photo_id' => $photo2->id,
            'category_id' => Category::where('key', CategoryKey::Alcohol->value)->first()->id,
            'litter_object_id' => $bottles->id,
            'category_litter_object_id' => $this->getCloId(Category::where('key', CategoryKey::Alcohol->value)->first()->id, $bottles->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'litter_objects' => ['butts']
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($photo1->id));
    }

    #[Test]
    public function it_filters_photos_by_brands(): void
    {
        // Get data from seeded database
        $category = Category::where('key', CategoryKey::Softdrinks->value)->first();
        $bottle = LitterObject::where('key', 'bottle')->first();

        // Create photos
        $photo1 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $photo2 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);

        // Create PhotoTag for photo1 with brand extra tag
        $photoTag1 = PhotoTag::create([
            'photo_id' => $photo1->id,
            'category_id' => $category->id,
            'litter_object_id' => $bottle->id,
            'category_litter_object_id' => $this->getCloId($category->id, $bottle->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        // Get or create a brand
        $cocaCola = BrandList::firstOrCreate(['key' => 'coca-cola']);

        // Add brand as extra tag
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag1->id,
            'tag_type' => 'brand',
            'tag_type_id' => $cocaCola->id,
            'quantity' => 1
        ]);

        // Create PhotoTag for photo2 without brand
        PhotoTag::create([
            'photo_id' => $photo2->id,
            'category_id' => $category->id,
            'litter_object_id' => $bottle->id,
            'category_litter_object_id' => $this->getCloId($category->id, $bottle->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'brands' => ['coca-cola']
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($photo1->id));
    }

    public function test_points_and_stats_include_exact_edges_and_exclude_nearby_outside_points(): void
    {
        $bbox = ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.430003, 'top' => 52.15];
        $photos = Photo::factory()->state(['verified' => VerificationStatus::ADMIN_APPROVED]);
        $edge = $photos->create(['lat' => 52.14, 'lon' => 4.430003]);
        $photos->create(['lat' => 52.145, 'lon' => 4.430005]);
        $photos->create(['lat' => 52.150005, 'lon' => 4.42]);

        $query = http_build_query(['zoom' => 17, 'bbox' => $bbox]);
        $this->getJson("/api/points?$query")->assertOk()
            ->assertJsonCount(1, 'features')->assertJsonPath('features.0.properties.id', $edge->id);
        $this->getJson("/api/points/stats?$query")->assertOk()->assertJsonPath('data.counts.photos', 1);
        $this->getJson($this->summaryUrl(17, $bbox))->assertOk()->assertJsonPath('photos', 1);

        // Both right edges round to the same five-decimal value.
        $bbox['right'] = 4.430002;
        $query = http_build_query(['zoom' => 17, 'bbox' => $bbox]);
        $this->getJson("/api/points?$query")->assertOk()->assertJsonCount(0, 'features');
        $this->getJson("/api/points/stats?$query")->assertOk()->assertJsonPath('data.counts.photos', 0);
        $this->getJson($this->summaryUrl(17, $bbox))->assertOk()->assertJsonPath('photos', 0);
    }

    public function test_points_and_stats_include_world_edges_without_invalid_spatial_coordinates(): void
    {
        foreach ([
            ['left' => 179, 'bottom' => 89, 'right' => 180, 'top' => 90],
            ['left' => -180, 'bottom' => -90, 'right' => -179, 'top' => -89],
        ] as $bbox) {
            $photo = Photo::factory()->create([
                'verified' => VerificationStatus::ADMIN_APPROVED,
                'lat' => $bbox['bottom'] + 0.5,
                'lon' => $bbox['right'],
            ]);
            $query = http_build_query(['zoom' => 17, 'bbox' => $bbox]);
            $this->getJson("/api/points?$query")->assertOk()
                ->assertJsonCount(1, 'features')->assertJsonPath('features.0.properties.id', $photo->id);
            $this->getJson("/api/points/stats?$query")->assertOk()->assertJsonPath('data.counts.photos', 1);
        }
    }

    #[Test]
    public function it_filters_photos_by_custom_tags(): void
    {
        // Create custom tags
        $tag1 = CustomTagNew::create(['key' => 'beach-cleanup', 'approved' => true]);
        $tag2 = CustomTagNew::create(['key' => 'park-cleanup', 'approved' => true]);

        // Create photos
        $photo1 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $photo2 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);

        // Create PhotoTag with custom tag via extra_tags
        $unclassifiedCloId = $this->getUnclassifiedOtherCloId();
        $photoTag1 = PhotoTag::create([
            'photo_id' => $photo1->id,
            'category_litter_object_id' => $unclassifiedCloId,
            'quantity' => 1,
            'picked_up' => false
        ]);
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag1->id,
            'tag_type' => 'custom_tag',
            'tag_type_id' => $tag1->id,
            'quantity' => 1
        ]);

        // The same extra-tags table also contains types without an approved column.
        $photoTag1->attachExtraTags([['id' => BrandList::firstOrFail()->id]], 'brand');
        $photoTag1->attachExtraTags([['id' => Materials::firstOrFail()->id]], 'material');

        // Create PhotoTag with different custom tag via extra_tags
        $photoTag2 = PhotoTag::create([
            'photo_id' => $photo2->id,
            'category_litter_object_id' => $unclassifiedCloId,
            'quantity' => 1,
            'picked_up' => false
        ]);
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag2->id,
            'tag_type' => 'custom_tag',
            'tag_type_id' => $tag2->id,
            'quantity' => 1
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'custom_tags' => ['beach-cleanup']
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($photo1->id));
    }

    #[Test]
    public function it_filters_photos_by_materials(): void
    {
        // Get data from seeded database
        $category = Category::where('key', CategoryKey::Softdrinks->value)->first();
        $bottle = LitterObject::where('key', 'bottle')->first();
        $plastic = Materials::where('key', 'plastic')->first();
        $glass = Materials::where('key', 'glass')->first();

        // Create photos
        $photo1 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $photo2 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);

        // Create PhotoTag for photo1
        $photoTag1 = PhotoTag::create([
            'photo_id' => $photo1->id,
            'category_id' => $category->id,
            'litter_object_id' => $bottle->id,
            'category_litter_object_id' => $this->getCloId($category->id, $bottle->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        // Add plastic material as extra tag
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag1->id,
            'tag_type' => 'material',
            'tag_type_id' => $plastic->id,
            'quantity' => 1
        ]);

        // Create PhotoTag for photo2 with different material
        $photoTag2 = PhotoTag::create([
            'photo_id' => $photo2->id,
            'category_id' => $category->id,
            'litter_object_id' => $bottle->id,
            'category_litter_object_id' => $this->getCloId($category->id, $bottle->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        // Add glass material as extra tag
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag2->id,
            'tag_type' => 'material',
            'tag_type_id' => $glass->id,
            'quantity' => 1
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'materials' => ['plastic']
            ]));

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($photo1->id));
    }

    #[Test]
    public function filters_require_same_photo_tag_to_match_all_selected_criteria(): void
    {
        // Arrange: create properly matched photo
        $smoking = Category::where('key', CategoryKey::Smoking->value)->first();
        $butts = LitterObject::where('key', 'butts')->first();

        $photo = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);

        // Create a PhotoTag that matches both category and object
        PhotoTag::create([
            'photo_id' => $photo->id,
            'category_id' => $smoking->id,
            'litter_object_id' => $butts->id,
            'category_litter_object_id' => $this->getCloId($smoking->id, $butts->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        // Flush cache to ensure fresh results
        Cache::flush();

        // Act: filter smoking + butts together
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'categories' => ['smoking'],
                'litter_objects' => ['butts'],
            ]));

        // Assert: should find the photo
        $response->assertOk();
        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($photo->id));
    }

    #[Test]
    public function it_validates_date_range_order(): void
    {
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'from' => '2024-12-31',
                'to' => '2024-01-01'
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['to']);
    }

    #[Test]
    public function it_excludes_unapproved_custom_tags(): void
    {
        // Create an unapproved custom tag
        $unapprovedTag = CustomTagNew::create(['key' => 'unapproved-tag', 'approved' => false]);
        $approvedTag = CustomTagNew::create(['key' => 'approved-tag', 'approved' => true]);

        // Create photos with these tags
        $photo1 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $photo2 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);

        $unclassifiedCloId = $this->getUnclassifiedOtherCloId();
        $photoTag1 = PhotoTag::create([
            'photo_id' => $photo1->id,
            'category_litter_object_id' => $unclassifiedCloId,
            'quantity' => 1,
            'picked_up' => false
        ]);
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag1->id,
            'tag_type' => 'custom_tag',
            'tag_type_id' => $unapprovedTag->id,
            'quantity' => 1
        ]);

        $photoTag2 = PhotoTag::create([
            'photo_id' => $photo2->id,
            'category_litter_object_id' => $unclassifiedCloId,
            'quantity' => 1,
            'picked_up' => false
        ]);
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag2->id,
            'tag_type' => 'custom_tag',
            'tag_type_id' => $approvedTag->id,
            'quantity' => 1
        ]);

        // Filter by unapproved tag
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'custom_tags' => ['unapproved-tag']
            ]));

        $response->assertOk();
        $ids = collect($response->json('features'))->pluck('properties.id');
        $this->assertCount(0, $ids); // Should not find any

        // Filter by approved tag
        $response2 = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'custom_tags' => ['approved-tag']
            ]));

        $ids2 = collect($response2->json('features'))->pluck('properties.id');
        $this->assertCount(1, $ids2);
        $this->assertTrue($ids2->contains($photo2->id));
    }

    #[Test]
    public function it_returns_deterministic_ordering_for_pagination(): void
    {
        // Create photos with same datetime
        $datetime = now();
        $photos = [];
        for ($i = 0; $i < 5; $i++) {
            $photos[] = Photo::factory()->create([
                'lat' => 52.145,
                'lon' => 4.420 + ($i * 0.001),
                'datetime' => $datetime
            ]);
        }

        $params = [
            'zoom' => 17,
            'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
            'per_page' => 2
        ];

        // Get page 1
        $response1 = $this->getJson($this->endpoint . '?' . http_build_query($params));
        $ids1 = collect($response1->json('features'))->pluck('properties.id');

        // Get page 2
        $params['page'] = 2;
        $response2 = $this->getJson($this->endpoint . '?' . http_build_query($params));
        $ids2 = collect($response2->json('features'))->pluck('properties.id');

        // Verify no overlap and deterministic ordering
        $this->assertCount(2, $ids1);
        $this->assertCount(2, $ids2);
        $this->assertTrue($ids1->intersect($ids2)->isEmpty());
    }

    #[Test]
    public function it_can_use_spatial_index_for_queries(): void
    {
        // Create photos spread across a large area
        for ($i = 0; $i < 100; $i++) {
            Photo::factory()->create([
                'lat' => 50 + ($i * 0.01),
                'lon' => 4 + ($i * 0.01),
                'datetime' => now()
            ]);
        }

        // Query a small bounding box
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 18,
                'bbox' => [
                    'left' => 4.40,
                    'bottom' => 50.40,
                    'right' => 4.50,
                    'top' => 50.50
                ]
            ]));

        $response->assertOk();

        // Should only return photos within the bbox
        $features = $response->json('features');
        foreach ($features as $feature) {
            $lon = $feature['geometry']['coordinates'][0];
            $lat = $feature['geometry']['coordinates'][1];

            $this->assertGreaterThanOrEqual(4.40, $lon);
            $this->assertLessThanOrEqual(4.50, $lon);
            $this->assertGreaterThanOrEqual(50.40, $lat);
            $this->assertLessThanOrEqual(50.50, $lat);
        }
    }

    #[Test]
    public function it_handles_datetime_column_properly(): void
    {
        // Test that datetime column works with Carbon dates
        $specificDate = '2024-07-15 14:30:00';
        $photo = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => $specificDate
        ]);

        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'from' => '2024-07-01',
                'to' => '2024-07-31'
            ]));

        $response->assertOk();

        $features = $response->json('features');
        $this->assertCount(1, $features);

        // Verify datetime is properly returned
        $returnedDatetime = $features[0]['properties']['datetime'];
        $this->assertStringStartsWith('2024-07-15', $returnedDatetime);
    }

    #[Test]
    public function it_filters_multiple_tag_types_with_and_logic(): void
    {
        // Setup: Photos with different tag combinations
        $smoking = Category::where('key', CategoryKey::Smoking->value)->first();
        $alcohol = Category::where('key', CategoryKey::Alcohol->value)->first();
        $butts = LitterObject::where('key', 'butts')->first();
        $plastic = Materials::where('key', 'plastic')->first();

        // Photo 1: smoking category + plastic material on same tag
        $photo1 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $tag1 = PhotoTag::create([
            'photo_id' => $photo1->id,
            'category_id' => $smoking->id,
            'litter_object_id' => $butts->id,
            'category_litter_object_id' => $this->getCloId($smoking->id, $butts->id),
            'quantity' => 1,
            'picked_up' => false
        ]);
        PhotoTagExtraTags::create([
            'photo_tag_id' => $tag1->id,
            'tag_type' => 'material',
            'tag_type_id' => $plastic->id,
            'quantity' => 1
        ]);

        // Photo 2: smoking category but no plastic
        $photo2 = Photo::factory()->create(['verified' => 2, 'lat' => 52.145, 'lon' => 4.421, 'datetime' => now()]);
        PhotoTag::create([
            'photo_id' => $photo2->id,
            'category_id' => $smoking->id,
            'litter_object_id' => $butts->id,
            'category_litter_object_id' => $this->getCloId($smoking->id, $butts->id),
            'quantity' => 1,
            'picked_up' => false
        ]);

        // Query with both filters (should use AND logic - only photo1 matches)
        $response = $this->getJson($this->endpoint . '?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'categories' => ['smoking'],
                'materials' => ['plastic']
            ]));

        $response->assertOk();
        $ids = collect($response->json('features'))->pluck('properties.id');

        // Should find only photo1 (AND logic between different filter types on same tag)
        $this->assertCount(1, $ids);
        $this->assertTrue($ids->contains($photo1->id));
        $this->assertFalse($ids->contains($photo2->id));
    }

    #[Test]
    public function geom_is_in_lon_lat_order_and_has_srid_4326(): void
    {
        $p = Photo::factory()->create([
            'lat' => 52.3676,
            'lon' => 4.9041,
            'datetime' => now(),
        ]);

        $row = DB::table('photos')
            ->selectRaw('id, lon, lat,
                ST_Longitude(geom) AS lon_val,
                ST_Latitude(geom)  AS lat_val,
                ST_SRID(geom) AS srid'
            )
            ->where('id', $p->id)
            ->first();

        $this->assertSame(4.9041, (float)$row->lon_val);
        $this->assertSame(52.3676, (float)$row->lat_val);
        $this->assertSame(4326, (int)$row->srid);
    }

    #[Test]
    public function geom_updates_when_lat_lon_change(): void
    {
        $p = Photo::factory()->create([
            'lat' => 52.0, 'lon' => 4.0, 'datetime' => now(),
        ]);

        // Update coordinates
        DB::table('photos')->where('id', $p->id)->update(['lat' => 53.5, 'lon' => 5.5]);

        $row = DB::table('photos')
            ->selectRaw('ST_Longitude(geom) AS lon_val, ST_Latitude(geom) AS lat_val')
            ->where('id', $p->id)
            ->first();

        $this->assertSame(5.5, (float)$row->lon_val);
        $this->assertSame(53.5, (float)$row->lat_val);
    }

    #[Test]
    public function spatial_mbr_contains_returns_points_in_bbox(): void
    {
        // Two inside, one outside
        $inside1 = Photo::factory()->create(['lat' => 52.145, 'lon' => 4.420, 'datetime' => now()]);
        $inside2 = Photo::factory()->create(['lat' => 52.146, 'lon' => 4.421, 'datetime' => now()]);
        $outside = Photo::factory()->create(['lat' => 52.160, 'lon' => 4.450, 'datetime' => now()]);

        $left = 4.410;
        $bottom = 52.140;
        $right = 4.430;
        $top = 52.150;

        // MySQL/MariaDB syntax for creating a bounding box polygon
        $polygon = sprintf('POLYGON((%F %F, %F %F, %F %F, %F %F, %F %F))',
            $left, $bottom,
            $right, $bottom,
            $right, $top,
            $left, $top,
            $left, $bottom
        );

        $rows = DB::table('photos')
            ->select('id')
            ->whereRaw('MBRContains(ST_GeomFromText(?, 4326, "axis-order=long-lat"), geom)', [$polygon])
            ->get()
            ->pluck('id');

        $this->assertTrue($rows->contains($inside1->id));
        $this->assertTrue($rows->contains($inside2->id));
        $this->assertFalse($rows->contains($outside->id));
    }

    #[Test]
    public function spatial_index_exists_on_geom(): void
    {
        $idx = DB::selectOne("
            SHOW INDEX FROM photos WHERE Key_name = 'photos_geom_sidx'
        ");
        $this->assertNotNull($idx);
        $this->assertEquals('SPATIAL', $idx->Index_type ?? $idx->Comment ?? 'SPATIAL');
    }

    #[Test]
    public function explain_uses_spatial_index_for_bbox(): void
    {
        // Create some test data
        Photo::factory()->count(10)->create([
            'lat' => 52.145,
            'lon' => 4.420,
            'datetime' => now()
        ]);

        $left = 4.410;
        $bottom = 52.140;
        $right = 4.430;
        $top = 52.150;

        // MySQL/MariaDB syntax for creating a bounding box polygon
        $polygon = sprintf('POLYGON((%F %F, %F %F, %F %F, %F %F, %F %F))',
            $left, $bottom,
            $right, $bottom,
            $right, $top,
            $left, $top,
            $left, $bottom
        );

        $plan = DB::select("
            EXPLAIN SELECT id
            FROM photos FORCE INDEX (photos_geom_sidx)
            WHERE MBRContains(ST_GeomFromText(?, 4326), geom)
        ", [$polygon]);

        // Look for the key = photos_geom_sidx
        $key = data_get($plan, '0.key');

        // With FORCE INDEX, it should use the spatial index
        $this->assertEquals('photos_geom_sidx', $key);
    }

    /**
     * Additional tests from the test additions file
     */

    #[Test]
    public function it_normalizes_and_echoes_from_date_only(): void
    {
        $photo = Photo::factory()->create([
            'datetime' => '2024-06-15 14:30:00',
            'lat' => 52.14,
            'lon' => 4.42
        ]);

        $response = $this->getJson('/api/points?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'from' => '2024-06-01'
            ]));

        $response->assertOk();
        $meta = $response->json('meta');
        $this->assertEquals('2024-06-01', $meta['from']);
        $this->assertNull($meta['to']);
        $this->assertCount(1, $response->json('features'));
    }

    #[Test]
    public function it_normalizes_and_echoes_to_date_only(): void
    {
        $photo = Photo::factory()->create([
            'datetime' => '2024-06-15 14:30:00',
            'lat' => 52.14,
            'lon' => 4.42
        ]);

        $response = $this->getJson('/api/points?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'to' => '2024-06-30'
            ]));

        $response->assertOk();
        $meta = $response->json('meta');
        $this->assertNull($meta['from']);
        $this->assertEquals('2024-06-30', $meta['to']);
        $this->assertCount(1, $response->json('features'));
    }

    #[Test]
    public function it_normalizes_year_to_date_range_in_meta(): void
    {
        $photo = Photo::factory()->create([
            'datetime' => '2024-06-15 14:30:00',
            'lat' => 52.14,
            'lon' => 4.42
        ]);

        $response = $this->getJson('/api/points?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'year' => 2024
            ]));

        $response->assertOk();
        $meta = $response->json('meta');
        $this->assertEquals(2024, $meta['year']);
        $this->assertEquals('2024-01-01', $meta['from']);
        $this->assertEquals('2024-12-31', $meta['to']);
        $this->assertCount(1, $response->json('features'));
    }

    #[Test]
    public function year_takes_precedence_over_from_to_dates(): void
    {
        Photo::factory()->create(['datetime' => '2024-06-15', 'lat' => 52.14, 'lon' => 4.42]);
        Photo::factory()->create(['datetime' => '2023-06-15', 'lat' => 52.14, 'lon' => 4.42]);

        $response = $this->getJson('/api/points?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
                'year' => 2024,
                'from' => '2023-01-01',  // Should be ignored
                'to' => '2023-12-31'      // Should be ignored
            ]));

        $response->assertOk();
        $meta = $response->json('meta');
        $this->assertEquals(2024, $meta['year']);
        $this->assertEquals('2024-01-01', $meta['from']);
        $this->assertEquals('2024-12-31', $meta['to']);
        $this->assertCount(1, $response->json('features')); // Only 2024 photo
    }

    #[Test]
    public function it_derives_picked_up_from_first_tag_and_hides_for_untagged(): void
    {
        $notPickedUp = Photo::factory()->create([
            'verified' => 2,
            'lat' => 52.14,
            'lon' => 4.42,
            'summary' => ['tags' => [['picked_up' => false]]],
        ]);

        $pickedUp = Photo::factory()->create([
            'verified' => 2,
            'lat' => 52.14,
            'lon' => 4.42,
            'summary' => ['tags' => [['picked_up' => true]]],
        ]);

        // Untagged photo (no summary) → picked_up is null so the popup hides the pill.
        $untagged = Photo::factory()->create([
            'verified' => 2,
            'lat' => 52.14,
            'lon' => 4.42,
            'summary' => null,
        ]);

        $response = $this->getJson('/api/points?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15]
            ]));

        $response->assertOk();
        $features = collect($response->json('features'));

        $this->assertFalse($features->firstWhere('properties.id', $notPickedUp->id)['properties']['picked_up']);
        $this->assertTrue($features->firstWhere('properties.id', $pickedUp->id)['properties']['picked_up']);
        $this->assertNull($features->firstWhere('properties.id', $untagged->id)['properties']['picked_up']);
    }

    #[Test]
    public function it_includes_points_on_bbox_boundaries(): void
    {
        $leftEdge = Photo::factory()->create(['lat' => 52.14500, 'lon' => 4.41000]);
        $rightEdge = Photo::factory()->create(['lat' => 52.14500, 'lon' => 4.43000]);
        $bottomEdge = Photo::factory()->create(['lat' => 52.14000, 'lon' => 4.42000]);
        $topEdge = Photo::factory()->create(['lat' => 52.15000, 'lon' => 4.42000]);

        // Point clearly outside
        $outside = Photo::factory()->create(['lat' => 52.16000, 'lon' => 4.44000]);

        $response = $this->getJson('/api/points?' . http_build_query([
                'zoom' => 17,
                'bbox' => ['left' => 4.41000, 'bottom' => 52.14000, 'right' => 4.43000, 'top' => 52.15000]
            ]));

        $response->assertOk();
        $features = collect($response->json('features'));
        $ids = $features->pluck('properties.id')->all();

        // All boundary points should be included
        $this->assertContains($leftEdge->id, $ids);
        $this->assertContains($rightEdge->id, $ids);
        $this->assertContains($bottomEdge->id, $ids);
        $this->assertContains($topEdge->id, $ids);

        // Outside point should not be included
        $this->assertNotContains($outside->id, $ids);
    }

    private function url(array $extra = [], ?array $bbox = null, ?string $endpoint = null): string
    {
        return ($endpoint ?? $this->endpoint) . '?' . http_build_query(array_merge([
            'zoom' => 17,
            'bbox' => $bbox ?? ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
        ], $extra));
    }

    private function summaryUrl(int $zoom, ?array $box = null, array $filters = []): string
    {
        return $this->url(['zoom' => $zoom] + $filters, $box, '/api/map/summary');
    }

    private function brand(Photo $photo, string $key): void
    {
        $this->tag($photo, CategoryKey::Softdrinks->value, 'bottle');
        PhotoTagExtraTags::create([
            'photo_tag_id' => $photo->photoTags()->firstOrFail()->id,
            'tag_type' => 'brand',
            'tag_type_id' => BrandList::firstOrCreate(['key' => $key])->id,
            'quantity' => 5,
        ]);
    }

    private function tag(Photo $photo, string $categoryKey, string $objectKey): void
    {
        $category = Category::where('key', $categoryKey)->first();
        $object = LitterObject::where('key', $objectKey)->first();

        PhotoTag::create([
            'photo_id' => $photo->id,
            'category_id' => $category->id,
            'litter_object_id' => $object->id,
            'category_litter_object_id' => $this->getCloId($category->id, $object->id),
            'quantity' => 1,
            'picked_up' => false,
        ]);
    }

    #[Test]
    public function test_an_unverified_photo_is_listed_without_its_contents(): void
    {
        $user = User::factory()->create(['show_username_maps' => true]);
        $photo = Photo::factory()->for($user)->create([
            'lat' => 52.145,
            'lon' => 4.42,
            'verified' => 0,
            'summary' => ['tags' => [['quantity' => 1, 'picked_up' => true]]],
        ]);

        $props = $this->getJson($this->url())->assertOk()->json('features.0.properties');

        $this->assertSame($photo->id, $props['id']);
        $this->assertSame(0, $props['verified']);
        $this->assertNull($props['summary']);
        $this->assertNull($props['picked_up']);
        $this->assertArrayNotHasKey('social', $props);
        $this->assertSame($user->username, $props['username']);
    }

    #[Test]
    public function test_a_verified_photo_is_listed_with_its_contents(): void
    {
        $photo = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.42,
            'verified' => 2,
            'summary' => ['tags' => [['quantity' => 1, 'picked_up' => true]]],
        ]);

        $props = $this->getJson($this->url())->assertOk()->json('features.0.properties');

        $this->assertSame($photo->id, $props['id']);
        $this->assertSame(2, $props['verified']);
        $this->assertNotNull($props['summary']);
        $this->assertTrue($props['picked_up']);
        $this->assertArrayHasKey('social', $props);
    }

    #[Test]
    public function test_the_single_photo_lookup_hides_the_same_fields(): void
    {
        $user = User::factory()->create(['show_username_maps' => true]);
        $photo = Photo::factory()->for($user)->create([
            'lat' => 52.145,
            'lon' => 4.42,
            'verified' => 0,
            'summary' => ['tags' => [['quantity' => 1]]],
        ]);

        $json = $this->getJson("/api/points/{$photo->id}")->assertOk()->json();

        $this->assertNull($json['summary']);
        $this->assertArrayHasKey('social', $json);
        $this->assertNull($json['social']);
        $this->assertSame(0, $json['verified']);
        $this->assertEquals(52.145, $json['lat']);
        $this->assertEquals(4.42, $json['lon']);
        $this->assertNotNull($json['datetime']);
    }

    #[Test]
    public function test_the_single_photo_lookup_returns_contents_for_a_verified_photo(): void
    {
        $photo = Photo::factory()->create([
            'lat' => 52.145,
            'lon' => 4.42,
            'verified' => 2,
            'summary' => ['tags' => [['quantity' => 1]]],
        ]);

        $json = $this->getJson("/api/points/{$photo->id}")->assertOk()->json();

        $this->assertNotNull($json['summary']);
        $this->assertSame(2, $json['verified']);
    }

    #[Test]
    public function test_tag_filters_match_verified_photos_only(): void
    {
        $pending = Photo::factory()->create(['lat' => 52.145, 'lon' => 4.42, 'verified' => 0]);
        $verified = Photo::factory()->create(['lat' => 52.146, 'lon' => 4.42, 'verified' => 2]);
        $this->tag($pending, 'smoking', 'butts');
        $this->tag($verified, 'smoking', 'butts');

        $ids = collect($this->getJson($this->url(['categories' => ['smoking']]))->json('features'))->pluck('properties.id');
        $this->assertEquals([$verified->id], $ids->all());

        $this->assertCount(2, $this->getJson($this->url())->json('features'));
    }

    #[Test]
    public function test_date_and_username_filters_match_unverified_photos(): void
    {
        $user = User::factory()->create(['username' => 'dateuser', 'show_username_maps' => true]);
        $photo = Photo::factory()->for($user)->create([
            'lat' => 52.145,
            'lon' => 4.42,
            'verified' => 0,
            'datetime' => '2024-06-15 10:00:00',
        ]);

        $range = $this->getJson($this->url(['from' => '2024-01-01', 'to' => '2024-12-31']))->json('features');
        $this->assertSame([$photo->id], collect($range)->pluck('properties.id')->all());

        $named = $this->getJson($this->url(['username' => 'dateuser']))->json('features');
        $this->assertSame([$photo->id], collect($named)->pluck('properties.id')->all());
    }

    #[Test]
    public function test_total_matching_is_exact_beyond_the_zoom_19_cap(): void
    {
        $template = Photo::factory()->create(['lat' => 52.145, 'lon' => 4.42, 'verified' => 0]);
        $row = collect($template->getAttributes())->except(['id', 'geom'])->all();
        $row['created_at'] = $row['created_at'] ?? now();
        $row['updated_at'] = $row['updated_at'] ?? now();

        foreach (array_chunk(array_fill(0, 2500, $row), 250) as $chunk) {
            DB::table('photos')->insert($chunk);
        }

        DB::statement("
            UPDATE photos
            SET geom = ST_SRID(POINT(lon, lat), 4326)
            WHERE lon IS NOT NULL AND lat IS NOT NULL
        ");

        $json = $this->getJson($this->url(
            ['zoom' => 19],
            ['left' => 4.419, 'bottom' => 52.144, 'right' => 4.421, 'top' => 52.146]
        ))->assertOk()->json();

        $this->assertSame(2500, $json['total']);
        $this->assertSame(2501, $json['total_matching']);
        $this->assertSame(2501, $json['meta']['total_matching']);

        // Only the oldest photo, beyond the display cap, belongs to another contributor.
        $template->update(['user_id' => User::factory()->create()->id, 'datetime' => '1971-01-01 01:00:00']);
        $this->getJson($this->summaryUrl(19))
            ->assertOk()->assertJsonPath('people', 2);
    }

    #[Test]
    public function test_total_matching_equals_total_below_the_cap(): void
    {
        Photo::factory()->create(['lat' => 52.145, 'lon' => 4.42, 'verified' => 0]);
        Photo::factory()->create(['lat' => 52.146, 'lon' => 4.42, 'verified' => 2]);

        $json = $this->getJson($this->url())->assertOk()->json();

        $this->assertSame(2, $json['total']);
        $this->assertSame(2, $json['total_matching']);
        $this->assertSame(2, $json['meta']['total_matching']);
    }

    #[Test]
    public function test_soft_deleted_photos_are_in_neither_points_nor_stats(): void
    {
        $photo = Photo::factory()->create(['lat' => 52.145, 'lon' => 4.42, 'verified' => 2]);
        $photo->delete();

        $this->assertCount(0, $this->getJson($this->url())->json('features'));

        $stats = $this->getJson('/api/points/stats?' . http_build_query([
            'zoom' => 17,
            'bbox' => ['left' => 4.41, 'bottom' => 52.14, 'right' => 4.43, 'top' => 52.15],
        ]))->assertOk()->json('data');

        $this->assertSame(0, $stats['counts']['photos']);
    }

    public function test_map_summary_counts_distinct_public_members_and_only_verified_brands(): void
    {
        $base = ['lat' => 52.145, 'lon' => 4.421, 'verified' => 2, 'datetime' => '2025-03-15 18:00:00'];
        $first = Photo::factory()->create($base + ['team_id' => Team::factory()->create()->id]);
        $other = Photo::factory()->create([
            'lon' => 4.435, 'team_id' => $first->team_id,
            'user_id' => $first->user_id,
        ] + $base);
        $pending = Photo::factory()->create(['verified' => 0, 'datetime' => '2026-03-15 12:00:00'] + $base);
        $private = Photo::factory()->create(['is_public' => false] + $base);
        $deleted = Photo::factory()->create(['deleted_at' => now()] + $base);
        foreach ([$first, $other, $pending, $private, $deleted] as $photo) {
            $this->brand($photo, $photo->is($first) || $photo->is($other) ? 'shared-brand' : 'excluded-brand');
        }
        $grid = app(ClusteringService::class);
        $grid->clusterGlobal(2);
        $grid->clusterGlobal(6);
        $grid->clusterAllTilesForZoom(16);
        $box = ['left' => 4.40, 'right' => 4.44, 'bottom' => 52.14, 'top' => 52.15];
        $all = ['photos' => 3, 'brands' => 1, 'people' => 2, 'teams' => 1];
        foreach ([2, 5, 15, 16, 17, 19] as $zoom) {
            $this->getJson($this->summaryUrl($zoom, $box))->assertOk()->assertHeaderMissing('X-Map-Photo-Count')->assertExactJson($all);
        }
        $this->getJson($this->summaryUrl(17, $box, ['brands' => ['shared-brand']]))->assertOk()
            ->assertExactJson(['photos' => 2, 'brands' => 1, 'people' => 1, 'teams' => 1]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        foreach ([5, 16, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom, $box, ['year' => 2026]))->assertOk()
                ->assertExactJson(['photos' => 1, 'brands' => 0, 'people' => 1, 'teams' => 0]);
        }
        $first->update(['verified' => 0]);
        $other->update(['verified' => 0]);
        foreach ([2, 16, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom, $box))->assertOk()->assertJsonPath('brands', 0);
        }
    }

    public function test_empty_year_preserves_point_and_stats_filters_but_invalid_years_are_rejected(): void
    {
        $photo = ['lat' => 52.145, 'lon' => 4.421, 'verified' => 2, 'is_public' => true];
        Photo::factory()->create(['datetime' => '2020-12-31 12:00:00'] + $photo);
        Photo::factory()->create(['datetime' => '2021-01-01 12:00:00'] + $photo);

        foreach (['/api/points' => 'total_matching', '/api/points/stats' => 'data.counts.photos'] as $endpoint => $count) {
            foreach ([[], ['year' => '']] as $params) {
                $this->getJson($this->url($params, endpoint: $endpoint))->assertOk()->assertJsonPath($count, 2);
                $range = ['from' => '2021-01-01', 'to' => '2021-01-02'];
                $this->getJson($this->url($params + $range, endpoint: $endpoint))->assertOk()->assertJsonPath($count, 1);
            }
            foreach (['0', '2016', '202x', now('UTC')->year + 1] as $year) {
                $this->getJson($this->url(['year' => $year], endpoint: $endpoint))
                    ->assertUnprocessable()->assertJsonValidationErrors('year');
            }
        }
    }

    public function test_capture_year_follows_clusters_points_summary_and_verified_stats(): void
    {
        $this->get('/global')->assertOk()->assertSee('window.mapYears');
        $this->getJson('/api/clusters/years')->assertOk();
        $base = ['lat' => 52.145, 'lon' => 4.421, 'verified' => 2];
        $first = Photo::factory()->create(['datetime' => '2020-12-31 23:59:59'] + $base);
        $pending = Photo::factory()->create(['verified' => 0, 'datetime' => '2021-01-01 00:00:00'] + $base);
        $this->brand($first, 'verified-brand');
        $this->brand($pending, 'hidden-brand');
        $this->artisan('clustering:process-dirty')->assertSuccessful();

        foreach ([5, 16, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom, null, ['year' => 2020]))->assertOk()
                ->assertExactJson(['photos' => 1, 'brands' => 1, 'people' => 1, 'teams' => 0]);
            $this->getJson($this->summaryUrl($zoom, null, ['year' => 2021]))->assertOk()
                ->assertExactJson(['photos' => 1, 'brands' => 0, 'people' => 1, 'teams' => 0]);
            $this->getJson($this->summaryUrl($zoom, null, ['year' => 2018]))->assertOk()
                ->assertExactJson(['photos' => 0, 'brands' => 0, 'people' => 0, 'teams' => 0]);
            $this->getJson($this->summaryUrl($zoom, null, ['year' => 2016]))->assertUnprocessable();
        }
        $this->getJson($this->url(['year' => 2021]))->assertOk()->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.properties.id', $pending->id);
        $this->getJson($this->url(['year' => 2021], null, '/api/points/stats'))->assertOk()
            ->assertJsonPath('data.counts.photos', 0);
        $this->getJson($this->url(['year' => 2020], null, '/api/points/stats'))->assertOk()
            ->assertJsonPath('data.counts.photos', 1);
    }

    public function test_empty_map_summary_includes_the_photo_count_and_three_metrics(): void
    {
        $bbox = ['left' => -86.92, 'right' => -86.88, 'bottom' => 35.33, 'top' => 35.36];
        foreach ([6, 7, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom, $bbox))
                ->assertOk()->assertExactJson(['photos' => 0, 'brands' => 0, 'people' => 0, 'teams' => 0]);
        }
    }

    public function test_map_summary_includes_the_whole_visible_cluster_across_the_viewport_edge(): void
    {
        foreach ([4.421, 4.427, 4.435] as $lon) {
            Photo::factory()->create(['lat' => 52.145, 'lon' => $lon, 'verified' => 0]);
        }
        app(ClusteringService::class)->clusterAllTilesForZoom(16);
        $box = ['left' => 4.423, 'right' => 4.425, 'bottom' => 52.14, 'top' => 52.15];
        $this->getJson($this->summaryUrl(16, $box))->assertOk()->assertJsonPath('people', 2);
        $this->getJson($this->summaryUrl(17, $box))->assertOk()->assertJsonPath('people', 0);
        $this->getJson('/api/map/summary?zoom=4')->assertUnprocessable();
    }

    public function test_cluster_summary_matches_dateline_and_clamped_cluster_bounds(): void
    {
        foreach ([175, -175, 0] as $lon) {
            Photo::factory()->create(['lat' => 30, 'lon' => $lon]);
        }
        $grid = app(ClusteringService::class);
        $grid->clusterGlobal(6);
        $grid->clusterAllTilesForZoom(8);

        foreach ([6, 7] as $zoom) {
            foreach ([[170, -170, 2], [-220, 220, 3], [170, 195, 1], [190, 195, 0]] as [$left, $right, $count]) {
                $box = compact('left', 'right') + ['bottom' => -93, 'top' => 100];
                $this->getJson($this->url(compact('zoom'), $box, '/api/clusters'))
                    ->assertOk()->assertJsonCount($count, 'features')
                    ->assertJsonMissingPath('features.0.properties.tile_key');
                $this->getJson($this->summaryUrl($zoom, $box))->assertOk()->assertJsonPath('people', $count);
            }
        }
        $this->getJson($this->summaryUrl(17, $box))->assertUnprocessable();
    }

    public function test_world_summary_applies_the_world_limit_before_filtering_the_view(): void
    {
        config(['clustering.max_clusters_per_request' => 1]);
        Photo::factory()->create(['lat' => 40, 'lon' => 4.42]);
        Photo::factory()->create(['lat' => 52.145, 'lon' => 4.42]);
        $grid = app(ClusteringService::class);
        $grid->clusterGlobal(6);
        $grid->clusterAllTilesForZoom(8);
        $this->getJson('/api/clusters?zoom=6')->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.geometry.coordinates.1', 40);
        $this->getJson($this->summaryUrl(6))->assertOk()->assertJsonPath('people', 0);
        $this->getJson($this->summaryUrl(7))->assertOk()->assertJsonPath('people', 1);
    }

    public function test_fractional_global_grid_preserves_boundary_cells(): void
    {
        config(['clustering.grid_sizes.6' => 0.5]);
        foreach ([4.49, 4.51] as $lon) {
            Photo::factory()->create(['lat' => 52.145, 'lon' => $lon]);
        }
        app(ClusteringService::class)->clusterGlobal(6);
        $box = ['left' => 4.48, 'right' => 4.50, 'bottom' => 52.14, 'top' => 52.15];
        $this->getJson($this->summaryUrl(6, $box))->assertOk()->assertJsonPath('people', 1);
    }

    public function test_nearby_viewports_do_not_share_a_cluster_across_the_edge(): void
    {
        Photo::factory()->create(['lat' => 52.145, 'lon' => 4.42]);
        app(ClusteringService::class)->clusterAllTilesForZoom(16);

        // Both right edges previously rounded to 4.4200 in the cluster cache key.
        foreach ([[4.41999, 0], [4.42001, 1]] as [$right, $count]) {
            $box = ['left' => 4.41, 'right' => $right, 'bottom' => 52.14, 'top' => 52.15];
            $this->getJson($this->url(['zoom' => 16], $box, '/api/clusters'))
                ->assertOk()->assertJsonCount($count, 'features');
            $this->getJson($this->summaryUrl(16, $box))
                ->assertOk()->assertJsonPath('people', $count);
        }
    }

    public function test_direct_links_refresh_points_but_cannot_force_cluster_index_rebuilds(): void
    {
        $base = ['lat' => 52.145, 'lon' => 4.421, 'verified' => 2];
        Photo::factory()->create($base);
        $grid = app(ClusteringService::class);
        $grid->clusterGlobal(6);
        $grid->clusterAllTilesForZoom(16);
        $one = ['photos' => 1, 'brands' => 0, 'people' => 1, 'teams' => 0];
        $two = ['photos' => 2, 'brands' => 1, 'people' => 2, 'teams' => 0];
        foreach ([6, 16, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom))->assertOk()->assertExactJson($one);
        }

        $new = Photo::factory()->create($base);
        $this->brand($new, 'recent-brand');
        foreach ([6, 16, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom))->assertOk()->assertExactJson($one);
            $this->getJson($this->summaryUrl($zoom), ['Cache-Control' => 'no-cache'])
                ->assertOk()->assertExactJson($zoom === 17 ? $two : $one);
        }

        // All three should see the new upload after normal cache expiry.
        $this->travel(121)->seconds();
        foreach ([6, 16, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom))->assertOk()->assertExactJson($two);
        }

        $new->update(['is_public' => false]);
        foreach ([6, 16, 17] as $zoom) {
            $this->getJson($this->summaryUrl($zoom))->assertOk()->assertExactJson($one);
        }
    }
}
