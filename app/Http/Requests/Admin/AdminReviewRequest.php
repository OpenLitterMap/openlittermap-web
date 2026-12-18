<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\AdminReviewFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'country_id' => [
                'nullable', 'required_with:state_id', 'required_if:missing_location,state',
                'prohibited_if:missing_location,country', 'integer', 'min:1', 'exists:countries,id',
            ],
            'state_id' => [
                'nullable', 'prohibited_if:missing_location,country,state', 'integer', 'min:1',
                Rule::exists('states', 'id')->where('country_id', $this->integer('country_id')),
            ],
            'missing_location' => ['nullable', 'string', 'in:country,state'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'photo_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('date_from'), 'after_or_equal:date_from')],
        ];
    }

    public function filters(): AdminReviewFilters
    {
        return new AdminReviewFilters(array_filter($this->validated(), fn ($value) => filled($value)));
    }
}
