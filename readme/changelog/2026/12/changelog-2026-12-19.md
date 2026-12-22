# 2026-12-19

## Public
OpenLitterMap update 🏫 School photos stay private until they have tags and a teacher approves them. Students can still view approved photos, and teachers can correct the tags. If someone edits a photo during review, teachers see a warning before they can delete it or undo approval.

## Session 1

- Limit school photo review and participant management to the school leader and authorized members of that school. (v5.17.1)
- Use the same student pseudonyms in safeguarded photo lists, details and saved edits, and identify participants by slot in member stats. (v5.17.1)
- Keep untagged school photos private and open approved uploads in a read-only view for owners until a teacher revokes approval. (v5.17.1)
- Check photo revisions before revocation and deletion, refresh stale reviews and skip delayed metrics for revoked school photos. (v5.17.1)
- Keep photo summaries and editors in the same tag order so saving unchanged observations preserves the photo’s pickup status. (v5.17.1)
- Update school review, upload and metrics guidance for the new approval checks and tag ordering. (v5.17.1)

## Session 2

- Calculate brand, material and custom tag XP directly from the photo summary totals. (v5.17.1)
- Remove unused team photo store state and send explicit photo IDs for approval and revocation. (v5.17.1)
- Generate dashboard age labels alongside the UTC date ranges and use the open-ended range for the oldest group. (v5.17.1)
- Clarify the photo limit, trust changes and email behavior for the Users panel and queue approval actions. (v5.17.1)

## Session 3

- Reconcile tag counts and XP when owners clear tags, retaining upload credit and leaving pending school photos uncredited. (v5.17.1)
- Preview XP gains and losses against the saved photo score and show the tag total in the breakdown. (v5.17.1)
- Explain deferred school XP and report duplicate submissions without claiming another reward. (v5.17.1)
- Use one frontend scoring function for the tag cards, header breakdown and total. (v5.17.1)
- Remove the unused legacy tagging header and its separate XP calculation. (v5.17.1)
- Check preview totals against PHP scores and cover clearing, retagging and save notifications. (v5.17.1)

## Session 4

- Move the historical Littercoin claim backfill out of the migration into `littercoin:backfill-reward-claims`, and simplify it to claim every tagged photo. (v5.17.1)

## Session 5

- Record private community uploads immediately so tagging credits the upload bonus only once. (v5.17.1)
- Count objects, materials, brands and custom tags consistently on creation, edits and deletion, with only objects contributing to litter totals. (v5.17.1)
- Test public and private upload credit through clearing and retagging, plus standalone details through editing and deletion. (v5.17.1)
- Document the initial Littercoin backfill and its retry window before workers and writes resume. (v5.17.1)
