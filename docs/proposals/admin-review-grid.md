# Phase 2 · Review a contributor’s photos

**Proposal for review · 22 December 2026**

Select a contributor on the dashboard to open their first 20 pending photos, oldest first. Keep the selected country and any other filters. **Back to contributors** returns to the same country and search.

## What the reviewer sees

**Ireland · @river · 1–20 of 26 in Ireland · 38 worldwide**

Show five columns on desktop and two on mobile. Each tile shows the photo, upload date, tags and quantities. Let the reviewer expand long tag lists. Use Previous and Next to browse without approving anything.

| Action | Result |
|---|---|
| **Accept these 20** | Confirm the displayed photos only. Show how many were accepted or skipped, then load the next pending photos. No trust change or email. |
| **Click a photo** | Open the existing full-size editor. Save and approve, or return to the same grid position. Preserve unsaved drafts. |
| **Approve all 38 for @river** | Preview and confirm the user’s entire pending queue. Explicitly show **12 outside Ireland**. Keep the existing progress, recovery and summary email. |

Both bulk actions are for superadmins. Admins can open and review individual photos. If full approval grants trust, label it **Trust & approve all 38** and explain that future eligible tags will be approved automatically.

## Keep the implementation small

- Reuse the current photo request and editor. Add a preview URL for the existing 500 × 500 image. Load originals only on demand. If a preview fails, offer **Open original**. Block page acceptance until images and tags can be checked and drafts are resolved.
- Add one page action for 1–20 unique photo IDs and their approval revisions. Recheck the contributor, filters, eligibility and revisions under lock. Skip changed or already approved photos without substituting new ones. Reuse [the approval action](../../app/Actions/Photos/ApprovePhotosAction.php) and [the bulk worker’s](../../app/Jobs/ProcessPhotoApprovals.php) metrics, tile, reviewer XP and audit rules. A retry must never award credit twice.
- Keep [whole-user approval](../../app/Services/PhotoApprovalService.php) unchanged, including the full-size sample photo and confirmation. Never infer whole-user approval from an empty page selection.

## Acceptance check

With the example above, accepting 20 leaves **6 in Ireland and 18 worldwide**. The next button reads **Accept these 6**. If one photo changed, report **19 accepted, 1 skipped** and leave it available for inspection if still pending. When Ireland is clear, return to its contributor list without opening another country.
