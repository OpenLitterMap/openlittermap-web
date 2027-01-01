<?php

namespace App\Services\Photos;

use App\Enums\VerificationStatus;
use App\Models\Photo;
use Illuminate\Database\Eloquent\Builder;

final class UploadView
{
    public static function owned(int $userId): Builder
    {
        return Photo::where('user_id', $userId)->where('filename', '!=', '/assets/verified.jpg');
    }

    /** Match Team::isSchool(), including legacy teams with only a type ID. */
    private static function school(Builder $team): void
    {
        $team->where('type_name', 'school')->orWhere(function ($query): void {
            $query->where(fn ($q) => $q->whereNull('type_name')->orWhere('type_name', ''))
                ->whereHas('teamType', fn ($type) => $type->where('team', 'school'));
        });
    }

    public static function apply(Builder $query, ?string $view): void
    {
        switch ($view) {
            case 'untagged':
                $query->whereNull('summary');
                break;
            case 'tagged':
                $query->whereNotNull('summary');
                break;
            case 'verified':
                $query->where(function ($q): void {
                    $q->whereNotNull('team_approved_at')->orWhere(function ($q): void {
                        $q->whereNotNull('summary')->whereDoesntHave('team', self::school(...))
                            ->where('verified', '>=', VerificationStatus::ADMIN_APPROVED->value);
                    });
                });
                break;
            case 'pending':
                $query->whereNull('team_approved_at')->whereNotNull('summary')
                    ->where(fn ($q) => $q->whereHas('team', self::school(...))
                        ->orWhere(fn ($q) => $q->awaitingAdminReview()));
                break;
        }
    }

    public static function status(Photo $photo, bool $inQueue): string
    {
        return match (true) {
            $photo->team_approved_at !== null => 'teacher_approved',
            $photo->summary === null => 'untagged',
            $photo->team?->isSchool() => 'teacher_pending',
            $photo->verified->isPublicReady() => 'verified',
            $inQueue => 'pending',
            default => 'unverified',
        };
    }

    /** Locate a deep link within the filtered order without materialising all IDs. */
    public static function page(Builder $query, int $id, int $size, int $fallback): int
    {
        $photo = (clone $query)->find($id, ['id', 'created_at']);
        if (! $photo) {
            return $fallback;
        }

        $before = (clone $query)->where(function ($q) use ($photo): void {
            if ($photo->created_at === null) {
                $q->whereNotNull('created_at');
            } else {
                $q->where('created_at', '>', $photo->created_at);
            }
            $q->orWhere(fn ($q) => $q->where('created_at', $photo->created_at)->where('id', '>', $photo->id));
        })->count();

        return intdiv($before, $size) + 1;
    }
}
