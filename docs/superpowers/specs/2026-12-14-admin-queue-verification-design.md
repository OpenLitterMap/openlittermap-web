# Contributor verification from the photo queue

**Proposal for review · Updated 17 December 2026 · OpenLitterMap**

Keep review on one desktop screen. Reviewers can inspect a photo, correct tags and advance without scrolling the page. A superadmin can approve a contributor’s full eligible backlog from the same screen and send one thank-you email showing the actual count.

## Recommended delivery order

| Change | Ready when |
| --- | --- |
| 1. Review accuracy | Drafts survive navigation, all supported tags save correctly, ordering and dates are predictable, and teacher review takes precedence over personal trust. |
| 2. Desktop queue and map | The two-pane view fits a laptop. Reviewers can locate a point in a new tab without losing their place. This release can ship independently of bulk approval. |
| 3. Trust, approve and notify | The operation can resume safely, preserves reward accounting, updates map tiles and sends one accurate email. Enable the superadmin control only after the release checks pass. |

## 1. Review accuracy

**Protect edits.** Use a single handler for the button and keyboard. Show **Approve photo** and enable A only for an unchanged photo. After an edit, switch to **Save & approve** and E. Ignore A until the edits are saved or explicitly discarded. Reject empty, unresolved or invalid tag replacements. Keep the draft on errors and distinguish a successful save from a successful approval.

**Preserve observations.** Build a shared conversion between the queue response, editor state and save payload. Start from [the upload editor](../../../resources/js/views/General/Tagging/v2/AddTags.vue) and verify the result against the API. Support object, brand-only, material-only, custom-only and mixed observations. Keep existing combinations together, retain independent brand quantities, category and type IDs, and preserve true, false and unknown pickup values. Never infer an object from a brand. Test loading and saving the same data in the admin and facilitator queues before sharing the conversion. Keep their presentation independent.

**Keep drafts in memory by photo ID.** For a required two-factor challenge, hide admin data, complete verification in place and refetch the queue. Restore drafts only for the same authenticated reviewer and unchanged photo revision. Flag conflicts for review. Discard protected data on sign-out, lost access or a change of reviewer. Never replay a write automatically. Keep sensitive drafts out of URLs and persistent browser storage.

**Make results predictable.** Order by `created_at ASC, id ASC`. Treat Date To as inclusive using an exclusive bound at the start of the next day in the queue’s displayed time zone. Reset to page one on filter changes. Keep the applied filters distinct from form edits and ignore late responses.

**Preserve school review.** For a school submission awaiting teacher approval, evaluate the photo’s team before personal trust. Keep it private and pending until teacher approval, with no early metrics, achievement or reward processing. Cover both initial tagging and replacement. Test trusted and untrusted contributors, already teacher-approved records and ordinary community submissions.

## 2. One desktop screen

Use **one toolbar above two panes**. The current [queue](../../../resources/js/views/Admin/AdminQueue.vue) reserves 224 px for filters, 480 px for tags and about 45 px for pagination. At 1,280 px wide, a 384 px tag pane and collapsible filters increase viewer space from 576 px to 896 px before padding. Reclaim the footer and trim nested padding for portrait photos.

| Area | Keep visible | Reveal on demand |
| --- | --- | --- |
| Toolbar | Filters with active count, previous and next, position in filtered results, overall pending count, primary photo action | Filter form, jump to page, More menu for Reset tags and Delete |
| Photo | Map-linked ID, country, full image fitted to the available space | Zoom around the pointer and pan within the pane |
| Tags | Contributor name, ID and pending count, search, compact observations with names, quantities and pickup status | Contributor details and superadmin actions, one expanded tag editor at a time |

**Navigation.** Show the position across all filtered pages, for example “24 of 612”. Click it to jump to a page. Previous and Next cross page boundaries. After approval, show the next remaining photo in the same position, stepping back when the last page disappears. Keep controls in place during loading and filters accessible on empty results. Keep J/K and arrow navigation and use / for search. Escape dismisses the active dialog or menu first, then exits zoom, then clears search. Ignore review shortcuts during text entry, dialogs, loading and submission.

**Layout.** On this route, let navigation and any banner take their natural height within `100dvh`. Give the queue the remaining row, with `minmax(0, 1fr)` for the viewer and `clamp(340px, 30vw, 460px)` for tags. Scroll only the tag list during review. Keep search and the image stationary. Use queue-specific modes for [PhotoViewer](../../../resources/js/views/General/Tagging/v2/components/PhotoViewer.vue) and [TagCard](../../../resources/js/views/General/Tagging/v2/components/TagCard.vue). Keep one confirmed Delete action. Reserve the first line for the name and quantity, show extras beneath it and move XP details into the expanded editor.

**Map.** Include latitude and longitude in the queue response. Link the ID to `/global?lat={lat}&lon={lon}&zoom=17&photo={id}&load=true` using `target="_blank"` and `rel="noopener noreferrer"`. Announce the new tab in the accessible name. Use the same coordinate checks in the link and [single-point fallback](../../../resources/js/views/Maps/helpers/pointsHelper.js). Accept numeric zero, reject missing, blank, non-finite or unsupported coordinates and show “Location unavailable” when needed. Preserve existing map permissions.

**Counts.** Use `photos.total` for current matches, `stats.total_pending` for the global total and a separate server count for the selected contributor across all filters. Use [Photo::awaitingAdminReview()](../../../app/Models/Photo.php) throughout. Private, untagged, deleted, already approved and excluded records stay outside the operation.

## 3. Trust, approve and notify

Open contributor details from the name above the tags. Offer “Review this user” to apply the owner filter. Show the bulk action only to superadmins when the applied user matches the loaded photo’s owner. Disable it during loading, submission, pending filter changes or unsaved edits for that contributor. Keep it separate from A and E.

### Confirmation and progress

Open a fresh preview for the full contributor backlog. When the snapshot contains no eligible photos, leave trust unchanged and send no email. Use the admin dialog style and focus Cancel. Example with fictional counts follows.

> **Trust {username} (#{user ID}) and approve up to 612 photos?**
>
> Your filters match 24 photos. You’re approving up to 612 pending public photos by this contributor across every page, country and date. We’ll skip photos that change before approval.
>
> Trust takes effect with the first approval. Future eligible tags will be approved automatically. Removing trust later won’t undo approvals.
>
> We’ll send one email with the final count when processing finishes.
>
> **Cancel**　 **Trust & approve up to 612**

For an already trusted contributor, show **Approve all** and omit the trust change. Show progress in the contributor area even when the filtered queue becomes empty. For example, “400 of 612 checked · 397 approved · 3 skipped”. Preserve progress across reloads. On completion refresh the queue and country totals, retain filters and offer Clear filters. Report approvals, skips and email status separately.

### Implementation

The [users panel](../../../app/Http/Controllers/Admin/AdminUsersController.php) remains a separate, bounded action of up to 500 photos per click. A single confirmation here can cover thousands of photos and must survive the reviewer closing the tab. Short transactions make each batch recoverable without holding locks across the whole backlog. The trade-off is that trust and earlier approvals can remain in effect if a later batch fails. Show that state clearly and offer an authorized resume. Reversing approvals would require a separate design for subsequent edits, metrics and visibility.

1. **Freeze the selection.** Under the [superadmin route group](../../../routes/api.php), create a short-lived preview tied to the reviewer, contributor, trust state, current photo and exact eligible photo IDs with their tag revisions. Use a digest of the saved observations if timestamps lack sufficient precision. Ignore secondary filters for membership. Recheck permissions and two-factor proof on confirmation. Reject expired, mismatched or superseded previews. Changes in count alone do not invalidate confirmation. New arrivals and newly tagged older uploads stay outside the snapshot. Skip changed, ineligible or already handled photos.
2. **Persist progress.** Add `photo_approval_runs` for actor, contributor, expected trust, expiry, state, totals, XP and mail status, and `photo_approval_items` for run ID, photo ID, revision and outcome. Enforce uniqueness on the run/photo pair. Serialize confirmation per contributor and return the existing run on a repeated confirmation. Expire unused previews, retain the approved IDs for audit under the project’s retention rules and expose status only to authorized superadmins.
3. **Process short batches.** Return HTTP 202 and the run ID. Start with 100 items per job, one batch at a time per run. In each transaction, lock the run and selected rows in stable order, recheck owner, revision and queue eligibility, and conditionally transition to `ADMIN_APPROVED`. Commit actual changes, per-item outcomes and audit entries together. Grant trust with the first successful batch by setting `verification_required = false`. Leave email verification, roles and privacy unchanged. Pause on revoked authority, changed trust or a failure that exhausts retries. Preserve committed work, report partial state and resume only outstanding items. Never silently restore revoked trust.
4. **Account for changed photos.** Approval alone adds no Littercoin progress. Avoid replaying `TagsVerifiedByAdmin` for the backlog. Compare summary fingerprints and effective XP using [MetricsService](../../../app/Services/Metrics/MetricsService.php). Process only missing or stale metrics through that service and evaluate achievements once per affected contributor after reconciliation. Confirm any external broadcast requirements before release. Separately enforce one reward credit per photo across tagging, edits and all approval paths. Use a durable photo-level claim for the first eligible contribution, including teacher approval for school submissions. Preserve existing balances and avoid awarding historical credit from a missing processing timestamp.
5. **Refresh map data.** Populate missing tile keys for changed photos using [ClusteringService](../../../app/Services/Clustering/ClusteringService.php) and mark distinct affected tiles dirty in the batch transaction. Verify tile refresh separately from lower-zoom global and team rebuilds.
6. **Finish reliably.** Credit the initiating reviewer one XP per committed approval, including partial runs. Use an explicit reviewer ID, record the credit in the same database transaction as the corresponding items and reconcile Redis without replaying increments. Schedule the next batch after commit and recover stranded runs from persisted state. Start with three attempts, increasing backoff and a 45-second timeout below Redis’s 90-second retry interval. Measure queue latency and adjust batch size before rollout.
7. **Send once.** After all items reach a final outcome, use the number actually approved. Skip empty runs. Claim one notification per run, normalize and validate the current address with [EmailAddress](../../../app/Support/EmailAddress.php) and check [EmailSuppression](../../../app/Models/EmailSuppression.php) immediately before sending. Skip invalid or suppressed addresses. Show queued, accepted, skipped, failed or unknown status. Retry confirmed send failures separately. Reconcile uncertain provider outcomes before retrying. Email failure must never repeat an approval.

### Contributor email

**Subject**　Your OpenLitterMap account has been updated

> Hi {name},
>
> We’ve updated your OpenLitterMap account. You’re now a trusted contributor, and we’ve finally approved **{count} of your data points**. Thank you for your patience.
>
> Thank you for supporting OpenLitterMap and helping us train OpenLitterAI. We’re planning to release it to a small group of test users in 2027.
>
> The OpenLitterMap team

Use “Hi there” when a name is unavailable and “one of your data points” for a single approval. If trust was already in place or has since changed, use “Your OpenLitterMap data points have been approved” with a count-only opening. Count a photo once regardless of tag quantity. Review the time-sensitive pilot wording before release.

## Acceptance checks

| Scenario | Expected result |
| --- | --- |
| Drafts, keyboard actions, two-factor renewal and changed server revisions | No silent draft loss, unintended approval, automatic resubmission or cross-account restoration. |
| Mixed tags, brand quantities, unknown pickup state and tags without objects | A quantity edit survives a full load, save and reload without changing unrelated data or inventing a tag. |
| Identical timestamps across pages, end-of-day records, empty results and last-page removal | Stable order, inclusive dates, correct counts and usable navigation. |
| 1,280 × 720, 1,366 × 768 and 1,440 × 900, plus 125% zoom | No page scroll or clipped controls. Verify with navigation and banner visible. Four compact rows fit at 1,280 × 720. A 25-row list scrolls independently. |
| Point outside the first map page, zero latitude or longitude, invalid location | The correct point opens in a new tab or the link is unavailable. Queue position and drafts survive. |
| Trusted and untrusted school contributors | Only teacher approval publishes a pending school submission and triggers its initial credit. |
| 612 previewed, three approved elsewhere, two edited and a new arrival | 607 approvals, five skips, 607 admin XP and one email reporting 607. The new arrival is excluded. No duplicate Littercoin progress. |
| Duplicate confirmation, concurrent reviewers, worker crash after commit, revoked trust or retry | One active run per contributor. Resume safely, preserve audit history and stop on revoked authority. |
| Current and stale metrics, missing tile keys, mail suppression and uncertain delivery | Only necessary metrics work runs. Affected tiles refresh. No unsafe resend or duplicate credit. |
| Rehearsal with 5,000 synthetic photos, real listeners and fake mail | Measure request time, locks, worker throughput, queue latency and recovery. Confirm ordinary reviews remain usable. |

**Baseline** — The existing [queue](../../../tests/Feature/Admin/AdminQueueTest.php) and [trust](../../../tests/Feature/Admin/AdminTrustTest.php) suites passed locally with 26 tests and 88 assertions. The checks above describe proposed behavior.
