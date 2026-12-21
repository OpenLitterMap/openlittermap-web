<?php

namespace App\Listeners\Locations\Twitter;

use App\Events\NewCityAdded;
use App\Helpers\Social;

class TweetNewCity
{
    /**
     * Handle the event.
     *
     * Note: Photo is not created yet
     *
     * @param  NewCityAdded  $event
     * @return void
     */
    public function handle (NewCityAdded $event)
    {
        $link = $this->link($event);

        if (app()->environment() === 'production')
        {
            Social::text(
                "A new city has been added. Say hello to $event->city, $event->state, $event->country! "
                . $link ?: ''
            );
        }
    }

    /**
     * Map link for the city's first photo, or null when no public location is known.
     */
    public function link(NewCityAdded $event): ?string
    {
        if ($event->cityId === null || $event->lat === null || $event->lon === null) {
            return null;
        }

        $link = "https://openlittermap.com/global?lat=" . $event->lat . "&lon=" . $event->lon . "&zoom=16";

        if ($event->photoId !== null) {
            $link .= "&photoId=" . $event->photoId;
        }

        return $link;
    }
}
