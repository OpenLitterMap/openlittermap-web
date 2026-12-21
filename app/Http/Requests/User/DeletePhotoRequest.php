<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class DeletePhotoRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'photoid' => 'required|integer',
            'revision' => 'sometimes|string|size:64',
        ];
    }
}
