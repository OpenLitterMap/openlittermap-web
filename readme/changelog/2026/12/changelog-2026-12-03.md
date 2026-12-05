# 2026-12-03

## Public

OpenLitterMap update 🔧 Sign-up now has a bot check to stop fake accounts. Behind the scenes we have moved the whole platform to the latest PHP, Laravel and Node, clearing every known security advisory in our dependencies.

## Session — Laravel 13, PHP 8.5, Node 24 and dependency security fixes (v5.13.3)

- Upgrade Laravel 11.54 → 13.45, PHP constraint `^8.2` → `^8.5`, PHPUnit 10 → 11.5, Tinker 2 → 3; CI runs PHP 8.5. — v5.13.3
- Upgrade Cashier 15 → 16 (stripe-php 13 → 17) and add `meter_id` / `meter_event_name` to `subscription_items`. — v5.13.3
- Upgrade maatwebsite/excel 3.1 → 4.0 (PhpSpreadsheet 1.30 → 5.12); `CreateCSVExport` signatures match the typed interfaces. — v5.13.3
- Upgrade spatie/browsershot 4 → 5, puppeteer 24 → 26, spatie/laravel-backup 8 → 10; `laravel/reverb` constraint `@beta` → `^1.0`. — v5.13.3
- CSRF middleware extends `PreventRequestForgery` (Laravel 13 rename); fix PHP 8.5 deprecations in `helpers.php` and `config/database.php`. — v5.13.3
- `npm audit fix`, `engines` set to Node ≥ 24.22.1 / npm ≥ 12.2.1, override `postcss-selector-parser` under `@tailwindcss/typography`. `composer audit` and `npm audit` both report zero advisories. — v5.13.3
- Review fixes: backup notification config uses the v10 `*Notification` class names (with a regression test), the meter-columns migration no longer guards on existing columns, `readme/Setup.md` documents the manual Chrome install for `_puptest.cjs`, and the Boost version list in `CLAUDE.md` is refreshed. — v5.13.3

## Session — Backups to private S3 (v5.13.4)

- Backups move from the dead Dropbox destination to a private `backups` S3 disk (`AWS_BACKUP_BUCKET`, optional `AWS_BACKUP_KEY` / `AWS_BACKUP_SECRET` / `AWS_BACKUP_REGION`); remove `benjamincrozat/laravel-dropbox-driver` and the `dropbox` disk. — v5.13.4
- Backup is database-only, and `backup:clean`, `backup:run --only-db` and `backup:monitor` are scheduled daily in production (nothing scheduled them before). — v5.13.4
- Backup Slack webhook URL moves from `config/backup.php` to `BACKUP_SLACK_WEBHOOK_URL`. — v5.13.4

## Session — Changelog folders (v5.13.4)

- Changelog files move from `readme/changelog/YYYY-MM-DD.md` to `readme/changelog/YYYY/MM/changelog-YYYY-MM-DD.md` (34 files moved with history); `twitter:changelog` reads the new path via `webChangelogPath()`. The mobile repo's changelog URL is unchanged. — v5.13.4
