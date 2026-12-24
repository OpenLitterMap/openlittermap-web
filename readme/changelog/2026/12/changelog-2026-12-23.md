# 2026-12-23

## Public

Count distinct brands in verified public photos by year. Shrink the map overview to a square. It hides when you zoom in to individual points and returns as you zoom out. Reviewers can find the oldest uploads by country and contributor, check up to 20 photos at once and set some aside.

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

## Global map controls

- Minimize the overview to a square, hide it in points view and restore its size on zooming out, with year selection and pagination in the Data Analysis drawer at point zooms (v5.21.1)

## Project instructions

- Move shared project instructions and BOOP to `AGENTS.md` and import them from `CLAUDE.md` (v5.21.1)

## Tag migration review

- Recounted the remaining tag mappings and outlined Redis reconciliation, catalogue repairs and label checks for OpenLitterAI (v5.21.1)
- Drafted the design for a superadmin tags page that previews and applies single-object tag migrations through a queued job (v5.21.1)
- Verified 71 missing category/object links locally and identified 31 proposed tag repairs pending review, with iced tea and XP changes held separately (v5.21.1)

## Admin tag management

- Added a superadmin tag catalogue, live repair backlog, recommended migration previews, local queued Apply, run history and recovery with API and browser tests (v5.21.1)
- Prepared the other/random_litter destination for existing and fresh catalogues, verified the local preview and clarified missing destination messages (v5.21.1)
- Added editable destination previews and resumable category moves for unlinked tags while preserving valid uses in other categories (v5.21.1)
- Simplified tag previews on desktop and mobile, kept confirmation visible and added a fresh preview for checking Redis counts (v5.21.1)
- Made local tag migrations update MySQL from the preview without a maintenance checkbox, Redis comparison or cached metric writes (v5.21.1)
- Renamed the admin migration button to Update Tags and updated its browser checks and instructions (v5.21.1)
- Added before and after photo examples, projected whole-photo XP changes and readable migration results based on committed counts (v5.21.1)
- Added five-photo pages to tag previews with selectable thumbnails and a verified public photo count (v5.21.1)
- Labelled old and new tags side by side in previews and reports, with optional destination controls for category moves (v5.21.1)
- Added one Apply action to prepare marine and alcohol straw links and migrate legacy straws while preserving each observation’s category (v5.21.1)
- Updated tag search coverage to check that bamboo matches straws in the alcohol category (v5.21.1)
- Added sortable columns and mobile sort controls across the three admin tag tables, preserving each tab’s order while filtering and switching tabs (v5.21.1)
- Used consistent arrow icons for tag table headings across browsers (v5.21.1)
- Showed planned category additions and moves across the tag backlog, included them in search and filters and corrected the single-result label (v5.21.1)
- Enabled a one-step replacement of food/crisp_small with food/packaging and type crisp, including type setup in the approved migration (v5.21.1)
- Excluded legacy verified.jpg placeholders from admin tag previews and photo pagination while keeping their tags in migration totals (v5.21.1)
- Added a dedicated local Horizon worker for enabled web tag migrations and refreshed tagging search across open tabs after successful runs (v5.21.1)
- Revised both crisp packet recommendations to preserve small and large as types on food/crisp_packet and leave unsized packets unchanged (v5.21.1)
- Recommended civic/bags_litter for legacy other/bagsLitter records and showed the total object XP change while keeping the move locked for XP review (v5.21.1)
- Enabled Update Tags and one dedicated Horizon worker automatically in the local environment while keeping staging and production preview-only (v5.21.1)
- Shared the migration row filters, completion labels and recovery timing between the tag command and the admin page, and updated each batch of tags in one statement per category (v5.21.1)
