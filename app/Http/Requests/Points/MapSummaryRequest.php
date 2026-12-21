<?php

namespace App\Http\Requests\Points;

use App\Services\Clustering\MapYear;

class MapSummaryRequest extends PointsStatsRequest
{
    private const POINT_ZOOM = 17;

    public function usesPoints(): bool
    {
        return $this->integer('zoom') >= self::POINT_ZOOM;
    }

    public function rules(): array
    {
        if ($this->usesPoints()) {
            return parent::rules();
        }

        // Leaflet bounds can extend past the world. Match the same unwrapped centroid test as the readout.
        return [
            ...(MapYear::visible() ? ['year' => MapYear::rule()] : []),
            'zoom' => 'required|integer|between:2,'.(self::POINT_ZOOM - 1),
            'bbox.left' => 'required|numeric',
            'bbox.right' => 'required|numeric|different:bbox.left',
            'bbox.bottom' => 'required|numeric',
            'bbox.top' => 'required|numeric|gt:bbox.bottom',
        ];
    }

    protected function validateBbox($validator): void
    {
        if ($this->usesPoints()) {
            parent::validateBbox($validator);
        }
    }
}
