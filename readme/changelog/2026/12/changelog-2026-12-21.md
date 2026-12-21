# 2026-12-21

## Public

The global map marks pending public uploads with amber dots and hides their images and tags until verification. See how many clusters and data points are in view as you zoom. In My uploads, check verification status, magnify photos with M or Z and keep unsaved edits as you browse.

## Web tagging

- Keep the selected upload, filters and page in the URL, wrap across pages and restore focus on return to My uploads (v5.18.0)
- Show verification dates, school review status and an account-wide count of photos left to tag (v5.18.0)
- Toggle tag details from the card, keep drafts across views, compare conflicting edits and confirm destructive actions (v5.18.0)
- Document the shared v3 API and cover navigation, approval transitions, owner revisions and legacy clients with Vue and Laravel tests (v5.18.0)

## Web tagging review

- Keep owner revisions stable across delayed metrics updates and make repeated first submissions safe (v5.18.0)
- Remove stored images after the database commits and retry failed file cleanup independently of XP and metrics (v5.18.0)
- Preserve the active view and saved cards, support confirmed repairs and remove the retired upload details panel (v5.18.0)
- Reuse the tag serializer and live upload counts, consolidate grid requests and cover the changes with regression tests (v5.18.0)
- Remove the focus outline around the photo status row during keyboard navigation while keeping button focus visible (v5.18.0)
- Let browser Back and Forward revisit upload views while arrows browse photos within the current view (v5.18.0)
- Remove the unavailable FAQ links from the welcome footer and tagging editor (v5.18.0)
- Update the tagging, upload and mobile API guides and project skills for the new editor (v5.18.0)

## Photo viewer and upload maintenance

- Replace the compass with a magnifying glass and support M and Z across tagging and review (v5.18.1)
- Retry file cleanup after committed owner, bulk, teacher and participant deletions and test storage and database failures (v5.18.1)
- Index uploads by owner and creation time, reuse loaded observations and avoid fetching a moved photo’s grid page twice (v5.18.1)
- Remove the unused single-photo handler and retired tagging controls (v5.18.1)
- Cover both magnifier shortcuts, grid focus, tag loading and file cleanup retries in regression tests (v5.18.1)

## Tagging layout

- Remove the unsaved photo list and keep the photo, search field, tag list and save controls in place when adding the first tag (v5.18.1)

## Map counts

- Broadcast uploads and tweet new-city links only for public photos, so private and school photos send no event or location (v5.19.0)
- Count every public, non-deleted photo in global clusters at any verification level, with one shared public-map rule for the cluster queries, stats and `--stats` check (v5.19.0)
- Mark a tile when a public photo is created, deleted or moved or changes visibility, and skip tile marking when an admin approves an already-public photo (v5.19.0)
- Return unverified public photos from the points API with summary, picked-up and social links left out, add `total_matching`, and match tag filters against verified photos only (v5.19.0)
- Serve the waiting placeholder from the signed-url endpoint for unverified photos, and return verified public photos only from the tags-search and city endpoints (v5.19.0)
- Add a public map cache generation to points, stats and cluster keys, started after a photo is made private, deleted, loses verification or is revoked by a teacher (v5.19.0)
- Show contributor names only where the user allows it and leave safeguarded team members out of contributor lists and username filters (v5.19.0)
- Add cluster-level helpers and the `worldLevel` store state, and count clusters and data points in the current view (v5.19.0)
- Load whole-world clusters once per level at zoom 2 to 6, request every settled move above zoom 6, and let only the latest update apply (v5.19.0)
- Show cluster and data point counts on the map with verification, pagination and filter notes, and use the data point total in the drawer (v5.19.0)
- Draw unverified points amber and show them with date, contributor and an awaiting-verification note, without image or tags (v5.19.0)
- Document the public map rule, cache generation, freshness by view, API fields and cluster commands (v5.19.0)

## Global map review

- Apply contributor preferences across map views and preserve member access to team review popups (v5.19.0)
- Refresh affected clusters on withdrawal, index public coordinates, revalidate cluster responses and refresh the current box for direct photo links (v5.19.0)
- Keep the exact data point count in the drawer and readout, fix page ranges and translations, and separate controls on narrow screens (v5.19.0)
- Share cancellation across pages, filters and movement, reset requests on remount and cover these interactions in browser tests (v5.19.0)
- Report missing public tile keys and make the cluster query plan command read-only (v5.19.0)

## Map reliability and team privacy

- Commit visibility changes and cluster replacements together and test rollback, moves and admin deletion (v5.19.0)
- Apply team privacy settings to live activity, member maps and contributor filters, including after a team is removed (v5.19.0)
- Count verified public contributions in tag suggestions and keep contribution credit independent of public announcements (v5.19.0)
- Exercise pending markers in the team map component and run global map browser regressions in CI (v5.19.0)
- Document the migration order and consolidate page loading in the global map update flow (v5.19.0)
- Keep photo links in sync when switching markers and offer manual copying when clipboard access is unavailable (v5.19.0)
- Recover page one when the visible area loses a page, clear markers in empty views and release loading indicators after cancellation (v5.19.0)

## Local map experiment

- Expand the readout upwards to show distinct brands, people and teams on demand, leaving out unreliable country counts and keeping the experiment local (v5.19.0)
- Share point filters across the drawer and summary, distinguish verified brand mentions from distinct brands and test the three totals across zoom levels (v5.19.0)

## Map summary review

- Share cluster selection and grid calculations across the public map, team map and local summary, with tests for dateline crossings, boundaries and world limits (v5.19.0)
- Use one local flag, share cache builds across concurrent requests, revalidate direct links and flag differences between the summary and displayed photo counts (v5.19.0)
- Check both flag states, late responses, cache expiry and withdrawals, and benchmark concurrent summary requests on an isolated copy (v5.19.0)

## Map cache reliability

- Initialize public cache generations without a blocking lock, reuse encoded cluster responses and ETags, and keep team data out of the public cache (v5.19.0)
- Prevent client refresh headers from rebuilding shared cluster indexes, retain direct point refreshes and return the photo count in the local summary JSON (v5.19.0)
- Cover cold cache contention, conditional requests, expiry, withdrawals and invalid summary counts in regression tests (v5.19.0)

## Global map refresh

- Document MySQL 8.0+ as the database requirement and the shared read lock used during world publication (v5.19.0)
- On deployment, serialize the dirty worker and full public rebuild even when incremental world updates are disabled (v5.19.0)
- On deployment, wait until retries are due, keep failed tiles beyond 24 hours and report the original exceptions even with the switch off (v5.19.0)
- Add optional five-minute world updates from weighted zoom 8 counts and centres, with immediate withdrawal repair and recovery after interruption (v5.19.0)
- Refresh cluster responses and summary indexes after committed regional or world updates while retaining point caches (v5.19.0)
- Add a read-only world comparison and monitor its nightly result in Sentry before the full rebuild when enabled (v5.19.0)
- Cover concurrent withdrawals, exact coordinate limits, retries, foreground scheduling and cache recovery in regression tests (v5.19.0)
- Remove the refresh-delay message from the map summary and keep the visible bubble count in the readout (v5.19.0)
