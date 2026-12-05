<?php

namespace Tests\Feature\Backup;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Config\Config;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Regression: spatie/laravel-backup v10 renamed its notification classes (added the
 * `Notification` suffix). A config map keyed by the old names made `via()` fatal with
 * an undefined array key, so a failed backup would go unreported.
 */
class BackupNotificationConfigTest extends TestCase
{
    public function test_every_backup_notification_resolves_its_channels_from_config(): void
    {
        $configured = app(Config::class)->notifications->notifications;

        $shipped = [];
        foreach (Finder::create()->files()->name('*Notification.php')->in(base_path('vendor/spatie/laravel-backup/src/Notifications/Notifications')) as $file) {
            $shipped[] = 'Spatie\\Backup\\Notifications\\Notifications\\' . $file->getBasename('.php');
        }

        $this->assertCount(6, $shipped);

        foreach ($shipped as $notificationClass) {
            $this->assertArrayHasKey($notificationClass, $configured);
            $this->assertSame(['mail'], $configured[$notificationClass]);
        }

        foreach (array_keys($configured) as $configuredClass) {
            $this->assertTrue(class_exists($configuredClass), "{$configuredClass} is configured but does not exist");
        }
    }

    /**
     * Regression: the Dropbox destination was dead and its driver returned a raw Flysystem
     * instance, which laravel-backup v10 rejects with a TypeError before writing anything.
     */
    public function test_backups_go_to_the_private_s3_disk(): void
    {
        config(['filesystems.disks.backups.bucket' => 'test-backups']);

        $backupConfig = app(Config::class);

        $this->assertSame(['backups'], $backupConfig->backup->destination->disks);
        $this->assertSame(['backups'], config('backup.monitor_backups.0.disks'));

        $this->assertSame('s3', config('filesystems.disks.backups.driver'));
        $this->assertSame('private', config('filesystems.disks.backups.visibility'));
        $this->assertInstanceOf(Filesystem::class, Storage::disk('backups'));
    }

    public function test_backup_is_database_only(): void
    {
        $source = app(Config::class)->backup->source;

        $this->assertSame([], $source->files->include);
        $this->assertSame(['mysql'], $source->databases);
    }

    public function test_backup_clean_run_and_monitor_are_scheduled_daily_in_production(): void
    {
        $events = collect(app(Schedule::class)->events());

        $expected = [
            'backup:clean' => '0 1 * * *',
            'backup:run --only-db' => '30 1 * * *',
            'backup:monitor' => '0 3 * * *',
        ];

        foreach ($expected as $command => $cron) {
            $event = $events->first(fn ($event) => str_ends_with($event->command, "'artisan' {$command}"));

            $this->assertNotNull($event, "{$command} is not scheduled");
            $this->assertSame($cron, $event->expression);
            $this->assertSame(['production'], $event->environments);
        }
    }
}
