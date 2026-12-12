# Admin Users Panel — Improvement Proposal

**Status:** BUILT 2026-12-11 (bugs, filters, frontend). Detail panel still deferred. Originally a proposal, written 2026-12-11 against branch `admin/update-dashboard`; revised the same day after external review, with every review claim checked against the code and the local clone.

## Overview

`/admin/users` is where an admin looks up any account, changes trust, moderates usernames, grants the school-manager role and starts impersonation. It is one page (`AdminUsers.vue`), one row component (`UserRow.vue`), one controller (`AdminUsersController`) and the shared stats endpoint (`AdminStatsController`).

The panel works for finding one user by name. Its headline numbers are wrong, it can only filter by trust and flagged, and "pending" means four different things depending on where you look.

> **Every number in this document comes from the local database, which is an out-of-date and inaccurate copy of production.** Treat the counts and timings as illustrations of each bug, not as production figures. The bugs themselves are in the code and do not depend on the data. Re-measure on production before quoting any number or relying on a timing.

Scale, measured on the local clone: 10,097 users, 536,978 photos. 8,496 users (84%) have no photos. 4,824 (48%) have the account `verified` flag off. 34 usernames are flagged.

**Delivery:** one release containing the bug fixes and the filters. The detail panel is deferred. Nothing here needs a migration.

---

## The core fix: one definition of "pending"

Four counts exist today for the same idea:

| What is counted | Where | Photos |
|-----------------|-------|-------:|
| Public, `verified = VERIFIED (1)`, tagged | Users page Queue card (`AdminStatsController`) | 0 |
| Public, `verified < ADMIN_APPROVED (2)` | per-user pending count | 19,136 |
| Same, tagged | Approve All; the queue's own `total_pending` | 15,714 |
| Same, tagged, minus the queue's owner exclusions | **what the queue actually lists** | **13,875** (277 users) |

The queue list excludes user 5292 and users who set `prevent_others_tagging_my_photos`. Nothing else does, including the queue's own header total. So Approve All can approve photos the queue deliberately hides.

**Decision: the queue list is the source of truth.** Add one scope, `Photo::scopeAwaitingAdminReview()`, holding exactly the queue list's conditions, and use it in:

- the queue list and its `total_pending`
- the stats endpoint
- the per-user pending count, the `has_pending` filter and the pending sort
- Approve All — both the selection **and** the per-photo conditional update, which today rechecks only visibility and status

The user-5292 exclusion moves into the scope with its existing TODO. No queue UI change.

**Tests:** assert against the queue paginator's `total`, with fixtures for each excluded case and for status 0. The existing stats test only uses status-1 photos, which is why it passes while production shows 0.

---

## Bugs — all ship in this release

| # | Bug | Fix |
|---|-----|-----|
| 1 | Queue card shows 0 and Top Country is empty | The scope above |
| 2 | Per-user pending count includes untagged and excluded photos | The scope above |
| 3 | Approve All ignores the queue's exclusions | The scope above |
| 4 | `flagged=false` returns only flagged users (the string is truthy) | `$request->boolean('flagged')` |
| 5 | Pagination can repeat or skip users; 8,397 tie on `xp = 0` | `->orderBy('id', $sortDir)` as tiebreaker |
| 6 | Photo count is computed twice per row and each user's team is loaded and unused (`photosCount` global scope and `$with = ['team']` on `User`) | `withoutGlobalScope('photosCount')->without('team')` |
| 7 | A username change through `POST /settings/details` (`UsersController::details`) is never flagged, so it skips moderation. `ApiSettingsController` flags even when the value is unchanged | Flag in both handlers, only when the username actually changes |
| 8 | A flagged username cannot be cleared without renaming the user | "Mark reviewed" action, below |
| 9 | Approve All stops at 500 silently, its confirm dialog promises the full count, and it writes no audit row | See Approve All, below |
| 10 | Search responses can arrive out of order: an old one can replace newer rows, or clear the spinner while a newer request is running | Latest-request check, below |
| 11 | One shared busy flag disables every row | Per-row busy state |
| 12 | Clicking "User" sorts by joined date; "Joined" is not clickable; a dropdown duplicates the headers | Sortable "Joined" header; remove the dropdown |
| 13 | Search treats `%` and `_` as wildcards | Escape them |
| 14 | Nav shows the Users link to `helper`; the route guard and API refuse them | Hide the link for helpers. Queue access for helpers is decided in Part 3 |

### Mark reviewed

`POST /api/admin/users/{user}/username-reviewed` with body `{ username }` (superadmin). Clears `username_flagged` only if the stored username still equals the one sent, so a name the user changed in the meantime stays flagged. Returns 409 otherwise. Audited. No version column.

### Approve All

- Requires fresh proof (`AdminTwoFactor::ensureFresh`), like trust and impersonation. It publishes up to 500 photos to the public map in one click.
- The button and confirm dialog say **"Approve up to 500"** when the user has more.
- Response: `{ approved_count, remaining }`.
- Audit row: `user.photos_approved` with actor, target and approved count.

### Latest-request check

`fetchUsers` keeps a counter. A response is applied — rows **and** loading flag — only if it belongs to the latest request. The authorization reset in the axios interceptor bumps the same counter, so a response that was in flight when access was lost cannot put user data back on screen. This closes the gap left open in the 2FA work.

After a row action, keep the existing refetch of the current page. An action can change filter membership, order and page count; a refetch handles all three with no extra code.

---

## Filters

Server-side parameters on `GET /api/admin/users`, validated in a Form Request (replacing the inline validation in `index()`).

| Filter | Parameter | Source | Note |
|--------|-----------|--------|------|
| Role | `role=superadmin\|admin\|helper\|school_manager\|none` | Spatie roles | |
| Account verified | `verified=true\|false` | `users.verified` | **Not** "email verified". No badge in the table |
| Has photos | `has_photos=true\|false` | `has('photos')` | Soft-deleted photos do not count; card and filter use the same relationship |
| Has pending | `has_pending=true` | the scope | |
| Joined between | `joined_from`, `joined_to` | `users.created_at` | |
| Trust, Flagged | existing | | Flagged fixed (bug 4) |

Plus **sort by pending**.

Neither "no photos" nor "not verified" establishes abuse; the filters support investigation only.

**URL state:** structured filters, sort and page go in the query string so refresh and back work. The free-text search does **not**, because it may contain an email address and URLs are shared and logged.

**Stats cards** become user stats, each applying its filter when clicked: total users, new in 7 / 30 days, not verified, flagged usernames, users with pending photos (277 on this snapshot). Served by the existing 60-second cached stats endpoint. The Queue and Top Country cards leave this page.

### Endpoints

| Method | Route | Change | Auth |
|--------|-------|--------|------|
| GET | `/api/admin/users` | new filter and sort parameters | admin |
| GET | `/api/admin/stats` | queue numbers use the scope; adds user stats | admin |
| POST | `/api/admin/users/{user}/username-reviewed` | new | superadmin |
| POST | `/api/admin/users/{user}/approve-all` | fresh proof, `remaining`, audit | superadmin |

---

## Frontend, limited to what this release touches

- Keep the table on screen while loading; dim it instead of replacing it with "Loading users…".
- Show the user id in each row.
- A "Clear filters" link when any filter is active.
- Restyle the page to the app's dark-glass convention while the markup is open.

Dropped from the first draft as not worth the code: in-place row updates, filter chips, page-size selector, a mobile card layout, custom confirm dialogs.

---

## Performance

Measured on the local clone through the controller:

| Request | Time |
|---------|------|
| Default (joined, newest) | 16 ms |
| Search | 14 ms |
| Sort by XP | ~600 ms |
| Sort by photos | ~860 ms |

The XP sort uses its index; the cost is counting photos for the heaviest uploaders, three subqueries each because of bug 6. The photos sort must count for every user before ordering.

Fix bug 6 and stop. No stored counter. `users.verified` has no index; at 10,097 rows that does not matter. **Measure the new pending sort before shipping**, since the scope adds an owner check to a per-user subquery; optimise only if it is slow.

---

## Security and code quality

- The four superadmin-only routes move into one `middleware('admin:superadmin')` group (`IsAdmin` already accepts a role argument) and the inline role checks are removed.
- Emails stay visible to both `admin` and `superadmin`; account lookup is part of both roles.
- Rename `test_non_admin_gets_redirected` and `test_unauthenticated_gets_redirected`; they assert 403 and 401.
- No injection, mass-assignment or authorization bypass was found. Sort columns are whitelisted and writes are role-checked.

---

## Deferred

**User detail panel.** When built: identity, activity, review counts, teams, roles. Account history is a short, explicit list of account-management events (trust, role, username, photos approved) with a timestamp and label — never raw audit rows, which carry actor IPs, metadata and other admins' authentication events. No "view in queue" link until the queue page reads `user_id` from the URL; today it ignores the query string on mount.

**Out of scope:** bulk actions, suspending or deleting accounts, editing a user's email, CSV export, the verification queue page.

---

## Open Questions

1. **`helper` role and the queue** — decided in Part 3.
2. **Suspend or delete for empty accounts** — not in this work; raise it once the filters show what is there.

---

## Related Docs

| Document | Covers |
|----------|--------|
| **Admin.md** | Roles, admin routes, queue and user management |
| **AdminTwoFactor.md** | Proof rule, fresh-proof actions, audit log |

---

## Build notes (2026-12-11)

- Built as proposed. The owner check in `scopeAwaitingAdminReview()` is a plain `whereIn` subquery on `users`, not `whereHas('user')`: the `User` model's `photosCount` global scope puts `photos` inside that subquery, and MySQL refuses an `UPDATE photos` that reads `photos` in its own `WHERE`.
- Photos whose owner row is missing are excluded, as in the queue.
- The route guard no longer calls the two-factor status endpoint when only the query string changes.
- Nav hides both Users and Redis from helpers; both pages refuse them.
- Local timings after the build (local clone, not production): default 47 ms, sort by XP ~270 ms, by photos ~410 ms, by pending ~440 ms, `has_photos=false` ~975 ms. The last is the slowest path and has not been optimised.
- Browser-checked: page render, stat cards as filters, URL state across reload.

### Simplification pass (2026-12-11)

- `AdminController::getCountriesWithPhotos()` now uses the scope too, so the queue's country totals agree with its list. The unused `scopeOnlyFromUsersThatAllowTagging` is deleted.
- `has_photos` compares a count instead of using `EXISTS`; locally ~940 ms to ~60 ms (reviewer's measurement, local clone).
- Approve All awards admin XP once for the batch instead of once per photo, and loads only the columns it needs.
- `IsAdmin` returns `role_required` (not `forbidden`) when an admin lacks the route's role, so the frontend does not treat it as lost admin access.
- Frontend role checks go through one `hasRole` getter on the user store. `fetchStats` and `fetchPhotos` also ignore responses that started before access was lost.
- Left alone: the impersonation route keeps its own inline superadmin check; `by_verification` in the stats endpoint is read by nothing and is the bulk of that endpoint's uncached cost (~440 ms locally), but removing it changes the response and its tests.

### After the implementation review (2026-12-11)

Adopted:
- **Mark reviewed** compares the username byte for byte (`BINARY`, the column collation is case-insensitive) and requires the flag to be set. The audit row stores the name the admin submitted.
- **Username flag is written on its own** (`User::flagUsernameForReview()`), after the save, in both self-service handlers. With `save()` alone an already-flagged model does not write the flag, so a review landing mid-request left the new name unflagged.
- **Single-photo approve and edit-and-approve** in `AdminController` use the shared scope for their first-approval update. Editing an already-approved photo is unchanged.
- **Approve All** re-checks the target user in each update; the confirmation no longer promises an exact number.
- **List query:** `search=0` filters, empty `trust_filter` / `sort_by` / `sort_dir` fall back to defaults, an inverted joined range is a 422.
- **Frontend:** a failed load clears the rows and shows "Try again"; rows cannot be clicked while a load is in flight; row actions refetch the page the admin is on (also after a failure); an out-of-range page falls back to the last page; a stat card is only highlighted when exactly its filter is applied; the 30-day card count and its filter share a midnight boundary.

Not adopted, deliberately:
- **Back-button history for filter changes** (`router.replace` stays) and re-reading the URL on same-page navigation.
- **Refreshing stat cards after each action.** The stats are cached for 60 s server-side, so a refetch would mostly return the same numbers.

### UI pass (2026-12-12)

- The pending count is a button that opens the queue filtered to that user (sets the queue store's `user_id` filter, then routes to `/admin/queue`).
- Email sits under the username and the date is short ("8 May 2026"), so every column fits at 1280 px.
- Row actions confirm through one in-page dialog (`provide('confirm')` in `AdminUsers.vue`, `inject` in `UserRow.vue`) instead of `window.confirm`. Escape and a click outside cancel; focus lands on the confirm button.
- Active filters show as removable chips; the empty state offers "Clear filters"; paging is also at the top; sortable headers are buttons with `aria-sort`.
- Browser-checked on the local clone: layout, dialog open/cancel, chip removal, empty state, queue link. No action was confirmed, so no local data changed.
- Still not done: copy buttons, account-state badges, narrow-screen layout, the user detail panel.

### After the UI review, and the joined-period filter (2026-12-12)

- **Queue shortcut kept, made safe:** `showQueueForUser()` in the admin store resets the queue filters, sets `user_id` and drops any photos already loaded, so another user's photos cannot be acted on while (or if) the new list fails. Known limit: the queue's filters are not in its URL, so a reload shows the whole queue. That belongs to the queue follow-up.
- **Dialog kept, now a native `<dialog>`:** `showModal()` gives the focus trap, Escape and inert background. Cancel is first, so it has the focus on open. The window key handler and manual focus code are gone.
- **Loading table is `inert`** (keyboard as well as mouse).
- **URL values normalised once** (`fromUrl`): a repeated parameter is ignored, `1`/`0` become `true`/`false`.
- **`joined` filter:** `24h`, `7d`, `30d`, `90d`, `1y` (`ListUsersRequest::JOINED_PERIODS`), counted back from now. The "New, 30 days" card applies `joined=30d`, so the card count and the list use the same rolling boundary. `joined_from` / `joined_to` remain behind "Joined between…".
- **`has_pending` uses the count form** like `has_photos`. Mixing the EXISTS form with the count form took ~4.2 s locally for `has_photos=true&has_pending=true`; now ~0.35 s. `has_pending` alone went from ~0.11 s to ~0.39 s (local clone).

### After the branch review (2026-12-12)

Adopted:
- **Impersonation stop:** if the original account is gone or no longer a superadmin, the session is logged out and invalidated instead of staying signed in as the impersonated user.
- **Approve All:** photos with no `country_id` are left for individual review (the event requires one). XP and the audit row are written in a `finally`, so they cover what was approved even if a later photo's event throws.
- **Queue fetch:** latest-request check (`photosRequest`), and a failed load clears the photos. Empty state has "Clear filters". Approve toasts follow `approved`, not `success`.
- **Nav:** `isAdmin` is admin or superadmin (helpers are refused by every admin page); Horizon link is superadmin only.
- **Admin routes are lazy-loaded.** Main bundle 1,880 KB to 1,825 KB (593 to 578 KB gzipped).
- Smaller: Enter cannot submit a username edit twice; `trust_filter=all` in the URL is treated as no filter.

Not adopted: transactional batches / background jobs / progress bar for Approve All; splitting the controller, store and components; merging stats counts; new indexes without production query plans; a concurrency check on the admin rename; refreshing stat cards after each action.

Open, not part of this branch's fixes:
- **Two-factor verification reloads the page and drops the queue's user filter** (queue filters are not in its URL).
- **`openai-php/client` 0.10 to 0.22** is on the branch; the badge image generator and brand validator were not exercised.

### Leaderboard account details for superadmins (2026-12-12)

- `GET /api/leaderboard` adds an `account` object (`name`, `username`, `email`, `joined`, `verified`) to every entry when the viewer is a superadmin on the session guard who passes the two-factor check (`LeaderboardController::viewerMaySeeAccounts()`). It ignores the member's privacy settings and safeguarding masks; the public fields in the same entry are unchanged.
- Nobody else gets the key: guests, members, plain admins, bearer-token callers, or a superadmin without a valid proof when enforcement is on. Covered in `LeaderboardTest`.
- The response is not cached per request, so there is no shared cache to leak through. `LeaderboardList.vue` shows the line in amber with a "shown only to you" note.

### After the leaderboard review (2026-12-12)

- **Single approval of a photo with no country:** `verify()` returns 422 before the update; `updateDelete()` saves the tags and leaves the photo pending (`approved: false`). Before, the photo was marked approved and the event then threw.
- **Leaderboard query** drops the `photosCount` global scope (a photo count per entry that nothing read).
- **Superseded (see below):** restricting the account details to one configured user ID was first not adopted. A superadmin can already see the same fields for every user in the Users panel, so a second superadmin gains nothing from the leaderboard. Revisit if a superadmin role is ever given to someone who should not see emails.

### Owner-only leaderboard details (2026-12-12)

- `viewerMaySeeAccounts()` now also requires the viewer's ID to equal `config('auth.owner_id')` (`ADMIN_OWNER_ID` in `.env`). Unset means nobody sees the details.
- **Deploy step:** set `ADMIN_OWNER_ID` on production to the owner's user ID, then `php artisan config:cache`. Without it the feature is off.
- Tests: a second superadmin gets no `account`; an unset owner ID gives nobody `account`.

### Queue: saved-but-not-approved photo (2026-12-12)

- After "save edits", if the photo stays in the queue (no country), `AdminQueue.vue` re-reads its tags from the refreshed list. Before, the tags panel was left empty and a further edit could overwrite the saved tags.
- A refused approval shows the server's message (e.g. no country) instead of the generic one.
- Checked by reading the code and a build only; not reproduced in a browser (no local photo without a country).

### Owner ID removed (2026-12-12)

- `ADMIN_OWNER_ID` / `config('auth.owner_id')` removed at the owner's request. The leaderboard account details go to any superadmin on the session guard who passes the two-factor check, as first built. No deploy step is needed for it.
- Reason: a superadmin already sees the same fields in the Users panel, and the setting silently disabled the feature when unset.

