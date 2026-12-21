<?php

namespace App\Events;

use App\Models\Location\City;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Photo;
use App\Models\Users\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class ImageUploaded implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    // For Websockets
    public $city, $state, $country, $countryCode, $teamName, $isUserVerified, $isPickedUp, $photoSource;

    // For CheckContributors
    public $photoId, $userId, $user, $countryId, $stateId, $cityId, $latitude, $longitude, $teamId;

    /**
     * Create a new event instance.
     *
     * @return void
     */
    public function __construct (
        User $user,
        Photo $photo,
        Country $country,
        ?State $state,
        ?City $city
    )
    {
        $masked = $photo->hidesMapIdentity();
        $this->user = [
            'name' => ! $masked && $user->show_name_maps ? $user->name : '',
            'username' => ! $masked && $user->show_username_maps ? $user->username : '',
        ];
        $this->city = $city?->city;
        $this->state = $state?->state;
        $this->country = $country->country;
        $this->countryCode = $country->shortcode;
        $this->teamName = $masked ? null : $photo->team?->name;
        $this->userId = $masked ? null : $user->id;
        $this->photoId = $photo->id;
        $this->countryId = $country->id;
        $this->stateId = $state?->id;
        $this->cityId = $city?->id;
        $this->latitude = $photo->lat;
        $this->longitude = $photo->lon;
        $this->isUserVerified = $masked ? null : $user->is_trusted;
        $this->teamId = $masked ? null : $photo->team_id;
        $this->isPickedUp = $photo->verified?->isPublicReady() ? $photo->picked_up : null;
        $this->photoSource = $photo->platform;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel|array
     */
    public function broadcastOn ()
    {
        return new Channel('main');
    }
}
