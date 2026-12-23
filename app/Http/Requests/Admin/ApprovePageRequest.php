<?php

namespace App\Http\Requests\Admin;

final class ApprovePageRequest extends AdminReviewRequest
{
    public function rules(): array
    {
        return [
            ...$this->filterRules(),
            'user_id' => ['required', 'integer', 'in:'.$this->route('user')],
            'photos' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'photos.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'photos.*.revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function revisions(): array
    {
        return collect($this->validated('photos'))
            ->mapWithKeys(fn ($photo) => [(int) $photo['id'] => $photo['revision']])->all();
    }
}
