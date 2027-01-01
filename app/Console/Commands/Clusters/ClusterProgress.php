<?php

namespace App\Console\Commands\Clusters;

use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutputInterface;

final class ClusterProgress
{
    /** Keep JSON stdout and buffered Artisan::call() results free of progress output. */
    public static function bar(OutputStyle $output, int $total, string $label, bool $liveOnly = false): ?ProgressBar
    {
        $console = $output->getOutput();
        if (! $total || ! $console instanceof ConsoleOutputInterface || $console->isQuiet()
            || ($liveOnly && ! $console->getErrorOutput()->isDecorated())) {
            return null;
        }

        $bar = new ProgressBar($console->getErrorOutput(), $total);
        $bar->setFormat('%message%  %current%/%max% [%bar%] %percent:3s%%');
        $bar->setBarWidth(18);
        $bar->setMessage($label);
        $bar->start();

        return $bar;
    }

    public static function finish(OutputStyle $output, ?ProgressBar $bar): void
    {
        if ($bar) {
            $bar->finish();
            $output->getErrorStyle()->newLine();
        }
    }

    public static function audit(OutputStyle $output, int $steps, \Closure $compare): array
    {
        $bar = self::bar($output, $steps, 'Checking clusters');
        try {
            $result = $compare(function (int $done, int $zoom, ?int $year = null) use ($bar): void {
                $scope = $year ?? 'world';
                $bar?->setMessage("Checking $scope zoom $zoom");
                $bar?->setProgress($done);
            });
            $bar?->finish();

            return $result;
        } finally {
            if ($bar) {
                $output->getErrorStyle()->newLine();
            }
        }
    }

    public static function prefix(int $done, int $total): string
    {
        return sprintf('[%3d%%] ', intdiv(100 * $done, $total));
    }
}
