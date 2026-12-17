<?php

namespace App\Http\Requests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ReviewTagReplacement
{
    /** A review replaces every observation. Never silently drop an unrecognised row or extra. */
    public static function validated(Request $request, bool $allowLegacyObject = false): array
    {
        $request->validate([
            'tags' => 'required|array|list|min:1',
            'tags.*' => 'required|array',
            'tags.*.quantity' => 'required|integer|min:1',
            'tags.*.picked_up' => 'nullable|boolean',
            'tags.*.category_litter_object_id' => 'sometimes|integer|exists:category_litter_object,id',
            'tags.*.litter_object_type_id' => 'nullable|integer|exists:litter_object_types,id',
            'tags.*.category_id' => 'sometimes|integer|exists:categories,id',
            'tags.*.brand_only' => 'sometimes|boolean',
            'tags.*.material_only' => 'sometimes|boolean',
            'tags.*.custom' => 'sometimes|boolean',
            'tags.*.brand' => 'sometimes|array',
            'tags.*.brand.id' => 'required_if:tags.*.brand_only,true,1|integer|exists:brandslist,id',
            'tags.*.brand.quantity' => 'sometimes|integer|min:1',
            'tags.*.material' => 'sometimes|array',
            'tags.*.material.id' => 'required_if:tags.*.material_only,true,1|integer|exists:materials,id',
            'tags.*.key' => 'required_if:tags.*.custom,true,1|string|max:255',
            'tags.*.brands' => 'sometimes|array|list',
            'tags.*.brands.*.id' => 'required|integer|exists:brandslist,id',
            'tags.*.brands.*.quantity' => 'sometimes|integer|min:1',
            'tags.*.materials' => 'sometimes|array|list',
            'tags.*.custom_tags' => 'sometimes|array|list',
        ]);

        $tags = $request->input('tags');
        foreach ($tags as $index => $tag) {
            $hasClo = isset($tag['category_litter_object_id']);
            $legacyObject = isset($tag['object']);
            $primary = [
                $hasClo, $legacyObject,
                $tag['brand_only'] ?? false,
                $tag['material_only'] ?? false,
                $tag['custom'] ?? false,
            ];
            if (count(array_filter($primary)) !== 1
                || (isset($tag['litter_object_type_id']) && ! $hasClo)
                || ($legacyObject && ! $allowLegacyObject)
                || (isset($tag['brand']) && empty($tag['brand_only']))
                || (isset($tag['material']) && empty($tag['material_only']))) {
                throw ValidationException::withMessages(["tags.$index" => 'Choose one valid observation.']);
            }

            foreach (['object', 'category'] as $field) {
                if (isset($tag[$field]) && ! is_string($tag[$field])) {
                    Validator::validate($tag, ["$field.id" => 'required|integer']);
                }
            }

            // Accept both the older facilitator format and the upload editor format.
            $tag['materials'] = array_map(fn ($m) => is_array($m) ? ($m['id'] ?? null) : $m, $tag['materials'] ?? []);
            $tag['custom_tags'] = array_map(fn ($c) => is_array($c) ? ($c['key'] ?? $c['tag'] ?? null) : $c, $tag['custom_tags'] ?? []);
            Validator::validate($tag, [
                'materials.*' => 'required|integer|distinct|exists:materials,id',
                'brands.*.id' => 'distinct',
                'custom_tags.*' => 'required|string|distinct|max:255',
            ]);
            if (in_array($tag['brand']['id'] ?? null, array_column($tag['brands'] ?? [], 'id'))
                || in_array($tag['material']['id'] ?? null, $tag['materials'])
                || in_array($tag['key'] ?? null, $tag['custom_tags'], true)) {
                throw ValidationException::withMessages(["tags.$index" => 'The primary tag is duplicated.']);
            }
            foreach ([$tag['key'] ?? null, ...$tag['custom_tags']] as $key) {
                if ($key !== null && trim(strip_tags($key)) === '') {
                    throw ValidationException::withMessages(["tags.$index" => 'Empty custom tag.']);
                }
            }
            $tags[$index] = $tag;
        }

        return $tags;
    }
}
