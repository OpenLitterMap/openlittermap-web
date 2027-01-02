<?php

namespace Tests\Feature\Tags;

use App\Enums\CategoryKey;
use App\Models\Photo;
use App\Models\Users\User;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\PhotoTagExtraTags;
use App\Services\Tags\TagSummaryService;
use Database\Seeders\Tags\GenerateTagsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TagSummaryServiceTest extends TestCase
{
    use RefreshDatabase;

    protected TagSummaryService $service;

    public function setUp(): void
    {
        parent::setUp();

        $this->seed(GenerateTagsSeeder::class);

        $this->service = new TagSummaryService();
    }

    #[Test]
    public function it_generates_basic_summary_with_object_only(): void
    {
        $photo = Photo::factory()->create();
        $category = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $object = LitterObject::firstWhere('key', 'can');

        PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $this->getCloId($category->id, $object->id),
            'category_id' => $category->id,
            'litter_object_id' => $object->id,
            'quantity' => 2,
        ]);

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals(2, $summary['totals']['tags']);
        $this->assertEquals(2, $summary['totals']['objects']);
        $this->assertEquals(2, $summary['totals']['categories'][$category->key][$object->key]);
    }

    #[Test]
    public function it_counts_brands_and_materials_correctly(): void
    {
        $photo = Photo::factory()->create();
        $category = Category::firstWhere('key', CategoryKey::Softdrinks->value);
        $object = LitterObject::firstWhere('key', 'can');

        $tag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $this->getCloId($category->id, $object->id),
            'category_id' => $category->id,
            'litter_object_id' => $object->id,
            'quantity' => 1,
        ]);

        PhotoTagExtraTags::insert([
            [
                'photo_tag_id' => $tag->id,
                'tag_type' => 'brand',
                'tag_type_id' => 101,
                'quantity' => 1,
            ],
            [
                'photo_tag_id' => $tag->id,
                'tag_type' => 'material',
                'tag_type_id' => 202,
                'quantity' => 1,
            ],
        ]);

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals(1, $summary['totals']['brands']);
        $this->assertEquals(1, $summary['totals']['materials']);
        $this->assertEquals(1, $summary['totals']['categories'][$category->key]['brands'][101]);
        $this->assertEquals(1, $summary['totals']['categories'][$category->key]['materials'][202]);
    }

    #[Test]
    public function it_handles_custom_tags_without_objects(): void
    {
        $photo = Photo::factory()->create();

        $photoTag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $this->getUnclassifiedOtherCloId(),
            'category_id' => null,
            'litter_object_id' => null,
            'quantity' => 1,
        ]);

        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag->id,
            'tag_type' => 'custom',
            'tag_type_id' => 555,
            'quantity' => 2,
        ]);

        PhotoTagExtraTags::create([
            'photo_tag_id' => $photoTag->id,
            'tag_type' => 'custom',
            'tag_type_id' => 555,
            'quantity' => 2,
        ]);

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals(5, $summary['totals']['tags']);                 // 1 base tag + 2 + 2 custom quantities
        $this->assertEquals(8, $summary['totals']['custom_tags']);          // 2 + 2 counted in 2 places
        $this->assertEquals(4, $summary['totals']['categories']['uncategorized']['custom_tags'][555]);
        $this->assertEquals(4, $summary['totals']['categories']['custom_tags'][555]);

    }

    #[Test]
    public function it_populates_metadata_correctly(): void
    {
        $photo = Photo::factory()->create([
            'user_id' => User::factory()->create()->id,
            'datetime' => now(),
            'remaining' => false,
        ]);

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals($photo->id, $summary['metadata']['photo_id']);
        $this->assertEquals($photo->user_id, $summary['metadata']['user_id']);
        $this->assertEquals(!$photo->remaining, $summary['metadata']['picked_up']);
    }

    #[Test]
    public function it_handles_multiple_tags_in_one_category(): void
    {
        $photo = Photo::factory()->create();
        $category = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $can = LitterObject::firstWhere('key', 'can');
        $bottle = LitterObject::firstWhere('key', 'bottle');

        PhotoTag::create(['photo_id' => $photo->id, 'category_litter_object_id' => $this->getCloId($category->id, $can->id), 'category_id' => $category->id, 'litter_object_id' => $can->id, 'quantity' => 2]);
        PhotoTag::create(['photo_id' => $photo->id, 'category_litter_object_id' => $this->getCloId($category->id, $bottle->id), 'category_id' => $category->id, 'litter_object_id' => $bottle->id, 'quantity' => 1]);

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals(3, $summary['totals']['tags']);
        $this->assertEquals(3, $summary['totals']['objects']);
        $this->assertEquals(2, $summary['totals']['categories']['alcohol']['can']);
        $this->assertEquals(1, $summary['totals']['categories']['alcohol']['bottle']);
    }

    #[Test]
    public function it_handles_multiple_categories(): void
    {
        $photo = Photo::factory()->create();
        $alcohol = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $smoking = Category::firstWhere('key', CategoryKey::Smoking->value);
        $can = LitterObject::firstWhere('key', 'can');
        $butts = LitterObject::firstWhere('key', 'butts');

        PhotoTag::create(['photo_id' => $photo->id, 'category_litter_object_id' => $this->getCloId($alcohol->id, $can->id), 'category_id' => $alcohol->id, 'litter_object_id' => $can->id, 'quantity' => 1]);
        PhotoTag::create(['photo_id' => $photo->id, 'category_litter_object_id' => $this->getCloId($smoking->id, $butts->id), 'category_id' => $smoking->id, 'litter_object_id' => $butts->id, 'quantity' => 2]);

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals(3, $summary['totals']['tags']);
        $this->assertEquals(1, $summary['totals']['categories']['alcohol']['can']);
        $this->assertEquals(2, $summary['totals']['categories']['smoking']['butts']);
    }

    #[Test]
    public function it_handles_empty_photo_summary(): void
    {
        $photo = Photo::factory()->create();

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals(0, $summary['totals']['tags']);
        $this->assertEquals(0, $summary['totals']['objects']);
        $this->assertEmpty($summary['totals']['categories']);
    }

    #[Test]
    public function it_handles_duplicate_extras_with_different_indexes(): void
    {
        $photo = Photo::factory()->create();
        $category = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $object = LitterObject::firstWhere('key', 'can');

        $tag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $this->getCloId($category->id, $object->id),
            'category_id' => $category->id,
            'litter_object_id' => $object->id,
            'quantity' => 1,
        ]);

        PhotoTagExtraTags::create(['photo_tag_id' => $tag->id, 'tag_type' => 'brand', 'tag_type_id' => 999, 'quantity' => 1]);
        PhotoTagExtraTags::create(['photo_tag_id' => $tag->id, 'tag_type' => 'brand', 'tag_type_id' => 999, 'quantity' => 2]);

        $this->service->generateTagSummary($photo);
        $summary = $photo->fresh()->summary;

        $this->assertEquals(3, $summary['totals']['brands']);
        $this->assertEquals(3, $summary['totals']['categories']['alcohol']['brands'][999]);
    }
}
