<?php

namespace Tests\Feature\Map;

use App\Events\ImageUploaded;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Photo;
use App\Events\NewCityAdded;
use App\Events\NewCountryAdded;
use App\Events\NewStateAdded;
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
        Event::fake([ImageUploaded::class, NewCityAdded::class, NewCountryAdded::class, NewStateAdded::class]);

        $this->uploadAs(User::factory()->create());

        Event::assertDispatched(ImageUploaded::class);
        Event::assertDispatched(
            NewCityAdded::class,
            fn ($e) => $e->lat !== null && $e->lon !== null && $e->photoId !== null
        );
    }

    public function test_a_private_upload_emits_no_public_announcements(): void
    {
        Event::fake([ImageUploaded::class, NewCityAdded::class, NewCountryAdded::class, NewStateAdded::class]);

        $this->uploadAs(User::factory()->create(), ['is_public' => false]);

        Event::assertNotDispatched(ImageUploaded::class);
        Event::assertNotDispatched(NewCityAdded::class);
        Event::assertNotDispatched(NewCountryAdded::class);
        Event::assertNotDispatched(NewStateAdded::class);
    }

    public function test_a_school_upload_emits_no_public_announcements(): void
    {
        Event::fake([ImageUploaded::class, NewCityAdded::class, NewCountryAdded::class, NewStateAdded::class]);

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
        Event::assertNotDispatched(NewCityAdded::class);
        Event::assertNotDispatched(NewCountryAdded::class);
        Event::assertNotDispatched(NewStateAdded::class);
    }

    public function test_safeguarded_community_upload_keeps_location_without_uploader_identity(): void
    {
        Event::fake([ImageUploaded::class, NewCityAdded::class, NewCountryAdded::class, NewStateAdded::class]);
        $team = Team::factory()->create(['safeguarding' => true]);
        $member = User::factory()->create([
            'active_team' => $team->id, 'show_name_maps' => true, 'show_username_maps' => true,
        ]);
        $team->users()->attach($member->id);
        $id = $this->uploadAs($member);

        Event::assertDispatched(ImageUploaded::class, fn ($event) =>
            $event->photoId === $id && $event->userId === null && $event->teamId === null
            && $event->teamName === null && $event->user === ['name' => '', 'username' => '']
        );
        Event::assertDispatched(NewCountryAdded::class, fn ($event) => $event->userId === null);
        Event::assertDispatched(NewStateAdded::class, fn ($event) => $event->userId === null);
    }

    public function test_tag_broadcast_requires_a_public_verified_non_safeguarded_community_photo(): void
    {
        $photo = Photo::factory()->create(['verified' => 2, 'is_public' => false]);
        $event = new TagsVerifiedByAdmin($photo->id, $photo->user_id, $photo->country_id, $photo->state_id);
        $this->assertFalse($event->broadcastWhen());
        $photo->update(['is_public' => true, 'verified' => 0]);
        $this->assertFalse($event->broadcastWhen());
        $photo->update(['verified' => 2]);
        $this->assertTrue($event->broadcastWhen());

        $team = Team::factory()->create(['safeguarding' => true]);
        $photo->update(['team_id' => $team->id]);
        $this->assertFalse($event->broadcastWhen());
        $school = TeamType::firstOrCreate(['team' => 'school']);
        $team->update(['type_id' => $school->id, 'safeguarding' => false]);
        $this->assertFalse($event->broadcastWhen());
        $photo->delete();
        $this->assertFalse($event->broadcastWhen());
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
