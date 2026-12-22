# OpenLitterMap v5 — Clustering System

## Overview

Hierarchical grid-based clustering for map visualization. Photos are grouped into clusters at 9 zoom levels (0, 2, 4, 6, 8, 10, 12, 14, 16) using a two-tier strategy:

- **Global (zoom 0-6):** Single query across all photos on the public map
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
| `2026_12_21_000003_index_public_map_coordinates` | Covers public cell lookups with `(is_public, deleted_at, lon, lat)` |
| `2026_12_21_000004_preserve_map_identity_on_team_removal` | Preserves contributor anonymity on photos detached from safeguarded teams |

### Release order

1. **Run migrations before activating the new web or worker code.** Apply both the public coordinate index and `photos.map_identity_hidden`. Schedule the schema change outside the nightly rebuild. Check `php artisan migrate:status` and `php artisan clustering:check-migration`.
2. Run `php artisan clustering:update --explain` to inspect batch and single-tile plans. Check that supported mobile clients handle null point summaries and pickup status.
3. Populate tile keys with `php artisan clustering:update --populate`, rebuild with `php artisan clustering:update --all`, then run `php artisan clustering:update --stats`. Check for zero missing public tile keys and matching zoom-16 totals.
4. Switch traffic to the new release and restart queue workers so they use the same event rules.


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
changed_at    TIMESTAMP          -- When marked dirty
attempts      UNSIGNED TINYINT   -- Retry counter (backoff after 3)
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

### Dirty storage with backoff

`dirty_tiles` uses this upsert pattern:

```sql
INSERT INTO dirty_tiles (tile_key, changed_at, attempts)
VALUES (?, NOW(), 0)
ON DUPLICATE KEY UPDATE
    changed_at = IF(attempts < 3, VALUES(changed_at), changed_at + INTERVAL 5 MINUTE),
    attempts = attempts + 1
```

### Processing flow (`clustering:process-dirty`)

1. **Tiles:** Fetches dirty tiles ordered by `changed_at`, limited by `--limit` (default 100). Calls `clusterTile()` for each.
2. On success: deletes from `dirty_tiles`
3. On failure: logs error, re-marks with backoff
4. After processing: auto-cleanup of entries with `attempts >= 3` older than TTL (24 hours)
5. Returns exit code 1 if any tiles failed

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

### `clustering:update`

```bash
php artisan clustering:update --populate    # Backfill NULL tile_keys (50k chunks)
php artisan clustering:update --all         # Full recluster all global zoom levels
php artisan clustering:update --team=5      # Cluster a specific team
php artisan clustering:update --all-teams   # Cluster all teams with photos
php artisan clustering:update --stats       # Show statistics + integrity check
php artisan clustering:update --explain     # Show query execution plans
```

`--populate` loops `backfillPhotoTileKeys()` until no photos remain with NULL `tile_key`. Progress bar shows count.

`--all` runs global zooms (0-6) then per-tile zooms (8-16). Outputs cluster count, time, and memory per zoom. Shows performance summary with throughput. **Automatically flushes stale `clusters:v5:*` cache keys from Redis after completion.**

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

Validates migration state: checks for required columns/indexes on photos and clusters tables, warns about NULL tile_keys, detects legacy columns, verifies primary key structure, checks dirty_tiles table existence and backlog.

### Scheduler

`Kernel.php` runs:
- `clustering:process-dirty` — every 5 minutes (incremental)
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
| `clusters:v5:g{version}:geojson:…` | Encoded public GeoJSON and ETag, plus cell rows when the experiment is enabled |
| `map:summary:v2:g{version}:…` | Local cluster membership indexes and point totals |

On a cold cache, `PublicMapCache::version()` uses `Cache::add()` with a positive expiry of 30 days so Redis can initialize the generation atomically without a blocking lock. A new generation on expiry simply starts a fresh set of cache keys.

`PublicMapCache::invalidate()` stores a fresh UUID after the database commit, so earlier cached responses are never read again. It runs when a photo is made private, is deleted, or loses verification (`PhotoObserver`), and on teacher revoke (`TeamPhotosController::revoke`). Uploads and approvals keep normal cache expiry. A direct photo link revalidates the points and stats for the current box.

Visibility changes, teacher revocations and deletes update the source photo and its clusters in one transaction. Each global zoom rebuild and each tile rebuild replaces its rows atomically. The incremental worker locks the dirty marker until the replacement and acknowledgement commit together. Cache invalidation follows committed writes, including an independent model save whose subsequent refresh throws.

For a withdrawal, deletion or move, `refreshWithdrawnLocations()` recalculates the affected global cells and public tile clusters from the remaining public photos. Teacher revocation batches the affected locations. The `photos_public_coordinates_idx` index covers the bounded global cell query. A verification downgrade on a still-public photo changes visible details and leaves the count intact. Clients revalidate cluster responses using an ETag for the returned GeoJSON. A map that is already open retains its existing layers until it requests new data. `clustering:update --all` also flushes `clusters:v5:*`.

### How fresh is the map

| Where | A new public upload appears |
|-------|-----------------------------|
| Uploader's own map link | On opening the link at point zoom, with a fresh box query and an individual lookup for an off-page photo |
| A fresh `/api/points` request | At once, or when the two-minute cache expires |
| A map that is already open | On its next move or reload |
| Clusters at zoom 8-16 | Typically within ten minutes (`clustering:process-dirty` runs every five minutes) |
| Clusters at zoom 0-6 | At the nightly rebuild |

---

## Frontend Integration

### Pinia store (`resources/js/stores/maps/clusters/index.js`)

- `GET_CLUSTERS({ zoom, year, bbox, signal })` — Fetches from `/api/clusters`, supports abort signals
- `CLEAR_CLUSTERS()` — Resets state
- `hasClustersForBounds(bounds, zoom)` — Checks cache validity (0.001° tolerance)
- `worldLevel` — The cluster level (0-6) whose whole-world data is loaded, or null

### Cluster/points threshold

Frontend switches from clusters to individual points at zoom >= 17 (`CLUSTER_ZOOM_THRESHOLD` in `constants.js`).

### World-level loading and the readout

- At zoom 2-6 (`WORLD_LEVEL_MAX_ZOOM = 6`) the map requests the whole world for the matching cluster level (no bbox) and reuses it while the level is unchanged. Above zoom 6 every settled move requests the visible box.
- `clusterLevelForZoom(zoom)` returns the smallest cluster level at or above the rounded zoom.
- `countInView(features, bounds)` counts the clusters whose centre is inside the map bounds and sums their `point_count`.
- `describeView(...)` and `readoutLines(...)` build the count at the bottom left on desktop and at the top on mobile. Below zoom 17 it shows clusters and data points from `countInView`. At zoom 17+ it shows the uncapped `total_matching` from `/api/points`, the page range and any display cap. Tag filters change the label to “verified data points”.
- Each data point represents one public geotagged upload. Pending points are amber. Their popups show the date, any permitted contributor details and a verification note. They skip the signed image request.

### Expandable summary (local experiment)

In the local web app, `MapSummary.vue` opens upwards from the bottom left, above the mobile drawer. It remembers the open state. A collapsed panel makes no summary requests. An open panel requests `/api/map/summary` after the view settles, cancels stale requests and reuses the result across page changes. The standard readout works independently of this request.

- At zoom 2–16, `ClusteringService::visibleCells()` selects whole cells by centre. It handles clamped bounds, dateline crossings and deterministic ordering for the global map, team map and summary. `PublicClusters::snapshot()` caches the encoded public response and ETag. With the experiment enabled, it also stores the selected cells alongside that response for `summaryCells()`. Team requests bypass this cache. At zoom 2–6 the summary filters the capped world result in memory to match the browser. At zoom 7–16 it applies the viewport before the cap. A contributor in several selected cells counts once.
- At zoom 17+, `PointsController::matchingPhotos()` applies the same filters as the points layer before pagination and the display cap.
- People and teams count distinct contributors and teams on public uploads. Brands count distinct brand IDs on verified public uploads. Country labels are unreliable and excluded. The drawer separately reports quantities for its top 30 brands and contributors to verified photos.
- `ClusteringService::summaryGrid()` shares one-degree cells across whole-degree global levels. Fractional levels use their actual grid size. Higher levels restrict work to selected tiles. The SQL expressions also feed cluster rebuilds.
- `PublicMapCache::summary()` caches the index or point totals for 120 seconds. Concurrent requests for the same key share one build under a lock. A waiter times out after six seconds with HTTP 503. A direct photo link revalidates the point summary. The shared cluster indexes refresh on expiry or generation change and ignore client refresh headers. Username filters bypass caching.
- The panel compares the JSON field `photos` with the displayed data point count and warns when the numbers differ. The summary reads current photos while the bubbles follow the cluster schedule. Matching counts cannot detect a change of contributor or a tag edit that leaves the number of photos unchanged.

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

4. **ETag caching** — The server caches the encoded public response and its ETag for 300 seconds by default. The key includes the public cache generation, snapped level, row limit, summary flag and exact normalized bounds. Clients revalidate the GeoJSON on each request and receive `304 Not Modified` for unchanged data.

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
'dirty_tile_ttl'          => 24,          // Hours before stuck tiles auto-cleaned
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
- **Not flushing cluster cache after regeneration.** `clustering:update --all` and `--all-teams` automatically flush `clusters:v5:*` cache keys. If running `ClusteringService` methods directly (e.g., from tinker), manually flush via `Redis::connection('cache')->keys($prefix . 'clusters:v5:*')` and `->del()`, or call `PublicMapCache::invalidate()`.
- **Cache key prefix format.** Laravel's Redis cache uses `config('cache.prefix')` with NO separator colon before the key. Actual keys look like `openlittermap_cacheclusters:v5:g{version}:geojson:2:...` (not `openlittermap_cache:clusters:v5:...`).

---

## Related Docs

| Document | Covers |
|----------|--------|
| **Upload.md** | Photo upload pipeline, PhotoObserver school privacy |
| **Metrics.md** | MetricsService (separate concern — clustering is independent of metrics) |
