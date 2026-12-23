# OpenLitterMap v5 — Clustering System

## Overview

Hierarchical grid-based clustering for map visualization. Photos are grouped into clusters at 9 zoom levels (0, 2, 4, 6, 8, 10, 12, 14, 16) using a two-tier strategy:

- **Global (zoom 0–6)** — Every five minutes the worker updates All time and individual years from zoom 8. A nightly job checks All time against public photos before rebuilding it.
- **Per-tile (zoom 8-16):** Uses pre-computed tile keys and generated columns for performance

Team clustering is unified into the same `clusters` table via a `team_id` column (`0` = global, `N` = team-specific). Incremental updates for global/per-tile photo tiles use dirty tile tracking; team clustering is on-demand only (manual command or nightly rebuild). API responses use ETag caching + GeoJSON format.

---

## Database migrations

Use `php artisan migrate:status` to check which migrations are installed on the target database.

| Migration | Adds |
|-----------|------|
| `2025_06_28_create_clustering_infrastructure` | `tile_key` on photos, `tile_key`/`cell_x`/`cell_y`/`location`/`grid_size` on clusters, `dirty_tiles` table, `uk_cluster` unique key |
| `2025_07_06_add_clustering_performance_optimisations` | Generated `cell_x`/`cell_y` columns on photos (0.05 grid), `idx_photos_fast_cluster` covering index |
| `2025_07_11_update_clustering_grid_size` | Re-creates generated columns with 0.01 grid (replaces 0.05) |
| `2025_10_04_make_clusters_location_generated` | Converts `location` to a generated POINT column from lat/lon |
| `2026_02_25_add_team_id_to_clusters` | Adds `team_id` (NOT NULL DEFAULT 0) to clusters PK, `idx_team_zoom` index |
| `2026_02_25_drop_team_clusters_table` | Drops legacy `team_clusters` table |
| `2026_02_25_create_dirty_teams_table` | `dirty_teams` table (later dropped — see below) |
| `2026_03_14_drop_stale_team_columns_and_dirty_teams_table` | Drops the `dirty_teams` table and stale team counters (team reclustering is now on-demand only) |
| `2026_12_21_000003_index_public_map_coordinates` | Covers all-time and annual cell repairs with `(is_public, deleted_at, lon, lat, datetime)` |
| `2026_12_21_000004_preserve_map_identity_on_team_removal` | Preserves contributor anonymity on photos detached from safeguarded teams |
| `2026_12_21_000005_add_datetime_to_public_map_coordinates_index` | Upgrades an existing four-column coordinate index or creates the missing index. Skips the five-column definition. |

### Release order

1. **Run migrations before activating the new web or worker code.** Apply both the public coordinate index and `photos.map_identity_hidden`. Schedule the schema change outside the nightly rebuild. Check `php artisan migrate:status` and `php artisan clustering:check-migration`.
2. Run `php artisan clustering:update --explain` to inspect batch and single-tile plans. Check that supported mobile clients handle null point summaries and pickup status.
3. Populate tile keys with `php artisan clustering:update --populate`, rebuild with `php artisan clustering:update --all`, then run `php artisan clustering:update --stats`. Check for zero missing public tile keys and matching zoom-16 totals.
4. Follow [Backfill and rollout](#backfill-and-rollout) and [All time checks and recovery](#all-time-checks-and-recovery) to verify both sets of clusters before the new scheduler starts.
5. Switch traffic to the new release and restart queue workers so they use the same event rules.

### Check the public coordinate index

The original `2026_12_21_000003` migration created a four-column index. Laravel records completed migrations by name, so updating that file only affects new installs. The follow-up migration `2026_12_21_000005` adds `datetime` so MySQL can check the capture year from the index when repairing global map cells.

Check the migration history and index on the target database before deploying.

```sql
SELECT migration, batch
FROM migrations
WHERE migration IN (
    '2026_12_21_000003_index_public_map_coordinates',
    '2026_12_21_000005_add_datetime_to_public_map_coordinates_index'
);

SHOW INDEX FROM photos WHERE Key_name = 'photos_public_coordinates_idx';
```

Read `Column_name` in `Seq_in_index` order. If `000003` has run and `000005` is pending, expect the following behaviour.

| Existing columns | What `000005` does |
| --- | --- |
| `is_public, deleted_at, lon, lat` | Rebuilds the index with `datetime` last |
| `is_public, deleted_at, lon, lat, datetime` | Leaves the index unchanged |
| Index missing | Creates the five-column index |
| Other column order or set | Stops for manual inspection |

Schedule the build during low traffic. Review all pending migrations before deploying. Afterwards, confirm that the clustering check lists the five columns in order. If `000005` already ran and the check still reports a mismatch, inspect the schema before making further changes.

```sh
php artisan migrate:status
php artisan migrate --force
php artisan clustering:check-migration
```

The migration requests `ALGORITHM=INPLACE, LOCK=NONE` on MySQL 8. Allow for metadata locks. An unsupported online operation fails instead of falling back to a blocking copy. If the migration reports an unexpected definition, inspect `SHOW INDEX FROM photos WHERE Key_name = 'photos_public_coordinates_idx'` before retrying. An index comment records whether this migration created or extended the index. Rollback uses that marker to remove a newly created index, restore the original four columns, or leave a pre-existing five-column index unchanged.

---

## Architecture

```
Photo saved/deleted
  → PhotoObserver marks affected tiles dirty if the photo was or is on the public map (public and not soft-deleted)
    → clustering:process-dirty (scheduler or manual)
      → ClusteringService::clusterTile()   — Reclusters one tile across tile zooms (8-16)

Full rebuild / team clustering (on-demand):
  → clustering:update --populate    (backfill tile_key on photos)
  → clustering:update --all         (recluster all global zooms)
  → clustering:update --all-teams   (recluster all teams with photos)
  → clustering:update --team=5      (recluster a specific team)
```

---

## Key Files

| File | Purpose |
|------|---------|
| `config/clustering.php` | Grid sizes, zoom levels, tile size, TTL, limits |
| `app/Services/Clustering/ClusteringService.php` | Core clustering logic |
| `app/Services/Clustering/WorldClusterRollup.php` | Weighted world calculation, publication and read-only comparison |
| `app/Services/Clustering/ClusterJobLock.php` | MySQL advisory lock for public rebuilds and the dirty worker |
| `app/Http/Controllers/Clusters/ClusterController.php` | API endpoint (GeoJSON + ETag) |
| `app/Http/Controllers/Teams/TeamsClusterController.php` | Team cluster API (GeoJSON + bbox) |
| `app/Observers/PhotoObserver.php` | Dirty tile marking + school privacy |
| `app/Console/Commands/Clusters/UpdateClusters.php` | `clustering:update` command |
| `app/Console/Commands/Clusters/ProcessDirtyTiles.php` | `clustering:process-dirty` command |
| `app/Console/Commands/Clusters/CheckMigrationStatus.php` | `clustering:check-migration` command |
| `app/Models/Cluster.php` | Eloquent model (composite PK, `$timestamps = false`) |
| `app/Traits/GeoJson/CreateGeoJsonPoints.php` | GeoJSON FeatureCollection builder |
| `resources/js/stores/maps/clusters/index.js` | Pinia store for cluster data |
| `resources/js/views/Maps/helpers/clustersHelper.js` | Frontend cluster rendering + interactions |
| `resources/js/views/Maps/helpers/constants.js` | `CLUSTER_ZOOM_THRESHOLD = 17` |
| `tests/Feature/Map/Clusters/ClusteringTest.php` | Core clustering tests |
| `tests/Feature/Map/Clusters/ClusteringApiTest.php` | API endpoint tests |
| `tests/Feature/Map/Clusters/ClusteringConfigurationTest.php` | Config validation tests |
| `tests/Feature/Map/Clusters/TeamClusteringTest.php` | Team clustering tests |
| `tests/Helpers/CreateTestClusterPhotosTrait.php` | Test utilities |
| `tests/Feature/Map/PublicMapCacheTest.php` | Withdrawal, direct link and cache tests |
| `tests/browser/globalMap.mjs` | Browser checks for counts, popups, paging, filters, navigation and layout |

Run `npm run build` followed by `npm run test:map-browser`. The browser test serves the build with synthetic responses on loopback. CI runs the map checks after building. Set `PUPPETEER_EXECUTABLE_PATH` to use an installed Chrome executable. Locally the test launcher can use a cached Chrome for Testing when the pinned build is absent.

### Legacy files (deleted)

| File | Status |
|------|--------|
| `app/Console/Commands/Clusters/GenerateClusters.php` | **Deleted** — Old Node.js supercluster approach |
| `app/Console/Commands/Clusters/GenerateTeamClusters.php` | **Deleted** — Old Node.js team clustering |

---

## Invariants

1. **Global clustering counts every photo on the public map.** Global queries use `ClusteringService::ON_PUBLIC_MAP_SQL` (`is_public = 1 AND deleted_at IS NULL`) at any verification level, so a new public upload contributes at the next rebuild of its cell. Team queries use `WHERE verified >= 1` (tagged+, so school students see their uploads on the team map before teacher approval).
2. **PhotoObserver marks affected tiles dirty when a photo joins, leaves or moves on the public map.** Creating, deleting or moving a public photo, and changing `is_public`, mark the affected tiles. Verification changes mark nothing, because verification does not change the counts. Team clusters are rebuilt separately with `clustering:update --team` or `--all-teams`.
3. **`ClusteringService` uses raw SQL, not Eloquent.** All clustering queries use `DB::statement()` with `INSERT...SELECT` for performance. The Cluster model exists but is not used by the clustering pipeline.
4. **Team clusters are in the same table as global clusters.** The `clusters` table has `team_id` (0 = global, N = team-specific). All existing global queries filter by `WHERE team_id = 0`. The old `team_clusters` table has been dropped.

---

## Database Schema

### Photos table extensions

```sql
tile_key    UNSIGNED INT    -- Which 0.25° tile the photo belongs to
cell_x      INT UNSIGNED    -- Generated: FLOOR((lon + 180) / 0.01) STORED
cell_y      INT UNSIGNED    -- Generated: FLOOR((lat + 90) / 0.01) STORED
```

Indexes: `idx_photos_fast_cluster(verified, tile_key, cell_x, cell_y, lat, lon)`, `idx_photos_tile_key(tile_key)`

### Clusters table (after migration)

```sql
-- Primary key (composite)
PRIMARY KEY (team_id, tile_key, zoom, year, cell_x, cell_y)

team_id       UNSIGNED INT      -- 0 = global clusters, N = team-specific
tile_key      UNSIGNED INT      -- 4294967295 = global sentinel, otherwise per-tile
zoom          INT               -- 0-16
year          SMALLINT UNSIGNED -- 0 = all-time
cell_x        INT               -- Grid cell X
cell_y        INT               -- Grid cell Y
lat           DOUBLE            -- Centroid latitude
lon           DOUBLE            -- Centroid longitude
location      POINT             -- Generated: ST_SRID(POINT(lon, lat), 4326) STORED
point_count   BIGINT UNSIGNED   -- Photos in this cluster
grid_size     DECIMAL(6,3)      -- Grid size used
```

Indexes: `idx_clusters_spatial` (SPATIAL on `location`), `idx_zoom_tile(zoom, tile_key)`, `idx_team_zoom(team_id, zoom)`

### Dirty tiles table

```sql
tile_key      UNSIGNED INT PRIMARY KEY
changed_at    TIMESTAMP          -- Next eligible processing time
attempts      UNSIGNED TINYINT   -- Retry counter, capped at 255
```

> Team clustering has no dirty-tracking table. The legacy `dirty_teams` table was dropped (team reclustering is now on-demand only via `clustering:update --team` / `--all-teams`).

---

## Tile Key Computation

Formula with 0.25° tile size (1440 x 720 grid):

```
latIndex = FLOOR((lat + 90) / 0.25)
lonIndex = FLOOR((lon + 180) / 0.25)
tileKey = latIndex * 1440 + lonIndex
```

- One tile ~28km x 28km at equator (smaller at higher latitudes)
- Deterministic and coordinate-reversible
- Invalid coordinates return `null` (excluded from clustering)
- Boundary values clamped: `min(lat, 89.999999)`, `min(lon, 179.999999)`

---

## Zoom Level Strategy

### Grid sizes per zoom

| Zoom | Grid (deg) | ~Cell Size | Strategy | Factor |
|------|-----------|------------|----------|--------|
| 0 | 30.0 | 3,330 km | Global | — |
| 2 | 15.0 | 1,665 km | Global | — |
| 4 | 5.0 | 555 km | Global | — |
| 6 | 2.0 | 222 km | Global | — |
| 8 | 0.8 | 89 km | Per-tile | 80 |
| 10 | 0.4 | 44 km | Per-tile | 40 |
| 12 | 0.08 | 8.9 km | Per-tile | 8 |
| 14 | 0.02 | 2.2 km | Per-tile | 2 |
| 16 | 0.01 | 1.1 km | Per-tile | 1 |

Cell sizes are approximate at the equator. At higher latitudes, east-west distances shrink proportionally. The `Strategy` and `Factor` columns above are the authoritative grid/zoom mapping; the service methods below implement each tier.

### Global clustering (zoom 0-6)

`ClusteringService::clusterGlobal(int $zoom)` deletes existing clusters for the zoom, queries all photos on the public map (`ON_PUBLIC_MAP_SQL`), groups by `FLOOR((lon+180)/gridSize)` / `FLOOR((lat+90)/gridSize)`, and inserts with `tile_key = 4294967295` (global sentinel).

### Per-tile clustering (zoom 8-16)

`ClusteringService::clusterAllTilesForZoom(int $zoom)` deletes existing tile clusters for the zoom (excluding the global sentinel), then runs a single `GROUP BY tile_key, cluster_x, cluster_y` query over the generated `cell_x`/`cell_y` columns using factor division (`FLOOR(cell_x / factor)`), where the per-zoom `Factor` comes from the table above.

### Single-tile clustering

`ClusteringService::clusterTile(int $tileKey)`:
- Reclusters one tile across all tile zooms (8-16)
- Used by dirty tile processor for incremental updates
- Skips if `tileKey` equals global sentinel

### Team clustering

`ClusteringService::clusterTeam(int $teamId)`:
1. Delete all existing clusters for this team (`WHERE team_id = $teamId`)
2. For global zooms (0-6): compute cells from lat/lon, filter photos by `team_id` and `verified >= 1`
3. For tile zooms (8-16): use generated cell columns with factor division, same team/verified filter
4. All inserted rows get `team_id = $teamId`

Key differences from global clustering:
- Uses `verified >= 1` (includes tagged-but-unapproved photos, important for school teams)
- Scoped to one team's photos
- Covers all zoom levels (0-16) in one call — team datasets are small enough for this
- Team photo counts are small, so no index tuning is needed

### Hierarchical clustering (experimental, unused)

`ClusteringService::clusterHierarchical(int $fromZoom, int $toZoom)`:
- Generates zoom N+1 clusters from zoom N clusters (faster for deep zooms)
- Not called by any command. Kept for future experimentation.

---

## Dirty Tile System (Incremental Updates)

### PhotoObserver triggers

| Event | Condition | Action |
|-------|-----------|--------|
| `saving` | Any photo with coordinates, when coordinates changed or `tile_key` is null | Compute and set `tile_key` |
| `created` | Public photo with a tile | Mark the tile |
| `saved` | Coordinates, tile or `is_public` changed | Mark the previous tile if the photo was public and the current tile if it is public |
| `deleting` | Public photo with a tile | Mark the tile |
| `saved` / `deleted` | Photo made private, loses verification, or public photo deleted | Start a new public cache generation after commit (see Caching) |

The clustering service deduplicates tile keys before writing them. Bulk approvals and school revocations mark affected tiles directly because bulk updates bypass model observers. `ApprovePhotosAction` marks a tile only when the call publishes the photo (`is_public` set to true) or moves its tile; approving a photo that is already public marks nothing.

The observer does not mark teams dirty — team clusters are not tracked incrementally.

### Annual public clusters

The global map always offers year filtering and the annual timeline. The same worker maintains All time and every supported capture year.

Use the capture date stored in `photos.datetime`. Each year includes January 1 up to the following January 1, exclusive. Undated photos and dates outside 2017 through the current UTC year still contribute to All time. A dirty tile rebuild groups its public uploads by capture year at each regional level and replaces all its annual rows. A date correction marks the tile and repairs the old year's location immediately. Moving, deleting or withdrawing a public photo also repairs its old annual cells before cache invalidation. The worker checks each supported year against its own weighted zoom 8 rows even on an empty queue. A failed tile pauses world publication across years until repair.

#### Backfill and rollout

1. On the first deployment, populate the historical data before serving traffic. Refresh cached configuration and restart long-lived processes. Run `php artisan clustering:update --populate --all` to fill missing tile keys and refresh All time. This preserves existing annual rows.
2. Run `php artisan clustering:update --explain`. Check the annual shared read uses bounded access to `clusters_year_zoom_index`. Verify unrelated team and zoom writes, worker throughput and the privacy implications of single-photo annual cells before serving traffic.
3. Run `php artisan clustering:year --all` for the first backfill. The command checks the requested period for missing public tile keys before replacing any year. Each year's nine levels commit together under the public clustering job lock. Existing dirty markers survive. Run `php artisan clustering:process-dirty` until the queue drains.
4. Run `php artisan clustering:year --all --compare` and the existing all-time checks. The read-only annual audit compares cell keys, counts, grid sizes and centres against direct photo queries. It reports excluded dates, invalid locations and pending work. Only `clean` returns zero. Investigate `failed` and repeat `backlog` after processing queued tiles.
5. Test a shared link such as `/global?year=2021`, including zoom 17, then select **All time** to clear the filter.

#### Rollover and repair

At 00:01 UTC on January 1 the scheduler runs `php artisan clustering:year --current` under the Sentry monitor `map-year-rollover`. Configure missed and failed check-in alerts. The command includes photos already dated in the new year and leaves empty years without placeholder cells. New uploads can populate the year even if the job is missed. For recovery or historical repairs, run `php artisan clustering:year --year=2019` with the affected year, then repeat with `--compare` after the queue drains. If the job lock is busy, the command exits unsuccessfully and must be retried.

### Retry and publication

The dirty worker and full public rebuild share a database-scoped MySQL advisory lock. A busy worker skips to the next tick. The worker waits until retries are due and keeps unresolved failures beyond 24 hours. Laravel reports the original tile exception to the application log and configured production Sentry integration.

The worker takes up to 100 due rows in timestamp and tile order. It locks and rechecks each marker, then rebuilds the tile and removes the marker in one transaction. A concurrent upload can mark it again. A failure schedules a retry after one minute, increasing by five minutes per failure up to 30 minutes. The attempt counter saturates at 255. A new upload brings a failed tile forward without erasing the failure. Unresolved markers stay queued until successfully processed.

**One failed tile pauses incremental world updates for All time and every year.** Other regional tiles continue to update. The worker reports the pause, returns a failure status and retries on subsequent runs. The overnight rebuild still covers All time. Investigate sustained failures instead of deleting the markers.

### Incremental world levels

Incremental world publication requires MySQL 8.0+ and uses `SELECT … FOR SHARE` to protect the zoom 8 source during publication. Photo withdrawals continue to repair affected locations directly in their own transactions.

The worker compares the public zoom 8 cells with the stored world levels for All time and each year, even when the queue is empty. A crash after the last tile committed can therefore recover on the next run. It decodes physical tile keys using the configured width. World sizes of 30°, 15°, 5° and 2° span 120, 60, 20 and 8 physical tiles per side. Each target level is calculated independently. The centre is the sum of each source centre multiplied by its photo count, divided by the combined count.

The first comparison uses ordinary reads. On a difference the worker checks the locking plan, locks the public zoom 8 rows for shared reading and recalculates before writing. It replaces the four world levels for the affected period atomically only if a difference remains. The readout cap never limits this calculation. Withdrawal repair locks physical rows before discovering current world levels so a concurrent publication cannot restore a withdrawn singleton.

### All time checks and recovery

1. Run `php artisan clustering:update --explain` on representative data. The locking read must use bounded access to `idx_team_zoom` with `ref` or `range`. Verify concurrent writes to other zooms and teams remain unblocked. Reject broad scans.
2. Run `php artisan clustering:update --compare-world` after the queue drains and the direct rebuild completes. This read-only audit compares both the zoom 8 rollup and the published world with public photos on one snapshot. It checks missing and extra cells, exact counts, grid sizes and centre differences over 0.0000001° per axis. The JSON result and `map.world_compare` log include source coverage, key errors, north and east edge counts, queue state and timing. Only `clean` returns zero. Investigate `failed` and repeat `backlog` once the queue drains. An upload between the worker and the comparison can cause a backlog alert even when cell counts match. That night cannot certify a drained snapshot. Missing or incorrect keys and exact +90° or +180° photos require review before rollout.
3. Verify the production Sentry Cron monitor and alert routing for `map-world-compare`. The check runs before the 00:10 direct repair. The initial check-in margin and maximum runtime are ten minutes each. Confirm the scheduler timezone and tune both against measured durations. Verify a nonzero result and a missed check-in reach the release owner. Keep the nightly public and team rebuilds scheduled. Require 14 consecutive successful nightly comparisons before revisiting the public schedule.
4. To repair All time, correct any source data issues, let the current writer finish and run `php artisan clustering:update --all`. Drain pending tiles and repeat `php artisan clustering:update --compare-world`. This rebuild preserves annual rows.

---

## API Endpoints

### `GET /api/clusters` (public, no auth)

**Parameters:**
- `zoom` — Snapped to nearest configured level (rounds up)
- `bbox[]` — `[west, south, east, north]` (named keys `left/bottom/right/top`, indexed `0-3`, or comma-separated string)
- `lat`, `lon` — Center point (creates bbox from zoom if no bbox provided)

**Response:** GeoJSON FeatureCollection

```json
{
  "type": "FeatureCollection",
  "features": [{
    "type": "Feature",
    "geometry": {"type": "Point", "coordinates": [lon, lat]},
    "properties": {
      "cluster": true,
      "point_count": 42,
      "point_count_abbreviated": "42"
    }
  }]
}
```

Cluster totals count every public photo, verified or not, and can include a few photos just outside the frame because clusters sit on grid cells.

**Headers:**
- `ETag` — digest of the returned GeoJSON, including centroid positions
- `Cache-Control: public, no-cache`
- `X-Cluster-Zoom` — Actual zoom level used (after snapping)
- Returns `304 Not Modified` when client `If-None-Match` matches ETag

**Edge cases:**
- Dateline crossing: `west > east` → OR condition on longitude filter
- Inverted bbox: swaps south/north automatically
- Limit: 5,000 clusters per response (configurable)
- No bbox/lat/lon: defaults to world bounds (-180, -90, 180, 90)

### `GET /api/clusters/zoom-levels` (public, no auth)

Returns available zoom level configurations.

### `GET /api/teams/clusters/{team}` (auth required)

Team-specific clusters from the unified `clusters` table (`WHERE team_id = $team`). Same bbox-based filtering and GeoJSON format as global clusters. Parameters: `zoom`, `bbox[]`.

---

## Artisan Commands

Progress percentages measure completed work. Individual SQL queries can take different amounts of time. Annual builds report each committed year and show the current zoom in an interactive terminal. The dirty worker shows separate bars for the selected tile batch and annual world updates. Public rebuilds report progress by zoom, and team batches by team.

Both `clustering:year --all --compare` and `clustering:update --compare-world` send progress to stderr and keep stdout as one JSON document. For example, `php artisan clustering:year --all --compare > audit.json` leaves progress visible. At 100% the comparison has finished. Check the exit code and JSON status for the result.

### `clustering:update`

```bash
php artisan clustering:update --populate    # Backfill NULL tile_keys (50k chunks)
php artisan clustering:update --all         # Full recluster all global zoom levels
php artisan clustering:update --team=5      # Cluster a specific team
php artisan clustering:update --all-teams   # Cluster all teams with photos
php artisan clustering:update --stats       # Show statistics + integrity check
php artisan clustering:update --explain     # Show query execution plans
php artisan clustering:update --compare-world # Read-only comparison before repair
```

`--populate` calls `backfillPhotoTileKeys()` until there are no more eligible rows. The bar shows the count and percentage of missing keys processed.

`--all` runs global zooms (0-6) then per-tile zooms (8-16). Outputs cluster count, time, and memory per zoom. Shows performance summary with throughput. Refreshes public cluster caches after completion.

`--team=N` calls `clusterTeam(N)` — reclusters all zoom levels for that team.

`--all-teams` iterates all teams that have at least one photo (`whereExists` on `photos`) and calls `clusterTeam()` for each. **Also flushes cluster cache after completion.**

`--stats` calls `getStats()` and runs an integrity check: compares `photos_on_map` (every public, non-deleted photo) against the zoom-16 global cluster `point_count` sum (`team_id = 0`). Reports `public_missing_tiles` separately and warns on a mismatch. A missing tile key prevents the success message. `getStats()` keeps `photos_verified` as a separate figure.

`--explain` prints the plans for the batch aggregation and a single existing public tile at the highest configured tile zoom. It exits without writing, even when passed with rebuild flags.

### `clustering:process-dirty`

```bash
php artisan clustering:process-dirty --limit=100
```

Intended for scheduler/cron. Processes dirty tiles (oldest first, `--limit` default 100). Reports processed/failed counts. Failed entries retry with backoff. Teams are not processed here — they are reclustered on-demand.

### `clustering:check-migration`

Checks required columns and ordered indexes on `photos`, `clusters` and `dirty_tiles`, including the five-column coordinate index, composite cluster primary key, `idx_team_zoom` and `clusters_year_zoom_index`. Missing tables, missing columns, missing or misordered indexes and null cluster tile keys return a nonzero exit code.

Missing photo tile keys are a backfill warning. Run `php artisan clustering:update --populate` before rebuilding. The command also reports legacy columns, queue size and markers with failed attempts. Use the comparison commands to verify cluster data after the queue drains.

### Scheduler

`Kernel.php` runs:
- `clustering:process-dirty` — every 5 minutes (incremental)
- `clustering:update --compare-world` — nightly at 00:10 after dirty processing and before repair
- `clustering:update --all --all-teams` — nightly at 00:10 (full rebuild)

### Legacy commands (deleted)

The old Node.js supercluster commands (`clusters:generate-all`, `clusters:generate-team-clusters`) have been deleted. See `ArtisanCommands.md` for the full command list.

---

## Caching

Every public map response key carries a cache generation from `App\Services\Points\PublicMapCache::version()`:

| Key | Contents |
|-----|----------|
| `pts:v2:g{version}:…` | `/api/points` (two minutes) |
| `pts:stats:v1:g{version}:…` | `/api/points/stats` |
| `clusters:v5:g{version}:geojson:…` | Encoded public GeoJSON and ETag, plus cell rows when the summary is enabled |
| `map:summary:v2:g{version}:…` | Cluster membership indexes and point totals |

On a cold cache, `PublicMapCache::version()` uses `Cache::add()` with a positive expiry of 30 days so Redis can initialize the generation atomically without a blocking lock. A new generation on expiry simply starts a fresh set of cache keys.

`PublicMapCache::invalidate()` stores a fresh UUID after the database commit, so earlier cached responses are never read again. It runs when a photo is made private, is deleted, or loses verification (`PhotoObserver`), and on teacher revoke (`TeamPhotosController::revoke`). Point caches retain their normal expiry on uploads and approvals. A direct photo link revalidates the points and stats for the current box.

Visibility changes, teacher revocations and deletes update the source photo and its clusters in one transaction. Each global zoom rebuild and each tile rebuild replaces its rows atomically. The incremental worker locks the dirty marker until the replacement and acknowledgement commit together. Cache invalidation follows committed writes, including an independent model save whose subsequent refresh throws.

For a withdrawal, deletion or move, `refreshWithdrawnLocations()` recalculates the affected global cells and public tile clusters from the remaining public photos. Teacher revocation batches the affected locations. The `photos_public_coordinates_idx` index covers the bounded global cell query. A verification downgrade on a still-public photo changes visible details and leaves the count intact. Clients revalidate cluster responses using an ETag for the returned GeoJSON. A map that is already open retains its existing layers until it requests new data.

A cluster revision is appended to the privacy generation for public GeoJSON and cluster summary indexes. A successful public rebuild, committed regional work or changed world data rotates this revision globally. A regional change can leave its parent unchanged. Point and drawer cache keys are unaffected. Old entries expire normally, including after an interrupted cache update.

### How fresh is the map

| Where | A new public upload appears |
|-------|-----------------------------|
| Uploader's own map link | On opening the link at point zoom, with a fresh box query and an individual lookup for an off-page photo |
| A fresh `/api/points` request | At once, or when the two-minute cache expires |
| A map that is already open | On the next fetch. Pans at a loaded world level reuse the current data. |
| Clusters at zoom 8-16 | After the worker processes the tile and the response cache refreshes |
| All time and individual years at zoom 0–6 | After the worker processes the tile and publishes the world cells for that period |

---

## Frontend Integration

### Pinia store (`resources/js/stores/maps/clusters/index.js`)

- `GET_CLUSTERS({ zoom, year, bbox, signal })` — Fetches from `/api/clusters`, supports abort signals
- `CLEAR_CLUSTERS()` — Resets state
- `worldLevel` and `worldYear` identify the complete world layer available for local panning.

### Cluster/points threshold

Frontend switches from clusters to individual points at zoom >= 17 (`CLUSTER_ZOOM_THRESHOLD` in `constants.js`).

### World-level loading and the readout

- At zoom 2-6 (`WORLD_LEVEL_MAX_ZOOM = 6`) the map requests the whole world for the matching cluster level (no bbox) and reuses it while the level and selected year are unchanged. Above zoom 6 every settled move requests the visible box.
- `clusterLevelForZoom(zoom)` returns the smallest cluster level at or above the rounded zoom.
- `countInView(features, bounds)` counts the clusters whose centre is inside the map bounds and sums their `point_count`.
- `describeView(...)` and `readoutLines(...)` build the count at the bottom left on desktop and above the mobile drawer. Below zoom 17 it shows clusters and data points from `countInView`. At zoom 17+ it shows the uncapped `total_matching` from `/api/points`, the page range and any display cap. Tag filters change the label to “verified data points”.
- Each data point represents one public geotagged upload. Pending points are amber. Their popups show the date, any permitted contributor details and a verification note. They skip the signed image request.

### Map overview

`MapOverview.vue` combines the readout, year picker and point pagination in one card. The year controls sit at the top. The counts immediately below toggle the available details. The card expands upwards, with brands, people and teams in the current view above the worldwide timeline when the summary is enabled. The Year button opens a grid of full years, newest first. Arrow keys move between years and Enter selects one. Escape closes the grid first, then the details. The card remembers its expanded state separately for views with and without the summary. Closing it cancels a pending timeline request.

`GlobalMap.vue` keeps the capture year in the URL while panning and zooming. The **Year** menu and **All time** button stay visible with the overview collapsed. From All time, Previous opens the latest year and Next opens the earliest. The arrows then step through individual years. All time clears any selected year or date range. Changing the year clears the previous layer, photo, date range and page while preserving other filters. A drawer date range clears the year. On shared links the year takes precedence. `MapYears.vue` loads worldwide annual totals once per expansion and reuses them when a year changes. The readout still counts the current view.

### Map summary

The summary is enabled by default. Setting `MAP_SUMMARY_ENABLED=false` disables the route and hides the summary counts. The worldwide capture-year timeline remains available.

The collapsed readout shows distinct brands alongside clusters and data points. `useMapSummary.js` requests `/api/map/summary` after a non-empty view settles, cancels stale requests and reuses the result across page changes and when opening `MapSummary.vue`. Clusters and data points display independently if the summary is slow or fails.

- At zoom 2–16, `ClusteringService::visibleCells()` selects whole cells by centre. It handles clamped bounds, dateline crossings and deterministic ordering for the global map, team map and summary. `PublicClusters::snapshot()` caches the encoded public response and ETag. With the summary enabled, it also stores the selected cells alongside that response for `summaryCells()`. Team requests bypass this cache. At zoom 2–6 the summary filters the capped world result in memory to match the browser. At zoom 7–16 it applies the viewport before the cap. A contributor in several selected cells counts once.
- At zoom 17+, `PointsController::matchingPhotos()` applies the same filters as the points layer before pagination and the display cap.
- People and teams count distinct contributors and teams on public uploads. Brands count distinct brand IDs on verified public uploads. Country labels are unreliable and excluded. The drawer separately reports quantities for its top 30 brands and contributors to verified photos.
- `ClusteringService::summaryGrid()` shares one-degree cells across whole-degree global levels. Fractional levels use their actual grid size. Higher levels restrict work to selected tiles. The SQL expressions also feed cluster rebuilds.
- `PublicMapCache::summary()` caches the index or point totals for 120 seconds. Concurrent requests for the same key share one build under a lock. A waiter times out after six seconds with HTTP 503. A direct photo link revalidates the point summary. The shared cluster indexes refresh on expiry or generation change and ignore client refresh headers. Username filters bypass caching.
- The summary reads current photos while the bubbles follow the cluster schedule. The readout retains the sum of visible bubbles when the totals differ.

### Map initialization (`mapLifecycleHelper.js`)

The clusters GeoJSON layer is ALWAYS added to the Leaflet map instance during initialization, even if the initial data fetch returns 0 features. This ensures that subsequent cluster loads (after panning/zooming) render correctly. Data is added to the layer only when features exist, but `mapInstance.addLayer(clusters)` is unconditional.

### Points pagination (`pointsHelper.js` + `points/requests.js`)

Points store `GET_POINTS()` passes `page`, `year`, `fromDate`, `toDate`, `username` and abort `signal` to the backend `/api/points` endpoint. The API returns pagination at root level (`page`, `last_page`, `total`, `has_more_pages`) — note the key is `page` not `current_page`. `pointsHelper.getPaginationData()` normalizes this to `current_page` for Vue. It reads positions from `meta.from_item` and `meta.to_item`, falling back to root `from` and `to`. Page changes and filter changes use the same request cancellation and sequencing as map movement.

### `clustersHelper.js`

- `createClusterIcon(feature, latLng)` — Size-based icons (small < 100, medium 100-999, large 1000+)
- `onEachFeature(feature, layer, mapInstance)` — Click handler zooms in by 1 level
- `handleClusterView({...})` — Loads clusters via store, manages abort signals, clears old layers
- `shouldShowClusters(zoom)` — Returns true if zoom < 17
- `preloadAdjacentZoomLevels({...})` — Uses `requestIdleCallback` for smooth zoom transitions
- `handlePointsToClusterTransition()` / `handleClusterToPointsTransition()` — View mode switching

---

## Performance Optimizations

1. **Generated columns** — `cell_x` and `cell_y` pre-computed in MySQL as `STORED` generated columns with 0.01° precision. Factor-based division at query time avoids floating-point math in PHP.

2. **Indexes** — `idx_photos_fast_cluster(verified, tile_key, cell_x, cell_y, lat, lon)` and `idx_photos_tile_key(tile_key)` exist; queries carry no `USE INDEX` hint, so the optimiser chooses. The `--explain` flag on `clustering:update` shows the query plans.

3. **Single-query clustering** — Both global and per-tile clustering use one `INSERT...SELECT` per zoom level (no cursors or PHP loops over individual photos).

4. **ETag caching** — The server caches the encoded public response and its ETag for 300 seconds by default. The key includes the public cache generation, cluster revision, year, snapped level, row limit, summary flag and exact normalized bounds. Clients revalidate the GeoJSON on each request and receive `304 Not Modified` for unchanged data.

5. **Batch backfill** — Tile key population uses pure SQL (`UPDATE ... SET tile_key = ... WHERE tile_key IS NULL`), chunked at 50k rows. No PHP loop over individual photos.

---

## Configuration Reference

```php
// config/clustering.php
'tile_size'               => 0.25,        // Degrees per tile (1440x720 grid)
'base_grid_deg'           => 90.0,        // Fallback grid for unconfigured zooms
'global_tile_key'         => 4294967295,  // UINT max = global sentinel
'smallest_grid'           => 0.01,        // Precision of generated cell columns
'min_cluster_size'        => 1,           // Min photos per cluster
'cache_ttl'               => 300,         // API cache seconds
'update_chunk_size'       => 50000,       // Tile key backfill batch size
'max_clusters_per_request'=> 5000,        // API response limit
'use_spatial_index'       => true,        // Enable spatial index for queries
```

---

## Common Mistakes

- **Filtering global clusters by verification.** Global clusters count every public, non-deleted photo. Use `ClusteringService::ON_PUBLIC_MAP_SQL` in raw SQL and keep `deleted_at IS NULL` in every raw query that feeds the public map.
- **Comparing verification to a literal.** Use `$photo->verified->isPublicReady()` (level 2 and above, including BBOX_APPLIED, BBOX_VERIFIED, AI_READY) wherever image, tags or summary are revealed.
- **Running `clustering:update --all` without `--populate` first.** Photos without `tile_key` are excluded from per-tile clustering. Always populate first.
- **Assuming `Cluster` model is used by the pipeline.** `ClusteringService` uses raw SQL. The model exists but has `$timestamps = false` and a composite key — Eloquent save/find operations are not compatible with the legacy `id` PK until migration completes.
- **Forgetting `team_id = 0` in global queries.** All global cluster queries must include `WHERE team_id = 0` to exclude team-specific clusters. This is already done in `ClusterController` and `ClusteringService`.
- **Refreshing cache after regeneration.** Use the public rebuild command to refresh the appropriate cache generation. When invoking services directly, invalidate after commit.
- **Cache key prefix format.** Laravel's Redis cache uses `config('cache.prefix')` with NO separator colon before the key. Actual keys look like `openlittermap_cacheclusters:v5:g{version}:geojson:2:...` (not `openlittermap_cache:clusters:v5:...`).

---

## Related Docs

| Document | Covers |
|----------|--------|
| **Upload.md** | Photo upload pipeline, PhotoObserver school privacy |
| **Metrics.md** | MetricsService (separate concern — clustering is independent of metrics) |
