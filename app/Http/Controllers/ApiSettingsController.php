<?php

namespace App\Http\Controllers;

use App\Services\Auth\AdminTwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ApiSettingsController extends Controller
{
    /**
     * Allowed keys and their validation rules for the update endpoint.
     */
    private const ALLOWED_SETTINGS = [
        'name' => 'string|min:3|max:25',
        'username' => 'string|min:3|max:100|regex:/^[a-zA-Z0-9-]+$/',
        'email' => 'email|max:75',
        'global_flag' => 'nullable|string|max:10',
        'picked_up' => 'nullable|boolean',
        'previous_tags' => 'boolean',
        'emailsub' => 'boolean',
        'public_profile' => 'boolean',
        'public_photos' => 'boolean',
        'prevent_others_tagging_my_photos' => 'boolean',
    ];

    /**
     * Toggle privacy of users name on the maps
     */
    public function mapsName(Request $request): array
    {
        $user = Auth::user();
        $user->show_name_maps = ! $user->show_name_maps;
        $user->save();

        return ['show_name_maps' => $user->show_name_maps];
    }

    /**
     * Toggle privacy of users username on the maps
     */
    public function mapsUsername(Request $request): array
    {
        $user = Auth::user();
        $user->show_username_maps = ! $user->show_username_maps;
        $user->save();

        return ['show_username_maps' => $user->show_username_maps];
    }

    /**
     * Toggle privacy of users name on the leaderboards.
     * Updates team pivot when user has an active team (pivot takes precedence in LeaderboardController).
     */
    public function leaderboardName(Request $request): array
    {
        $user = Auth::user();
        $user->show_name = ! $user->show_name;
        $user->save();

        if ($user->active_team) {
            $user->teams()->updateExistingPivot($user->active_team, [
                'show_name_leaderboards' => $user->show_name,
            ]);
        }

        return ['show_name' => $user->show_name];
    }

    /**
     * Toggle privacy of users username on the leaderboards.
     * Updates team pivot when user has an active team (pivot takes precedence in LeaderboardController).
     */
    public function leaderboardUsername(Request $request): array
    {
        $user = Auth::user();
        $user->show_username = ! $user->show_username;
        $user->save();

        if ($user->active_team) {
            $user->teams()->updateExistingPivot($user->active_team, [
                'show_username_leaderboards' => $user->show_username,
            ]);
        }

        return ['show_username' => $user->show_username];
    }

    /**
     * Toggle privacy of users name on the createdBy section of a location
     */
    public function createdByName(Request $request): array
    {
        $user = Auth::user();
        $user->show_name_createdby = ! $user->show_name_createdby;
        $user->save();

        return ['show_name_createdby' => $user->show_name_createdby];
    }

    /**
     * Toggle privacy of users username on the createdBy section of a location
     */
    public function createdByUsername(Request $request): array
    {
        $user = Auth::user();
        $user->show_username_createdby = ! $user->show_username_createdby;
        $user->save();

        return ['show_username_createdby' => $user->show_username_createdby];
    }

    /**
     * Update a setting by key/value with whitelist validation.
     */
    public function update(Request $request): JsonResponse
    {
        $user = Auth::user();

        $key = $request->input('key');
        $value = $request->input('value');

        // Remap legacy key (items_remaining was the inverted column name)
        if ($key === 'items_remaining') {
            $key = 'picked_up';
            $value = ! $value;
        }

        if (! array_key_exists($key, self::ALLOWED_SETTINGS)) {
            return response()->json([
                'success' => false,
                'msg' => "Setting '$key' is not allowed.",
            ], 422);
        }

        // Validate the value against the rule for this key
        $rules = self::ALLOWED_SETTINGS[$key];
        $prefix = str_contains($rules, 'nullable') ? '' : 'required|';
        $validator = validator(
            ['value' => $value],
            ['value' => $prefix . $rules]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => $validator->errors()->first('value'),
            ], 422);
        }

        if ($key === 'email' && $value !== $user->email) {
            app(AdminTwoFactor::class)->ensureAccountChangeAllowed($user);
        }

        // Unique checks for name/email/username
        if (in_array($key, ['email', 'username'])) {
            $exists = \App\Models\Users\User::where($key, $value)
                ->where('id', '!=', $user->id)
                ->exists();

            if ($exists) {
                return response()->json([
                    'success' => false,
                    'msg' => "This $key is already taken.",
                ], 422);
            }
        }

        $user->$key = $value;

        $user->save();

        if ($user->wasChanged('username')) {
            $user->flagUsernameForReview();
        }

        return response()->json(['success' => true]);
    }

    /**
     * The user will see the previous tags on the next image
     */
    public function togglePreviousTags(Request $request): array
    {
        $user = Auth::user();
        $user->previous_tags = ! $user->previous_tags;
        $user->save();

        return ['previous_tags' => $user->previous_tags];
    }
}
