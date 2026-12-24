<?php

namespace App\Services\Admin;

use App\Console\Commands\Tags\MigrateTag;
use App\Enums\XpScore;
use App\Models\Litter\Tags\LitterObject;
use Illuminate\Support\Facades\DB;

final class TagCatalogue
{
    /** Aggregate observations before joining types, so a link with several types only counts once. */
    public function inventory(?int $sourceId = null, ?array $move = null): array
    {
        $objects = LitterObject::all()->keyBy('id');
        $types = DB::table('litter_object_types')->pluck('key', 'id');
        $categories = DB::table('categories')->pluck('key', 'id');
        $moves = DB::table('tag_category_moves as m')
            ->leftJoin('category_litter_object as c', 'c.id', '=', 'm.destination_clo_id')
            ->select('m.*', 'c.category_id as target_category', 'c.litter_object_id as target_object')
            ->get()->keyBy(fn ($entry) => $entry->litter_object_id.':'.$entry->category_id);
        $allowed = DB::table('category_object_types')->get()->groupBy('category_litter_object_id');
        $links = [];
        foreach (DB::table('category_litter_object')->get() as $link) {
            $links[$link->litter_object_id][$link->category_id] = [
                'id' => $link->id,
                'category' => $categories[$link->category_id],
                'types' => $allowed->get($link->id, collect())->map(fn ($row) => $types[$row->litter_object_type_id])
                    ->sort()->values()->all(),
            ];
        }

        $counts = DB::table('photo_tags')->whereNotNull('litter_object_id')
            ->when($sourceId !== null, fn ($query) => $query->where('litter_object_id', $sourceId))
            ->selectRaw('litter_object_id, category_id, COUNT(*) AS records, SUM(quantity) AS items,
                COUNT(litter_object_type_id) AS typed')
            ->groupBy('litter_object_id', 'category_id')->get();
        $quick = DB::table('user_quick_tags as q')->join('category_litter_object as c', 'c.id', '=', 'q.clo_id')
            ->when($sourceId !== null, fn ($query) => $query->where('c.litter_object_id', $sourceId))
            ->selectRaw('c.litter_object_id, c.category_id, COUNT(*) AS total')
            ->groupBy('c.litter_object_id', 'c.category_id')->get();
        $usage = [];
        foreach ($counts as $row) {
            $usage[$row->litter_object_id][$row->category_id] = [
                'records' => (int) $row->records, 'items' => (int) $row->items, 'typed' => (int) $row->typed,
            ];
        }
        foreach ($quick as $row) {
            $usage[$row->litter_object_id][$row->category_id]['quick_tags'] = (int) $row->total;
        }

        $catalogue = $rows = $completed = [];
        $byKey = $objects->keyBy('key');
        $rules = config('tag_migrations.recommended');
        foreach ($objects as $object) {
            $id = $object->id;
            if ($sourceId !== null && $id !== $sourceId) {
                continue;
            }
            if (! $object->retired_at && $sourceId === null) {
                foreach ($links[$id] ?? [] as $categoryId => $link) {
                    $catalogue[] = $link + [
                        'object' => $object->key,
                        'records' => $usage[$id][$categoryId]['records'] ?? 0,
                        'items' => $usage[$id][$categoryId]['items'] ?? 0,
                    ];
                }
            }

            $parts = [];
            foreach ($usage[$id] ?? [] as $categoryId => $stats) {
                $parts[] = $stats + [
                    'category_id' => $categoryId,
                    'category' => $categories[$categoryId] ?? null,
                    'missing' => ! isset($links[$id][$categoryId]),
                    'records' => 0, 'items' => 0, 'quick_tags' => 0, 'typed' => 0,
                ];
            }
            $broken = array_filter($parts, fn ($part) => $part['missing']);
            $rule = $rules[$object->key] ?? null;
            $new = $rule['object'] ?? null;
            $type = $rule['type'] ?? null;
            $repair = null;
            $excluded = 0;
            if (! $object->retired_at && isset($rule['repair_link'])) {
                $part = collect($parts)->firstWhere('category', $rule['repair_link']);
                if ($part) {
                    $pending = MigrateTag::rowsFor($id, $part['category_id'], true)
                        ->selectRaw('COUNT(*) AS records, SUM(quantity) AS items, COUNT(litter_object_type_id) AS typed')->first();
                    if ($pending->records) {
                        $repair = $part['category'];
                        $excluded = array_sum(array_column($parts, 'records')) - $pending->records;
                        $parts = $broken = [array_replace($part, [
                            'records' => (int) $pending->records, 'items' => (int) $pending->items,
                            'typed' => (int) $pending->typed, 'quick_tags' => 0,
                        ])];
                    }
                }
                if (! $repair) {
                    $rule = null;
                }
            }
            if ($object->retired_at) {
                $new = $objects->get($object->merged_into_id)?->key;
                $type = $types->get($object->merged_into_type_id);
                if (! $parts) {
                    $completed[] = ['old' => $object->key, 'new' => $new, 'type' => $type, 'retired_at' => $object->retired_at];
                    continue;
                }
            } elseif (! $broken) {
                continue;
            }
            $sourceCategory = null;
            $locked = false;
            $approvedMove = isset($rule['category']) && ! isset($rule['hold']);
            $approvedCategory = $rule['category'] ?? null;
            $xpHold = ($rule['hold'] ?? null) === 'xp_review' && isset($rule['category']);
            if (! $object->retired_at && ($approvedMove || $xpHold || ($rule['hold'] ?? null) === 'needs_category_move')) {
                $part = collect($broken)->firstWhere('category', $rule['categories'][0]);
                if ($part && ! $part['typed']) {
                    $sourceCategory = $part['category'];
                    $excluded = array_sum(array_column($parts, 'records')) - $part['records'];
                    $parts = $broken = [$part];
                    $record = $moves->get($id.':'.$part['category_id']);
                    $locked = $approvedMove || $xpHold || $record !== null;
                    if ($record !== null) {
                        $new = $objects->get($record->target_object)?->key;
                        $type = $types->get($record->type_id);
                        $rule['category'] = $categories->get($record->target_category);
                    }
                    if ($move !== null) {
                        abort_if($xpHold, 422, 'The recommended move is awaiting XP approval.');
                        if ($locked) {
                            abort_unless($move['object'] === $new && $move['category'] === $rule['category']
                                && ($move['type'] ?? null) === $type, 409, 'Use the locked destination for this move.');
                        }
                        $new = $move['object'];
                        $rule['category'] = $move['category'];
                        $type = $move['type'] ?? null;
                    }
                }
            }
            if ($move !== null && $sourceCategory === null) {
                abort(422, 'Only eligible category moves accept a destination.');
            }
            $destination = $byKey->get($new);
            $xp = $new ? XpScore::getObjectXp($new, $type) - XpScore::getObjectXp($object->key) : null;
            $targets = $destination && ! $destination->retired_at ? $links[$destination->id] ?? [] : [];
            $prepare = [];
            $prepareType = false;
            $prepareObject = ! $destination && ($rule['prepare_object'] ?? false);
            if (($prepareObject || ($destination && ! $destination->retired_at)) && ! $object->retired_at && ! isset($rule['hold'])) {
                $existingLinks = $repair ? ($links[$id] ?? []) : $targets;
                $prepare = array_values(array_diff($rule['prepare_links'] ?? [], array_column($existingLinks, 'category')));
                if (($rule['prepare_type'] ?? false) && count($rule['categories']) === 1 && $type !== null) {
                    $target = collect($targets)->firstWhere('category', $rule['categories'][0]);
                    $prepareType = $target && ! in_array($type, $target['types'], true);
                }
            }
            if ($sourceCategory !== null) {
                $target = collect($targets)->firstWhere('category', $rule['category']);
                $canPrepare = $approvedMove && $record === null && $rule['category'] === $approvedCategory
                    && in_array($approvedCategory, $rule['prepare_links'] ?? [], true)
                    && ($prepareObject || ($destination && ! $destination->retired_at));
                $prepareType = $canPrepare && $target && $type !== null && ! in_array($type, $target['types'], true);
                [$status, $reason] = match (true) {
                    (! $target && ! $canPrepare) || $sourceCategory === $rule['category'] || $rule['category'] === 'unclassified'
                        => ['destination_missing', 'Choose an existing object in a different active category.'],
                    $type !== null && ! $canPrepare && ! in_array($type, $target['types'], true)
                        => ['destination_missing', 'Choose a permitted type for the destination.'],
                    $xpHold => ['xp_review', 'This recommendation is awaiting XP approval.'],
                    $xp !== ($rule['approved_xp_delta'] ?? 0)
                        || ($xp !== 0 && (! $approvedMove || $rule['category'] !== $approvedCategory
                            || $new !== $rule['object'] || $type !== ($rule['type'] ?? null)))
                        => ['xp_review', 'This XP change has not been approved for the selected destination.'],
                    $record !== null => ['resume', 'Resume the remaining records with the original destination.'],
                    $approvedMove => ['ready', 'Only the approved category and object will move.'],
                    default => ['needs_category_move', 'Only the selected category and object will move.'],
                };
            } else {
                [$status, $reason] = $this->decision($rule, $object, $new, $type, $parts, $xp, $targets, $prepare, $prepareType);
            }
            $rows[] = [
                'id' => $id, 'old' => $object->key, 'new' => $new, 'type' => $type,
                'material' => $rule['material'] ?? null,
                'source_category' => $repair ?? $sourceCategory, 'move_locked' => $locked || $repair !== null,
                'repair_link' => $repair !== null, 'excluded_records' => $excluded,
                'destination_category' => $rule['category'] ?? null,
                'prepare_object' => $status === 'ready' && $prepareObject,
                'prepare_links' => $status === 'ready' ? $prepare : [],
                'prepare_type' => $status === 'ready' && $prepareType,
                'categories' => $parts, 'broken' => array_sum(array_column($broken, 'records')),
                'records' => array_sum(array_column($parts, 'records')), 'items' => array_sum(array_column($parts, 'items')),
                'quick_tags' => array_sum(array_column($parts, 'quick_tags')),
                'xp_delta' => $xp, 'status' => $status, 'reason' => $reason,
            ];
        }

        return compact('rows', 'catalogue', 'completed');
    }

    private function decision(?array $rule, LitterObject $object, ?string $new, ?string $type, array $parts,
        ?int $xp, array $links, array $prepare, bool $prepareType): array
    {
        if (! $rule || $new !== $rule['object'] || $type !== ($rule['type'] ?? null)) {
            return ['review', 'No matching recommendation. Review this object before migration.'];
        }
        if (isset($rule['hold'])) {
            return [$rule['hold'], match ($rule['hold']) {
                'keep_key' => 'Keep this object and repair the missing category link.',
                'needs_category_move' => 'The source category or existing types require review before moving.',
                'disputed' => 'The proposed replacement may change the meaning of this observation.',
                'xp_review' => 'Changing the XP rate requires separate approval.',
                'taxonomy_review' => 'Decide how to represent iced tea across bottles and cans before migrating either key.',
                default => 'Confirm the earlier migration in this database before continuing.',
            }];
        }
        if ($xp !== 0 || isset($rule['category'])) {
            return ['review', 'Check the category and XP change.'];
        }
        $destinations = array_column($links, null, 'category');
        foreach ($parts as $part) {
            $category = $part['category'];
            if (! in_array($category, $rule['categories'], true) || $part['typed']) {
                return ['review', 'An unreviewed category or existing type needs attention.'];
            }
            if (! isset($destinations[$category])) {
                if ((! isset($rule['repair_link']) || $object->key === $new) && in_array($category, $prepare, true)) {
                    continue;
                }
                return ['destination_missing', "Prepare the active catalogue entry {$category}/{$new}, then refresh to preview this replacement."];
            }
            if ($type && ! $prepareType && ! in_array($type, $destinations[$category]['types'], true)) {
                return ['destination_missing', "Type {$type} is unavailable for {$category}/{$new}."];
            }
        }

        return $object->retired_at
            ? ['resume', 'This object was retired. Only the recorded replacement can resume.']
            : ['ready', 'Preview the full migration before confirming.'];
    }
}
