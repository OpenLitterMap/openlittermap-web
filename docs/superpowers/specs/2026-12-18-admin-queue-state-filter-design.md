# Filter the admin review queue by state and user

**Revised proposal for review · 18 December 2026 · OpenLitterMap**

Branch `feature/admin/verification-system` · Based on `ddcd0427`

Choose **Ireland** to load its states immediately. Choose **Cork** and press **Apply**. Clicking **Review this user** on Alex’s photo now adds **User · @alex (#42) ×** alongside Ireland and Cork. The badge goes from 2 to 3. Reloading preserves all three. Removing User returns to Cork.

Today, `reviewContributor()` resets every filter, and the URL retains only User. The proposed rule is simple. **Keep the applied selection until the reviewer changes it, even when it matches zero photos.**

## Review this user

Show “612 pending overall” in the contributor panel. Keep **Review this user** and add “Keeps your current filters” when other filters apply. The queue position shows the matching total, which may be much smaller than 612.

| Action | Result |
| --- | --- |
| Add or replace User | Set the current photo owner’s ID in the applied filters and the draft User ID field. This replaces any unsubmitted User ID. Keep every other applied filter and every other draft edit separate. Fetch page one immediately. |
| Select the same User | Compare normalized IDs first. If they match, do nothing. Preserve the photo, page, URL and any draft User ID. Send no request. |
| Remove User | The chip’s × button has the accessible name **Remove user filter**. Clear only the applied and draft User ID, update the URL and fetch page one. |
| Apply | Copy the entire draft, including a manually entered User ID, to the applied filters. Use one User filter regardless of how it was set. |
| Clear all filters | Rename the form’s Reset and existing Clear filters actions in the approval banner, error and empty views to **Clear all filters**. Clear the full draft and applied selection, remove filter parameters and load page one. |

Use the same guard for chip removal, the shortcut, Apply and all clear actions. Disable controls and reject handler calls while the queue is locked, loading, submitting, handling an approval dialog or request, or running a bulk review. Reuse `AdminQueue.vue`’s `busy` and `queueLock`. A paused run stays paused if the reviewer changes filters.

**Bulk approval stays separate.** Keep approval blocked while draft filters differ from applied filters. In `ContributorApproval.vue`, show both the matching count and full eligible backlog. Explicitly say approval covers every page, country, state and date for that contributor. Keep existing superadmin checks.

## Country and State / region

List states alphabetically with pending counts across the selected country, independent of User, Photo ID and dates. For example, Ireland has 12 photos in Cork, 5 in Galway, 2 without a state and 1 linked to a state in another country. Show **All states (20)**, **Cork (12)** and **Galway (5)**. Use the country total for All states. The three unmatched photos remain reviewable at country level.

| Situation | Draft form behavior |
| --- | --- |
| All countries | Hide State / region. Make no state request. Clearing Country also clears State and leaves User intact. |
| Select or switch country | Clear the previous draft state and options immediately. Show a disabled loading control. Keep the queue and badge unchanged until Apply. |
| First lookup fails after a switch | Keep the new country with no state. Offer Retry and allow country-only Apply. Never restore the previous country’s state. |
| Refresh fails for the same country | Keep the selected state. Offer Retry and an explicit All states choice. Mark counts unavailable. |
| Successful lookup has no states | With no selection, show “No states available” and allow country-only Apply. Retain any valid selected state with a zero count. |

## URL and reload

In `AdminQueue.vue`, use one parser and serializer for `country_id`, `state_id`, `user_id`, `photo_id`, `date_from` and `date_to`. Write only applied positive integer IDs and inclusive UTC dates through `router.replace`. Keep names, photo drafts and unsubmitted form edits out of the URL.

```text
/admin/queue?country_id=1&state_id=7&user_id=42
```

On initial load or route navigation, build the full selection from defaults and the URL before fetching any photos. Initialize the form from that selection. Start on page one. Replace the mount-time call to `showQueueForUser()` that resets other filters. A user-only link from the Users panel still opens just that user. Avoid duplicate fetches from the component’s own URL updates.

Reject malformed, repeated or incompatible filter values. On validation failure, show the error with controls to correct or clear filters. Hide stale photos and block moderation. Never retry by silently dropping a parameter.

## API and implementation

1. **State options.** Add `GET /api/admin/get-states-with-photos?country_id=…` beside `getCountriesWithPhotos` in the admin route group in `routes/api.php`. Require an existing positive integer country ID. In `AdminController`, start with `Photo::awaitingAdminReview()`, constrain the photo country, join states on both state and country IDs, and group by state ID and name. Return an ordered array of `{id, state, total}` or `[]`.
2. **Shared queue filters.** Extract the inline predicates from `AdminQueueController` into `AdminReviewFilters`, with shared validation and an `apply` method for the queue and [pending dashboard](2026-12-18-admin-review-dashboard-design.md). Put `required_with:state_id` on `country_id`. Validate a supplied country against `countries.id`. Keep `state_id` optional and validate it as a positive integer with `Rule::exists('states', 'id')` scoped to the supplied country. Invalid requests return 422. Country alone is valid. Apply filters before pagination. Preserve oldest-first ordering, global pending and full contributor counts.
3. **Labels for empty results.** Extend `GET /api/admin/photos` with `filter_context` containing nullable `country {id, country}`, `state {id, state}` and `user {id, username}`. Resolve these from applied IDs independently of the page, including on reload with zero matches. Return only these fields. Use **User · #42** if a username is unavailable. Render the chip in `AdminQueueHeader.vue` even on an empty page.
4. **Options and counts.** Add `state_id: null` to initial and reset filters in `resources/js/stores/admin.js`. Pass state options to `AdminQueueFilters.vue`. Merge missing selected countries or states into successful, complete option lists using `filter_context` or the matching draft label and count zero. A filtered page with no matches alone says nothing about location totals. Use an ID placeholder until a label arrives.
5. **Refresh safely.** Refresh countries and the draft country’s states on mount, reopening Filters, successful two-factor recovery via `resumeQueue()` and `ContributorApproval` refresh. Invalidate counts after single-photo changes and conflicts, then refresh visible options or reload on next open. Ignore late successes and errors using request sequence, country and session generation. Clear protected labels and options on access loss. Restore only after verification.
6. **Documentation at implementation.** Update `readme/docs/API.md`, `readme/docs/Admin.md`, `.ai/skills/admin-system/SKILL.md` and the dated entry under `readme/changelog/YYYY/MM/`. Document the country response keyed by ID and the ordered state array separately.

### When opening a dashboard selection

Use the same URL handling, defaults, badge, busy controls and draft comparison for the dashboard’s additional filters. Show those criteria as removable chips. Applying the regular form keeps them. One explicit exception applies to **Review this user** when a live contributor band is active. Explain that selecting the contributor replaces the band with User so the reviewer can finish their remaining photos. Removing User leaves the band cleared. Other criteria stay in place.

## Acceptance checks

| Test suite | Required cases |
| --- | --- |
| `tests/Feature/Admin/AdminVerificationTest.php` | Admin and superadmin success. Regular user and helper refused. Missing, malformed or nonexistent lookup country returns 422. Verify order, eligibility, empty lists and country isolation with missing and mismatched states. |
| `tests/Feature/Admin/AdminQueueTest.php` | Country alone, state without country, missing records, mismatched pair, combined filters and pagination. Verify global and contributor totals. Verify labels after the last match and distinguish zero local matches from an empty country. |
| `tests/js/reviewQueue.test.js` | Exercise both failure paths, late responses including A → B → A, clear during loading, two-factor recovery and bulk refresh. Assert draft isolation, same-user no-op, chip removal, disabled controls and the renamed clear action. Check URL round trips for all six fields and invalid links. |
| `tests/browser/adminQueue.mjs` | Mock both location endpoints and queue context. Record query parameters alongside paths. Apply Ireland and Cork, add User, reload, and verify the first queue request retains all three IDs. Remove User and confirm Cork remains. Review the final photo, reload, verify labels and zero counts, then clear all. |
