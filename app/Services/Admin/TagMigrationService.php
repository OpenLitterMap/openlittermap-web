<?php

namespace App\Services\Admin;

use App\Console\Commands\Tags\MigrateTag;
use App\Enums\Dimension;
use App\Enums\XpScore;
use App\Jobs\RunTagMigration;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\Materials;
use App\Models\Photo;
use App\Models\TagMigrationRun;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Throwable;

final class TagMigrationService
{
    public function __construct(private TagCatalogue $catalogue) {}

    public function enabled(): bool
    {
        return app()->isLocal();
    }

    private function source(int $id, ?array $move): array
    {
        return $this->catalogue->inventory($id, $move)['rows'][0] ?? abort(409, 'The backlog has changed. Refresh the page.');
    }

    private function eligible(array $row): bool
    {
        return in_array($row['status'], ['ready', 'resume'], true)
            || ($row['source_category'] !== null && $row['status'] === 'needs_category_move');
    }

    private function photoIds(array $row): Builder
    {
        return MigrateTag::rowsFor($row['id'], $this->sourceCategoryId($row), $row['repair_link'])->select('photo_id')->distinct();
    }

    private function sourceCategoryId(array $row): ?int
    {
        return $row['source_category'] === null ? null : $row['categories'][0]['category_id'];
    }

    private function move(?string $category, ?string $object, ?string $type): array
    {
        return compact('category', 'object', 'type');
    }

    private function withExamples(Collection $samples, array $examples): Collection
    {
        return $samples->map(fn (array $sample) => $sample + ($examples[$sample['id']] ?? []));
    }

    private function samplePage(array $row, int $page): array
    {
        $placeholder = '%/assets/verified.jpg%';
        $photos = Photo::public()->publicReady()->whereIn('id', $this->photoIds($row))
            ->whereNotLike('filename', $placeholder)
            ->where(fn ($query) => $query->whereNull('five_hundred_square_filepath')
                ->orWhereNotLike('five_hundred_square_filepath', $placeholder))
            ->orderBy('id')
            ->paginate(5, ['id', 'filename', 'five_hundred_square_filepath'], 'page', $page);
        abort_if($page > $photos->lastPage(), 409, 'The available photos changed. Reopen the preview.');

        return [
            'samples' => $photos->getCollection()->map(fn (Photo $photo) => [
                'id' => $photo->id, 'filename' => $photo->five_hundred_square_filepath ?: $photo->filename,
            ]),
            'sample_pagination' => [
                'page' => $photos->currentPage(), 'last_page' => $photos->lastPage(),
                'from' => $photos->firstItem(), 'to' => $photos->lastItem(), 'total' => $photos->total(),
            ],
        ];
    }

    /** Browsing examples never runs the migration command or replaces the confirmation token. */
    public function samples(int $sourceId, int $page, ?array $move = null): array
    {
        $row = $this->source($sourceId, $move);
        $result = $this->samplePage($row, $page);
        if ($this->eligible($row) && $result['samples']->isNotEmpty()) {
            $examples = [];
            $materialId = $row['material'] ? Materials::where('key', $row['material'])->value('id') : null;
            foreach ($this->tagGroups($result['samples']->pluck('id')->all()) as $group) {
                $examples[$group->first()->photo_id] = $this->projectPhoto($row, $group, $materialId);
            }
            $result['samples'] = $this->withExamples($result['samples'], $examples);
        }

        return $result;
    }

    public function preview(int $sourceId, int $adminId, ?array $move = null): array
    {
        $row = $this->source($sourceId, $move);
        $result = $this->samplePage($row, 1) + ['row' => $row, 'photos' => $this->photoIds($row)->count('photo_id'),
            'passed' => false, 'output' => null, 'preview' => null, 'impact' => null];
        if (! $this->eligible($row)) {
            return $result;
        }
        [$passed, $output] = $this->command($row);
        $result['output'] = $output;
        $result['passed'] = $passed;
        if (! $passed) {
            return $result;
        }
        $review = $this->review($row, $output, $result['samples']->pluck('id')->all());
        $result['impact'] = $review['impact'];
        $result['samples'] = $this->withExamples($result['samples'], $review['examples']);
        if ($this->enabled()) {
            $result['preview'] = Crypt::encryptString(json_encode([
                'id' => (string) Str::uuid(), 'admin' => $adminId, 'source' => $sourceId,
                'move' => $row['destination_category'] && $row['source_category']
                    ? $this->move($row['destination_category'], $row['new'], $row['type']) : null,
                'expires' => now()->addMinutes(RunTagMigration::CONFIRM_MINUTES)->timestamp, 'revision' => $review['revision'],
            ], JSON_THROW_ON_ERROR));
        }

        return $result;
    }

    private function tagGroups(Builder|array $photos): LazyCollection
    {
        $tags = DB::table('photo_tags as pt')->whereIn('pt.photo_id', $photos)
            ->join('photos as p', 'p.id', '=', 'pt.photo_id')
            ->leftJoin('litter_objects as o', 'o.id', '=', 'pt.litter_object_id')
            ->leftJoin('litter_object_types as t', 't.id', '=', 'pt.litter_object_type_id')
            ->leftJoin('categories as c', 'c.id', '=', 'pt.category_id')
            ->leftJoin('photo_tag_extra_tags as e', 'e.photo_tag_id', '=', 'pt.id')
            ->orderBy('pt.photo_id')->orderBy('pt.id')->orderBy('e.id')
            ->select('pt.*', 'p.updated_at as photo_updated', 'p.deleted_at', 'p.processed_fp', 'p.xp',
                'o.key as object_key', 't.key as type_key', 'c.key as category_key',
                'e.id as extra_id', 'e.tag_type', 'e.tag_type_id', 'e.quantity as extra_quantity');

        return $tags->cursor()->chunkWhile(fn ($item, $key, $group) => $item->photo_id === $group->last()->photo_id);
    }

    /** Score all tags in the same pass that binds the preview to the current photo data. */
    private function review(array $row, string $report, ?array $sampleIds = null): array
    {
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$row, $report], JSON_THROW_ON_ERROR));
        $quick = MigrateTag::quickTagsFor($row['id'], $this->sourceCategoryId($row))->select('qt.*')->orderBy('qt.id');
        $impact = ['with_other_tags' => 0, 'xp_changed' => 0, 'xp_delta' => 0];
        $materialId = $row['material'] ? Materials::where('key', $row['material'])->sole()->id : null;
        if ($materialId) {
            $impact['material_additions'] = 0;
        }
        $examples = [];
        foreach ($this->tagGroups($this->photoIds($row)) as $group) {
            foreach ($group as $item) {
                hash_update($hash, json_encode($item, JSON_THROW_ON_ERROR));
            }
            if ($sampleIds === null) {
                continue;
            }
            $id = $group->first()->photo_id;
            $photo = $this->projectPhoto($row, $group, $materialId);
            if ($materialId) {
                $impact['material_additions'] += $photo['material_additions'];
            }
            $delta = $photo['xp_after'] - $photo['xp_before'];
            $impact['xp_delta'] += $delta;
            $impact['xp_changed'] += (int) ($delta !== 0);
            $impact['with_other_tags'] += (int) ($photo['other_records'] > 0);
            if (in_array($id, $sampleIds, true)) {
                $examples[$id] = $photo;
            }
        }
        foreach ($row['repair_link'] ? [] : $quick->cursor() as $item) {
            hash_update($hash, json_encode($item, JSON_THROW_ON_ERROR));
        }

        return ['revision' => hash_final($hash), 'impact' => $impact, 'examples' => $examples];
    }

    /** Each joined row represents one extra. Count the parent observation just once. */
    private function projectPhoto(array $row, LazyCollection $records, ?int $materialId): array
    {
        $lastTag = null;
        $missingMaterial = [];
        $changes = [];
        $other = $objectXp = $brands = $materials = $custom = 0;
        foreach ($records as $tag) {
            if ($tag->id !== $lastTag) {
                $lastTag = $tag->id;
                $affected = $tag->litter_object_id === $row['id']
                    && (! $row['repair_link'] || $tag->category_litter_object_id === null)
                    && ($row['source_category'] === null || $tag->category_key === $row['source_category']);
                if ($affected) {
                    if ($materialId) {
                        $missingMaterial[$tag->id] = $tag->quantity;
                    }
                    $changes[] = [
                        'category' => $tag->category_key, 'quantity' => $tag->quantity,
                        'picked_up' => $tag->picked_up === null ? null : (bool) $tag->picked_up,
                    ];
                } else {
                    $other++;
                }
                if ($tag->litter_object_id) {
                    $objectXp += XpScore::observationXp(
                        $affected ? $row['new'] : ($tag->object_key ?? ''),
                        $affected ? $row['type'] : $tag->type_key,
                        $tag->quantity, (bool) $tag->picked_up
                    );
                }
            }
            if ($materialId && $tag->tag_type === Dimension::MATERIAL->value && $tag->tag_type_id === $materialId) {
                unset($missingMaterial[$tag->id]);
            }
            match ($tag->tag_type) {
                Dimension::MATERIAL->value => $materials += $tag->quantity,
                Dimension::CUSTOM_TAG->value => $custom += $tag->quantity,
                Dimension::BRAND->value => $brands += $tag->extra_quantity,
                default => null,
            };
        }

        return [
            'changes' => $changes, 'other_records' => $other, 'xp_before' => (int) $records->first()->xp,
            'material_additions' => count($missingMaterial),
            'xp_after' => $objectXp + XpScore::extrasXp($brands, $materials + array_sum($missingMaterial), $custom),
        ];
    }

    private function command(array $row, bool $apply = false): array
    {
        $args = self::migrationArguments($row);
        if (app()->isLocal()) {
            $args['--mysql-only'] = true;
        }
        if ($apply) {
            $args['--apply'] = true;
        }
        $code = Artisan::call('olm:migrate-tag', $args);

        return [$code === 0, Artisan::output()];
    }

    /** Both the admin page and the batch CLI use the exact catalogue recommendation. */
    public static function migrationArguments(array $row): array
    {
        $args = ['old' => $row['old'], 'new' => $row['new']];
        if ($row['material']) {
            $args['--material'] = $row['material'];
        }
        if ($row['repair_link']) {
            $args['--repair-link'] = $row['source_category'];
        } elseif ($row['prepare_links']) {
            $args['--prepare-link'] = $row['prepare_links'];
        }
        if ($row['prepare_type'] && $row['destination_category']) {
            $args['--prepare-link'] = [$row['destination_category']];
        } elseif ($row['prepare_type']) {
            $args['--prepare-type'] = true;
        }
        if ($row['source_category'] !== null && ! $row['repair_link']) {
            $args['--from-category'] = $row['source_category'];
            $args['--to-category'] = $row['destination_category'];
        }
        if ($row['type'] !== null) {
            $args['--type'] = $row['type'];
        }

        return $args;
    }

    private function checked(int $id, string $revision, ?array $move): array
    {
        $row = $this->source($id, $move);
        abort_unless($this->eligible($row), 409, 'This recommendation is on hold.');
        [$passed, $output] = $this->command($row);
        abort_unless($passed && $this->review($row, $output)['revision'] === $revision, 409, 'Tags changed. Preview again.');

        return $row;
    }

    public function confirm(string $token, int $adminId): TagMigrationRun
    {
        abort_unless($this->enabled(), 403, 'Web tag migrations are available only in the local environment.');
        try {
            $preview = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(422, 'Invalid preview.');
        }
        abort_unless(($preview['admin'] ?? null) === $adminId, 403);
        if ($existing = TagMigrationRun::find($preview['id'])) {
            return $existing;
        }
        abort_if($preview['expires'] <= now()->timestamp, 409, 'Preview expired. Preview again.');
        abort_if(TagMigrationRun::where('active', true)->exists(), 409, 'Another migration is active.');
        $row = $this->checked($preview['source'], $preview['revision'], $preview['move'] ?? null);
        try {
            $run = DB::transaction(function () use ($adminId, $row, $preview) {
                $run = TagMigrationRun::create([
                    'id' => $preview['id'], 'admin_id' => $adminId, 'revision' => $preview['revision'],
                    'old_key' => $row['old'], 'new_key' => $row['new'], 'type_key' => $row['type'],
                    'source_category' => $row['source_category'], 'destination_category' => $row['destination_category'],
                    'state' => 'queued', 'active' => true, 'total_rows' => $row['records'],
                ]);
                $run->audit();

                return $run;
            });
        } catch (UniqueConstraintViolationException) {
            return TagMigrationRun::find($preview['id']) ?? abort(409, 'Another migration is active.');
        }
        try {
            RunTagMigration::dispatch($run->id);
        } catch (Throwable $error) {
            report($error);
            $run->finish('failed', 'Could not dispatch the job. Check the migration queue.');
        }

        return $run->refresh();
    }

    public function execute(TagMigrationRun $run): void
    {
        $id = LitterObject::where('key', $run->old_key)->value('id') ?? abort(409, 'Source object unavailable.');
        $row = $this->checked($id, $run->revision, $run->source_category && $run->destination_category
            ? $this->move($run->destination_category, $run->new_key, $run->type_key) : null);
        [$passed, $output] = $this->command($row, true);
        $run->finish($passed ? 'succeeded' : 'failed', $output);
    }

    public function recover(string $id, int $adminId): void
    {
        abort_unless($this->enabled(), 403);
        DB::transaction(function () use ($id, $adminId): void {
            $run = TagMigrationRun::where('active', true)->lockForUpdate()->findOrFail($id);
            if ($run->state === 'queued') {
                $run->finish('cancelled', 'Cancelled before execution.', $adminId);

                return;
            }
            abort_unless($run->recoverable()
                && (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS available', [MigrateTag::LOCK_NAME])->available === 1,
                409, 'The worker may still be running.');
            $run->finish('failed', 'Worker timed out. Check committed batches and reconcile before resuming.', $adminId);
        });
    }
}
