<?php

namespace App\Http\Requests\Api;

use App\Enums\VerificationStatus;
use App\Models\Photo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PhotoTagsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $photo = Photo::find($this->input('photo_id'));

        // If photo doesn't exist, let validation handle it (422)
        if (! $photo) {
            return true;
        }

        // Ownership check (403)
        if ($photo->user_id !== $this->user()->id) {
            return false;
        }

        // Participant isolation — can only tag own photos
        if ($participant = $this->attributes->get('participant')) {
            if ((int) $photo->participant_id !== (int) $participant->id) {
                return false;
            }
        }

        // A revisioned retry can only read the existing result. The controller
        // checks approval and the saved summary again under the write lock.
        if ($photo->verified->value >= VerificationStatus::VERIFIED->value
            && (! $this->has('revision') || $photo->summary === null)) {
            return false;
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'revision' => 'sometimes|string|size:64',
            'photo_id' => ['required', 'integer', Rule::exists('photos', 'id')->whereNull('deleted_at')],
            'tags' => 'required|array|min:1',

            // New CLO-based format
            'tags.*.category_litter_object_id' => 'sometimes|integer|exists:category_litter_object,id',
            'tags.*.litter_object_type_id' => 'nullable|integer|exists:litter_object_types,id',
            'tags.*.quantity' => 'sometimes|integer|min:1',
            'tags.*.picked_up' => 'nullable|boolean',
            'tags.*.materials' => 'sometimes|array',
            'tags.*.brands' => 'sometimes|array',
            'tags.*.custom_tags' => 'sometimes|array',

            // Legacy format fields (backward compat — action handles validation)
            'tags.*.category_id' => 'sometimes|integer|exists:categories,id',
            'tags.*.category' => 'sometimes',
            'tags.*.object' => 'sometimes',
            'tags.*.brand_only' => 'sometimes',
            'tags.*.brand' => 'sometimes',
            'tags.*.material_only' => 'sometimes',
            'tags.*.material' => 'sometimes',
            'tags.*.custom' => 'sometimes',
            'tags.*.key' => 'sometimes',
        ];
    }
}
