<?php

namespace App\Actions\Locations;

use App\Exceptions\GeocodingException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;

class ReverseGeocodeLocationAction
{
    private const int DEFAULT_RETRY_SECONDS = 30;

    public function __construct(private Client $client) {}

    /**
     * Cache successful LocationIQ results at roughly 111 m precision.
     *
     * @throws GeocodingException
     */
    public function run(float $latitude, float $longitude): array
    {
        $cacheKey = sprintf('geocode:%s:%s', round($latitude, 3), round($longitude, 3));

        return Cache::remember($cacheKey, now()->addDays(30), function () use ($latitude, $longitude): array {
            try {
                $response = $this->client->get('https://eu1.locationiq.com/v1/reverse.php', [
                    'query' => [
                        'format' => 'json',
                        'key' => config('services.location.secret'),
                        'lat' => $latitude,
                        'lon' => $longitude,
                        'zoom' => 20,
                    ],
                    'http_errors' => false,
                    'connect_timeout' => 3,
                    'timeout' => 10,
                ]);
            } catch (GuzzleException) {
                // Guzzle's exception message includes the full URL with the key and coordinates.
                throw new GeocodingException('LocationIQ request failed', retryAfter: self::DEFAULT_RETRY_SECONDS);
            }

            $status = $response->getStatusCode();
            if ($status === 404) {
                throw new GeocodingException('No location found for coordinates');
            }
            if ($status !== 200) {
                $seconds = (int) $response->getHeaderLine('Retry-After');
                throw new GeocodingException(
                    "LocationIQ returned HTTP {$status}",
                    retryAfter: $seconds > 0 ? $seconds : self::DEFAULT_RETRY_SECONDS,
                );
            }

            $result = json_decode((string) $response->getBody(), true);
            if (! is_array($result['address'] ?? null) || ! isset($result['display_name'])) {
                throw new GeocodingException('Invalid LocationIQ response', retryAfter: self::DEFAULT_RETRY_SECONDS);
            }

            return $result;
        });
    }
}
