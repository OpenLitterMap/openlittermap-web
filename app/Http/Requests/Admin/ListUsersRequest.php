<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ListUsersRequest extends FormRequest
{
    /** Rolling "joined in the last…" periods, as intervals counted back from now. */
    public const JOINED_PERIODS = [
        '24h' => '24 hours',
        '7d' => '7 days',
        '30d' => '30 days',
        '90d' => '90 days',
        '1y' => '1 year',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        $boolean = 'nullable|in:true,false,1,0';

        return [
            'search' => 'nullable|string|max:255',
            'sort_by' => 'nullable|in:created_at,photos_count,xp,pending_photos_count',
            'sort_dir' => 'nullable|in:asc,desc',
            'trust_filter' => 'nullable|in:all,trusted,untrusted',
            'role' => 'nullable|in:superadmin,admin,helper,school_manager,none',
            'flagged' => $boolean,
            'verified' => $boolean,
            'has_photos' => $boolean,
            'has_pending' => $boolean,
            'joined' => 'nullable|in:'.implode(',', array_keys(self::JOINED_PERIODS)),
            'joined_from' => 'nullable|date',
            'joined_to' => 'nullable|date|after_or_equal:joined_from',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sort_by.in' => 'Users can be sorted by joined date, photos, XP or pending photos.',
            'role.in' => 'Unknown role filter.',
            'joined.in' => 'Unknown joined period.',
            'joined_from.date' => 'Joined from must be a date.',
            'joined_to.date' => 'Joined to must be a date.',
            'joined_to.after_or_equal' => 'Joined to cannot be before joined from.',
        ];
    }
}
