<?php

declare(strict_types=1);

namespace App\Console\Commands\Tags;

use App\Enums\XpScore;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\CategoryObject;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\LitterObjectType;
use App\Models\Litter\Tags\Materials;
use App\Models\Photo;
use App\Services\Metrics\MetricsService;
use App\Services\Tags\GeneratePhotoSummaryService;
use App\Tags\TagsConfig;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * - Retire one object and update its observations, summaries, metrics and saved quick tags.
 * - Example: plasticBags → plastic_bag keeps the category "other".
 * - The old object does not need a CLO; its replacement must have one in each used category.
 * - Run with writes paused. Default is a read-only preview; --apply writes in batches.
 */
class MigrateTag extends Command
{
    public const LOCK_NAME = 'olm:migrate-tag';

    /** Completion lines that TagMigrationRun reads back from the stored report. */
    public const COMPLETION_LINES = [
        'records' => 'Photo-tag records migrated this run',
        'items' => 'Total quantity migrated this run',
        'photos' => 'Photos with summaries regenerated this run',
        'quick_tags' => 'Saved quick tags repointed this run',
        'remaining' => 'Source photo-tag records remaining',
    ];

    private ?Category $from = null;
    private ?Category $to = null;
    private bool $repair = false;

    protected $signature = 'olm:migrate-tag
        {old : Source object key}
        {new : Replacement object key}
        {--type= : Approved replacement type key}
        {--material= : Add the approved material only where missing}
        {--from-category= : Only move the unlinked source pair in this category}
        {--to-category= : Destination category for a scoped move}
        {--repair-link= : Repair only unlinked records in this category and keep the source available}
        {--prepare-link=* : Create a reviewed destination category link when applying}
        {--prepare-type : Enable the reviewed type on its existing destination link when applying}
        {--mysql-only : Update MySQL without publishing Redis metrics (local only)}
        {--apply : Apply the migration; default is a read-only preview}';

    protected $description = 'Replace an object, move a category or repair an approved catalogue link.';

    public function handle(GeneratePhotoSummaryService $summaries, MetricsService $metrics): int
    {
        $locked = false;
        try {
            if ($this->option('mysql-only') && ! app()->isLocal()) {
                throw new RuntimeException('MySQL-only tag migrations are available locally only.');
            }
            if (! Schema::hasColumns('litter_objects', ['retired_at', 'merged_into_id', 'merged_into_type_id'])) {
                throw new RuntimeException('Apply the pending object-retirement schema migrations first.');
            }
            if ($this->option('apply')) {
                self::acquireLock();
                $locked = true;
            }

            $source = LitterObject::where('key', $this->argument('old'))->first();
            $destination = LitterObject::firstOrNew(['key' => $this->argument('new')]);
            $this->from = $this->to = null;
            $this->repair = $this->option('repair-link') !== null;
            if ($this->repair) {
                $this->from = Category::where('key', $this->option('repair-link'))->first();
                if (! $this->from || $this->option('type') !== null || $this->option('from-category') !== null
                    || $this->option('to-category') !== null || $this->option('prepare-link') || $this->option('prepare-type')) {
                    throw new RuntimeException('Link repairs require one approved category and no type.');
                }
            } elseif ($this->option('from-category') !== null || $this->option('to-category') !== null) {
                $this->from = Category::where('key', $this->option('from-category'))->first();
                $this->to = Category::where('key', $this->option('to-category'))->first();
                if (! $this->from || ! $this->to || $this->from->is($this->to)) {
                    throw new RuntimeException('Choose two different existing categories for a move.');
                }
            }
            if (! $source || (! $this->from && $source->id === $destination->id)) {
                throw new RuntimeException('Choose two different existing object keys.');
            }
            $prepare = $this->plannedLinks($source, $destination);
            $typeLink = $this->plannedTypeLink($source, $destination);
            $type = $this->option('type') === null ? null : LitterObjectType::firstOrNew(['key' => $this->option('type')]);
            if ($type && ! $type->exists && ! $typeLink && ! $prepare) {
                throw new RuntimeException('Unknown replacement type.');
            }
            $materialId = $this->plannedMaterial($source, $destination);
            $typeId = $type?->id;
            $plan = $this->plan($source, $destination, $typeId, $prepare, $typeLink);
            $this->report($source, $destination, $type, $plan, $prepare);
            if ($plan === [] && ($source->retired_at !== null || $this->from)) {
                $this->info('Already applied: no source observations or quick tags remain.');
                if ($this->option('apply')) {
                    $this->reportCompletion($source, $destination, $type, 0, 0, 0, 0);
                }
                return self::SUCCESS;
            }
            if (! $this->option('apply')) {
                return self::SUCCESS;
            }

            $this->checkConnections();
            [$destinations, $quickTagsMoved, $typeId] = DB::transaction(function () use (
                $source, $destination, $type, $prepare, $typeLink
            ) {
                if (! $destination->exists) {
                    $destination->save();
                }
                $objects = LitterObject::whereIn('id', [$source->id, $destination->id])
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $source = $objects[$source->id];
                $destination = $objects[$destination->id];
                if ($typeLink || ($type && $prepare)) {
                    $type = LitterObjectType::firstOrCreate(
                        ['key' => $type->key], ['name' => ucwords(str_replace('_', ' ', $type->key))]
                    );
                    $typeLink?->types()->syncWithoutDetaching([$type->id]);
                }
                $typeId = $type?->id;
                $linkObject = $this->repair ? $source : $destination;
                foreach ($prepare as $category => $categoryId) {
                    $link = CategoryObject::firstOrCreate([
                        'category_id' => $categoryId, 'litter_object_id' => $linkObject->id,
                    ]);
                    if ($link->wasRecentlyCreated) {
                        $link->attachMaterialsByKey(TagsConfig::get()[$category][$linkObject->key]['materials'] ?? []);
                    }
                    if ($typeId !== null) {
                        $link->types()->syncWithoutDetaching([$typeId]);
                    }
                }
                $plan = $this->plan($source, $destination, $typeId);
                if ($this->repair) {
                    return [[$this->from->id => $plan[$this->from->id]['clo_id']], 0, null];
                }
                if ($this->from) {
                    $cloId = $plan[$this->from->id]['clo_id'];
                    if (! $this->moveRecord($source)->exists()) {
                        DB::table('tag_category_moves')->insert([
                            'category_id' => $this->from->id, 'litter_object_id' => $source->id,
                            'destination_clo_id' => $cloId, 'type_id' => $typeId,
                        ]);
                    }

                    return [[$this->from->id => $cloId], 0, $typeId];
                }
                $destinations = array_map(fn (array $entry) => $entry['clo_id'], $plan);
                $source->update([
                    'retired_at' => $source->retired_at ?? now(),
                    'merged_into_id' => $destination->id,
                    'merged_into_type_id' => $typeId,
                ]);
                $quickTagsMoved = 0;
                foreach ($destinations as $categoryId => $cloId) {
                    $values = ['clo_id' => $cloId];
                    if ($typeId !== null) {
                        $values['type_id'] = $typeId;
                    }
                    $quickTagsMoved += DB::table('user_quick_tags')->whereIn('clo_id',
                        DB::table('category_litter_object')->where('litter_object_id', $source->id)
                            ->where('category_id', $categoryId)->select('id')
                    )->update($values);
                }
                return [$destinations, $quickTagsMoved, $typeId];
            });

            $moved = 0;
            $quantityMoved = 0;
            $photosUpdated = 0;
            $totalRows = $this->sourceRows($source->id)->count();
            if ($totalRows > 0) {
                $this->line('Progress: 0.0% (0/'.number_format($totalRows).' photo-tag records committed this run).');
            }
            while (true) {
                $this->checkConnections();
                $photoIds = $this->sourceRows($source->id)->select('photo_id')->distinct()
                    ->orderBy('photo_id')->limit(200)->pluck('photo_id');
                if ($photoIds->isEmpty()) {
                    break;
                }
                $started = microtime(true);
                [$count, $quantity, $photoCount] = DB::transaction(function () use ($photoIds, $source, $destination, $typeId, $materialId, $destinations, $summaries, $metrics) {
                    $photos = Photo::withTrashed()->whereIn('id', $photoIds)->orderBy('id')->lockForUpdate()->get();
                    if ($materialId !== null) {
                        $this->addMissingMaterial($source->id, $materialId, $photos->modelKeys());
                    }
                    $quantity = (int) $this->sourceRows($source->id)->whereIn('photo_id', $photos->modelKeys())->sum('quantity');
                    $count = 0;
                    foreach ($destinations as $categoryId => $cloId) {
                        $values = ['category_litter_object_id' => $cloId, 'litter_object_id' => $destination->id];
                        if (! $this->repair) {
                            $values += [
                                'category_id' => $this->to?->id ?? $categoryId,
                                'litter_object_type_id' => $typeId,
                            ];
                        }
                        $count += $this->sourceRows($source->id)->whereIn('photo_id', $photos->modelKeys())
                            ->where('category_id', $categoryId)->update($values);
                    }
                    foreach ($photos as $photo) {
                        $summaries->run($photo);
                        if ($photo->processed_at !== null && ! $photo->trashed()) {
                            $metrics->processLockedPhoto($photo, updateRedis: ! $this->option('mysql-only'));
                        }
                    }
                    return [$count, $quantity, $photos->count()];
                });
                if ($count === 0) {
                    throw new RuntimeException('Source rows remain but the batch made no progress. Keep writes paused and inspect.');
                }
                $moved += $count;
                $quantityMoved += $quantity;
                $photosUpdated += $photoCount;
                // - Advance only after commit; do not round unfinished work up to 100%.
                $percent = floor($moved / max(1, $totalRows) * 1000) / 10;
                $this->line(sprintf(
                    'Progress: %.1f%% (%s/%s photo-tag records committed this run). Batch: %d photos, %.2fs.',
                    $percent, number_format($moved), number_format($totalRows), $photoCount, microtime(true) - $started
                ));
            }
            $this->info('Migration complete.');
            $this->reportCompletion($source, $destination, $type, $moved, $quantityMoved, $photosUpdated, $quickTagsMoved);
            if (! $this->option('mysql-only')) {
                $this->warn('Verify summaries, XP, exports and Redis deltas before reopening writes. These counts do not verify those checks.');
            }
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if ($this->option('apply') && ! $this->option('mysql-only')) {
                $this->warn('Keep writes paused. Inspect the failure and resume with the same arguments; Redis may need rebuilding.');
            }
            return self::FAILURE;
        } finally {
            if ($locked) {
                self::releaseLock();
            }
        }
    }

    private function plannedMaterial(LitterObject $source, LitterObject $destination): ?int
    {
        $rule = config('tag_migrations.recommended')[$source->key] ?? [];
        $material = $this->option('material');
        if ($material === null && ! isset($rule['material'])) {
            return null;
        }
        $category = $rule['categories'][0] ?? null;
        if (! $material || $this->from || isset($rule['hold']) || $this->option('type') !== null
            || ($rule['material'] ?? null) !== $material || $rule['object'] !== $destination->key
            || ! in_array($material, TagsConfig::get()[$category][$destination->key]['materials'] ?? [], true)) {
            throw new RuntimeException('Use the exact approved replacement and material.');
        }
        $categoryId = Category::where('key', $category)->sole()->id;
        if ($this->sourceRows($source->id)->where('category_id', '!=', $categoryId)->exists()
            || $this->quickTags($source->id)->exists()) {
            throw new RuntimeException('Review other source categories and saved quick tags before adding a material.');
        }
        return Materials::where('key', $material)->sole()->id;
    }

    private function addMissingMaterial(int $sourceId, int $materialId, array $photoIds): void
    {
        $ids = $this->sourceRows($sourceId)->whereIn('photo_id', $photoIds)
            ->whereNotExists(fn (Builder $query) => $query->from('photo_tag_extra_tags')
                ->whereColumn('photo_tag_id', 'photo_tags.id')
                ->where('tag_type', 'material')->where('tag_type_id', $materialId))
            ->pluck('id');
        $now = now();
        DB::table('photo_tag_extra_tags')->insert($ids->map(fn (int $id) => [
            'photo_tag_id' => $id, 'tag_type' => 'material', 'tag_type_id' => $materialId,
            'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->all());
    }

    /** Only explicitly reviewed category links for the exact replacement may be prepared. */
    private function plannedLinks(LitterObject $source, LitterObject $destination): array
    {
        $requested = $this->option('prepare-link');
        $rule = config('tag_migrations.recommended')[$source->key] ?? [];
        if (! $this->repair && isset($rule['repair_link']) && $rule['object'] !== $source->key) {
            throw new RuntimeException("Use --repair-link={$rule['repair_link']} to keep the source object active.");
        }
        if ($this->repair) {
            $requested = $rule['prepare_links'] ?? [];
            if (($rule['repair_link'] ?? null) !== $this->from->key || ! in_array($this->from->key, $requested, true)) {
                throw new RuntimeException('Link repair is not approved for this object and category.');
            }
        }
        if (! $destination->exists && (! $requested || ! ($rule['prepare_object'] ?? false) || $source->retired_at)) {
            throw new RuntimeException('The destination object does not exist. Prepare it separately before migrating.');
        }
        if (! $requested) {
            return [];
        }
        $move = $this->to !== null;
        if ($move && (($rule['categories'] ?? []) !== [$this->from->key] || $requested !== [$this->to->key])) {
            throw new RuntimeException('Link preparation requires the approved category move.');
        }
        if (($rule['category'] ?? null) !== $this->to?->key || ($rule['type'] ?? null) !== $this->option('type')
            || (! $move && $this->option('type') !== null && ! ($rule['prepare_type'] ?? false)) || isset($rule['hold'])
            || ($rule['object'] ?? null) !== $destination->key || array_diff($requested, $rule['prepare_links'] ?? [])) {
            throw new RuntimeException('Link preparation is not approved for this mapping.');
        }
        $categories = Category::whereIn('key', $requested)->pluck('id', 'key')->all();
        $catalogue = TagsConfig::get();
        $linkObject = $this->repair ? $source : $destination;
        foreach ($requested as $key) {
            if (! isset($categories[$key], $catalogue[$key][$linkObject->key])) {
                throw new RuntimeException("Unknown catalogue link {$key}/{$linkObject->key}.");
            }
            if ($this->option('type') !== null
                && ! in_array($this->option('type'), $catalogue[$key][$destination->key]['types'] ?? [], true)) {
                throw new RuntimeException('The proposed type is not available on the approved link.');
            }
        }

        return $categories;
    }

    private function plannedTypeLink(LitterObject $source, LitterObject $destination): ?CategoryObject
    {
        if (! $this->option('prepare-type')) {
            return null;
        }
        $rule = config('tag_migrations.recommended')[$source->key] ?? [];
        $category = $rule['categories'][0] ?? null;
        $type = $this->option('type');
        if ($this->from || $this->option('prepare-link') || isset($rule['hold']) || ! ($rule['prepare_type'] ?? false)
            || count($rule['categories']) !== 1 || $rule['object'] !== $destination->key || $rule['type'] !== $type
            || ! in_array($type, TagsConfig::get()[$category][$destination->key]['types'] ?? [], true)) {
            throw new RuntimeException('Type preparation is not approved for this mapping.');
        }

        return CategoryObject::where('litter_object_id', $destination->id)
            ->whereHas('category', fn ($query) => $query->where('key', $category))->first()
            ?? throw new RuntimeException("Missing destination CLO: {$category}/{$destination->key}.");
    }

    /** Build the same read-only checks for preview and the retirement transaction. */
    private function plan(
        LitterObject $source,
        LitterObject $destination,
        ?int $typeId,
        array $prepare = [],
        ?CategoryObject $typeLink = null,
    ): array {
        if ($this->repair) {
            if ($source->retired_at || $destination->retired_at || $this->moveRecord($source)->exists()
                || $this->sourceRows($source->id)->whereNotNull('litter_object_type_id')->exists()) {
                throw new RuntimeException('Only active, untyped observations without a recorded move can be repaired.');
            }
            $categoryId = $this->from->id;
            $link = CategoryObject::where('category_id', $categoryId)->where('litter_object_id', $destination->id)->value('id');
            if (! $link && (! $source->is($destination) || ! isset($prepare[$this->from->key]))) {
                throw new RuntimeException('The required catalogue link is missing.');
            }
            return [$categoryId => ['clo_id' => $link, 'category' => $this->from->key]];
        }
        if ($this->from) {
            return $this->movePlan($source, $destination, $typeId, isset($prepare[$this->to->key]));
        }
        if ($source->retired_at !== null) {
            if ($source->merged_into_id !== $destination->id || $source->merged_into_type_id !== $typeId
                || ($typeLink && $typeId === null)) {
                throw new RuntimeException('The recorded replacement or type disagrees with these arguments.');
            }
            if (! $this->sourceRows($source->id)->exists() && ! $this->quickTags($source->id)->exists()) {
                return [];
            }
        }
        if ($destination->retired_at !== null) {
            throw new RuntimeException('The destination object is retired.');
        }
        foreach (LitterObject::where('merged_into_id', $source->id)->get() as $previous) {
            if ($this->sourceRows($previous->id)->exists() || $this->quickTags($previous->id)->exists()) {
                throw new RuntimeException("Finish {$previous->key} → {$source->key} before starting this mapping.");
            }
        }
        if ($this->sourceRows($source->id)->whereNull('category_id')->exists()) {
            throw new RuntimeException('Source observations have no category. Resolve those before migrating.');
        }
        if ($this->sourceRows($source->id)->whereNotNull('litter_object_type_id')->exists()) {
            throw new RuntimeException('Already-typed source observations require a separately reviewed migration.');
        }
        $categories = $this->sourceRows($source->id)->distinct()->pluck('category_id')
            ->merge($this->quickTags($source->id)->distinct()->pluck('clo.category_id'))->unique();
        $plan = [];
        foreach ($categories as $categoryId) {
            $category = Category::findOrFail($categoryId);
            $clo = $destination->exists
                ? CategoryObject::where('category_id', $categoryId)->where('litter_object_id', $destination->id)->first()
                : null;
            if ($clo === null && ! isset($prepare[$category->key])) {
                throw new RuntimeException("Missing destination CLO: {$category->key}/{$destination->key}. Prepare it separately before migrating.");
            }
            if ($typeLink && ! $typeLink->is($clo)) {
                throw new RuntimeException('Type preparation requires all source records to match the reviewed category.');
            }
            $allowed = $clo?->types()->pluck('litter_object_types.id')->all() ?? [];
            $quickTypes = $this->quickTags($source->id)->where('clo.category_id', $categoryId)->whereNotNull('qt.type_id')->distinct()->pluck('qt.type_id')->all();
            $required = $typeId === null ? $quickTypes : [$typeId];
            if (! $typeLink && ! ($typeId && isset($prepare[$category->key])) && array_diff($required, $allowed)) {
                $ids = $this->quickTags($source->id)->where('clo.category_id', $categoryId)
                    ->whereNotNull('qt.type_id')->whereNotIn('qt.type_id', $allowed)->pluck('qt.id')->implode(', ');
                throw new RuntimeException("Incompatible destination or quick-tag type for {$category->key}/{$destination->key}. Quick tag IDs: {$ids}");
            }
            $plan[(int) $categoryId] = ['clo_id' => $clo?->id, 'category' => $category->key];
        }
        return $plan;
    }

    private function moveRecord(LitterObject $source): Builder
    {
        return DB::table('tag_category_moves')->where('category_id', $this->from->id)
            ->where('litter_object_id', $source->id);
    }

    /** Only unlinked legacy pairs can move. Other categories and their saved tags stay intact. */
    private function movePlan(LitterObject $source, LitterObject $destination, ?int $typeId, bool $prepare): array
    {
        if ($source->retired_at || $destination->retired_at) {
            throw new RuntimeException('Category moves require active objects.');
        }
        $rows = $this->sourceRows($source->id);
        if (CategoryObject::where('category_id', $this->from->id)->where('litter_object_id', $source->id)->exists()
            || (clone $rows)->whereNotNull('category_litter_object_id')->exists()
            || (clone $rows)->whereNotNull('litter_object_type_id')->exists()) {
            throw new RuntimeException('Only unlinked, untyped observations can change category.');
        }
        $clo = CategoryObject::where('category_id', $this->to->id)->where('litter_object_id', $destination->id)->first();
        if (! $prepare && (! $clo || ($typeId !== null && ! $clo->types()->whereKey($typeId)->exists()))) {
            throw new RuntimeException('Choose an active destination link and a permitted type.');
        }
        $record = $this->moveRecord($source)->first();
        if ($record && ($record->destination_clo_id !== $clo?->id || $record->type_id !== $typeId)) {
            throw new RuntimeException('Resume with the previously recorded destination and type.');
        }
        if (! $rows->exists()) {
            if ($record) {
                return [];
            }
            throw new RuntimeException('No observations match the selected source pair.');
        }

        return [$this->from->id => ['clo_id' => $clo?->id, 'category' => $this->to->key]];
    }

    /** The observations a migration touches: one object, optionally a single category. */
    public static function rowsFor(int $objectId, ?int $categoryId = null, bool $unlinkedOnly = false): Builder
    {
        return DB::table('photo_tags')->where('litter_object_id', $objectId)
            ->when($categoryId, fn (Builder $query) => $query->where('category_id', $categoryId))
            ->when($unlinkedOnly, fn (Builder $query) => $query->whereNull('category_litter_object_id'));
    }

    public static function quickTagsFor(int $objectId, ?int $categoryId = null): Builder
    {
        return DB::table('user_quick_tags as qt')->join('category_litter_object as clo', 'clo.id', '=', 'qt.clo_id')
            ->where('clo.litter_object_id', $objectId)
            ->when($categoryId, fn (Builder $query) => $query->where('clo.category_id', $categoryId));
    }

    private function sourceRows(int $objectId): Builder
    {
        return self::rowsFor($objectId, $this->from?->id, $this->repair);
    }

    private function quickTags(int $objectId): Builder
    {
        return self::quickTagsFor($objectId, $this->from?->id);
    }

    private function report(LitterObject $source, LitterObject $destination, ?LitterObjectType $type, array $plan, array $prepare): void
    {
        $mode = $this->option('apply') ? 'APPLY' : 'DRY RUN';
        if ($this->option('mysql-only')) {
            $this->line('Local MySQL only.');
        }
        if ($this->repair) {
            $this->line("Repair only unlinked observations in {$this->from->key}/{$source->key}. Keep the source available.");
        } elseif ($this->from) {
            $this->line("Category move: {$this->from->key}/{$source->key} → {$this->to->key}/{$destination->key}");
        }
        $destinationId = $destination->id ?? 'new';
        $this->info("{$mode}: {$source->key} ({$source->id}) → {$destination->key} ({$destinationId})");
        if ($source->retired_at !== null && $plan !== []) {
            $this->line('Resume: matching retirement is recorded; processing remaining rows.');
        }
        $this->line('Rows: '.$this->sourceRows($source->id)->count());
        $this->line('Photos: '.$this->sourceRows($source->id)->distinct()->count('photo_id'));
        $this->line('Quantity: '.$this->sourceRows($source->id)->sum('quantity'));
        $this->line('Example photo IDs: '.$this->sourceRows($source->id)->select('photo_id')->distinct()->orderBy('photo_id')->limit(5)->pluck('photo_id')->implode(', '));
        $quickTags = $this->repair ? [] : $this->quickTags($source->id)->select('qt.id', 'qt.clo_id', 'qt.type_id', 'clo.category_id')->get();
        $this->line('Quick tags to repoint: '.count($quickTags));
        foreach ($quickTags as $quick) {
            $destinationClo = $plan[$quick->category_id]['clo_id'] ?? 'new';
            $destinationType = $type?->id ?? $type?->key ?? $quick->type_id ?? 'none';
            $this->line("Quick tag {$quick->id}: CLO {$quick->clo_id} → {$destinationClo}, type {$destinationType}.");
        }
        $this->line('Per-item object XP delta: '.(XpScore::getObjectXp($destination->key, $type?->key) - XpScore::getObjectXp($source->key)));
        $this->line('Whole-photo XP is recalculated using current rules; the per-item delta does not predict that total.');
        $this->line('Replacement type: '.($type?->key ?? 'none'));
        if ($this->option('material')) {
            $this->line('Add missing material: '.$this->option('material'));
        }
        foreach (array_keys($prepare) as $category) {
            $object = $this->repair ? $source : $destination;
            $this->line("Prepare catalogue link: {$category}/{$object->key}.");
        }
        foreach ($plan as $entry) {
            $cloId = $entry['clo_id'] ?? 'new';
            if ($this->option('prepare-type')) {
                $this->line("Enable type {$type->key} for {$entry['category']}/{$destination->key}.");
            }
            $this->line("Destination: {$entry['category']}/{$destination->key}, CLO {$cloId}.");
        }
        if ($this->from) {
            return;
        }
        $empty = CategoryObject::where('litter_object_id', $source->id)->whereNotIn('category_id', array_keys($plan))->count();
        $this->line("Unused source CLOs: {$empty} (informational; no destination required).");
    }

    /**
     * - Report committed work from this invocation, including a resumed run.
     * - Destination totals include observations that existed before this run.
     */
    private function reportCompletion(LitterObject $source, LitterObject $destination, ?LitterObjectType $type, int $rows, int $quantity, int $photos, int $quickTags): void
    {
        $this->newLine();
        $this->info("Post-migration summary: {$source->key} → {$destination->key}");
        $this->line('Replacement type: '.($type?->key ?? 'none'));
        foreach ([
            'records' => $rows, 'items' => $quantity, 'photos' => $photos, 'quick_tags' => $quickTags,
            'remaining' => $this->sourceRows($source->id)->count(),
        ] as $key => $count) {
            $this->line(self::COMPLETION_LINES[$key].': '.number_format($count));
        }
        if ($this->repair) {
            $this->line('Repaired missing links. The category is unchanged and the source object stays active.');
            return;
        }
        $this->line('Source quick tags remaining: '.number_format($this->quickTags($source->id)->count()));
        if ($this->from) {
            $this->line('Only the selected category changed. The source object remains active.');

            return;
        }
        $this->line("Current {$destination->key} totals (all categories/types, including existing records): "
            .number_format($this->sourceRows($destination->id)->count()).' photo-tag records, '
            .number_format((int) $this->sourceRows($destination->id)->sum('quantity')).' total quantity.');
        $this->line('Source object is retired; its recorded replacement remains available for old submissions.');
    }

    /** MySQL counts nested acquisitions on the same connection, including the batch runner. */
    public static function acquireLock(): void
    {
        if ((int) DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK_NAME])->acquired !== 1) {
            throw new RuntimeException('Another tag migration is running.');
        }
    }

    public static function releaseLock(): void
    {
        DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::LOCK_NAME]);
    }

    public static function assertLockOwned(): void
    {
        $lock = DB::selectOne('SELECT IS_USED_LOCK(?) AS owner, CONNECTION_ID() AS connection_id', [self::LOCK_NAME]);
        if ($lock->owner === null || (int) $lock->owner !== (int) $lock->connection_id) {
            throw new RuntimeException('The migration database lock was lost.');
        }
    }

    private function checkConnections(): void
    {
        self::assertLockOwned();
        if (! $this->option('mysql-only') && Redis::connection()->ping() === false) {
            throw new RuntimeException('Redis is unreachable.');
        }
    }
}
