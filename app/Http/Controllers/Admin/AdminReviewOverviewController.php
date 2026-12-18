<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Services\Admin\AdminReviewFilters;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminReviewOverviewController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $filters = AdminReviewFilters::fromRequest($request);

        // Read all panels together so a concurrent approval doesn't move the totals between queries.
        return response()->json(DB::transaction(function () use ($filters, $request) {
            $now = CarbonImmutable::now('UTC');
            $pending = Photo::query()->awaitingAdminReview();
            $selection = $filters->apply(clone $pending)->toBase();

            $ages = [];
            $summary = (clone $selection)->selectRaw('COUNT(*) AS total, MIN(photos.created_at) AS oldest');
            foreach ([[0, 0], [1, 6], [7, 29], [30, 89], [90, null]] as $i => [$min, $max]) {
                $from = $max === null ? null : $now->subDays($max)->toDateString();
                $to = $now->subDays($min)->toDateString();
                $ages[] = ['date_from' => $from, 'date_to' => $to];
                $summary->selectRaw(
                    "COUNT(CASE WHEN photos.created_at < ?".($from ? ' AND photos.created_at >= ?' : '')." THEN 1 END) AS age_$i",
                    array_filter([$now->subDays($min)->addDay()->startOfDay(), $from])
                );
            }
            $totals = $summary->first();
            foreach ($ages as $i => $range) {
                $ages[$i]['total'] = (int) $totals->{"age_$i"};
            }

            $people = (clone $selection)->groupBy('photos.user_id')
                ->selectRaw('photos.user_id, COUNT(*) AS matches, MIN(photos.created_at) AS oldest');
            // Bucket by the person's entire backlog, even when only one local match remains.
            $distribution = DB::query()->fromSub($people, 'p');
            $size = 'p.matches';
            if (! $filters->isEmpty()) {
                $global = (clone $pending)->groupBy('photos.user_id')
                    ->selectRaw('photos.user_id, COUNT(*) AS backlog');
                $distribution->joinSub($global, 'g', 'p.user_id', '=', 'g.user_id');
                $size = 'g.backlog';
            }
            $bands = $distribution
                ->selectRaw("CASE WHEN $size = 1 THEN 1 WHEN $size <= 10 THEN 2 WHEN $size <= 100 THEN 11 ELSE 101 END AS minimum")
                ->selectRaw('COUNT(*) AS people, SUM(matches) AS total')
                ->groupBy('minimum')->orderBy('minimum')->get();
            $contributors = DB::query()->fromSub($people, 'p')
                ->join('users', 'users.id', '=', 'p.user_id')
                ->orderByDesc('p.matches')->orderBy('p.user_id')->limit(10)
                ->get(['p.user_id AS id', 'users.username', 'p.matches AS total', 'p.oldest']);

            $byState = $request->filled('country_id');
            $locations = clone $selection;
            if ($byState) {
                $locations->leftJoin('states AS region', function ($join) {
                    $join->on('region.id', '=', 'photos.state_id')
                        ->on('region.country_id', '=', 'photos.country_id');
                });
            } else {
                $locations->leftJoin('countries AS region', 'region.id', '=', 'photos.country_id');
            }
            $name = $byState ? 'region.state' : 'region.country';
            $locations = $locations->groupBy('region.id', $name)
                ->select(['region.id', "$name AS name"])
                ->selectRaw('COUNT(*) AS total, COUNT(DISTINCT photos.user_id) AS people')
                ->orderByDesc('total')->orderBy($name)->orderBy('region.id')->get();

            return [
                'as_of' => $now->toIso8601String(),
                'total_pending' => $filters->isEmpty() ? (int) $totals->total : $pending->count(),
                'total' => (int) $totals->total,
                'oldest' => $totals->oldest,
                'undated' => $totals->total - array_sum(array_column($ages, 'total')),
                'people' => $bands->sum('people'),
                'ages' => $ages,
                'bands' => $bands,
                'contributors' => $contributors,
                'locations' => $locations,
            ];
        }))->header('Cache-Control', 'private, no-store');
    }
}
