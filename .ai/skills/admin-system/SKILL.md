---
name: admin-system
description: AdminController, photo approval, tag editing, deletion, MetricsService integration, admin middleware, verification queue, and admin XP.
---

# Admin System

Admin photo review: approve, edit tags, delete. Quality gate between user submissions and public data.

## Key Files

### Backend — Photo Review (Phase 1–2)
- `app/Http/Controllers/AdminController.php` — verify, destroy, updateDelete, getCountriesWithPhotos, getStatesWithPhotos
- `app/Http/Controllers/Admin/AdminQueueController.php` — Paginated queue endpoint with filters + tag transform (`GET /api/admin/photos`)
- `app/Http/Controllers/Admin/AdminReviewOverviewController.php` — One snapshot for the pending review dashboard
- `app/Http/Requests/Admin/AdminReviewRequest.php` and `app/Services/Admin/AdminReviewFilters.php` — Shared validation, selection and labels for the queue and dashboard
- `app/Http/Controllers/Admin/AdminResetTagsController.php` — Reset tags on a photo: reverse metrics, delete PhotoTags, reset state to unverified
- `app/Http/Middleware/IsAdmin.php` — checks `hasRole('admin')` or `hasRole('superadmin')` on web guard
- `app/Events/TagsVerifiedByAdmin.php` — event with full constructor (photo_id, user_id, country_id, state_id, city_id, team_id)
- `app/Actions/Tags/AddTagsToPhotoAction.php` — v5 tag pipeline (creates PhotoTags, summary, XP)
- `app/Services/Metrics/MetricsService.php` — `deletePhoto()` for metric reversal before soft delete
- `app/Helpers/helpers.php` — `rewardXpToAdmin()`, `logAdminAction()`

### Backend — User Management, Stats, Username Moderation (Phase 3)
- `app/Http/Controllers/Admin/AdminStatsController.php` — Dashboard stats (cached 60s): queue totals, by-verification, by-country, user counts, flagged usernames
- `app/Http/Controllers/Admin/AdminUsersController.php` — 4 methods: index (list/search/filter), trust (toggle), approveAll (bulk), updateUsername (moderation)
- `app/Http/Requests/Admin/UpdateUsernameRequest.php` — Validation: 3–30 chars, alphanumeric + hyphens, unique. Superadmin auth gate.
- `app/Mail/SchoolManagerInvite.php` — Queued email sent when `school_manager` role is granted via `toggleSchoolManager()`

### Frontend
- `resources/js/stores/adminQueue.js` handles photo review and location filters. `adminApprovals.js` handles contributor approvals and `adminUsers.js` handles the Users panel.
- `resources/js/views/Admin/AdminQueue.vue` coordinates the dashboard, contributor grid and photo editor.
- `resources/js/views/Admin/AdminUsers.vue` — User management page (stats cards, search, filters, table)
- `resources/js/views/Admin/components/AdminQueueHeader.vue` — Header bar with pending count, navigation and inline Approve photo, Delete photo and Reset tags actions
- `resources/js/views/Admin/components/ReviewShortcuts.vue` — Keyboard guide opened with ? in verification. Keep it in sync with AdminQueue key handlers.
- `resources/js/components/Review/QueuePhotoViewer.vue` — Fit, zoom, pan and adjustable magnifier (M or Z). Keep lens settings local to the mounted queue. While the lens is active, wheel input changes magnification and Shift + wheel changes size. Both use the same bounds as the buttons.
- `resources/js/views/Admin/components/AdminQueueFilters.vue` — Filter popover for country, dependent state, photo ID, user ID and inclusive UTC dates
- `resources/js/views/Admin/components/ContributorApproval.vue` — Superadmin preview, confirmation, progress and email status
- `resources/js/composables/useReviewDrafts.js` — Per-photo drafts, revision conflicts and submission guards
- `resources/js/views/Admin/components/UserRow.vue` — Trust toggle, photo approval (up to 500 per click, no trust change or email) and username editor for superadmins

### Tests and reference
- `tests/Feature/Admin/` covers permissions, review, recovery, mail and user management.
- `npm test` exercises queue actions, draft conflicts, tag selection, polling and map links.
- After building, `node tests/browser/adminQueue.mjs` checks the desktop layout, focus and magnifier with mocked data.
- See `readme/docs/Admin.md` and the admin section of `readme/docs/API.md` for operations and request formats.

## Invariants

1. **Approve requires non-null summary.** A photo that lost its tags returns 409 for queue writes and 422 for a legacy approval.
2. **Approve is atomic and idempotent.** `WHERE is_public = true AND verified < ADMIN_APPROVED`. Second approve matches 0 rows, no event fires, no XP awarded.
3. **School photos excluded.** `is_public = false` photos never enter admin queue. The `WHERE is_public = true` condition enforces this.
4. **MetricsService before soft delete.** `deletePhoto()` runs BEFORE `$photo->delete()`. If it throws, delete is aborted.
5. **Soft delete only.** `$photo->delete()` uses SoftDeletes trait. No hard deletes.
6. **Full event constructor.** `TagsVerifiedByAdmin` needs all 6 args: photo_id, user_id, country_id, state_id, city_id, team_id.
7. **No S3 deletion on approve.** Photos remain viewable after approval. S3 cleanup is deferred (Phase 2).
8. **Admin XP is conditional.** `rewardXpToAdmin()` only called when an action actually changed state (row updated).
9. **Tag edits use DB::transaction.** Delete existing PhotoTags + `AddTagsToPhotoAction::run()` + approve, all atomic.
10. **Admin middleware uses web guard.** `Auth::user()` (default = web). Admin feature tests sign in with `actingAsAdmin($user)` (base `TestCase`), which also seeds a valid two-factor proof.
11. **One definition of "pending".** `Photo::scopeAwaitingAdminReview()` holds the queue's conditions (public, `verified < ADMIN_APPROVED`, tagged, owner allows tagging). The queue list, stats, per-user pending counts, Approve All and single approve all use it. Never write those conditions inline; the WHERE snippets under Patterns show the idea, the scope is the code. Factory state: `Photo::factory()->awaitingAdminReview()`.
12. **Helpers reach no admin page.** `IsAdmin` admits `admin` and `superadmin` only; superadmin-only routes use `admin:superadmin`. The nav follows the same rule. HomeController and the Vue admin guard redirect guests and non-admins to `/` without a login prompt. Keep JSON denials and two-factor challenges on the API.
13. **Users list.** `GET /api/admin/users` is validated by `ListUsersRequest` (role, verified, has_photos, has_pending, `joined` period, joined range, sort incl. pending). `POST /api/admin/users/{user}/username-reviewed` clears the flag (superadmin only, no request body).
14. **Frontend stores.** `adminUsers.js` and `adminQueue.js` each apply only the latest list response. A failed load clears the rows. Use `approved` to decide whether to show an approval toast.
15. **Docs.** `readme/docs/Admin.md`, `AdminTwoFactor.md`, `AdminUsersPanel.md` are tracked. Known gaps and production specifics go only in the gitignored `readme/docs/AdminLocal.md` (see `AGENTS.md` → Admin Docs).

**Impersonation is view only.** `ObserveOnlyWhileImpersonating` (api middleware group) refuses every non-read request while `impersonating_from` is in the session, except stop and logout. A GET that acts rather than reads (the profile data export) goes in its `NOT_READS` list. Do not add per-controller impersonation checks.

## Patterns

### Queue and single-photo review

- Use `Photo::awaitingAdminReview()` for the queue, country, state and contributor counts. Order by `created_at`, then `id`. Apply the end date as an exclusive bound at the following midnight.
- `AdminQueueController` returns the reviewer ID, photo coordinates, full contributor backlog count, hydrated tags and two revisions. Use `revision` for individual actions and whole-user previews. Use `page_revision` for selected photos only. A null `page_revision` excludes the photo from grid approval. Superadmins filtering by contributor also get the latest confirmed `approval_run`.
- `AdminReviewRequest` validates shared queue and overview filters. `AdminReviewFilters` applies them before pagination and returns `filter_context` labels on empty pages. The state must belong to the selected country.
- Keep `filters` (applied, reflected in the URL) separate from `filterForm` (draft). Review this user and Remove user filter only change User. Recheck location options on reopening Filters, two-factor recovery and bulk refresh.
- After a review empties the filtered contributor queue, remove only User and fetch page one. Keep completed run status separate from approval eligibility. A successful empty User link or form lookup clears all filters and opens the global queue once. Empty dashboard selections retain all filters, including User. Preserve filters on errors and during running or paused reviews.
- Pass the original revision on approve, edit, reset and delete. Use `ReviewTags::lockForAdmin()` inside the write transaction. Refresh after 409 and keep the draft unless the response code is `photo_left_queue`. Never infer removal from pagination.
- Validate a full replacement with `ReviewTagReplacement` before deleting any tags. Regenerate the summary and approve inside one transaction. See `AdminController::updateDelete()`.
- Delete reverses processed metrics under lock before soft deletion. Reset also clears derived tag counts and the result string.

### Contributor review

`PhotoApprovalController` and `PhotoApprovalService` manage `/api/admin/users/{user}/photo-approvals` for superadmins. For `POST /page`, send 1–20 selected IDs with each `page_revision` as `revision` and the current filters. `ApproveReviewBatch` rechecks eligibility and revisions under lock. Page approval leaves trust unchanged and sends no email.

For whole-user approval, preview covers the complete eligible backlog across countries, including deselected photos, for ten minutes. Confirmation starts a versioned run. `ProcessPhotoApprovals` rechecks at most 100 photos per transaction. Trust starts with the first approval. `SendPhotoApprovalEmail` reports the actual approved count once. Only a confirmed failure can be retried.

Poll running reviews and queued or sending mail every five seconds while visible. The scheduler checks stalled runs every minute. Each recovery restarts the three-minute inactivity window. See [operations and recovery](../../../readme/docs/Admin.md#operations-and-recovery).

### Stats endpoint pattern
```php
// GET /api/admin/stats — AdminStatsController (cached 60s)
Cache::remember('admin:dashboard:stats', 60, function () {
    // queue_total: is_public=true, verified=VERIFIED, summary NOT NULL
    // total_users, users_today, flagged_usernames
});
```

### User list endpoint pattern
```php
// GET /api/admin/users — AdminUsersController@index
User::query()
    ->withCount('photos')
    ->with('roles:id,name')
    ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
        $q->where('name', 'LIKE', "%{$search}%")
          ->orWhere('username', 'LIKE', "%{$search}%")
          ->orWhere('email', 'LIKE', "%{$search}%");
    }))
    ->when($trustFilter === 'trusted', fn ($q) => $q->where('verification_required', false))
    ->when($trustFilter === 'untrusted', fn ($q) => $q->where('verification_required', true))
    ->when($flagged, fn ($q) => $q->where('username_flagged', true))
    ->orderBy($sortBy, $sortDir)
    ->paginate($perPage);
// Response includes pending_photos count per user (is_public=true, verified < ADMIN_APPROVED)
```

### Trust toggle pattern
```php
// POST /api/admin/users/{user}/trust — superadmin only
// Sets verification_required = !trusted
// Does NOT retroactively approve existing photos
// No logAdminAction() — schema needs target_type for user-target actions
```

### Approve-all pattern
```php
// POST /api/admin/users/{user}/approve-all — superadmin only, max 500
// Same atomic WHERE as verify(): is_public=true AND verified < ADMIN_APPROVED
// Fires TagsVerifiedByAdmin per photo + rewardXpToAdmin()
```

### Username moderation pattern
```php
// PATCH /api/admin/users/{user}/username — superadmin only
// UpdateUsernameRequest: 3-30 chars, alphanumeric + hyphens, unique
// Clears username_flagged after edit
// username_flagged set to true when user self-changes username (in ApiSettingsController)
```

## Tag management

- Superadmins use `/admin/tags` to inspect the live catalogue, review missing links and view migration history. `TagCatalogue` combines current data with `config/tag_migrations.php`.
- `TagMigrationService` previews the exact scope, projects whole-photo XP and binds confirmation to the reviewer and data. Samples include five verified public photos per page and exclude placeholder images.
- Only local previews can queue `RunTagMigration` on the dedicated `tag-migrations` worker. Reload that worker after recommendation changes. Check the report before retrying an interrupted run.
- Follow `readme/docs/PostTagMigrationClean.md` for execution and record verified local runs in `readme/audit/RemainingTagMigrations.md`.

## Routes

All under `/api/admin/` prefix with `admin` middleware:

### Photo review (admin + superadmin)

| Method | Route | Controller Method |
|--------|-------|-------------------|
| GET | `/api/admin/review-overview` | `AdminReviewOverviewController` (dashboard) |
| GET | `/api/admin/photos` | `AdminQueueController` (paginated queue) |
| POST | `/api/admin/users/{user}/photo-approvals/page` | `PhotoApprovalController@approvePage` (superadmin) |
| POST | `/api/admin/verify` | `AdminController@verify` |
| POST | `/api/admin/destroy` | `AdminController@destroy` |
| POST | `/api/admin/contentsupdatedelete` | `AdminController@updateDelete` |
| POST | `/api/admin/reset-tags` | `AdminResetTagsController` (reset to unverified) |
| GET | `/api/admin/get-countries-with-photos` | `AdminController@getCountriesWithPhotos` |
| GET | `/api/admin/get-states-with-photos` | `AdminController@getStatesWithPhotos` |

### Pending review dashboard

`GET /api/admin/review-overview` uses admin middleware and `AdminReviewFilters`. `/admin/queue` opens `ReviewOverview.vue` without fetching photos or tags. Search and sort all matching contributors in the browser. Use `include_total=0` when the worldwide count is already known. Keep editor shortcuts suspended on the dashboard and grid.

Choosing a contributor loads their oldest 20 matching photos in `ContributorGrid.vue`. Preserve unchecked IDs across grid refreshes. Browser Back returns from editor to grid to dashboard, preserving drafts, country, search and sort. Use the server’s UTC age labels and bounds, global contributor bands and filtered match totals. The oldest age group has a null `date_from`. Browsing changes no applied filters until the reviewer opens a selection. Allow browsing during bulk approval and disable review actions. Distinguish null upload dates from dates after today. Match unknown location rows using `missing_location=country` or `missing_location=state` within the selected country, including mismatched states.

### Dashboard stats (admin + superadmin)

| Method | Route | Controller Method |
|--------|-------|-------------------|
| GET | `/api/admin/stats` | `AdminStatsController` (cached 60s) |

### User management

| Method | Route | Controller Method | Auth |
|--------|-------|-------------------|------|
| GET | `/api/admin/users` | `AdminUsersController@index` | admin |
| POST | `/api/admin/users/{user}/trust` | `AdminUsersController@trust` | superadmin |
| POST | `/api/admin/users/{user}/approve-all` | `AdminUsersController@approveAll` | superadmin |
| PATCH | `/api/admin/users/{user}/username` | `AdminUsersController@updateUsername` | superadmin |
| POST | `/api/admin/users/{user}/school-manager` | `AdminUsersController@toggleSchoolManager` | superadmin |

### Deprecated routes (return 410 Gone)

| Route | Was | Replaced by |
|-------|-----|-------------|
| `/api/admin/verify-tags-as-correct` | `VerifyImageWithTagsController` | `AdminController::verify()` |
| `/api/admin/find-photo-by-id` | `FindPhotoByIdController` | `AdminQueueController` |
| `/api/admin/get-next-image-to-verify` | `GetNextImageToVerifyController` | `AdminQueueController` |
| `/api/admin/go-back-one` | `GoBackOnePhotoController` | `AdminQueueController` |

### Frontend routes

| Path | Component | Purpose |
|------|-----------|---------|
| `/admin` | Redirect | Open the review queue for admins and superadmins |
| `/admin/queue` | `AdminQueue.vue` | Photo review queue and pending review dashboard |
| `/admin/users` | `AdminUsers.vue` | User management + username moderation |
| `/admin/tags` | `AdminTags.vue` | Tag catalogue, previews and migration history (superadmin) |
| `/admin/redis/:userId?` | `Redis.vue` | Redis analytics |

## Roles (Spatie, web guard)

| ID | Role | Access |
|----|------|--------|
| 1 | `superadmin` | All admin actions + trust management + username moderation + Horizon |
| 2 | `admin` | Photo review (approve, edit, delete) + user list + stats |
| 3 | `helper` | No admin pages (legacy bounding box annotation role) |

### Superadmin-only actions
- Toggle user trust (`POST /api/admin/users/{user}/trust`)
- Accept selected photos or review the full backlog from the queue (`/api/admin/users/{user}/photo-approvals`)
- Approve up to 500 photos per click from Users (`POST /api/admin/users/{user}/approve-all`)
- Moderate usernames (`PATCH /api/admin/users/{user}/username`)
- View Horizon dashboard

## Common Mistakes

- **Using `auth:api` guard in tests.** Admin middleware uses default (web) guard. Use `actingAs($user)` with no guard argument.
- **Forgetting `/api` prefix.** Routes are in `routes/api.php` which adds `/api` prefix. Use `/api/admin/verify`, not `/admin/verify`.
- **Firing event for no-op approve.** Only fire `TagsVerifiedByAdmin` when `$affected > 0`.
- **Hard deleting photos.** Always `$photo->delete()` (soft delete). Never `$photo->forceDelete()`.
- **Skipping MetricsService on delete.** Must call `deletePhoto()` before soft delete if `processed_at` is set.
- **Using AddTagsTrait.** Deleted (zero consumers after BoundingBoxController retirement). Use `AddTagsToPhotoAction::run()` (v5 action in `App\Actions\Tags`). `CalculateTagsDifferenceAction` also deleted — was only used by AddTagsTrait.
- **Approving school photos.** `is_public = false` photos are excluded by the atomic WHERE. Don't add special handling.

## Common Mistakes (Queue)

- **Using `$photo->toArray()` for queue response.** The Location model's `updatedAtDiffForHumans` accessor crashes on null `updated_at`. Build the response array manually.
- **Forgetting `whereNotNull('summary')` in queue query.** Untagged photos must not appear in the admin queue.
- **Not capping `per_page`.** Always `min($request->per_page, 50)` to prevent abuse.

## Common Mistakes (User Management)

- **Allowing admin (not superadmin) to toggle trust.** Trust, approve-all, and username moderation are superadmin-only. Check `hasRole('superadmin')`.
- **Expecting trust to auto-approve.** `trust()` sets `verification_required` but does NOT approve existing photos. Use `approveAll()` separately.
- **Forgetting `username_flagged` lifecycle.** User self-change → flagged=true. Superadmin edit → flagged=false. The flag drives the `/api/admin/users?flagged=true` filter.
- **Username validation.** Via `UpdateUsernameRequest`: 3–30 chars, `/^[a-zA-Z0-9-]+$/`, unique. Don't duplicate validation in controller.
- **Stats cache key.** `admin:dashboard:stats` — 60s TTL. Don't forget to invalidate if adding manual cache busting.

## Phase Status

- **Phase 1:** COMPLETE — 4 deprecated controllers retired (410), AdminResetTagsController v5-fixed
- **Phase 2:** COMPLETE — Queue endpoint (`AdminQueueController`) + Queue UI (`AdminQueue.vue` with filters, tag editing, approve/edit/delete). Reuses existing tagging components.
- **Phase 3:** COMPLETE — User management (`AdminUsersController`: list/search/filter, trust toggle, approve-all, username moderation, school manager toggle + invite email), dashboard stats (`AdminStatsController`), username flagging system.
- **Bbox pipeline:** RETIRED — `BoundingBoxController` returns 410 Gone on all 5 endpoints (`/api/bbox/*`). Was entirely v4 with broken `TagsVerifiedByAdmin` signature. Routes left wired for clean 410 responses.
- **Facilitator Queue:** COMPLETE — Parallel system for school team teachers. Team-scoped three-panel layout. Shares QueuePhotoViewer, UnifiedTagSearch and ActiveTagsList. See `readme/docs/Teams.md` and `teams-safeguarding` skill. Key differences from admin queue: status filter (pending/approved/all) instead of country filter, Revoke replaces Reset, member stats tab, safeguarding pseudonyms.
- **Phase 4:** Future — AI pre-tagging, multi-admin claim queue, confidence scoring, batch approve endpoint, permission-granular access
