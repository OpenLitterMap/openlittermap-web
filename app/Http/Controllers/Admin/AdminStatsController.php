<?php

namespace App\Http\Controllers\Admin;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Models\Users\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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

            $queueToday = Photo::query()->awaitingAdminReview()
                ->where('created_at', '>=', $today)
                ->count();

            // By verification status
            $byVerification = Photo::where('is_public', true)
                ->whereNotNull('summary')
                ->select('verified', DB::raw('COUNT(*) as count'))
                ->groupBy('verified')
                ->pluck('count', 'verified')
                ->mapWithKeys(function ($count, $status) {
                    $enum = VerificationStatus::tryFrom($status);

                    return [$enum ? $enum->label() : "status_{$status}" => $count];
                })
                ->all();

            // Top 20 countries by pending photos
            $byCountry = Photo::query()->awaitingAdminReview()
                ->join('countries', 'photos.country_id', '=', 'countries.id')
                ->select('countries.country', DB::raw('COUNT(*) as count'))
                ->groupBy('countries.country')
                ->orderByDesc('count')
                ->limit(20)
                ->pluck('count', 'country')
                ->all();

            // Users
            $totalUsers = User::count();
            $usersToday = User::where('created_at', '>=', $today)->count();
            $flaggedUsernames = User::where('username_flagged', true)->count();

            return [
                'queue_total' => $queueTotal,
                'queue_today' => $queueToday,
                'by_verification' => $byVerification,
                'by_country' => $byCountry,
                'total_users' => $totalUsers,
                'users_today' => $usersToday,
                'flagged_usernames' => $flaggedUsernames,
                'users_last_7_days' => User::where('created_at', '>=', now()->subDays(7)->startOfDay())->count(),
                'users_last_30_days' => User::where('created_at', '>=', now()->subDays(30)->startOfDay())->count(),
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
