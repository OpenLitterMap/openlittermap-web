# OLM Custom Artisan Commands

All custom commands registered via `app/Console/Commands/`. Auto-discovered by Laravel.

---

## Scheduler (Kernel.php)

| Command | Frequency |
|---------|-----------|
| `twitter:daily-report` | Daily at 00:00 |
| `clustering:year --current` | January 1 at 00:01 UTC |
| `clustering:process-dirty` | Every 5 minutes |
| `clustering:update --compare-world` | Daily at 00:10 after dirty tile processing and before the rebuild |
| `clustering:update --all --all-teams` | Daily at 00:10 |
| `backup:clean` | Daily at 01:00 (production only) — prunes old archives per `config/backup.php` retention |
| `backup:run --only-db` | Daily at 01:30 (production only) — MySQL dump to the private `backups` S3 disk (`AWS_BACKUP_BUCKET`) |
| `backup:monitor` | Daily at 03:00 (production only) — emails if the newest backup is older than 1 day or storage exceeds 5 GB |
| `twitter:weekly-impact-report-tweet` | Weekly (Monday 06:30) |
| `twitter:monthly-impact-report-tweet` | Monthly (1st at 06:30) |

---

## Clustering

| Command | Purpose |
|---------|---------|
| `clustering:update --populate` | Backfill NULL tile_keys on photos (50k chunks) |
| `clustering:update --all` | Rebuild All time across all public zoom levels, preserving annual and team rows |
| `clustering:update --compare-world` | Check all-time world cells and the zoom 8 source against public photos without writing |
| `clustering:year --all` | Build all supported capture years. Populate missing tile keys first. |
| `clustering:year --year=2021` | Rebuild one capture year. Use `--current` instead for the current UTC year. |
| `clustering:year --all --compare` | Audit all annual cells without writing. Use `--year=2021` in place of `--all` to check a single year. |
| `clustering:update --team=N` | Cluster a specific team |
| `clustering:update --all-teams` | Cluster all teams with photos |
| `clustering:update --stats` | Report missing public tile keys and compare all public photos against zoom-16 clusters |
| `clustering:update --explain` | Show batch and single-tile plans and exit without rebuilding |
| `clustering:process-dirty` | Process due public tiles and publish enabled world levels. Team maps rebuild separately. |
| `clustering:check-migration` | Verify ordered indexes, keys and columns. Returns nonzero for schema errors and reports photo backfill and queue status separately. |

See `readme/docs/Clustering.md` for full details.

---

## v5 Migration (`app/Console/Commands/tmp/v5/`)

| Command | Purpose |
|---------|---------|
| `olm:v5` | Main migration script — converts photos to v5 tag structure |
| `olm:v5:reset --force` | Reset all v5 migration changes (destructive) |
| `olm:verify-tags-fixed {--user=}` | Verify tag migration accuracy for users |
| `olm:locations:analysis` | Analyze location data integrity (duplicates, orphans) |
| `olm:locations:cleanup` | Merge duplicate locations, remove orphans |
| `olm:extract-brands` | Extract brand-object relationships from all photos |
| `olm:auto-create-brand-relationships` | Auto-create brand relationships (dry-run by default) |
| `olm:validate-brands` | Validate brand-object relationships using AI |

These live in `tmp/` and are intended for the v5 migration period only.

---

## Photos

| Command | Purpose |
|---------|---------|
| `olm:generate-data {photos=1500}` | Generate test data in Cork, Ireland |
| `photos:resize-to-500x500` | Create 500x500 versions of level 3 images for AI |
| `olm:photos:regenerate-time-series` | Regenerate photos_per_month for all locations |

---

## Tags

| Command | Purpose |
|---------|---------|
| `seed:tags` | Catalogue setup for a new local/test database; not a production migration step |
| `olm:migrate-approved-tags` | Preview Ready catalogue mappings, smallest first. Optional `--limit=N` caps the number of mappings. Add `--apply` for one confirmation and sequential execution under the migration lock. Stops on failure or a counter mismatch. See the [batch runbook](PostTagMigrationClean.md#sequential-ready-migrations). |
| `olm:migrate-tag OLD NEW` | Preview one object migration. Add `--apply` to update data and optionally `--type` to set a type. Include `--material=glass` for the approved glass jar replacement. Pair `--from-category` and `--to-category` to move only one unlinked source pair. Use `OLD NEW --repair-link=CATEGORY` to repair only unlinked records and keep the source available. Usually the keys match. The approved Industrial oil repair assigns `oil_container` to the unlinked records. Repeat `--prepare-link=CATEGORY` for approved destination links. A scoped move may prepare its reviewed category link and attach its exact configured type. It can also create a missing destination object when the mapping explicitly allows `prepare_object`. Use `--prepare-type` to enable an explicitly approved type on an existing destination. Local `--mysql-only` skips Redis metric updates. See [deployment guide](PostTagMigrationClean.md). |
| `tags:verify-for-user-id {user_id}` | Verify remaining tags for a user |

---

## Locations

| Command | Purpose |
|---------|---------|
| `locations:fix-and-merge-duplicates` | Delete unused locations |
| `locations:fix-duplicates` | Merge locations and delete old ones |
| `locations:fix-countries-createdby` | Fix created_by for countries |
| `locations:fix-states-createdby` | Fix created_by for states |
| `locations:fix-cities-createdby` | Fix created_by for cities |

---

## Redis

| Command | Purpose |
|---------|---------|
| `redis:refresh-total-contributors` | Calculate total contributors per city → Redis |
| `redis:reset-all-totals-for {type}` | Get category totals → Redis |
| `redis:GenerateTotalPhotosPerMonthForCountry` | Update monthly totals for each location |

These are legacy commands that write to old Redis key patterns. May be superseded by `MetricsService` + `RedisMetricsCollector`.

---

## Teams

| Command | Purpose |
|---------|---------|
| `teams:update-for-id {team_id}` | Update stats for a specific team |

---

## Twitter / Social

| Command | Purpose |
|---------|---------|
| `twitter:daily-report` | Tweet daily OLM summary (scheduled) |
| `twitter:weekly-impact-report-tweet` | Generate + tweet weekly impact report (scheduled) |
| `twitter:monthly-impact-report-tweet` | Generate + tweet monthly impact report (scheduled) |

---

## Global / Utility

| Command | Purpose |
|---------|---------|
| `global:compile-verified-translated-tags` | Generate result_string for global map |
| `global:reset-results-string` | Reset all result_strings to null |
| `olm:generate-daily-leaderboards` | Generate daily leaderboard snapshots |
| `olm:check-daily-for-upload` | Check if contributing users uploaded today |
| `olm:send-email-to-subscribed --campaign=<key>` | Ledger-tracked campaign send to subscribed users + subscribers (resumable) |
| `email:import-suppressions {file}` | Import the SES account-level suppression list (backfill) |
| `olm:unify-translation-files {path}` | Copy missing translation keys from English |
| `littercoin:reset` | Reset littercoin owed to all users |
| `school:assign-manager {email}` | Assign school_manager role to a user |

### `olm:send-email-to-subscribed` (email deliverability)

Sends a campaign email to subscribed users (`emailsub=1`, includes unverified) and standalone subscribers, recording every recipient in the `email_sends` ledger so a send is resumable and a resend never re-mails accepted recipients.

| Switch | Effect |
|--------|--------|
| `--campaign=update28` | **Required.** Ledger namespace for this send |
| `--dry-run` | Print the report only — claims/dispatches/writes nothing |
| `--chunk=100` | Rows loaded per batch |
| `--limit=N` | Cap dispatches (use for the first real run) |
| `--only-email=a@b.com` | Single untracked preview (renamed from the old `--test=`) |
| `--retry-failed` | Re-claim rows in status `failed` |
| `--retry-stale-queued=N` | Re-claim `queued` rows older than N seconds (crash recovery) |

Per-recipient flow: skip if already `accepted` or in-flight `queued`; log `skipped_invalid` (fails `EmailAddress::isSendable()`) or `skipped_suppressed` (in `email_suppressions`); subscribers whose email belongs to a user are counted as duplicates and skipped (user wins); otherwise atomically claim (`uniq(campaign,email)` is the lock) and dispatch one `DispatchEmail` job. Ledger `accepted`/`failed` are written in the job's terminal hooks.

Related: `email:import-suppressions` (SES backfill) and the `POST /webhooks/aws/ses/sns` webhook (live bounces/complaints → suppressions).

#### Production resend runbook (Phase 1)

Run in order:

1. `php artisan migrate` — creates `email_suppressions`, `email_events`, `email_sends`.
2. `aws sesv2 list-suppressed-destinations --region eu-west-1 --page-size 1000 --output json > ses-suppressed.json` then `php artisan email:import-suppressions ses-suppressed.json` — load the SES account-level suppression list **before** any send.
3. `php artisan olm:send-email-to-subscribed --campaign=update28 --dry-run` — preflight report; writes/dispatches nothing.
4. `php artisan olm:send-email-to-subscribed --campaign=update28 --limit=N` — the real send. Resumable: rerun (drop `--limit`, or raise it) to continue; `accepted`/in-flight `queued` rows are never re-mailed.

Prerequisite: set `SES_SNS_TOPIC_ARN` in prod (`eu-west-1`) — the SNS webhook rejects any message whose `TopicArn` differs, and `.env.example` ships it empty.

**Not in Phase 1:** email verification (`users.email_verified_at` + an `email:backfill-verified-at` command) was split out as Phase-2-adjacent — it is **not** part of this deploy. Do not include a `backfill-verified-at` step in this runbook.
