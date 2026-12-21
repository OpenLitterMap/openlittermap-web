<?php

namespace App\Console\Commands\Clusters;

use App\Services\Clustering\AnnualClusters;
use App\Services\Clustering\ClusterJobLock;
use App\Services\Clustering\MapYear;
use Illuminate\Console\Command;

class ClusterYear extends Command
{
    protected $signature = 'clustering:year {--all} {--year=} {--current} {--compare : Read-only comparison against photos}';
    protected $description = 'Build or audit public clusters by capture year';

    public function handle(AnnualClusters $annual): int
    {
        $year = $this->option('year');
        if (array_sum([$this->option('all'), $this->option('current'), $year !== null]) !== 1
            || ($year !== null && ! validator(['year' => $year], ['year' => MapYear::rule()])->passes())) {
            $this->error('Choose exactly one of --all, --current or --year=YYYY within the supported range.');
            return self::INVALID;
        }

        $years = $this->option('all') ? range(MapYear::FIRST, MapYear::current()) : [(int) ($year ?? MapYear::current())];
        if ($this->option('compare')) {
            $steps = count($years) * count(config('clustering.zoom_levels.all'));
            $result = ClusterProgress::audit($this->output, $steps, fn ($progress) => $annual->compare($years, $progress));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            return $result['status'] === 'clean' ? self::SUCCESS : self::FAILURE;
        }
        if (! MapYear::maintains()) {
            $this->error('Set CLUSTERING_YEARS=true or build before creating annual clusters.');
            return self::FAILURE;
        }

        $missing = $annual->missingTileYear(min($years), max($years));
        if ($missing !== null) {
            $this->error("Missing tile keys for $missing. No years changed. Run php artisan clustering:update --populate --all, then retry.");
            return self::FAILURE;
        }

        $ran = ClusterJobLock::run(10, function () use ($annual, $years) {
            $levels = count(config('clustering.zoom_levels.tile')) + count(config('clustering.zoom_levels.global'));
            $bar = ClusterProgress::bar($this->output, count($years) * $levels, 'Building annual clusters', liveOnly: true);
            foreach ($years as $index => $year) {
                try {
                    $annual->rebuild($year, function ($done, $zoom) use ($bar, $year, $index, $levels) {
                        $bar?->setMessage("Building $year zoom $zoom");
                        $bar?->setProgress($index * $levels + $done);
                    });
                    if ($index + 1 === count($years)) {
                        $bar?->finish();
                    }
                } finally {
                    $bar?->clear();
                }
                $this->info(ClusterProgress::prefix($index + 1, count($years))."Rebuilt public clusters for $year.");
            }
        });
        if (! $ran) {
            $this->error('Another public cluster job is running. Retry the year command.');
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
