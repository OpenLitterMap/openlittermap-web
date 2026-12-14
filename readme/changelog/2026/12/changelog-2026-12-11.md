# 2026-12-11

## Session 1

- Admin docs are now local only: `readme/docs/Admin*.md` is gitignored and `Admin.md` is no longer tracked. Added a local admin security spec (not in the repo). No code changes. (v5.13.5)
- Added an "Admin Docs Are Local Only" rule to `CLAUDE.md`. (v5.13.5)
- Revised the local admin security spec after external review. No code changes. (v5.13.5)
- Second revision of the local admin security spec after external review. No code changes. (v5.13.5)
- Admin security work, with tests. (v5.13.5)
- Simplification pass over the admin security work. (v5.13.5)
- Fixes to the admin security work after external code review, with tests. SPA login now returns the user's role names, so admin links appear without a page refresh. (v5.13.5)
- Second round of fixes to the admin security work after external code review, with tests. (v5.13.5)
- Wrote a local improvement proposal for the admin users panel. No code changes. (v5.13.5)
- Revised the local admin users panel proposal after external review. No code changes. (v5.13.5)
- Marked the figures in the local admin users panel proposal as local-only. (v5.13.5)
- Admin users panel: fixed the pending-photo counts so every admin screen agrees with the verification queue, added filters (role, account status, photos, pending, joined date) and sorting by pending, clickable stat cards, filters kept in the URL, restyled to match the rest of the app. Username changes made through account details are now flagged for review. Admin security work on bulk actions. Tests added. (v5.13.5)
- Simplification pass over the admin users panel work; the "No photos" filter is faster and the queue country totals now agree with the queue. (v5.13.5)
- Admin users panel: fixes from code review (username review matching, stale rows after a failed load, list query edge cases, page handling after row actions, clearer bulk-approve wording). Admin security work. Tests added. (v5.13.5)
- Second simplification pass over the admin users panel work (dead code, stale comments, duplicated test setup). (v5.13.5)
