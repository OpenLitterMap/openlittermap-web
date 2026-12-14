<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Models\Users\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class AdminStatsController extends Controller
{
    /**
     * Dashboard stats for the admin panel.
     *
     * Cached for 60 seconds to keep the query load low.
     */
    public function __invoke(): JsonResponse
    {
        $stats = Cache::remember('admin:dashboard:stats', 60, function () {
            $today = now()->startOfDay();

            // Queue totals — public photos awaiting admin approval
            $queueTotal = Photo::query()->awaitingAdminReview()->count();

            // Users
            $totalUsers = User::count();
            $usersToday = User::where('created_at', '>=', $today)->count();
            $flaggedUsernames = User::where('username_flagged', true)->count();

            return [
                'queue_total' => $queueTotal,
                'total_users' => $totalUsers,
                'users_today' => $usersToday,
                'flagged_usernames' => $flaggedUsernames,
                'users_last_7_days' => User::where('created_at', '>=', now()->subDays(7))->count(),
                'users_last_30_days' => User::where('created_at', '>=', now()->subDays(30))->count(),
                'unverified_users' => User::where('verified', false)->count(),
                'users_with_pending' => User::whereHas('photos', fn ($q) => $q->awaitingAdminReview())->count(),
            ];
        });

        return response()->json([
            'success' => true,
            'stats' => $stats,
        ]);
    }
}
