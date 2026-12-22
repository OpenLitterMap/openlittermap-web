# 2026-12-20

## Session 1

- Keep Littercoin progress in Redis and record the triggering photo in the existing `littercoins` table every 100 contributions, removing the reward migration and backfill (v5.17.1)
- Distinguish new submissions from tag replacements and test progress across edits, approvals, the hundredth contribution and a failed coin write (v5.17.1)
- Update the tagging, school approval and Littercoin documentation to match the simplified reward flow (v5.17.1)

## Session 2

- Share the photo summary reset between owner clears and admin resets, clearing both verification fields and preserving each path’s XP rules (v5.17.1)
- Queue affected map tiles for refresh after approval loss, school revocation or a move between tiles (v5.17.1)
- Cover both reset paths and tile updates in regression tests and update the tagging and clustering documentation (v5.17.1)

## Session 3

- Stop tracking the three admin design specs added on this branch, gitignore `docs/superpowers/` and document in `CLAUDE.md` that specs and plans stay local (v5.17.1)

## Session 4

- Trim the bulk approval tests: check batching and lost-job recovery with 300 photos instead of a 5,000-photo benchmark, drop the query-order assertion, and move the three Littercoin progress tests to their own file (v5.17.1)
- Trim the admin queue browser check to what needs a real browser (layout, focus, magnifier alignment, map link, URL filters after reload, redirects), remove flows the JS tests already cover, and report each stage as it passes or fails (v5.17.1)
- Recalculate a photo’s map tile whenever it becomes approved, so a photo moved while unapproved no longer keeps its old tile, with a regression test (v5.17.1)
- Cover a partial final batch (237 photos) in the bulk approval recovery test and fail the admin queue browser check on any unexpected page error (v5.17.1)
- Award a coin each time a contribution reaches the hundredth, including when the same photo is cleared and tagged again, instead of resetting progress without a coin (v5.17.1)
- Recalculate map tiles in the shared approval action so admin, Users panel, bulk and teacher approvals replace a tile left over from before a photo moved (v5.17.1)
- Ignore tagging metrics that arrive after an admin reset so reversed XP is not restored (v5.17.1)
- Award the coin once progress reaches 100 or more, so a retry after a failed coin write still awards it when another contribution arrived in between (v5.17.1)
- Test all three cases and check the approved count after every batch of the 237-photo run (v5.17.1)

## Session 5

- Admin queue: Approve and Save & approve (buttons and the A/E shortcuts) stay off until the photo has loaded, so a photo that is still loading or unavailable cannot be approved unseen; delete, reset and skip still work (v5.17.1)
- Team photos: a single `refresh()` store action reloads the current page with its filters and ignores a response for a team the reviewer has left, so a slow approve, revoke, delete or save no longer replaces the newly selected team's photos (v5.17.1)
- Team photos: the live "approved" update now keeps the applied date and member filters and the current page (v5.17.1)

## Session 6

- Share photo viewing, keyboard controls, navigation, draft comparison and session counts between admin and school review. Add phone layouts, image retry, draft navigation and leave warnings (v5.17.1)
- Use the server’s school review permission in team navigation and photo actions. Preserve publication when editing approved photos (v5.17.1)
- Share tag search, observation cards, serialization and XP previews with upload tagging. Keep separate observations in review and increment matching tags on uploads (v5.17.1)
- Split admin stores and frontend tests by feature, load map, team and upload routes on demand, and extend browser checks to mobile review and team access (v5.17.1)

## Session 7

- Retry a missing route bundle once after deployment and recover school review and participant links after a failed permission check (v5.17.1)
- Preserve filters and pagination on draft jumps, refresh failed image URLs and let reviewers keep editing a draft after comparing newer tags (v5.17.1)
- Restore upload search filtering and deduplication, localize admin and school store messages and remove the unused team dashboard (v5.17.1)

## Session 8

- Keep the selected photo during live updates and revision conflicts. Pause review when a different photo would take its place (v5.17.1)
- Require a loaded image for bulk approval and detect running approvals when opening drafts (v5.17.1)
- Allow counts above 100 to decrease one at a time in the shared tag editor (v5.17.1)

## Session 9

- Keep the selected photo and filters through failed refreshes and two-factor verification. Pause when another photo would take its place (v5.17.1)
- Show unknown type IDs, retry the tag catalogue independently and block approval until the reviewer can inspect the tags (v5.17.1)
- Keep tag search focused during live school updates and pause review shortcuts if a refresh interrupts typing (v5.17.1)
