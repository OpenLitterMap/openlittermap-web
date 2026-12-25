<?php

namespace Tests\Feature\Tags;

use App\Enums\CategoryKey;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\CategoryObject;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\LitterObjectType;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Models\Users\User;
use App\Tags\TagsConfig;
use Database\Seeders\Tags\GenerateTagsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TaggingArchitecturePhase1Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GenerateTagsSeeder::class);
    }

    // ─── Seeding verification ───

    public function test_litter_object_types_are_seeded_from_tags_config(): void
    {
        // Types are extracted from TagsConfig — count should match unique type keys
        $expectedCount = count(TagsConfig::allTypeKeys());
        $this->assertDatabaseCount('litter_object_types', $expectedCount);
    }

    public function test_all_expected_type_keys_exist(): void
    {
        $expectedKeys = TagsConfig::allTypeKeys();

        foreach ($expectedKeys as $key) {
            $this->assertDatabaseHas('litter_object_types', ['key' => $key]);
        }
    }

    public function test_unclassified_category_is_seeded(): void
    {
        $this->assertDatabaseHas('categories', ['key' => 'unclassified']);
    }

    public function test_softdrinks_category_is_seeded(): void
    {
        $this->assertDatabaseHas('categories', ['key' => 'softdrinks']);
    }

    public function test_canonical_objects_are_seeded(): void
    {
        $canonicalObjects = ['broken_glass', 'carton', 'straw_wrapper', 'pod'];

        foreach ($canonicalObjects as $key) {
            $this->assertDatabaseHas('litter_objects', ['key' => $key]);
        }
    }

    public function test_typed_clos_exist(): void
    {
        $expectedCombos = [
            ['alcohol', 'bottle'],
            ['alcohol', 'can'],
            ['alcohol', 'glass'],
            ['dumping', 'dumping'],
            ['electronics', 'battery'],
            ['marine', 'rope'],
            ['smoking', 'box'],
            ['smoking', 'pouch'],
            ['smoking', 'vape'],
            ['softdrinks', 'bottle'],
            ['softdrinks', 'can'],
            ['softdrinks', 'carton'],
            ['softdrinks', 'cup'],
        ];

        foreach ($expectedCombos as [$catKey, $objKey]) {
            $category = Category::where('key', $catKey)->first();
            $object = LitterObject::where('key', $objKey)->first();

            $this->assertNotNull($category, "Category '{$catKey}' should exist");
            $this->assertNotNull($object, "Object '{$objKey}' should exist");

            $this->assertDatabaseHas('category_litter_object', [
                'category_id' => $category->id,
                'litter_object_id' => $object->id,
            ]);
        }
    }

    public function test_alcohol_bottle_has_correct_types(): void
    {
        $clo = $this->getClo('alcohol', 'bottle');
        $typeKeys = $clo->types->pluck('key')->sort()->values()->toArray();

        $this->assertEquals(['beer', 'cider', 'premixed', 'spirits', 'unknown', 'wine'], $typeKeys);
    }

    public function test_approved_tag_destinations_are_available_in_the_seeded_catalogue(): void
    {
        foreach (config('tag_migrations.recommended') as $source => $rule) {
            if (isset($rule['hold'])) {
                continue;
            }
            $categories = isset($rule['category']) ? [$rule['category']] : $rule['categories'];
            foreach (array_unique(array_merge($categories, $rule['prepare_links'] ?? [])) as $category) {
                $link = $this->getClo($category, $rule['object']);
                $this->assertNull($link->litterObject->retired_at, $source);
                if (isset($rule['type'])) {
                    $this->assertContains($rule['type'], $link->types->pluck('key')->all(), $source);
                }
            }
        }
    }

    public function test_bag_is_shared_by_food_marine_and_other(): void
    {
        $bag = LitterObject::where('key', 'bag')->sole();
        $this->assertEqualsCanonicalizing(['food', 'marine', 'other'], $bag->categories->pluck('key')->all());
        foreach (['marine', 'other'] as $category) {
            $this->assertEqualsCanonicalizing(['plastic', 'paper', 'cloth', 'bioplastic'],
                $this->getClo($category, 'bag')->materials->pluck('key')->all());
        }
    }

    public function test_dumping_is_available_in_both_categories_with_the_same_three_sizes(): void
    {
        $catalogue = $this->getJson('/api/tags/all')->assertOk()->json();
        $object = collect($catalogue['objects'])->firstWhere('key', 'dumping');
        $this->assertEqualsCanonicalizing(['civic', 'dumping'], array_column($object['categories'], 'key'));
        $types = collect($catalogue['types'])->pluck('key', 'id');
        foreach (['civic', 'dumping'] as $category) {
            $link = $this->getClo($category, 'dumping');
            $ids = collect($catalogue['category_object_types'])->where('category_litter_object_id', $link->id)
                ->pluck('litter_object_type_id');
            $this->assertEqualsCanonicalizing(['small', 'medium', 'large'], $types->only($ids)->values()->all());
        }
    }

    public function test_civic_dumping_upgrade_preserves_typed_and_unsized_observations_on_replay(): void
    {
        $this->getClo('civic', 'dumping')->delete();
        $original = $this->getClo('dumping', 'dumping');
        $sizes = $original->types->pluck('id', 'key');
        $photo = Photo::factory()->create();
        foreach ([$sizes['small'], $sizes['medium'], $sizes['large'], null] as $index => $typeId) {
            PhotoTag::create([
                'photo_id' => $photo->id,
                'category_id' => $original->category_id,
                'litter_object_id' => $original->litter_object_id,
                'category_litter_object_id' => $original->id,
                'litter_object_type_id' => $typeId,
                'quantity' => $index + 1,
            ]);
        }
        $before = $photo->photoTags()->orderBy('id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_24_000001_add_dumping_to_civic.php');
        $migration->up();
        $civic = $this->getClo('civic', 'dumping');
        $civic->types()->detach($sizes['medium']);
        $migration->up();

        $this->assertSame($civic->id, $this->getClo('civic', 'dumping')->id);
        $this->assertSame($original->id, $this->getClo('dumping', 'dumping')->id);
        foreach ([$original, $civic] as $link) {
            $this->assertEqualsCanonicalizing($sizes->values()->all(), $link->fresh()->types->modelKeys());
        }
        $this->assertSame($before, $photo->photoTags()->orderBy('id')->get()->toArray());
    }

    public function test_marine_medium_plastic_has_its_own_catalogue_entry(): void
    {
        $link = $this->getClo('marine', 'medium_plastic');
        $this->assertSame(['plastic'], $link->materials->pluck('key')->all());
        $this->assertDatabaseMissing('litter_objects', ['key' => 'mediumplastics']);
    }

    public function test_crisp_packet_sizes_are_scoped_to_the_packet(): void
    {
        $this->assertEqualsCanonicalizing(['small', 'large'], $this->getClo('food', 'crisp_packet')->types->pluck('key')->all());
        $this->assertEmpty($this->getClo('food', 'packaging')->types);
    }

    public function test_softdrinks_can_has_correct_types(): void
    {
        $clo = $this->getClo('softdrinks', 'can');
        $typeKeys = $clo->types->pluck('key')->sort()->values()->toArray();

        $this->assertEquals(['energy', 'iced_tea', 'juice', 'soda', 'sparkling_water', 'unknown'], $typeKeys);
    }

    // ─── Model relationship tests ───

    public function test_category_object_types_relationship(): void
    {
        $clo = $this->getClo('alcohol', 'bottle');

        $this->assertGreaterThan(0, $clo->types->count());
        $this->assertInstanceOf(LitterObjectType::class, $clo->types->first());
    }

    public function test_photo_tag_category_object_relationship(): void
    {
        $category = Category::where('key', CategoryKey::Alcohol->value)->first();
        $object = LitterObject::where('key', 'bottle')->first();
        $clo = CategoryObject::where('category_id', $category->id)
            ->where('litter_object_id', $object->id)
            ->first();

        $photo = Photo::factory()->create();
        $photoTag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_id' => $category->id,
            'litter_object_id' => $object->id,
            'category_litter_object_id' => $clo->id,
            'quantity' => 1,
        ]);

        $this->assertNotNull($photoTag->categoryObject);
        $this->assertEquals($clo->id, $photoTag->categoryObject->id);
    }

    public function test_photo_tag_type_relationship(): void
    {
        $type = LitterObjectType::where('key', 'beer')->first();
        $category = Category::where('key', CategoryKey::Alcohol->value)->first();
        $object = LitterObject::where('key', 'bottle')->first();
        $clo = CategoryObject::where('category_id', $category->id)
            ->where('litter_object_id', $object->id)
            ->first();

        $photo = Photo::factory()->create();
        $photoTag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_id' => $category->id,
            'litter_object_id' => $object->id,
            'category_litter_object_id' => $clo->id,
            'litter_object_type_id' => $type->id,
            'quantity' => 1,
        ]);

        $this->assertNotNull($photoTag->type);
        $this->assertEquals('beer', $photoTag->type->key);
    }

    public function test_photo_tag_type_is_nullable(): void
    {
        $category = Category::where('key', CategoryKey::Alcohol->value)->first();
        $object = LitterObject::where('key', 'bottle')->first();
        $clo = CategoryObject::where('category_id', $category->id)
            ->where('litter_object_id', $object->id)
            ->first();

        $photo = Photo::factory()->create();
        $photoTag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_id' => $category->id,
            'litter_object_id' => $object->id,
            'category_litter_object_id' => $clo->id,
            'litter_object_type_id' => null,
            'quantity' => 1,
        ]);

        $this->assertNull($photoTag->type);
    }

    public function test_photo_tag_clo_id_is_nullable(): void
    {
        $photo = Photo::factory()->create();

        $photoTag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_id' => null,
            'litter_object_id' => null,
            'category_litter_object_id' => null,
            'quantity' => 1,
        ]);

        $this->assertNull($photoTag->category_litter_object_id);
        $this->assertDatabaseHas('photo_tags', ['id' => $photoTag->id]);
    }

    // ─── API tests ───

    public function test_get_all_tags_returns_types(): void
    {
        $response = $this->getJson('/api/tags/all');

        $response->assertOk();
        $response->assertJsonStructure([
            'categories',
            'objects',
            'materials',
            'brands',
            'types',
            'category_objects',
            'category_object_types',
        ]);
    }

    public function test_get_all_tags_excludes_unclassified(): void
    {
        $response = $this->getJson('/api/tags/all');

        $response->assertOk();

        $categoryKeys = collect($response->json('categories'))->pluck('key')->toArray();
        $this->assertNotContains('unclassified', $categoryKeys);
    }

    public function test_get_all_tags_types_have_correct_structure(): void
    {
        $response = $this->getJson('/api/tags/all');

        $response->assertOk();

        $types = $response->json('types');
        $this->assertGreaterThanOrEqual(17, count($types));

        $firstType = $types[0];
        $this->assertArrayHasKey('id', $firstType);
        $this->assertArrayHasKey('key', $firstType);
        $this->assertArrayHasKey('name', $firstType);
    }

    public function test_get_all_tags_category_objects_have_correct_structure(): void
    {
        $response = $this->getJson('/api/tags/all');

        $categoryObjects = $response->json('category_objects');
        $this->assertGreaterThan(0, count($categoryObjects));

        $first = $categoryObjects[0];
        $this->assertArrayHasKey('id', $first);
        $this->assertArrayHasKey('category_id', $first);
        $this->assertArrayHasKey('litter_object_id', $first);
    }

    public function test_get_all_tags_category_object_types_have_correct_structure(): void
    {
        $response = $this->getJson('/api/tags/all');

        $categoryObjectTypes = $response->json('category_object_types');
        $this->assertGreaterThan(0, count($categoryObjectTypes));

        $first = $categoryObjectTypes[0];
        $this->assertArrayHasKey('category_litter_object_id', $first);
        $this->assertArrayHasKey('litter_object_type_id', $first);
    }

    // ─── Seeder idempotency ───

    public function test_seeder_is_idempotent(): void
    {
        $typeCountBefore = LitterObjectType::count();
        $cotCountBefore = DB::table('category_object_types')->count();

        // Run seeder again
        $this->seed(GenerateTagsSeeder::class);

        $this->assertEquals($typeCountBefore, LitterObjectType::count());
        $this->assertEquals($cotCountBefore, DB::table('category_object_types')->count());
    }

    // ─── Helpers ───

    protected function getClo(string $categoryKey, string $objectKey): CategoryObject
    {
        $category = Category::where('key', $categoryKey)->first();
        $object = LitterObject::where('key', $objectKey)->first();

        return CategoryObject::where('category_id', $category->id)
            ->where('litter_object_id', $object->id)
            ->first();
    }
}
