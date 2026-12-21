<?php

namespace App\Http\Requests\Points;

use App\Services\Clustering\MapYear;
use Illuminate\Foundation\Http\FormRequest;

class ClusterRequest extends FormRequest
{
    public function rules(): array
    {
        $levels = config('clustering.zoom_levels.all');
        abort_if(empty($levels), 500, 'No zoom levels configured');

        return [
            ...(MapYear::visible() ? ['year' => MapYear::rule()] : []),
            'zoom' => ['nullable', 'numeric', 'between:'.min($levels).','.max($levels)],
            'bbox' => ['nullable', 'array'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lon' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }
}
