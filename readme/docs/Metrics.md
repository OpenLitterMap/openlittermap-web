# OpenLitterMap v5 — MetricsService

## Overview

`MetricsService` is the **single writer** for all metrics in OpenLitterMap v5. It writes to both MySQL (source of truth) and Redis (derived cache) and handles creates, updates, and deletes with full idempotency.

For when and how MetricsService gets called, see **Upload.md**.
This document covers **how it works internally**.

---

## Three Operations

### `processPhoto($photo)` — Create or Update

Called when tags are verified. Determines whether this is a first-time process or a re-process based on `processed_at`.

**Routing logic:**
- **Community photos** earn the upload bonus immediately, including photos kept private by choice. `recordUploadMetrics()` sets `processed_at` and `processed_xp` so tagging adds only the change in XP.
- **School photos** wait for teacher approval. `UploadPhotoController` checks `isSchool()` and skips upload credit. At approval, `doCreate()` records the upload and all XP together.
- **Revoke + re-approve:** `deletePhoto()` clears `processed_at`, so re-approval also routes to `doCreate()`.

`doCreate()` increments `users.xp` directly (added for the school pipeline so XP is awarded atomically at approval time).

```
processPhoto($photo)
├── Lock row (SELECT FOR UPDATE)
├── Extract metrics from photo.summary JSON
├── Compute fingerprint (xxh128 of normalized tags)
├── Compare fingerprint + XP to stored values
│   └── If identical → return (nothing changed)
├── If processed_at is NULL → doCreate()
└── If processed_at exists → doUpdate() ← normal path after upload
```

### `deletePhoto($photo)` — Reverse

Called before removing a processed photo. Calculates negative deltas from stored `processed_tags` and reverses all metrics.

```
deletePhoto($photo)
├── Lock row
├── Read stored processed_tags + processed_xp
├── Calculate negative metrics
├── Upsert negative deltas (GREATEST prevents going below 0)
├── Clear processed_at/fp/tags/xp on photo
└── Decrement Redis counters after commit
```

Admin deletion uses `SoftDeletes`. Owner, teacher and participant deletions use `DeletePhotoAction::deleteLocked()` to reverse processed credit and call `forceDelete()` in the same transaction. File cleanup runs after commit. A failed cleanup queues `DeletePhotoFiles` without repeating the reversal.

---

## Fingerprinting & Idempotency

Every time MetricsService processes a photo, it computes a fingerprint from the normalized tag data:

```php
// Tags sorted for consistency, then hashed
$json = json_encode($tags, JSON_NUMERIC_CHECK);
$fingerprint = substr(hash('xxh128', $json), 0, 16);
```

The fingerprint is stored in `photos.processed_fp`. On subsequent calls:

- **Same fingerprint + same XP** → skip entirely (no work)
- **Different fingerprint or XP** → route to `doUpdate()` which calculates deltas

This means `processPhoto()` is safe to call multiple times on the same photo. The migration script relies on this — if a photo is re-processed, only the differences are applied.

### Stored processing state on photos

| Column | Type | Purpose |
|---|---|---|
| `processed_at` | TIMESTAMP | When metrics were last written. NULL = never processed. |
| `processed_fp` | VARCHAR(32) | xxh128 fingerprint of normalized tags at last processing. |
| `processed_tags` | TEXT | JSON snapshot of tags at last processing. Used for delta calculation. |
| `processed_xp` | INT UNSIGNED | XP value at last processing. Compared alongside fingerprint. |

---

## Metrics Extraction

`extractMetricsFromPhoto()` reads the photo's `summary` JSON and flattens it into countable dimensions:

```php
// Input: photo.summary JSON
{
    "tags": {
        "2": {                          // category_id
            "15": {                     // object_id
                "quantity": 5,
                "materials": {"3": 5},  // material_id: count
                "brands": {},           // empty (brands deferred)
                "custom_tags": {}
            }
        }
    }
}

// Output:
[
    'tags' => [
        'categories' => [2 => 5],
        'objects' => [15 => 5],
        'materials' => [3 => 5],
        'brands' => [],
        'custom_tags' => [],
    ],
    'tags_count' => 10,      // objects + materials + brands + custom (NOT categories)
    'brands_count' => 0,
    'materials_count' => 5,
    'custom_tags_count' => 0,
    'litter' => 5,           // sum of object quantities
    'xp' => 15,              // photo.xp + XpScore::Upload->xp()
]
```

Both summary formats yield quantities by tag ID. `extractMetricsFromPhoto()` adds the upload bonus to `photo.xp`. Creation, edits and deletion all use `tagCounts()`. The tag total includes objects, materials, brands and custom tags. Only object quantities count as litter. Categories and types describe those objects.

### Checking historical totals

Earlier updates could omit custom tags from `metrics.tags`. First-time processing could also count standalone details as litter. Before relying on existing counts, check for inconsistent rows across all scopes and time periods.

```sql
SELECT COUNT(*) AS mismatched_rows
FROM metrics
WHERE tags <> litter + materials + brands + custom_tags;
```

Each photo contributes to multiple rows. Compare mismatches with `photos.processed_tags` before correcting old totals. The check cannot detect errors that cancel out. Reprocessing an unchanged photo skips it when the fingerprint and XP match.

Older private community uploads may have received 5 XP without a corresponding upload record. If `processed_at` is still null, first-time tagging can award those 5 XP again. Verify previous credit before adjusting balances. School photos awaiting approval also have a null `processed_at`.

---

## Delta Calculation (Updates)

When a photo is re-processed (tags changed), MetricsService computes deltas between old and new:

```php
// Old stored: {objects: {15: 5}, materials: {3: 5}}
// New current: {objects: {15: 3, 20: 2}, materials: {3: 3}}

// Deltas:
{
    objects: {15: -2, 20: +2},    // 3 butts instead of 5, +2 new object
    materials: {3: -2},            // 3 plastic instead of 5
}
```

When an owner clears all tags, `PhotoTagsController` calls `processLockedPhoto()` under the existing photo lock only if `processed_at` is set. The empty summary and zero tag XP leave one upload and its bonus. An unprocessed photo stays unprocessed.

Only non-zero deltas are written. This means updates are efficient — changing one tag on a photo with 50 tags only writes the differences.

---

## MySQL: Time-Series Upserts

### `metrics` table schema

```sql
-- Composite unique key
(timescale, location_type, location_id, user_id, year, month, week, bucket_date)

-- Additive counters
uploads, tags, brands, materials, custom_tags, litter, xp
```

### Timescales

| Value | Meaning | bucket_date | year/month/week |
|---|---|---|---|
| 0 | All-time | `1970-01-01` | `0/0/0` |
| 1 | Daily | `2024-03-15` | year/month/ISO week |
| 2 | Weekly (ISO) | Monday of week | ISO year/month/ISO week |
| 3 | Monthly | 1st of month | year/month/0 |
| 4 | Yearly | Jan 1st | year/0/0 |

### Location hierarchy

Every photo writes to up to 4 location scopes:

| LocationType | ID |
|---|---|
| `Global` (0) | 0 |
| `Country` (1) | `photo.country_id` |
| `State` (2) | `photo.state_id` |
| `City` (3) | `photo.city_id` |

### Rows per photo

5 timescales × 4 location scopes × 2 (aggregate + per-user) = **up to 40 rows** per `processPhoto()` call.

### Upload delta logic

| Operation | `uploads` delta |
|---|---|
| Create (first process) | +1 |
| Update (re-process) | 0 |
| Delete | -1 |

### GREATEST prevents negatives

```sql
uploads = GREATEST(uploads + VALUES(uploads), 0)
```

If a delete pushes a counter below 0 (e.g., due to a bug or race condition), `GREATEST` clamps it to 0.

---

## Redis: Derived Aggregates

After the MySQL transaction commits, `RedisMetricsCollector::processPhoto()` is called via `DB::afterCommit()`. This ensures Redis is only updated if MySQL succeeded.

```php
private function updateRedis(Photo $photo, array $payload, string $operation): void
{
    DB::afterCommit(function() use ($photo, $payload, $operation) {
        RedisMetricsCollector::processPhoto($photo, $payload, $operation);
    });
}
```

Local admin tag migrations use `--mysql-only` and call `processLockedPhoto` with `updateRedis: false`. They update MySQL metrics and processed photo snapshots without scheduling the Redis callback. Cached counts can stay stale until a separate rebuild.

The `$operation` parameter (`create`, `update`, `delete`) tells `RedisMetricsCollector` how to handle the payload:

- **create** — increment stats, add to HLL, increment tag hashes and rankings
- **update** — apply deltas (can be positive or negative)
- **delete** — decrement stats, decrement tag hashes and rankings

Redis metrics can be rebuilt from processed photos. Preserve the `littercoin_progress` field in each user’s stats hash before any Redis flush. Replaying metrics cannot restore [progress toward the next coin](Leaderboards.md#rewardlittercoin).

### Redis keys written per scope

| Key pattern | Redis type | Operation |
|---|---|---|
| `{scope}:stats` | HASH | HINCRBY `photos`, `litter`, `xp` |
| `{scope}:hll` | HyperLogLog | PFADD user_id |
| `{scope}:contributor_ranking` | ZSET | ZINCRBY user_id by XP |
| `{scope}:categories` | HASH | HINCRBY category_id by count |
| `{scope}:objects` | HASH | HINCRBY object_id by count |
| `{scope}:materials` | HASH | HINCRBY material_id by count |
| `{scope}:brands` | HASH | HINCRBY brand_id by count |
| `{scope}:custom_tags` | HASH | HINCRBY custom_tag_id by count |
| `{scope}:rank:objects` | ZSET | ZINCRBY object_id by count |
| `{scope}:rank:materials` | ZSET | ZINCRBY material_id by count |
| `{scope}:rank:brands` | ZSET | ZINCRBY brand_id by count |
| `{scope}:lb:xp` | ZSET | ZINCRBY user_id by XP (leaderboard ranking) |
| `user:{id}:stats` | HASH | HINCRBY uploads, xp, litter |
| `user:{id}:tags` | HASH | HINCRBY per-tag breakdown |
| `user:{id}:bitmap` | BITMAP | SETBIT for streak tracking |

### Scope prefixes

```
global              → LocationType::Global
country:{id}        → LocationType::Country
state:{id}          → LocationType::State
city:{id}           → LocationType::City
```

---

## Row Locking

Both `processPhoto()` and `deletePhoto()` use `lockForUpdate()` within a DB transaction:

```php
$photo = Photo::whereKey($photo->id)->lockForUpdate()->first();
```

This prevents two concurrent requests (e.g., admin verify + queue retry) from both reading the same `processed_tags`, computing the same delta, and double-counting.

---

## Code Review Notes

1. **`processed_xp` is INT UNSIGNED** — fixed. Migration and MigrationScript both use `INT UNSIGNED` (0–4,294,967,295). No overflow risk.

2. **Per-user metrics rows** — `buildTimeSeriesRows()` produces TWO rows per timescale × location: aggregate (`user_id=0`) and per-user (`user_id=$photo->user_id`). Per-user rows power time-filtered leaderboards (see `readme/docs/Leaderboards.md`).

3. ~~`getRedisScopes()` method exists but is unused.~~ **Fixed** — method deleted. `updateRedis()` passes the photo to `RedisMetricsCollector` which computes scopes internally.

4. **Weekly ISO year** — uses `$timestamp->format('o')` for ISO year (correct) and `$timestamp->format('W')` for ISO week (correct). Edge case: week 1 of January may belong to the previous ISO year. The code handles this correctly.

5. **`GREATEST` on upsert** — prevents negative counters on deletes, which is defensive. Trade-off: if a bug causes over-counting, deletes won't fully reverse it. Acceptable — better than negative counts on a public dashboard.

6. **`extractMetricsFromPhoto` reads `$photo->summary`** — this means the summary JSON must be populated BEFORE `processPhoto()` is called. The migration script does `updateTags($photo)` then `$photo->refresh()` then `processPhoto($photo)` — the refresh ensures the summary is loaded. For the live tagging flow, `AddTagsToPhotoAction` must write the summary before `TagsVerifiedByAdmin` fires.

7. **`ProfileController::getGlobalRank()`** — Duplicated 22-line rank calculation in `show()` and `index()` was extracted into a private `getGlobalRank(int $userId, int $fallbackXp): int` method. Uses `LocationType::Global->value` instead of magic number `0`.

---

## ProcessPhotoMetrics Listener

The `ProcessPhotoMetrics` listener locks the photo before calling `MetricsService::processLockedPhoto()`. If a teacher has revoked approval, the listener skips the private school photo and its achievement check. For a missing photo it logs a warning and returns.

---

## End-to-End Lifecycle Tests

`tests/Feature/Lifecycle/` contains integration tests that exercise the complete user journey through real API endpoints with no mocks: upload, tag, edit, delete, re-upload. Each test verifies MySQL metrics, Redis stats/leaderboards, profile API, and leaderboard API at every step.

| File | Tests | Assertions | Covers |
|---|---|---|---|
| `TrustedUserLifecycleTest.php` | 2 | 100+ | Full lifecycle + mixed tags XP arithmetic |
| `UntrustedUserLifecycleTest.php` | 4 | 90+ | Full lifecycle, admin approval idempotency (no double-counting), placeholder visibility (UNVERIFIED on leaderboard but not on map), tag replacement |

---

## Related Docs

| Document | Covers |
|---|---|
| **Upload.md** | When MetricsService runs (pipeline), EventServiceProvider, Redis key alignment, location model |
| **Tags.md** | Summary JSON structure, XP calculation, tag hierarchy |
| **Leaderboards.md** | Redis ZSETs for all-time rankings, MySQL per-user metrics for time-filtered |
