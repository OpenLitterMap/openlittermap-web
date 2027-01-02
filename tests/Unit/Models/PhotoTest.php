<?php

namespace Tests\Unit\Models;

use App\Models\AI\Annotation;
use App\Models\Litter\Categories\Alcohol;
use App\Models\Litter\Categories\Art;
use App\Models\Litter\Categories\Brand;
use App\Models\Litter\Categories\Coastal;
use App\Models\Litter\Categories\Coffee;
use App\Models\Litter\Categories\Dogshit;
use App\Models\Litter\Categories\Dumping;
use App\Models\Litter\Categories\Food;
use App\Models\Litter\Categories\Industrial;
use App\Models\Litter\Categories\Other;
use App\Models\Litter\Categories\Sanitary;
use App\Models\Litter\Categories\Smoking;
use App\Models\Litter\Categories\SoftDrinks;
use App\Models\Litter\Categories\TrashDog;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Location\City;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PhotoTest extends TestCase
{
    // ─── Schema ───

    public function test_photos_database_has_expected_columns(): void
    {
        $this->assertTrue(
            Schema::hasColumns('photos', [
                // Core
                'id', 'user_id', 'filename', 'model', 'datetime', 'lat', 'lon',
                'verification', 'verified', 'remaining', 'platform',
                'is_public', 'created_at', 'updated_at', 'deleted_at',

                // Location FKs
                'country_id', 'state_id', 'city_id',

                // v5 tagging
                'summary', 'xp', 'total_tags', 'total_brands',
                'migrated_at', 'address_array',

                // v5 metrics processing
                'processed_at', 'processed_fp', 'processed_tags', 'processed_xp',

                // Legacy (still in schema, removed post-migration)
                'result_string',

                // Category FKs (deprecated — removed post-migration)
                'smoking_id', 'alcohol_id', 'coffee_id', 'food_id',
                'softdrinks_id', 'dumping_id', 'sanitary_id', 'industrial_id',
                'other_id', 'coastal_id', 'art_id', 'brands_id',
                'trashdog_id', 'dogshit_id', 'material_id',
                'drugs_id', 'pathways_id',

                // Verification / admin
                'verified_by',

                // Bounding box / AI
                'bounding_box',
                'bbox_skipped', 'skipped_by', 'bbox_assigned_to',
                'bbox_verification_assigned_to', 'five_hundred_square_filepath',

                // Clustering
                'tile_key', 'cell_x', 'cell_y',

                // Spatial
                'geom',

                // Teams
                'team_id', 'team_approved_at', 'team_approved_by',
                'participant_id',
            ])
        );
    }

    public function test_photos_table_does_not_have_dropped_columns(): void
    {
        $droppedColumns = [
            'display_name', 'location', 'road',
            'city', 'county', 'country', 'country_code',
            'geohash', 'total_litter',
            'suburb', 'state_district',
            'incorrect_verification', 'wrong_tags', 'wrong_tags_by',
            'generated', 'political_id',
        ];

        foreach ($droppedColumns as $column) {
            $this->assertFalse(
                Schema::hasColumn('photos', $column),
                "Column '{$column}' should have been dropped but still exists"
            );
        }
    }

    // ─── Casts ───

    public function test_a_photo_has_proper_casts(): void
    {
        $casts = Photo::factory()->create()->getCasts();

        $this->assertContains('datetime', $casts);
        $this->assertEquals('array', $casts['summary']);
        $this->assertEquals('array', $casts['address_array']);
        $this->assertEquals('integer', $casts['xp']);
    }

    // ─── Accessors ───

    public function test_a_photo_has_selected_attribute(): void
    {
        $photo = Photo::factory()->create();

        $this->assertFalse($photo->selected);
    }

    public function test_picked_up_is_derived_from_first_tag_not_remaining(): void
    {
        // Untagged (no summary) → null, regardless of the deprecated `remaining` column.
        $untagged = Photo::factory()->create(['remaining' => true]);
        $this->assertNull($untagged->picked_up);

        // First tag picked up → true, even though `remaining` says "not picked up".
        $pickedUp = Photo::factory()->create([
            'remaining' => true,
            'summary' => ['tags' => [['picked_up' => true]]],
        ]);
        $this->assertTrue($pickedUp->picked_up);

        // First tag not picked up → false.
        $notPickedUp = Photo::factory()->create([
            'summary' => ['tags' => [['picked_up' => false]]],
        ]);
        $this->assertFalse($notPickedUp->picked_up);
    }

    public function test_a_photo_display_name_is_null_without_address_array(): void
    {
        $photo = Photo::factory()->create([
            'address_array' => null,
        ]);

        $this->assertNull($photo->display_name);
    }

    // ─── v5 Relationships ───

    public function test_a_photo_has_photo_tags_relationship(): void
    {
        $photo = Photo::factory()->create();

        $this->assertInstanceOf(Collection::class, $photo->photoTags);
        $this->assertCount(0, $photo->photoTags);
    }

    public function test_a_photo_has_a_user(): void
    {
        $user = User::factory()->create();
        $photo = Photo::factory()->create([
            'user_id' => $user->id,
        ]);

        $this->assertInstanceOf(User::class, $photo->user);
        $this->assertTrue($user->is($photo->user));
    }

    public function test_a_photo_has_a_country_relation(): void
    {
        $country = Country::factory()->create();
        $photo = Photo::factory()->create([
            'country_id' => $country->id,
        ]);

        $this->assertInstanceOf(Country::class, $photo->countryRelation);
        $this->assertTrue($country->is($photo->countryRelation));
    }

    public function test_a_photo_has_a_state_relation(): void
    {
        $state = State::factory()->create();
        $photo = Photo::factory()->create([
            'state_id' => $state->id,
        ]);

        $this->assertInstanceOf(State::class, $photo->stateRelation);
        $this->assertTrue($state->is($photo->stateRelation));
    }

    public function test_a_photo_has_a_city_relation(): void
    {
        $city = City::factory()->create();
        $photo = Photo::factory()->create([
            'city_id' => $city->id,
        ]);

        $this->assertInstanceOf(City::class, $photo->cityRelation);
        $this->assertTrue($city->is($photo->cityRelation));
    }

    public function test_a_photo_has_a_team_relationship(): void
    {
        $team = Team::factory()->create();
        $photo = Photo::factory()->create([
            'team_id' => $team->id,
        ]);

        $this->assertInstanceOf(Team::class, $photo->team);
        $this->assertTrue($team->is($photo->team));
    }

    public function test_a_photo_has_many_boxes(): void
    {
        $photo = Photo::factory()->create();

        $annotation = Annotation::factory()->create([
            'photo_id' => $photo->id,
        ]);

        $this->assertInstanceOf(Collection::class, $photo->boxes);
        $this->assertCount(1, $photo->boxes);
        $this->assertTrue($annotation->is($photo->boxes->first()));
    }

    // ─── Deprecated (needed for v5 migration — delete post-migration) ───

    /** @deprecated Remove after v5 migration - tests Photo::categories() */
    public function test_photos_have_categories(): void
    {
        $this->assertNotEmpty(Photo::categories());
        $this->assertEqualsCanonicalizing(
            [
                'smoking', 'food', 'coffee', 'alcohol', 'softdrinks',
                'sanitary', 'coastal', 'dumping', 'industrial', 'brands',
                'dogshit', 'art', 'material', 'other',
            ],
            Photo::categories()
        );
    }

    /** @deprecated Remove after v5 migration - tests Photo::getBrands() */
    public function test_photos_have_brands(): void
    {
        $this->assertNotEmpty(Photo::getBrands());
        $this->assertEquals(Brand::types(), Photo::getBrands());
    }

    /** @deprecated Remove after v5 migration - tests $photo->translate() */
    public function test_a_photo_has_a_translated_string_of_its_categories(): void
    {
        $smoking = Smoking::factory()->create();
        $food = Food::factory()->create();
        $photo = Photo::factory()->create([
            'smoking_id' => $smoking->id,
            'food_id' => $food->id,
        ]);

        $photo->translate();

        $this->assertEquals(
            $smoking->translate() . $food->translate(),
            $photo->result_string
        );
    }

    /** @deprecated Remove after v5 migration - tests $photo->tags() */
    public function test_a_photo_removes_empty_tags_from_categories(): void
    {
        $smoking = Smoking::factory([
            'butts' => 1, 'lighters' => null,
        ])->create();
        $brands = Brand::factory([
            'walkers' => 1, 'amazon' => null,
        ])->create();
        $photo = Photo::factory()->create([
            'smoking_id' => $smoking->id,
            'brands_id' => $brands->id,
        ]);

        $this->assertEquals(1, $photo->smoking->butts);
        $this->assertEquals(1, $photo->brands->walkers);

        $this->assertArrayHasKey(
            'lighters', $photo->smoking->getAttributes()
        );
        $this->assertArrayHasKey(
            'amazon', $photo->brands->getAttributes()
        );

        $photo->tags();

        $this->assertEquals(1, $photo->smoking->butts);
        $this->assertEquals(1, $photo->brands->walkers);

        $this->assertArrayNotHasKey(
            'lighters', $photo->smoking->getAttributes()
        );
        $this->assertArrayNotHasKey(
            'amazon', $photo->brands->getAttributes()
        );
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_smoking_relationship(): void
    {
        $smoking = Smoking::factory()->create();
        $photo = Photo::factory()->create(['smoking_id' => $smoking->id]);

        $this->assertInstanceOf(Smoking::class, $photo->smoking);
        $this->assertTrue($smoking->is($photo->smoking));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_food_relationship(): void
    {
        $food = Food::factory()->create();
        $photo = Photo::factory()->create(['food_id' => $food->id]);

        $this->assertInstanceOf(Food::class, $photo->food);
        $this->assertTrue($food->is($photo->food));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_coffee_relationship(): void
    {
        $coffee = Coffee::factory()->create();
        $photo = Photo::factory()->create(['coffee_id' => $coffee->id]);

        $this->assertInstanceOf(Coffee::class, $photo->coffee);
        $this->assertTrue($coffee->is($photo->coffee));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_softdrinks_relationship(): void
    {
        $softdrinks = SoftDrinks::factory()->create();
        $photo = Photo::factory()->create(['softdrinks_id' => $softdrinks->id]);

        $this->assertInstanceOf(SoftDrinks::class, $photo->softdrinks);
        $this->assertTrue($softdrinks->is($photo->softdrinks));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_an_alcohol_relationship(): void
    {
        $alcohol = Alcohol::factory()->create();
        $photo = Photo::factory()->create(['alcohol_id' => $alcohol->id]);

        $this->assertInstanceOf(Alcohol::class, $photo->alcohol);
        $this->assertTrue($alcohol->is($photo->alcohol));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_sanitary_relationship(): void
    {
        $sanitary = Sanitary::factory()->create();
        $photo = Photo::factory()->create(['sanitary_id' => $sanitary->id]);

        $this->assertInstanceOf(Sanitary::class, $photo->sanitary);
        $this->assertTrue($sanitary->is($photo->sanitary));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_dumping_relationship(): void
    {
        $dumping = Dumping::factory()->create();
        $photo = Photo::factory()->create(['dumping_id' => $dumping->id]);

        $this->assertInstanceOf(Dumping::class, $photo->dumping);
        $this->assertTrue($dumping->is($photo->dumping));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_an_other_relationship(): void
    {
        $other = Other::factory()->create();
        $photo = Photo::factory()->create(['other_id' => $other->id]);

        $this->assertInstanceOf(Other::class, $photo->other);
        $this->assertTrue($other->is($photo->other));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_an_industrial_relationship(): void
    {
        $industrial = Industrial::factory()->create();
        $photo = Photo::factory()->create(['industrial_id' => $industrial->id]);

        $this->assertInstanceOf(Industrial::class, $photo->industrial);
        $this->assertTrue($industrial->is($photo->industrial));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_coastal_relationship(): void
    {
        $coastal = Coastal::factory()->create();
        $photo = Photo::factory()->create(['coastal_id' => $coastal->id]);

        $this->assertInstanceOf(Coastal::class, $photo->coastal);
        $this->assertTrue($coastal->is($photo->coastal));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_an_art_relationship(): void
    {
        $art = Art::factory()->create();
        $photo = Photo::factory()->create(['art_id' => $art->id]);

        $this->assertInstanceOf(Art::class, $photo->art);
        $this->assertTrue($art->is($photo->art));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_brands_relationship(): void
    {
        $brands = Brand::factory()->create();
        $photo = Photo::factory()->create(['brands_id' => $brands->id]);

        $this->assertInstanceOf(Brand::class, $photo->brands);
        $this->assertTrue($brands->is($photo->brands));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_trashdog_relationship(): void
    {
        $trashdog = TrashDog::factory()->create();
        $photo = Photo::factory()->create(['trashdog_id' => $trashdog->id]);

        $this->assertInstanceOf(TrashDog::class, $photo->trashdog);
        $this->assertTrue($trashdog->is($photo->trashdog));
    }

    /** @deprecated Remove after v5 migration */
    public function test_a_photo_has_a_dogshit_relationship(): void
    {
        $dogshit = Dogshit::factory()->create();
        $photo = Photo::factory()->create(['dogshit_id' => $dogshit->id]);

        $this->assertInstanceOf(Dogshit::class, $photo->dogshit);
        $this->assertTrue($dogshit->is($photo->dogshit));
    }

    public function test_scope_leaves_out_photos_from_users_who_opted_out_of_tagging(): void
    {
        $allowed = Photo::factory()->create();
        Photo::factory()->create([
            'user_id' => User::factory()->create(['prevent_others_tagging_my_photos' => true])->id,
        ]);

        $this->assertSame(
            [$allowed->id],
            Photo::query()->onlyFromUsersThatAllowTagging()->pluck('id')->all()
        );
    }
}
