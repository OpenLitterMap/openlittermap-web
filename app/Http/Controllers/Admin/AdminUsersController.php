<?php

namespace App\Http\Controllers\Admin;

use App\Enums\VerificationStatus;
use App\Events\TagsVerifiedByAdmin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListUsersRequest;
use App\Http\Requests\Admin\UpdateUsernameRequest;
use App\Mail\SchoolManagerInvite;
use App\Models\AdminActionLog;
use App\Models\Photo;
use App\Models\Users\User;
use App\Services\Auth\AdminTwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class AdminUsersController extends Controller
{
    /** Mirrored in UserRow.vue for the button label. */
    private const APPROVE_ALL_LIMIT = 500;

    public function __construct(private AdminTwoFactor $twoFactor)
    {
    }

    /**
     * List users with search, sort, filter, and pagination.
     */
    public function index(ListUsersRequest $request): JsonResponse
    {
        // Empty query values arrive as null, so a default passed to input() would not apply.
        $sortBy = $request->input('sort_by') ?? 'created_at';
        $sortDir = $request->input('sort_dir') ?? 'desc';
        $pending = fn ($q) => $q->awaitingAdminReview();

        $query = User::query()
            ->withoutGlobalScope('photosCount')
            ->without('team')
            ->withCount(['photos', 'photos as pending_photos_count' => $pending])
            ->with('roles:id,name');

        if ($request->filled('search')) {
            $like = '%'.addcslashes($request->input('search'), '%_\\').'%';

            $query->where(function ($q) use ($like) {
                $q->where('name', 'LIKE', $like)
                    ->orWhere('username', 'LIKE', $like)
                    ->orWhere('email', 'LIKE', $like);
            });
        }

        $trustFilter = $request->input('trust_filter');

        if (in_array($trustFilter, ['trusted', 'untrusted'], true)) {
            $query->where('verification_required', $trustFilter === 'untrusted');
        }

        if ($request->boolean('flagged')) {
            $query->where('username_flagged', true);
        }

        // Both photo filters compare a count rather than use EXISTS: MySQL materialises every photo for the
        // EXISTS form, and mixing the two forms in one query takes seconds.
        if ($request->boolean('has_pending')) {
            $query->has('photos', '>', 0, 'and', $pending);
        }

        if ($request->filled('verified')) {
            $query->where('verified', $request->boolean('verified'));
        }

        if ($request->filled('has_photos')) {
            $query->has('photos', $request->boolean('has_photos') ? '>' : '=', 0);
        }

        if ($role = $request->input('role')) {
            $role === 'none'
                ? $query->doesntHave('roles')
                : $query->whereHas('roles', fn ($q) => $q->where('name', $role));
        }

        if ($period = $request->input('joined')) {
            $query->where('created_at', '>=', now()->sub(ListUsersRequest::JOINED_PERIODS[$period]));
        }

        if ($from = $request->input('joined_from')) {
            $query->where('created_at', '>=', Carbon::parse($from)->startOfDay());
        }

        if ($to = $request->input('joined_to')) {
            $query->where('created_at', '<=', Carbon::parse($to)->endOfDay());
        }

        $paginated = $query
            ->orderBy($sortBy, $sortDir)
            ->orderBy('users.id', $sortDir)
            ->paginate((int) ($request->input('per_page') ?? 25));

        $paginated->through(function (User $user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'created_at' => $user->created_at?->toDateString(),
                'photos_count' => $user->photos_count,
                'xp' => $user->xp,
                'verification_required' => $user->verification_required,
                'pending_photos' => $user->pending_photos_count,
                'roles' => $user->roles->pluck('name')->toArray(),
                'is_trusted' => ! $user->verification_required,
                'username_flagged' => $user->username_flagged,
            ];
        });

        return response()->json([
            'success' => true,
            'users' => $paginated,
        ]);
    }

    /**
     * Toggle trust status for a user.
     *
     * Superadmin only. Sets verification_required = !trusted.
     * Does NOT retroactively approve existing photos.
     */
    public function trust(Request $request, User $user): JsonResponse
    {
        $this->twoFactor->ensureFresh(auth()->user());

        $request->validate([
            'trusted' => 'required|boolean',
        ]);

        $trusted = $request->boolean('trusted');
        $user->update(['verification_required' => ! $trusted]);

        AdminActionLog::record('user.trust_changed', $user->id, ['trusted' => $trusted], auth()->id());

        return response()->json([
            'user_id' => $user->id,
            'trusted' => $trusted,
            'verification_required' => $user->verification_required,
        ]);
    }

    /**
     * Approve all pending public photos for a user.
     *
     * Superadmin only. Approves what the queue lists for this user, up to the limit per call.
     * Fires TagsVerifiedByAdmin per approved photo.
     */
    public function approveAll(User $user): JsonResponse
    {
        $this->twoFactor->ensureFresh(auth()->user());

        $pending = Photo::query()->awaitingAdminReview()->where('user_id', $user->id);
        $approvedCount = 0;

        // The event cannot carry a photo with no country, so those are left for individual review.
        $photos = (clone $pending)->whereNotNull('country_id')->limit(self::APPROVE_ALL_LIMIT)
            ->get(['id', 'user_id', 'country_id', 'state_id', 'city_id', 'team_id']);

        // If one photo fails, the XP and the audit row still cover the ones already approved.
        try {
            foreach ($photos as $photo) {
                $affected = (clone $pending)->whereKey($photo->id)
                    ->update(['verified' => VerificationStatus::ADMIN_APPROVED->value]);

                if ($affected > 0) {
                    $approvedCount++;

                    event(new TagsVerifiedByAdmin(
                        $photo->id,
                        $photo->user_id,
                        $photo->country_id,
                        $photo->state_id,
                        $photo->city_id,
                        $photo->team_id,
                    ));
                }
            }
        } finally {
            if ($approvedCount > 0) {
                rewardXpToAdmin($approvedCount);
            }

            AdminActionLog::record('user.photos_approved', $user->id, ['approved' => $approvedCount], auth()->id());
        }

        return response()->json([
            'approved_count' => $approvedCount,
            'remaining' => $pending->count(),
        ]);
    }

    /**
     * Toggle school_manager role for a user.
     *
     * Superadmin only. Assigns role + sets remaining_teams = 1 if granting.
     */
    public function toggleSchoolManager(Request $request, User $user): JsonResponse
    {
        $this->twoFactor->ensureFresh(auth()->user());

        $request->validate([
            'enabled' => 'required|boolean',
        ]);

        $enabled = $request->boolean('enabled');

        if ($enabled) {
            $user->assignRole('school_manager');

            if ($user->remaining_teams < 1) {
                $user->update(['remaining_teams' => 1]);
            }

            Mail::to($user)->queue(new SchoolManagerInvite($user));
        } else {
            $user->removeRole('school_manager');
        }

        AdminActionLog::record('user.school_manager_changed', $user->id, ['enabled' => $enabled], auth()->id());

        return response()->json([
            'user_id' => $user->id,
            'school_manager' => $user->hasRole('school_manager'),
            'remaining_teams' => $user->remaining_teams,
        ]);
    }

    /**
     * Update a user's username (moderation).
     *
     * Superadmin only. Clears username_flagged after review.
     */
    public function updateUsername(UpdateUsernameRequest $request, User $user): JsonResponse
    {
        $oldUsername = $user->username;

        $user->update([
            'username' => $request->validated('username'),
            'username_flagged' => false,
        ]);

        AdminActionLog::record(
            'user.username_changed',
            $user->id,
            ['from' => $oldUsername, 'to' => $user->username],
            auth()->id()
        );

        return response()->json([
            'user_id' => $user->id,
            'username' => $user->username,
            'previous_username' => $oldUsername,
        ]);
    }

    /**
     * Accept a flagged username as it stands.
     *
     * Superadmin only. Clears the flag only if the username is still, to the letter, the one the admin saw.
     */
    public function usernameReviewed(Request $request, User $user): JsonResponse
    {
        $username = $request->validate(['username' => 'required|string'])['username'];

        $cleared = User::withoutGlobalScopes()
            ->whereKey($user->id)
            ->where('username_flagged', true)
            ->whereRaw('BINARY username = ?', [$username])
            ->update(['username_flagged' => false]);

        if ($cleared === 0) {
            return response()->json(['message' => 'This username has changed. Please review it again.'], 409);
        }

        AdminActionLog::record('user.username_reviewed', $user->id, ['username' => $username], auth()->id());

        return response()->json(['user_id' => $user->id, 'username_flagged' => false]);
    }
}
