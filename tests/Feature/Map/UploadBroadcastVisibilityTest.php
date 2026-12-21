<?php

namespace Tests\Feature\Map;

use App\Events\ImageUploaded;
use App\Events\NewCityAdded;
use App\Listeners\Locations\Twitter\TweetNewCity;
use App\Models\Teams\Team;
use App\Models\Teams\TeamType;
use App\Models\Users\User;
use Illuminate\Support\Facades\Event;
use Tests\Feature\HasPhotoUploads;
use Tests\TestCase;

class UploadBroadcastVisibilityTest extends TestCase
{
    use HasPhotoUploads;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPhotoUploads();
    }

    public function test_a_public_upload_is_broadcast_with_its_location(): void
    {
        Event::fake([ImageUploaded::class, NewCityAdded::class]);

        $this->uploadAs(User::factory()->create());

        Event::assertDispatched(ImageUploaded::class);
        Event::assertDispatched(
            NewCityAdded::class,
            fn ($e) => $e->lat !== null && $e->lon !== null && $e->photoId !== null
        );
    }

    public function test_a_private_upload_is_not_broadcast_and_its_new_city_carries_no_location(): void
    {
        Event::fake([ImageUploaded::class, NewCityAdded::class]);

        $this->uploadAs(User::factory()->create(), ['is_public' => false]);

        Event::assertNotDispatched(ImageUploaded::class);
        Event::assertDispatched(
            NewCityAdded::class,
            fn ($e) => $e->lat === null && $e->lon === null && $e->photoId === null
        );
    }

    public function test_a_school_upload_is_not_broadcast_and_its_new_city_carries_no_location(): void
    {
        Event::fake([ImageUploaded::class, NewCityAdded::class]);

        $schoolType = TeamType::firstOrCreate(['team' => 'school'], ['team' => 'school']);
        $teacher = User::factory()->create();
        $team = Team::factory()->create([
            'type_id' => $schoolType->id,
            'leader' => $teacher->id,
            'safeguarding' => true,
            'is_trusted' => false,
        ]);
        $student = User::factory()->create(['active_team' => $team->id, 'verification_required' => true]);
        $team->users()->attach([$teacher->id, $student->id]);

        $photoId = $this->uploadAs($student);

        $this->assertFalse((bool) \App\Models\Photo::find($photoId)->is_public);
        Event::assertNotDispatched(ImageUploaded::class);
        Event::assertDispatched(
            NewCityAdded::class,
            fn ($e) => $e->lat === null && $e->lon === null && $e->photoId === null
        );
    }

    public function test_new_city_link_needs_coordinates(): void
    {
        $listener = app(TweetNewCity::class);

        $this->assertNull($listener->link(new NewCityAdded('Cork', 'Munster', 'Ireland', now(), 5)));
        $this->assertSame(
            'https://openlittermap.com/global?lat=51.9&lon=-8.47&zoom=16&photoId=9',
            $listener->link(new NewCityAdded('Cork', 'Munster', 'Ireland', now(), 5, 51.9, -8.47, 9))
        );
    }

    private function uploadAs(User $user, array $extra = []): int
    {
        $imageAttributes = $this->getImageAndAttributes();

        $response = $this->actingAs($user)->postJson('/api/v3/upload', array_merge([
            'photo' => $imageAttributes['file'],
            'lat' => $imageAttributes['latitude'],
            'lon' => $imageAttributes['longitude'],
            'date' => $imageAttributes['dateTime']->timestamp,
            'model' => 'test model',
        ], $extra));

        $response->assertOk();

        return $response->json('photo_id');
    }
}
