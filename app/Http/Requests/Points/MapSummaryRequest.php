<?php

namespace App\Http\Requests\Points;

class MapSummaryRequest extends PointsStatsRequest
{
    public function rules(): array
    {
        if ((int) $this->input('zoom') >= 17) {
            return parent::rules();
        }

        // Leaflet bounds can extend past the world. Match the same unwrapped centroid test as the readout.
        return [
            'zoom' => 'required|integer|between:2,16',
            'bbox.left' => 'required|numeric',
            'bbox.right' => 'required|numeric|gt:bbox.left',
            'bbox.bottom' => 'required|numeric',
            'bbox.top' => 'required|numeric|gt:bbox.bottom',
        ];
    }

    protected function validateBbox($validator): void
    {
        if ((int) $this->input('zoom') >= 17) {
            parent::validateBbox($validator);
        }
    }
}
