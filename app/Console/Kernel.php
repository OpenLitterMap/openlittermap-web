<?php

namespace App\Console;

use App\Services\Clustering\MapYear;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule (Schedule $schedule): void
    {
//        $schedule->command('sitemap:generate')->daily();
        $schedule->command('twitter:daily-report')->dailyAt('00:00');
        $schedule->command('photos:recover-approvals')->everyMinute()->withoutOverlapping(5);
        if (MapYear::maintains()) {
            $schedule->command('clustering:year --current')->yearlyOn(1, 1, '00:01')->timezone('UTC')
                ->sentryMonitor('map-year-rollover', checkInMargin: 15, maxRuntime: 30, failureIssueThreshold: 1);
        }
        // Keep these jobs in foreground order at 00:10. Drain tiles, measure drift, then repair it.
        $schedule->command('clustering:process-dirty')->everyFiveMinutes()->withoutOverlapping(10);
        if (config('clustering.world_rollup')) {
            $schedule->command('clustering:update --compare-world')->dailyAt('00:10')
                ->sentryMonitor('map-world-compare', checkInMargin: 10, maxRuntime: 10, failureIssueThreshold: 1);
        }
        $schedule->command('clustering:update --all --all-teams')->dailyAt('00:10');

        $schedule->command('backup:clean')->dailyAt('01:00')->environments(['production']);
        $schedule->command('backup:run --only-db')->dailyAt('01:30')->environments(['production']);
        $schedule->command('backup:monitor')->dailyAt('03:00')->environments(['production']);

        $schedule->command('twitter:changelog')->dailyAt('07:00');
        $schedule->command('twitter:weekly-impact-report-tweet')->weeklyOn(1, '06:30');
        $schedule->command('twitter:monthly-impact-report-tweet')->monthlyOn(1, '06:30');
        $schedule->command('twitter:annual-impact-report-tweet')->yearlyOn(1, 1, '06:30');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands (): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
