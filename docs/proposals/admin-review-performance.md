# Admin queue proposal — choose a country, then a user

**For review · 22 December 2026 · OpenLitterMap web · f0a095fd**

Make the existing **Pending review** overview the first screen at `/admin/queue`. Load photos only after a reviewer chooses a user or explicitly opens a review link. Keep the existing editor. Measure the slow requests before choosing indexes or rewriting queries.

## What the reviewer sees

| Step | Show | Load |
|---|---|---|
| Open Queue | Pending photos, distinct users and countries. Highlight the country with the most pending photos and show how many people are waiting there. | One overview request. No photos, originals, tag catalogue or separate location counts. |
| Select a country | All users with pending photos there, ordered by matching count. Show username, ID, count, oldest and latest pending upload. Highlight the largest queue. | One filtered overview. Keep the global totals visible. |
| Select a user | Up to 20 matching photos, oldest first, with tag summaries and dates. Show **Back to users**, page controls and the user’s worldwide total. | One filtered photo request. Load visible previews first. |
| Open a photo | Existing full-size viewer, editor, keyboard controls and drafts. | Reuse the loaded row and tags. Fetch the original and initialise the catalogue if needed. |

**Example.** A user has 26 pending photos in the selected country and 38 worldwide. The first page shows **1–20 of 26 here · 38 worldwide**. Accepting that page leaves 6 here and 18 worldwide if every item still matches. Approving the whole user from the starting point includes 12 photos outside the country.

**Priority rule.** Reuse the current largest-backlog ordering. Explain each suggestion with the count. Keep the existing UTC upload-age filters for reviewers who want to tackle older submissions first. Upload date is a proxy for waiting time. There is no automatic approval.

**Active users** have at least one eligible pending photo in the selection. Let reviewers choose All countries, a country, state, date range or user ID. Include unknown locations. Count each person once globally, even across countries. Show the unknown-country bucket separately from the country count.

## First change — measure and simplify loading

The production observations are individual requests. Their timings do not identify the slow SQL statements.

| Request under `/api/admin` | Observed | Measure separately |
|---|---:|---|
| `photos?page=1&per_page=20` | 13.6 s | Exact count, ordered page, user and tag relations, grouped user backlogs, revision generation |
| `photos?country_id=10015&page=1&per_page=20` | 3.0 s | Filtered count and page, additional global count |
| `review-overview` | 4.6 s | Age totals, grouped users, location counts, PHP iteration |

Capture the actual queries and request timings before changes. Run `EXPLAIN ANALYZE` for the expensive reads on production-sized MySQL with representative tags. Include the user-only and country-plus-user paths. Compare rows examined, sorting, temporary tables, elapsed time and browser bytes before and after. The earlier SQLite checks established query shape and sample count agreement only.

**Index hypothesis.** The global page may scan many ineligible photos in date order or filter and then sort. Check deployed indexes and actual plans. The repository’s `photos_public_verified_idx` covers only `(is_public, verified)`. The verification range, non-null summary, soft deletes and user opt-outs complicate the ordered lookup. Compare the selected-user plan against `photos_user_created_idx`. Test a new index only for a measured bottleneck that remains after the workflow change.

- Reuse [ReviewOverview](../../resources/js/views/Admin/components/ReviewOverview.vue) as a landing view. Avoid mounting [the editor](../../resources/js/views/Admin/AdminQueue.vue) behind it. Keep the dashboard available while reviewing. The first release can open the selected user in the existing viewer while the grid is built. Resume only the active view after two-factor verification.
- In the [overview API](../../app/Http/Controllers/Admin/AdminReviewOverviewController.php), derive the country count from resolved global locations. Extend the existing contributor grouping with the latest upload. Return all matching contributors in stable order and filter by username or user ID in the browser. Preserve full-backlog bands. If profiling implicates those aggregates, load them on demand.
- In the [photo API](../../app/Http/Controllers/Admin/AdminQueueController.php), disable the unused `photosCount` scope on the eager-loaded user only. Reuse the paginator total for a user-only backlog. For filtered visits from the dashboard, allow omission of the global count already shown there. Keep exact filtered totals, legacy responses and the existing [eligibility rules](../../app/Models/Photo.php).
- Preserve [documented direct-link behaviour](../../readme/docs/Admin.md). Dashboard selections already bypass the empty-user fallback. When a dashboard review finishes, return to its filtered list with fresh counts. Keep active or paused runs accessible. Preserve direct lookup recovery, draft handling and stale-response guards.

## Second change — review the loaded 20

See [Phase 2 · Review a contributor’s photos](admin-review-grid.md) for the grid, page acceptance, individual edits and whole-user approval. The page action applies only to the displayed photos. The existing whole-user action keeps its separate confirmation and trust behaviour.

## Checks before release

- Verify zero photo requests on dashboard entry and country selection, one first-page request per selected user, and access to users outside the top ten.
- Test multi-country counts, unknown locations, private and opted-out records, failed previews, drafts, conflicts, two-factor recovery and empty selections.
- Test the 26/38 example, a short last page, changed rows, duplicate retries and concurrent approvals. Verify XP, events, trust and email for each path.
- Compare timings on the same data and report time to usable dashboard and first reviewable photo. Set latency targets from the measured baseline.
