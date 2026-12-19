# Pending review dashboard

**V1 implementation and roadmap · 18 December 2026 · OpenLitterMap**

Branch `feature/admin/verification-system` · Initial dashboard in `70d37d21`

Click **13,858 pending** in the verification toolbar to open a full-screen dashboard. Show the entire photo backlog, who is waiting and where a reviewer can make a difference. Let the reviewer explore the numbers, then open a specific set of photos in the existing queue.

The most useful comparison is **photos versus people**. Reviewing 100 photos from one contributor and reviewing the last pending photo for 100 contributors both reduce the headline by 100. Only the second clears 100 contributors’ queues. Make both kinds of work easy to find, alongside the oldest uploads.

## V1 on this branch

The pending count opens **All pending**. Switch to **Current queue** to see the applied filters. One admin endpoint, `GET /api/admin/review-overview`, returns totals, the oldest upload, five UTC age groups, separate counts for missing and future dates, four contributor backlog bands, up to ten contributors and a location breakdown. Selecting a country refreshes all panels for that country. The previous snapshot stays visible and inactive while the request runs.

Select an age group, contributor, state or unknown location to review its photos. If all matches disappeared since the snapshot, the queue keeps the selection and offers **Back to dashboard**. A direct User link or a new User lookup with no matches still opens the full queue. Finishing the last matching photo for a contributor removes only User. During bulk approval the dashboard remains available for browsing.

The [admin guide](../../../readme/docs/Admin.md#pending-review-dashboard) and [API reference](../../../readme/docs/API.md) document current behaviour. V1 collects no review history.

## Roadmap for review

The remaining sections describe the broader proposal. Review details, interactive backlog bands, saved explorations, additional endpoints, bulk monitoring and historical trends remain future work. History comparisons can start only once recording begins.

### Proposed first screen

Illustrative layout using 13,858 as the example headline. All breakdowns below are fictional.

```text
Pending review                                         Updated 14:32 UTC   Refresh   Close
[ All pending ]   [ Current queue · 24 ]                                Review all photos →

13,858 photos          824 contributors         7,000 uploaded 90+ days ago
                       396 have one left        Oldest upload · 12 Mar 2020

UPLOAD AGE             Photos                   PENDING PER PERSON   People    Photos
Today                  ▏            342          1                       396       396
1–6 days               ██         1,216          2–10                    299     1,410
7–29 days              ███        2,300          11–100                  109     4,002
30–89 days             ████       3,000          101+                     20     8,050
90+ days               ██████████ 7,000

[ Contributors ]  [ Locations ]  [ Review details ]  [ Progress ]  [ Bulk work ]
Search contributors by username or ID
Contributor        Here      All pending     Oldest upload     Countries      Trusted
@alex  #42          612              612       12 Mar 2020             3      Yes       Review →
@river #57          480              480       09 Sep 2021             1      No        Review →
```

In this example, 20 people account for 58% of pending photos, while nearly half of contributors have a single photo left. Show these comparisons as short, calculated captions. Let reviewers choose between clearing small queues, inspecting large backlogs and reaching older uploads. Never infer quality or recommend trust from volume.

## From a number to a review

1. **Open globally.** The pending button always opens **All pending**. **Current queue** reproduces the applied selection exactly, including Photo ID. If this restricts the dashboard to one photo, show **Remove Photo ID** beside the chip. This gives reviewers a way to widen the view deliberately.
2. **Explore.** Select a band or location to narrow the results. Recalculate both photos and people. Show removable criteria, **Clear selection** and the matching count. Keep the global total visible. Browsing changes only the dashboard. Offer **Resume last exploration** in the same reviewer session, with fresh counts. Keep selections in memory and discard them on access loss.
3. **Choose a queue.** For Ireland → Cork → @alex, show **Review 12 photos** alongside “612 pending overall”. Preview which filters will change. If the queue form has unapplied edits, offer **Return to filters** or **Replace filter edits**. Neither choice discards photo drafts. Apply the selection together on page one in the existing oldest-first order.
4. **Handle changes.** Recheck eligibility when the queue loads. If 12 matches become 10, say “10 photos remain. The queue changed while you were browsing.” If all have gone, show **Back to dashboard**. Never silently widen a selection.
5. **Leave without switching.** Close or Escape returns to the pending button, preserving the original photo, position, filters and edits. The dashboard has no approval actions. Existing superadmin confirmation continues to cover a contributor’s full eligible backlog across all filters.

### What reviewers can explore

| View | What it shows | Where it leads |
| --- | --- | --- |
| Upload age | Today, 1–6, 7–29, 30–89 and 90+ UTC days, oldest upload and unknown dates when present | Review older submissions or focus on recent uploads. |
| Pending per person | Global backlog bands with contributors and matching photos in each | Reach people with one photo left or inspect large contributions. |
| Contributors | Username, ID, matching and global totals, oldest upload, country count and trust status | Sort by matching count, global count or oldest upload. **Review this user** keeps the location and dates. |
| Locations | Country → state, matching photos, share of selection, distinct contributors and oldest upload | Select a region or find records with missing or inconsistent locations. |
| Review details | Observation counts, custom tags and missing coordinates | Inspect a short list of simple observations or investigate unusual records. |
| Progress | Total pending, people waiting, arrivals, approvals, other exits and time to approval | See whether the backlog is shrinking and why. |
| Bulk work · superadmins | Active and paused reviews plus completed runs with failed email | Inspect a specific run, even when its contributor has no remaining photos. |

## Agreement between the dashboard and queue

Build on the [State and User proposal](2026-12-18-admin-queue-state-filter-design.md) and the existing shared `AdminReviewRequest` and `AdminReviewFilters` classes. Use the same validation and predicates in `AdminQueueController`, the overview and its tables, always starting with `Photo::awaitingAdminReview()`. This includes eligible public photos with a summary at verification level 0 or 1. Preserve soft deletes, contributor preferences and existing exclusions. Private school uploads waiting for teacher approval stay outside this queue.

### Filter contract

Keep `country_id`, `state_id`, `user_id`, `photo_id`, `date_from` and `date_to`. V1 also supports `missing_location`. The remaining rows propose additions to the API, route parser and Pinia initial and reset filters. Each field takes one value. Combine different fields with AND.

| Parameter | Accepted values | Rule |
| --- | --- | --- |
| `backlog_band` | `1`, `2_10`, `11_100`, `101_plus` | Count all eligible photos per contributor before applying any local filters. |
| `missing_location` | `country`, `state` | Missing country includes absent or unresolved countries and excludes country or state IDs. Missing state requires a valid country ID and excludes a state ID. Include null, unresolved and mismatched states. |
| `missing_date` | `1` | Match null `photos.created_at`. Mutually exclusive with date bounds. Show this option only when the count is positive or the filter is already active. |
| `observation_band` | `0`, `1`, `2_5`, `6_plus` | Count distinct saved `photo_tags` rows per photo, including brand-only, material-only and custom-only observations. |
| `has_custom_tag` | `1` | At least one related extra tag with type `custom_tag`. Count a photo once. |
| `missing_coordinates` | `1` | Latitude or longitude is null. Zero is valid. |

**Queue controls.** Use removable chips above the photos for these six fields, also visible on empty results. Add them from the dashboard. Each counts once in the badge, participates in the draft comparison that blocks approval, survives Apply, pagination and reload, and clears with **Clear all filters**. Removing a chip updates only its field in draft and applied filters and reloads page one. When editing a location or date would invalidate a chip, show the resulting removal before Apply. Reject incompatible API or URL combinations with a correction path. Keep names, search text and photo drafts out of the queue URL.

**Live bands.** Label both the chart and the queue chip **2–10 pending per person · Live**. Suppose a contributor has exactly two matching photos. Approving one moves the other to **1** on refresh. The filtered total falls by two while the global backlog falls by one. Explain this beside the chip, keep draft edits by photo ID, and clamp pagination if the last page disappears. **Review this user** replaces the live band with User so the reviewer can finish the remaining photo. Show the change before switching. Removing User leaves Cork selected.

**Dates and totals.** Derive age from upload time, independently of time spent awaiting review. Resolve bands against the summary’s UTC day when selected. Intersect with existing inclusive date bounds and retain those absolute dates through midnight and reload. For a snapshot on 18 December, 1–6 days means 12–17 December inclusive. Show an empty intersection as unavailable. Check the eligible null-date count during profiling and on each summary. Each breakdown partitions matching photos. Distinct contributors can appear in several countries. Label overlapping flags separately. An observation with quantity 50 is one row. Zero rows already covers summaries without saved observations. Unresolved rows still count as saved rows.

## API and count freshness

Define these read-only GET routes in `routes/api.php`. The first four use the existing `admin` group and accept the shared filters. The last two show global operational data and ignore dashboard selection by design. Label them **Global** and keep them separate from filtered totals.

| Path under `/api/admin/` | Parameters beyond filters | Response |
| --- | --- | --- |
| `review-overview` | None | `as_of`, UTC day, global total, matching photo and contributor counts, oldest upload, age and live backlog bands |
| `review-overview/contributors` | `search`, `sort=matching/global/oldest`, `direction=asc/desc`, `page`, `per_page` | Matching contributors and total rows. Match username or exact numeric ID only. |
| `review-overview/locations` | `level=country/state`, `page`, `per_page` | Ranked locations including unknowns. State level requires `country_id`. |
| `review-overview/details` | None | Observation bands and overlapping flag counts |
| `review-overview/progress` | `days=7/30/90` | Daily snapshots, flows, waiting-time measures and coverage dates. Admin access. |
| `review-overview/bulk-work` | `status=running/paused/failed_mail` or all three by default, `page`, `per_page` | Run IDs, contributors, status, checked, total, approved, skipped, pause reason, mail status and last update. Superadmins only. |

Use stable ID tie-breakers, 25 rows by default and a cap of 50. Search affects the contributor table only. Never search or return email. Keep search out of the browser route, history and saved exploration. Send it only to the table endpoint. Give every response a server timestamp.

**Count consistency.** Run summary queries in one short, read-only transaction on the same connection using a repeatable-read snapshot. Commit before responding. Publish the newest accepted global total back to `stats.total_pending` in the queue header. Timestamp the queue count too, so late results cannot reverse a newer count. Keep `photos.total` tied to the loaded queue page. Fetch tab data on demand with its own timestamp. A later table may differ from the summary. Use its own matching total for shares. Show **Refresh** to reload both. The Users panel’s `/api/admin/stats` retains its independent 60-second cache.

**Bulk work.** Register a separate `admin:superadmin` route outside `/admin/users/{user}`. Query `PhotoApprovalRun` with `version > 0`. Include running, paused and completed runs with `mail_status=failed`. Checked equals approved plus skipped. Link by contributor **and run ID** to the existing protected run lookup and controls. A newer run may otherwise hide an earlier failed email. Retry only a confirmed failure. Never retry an unknown delivery or replay approvals. Keep run counts separate from pending photos.

## Proposed history and progress tracking

Show **Pending photos** and **People waiting** with a daily UTC trend. Show **Entered review**, **Approved**, **Other exits** and **Median time to approval** for the selected period. Label these as global. A falling backlog can reflect deletions, tag resets or privacy changes. An old upload tagged today may just have entered review.

- **Baseline.** Capture eligible IDs internally at launch and mark their entry time unknown. Store daily UTC snapshots of eligible photos and distinct contributors, unique by day. Show seven-day change after two comparable snapshots seven days apart. Display a gap for a missed snapshot.
- **Record transitions.** Add a shared recorder for changes in eligibility. Cover tagging and re-tagging, single and bulk approvals, trust-related publication, teacher publication, resets, deletion and restoration, visibility changes, account deletion and contributor tagging preferences. Evaluate eligibility before and after the mutation within its transaction using the shared scope. Record only actual transitions. A photo that never enters the queue contributes no arrival or approval.
- **Make retries safe.** Store a per-photo review history with an episode ID, entry time, exit time and reason. Allow at most one open episode per photo. Write the transition in the same transaction as the change, or persist an outbox record there for batched changes. Capture affected membership before destructive changes. Apply events in order and deduplicate by change and photo. Re-entry starts a new episode. Keep history free of names, coordinates and tag contents.
- **Report coverage.** Reconcile opening total + entries − exits against the closing snapshot daily. Flag differences and investigate missing transitions. Show the start of reliable coverage, outstanding processing and unknown reasons. Calculate time to approval only for episodes with both timestamps and an approval exit. Show the sample size. Never reconstruct entry times from upload dates or `updated_at`.

## Checks for future work

Retain the v1 checks when extending the dashboard. Profile each expansion before release and record the coverage date when history capture starts.

**1. Measure before building the views.** Run query plans and timings on a production-sized, anonymized or synthetic dataset containing the full distribution of approved, private, deleted, untagged and pending photos, large contributors, opt-outs and tag volume. A 14,000-row pending-only test misses most of the scan cost. Verify the actual schema. The privacy migration declares `photos_public_verified_idx (is_public, verified)`. Measure its use alongside the summary check and user subquery before proposing indexes.

Compare cold and warm plans for the global summary, a narrow state, contributor groups, missing data, observation joins and worst-case combined filters. Record rows examined, temporary sorts, p95 latency and impact on the ordinary queue under concurrent use. Pre-aggregate observations per eligible photo and use existence checks for flags. Avoid per-row lookups. Start with fresh reads. If profiling justifies caching, cache the unfiltered summary as one unit for up to 60 seconds with its original timestamp, expire at UTC midnight, and bypass on Refresh or after a review. Never cache personalized or bulk results across reviewers.

**2. Connect the dialog.** Make the pending text in `AdminQueueHeader.vue` a button available even on an empty queue. In `AdminQueue.vue` use `panel === 'dashboard'` with a native modal dialog and keep the editor mounted. Guard `closeOutside` and the current-photo watcher so focus changes, pointer events and background updates cannot clear the panel while the dialog is open. Return early from `handleKeydown` for the dashboard. Let the dialog handle Escape and restore focus through a trigger ref. Confirmations handle Escape first. Label charts with text, stack panels on small screens and distinguish loading, failure with Retry and a confirmed zero.

**3. Protect session state.** Discard stale responses using request sequence, selection and reviewer session. On a two-factor challenge hide protected content and invalidate in-flight requests. Refetch only after verification. Clear data on sign-out, role loss or reviewer change. Keep dashboard exploration separate from queue filters until the reviewer chooses a queue.

**4. Verify before release.**

| Suite | Acceptance cases |
| --- | --- |
| New `tests/Feature/Admin/AdminReviewOverviewTest.php` | On a fixed fixture reconcile summary, matching queue, age bands, contributor groups and location totals including unknowns. Verify the one-local, 612-global case, objectless observations, flags, exclusions, helper refusal, admin denial of bulk data, preview exclusion and failed mail. |
| `tests/Feature/Admin/AdminQueueTest.php` | Compare every dashboard filter with queue IDs, including invalid combinations. Approve one of two photos in **2–10**. Assert the matching total falls by two and the global total by one. Verify page clamping in the client. |
| New `tests/Feature/Admin/AdminReviewHistoryTest.php` | Exercise entry, exit, reset, re-entry, bulk retries, opt-out, failed transactions, unknown baseline times and reconciliation gaps. Confirm an approval never duplicates a transition. |
| `tests/js/reviewQueue.test.js` | Open with an edited photo. Press A, D, E, slash and navigation keys. Assert no write or navigation. Exercise focus, Escape, draft replacement, restored exploration, filter chips, stale responses, session changes and a selection made before UTC midnight and opened after it. |
| `tests/browser/adminQueue.mjs` | Mock summary, tab and filtered queue responses. Walk from the header through Ireland → Cork → User, reload and inspect the first queue request. Cover a stale total, retry, an empty result, role-specific tabs and keyboard return to the original draft. |

**5. Publish with the feature.** Update `readme/docs/API.md`, `readme/docs/Admin.md`, `.ai/skills/admin-system/SKILL.md` and the dated changelog. Apply the next minor version in `package.json` and align the lockfile. From the current 5.14.0 base this would be 5.15.0.
