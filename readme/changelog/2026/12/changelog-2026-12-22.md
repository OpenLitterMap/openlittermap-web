# 2026-12-22

## Global map

- Remove the year filter flag so everyone can switch between All time and individual years and the worker always maintains annual clusters (v5.20.0)
- Update All time world clusters every five minutes for everyone and compare them with public photos before each nightly rebuild (v5.20.0)
- Add a reversible online migration for the public coordinate index and replace manual index changes in the deployment guide (v5.20.0)
- Fix composite primary key detection, remove the obsolete verification index warning and fail clustering checks on missing or misordered required indexes (v5.20.0)
- Test coordinate index upgrades, rollback and clustering schema diagnostics on MySQL (v5.20.0)
- Fix live notification clicks landing on an empty map while a year or date range is selected: the click now clears the time filter before flying to the new photo (v5.20.0)
- Keep the global map address as `/global` at the default world view instead of appending `lat=0&lon=0&zoom=2` (v5.20.0)
