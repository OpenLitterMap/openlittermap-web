# 2026-12-12

## Public

Stronger protection for the admin accounts that look after your data, and better tools for our team to review photos and help members faster. The site also loads a little quicker for everyone. 🛡️

## Session 1

- Admin users panel UI: pending counts link to that user in the queue, all columns fit on a laptop, in-app confirmation dialog for row actions, removable filter chips, paging at the top, clearer sortable headers, clear-filters shortcut on the empty state. (v5.13.5)
- Admin users panel: "Joined in the last 24 hours / 7 days / 30 days / 90 days / year" filter (custom date range still available); fixes from code review to the queue shortcut, confirmation dialog, loading state and hand-edited URLs; a slow filter combination is faster. Tests added. (v5.13.5)
- Fixes from a branch review: admin security work; bulk approval keeps its XP and record straight if it stops part-way; the queue no longer shows photos from an earlier filter, has a clear-filters button when empty, and reports honestly when a photo was not approved; admin pages are loaded on demand, making the main bundle smaller for everyone. Tests added. (v5.13.5)
- Leaderboard: extra information for the site owner when signed in; nothing changes for anyone else. Admin security work. Tests added. (v5.13.5)
- Admin approval of a photo with no country is now refused cleanly instead of failing part-way; the leaderboard no longer counts each member's photos on every load. Test added. (v5.13.5)
- Admin queue: a photo whose tags were saved but which could not be approved keeps showing its saved tags, and the reason is shown. (v5.13.5)
- Admin docs are tracked again (`Admin.md`, `AdminTwoFactor.md`, `AdminUsersPanel.md`); sensitive notes stay in one local-only file. `CLAUDE.md`, `.gitignore` and the leaderboard entry in `API.md` updated. (v5.13.5)
- BOOP: admin dashboard update released — Users panel, review queue fixes, admin security work, superadmin leaderboard details, admin docs tracked again; `CLAUDE.md`, docs and skills updated. (v5.13.6)
- Leaderboard superadmin view: responses with account details are sent `no-store`; the note above the list is removed and the details show as a compact row under each entry. Safeguarded-team test added. (v5.13.6)
- Impersonation is now view only: an admin viewing the site as a member can read but every change is refused by one middleware (stop and logout excepted); the per-controller account-change guard is replaced by the plain recent-code check. Tests added. (v5.13.6)
- Admin tidy-up after review: single-photo approval shares one method; each admin request passes the admin check once (superadmin routes in their own group, impersonation start included); the queue's user filter lives in the URL and survives a reload; dead owner-ID notes and unused user-store state removed. (v5.13.6)
- Admin stats endpoint: removed three fields nothing read (`queue_today`, `by_verification`, `by_country`), their queries and their two tests; docs updated. (v5.13.6)
