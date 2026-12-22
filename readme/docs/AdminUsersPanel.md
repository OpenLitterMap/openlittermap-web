# Admin Users Panel

## Overview

`/admin/users` is where an admin finds an account and a superadmin acts on it: change trust, approve a user's pending photos, moderate a username, grant the school-manager role, or view the site as that user.

| Piece | File |
|-------|------|
| Page | `resources/js/views/Admin/AdminUsers.vue` |
| Row | `resources/js/views/Admin/components/UserRow.vue` |
| Store | `resources/js/stores/adminUsers.js` |
| List and actions | `app/Http/Controllers/Admin/AdminUsersController.php` |
| List validation | `app/Http/Requests/Admin/ListUsersRequest.php` |
| Stat cards | `app/Http/Controllers/Admin/AdminStatsController.php` |

Access rules and the audit log are in `AdminTwoFactor.md`.

---

## One definition of "pending"

`Photo::scopeAwaitingAdminReview()` is the only definition of a photo waiting for admin review. A photo is pending when it is:

- public,
- not yet admin-approved,
- tagged (it has a summary), and
- owned by a user who allows others to tag their photos (`scopeOnlyFromUsersThatAllowTagging()`), and not user 5292.

Everything that counts or approves pending photos uses this scope: the queue list and its total, the pending review dashboard, country and state totals, the stat cards, each user's pending count, the `has_pending` filter, the pending sort, single approval and Approve All. Never write these conditions inline.

---

## Endpoints

| Method | Route | Purpose | Role |
|--------|-------|---------|------|
| GET | `/api/admin/users` | List, search, filter, sort | admin |
| GET | `/api/admin/stats` | Stat cards, cached for 60 seconds | admin |
| POST | `/api/admin/users/{user}/trust` | Turn trust on or off | superadmin |
| POST | `/api/admin/users/{user}/approve-all` | Approve the user's pending photos | superadmin |
| POST | `/api/admin/users/{user}/school-manager` | Grant or remove the role | superadmin |
| PATCH | `/api/admin/users/{user}/username` | Rename the user | superadmin |
| POST | `/api/admin/users/{user}/username-reviewed` | Accept a flagged username | superadmin |
| POST | `/api/admin/users/{user}/impersonate` | View the site as the user | superadmin |

The superadmin routes share one `admin:superadmin` route group. Every action writes an audit row.

---

## Listing users

### Filters

| Parameter | Values | Meaning |
|-----------|--------|---------|
| `search` | text | Matches name, username or email. `%` and `_` are literal |
| `trust_filter` | `trusted`, `untrusted` | |
| `role` | `superadmin`, `admin`, `helper`, `school_manager`, `none` | |
| `flagged` | `true` | Username waiting for review |
| `verified` | `true`, `false` | The account `verified` flag |
| `has_photos` | `true`, `false` | |
| `has_pending` | `true` | Has photos in the review queue |
| `joined` | `24h`, `7d`, `30d`, `90d`, `1y` | Joined within that period, counted back from now |
| `joined_from`, `joined_to` | dates | Joined between two dates |

### Sorting and paging

- `sort_by`: `created_at` (default), `photos_count`, `xp`, `pending_photos_count`. `sort_dir`: `asc` or `desc`.
- The user id is a tiebreaker, so pages never repeat or skip a user.
- `per_page` defaults to 25, with a maximum of 100.

### URL state

Filters, sort and page are kept in the page URL, so refresh and back work. The search text is not, because it may contain an email address.

### Stat cards

Total users, new in 7 and 30 days, not verified, flagged usernames, users with pending photos. Clicking a card applies its filter.

---

## Actions

### Trust

Sets whether the user's photos need review. It does not approve photos already waiting; use Approve All for that.

### Approve All

- Approves the user's pending photos, up to 500 per call, and fires `TagsVerifiedByAdmin` for each.
- Returns `{ approved_count, remaining }`. When more remain, the button says "Approve up to 500".
- Each photo is approved with a conditional update, so a photo is never approved twice.
- The admin's XP and the audit row are written even if a later photo fails, so they always match what was approved.

### Usernames

- When a user changes their own username, it is flagged for review.
- A superadmin either renames the user or marks the name as reviewed. Both clear the flag.
- Marking as reviewed clears the flag and leaves the name as it is.

### School manager

Grants or removes the `school_manager` role. Granting gives the user one team to create and sends the invite email.

### Impersonation

View only. See `AdminTwoFactor.md`.

---

## Frontend behaviour

- The table stays on screen, dimmed and inert, while a new page loads.
- Only the latest request's response is applied, so a slow search cannot overwrite a newer one.
- Each row has its own busy state. After an action the current page is fetched again.
- Actions are confirmed in one native `<dialog>`.
- Active filters show as removable chips, and an empty result offers "Clear filters".
- The pending count on a row opens the review queue filtered to that user (`/admin/queue?user_id=…`). If the contributor’s queue has already cleared, the reviewer sees a notice and the oldest pending photo overall, if one remains.
- When admin access is lost, the store is cleared so no user data stays on screen.

---

## Leaderboard account details

`GET /api/leaderboard` adds an `account` object (`name`, `username`, `email`, `joined`, `verified`) to each entry for a superadmin signed in on the web who passes the two-factor check. Nobody else receives it, and that response is sent with `Cache-Control: no-store`. Never add account fields to the public entry shape.

---

## Tests

| File | Covers |
|------|--------|
| `AdminUsersTest.php` | List, filters, sorting, paging |
| `AdminTrustTest.php` | Trust, Approve All |
| `AdminUsernameModerationTest.php` | Flagging, rename, mark reviewed |
| `AdminStatsTest.php` | Stat cards |
| `AdminImpersonateTest.php` | Impersonation |
| `LeaderboardTest.php` | Account details for superadmins |

---

## Related docs

| Document | Covers |
|----------|--------|
| **Admin.md** | Roles, admin routes, the review queue |
| **AdminTwoFactor.md** | Access rules, impersonation, audit log |
| **API.md** | Request and response shapes |
