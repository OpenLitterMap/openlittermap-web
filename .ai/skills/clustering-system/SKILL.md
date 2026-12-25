---
name: clustering-system
description: ClusteringService, tile keys, dirty tiles/teams, clustering commands, ClusterController GeoJSON API, PhotoObserver dirty marking, and map cluster rendering.
---

# Clustering System

Hierarchical grid-based clustering for map visualization. Photos are grouped into clusters at 9 zoom levels (0, 2, 4, 6, 8, 10, 12, 14, 16) using a two-tier strategy:

- **Global (zoom 0-6):** Direct rebuild from public photos or incremental rollup from weighted zoom 8 cells
- **Per-tile (zoom 8-16):** Uses pre-computed tile keys and generated columns for performance

Team clustering is unified into the same `clusters` table via `team_id` column (0 = global, N = team-specific).

## Key Files

- `app/Services/Points/Builders/QueryBuilder.php` — Share `applyBounds()` across points, statistics and point summaries. Use inclusive latitude and longitude ranges with the exact request bounds. Preserve the same precision in cache keys and frontend request deduplication.
- `app/Http/Controllers/Points/PointsController.php` — Scope the approval check to `CustomTagNew` with `whereHasMorph` when filtering mixed extra tags.
- `config/clustering.php` — Grid sizes, zoom levels, tile size, TTL, limits
- `app/Services/Clustering/ClusteringService.php` — Core clustering logic (raw SQL, not Eloquent)
- `app/Http/Controllers/Clusters/ClusterController.php` — Public API endpoint (GeoJSON + ETag)
- `app/Http/Controllers/Teams/TeamsClusterController.php` — Team cluster API (GeoJSON + bbox). `points()` selects `summary` (not `result_string`).
- `app/Observers/PhotoObserver.php` — Dirty tile/team marking + school privacy
- `app/Console/Commands/Clusters/UpdateClusters.php` — `clustering:update` (full rebuild)
- `app/Console/Commands/Clusters/ProcessDirtyTiles.php` — `clustering:process-dirty` (incremental)
- `app/Console/Commands/Clusters/CheckMigrationStatus.php` — `clustering:check-migration` checks ordered indexes and keys. Schema errors return nonzero. Backfill and queue status are reported separately.
- `app/Models/Cluster.php` — Eloquent model (composite PK, `$timestamps = false`)
- `resources/js/stores/maps/clusters/index.js` — Pinia store for cluster data
- `resources/js/stores/maps/points/requests.js` — Points store: `GET_POINTS()` with page, year, date, username, signal params
- `resources/js/views/Maps/helpers/clustersHelper.js` — Frontend cluster rendering + interactions
- `resources/js/views/Maps/helpers/mapLifecycleHelper.js` — Map init (always adds cluster layer), cleanup, health checks
- `resources/js/views/Maps/helpers/pointsHelper.js` — Points view, pagination, stats, abort signals
- `tests/Feature/Map/Clusters/ClusteringTest.php` — Core clustering tests
- `tests/Feature/Map/Clusters/ClusteringApiTest.php` — API endpoint tests
- `tests/Feature/Map/Clusters/TeamClusteringTest.php` — Team clustering tests

## Artisan Commands

```bash
# Full rebuild
clustering:update --populate       # Backfill NULL tile_keys (50k chunks)
clustering:update --all            # Recluster all global + tile zoom levels
clustering:update --team=5         # Cluster a specific team
clustering:update --all-teams      # Cluster all teams with photos
clustering:update --stats          # Show statistics + integrity check
clustering:update --explain        # Show batch and single-tile plans and exit without writing

# Interactive menu (no flags)
clustering:update                  # Shows choice() menu: all, populate, both, team, all-teams, stats

# Incremental (scheduled every 5 minutes)
clustering:process-dirty           # Process dirty tiles
clustering:process-dirty --limit=100

# Diagnostic
clustering:check-migration         # Verify columns, indexes, PK, data integrity
```

**Scheduler** (`Kernel.php`): `clustering:process-dirty` runs every 5 minutes. `clustering:update --all --all-teams` runs nightly at 00:10.

## Public capture years

Scope public reads and writes to both `team_id = 0` and the selected `year`. Year 0 covers all dates. Team rows stay in year 0. `MapYear` filters `photos.datetime` from January 1 inclusive to the next January 1 exclusive, from 2017 through the current UTC year. Keep undated and out-of-range photos in all-time totals.

- Annual maintenance and public year filtering are always active. Run `clustering:update --populate --all` before the first annual backfill. See `readme/docs/Clustering.md` for locking checks.
- `clustering:year --all` rebuilds all supported years. Drain dirty tiles and require a clean `clustering:year --all --compare` before serving traffic. Repair one year with `--year=2021`. The scheduler runs `--current` each January 1 at 00:01 UTC.
- The worker rebuilds all years for each dirty tile, including late uploads. It checks All time and every annual world level every five minutes, even with an empty queue. Keep the nightly `--compare-world` check before the direct rebuild. Repair old cells immediately on withdrawals, moves and capture year changes.
- Cell repairs use `photos_public_coordinates_idx (is_public, deleted_at, lon, lat, datetime)`.

## Invariants

1. **Global clustering counts every photo on the public map.** `ClusteringService::ON_PUBLIC_MAP_SQL` (`is_public = 1 AND deleted_at IS NULL`), at any verification level. Keep `deleted_at IS NULL` in every raw query that feeds the public map. Team clustering uses `verified >= 1` (tagged, so school students see their uploads on the team map before teacher approval).
2. **Track public-map membership before and after each change.** `PhotoObserver` marks a tile when a public photo is created, deleted, moved or changes capture year, and the previous and current tiles when `is_public` changes; verification changes mark nothing. `ApprovePhotosAction` marks a tile only when the call publishes the photo or moves its tile. School revocations call `markTilesDirty()` directly.
2a. **Cache generation.** `PublicMapCache::version()` is embedded in `pts:v2:g{v}:`, `pts:stats:v1:g{v}:` and `clusters:v5:g{v}:` keys. `invalidate()` runs after commit when a photo is made private, deleted or loses verification, and on teacher revoke. Withdrawals refresh affected public cells before invalidation. Pass the affected photos or original location IDs to `invalidate()` so their location tag caches expire too. Direct photo links revalidate points and stats.
3. **ClusteringService uses raw SQL, not Eloquent.** All clustering queries use `DB::statement()` with `INSERT...SELECT`. The Cluster model exists but is not used by the pipeline.
4. **Team clusters are in the same table as global clusters.** `team_id = 0` for global, `team_id = N` for team-specific. All global queries MUST filter `WHERE team_id = 0`.
5. **`tile_key` must be populated before per-tile clustering works.** Always run `--populate` before `--all`.
6. **Global sentinel tile key is `4294967295`** (UINT max). Global zoom clusters use this value. Per-tile clusters use the actual tile key.

## Architecture

```
Photo saved/deleted
  → PhotoObserver marks affected tiles dirty for photos on the public map before or after a change
    → clustering:process-dirty (scheduler, every 5 min)
      → ClusteringService::clusterTile()    — one tile across zooms 8-16

Nightly full rebuild:
  → clustering:update --all --all-teams
```

## Tile Key Computation

Formula with 0.25° tile size (1440 x 720 grid):
```
latIndex = FLOOR((lat + 90) / 0.25)
lonIndex = FLOOR((lon + 180) / 0.25)
tileKey  = latIndex * 1440 + lonIndex
```

## Database Schema

### Clusters table (composite PK)
```sql
PRIMARY KEY (team_id, tile_key, zoom, year, cell_x, cell_y)
team_id       UNSIGNED INT      -- 0 = global, N = team-specific
tile_key      UNSIGNED INT      -- 4294967295 = global sentinel
zoom          INT               -- 0-16
year          SMALLINT UNSIGNED -- 0 = all-time
cell_x, cell_y INT              -- Grid cell coordinates
lat, lon      DOUBLE            -- Centroid
point_count   BIGINT UNSIGNED   -- Photos in cluster
grid_size     DECIMAL(6,3)
```

### Dirty tiles table
```sql
dirty_tiles: tile_key (PK), changed_at, attempts
```

Process only due markers. Failures retry after 1 to 30 minutes and remain queued until repaired. New uploads can bring a retry forward while preserving the failure count. Any failed tile pauses incremental world publication across all years.

**Note:** `dirty_teams` table was dropped (2026-03-14). Team clustering is now on-demand only via `clustering:update --team=ID` or `--all-teams`.

## Global map readout

- At zoom 2–6 reuse the world layer across pans only while both level and year match. Recount visible cluster centres and sum their `point_count` on every settled move. Above zoom 6 load the new viewport. At zoom 17+ use `total_matching` from the points response, even when pagination is capped.
- At cluster zooms, `MapOverview.vue` remembers three sizes (expanded, compact and a 44 px square). Keep `MapYearPicker.vue` above the counts and load the worldwide `MapYears.vue` timeline only on expansion. Preserve the year in shared links and browser history.
- At `CLUSTER_ZOOM_THRESHOLD` and above, hide the entire overview, including the square. `GlobalMap.vue` places the year picker, counts and pagination inside `MapDrawer.vue`. Restore the previous overview size when returning to clusters.
- `useMapSummary.js` fetches distinct brands on verified public photos only for settled, non-empty cluster views with the card visible. Keep the readout independent of that request. Reuse the result in the expanded `MapSummary.vue` panel with people and teams. Omit countries because stored locations can disagree with coordinates.
- `app/Services/Points/MapSummary.php` unions IDs across whole cells selected by centre. Preserve the clustering grid and tile boundaries. Use `ClusteringService::visibleCells()` for shared selection and `summaryGrid()` for the cell SQL. `PublicClusters::snapshot()` caches encoded GeoJSON and its ETag. Only include cell rows when the summary is enabled. Keep team results out of this cache. Filter the capped world rows locally at low zoom. Point summaries reuse `matchingPhotos()` before pagination.
- Initialize the public version with a nonblocking, expiring cache add. `PublicMapCache::summary()` locks concurrent builds. Only point summaries honor direct-link refreshes. Keep the generation in the key and bump the summary namespace when the index format changes.

## API Endpoints

- `GET /api/clusters` — Public. Pass `zoom`, optional bounds and optional `year`. Returns GeoJSON FeatureCollection with ETag caching (304 support). Limit 5,000 clusters.
- `GET /api/clusters/years` — Worldwide totals by capture year, including empty years.
- `GET /api/map/summary` — Public counts for the current view. Enabled by default through `clustering.map_summary`.
- `GET /api/clusters/zoom-levels` — Available zoom configurations.
- `GET /api/teams/clusters/{team}` — Auth required. Same bbox filtering and GeoJSON format.

## Common Mistakes

- **Filtering global clusters by verification.** Use `ON_PUBLIC_MAP_SQL`. Reveal image, tags and summary with `$photo->verified->isPublicReady()` (level 2 and above).
- **Forgetting `team_id = 0` in global queries.** Without this, team clusters leak into public map data.
- **Running `--all` without `--populate` first.** Photos without `tile_key` are excluded from per-tile clustering.
- **Assuming the Cluster model is used by the pipeline.** ClusteringService uses raw SQL for performance.
- **Scheduling deleted commands.** The old `clusters:generate-all` and `clusters:generate-team-clusters` are deleted. Use `clustering:update` and `clustering:process-dirty`.
- **Reusing a cached layer for a different year.** Include the year in public snapshot and summary keys. Use `PublicMapCache::clusterVersion()` for the public cluster revision.
- **Conditionally adding cluster layer to map.** `mapLifecycleHelper.js` ALWAYS adds the clusters GeoJSON layer to the map instance, even when initial fetch returns 0 features. Without this, subsequent cluster loads after panning/zooming don't render.
- **Ignoring params in `GET_POINTS()`.** The store method must destructure and pass `page`, `year`, `fromDate`, `toDate`, `username`, `signal` to the backend. The API returns pagination as `page` (not `current_page`) at root level — `pointsHelper.getPaginationData()` normalizes this.
