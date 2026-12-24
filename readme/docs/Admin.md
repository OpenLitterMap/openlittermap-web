# OpenLitterMap v5 — Admin System

## Overview

Admins review photos from untrusted users, edit/approve tags, delete bad uploads, and manage user trust levels. The admin system is the quality gate between user submissions and public data.

The queue uses conditional updates for individual reviews and allows one active bulk review per contributor. Superadmins can [trust a contributor and approve their backlog](#contributor-approval) from the queue.

---

## Roles & Permissions

Uses Spatie Laravel Permission 6 on `web` guard.

### Existing roles

| ID | Role | Access level |
|----|------|-------------|
| 1 | `superadmin` | Full access — all admin actions + trust management + Horizon |
| 2 | `admin` | Photo review — approve, edit tags, delete |
| 3 | `helper` | No admin pages — holds the `update tags` permission only; the admin middleware and nav admit `admin` and `superadmin` |

### Existing permissions

| ID | Permission | Granted to |
|----|-----------|------------|
| 1 | `update tags` | superadmin, admin, helper |
| 2 | `create boxes` | superadmin, admin |
| 3 | `update boxes` | superadmin, admin, helper |
| 4 | `view horizon` | superadmin |
| 5 | `verify boxes` | superadmin, admin |

### New permissions needed (Phase 2)

| Permission | Granted to | Purpose |
|-----------|------------|---------|
| `approve photos` | superadmin, admin | Approve photos in queue |
| `delete photos` | superadmin, admin | Delete photos from queue |
| `manage user trust` | superadmin | Toggle `verification_required` on users |

**Phase 1:** Continue using the existing `admin` middleware (checks `hasRole('admin')` or `hasRole('superadmin')`). Permission-granular access is Phase 2.

### Authorization boundaries

Opening `/admin` takes admins and superadmins to `/admin/queue`. Guests and everyone without either role go straight to `/` from any admin page. The redirect skips the login dialog and leaves no admin destination for a later sign-in. Admin API calls retain their JSON access checks and two-factor challenges.

- Admins **cannot** view or act on school team photos (`is_public = false`). School photos go through teacher approval via the **Facilitator Queue** — a parallel 3-panel UI with the same tagging components, scoped to the teacher's team. See `readme/docs/Teams.md` → Facilitator Queue.
- Admins **can** re-edit tags on already-approved photos (re-triggers MetricsService via fingerprint delta).
- Admins **can** delete any photo (including approved), but MetricsService reversal runs first.

---

## Verification State Machine

### VerificationStatus enum values

| Value | Name | Meaning | Who sets it |
|-------|------|---------|-------------|
| 0 | `UNVERIFIED` | Uploaded, no tags yet | System (on upload) |
| 1 | `VERIFIED` | Tagged by user | `AddTagsToPhotoAction` |
| 2 | `ADMIN_APPROVED` | Verified by admin, trusted user, or teacher | Admin/trusted auto-verify/teacher |
| 3 | `BBOX_APPLIED` | Bounding boxes drawn | OpenLitterAI pipeline |
| 4 | `BBOX_VERIFIED` | Bounding boxes verified | Admin |
| 5 | `AI_READY` | Ready for model training | Admin |

### Allowed transitions (admin actions)

```
UNVERIFIED (0) ── approve ───→ ADMIN_APPROVED (2)  (untrusted non-school user tagged photo)
VERIFIED (1) ──── approve ───→ ADMIN_APPROVED (2)  (school student tagged photo)
UNVERIFIED (0) ── edit+approve → ADMIN_APPROVED (2)
VERIFIED (1) ──── edit+approve → ADMIN_APPROVED (2)
any status ─── delete ──────→ soft deleted (deleted_at set)
ADMIN_APPROVED+ ── edit tags ──→ ADMIN_APPROVED (stays, re-processed via delta)
```

Tagged community photos can remain at `UNVERIFIED` until approval. School photos awaiting a teacher are private and stay out of the admin queue, even for trusted contributors.

### Prohibited

- `is_public = false` photos **never** enter the admin queue
- Photos with `summary IS NULL` (untagged) cannot be approved — admin must add tags first

### Relationship to `processed_at`

| State | `verified` | `processed_at` | In metrics? |
|-------|-----------|----------------|-------------|
| Community upload | 0 | set by upload processing | Upload XP |
| Tagged community photo awaiting review | 0 or 1 | set by metrics processing | Includes tag credit |
| Private school submission | 1 | null | Deferred until teacher approval |
| Admin approved | 2 | set by MetricsService | Yes |
| Admin re-edited tags | 2 | fingerprint checked | Yes, corrected by delta |
| Soft deleted | any | cleared by MetricsService | No, reversed |

## v5 Admin Features

### Tag management

Superadmins can open **Tags** in the admin menu at `/admin/tags`. **Needs attention** groups observations without a catalogue link by source object. Filter by category or status and inspect the full impact across categories. **Catalogue** shows active links, permitted types and usage. **Migration history** includes earlier recorded retirements and reports for web runs.

Select a column heading to sort, then select it again to reverse the order. On phones, use **Sort by** and the direction arrow. Each tab keeps its sort order until the page reloads. By default, **Needs attention** shows the most broken records first, **Catalogue** shows the most records first and **Migration history** shows the newest entries first.

Preview shows the mapping and affected record, photo and item counts. It reports how many photos have other tags, how many stored photo scores would change and the net XP difference after rebuilding summaries. Browse five verified public photos at a time with the previous and next arrows. Select a thumbnail to compare the original and proposed tags, quantities, pickup status and photo XP. Image files, visibility and verification stay unchanged. **View report** shows committed counts for completed runs and keeps the technical log available separately. After a passing local preview, **Update Tags** queues the displayed mapping. It updates SQL summaries, XP and processed snapshots while leaving Redis metrics unchanged.

In **Needs attention**, the **Category** column includes categories added for future tagging, marked **(new)**, and shows category moves with an arrow. Search and category filters include these destinations. Adding a category leaves the broken record count unchanged.

For `straws → straw`, the row shows `softdrinks, marine, alcohol (new)`. **Records by category** shows which destination links already exist and which will be created. **Apply** adds the missing marine and alcohol links and updates all straw records in one job. Softdrinks and marine observations keep their categories. Alcohol becomes available for future tagging.

For `food/crisp_small` and `food/crisp_large`, the recommendations are `crisp_packet + small` and `crisp_packet + large`. Each **Apply** enables the matching size on food crisp packets if needed. Packets with no recorded size stay untyped.

**Repair link** restores missing catalogue links. For `bag`, **Apply** restores missing Marine links, makes the same object available in Other and leaves existing Food observations and saved quick tags alone.

When a repair changes the object, the preview shows both labels. The Industrial oil repair moves only unlinked `oil` observations to `oil_container`. Both objects remain available for new tags. See the [ordered migration register](../audit/RemainingTagMigrations.md#production-rehearsal-order) for the exact commands and their local results.

The approved move from `other/bagsLitter` to `civic/bags_litter` adds 9 XP per bag. **Preview move** shows the projected total after rescoring the affected photos. The destination is locked. Both Civic and Other remain available for new `bags_litter` tags.

Object replacements use the recommendation marked Ready or Resume. **Preview move** compares the **Old tag** on the left with the **New tag** on the right. For eligible moves, select **Change destination** to edit the category, object and optional type, then click **Preview selection**. Confirm the exact destination for a custom move. Only observations in the listed source category move. Interrupted moves resume with their recorded destination.

Held mappings stay visible for review. The web action runs one migration at a time in the local environment. Staging and production provide previews only. The admin action log records confirmation and outcome with the run ID. See [running a local tag migration](PostTagMigrationClean.md#local-admin-interface).

### 1. Photo review queue

Open `/admin/queue` for the pending review dashboard. Filter by username or user ID, then select a contributor to load their first 20 matching photos. Select a country first to narrow the contributor list. The **Review** button opens the entire selection. Direct links with filters still open the editor. Use `/admin/queue?review=all` for the unfiltered editor.

In the editor, use the toolbar to filter by country, state or region, photo ID, user ID and inclusive UTC dates. The queue uses `Photo::awaitingAdminReview()` ordered by creation time and ID. The photo ID opens the map in another tab. The contributor panel above the tag editor shows their full backlog across all filters.

Select **Country** to load **State / region**, then **Apply** to start at the first matching photo. Location counts cover the full pending backlog for each location. **All states** also includes photos with missing or mismatched states. Changing country clears the draft state. An empty selection stays visible with zero pending, even after reload.

**Review this user** applies the photo owner immediately while preserving the other applied filters. The toolbar’s User chip removes just that person. Both actions replace the draft User ID and leave other form edits untouched. Selecting the same user again keeps your place. **Clear all filters** resets the entire selection. The URL keeps all applied filters so reloading opens page one of the same selection. Save photo edits before reloading.

After approval, saving and approving, resetting tags, deleting a photo or finishing a bulk review, the queue checks for remaining matches. When a contributor selected from the dashboard has no matches left, the dashboard reopens with the selected country where available. For other selections, the queue removes User and loads the oldest photo matching the other filters. A completed bulk review keeps its status and email controls until dismissed or the selection changes. If you open a user link or apply a User filter and the lookup succeeds with no matches, the queue clears all filters, updates the URL and loads the oldest pending photo overall. An empty global queue stays empty. Failed requests, invalid filters and running or paused bulk reviews keep the original selection.

Press **?** or click **?** next to the zoom controls for the keyboard guide. Close it with **?**, **Esc** or **Close**. Review shortcuts pause inside the guide and while typing.

Press **M** or **Z**, or click the magnifying glass beside Fit to magnify the area under the pointer. The lens starts at 180 px and 2×. Scroll over the photo to change lens magnification (1.5–6×). Hold **Shift** while scrolling to change the lens size (100–320 px). Scroll up to increase or down to decrease. With the magnifier off, scrolling zooms the photo. The queue keeps these settings as you move between photos. Press either key again to return to regular viewing.

The toolbar shows **Approve photo** (A), **Delete photo** (D) and **Reset tags** (R) side by side. Delete and reset ask for confirmation. Editing changes **Approve photo** to **Save & approve** (E) and adds **Discard draft**. Use **J** or **←** for the previous photo, **K**, **S** or **→** for the next, and **/** to focus tag search.

Individual approvals, saving edits and starting or confirming a bulk approval require a loaded photo. If the image fails, **Retry** refreshes the current page and looks for the same photo ID so it can load a new image URL. **Skip** advances to the next photo. On phones, **Hide tags** gives the photo more space.

Review keeps the selected photo ID across refreshes, revision conflicts and failed requests. After two-factor verification, the same filters stay applied even if no photos match. If that ID disappears and other photos remain, choose **Continue review** before acting on another photo.

The footer lists unsaved drafts by photo ID. Selecting one outside the current page temporarily narrows the applied filters to that photo ID. The URL, contributor review and filter form stay intact. Saving or choosing **Clear photo filter** returns to the previous page. If the photo has left the queue, you can discard its draft. Drafts live only in memory. Leaving or reloading prompts while edits remain. The session counts individual actions, so saving and approving a photo counts as both an edit and an approval. Skipped counts successful moves forward. Bulk runs report their own totals.

Remove a filter from the footer to keep the other applied filters. Removing a country also removes the associated state. The toolbar opens filters on demand. The photo fits the remaining height alongside a separately scrolling tag list. The editor loads the catalogue alongside the first photo page. Opening Filters fetches country and state counts. If the catalogue fails, **Retry** reloads just the catalogue. An unknown type shows its saved ID. Correct or remove unresolved tags before approving the photo. Tag search preserves the category and object type for matches with the same name. The editor limits new quantities to 100. Older counts above 100 can be reduced one at a time or left unchanged.

Approve, save, delete and reset include the selected photo’s `revision`. A changed revision keeps the draft for comparison and blocks submission. **Discard draft** loads the server version. **Keep my draft** resumes editing and requires a separate save to replace the tags. Another revision change prompts again. When the server returns 409 with `code: "photo_left_queue"`, the queue warns the reviewer and discards only that photo’s draft. A page change alone preserves drafts. Save or discard all drafts for the contributor before whole-user approval. You can still accept other photos on the grid.

Reset removes the tags, reverses processed metrics and clears the summary, result string, XP, tag and brand counts. It returns the photo to the untagged queue.

### Pending review dashboard

Use **Dashboard** or the **pending** count in the editor toolbar to reopen the overview. **All pending** shows every eligible photo. **Current queue** applies the queue’s saved filters. The dashboard loads without requesting photos or the tag catalogue. Refresh requests a new snapshot.

Select an upload age, contributor or state to start reviewing the matching photos. Choose a country to explore its states or use the green review button for the whole selection. Dates are UTC upload dates. The contributor table groups people by their full backlog even within a filtered view. Each overview loads all matching contributors, ordered by photo count, with their earliest and latest matching upload dates. Switch between **Most photos** and **Longest waiting** to prioritise by volume or oldest pending upload. Undated contributors sort last by waiting time. The **Trusted** badge shows account trust. Search by username or user ID. The count beside **Contributors** shows how many people match. Clear the search with the × button. Search and sorting run in the browser and leave dashboard totals unchanged. The country count excludes unknown countries. A person with uploads in multiple countries counts once in the global contributor total. **Unknown country** opens photos without a resolvable country. Within a country, **Unknown state** opens photos with a missing, unresolved or mismatched state. Both options are also available in Filters.

Missing upload dates and dates after today are counted separately. While a bulk approval runs you can browse the dashboard. Opening a review is disabled until the run finishes. If the last match disappears before you open a dashboard selection, the queue keeps your filters and offers **Back to dashboard**. Opening a User URL directly, including on reload, follows the empty lookup behaviour above.

Escape or Close returns to the same photo and draft. Review shortcuts are suspended inside the dashboard. Starting a new selection replaces applied filters and asks before discarding unapplied filter edits. Photo drafts stay in memory.

### Contributor grid

Select a contributor from the dashboard to see up to 20 matching photos, oldest first. Use **Previous** and **Next** to browse. Use browser **Back** from the grid to return to the dashboard with the same country, search and sort order. **Forward** reopens the contributor grid. Click an image to enlarge it and inspect its tags. Choose **Edit** on the tile or enlarged image for the full editor. Use your browser’s **Back** button to return to the grid with your drafts and checkbox choices intact. Saving and approving returns to the grid.

Superadmins have two bulk actions.

- **Accept selected** immediately approves the ticked photos on this page without a confirmation prompt. Photos are ticked once their images load and tags resolve. Amber borders mark photos that are still loading, have missing images or incomplete tags, or have unsaved drafts. **Load missing originals** requests originals only for missing or failed previews. Untick any photo to leave it pending. The grid remembers these choices by photo ID across page changes, editor visits and grid refreshes until you leave or reload the queue. Changed or unavailable photos are skipped. Trust stays unchanged and no email is sent.
- **Approve all** shows an original image and its tags in the confirmation. Confirm only after inspecting the sample. This approves eligible photos worldwide, including deselected photos and those outside your filters. **Trust & approve all** also enables future automatic approval.

### Contributor approval

1. Open the contributor panel and select **Review this user**. Apply any additional filters for inspection. Save or discard that contributor’s drafts.
2. As a superadmin, open the panel again and select **Trust & approve all** or **Approve all**. Review the full count before confirming. Secondary filters and pagination never narrow this operation.
3. Trust begins on the first successful approval and applies to future eligible community tags. Email verification, privacy and roles stay unchanged. A zero-approval run grants no trust and sends no email.
4. Return to the contributor’s queue to see progress and email status. Opening a draft also checks for an active review and blocks individual actions while it runs. While a run is processing or its email is queued or sending, a visible tab checks every five seconds. Hiding the tab pauses checks. Processing continues on the server. On pause, the original superadmin can resume once authorized and the expected trust state matches. Any superadmin can end a paused review, skipping outstanding items. Earlier approvals and reviewer XP remain in place.

All endpoints below require the superadmin middleware and the applicable two-factor proof. Paths are relative to `/api/admin/users/{user}/photo-approvals`.

| Request | Effect |
| --- | --- |
| `POST /page` | Send the selected `user_id`, applied filters and 1–20 unique `photos` with `id` and `revision` from each tile’s `page_revision`. Returns approved and skipped counts. |
| `POST /preview` | Send `photo_id` and `revision`. Saves a ten-minute snapshot scoped to reviewer and contributor. |
| `POST /{run}/confirm` | Send `photo_id`. Returns 202 with persisted progress. Repeating the confirmation returns the existing run. |
| `GET /{run}` | Read progress and mail status. |
| `POST /{run}/resume` | Continue outstanding items in a paused run. |
| `POST /{run}/finish` | End a paused review and finalize the actual count. |
| `POST /{run}/retry-mail` | Retry a confirmed failure independently of photo processing. |

Each transaction rechecks up to 100 photos under lock. Changed tags, ineligible records and already handled photos are skipped. New arrivals are outside the snapshot. The run and item tables retain outcomes, and `admin_action_logs` records who authorized each operation. Each approval adds one XP to the reviewer in the same transaction. The worker reconciles stale metrics, schedules achievement evaluation for affected contributors and marks changed tiles dirty. The existing scheduled global and team cluster rebuilds handle lower zooms and team views.

### Operations and recovery

- Set `OWNER_EMAIL` to receive a visible CC on whole-contributor approval emails. Leave it blank to disable copies.
- Run an asynchronous default queue worker and the Laravel scheduler. Jobs have a 45-second timeout with three attempts. `photos:recover-approvals` runs every minute to expire previews and redispatch work stalled for over three minutes. Each recovery claims a fresh three-minute window before dispatch, so a backlog cannot trigger duplicate jobs every minute.
- The mail worker checks the current address and suppression list. **Accepted** means the mail transport accepted the message. **Unknown** blocks automatic and manual retries. Check provider logs using the `approval_run` metadata before reconciling an uncertain outcome. Never rerun approvals to retry an email.
- Tagging an untagged community photo or publishing a school photo at teacher approval advances [Littercoin progress](Leaderboards.md#rewardlittercoin). Replacing existing tags and approving photos as an admin leave progress unchanged. Bulk processing does not broadcast per-photo verification events.

### 2. Approve

```
POST /api/admin/verify
```

The server locks the photo, checks its revision and uses the same eligibility scope as the list. An approved photo leaves the queue. A second request with a queue revision receives 409. A legacy request without a revision returns `{"success":true,"approved":false}` for an already approved photo. Only a new approval fires `TagsVerifiedByAdmin` and awards reviewer XP.

**S3 policy: No deletion on approve.** Photos remain viewable after approval. The v4 behaviour of replacing filenames with `/assets/verified.jpg` is removed.

### 3. Edit Tags + Approve

```
POST /api/admin/contentsupdatedelete
{ photoId, revision, tags }
```

The client sends the complete list of observations in the [review tag format](API.md#post-apiadmincontentsupdatedelete--edit-tags--approve). `ReviewTagReplacement` validates the list before any deletion. Under a single transaction the server checks the saved revision, replaces the tags, regenerates summary and XP with `AddTagsToPhotoAction` and approves the photo. Failed approval rolls back the replacement.

A first approval fires `TagsVerifiedByAdmin`. Legacy edits to previously approved public photos reconcile existing metrics directly. The server records the action and awards reviewer XP after a successful save.

### 4. Delete Photo

```
POST /api/admin/destroy
```

**Hard sequencing rule:** `MetricsService::deletePhoto()` runs BEFORE `$photo->delete()`. If metrics reversal fails, the delete is aborted (exception propagates).

**Flow:**
1. If `processed_at` is not null: `MetricsService::deletePhoto($photo)` — reverses all metrics
2. Detach Littercoin if linked (`littercoins.photo_id = null`)
3. `$photo->delete()` — soft delete (SoftDeletes trait, row persists with `deleted_at`)
4. `rewardXpToAdmin()`
5. `logAdminAction()`

**S3 policy: Deferred deletion.** S3 image cleanup runs as a queued job, not synchronously. Images are retained for 30 days after soft delete for audit purposes. This can be implemented as a scheduled command that purges S3 files for photos soft-deleted > 30 days ago.

**No `ImageDeleted` event.** MetricsService handles all metric reversal directly. The old event dispatch is removed.

### 5. User Trust Management

```
POST /api/admin/users/{user}/trust
{ trusted: true }
```

**Access:** `superadmin` role only.

**Flow:**
1. Set `user.verification_required = !trusted`
2. `logAdminAction()` with `target_type: 'user'`

Trust changes do NOT retroactively approve existing photos. If the admin wants to approve the user's backlog, they use approve-all as a separate action:

```
POST /api/admin/users/{user}/approve-all
```

In **Users**, **Approve photos only** approves up to 500 pending photos per click without changing trust or sending email. Above 500 pending photos, the button reads **Approve up to 500**. The queue uses the same eligibility rules for the full backlog and sends one summary email if any photos are approved.

---

## Admin XP Policy

| Action | XP awarded | Condition |
|--------|-----------|-----------|
| Approve | 1 | Only if photo was actually approved (WHERE matched) |
| Edit + approve | 1 + tag XP bonus | Only if photo was actually approved |
| Delete | 1 | Always (admin did work) |
| Trust change | 0 | Administrative action, no XP |
| Batch approve | 1 per photo approved | Sum of actual approvals |

Admin XP appears in the **global all-time leaderboard** only. It does not appear in time-filtered leaderboards (no per-user metrics rows written). This is by design — admin verification XP is supplementary, not competitive. See Leaderboards.md for details on `rewardXpToAdmin()`.

**Anti-abuse:** Idempotent approve (atomic WHERE) prevents double-awarding. Soft-deleted photos cannot be re-approved. `rewardXpToAdmin()` only called when an action actually changed state.

---

## Audit Logging

`logAdminAction()` already exists and is called from all admin methods. The spec requires:

### Required fields

| Field | Source | Notes |
|-------|--------|-------|
| `admin_id` | `auth()->id()` | Who performed the action |
| `photo_id` | `$photo->id` | Target photo (or null for user actions) |
| `action` | Route method name | `verify`, `destroy`, `updateDelete`, `trust`, `batchApprove` |
| `tag_updates` | Diff array | Before/after tag summary (for edit actions) |
| `route` | Current route | Full method name via `Route::getCurrentRoute()` |

**Phase 2 additions:** `target_type` (photo/user), `target_id`, before/after `verified` status, XP awarded. For now, the existing `logAdminAction($photo, $actionMethod, $tagUpdates)` signature is sufficient.

---

## API Routes

The review routes use the default web session. The `admin` middleware checks the admin or superadmin role and any required two-factor proof. Routes marked superadmin also require `admin:superadmin`.

### Implemented routes

| Method | Route | Action | Controller | Auth |
|--------|-------|--------|------------|------|
| GET | `/api/admin/review-overview` | Pending review dashboard | `AdminReviewOverviewController` | admin |
| GET | `/api/admin/photos` | Paginated queue with filters | `AdminQueueController` | admin |
| POST | `/api/admin/users/{user}/photo-approvals/page` | [Accept selected photos](#contributor-grid) | `PhotoApprovalController@approvePage` | superadmin |
| POST | `/api/admin/users/{user}/photo-approvals/preview` | [Preview the full backlog](#contributor-approval) | `PhotoApprovalController@preview` | superadmin |
| POST | `/api/admin/verify` | Approve photo | `AdminController@verify` | admin |
| POST | `/api/admin/reset-tags` | Remove tags and return to untagged | `AdminResetTagsController` | admin |
| POST | `/api/admin/destroy` | Delete photo | `AdminController@destroy` | admin |
| POST | `/api/admin/contentsupdatedelete` | Edit tags + approve | `AdminController@updateDelete` | admin |
| GET | `/api/admin/get-countries-with-photos` | Countries with pending counts | `AdminController@getCountriesWithPhotos` | admin |
| GET | `/api/admin/get-states-with-photos` | States with pending counts for a country | `AdminController@getStatesWithPhotos` | admin |

### Phase 3 routes (IMPLEMENTED)

| Method | Route | Action | Controller | Auth |
|--------|-------|--------|------------|------|
| GET | `/api/admin/stats` | Dashboard stats | `AdminStatsController` | admin |
| GET | `/api/admin/users` | List/search/filter users | `AdminUsersController@index` | admin |
| POST | `/api/admin/users/{user}/trust` | Toggle trust | `AdminUsersController@trust` | superadmin |
| POST | `/api/admin/users/{user}/approve-all` | Approve up to 500 photos from Users | `AdminUsersController@approveAll` | superadmin |
| PATCH | `/api/admin/users/{user}/username` | Moderate username | `AdminUsersController@updateUsername` | superadmin |
| POST | `/api/admin/users/{user}/school-manager` | Toggle school_manager role | `AdminUsersController@toggleSchoolManager` | superadmin |

### Error responses

| Code | Meaning |
|------|---------|
| 401 | Not authenticated |
| 403 | Not admin / not superadmin (for trust endpoints) |
| 404 | Photo or user not found |
| 422 | Validation error (null summary on approve, invalid tag payload, batch over 200) |

A stale revision, expired preview or conflicting run can return HTTP 409. Refresh the queue before confirming again.

---

## Dashboard Stats

```
GET /api/admin/stats
```

```json
{
    "queue_total": 342,
    "total_users": 5420,
    "users_today": 3,
    "flagged_usernames": 7
}
```

Cached for 60 seconds. Full field list in `API.md`.

---

## Database Indices

### Queue query

```sql
CREATE INDEX idx_admin_queue ON photos (is_public, verified, deleted_at, created_at);
```

### Queue with location filter

```sql
CREATE INDEX idx_admin_queue_country ON photos (is_public, verified, country_id, created_at);
```

### Stats (country grouping)

The stats query groups by `country_id` — the queue index covers this. No separate index needed at OLM scale.

---

## What to Reuse

| Component | Status | Notes |
|-----------|--------|-------|
| `AddTagsToPhotoAction` | ✅ Use as-is | v5 tag pipeline — creates PhotoTags, summary, XP |
| `GeneratePhotoSummaryService` | ✅ Use as-is | Called by AddTagsToPhotoAction |
| `MetricsService::processPhoto()` | ✅ Use as-is | Called via TagsVerifiedByAdmin event |
| `MetricsService::deletePhoto()` | ✅ Use as-is | Called before soft delete |
| `TagsVerifiedByAdmin` event | ✅ Use as-is | Full constructor with location IDs |
| `rewardXpToAdmin()` | ✅ Use as-is | Fixed — updates MySQL + Redis |
| `TeamPhotosController::approve()` pattern | ✅ Reference | Atomic approve with idempotent WHERE |
| `TeamPhotosController::updateTags()` pattern | ✅ Reference | String key → FK resolution |
| `logAdminAction()` | ✅ Use as-is | Audit logging |

## What to Delete (Phase 1)

| Target | Reason |
|--------|--------|
| `use AddTagsTrait` in AdminController | Writes to v4 category tables |
| S3 deletion calls in `verify()` and `updateDelete()` | Photos should remain viewable |
| `$photo->filename = '/assets/verified.jpg'` | No longer replacing images |
| `ImageDeleted` event dispatch in `destroy()` | MetricsService handles reversal directly |
| Manual `$user->total_images` decrement in `destroy()` | MetricsService handles this |

Post-migration cleanup (deleting `AddTagsTrait`, `CalculateTagsDifferenceAction`, etc.) is tracked in `PostMigrationCleanup.md`.

---

## Future Work

The admin actions, queue UI, and user management (stats, username moderation, school-manager toggle) are complete (see Current State). Not yet implemented:

- AI-assisted pre-tagging (OpenLitterAI)
- Multi-admin claim queue with TTL
- Confidence scoring for auto-approval
- Admin workload distribution
- Review audit trail / history
- Permission-granular access (`approve photos`, `delete photos`, `manage user trust` via Spatie)
- Batch approve endpoint (`POST /api/admin/photos/batch-approve`)

School photos bypass admin entirely (teacher approval via facilitator queue). Community trusted users bypass admin (auto-verify). The admin queue is for individual untrusted users uploading outside of teams.

---

## Related Docs

| Document | Covers |
|----------|--------|
| **AdminUsersPanel.md** | Users panel, the shared pending-review scope, review history |
| **AdminTwoFactor.md** | Admin two-factor spec |
| **Upload.md** | TagsVerifiedByAdmin pipeline, EventServiceProvider |
| **SchoolPipeline.md** | Teacher approval (separate from admin) |
| **Teams.md** | Trust model, is_trusted flag |
| **Metrics.md** | MetricsService processPhoto/deletePhoto |
| **Tags.md** | v5 tag format, summary JSON, XP |
| **Leaderboards.md** | rewardXpToAdmin() scope and behaviour |
| **PostMigrationCleanup.md** | AddTagsTrait and category tables to delete |
