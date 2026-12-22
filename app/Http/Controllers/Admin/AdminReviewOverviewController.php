<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminReviewRequest;
use App\Models\Photo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AdminReviewOverviewController extends Controller
{
    private const BACKLOG_BANDS = [1 => '1', 2 => '2–10', 11 => '11–100', 101 => '101+'];

    /**
     * Read all panels together so concurrent approvals cannot move totals between queries.
     */
    public function __invoke(AdminReviewRequest $request): JsonResponse
    {
        $filters = $request->filters();

        return response()->json(DB::transaction(function () use ($filters, $request) {
            $now = CarbonImmutable::now('UTC');
            $pending = Photo::query()->awaitingAdminReview();
            $selection = $filters->apply(clone $pending)->toBase();

            $ages = [];
            $summary = (clone $selection)->selectRaw('COUNT(*) AS total, MIN(photos.created_at) AS oldest')
                ->selectRaw('COUNT(CASE WHEN photos.created_at IS NULL THEN 1 END) AS undated')
                ->selectRaw('COUNT(CASE WHEN photos.created_at >= ? THEN 1 END) AS future', [$now->startOfDay()->addDay()]);
            foreach ([[0, 0], [1, 6], [7, 29], [30, 89], [90, null]] as $i => [$min, $max]) {
                $from = $max === null ? null : $now->subDays($max)->toDateString();
                $to = $now->subDays($min)->toDateString();
                $label = match ($max) {
                    0 => 'Today',
                    null => "{$min}+ days",
                    default => "{$min}–{$max} days",
                };
                $ages[] = ['label' => $label, 'date_from' => $from, 'date_to' => $to];
                $summary->selectRaw(
                    "COUNT(CASE WHEN photos.created_at < ?".($from ? ' AND photos.created_at >= ?' : '')." THEN 1 END) AS age_$i",
                    array_filter([$now->subDays($min)->addDay()->startOfDay(), $from])
                );
            }
            $totals = $summary->first();
            foreach ($ages as $i => $range) {
                $ages[$i]['total'] = (int) $totals->{"age_$i"};
            }

            [$bands, $contributors] = $this->contributors($selection, $filters->isEmpty() ? null : $pending->toBase());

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

            $totalPending = $filters->isEmpty() ? (int) $totals->total : null;
            if ($totalPending === null && $request->boolean('include_total', true)) {
                $totalPending = $pending->count();
            }

            return [
                'as_of' => $now->toIso8601String(),
                'total_pending' => $totalPending,
                'total' => (int) $totals->total,
                'oldest' => $totals->oldest,
                'undated' => (int) $totals->undated,
                'future' => (int) $totals->future,
                'people' => $contributors->count(),
                'ages' => $ages,
                'bands' => $bands,
                'contributors' => $contributors,
                'locations' => $locations,
            ];
        }))->header('Cache-Control', 'private, no-store');
    }

    /**
     * Rank by matching photos, but group contributors by their full backlog.
     */
    private function contributors(Builder $selection, ?Builder $pending): array
    {
        $people = (clone $selection)->groupBy('photos.user_id')
            ->selectRaw('photos.user_id, COUNT(*) AS matches, MIN(photos.created_at) AS oldest, MAX(photos.created_at) AS latest');
        $ranked = $selection->newQuery()->fromSub($people, 'p')
            ->leftJoin('users', 'users.id', '=', 'p.user_id')
            ->select(['p.user_id AS id', 'users.username', 'p.matches AS total', 'p.oldest', 'p.latest'])
            ->orderByDesc('p.matches')->orderBy('p.user_id');
        if ($pending) {
            $global = $pending->groupBy('photos.user_id')->selectRaw('photos.user_id, COUNT(*) AS backlog');
            $ranked->joinSub($global, 'g', 'p.user_id', '=', 'g.user_id')->addSelect('g.backlog');
        }

        $bands = [];
        foreach (self::BACKLOG_BANDS as $minimum => $label) {
            $bands[] = ['minimum' => $minimum, 'label' => $label, 'people' => 0, 'total' => 0];
        }

        $contributors = $ranked->get();
        foreach ($contributors as $person) {
            $backlog = $person->backlog ?? $person->total;
            $index = 0;
            while (isset($bands[$index + 1]) && $backlog >= $bands[$index + 1]['minimum']) {
                $index++;
            }
            $bands[$index]['people']++;
            $bands[$index]['total'] += $person->total;
            unset($person->backlog);
        }

        return [$bands, $contributors];
    }
}
