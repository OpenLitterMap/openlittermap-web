<?php

namespace App\Models;

use App\Console\Commands\Tags\MigrateTag;
use App\Jobs\RunTagMigration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class TagMigrationRun extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['revision'];

    public function status(): array
    {
        $remaining = $this->active ? DB::table('photo_tags as pt')
            ->join('litter_objects as o', 'o.id', '=', 'pt.litter_object_id')
            ->when($this->source_category, fn ($query, $category) => $query
                ->join('categories as c', 'c.id', '=', 'pt.category_id')->where('c.key', $category))
            ->when($this->source_category && ! $this->destination_category, fn ($query) => $query->whereNull('pt.category_litter_object_id'))
            ->where('o.key', $this->old_key)->count() : null;

        return $this->toArray() + [
            'remaining' => $remaining, 'result' => $this->completedCounts(), 'recoverable' => $this->recoverable(),
        ];
    }

    /** Queued work can be cancelled at once. Running work only after the worker timeout. */
    public function recoverable(): bool
    {
        return (bool) $this->active
            && ($this->state === 'queued' || $this->updated_at->addSeconds(RunTagMigration::TIMEOUT)->isPast());
    }

    /** Historical runs store the command report. Only use its committed totals, never preview counts. */
    private function completedCounts(): ?array
    {
        if ($this->state !== 'succeeded') {
            return null;
        }

        $counts = [];
        foreach (MigrateTag::COMPLETION_LINES as $key => $line) {
            if (! preg_match('/^'.preg_quote($line, '/').': ([0-9,]+)$/m', (string) $this->output, $matches)) {
                return null;
            }
            $counts[$key] = (int) str_replace(',', '', $matches[1]);
        }

        return $counts;
    }

    public function audit(?int $actor = null): void
    {
        AdminActionLog::record('tag_migration.'.$this->state, null, [
            'run_id' => $this->id, 'old' => $this->old_key, 'new' => $this->new_key,
            'type' => $this->type_key, 'total_rows' => $this->total_rows,
            'source_category' => $this->source_category, 'destination_category' => $this->destination_category,
        ], $actor ?? $this->admin_id);
    }

    public function finish(string $state, string $output, ?int $actor = null): void
    {
        DB::transaction(function () use ($state, $output, $actor): void {
            $run = self::where('active', true)->lockForUpdate()->find($this->id);
            if ($run) {
                $run->update(['active' => null, 'state' => $state, 'output' => $output]);
                $run->audit($actor);
            }
        });
    }
}
