<?php

declare(strict_types=1);

namespace App\Console\Commands\Tags;

use App\Models\Litter\Tags\LitterObject;
use App\Models\Photo;
use App\Services\Admin\TagCatalogue;
use App\Services\Admin\TagMigrationService;
use App\Services\Redis\RedisKeys;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

final class MigrateApprovedTags extends Command
{
    protected $signature = 'olm:migrate-approved-tags
        {--limit= : Run at most this many Ready mappings, smallest first}
        {--apply : Confirm once and apply sequentially with writes paused}';

    protected $description = 'Preview all Ready tag migrations or apply them one at a time, stopping on failure.';

    public function handle(TagCatalogue $catalogue): int
    {
        $limit = $this->option('limit');
        if ($this->input->hasParameterOption('--limit') && (! ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->error('Provide a positive integer for --limit.');

            return self::INVALID;
        }

        $locked = false;
        try {
            if ($this->option('apply')) {
                MigrateTag::acquireLock();
                $locked = true;
            }

            $rows = collect($catalogue->inventory()['rows']);
            [$ready, $skipped] = $rows->partition(fn (array $row) => $row['status'] === 'ready');
            foreach ($skipped as $row) {
                $this->warn("Skipping {$row['old']} ({$row['status']}) — {$row['reason']}");
            }
            if ($locked && $skipped->contains('status', 'resume')) {
                throw new RuntimeException('Finish interrupted migrations individually with olm:migrate-tag first.');
            }

            $plan = $ready->sortBy([['records', 'asc'], ['old', 'asc']])->values()->take((int) ($limit ?? $ready->count()));
            $count = $plan->count();
            $this->info("Selected {$count} of {$ready->count()} Ready mappings. Records: ".number_format($plan->sum('records')));
            if ($plan->isEmpty()) {
                return self::SUCCESS;
            }

            foreach ($plan as $row) {
                if ($this->call('olm:migrate-tag', TagMigrationService::migrationArguments($row)) !== self::SUCCESS) {
                    throw new RuntimeException("Preview failed for {$row['old']}. No mappings applied.");
                }
            }

            $this->table(['Source', 'Destination', 'Type', 'Material', 'Records', 'Items', 'XP/item change'],
                $plan->map(fn (array $row) => [
                    implode(',', array_column($row['categories'], 'category')).'/'.$row['old'],
                    ($row['destination_category'] ? $row['destination_category'].'/' : '').$row['new'],
                    $row['type'], $row['material'], $row['records'], $row['items'], $row['xp_delta'],
                ])->all()
            );

            if (! $locked) {
                $this->info('Preview complete. No changes made.');

                return self::SUCCESS;
            }

            $this->warn("Applying {$count} mappings to ".DB::connection()->getDatabaseName().'. Each batch commits separately.');
            if (! $this->confirm('Backup verified and writes paused across all nodes. Apply the previewed mappings?')) {
                $this->warn('Cancelled. No changes made.');

                return self::FAILURE;
            }

            $processed = Photo::whereNotNull('processed_at')->count();
            if ((int) Redis::hget(RedisKeys::stats(RedisKeys::global()), 'photos') !== $processed) {
                throw new RuntimeException('Redis and MySQL processed photo counts differ. Check the baseline before applying.');
            }

            foreach ($plan as $index => $row) {
                $this->info('['.($index + 1)."/{$count}] {$row['old']} → {$row['new']}");
                MigrateTag::assertLockOwned();
                $current = $catalogue->inventory($row['id'])['rows'][0] ?? null;
                if (! $current || $current['status'] !== 'ready'
                    || TagMigrationService::migrationArguments($current) !== TagMigrationService::migrationArguments($row)
                    || array_column($current['categories'], null, 'category_id') != array_column($row['categories'], null, 'category_id')) {
                    throw new RuntimeException("Plan changed for {$row['old']}. Preview the remaining mappings again.");
                }
                $this->applyMapping($current);
            }
            $this->info("Completed {$count} mappings. Verify summaries, extras, XP, exports and metrics before reopening writes.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if ($locked) {
                $this->warn('Keep writes paused. Check committed work and Redis before resuming.');
            }

            return self::FAILURE;
        } finally {
            if ($locked) {
                MigrateTag::releaseLock();
            }
        }
    }

    private function applyMapping(array $row): void
    {
        $categoryId = $row['source_category'] === null ? null : $row['categories'][0]['category_id'];
        $source = MigrateTag::rowsFor($row['id'], $categoryId, $row['repair_link']);
        $quantities = [];
        $photos = Photo::whereNotNull('processed_at')
            ->joinSub((clone $source)->select('photo_id', 'quantity'), 'affected', 'affected.photo_id', '=', 'photos.id')
            ->selectRaw('country_id, state_id, city_id, user_id, SUM(affected.quantity) as items')
            ->groupBy('country_id', 'state_id', 'city_id', 'user_id')->cursor();
        foreach ($photos as $photo) {
            $scopes = RedisKeys::getPhotoScopes($photo);
            if ($photo->user_id !== null) {
                $scopes[] = RedisKeys::user($photo->user_id);
            }
            foreach ($scopes as $scope) {
                $quantities[$scope] = ($quantities[$scope] ?? 0) + (int) $photo->items;
            }
        }

        $scopes = array_keys($quantities);
        $destinationId = LitterObject::where('key', $row['new'])->value('id');
        $old = $this->objectCounts($row['id'], $scopes);
        $new = $this->objectCounts($destinationId, $scopes);
        foreach ($quantities as $scope => $quantity) {
            if ($old[$scope] < $quantity || ($categoryId === null && $old[$scope] !== $quantity) || $new[$scope] < 0) {
                throw new RuntimeException("Invalid Redis object baseline for {$row['old']} in {$scope}.");
            }
            if ($row['id'] !== $destinationId) {
                $old[$scope] -= $quantity;
                $new[$scope] += $quantity;
            }
        }

        MigrateTag::assertLockOwned();
        $arguments = TagMigrationService::migrationArguments($row);
        if ($this->call('olm:migrate-tag', $arguments + ['--apply' => true]) !== self::SUCCESS) {
            throw new RuntimeException("Apply failed for {$row['old']}. Inspect and resume this mapping separately.");
        }

        MigrateTag::assertLockOwned();
        if ($source->exists() || (! $row['repair_link'] && MigrateTag::quickTagsFor($row['id'], $categoryId)->exists())) {
            throw new RuntimeException("Source records or quick tags remain for {$row['old']}.");
        }
        $destinationId ??= LitterObject::where('key', $row['new'])->firstOrFail()->id;
        $afterOld = $this->objectCounts($row['id'], $scopes);
        $afterNew = $this->objectCounts($destinationId, $scopes);
        foreach ($scopes as $scope) {
            if ($afterOld[$scope] !== $old[$scope] || $afterNew[$scope] !== $new[$scope]) {
                throw new RuntimeException("Redis object counts did not reconcile for {$row['old']} → {$row['new']} in {$scope}.");
            }
        }
        $this->info('Source cleared. Redis object counts checked in '.count($scopes).' scopes.');
    }

    /** @return array<string, int> Object counts by global, location and user scope. */
    private function objectCounts(?int $id, array $scopes): array
    {
        if ($id === null || ! $scopes) {
            return array_fill_keys($scopes, 0);
        }

        $counts = Redis::pipeline(function ($pipe) use ($id, $scopes): void {
            foreach ($scopes as $scope) {
                if (str_starts_with($scope, '{u:')) {
                    $pipe->hget($scope.':tags', 'obj:'.$id);
                } else {
                    $pipe->hget(RedisKeys::objects($scope), (string) $id);
                }
            }
        });

        return array_combine($scopes, array_map('intval', $counts));
    }
}
