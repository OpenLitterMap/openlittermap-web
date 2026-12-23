<?php

namespace App\Services\Admin;

use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Photo;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class AdminReviewFilters
{
    public function __construct(
        private readonly array $filters,
        private readonly bool $includeTotal = true,
    ) {}

    public function totalPending(int $matching): ?int
    {
        if ($this->isEmpty()) {
            return $matching;
        }

        return $this->includeTotal ? Photo::awaitingAdminReview()->count() : null;
    }

    public function isEmpty(): bool
    {
        return $this->filters === [];
    }

    public function isUserOnly(): bool
    {
        return count($this->filters) === 1 && isset($this->filters['user_id']);
    }

    public function apply(Builder $query): Builder
    {
        foreach (['country_id', 'state_id', 'user_id', 'photo_id'] as $key) {
            if (isset($this->filters[$key])) {
                $query->where($key === 'photo_id' ? 'photos.id' : "photos.$key", $this->filters[$key]);
            }
        }

        $missing = $this->filters['missing_location'] ?? null;
        if ($missing === 'country') {
            $query->whereDoesntHave('countryRelation');
        } elseif ($missing === 'state') {
            $query->whereDoesntHave('stateRelation', fn (Builder $states) =>
                $states->whereColumn('states.country_id', 'photos.country_id')
            );
        }

        if (isset($this->filters['date_from'])) {
            $query->where('photos.created_at', '>=', $this->filters['date_from']);
        }
        if (isset($this->filters['date_to'])) {
            $query->where('photos.created_at', '<', CarbonImmutable::parse($this->filters['date_to'], 'UTC')->addDay());
        }

        return $query;
    }

    /**
     * Retain labels after the last match leaves the queue without loading model appends.
     */
    public function context(): array
    {
        return [
            'country' => isset($this->filters['country_id'])
                ? Country::query()->toBase()->find($this->filters['country_id'], ['id', 'country']) : null,
            'state' => isset($this->filters['state_id'])
                ? State::query()->toBase()->find($this->filters['state_id'], ['id', 'state']) : null,
            'user' => isset($this->filters['user_id'])
                ? User::withoutGlobalScope('photosCount')->toBase()->find($this->filters['user_id'], ['id', 'username']) : null,
        ];
    }
}
