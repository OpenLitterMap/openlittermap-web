# 2026-12-23

## Public

See how many distinct brands appear in verified public photos as you explore the map or switch years. Reviewers can now find the oldest uploads by country and contributor, check up to 20 photos together and set individual photos aside for a closer look.

## Admin review and approvals

- Fix reviewer XP synchronisation after page and whole-user approvals and check both Redis scores after retries (v5.20.0)
- Share approval validation, participant locking and revision checks, and simplify navigation between the dashboard, grid and editor (v5.20.0)
- Reuse the matching count for unfiltered reviews and skip the worldwide count when the dashboard already has it (v5.20.0)

## Contributor grid

- Let reviewers sort contributors by backlog size or longest wait and see which accounts are trusted (v5.20.0)
- Show each photo’s country, enlarge originals on demand and load missing previews together (v5.20.0)
- Allow superadmins to accept selected photos, skip unavailable images and drafts, and remember unchecked photos across grid refreshes (v5.20.0)
- Show the original sample and tags in the whole-user confirmation and warn that approval includes deselected photos across all countries (v5.20.0)

## Review follow-up

- Prefer a loaded sample and require its original to load each time the whole-user confirmation opens (v5.20.0)
- Check queue query counts independently of SQL identifier quoting and cover validation of oversized contributor IDs (v5.20.0)
- Approve the ticked photos immediately when a reviewer clicks **Accept selected** and keep the separate confirmation for **Approve all** (v5.20.0)

## Review navigation and contributor search

- Return from the photo editor with browser Back, keeping the grid, draft edits and unchecked photos in place (v5.20.0)
- Show both contributor sort options, highlight the active column and add a clearable search field with a live result count (v5.20.0)
- Restore the dashboard country, contributor search and sort order on browser Back from the grid and reopen the grid on Forward (v5.20.0)

## Upload layout

- Keep the upload page within the viewport and prevent the background glow from adding horizontal scroll (v5.20.0)

## Global map

- Enable the public map summary and show distinct brands from verified public photos alongside clusters and data points (v5.20.0)

## Release

- Release the contributor review dashboard, selected photo approvals and public map brand counts (v5.21.0)
