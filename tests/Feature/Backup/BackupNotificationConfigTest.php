<?php

namespace Tests\Feature\Backup;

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
}
