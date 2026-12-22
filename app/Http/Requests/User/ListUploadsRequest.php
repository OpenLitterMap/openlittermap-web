<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class ListUploadsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'view' => 'sometimes|string|in:all,untagged,tagged,verified,pending',
            'anchor' => 'sometimes|integer|min:1',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'tag' => 'nullable|string',
            'custom_tag' => 'nullable|string',
            'include_stats' => 'sometimes|boolean',
        ];
    }
}
