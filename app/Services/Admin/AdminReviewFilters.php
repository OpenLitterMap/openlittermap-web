<?php

namespace App\Services\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AdminReviewFilters
{
    private function __construct(private readonly array $filters) {}

    public static function fromRequest(Request $request): self
    {
        $countryId = $request->integer('country_id');

        return new self($request->validate([
            'country_id' => ['required_with:state_id', 'integer', 'min:1', 'exists:countries,id'],
            'state_id' => ['integer', 'min:1', Rule::exists('states', 'id')->where('country_id', $countryId)],
            'user_id' => ['integer', 'min:1'],
            'photo_id' => ['integer', 'min:1'],
            'date_from' => ['date_format:Y-m-d'],
            'date_to' => ['date_format:Y-m-d', Rule::when($request->filled('date_from'), 'after_or_equal:date_from')],
        ]));
    }

    public function isEmpty(): bool
    {
        return $this->filters === [];
    }

    public function apply(Builder $query): Builder
    {
        foreach (['country_id', 'state_id', 'user_id', 'photo_id'] as $key) {
            if (isset($this->filters[$key])) {
                $query->where($key === 'photo_id' ? 'photos.id' : "photos.$key", $this->filters[$key]);
            }
        }

        if (isset($this->filters['date_from'])) {
            $query->where('photos.created_at', '>=', $this->filters['date_from']);
        }
        if (isset($this->filters['date_to'])) {
            $query->where('photos.created_at', '<', CarbonImmutable::parse($this->filters['date_to'], 'UTC')->addDay());
        }

        return $query;
    }

    // Labels must survive the last photo leaving the queue. Avoid location model appends.
    public function context(): array
    {
        return [
            'country' => isset($this->filters['country_id'])
                ? DB::table('countries')->find($this->filters['country_id'], ['id', 'country']) : null,
            'state' => isset($this->filters['state_id'])
                ? DB::table('states')->find($this->filters['state_id'], ['id', 'state']) : null,
            'user' => isset($this->filters['user_id'])
                ? DB::table('users')->find($this->filters['user_id'], ['id', 'username']) : null,
        ];
    }
}
