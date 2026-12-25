---
name: teams-safeguarding
description: Teams, school teams, team photos, approval flow, TeamPhotosController, privacy, is_public, PhotoObserver, MasksStudentIdentity, and safeguarding.
---

# Teams & Safeguarding

School teams enforce a private-by-default pipeline. Photos are invisible to the public until a teacher approves them. This protects minors and ensures data quality.

## Key Files

### Backend
- `app/Http/Controllers/Teams/TeamPhotosController.php` — Photo listing (with `new_tags`), approval, CLO-based tag editing, map points, delete, revoke, member stats. The optional `custom_tag` filter accepts a string and uses `Photo::withCustomTag()` within the member’s team query.
- `app/Observers/PhotoObserver.php` — Sets `is_public = false` on school team photo creation
- `app/Traits/MasksStudentIdentity.php` — Masks student names as "Student N"
- `app/Models/Teams/Team.php` — `isSchool()`, `isLeader()`, `hasSafeguarding()`, `hasParticipantSessions()`
- `app/Models/Teams/TeamType.php` — `team` column: `'school'` or `'community'`
- `app/Models/Teams/Participant.php` — Participant slot model (token, activation)
- `app/Http/Middleware/ParticipantAuth.php` — Token auth middleware for participant workspace
- `app/Http/Controllers/Teams/ParticipantController.php` — Facilitator CRUD for participant slots
- `app/Http/Controllers/Teams/ParticipantSessionController.php` — Token validation + session entry
- `app/Http/Controllers/Teams/ParticipantPhotoController.php` — Participant's own photos
- `app/Actions/Teams/CreateTeamAction.php` — Team creation with school-specific fields
- `app/Http/Requests/Teams/CreateTeamRequest.php` — Validation + `school_manager` role check
- `app/Mail/SchoolManagerInvite.php` — Queued email sent when `school_manager` role is granted (two CTAs: Upload + Create Team)
- `app/Events/SchoolDataApproved.php` — Private broadcast on `team.{id}` channel
- `app/Listeners/NotifyTeamOfApproval.php` — Notifies team members after approval

### Frontend (Facilitator Queue)
- `resources/js/views/Teams/FacilitatorQueue.vue` — 3-panel layout (filters | QueuePhotoViewer | tag editor)
- `resources/js/views/Teams/components/FacilitatorQueueHeader.vue` — Navigation, action buttons (Approve/Save Edits/Revoke/Delete)
- `resources/js/views/Teams/components/FacilitatorQueueFilters.vue` — Status toggle (pending/approved/all), date range
- `resources/js/views/Teams/components/TeamMembersList.vue` — Per-student stats table
- `resources/js/stores/teamPhotos.js` — Team photos Pinia store (CRUD, approve, revoke, delete, updateTags, memberStats)
- `resources/js/views/Teams/TeamsHub.vue` — Main teams page (replaces TeamsLayout sidebar + TeamDashboard)
- `resources/js/views/Teams/TeamOverview.vue` — Overview tab (stats, team info, all teams list)
- `resources/js/views/Teams/TeamSettingsTab.vue` — Consolidated settings tab (privacy, edit, download, leave)
- `resources/js/views/Teams/components/ParticipantGrid.vue` — Participant slot management grid
- `resources/js/views/Teams/ParticipantEntry.vue` — Token entry page (`/session`)
- `resources/js/views/Teams/ParticipantWorkspace.vue` — Participant upload/photos/tag workspace

### Tests
- `tests/Feature/Teams/TeamPhotosTest.php` — 35 tests (new_tags, CLO tag edits, member stats, safeguarding, delete, revoke, approval, map)
- `tests/Feature/Teams/ParticipantSessionTest.php` — 28 tests (slots, token auth, photos, queue, metrics)

## Authorization

### Facilitator Queue access control

Use `$team->canManageSchool($user)` for photo review and participant management. It checks the school type and accepts the leader or a member of that school with `manage school team`.

### Roles involved
| Role | How assigned | Facilitator access |
|------|-------------|-------------------|
| Team leader | `team.leader = user_id` | Yes — `$team->isLeader($userId)` |
| `school_manager` | `php artisan school:assign-manager {email}` or admin toggle | Only for schools they belong to |

**Critical:** School managers are NOT admins. They cannot access `/api/admin/*` endpoints. The admin queue and facilitator queue are completely separate systems with no overlap.

## Invariants

1. **School photos start private.** `PhotoObserver::creating()` sets `is_public = false` when `team.isSchool()`. This is non-negotiable and cannot be overridden by the user. Community team photos respect the uploading user's `public_photos` default (`users.public_photos`, boolean, default `true`).
2. **All public queries use `Photo::public()` or `where('is_public', true)`.** Missing this leaks school data to maps, clusters, exports, and points API.
3. **School review takes precedence over trust.** Pending school photos stay private regardless of the contributor’s trust setting.
4. **Teacher approval is atomic and idempotent.** The `WHERE is_public = false` clause prevents double-processing of already-approved photos.
5. **Safeguarding uses deterministic numbering.** Student names are masked based on `team_user.id` (creation order), not photo data or pagination.
6. **SchoolDataApproved broadcasts on a private channel** (`team.{id}`). School team names (e.g., "St. X 1st Years 2026") must never appear on public channels.
7. **Admin queue excludes school photos.** `is_public = false` photos never appear in `/api/admin/photos`. School photos go through teacher approval only.
8. **Participant photos: `user_id = facilitator`.** MetricsService, XP, leaderboards are untouched. `participant_id` is for attribution only.
9. **Participant isolation.** `PhotoTagsRequest::authorize()` checks `$photo->participant_id === $participant->id` to prevent cross-participant tagging (all photos share `user_id = facilitator`).
10. **`hasParticipantSessions()`** returns `participant_sessions_enabled && isSchool()` — community teams can never have participant sessions.
11. **Privacy defaults.** All new teams: `leaderboards = false`. School teams: `safeguarding = true` enforced, `is_trusted = false` enforced.
12. **SchoolManagerInvite email.** Queued on role grant (both artisan command and admin toggle). Not sent on revoke.

## Patterns

### PhotoObserver — automatic privacy

```php
// app/Observers/PhotoObserver.php
public function creating(Photo $photo): void
{
    if (! $photo->team_id) {
        return;
    }

    $team = Team::find($photo->team_id);

    if ($team && $team->isSchool()) {
        $photo->is_public = false;
    }
}
```

### Teacher approval flow

`TeamPhotosController::approve()` passes private photos with a saved summary to `ApprovePhotosAction`. It locks eligible rows and checks any supplied revision. Only newly published photos generate reward-eligible `TagsVerifiedByAdmin` events. `SchoolDataApproved` carries the number of new approvals. The metrics listener skips school photos revoked before processing. In My uploads, `team_approved_at` determines whether owner tagging is locked. Revocation clears the approval dates.

### Photo scopes for team queries

```php
// All public photos (excludes unapproved school photos + soft-deleted)
Photo::public()  // ->where('is_public', true)

// All photos for a team (private view — members see everything)
Photo::forTeam($teamId)

// Pending teacher approval
Photo::pendingTeamApproval($teamId)
// ->where('team_id', $teamId)->where('is_public', false)
//   ->where('verified', '>=', VERIFIED)->whereNull('team_approved_at')

// Already approved by teacher
Photo::teamApproved($teamId)
// ->where('team_id', $teamId)->whereNotNull('team_approved_at')
```

### Safeguarding identity masking

```php
// MasksStudentIdentity trait
// Builds stable mapping: user_id -> "Student N" from team_user.id order
if ($team->hasSafeguarding() && !$team->isLeader($viewer->id)
    && !$viewer->hasPermissionTo('view student identities')) {
    // Mask names to "Student 1", "Student 2", etc.
}
```

### Team model key methods

```php
$team->isSchool()         // type_name === 'school'
$team->isLeader($userId)  // leader === $userId
$team->hasSafeguarding()  // (bool) safeguarding
```

### Database indexes for team photo queries

```sql
-- Approval queue: team_id + is_public + verified + created_at
INDEX photos_team_approval_idx ON photos(team_id, is_public, verified, created_at)

-- Team photo listing
INDEX photos_team_public_idx ON photos(team_id, is_public)

-- Public queries
INDEX photos_public_verified_idx ON photos(is_public, verified)
```

### Teacher delete and revoke

Check the supplied revision under a photo lock before reversing metrics or deleting a photo. Return HTTP 409 on a mismatch. Teacher and participant deletion use `DeletePhotoAction::deleteLocked` to permanently remove the row, clean up files after commit and retry failed storage cleanup. Revocation clears approval and returns the photo to private review. Repeated revocations leave it private.

### Safeguarding on global map (PointsController)

```php
// PointsController::formatFeatures()
// After building properties array:
if ($photo->team_id && $photo->team && $photo->team->hasSafeguarding()) {
    $properties['name'] = null;
    $properties['username'] = null;
    $properties['social'] = null;
}
// popup.js shows "Contributed by [Team Name]" when name/username are null but team exists
```

### Facilitator Queue — CLO-based tag editing

Use `PATCH /api/teams/photos/{photo}/tags` for teacher corrections. Send the revision with the full set of observations. Check it before replacement and use the photo owner for credit. Owner requests to replace or clear approved tags return HTTP 403. Owners can edit again after revocation.

### Facilitator Queue — new_tags response format

```php
// TeamPhotosController::index() and show() return new_tags
// ReviewTags::forPhoto() serializes observations. The owner list uses upload: true.
// Includes: category_litter_object_id, litter_object_type_id, category, object, extra_tags
```

### Member stats endpoint

```php
// TeamPhotosController::memberStats()
// GET /api/teams/photos/member-stats?team_id=X
// Returns per-student: total_photos, pending, approved, litter_count, last_active
// Applies safeguarding pseudonyms via MasksStudentIdentity trait
// Team members can view stats. School teams use pseudonyms and participant slot numbers.
```

### Keyboard shortcuts (FacilitatorQueue.vue)

| Key | Action |
|-----|--------|
| A | Approve current photo |
| D | Delete (with confirmation) |
| E | Save edits (when modified) |
| R | Revoke approval (with confirmation) |
| S / K / ArrowRight | Next photo |
| J / ArrowLeft | Previous photo |
| Escape | Clear search |

### Controllers/queries that must use `is_public = true`

- `Maps/GlobalMapController` — global map points
- `HomeController` — homepage stats
- `CommunityController` — community page
- `Leaderboard/LeaderboardController` — leaderboards
- `DisplayTagsOnMapController` — tag map
- `History/GetPaginatedHistoryController` — public history
- `Points/PointsController` — points API
- `MapController` — map clusters
- `User/ProfileController` — public profile

## Common Mistakes

- **Querying photos without `Photo::public()` scope on public-facing endpoints.** This leaks school team photos.
- **Using personal trust to approve school photos.** Require school review before publication.
- **Broadcasting school data on public channels.** `SchoolDataApproved` must use private channel `team.{id}`.
- **Using non-deterministic ordering for safeguarding masks.** Masks must be based on `team_user.id` (join order), not photo data.
- **Forgetting `PhotoObserver` when creating photos in tests.** The observer auto-fires on `Photo::create()`. If testing non-school behavior, ensure `team_id` is null or team is community type.
- **Double-approving photos.** The `WHERE is_public = false` clause in the approval query prevents this, but don't remove it.
- **Allowing per-photo visibility toggle on school photos.** `PATCH /api/v3/photos/{id}/visibility` must return 403 for photos belonging to a school team. School photo privacy is teacher-controlled only (approve/revoke), never user-controlled.
- **Using old category/object string format in updateTags.** `TeamPhotosController::updateTags()` uses CLO format (same as `PhotoTagsController::update`). Payload uses `category_litter_object_id`, NOT category/object key strings.
- **Forgetting `new_tags` in team photo responses.** Both `index()` and `show()` must include `new_tags` with `category_litter_object_id`, `litter_object_type_id`, and `extra_tags` for the facilitator queue tag editor to work.
