# 2026-12-20

## Session 1

- Keep Littercoin progress in Redis and record the triggering photo in the existing `littercoins` table every 100 contributions, removing the reward migration and backfill (v5.17.1)
- Distinguish new submissions from tag replacements and test progress across edits, approvals, the hundredth contribution and a failed coin write (v5.17.1)
- Update the tagging, school approval and Littercoin documentation to match the simplified reward flow (v5.17.1)

## Session 2

- Share the photo summary reset between owner clears and admin resets, clearing both verification fields and preserving each path’s XP rules (v5.17.1)
- Queue affected map tiles for refresh after approval loss, school revocation or a move between tiles (v5.17.1)
- Cover both reset paths and tile updates in regression tests and update the tagging and clustering documentation (v5.17.1)
