# Migrate one object tag

`olm:migrate-tag OLD NEW` updates one object at a time and preserves categories by default. It does not require a source CLO or run `GenerateTagsSeeder` in production.

Use the [production rehearsal order](../audit/RemainingTagMigrations.md#production-rehearsal-order) for sequential previews, local completion evidence and pending approvals. The historical backlog records the original counts and proposals.

## Sequential Ready migrations

For a later approved window, use the terminal on one node. First rehearse the same selection on a fresh production copy and follow the [backup and write freeze procedure](#rehearsal-and-production-window). Keep the terminal attached for the entire run. No worker is needed.

```bash
php artisan olm:migrate-approved-tags
php artisan olm:migrate-approved-tags --limit=3
```

Both commands are read-only. The first previews every **Ready** row in the live admin catalogue. The second selects the three smallest by affected record count, breaking ties by source key. The output lists skipped rows and shows the scope of each replacement, category move and repair. Check the planned quantities, saved tags, material additions and XP changes against the rehearsal. Use the individual command for a specific mapping.

After confirming the scope, choose **one** of these commands. The first limits the run to three mappings. The second selects all currently Ready mappings.

```bash
php artisan olm:migrate-approved-tags --limit=3 --apply
php artisan olm:migrate-approved-tags --apply
```

Each invocation reads the current backlog afresh. Apply holds the same MySQL lock as the single command, previews the entire selection before writing and asks once for confirmation. It checks the global processed photo count against Redis. Before each migration it checks the current recommendation, source category counts and object counters. It then invokes `olm:migrate-tag` synchronously, with Redis enabled. Each migration must clear its scoped source rows and applicable saved tags. The runner compares old and new object counter changes in the affected global, location and user scopes for processed, non-deleted photos. Same-object moves and repairs should leave those counts unchanged. Complete the other checks in the runbook before reopening writes.

On failure the runner exits immediately. Earlier commits remain in place. Keep writes paused and reconcile the reported mapping before continuing, especially if SQL completed but a Redis check failed. A **Resume** row blocks batch apply. Use the original single command and mapping options for an interrupted migration. After verification, preview the remaining Ready rows again. Repeating a limited run selects the next smallest pending mappings.

## Dumping sizes

The catalogue migration adds `civic/dumping` alongside `dumping/dumping`. Both links share the same object and allow `small`, `medium` and `large`. Submit the category or CLO even when a size is supplied. The migration leaves existing photo tags, saved selections and scores unchanged.

Keep the legacy `other/dump` move on hold until the original size fields have been reconciled. Preserve each original `photo_tags.id` and its extras. Treat `dumping.small`, `dumping.medium` and `dumping.large` as separate quantity fields. A photo can contain several sizes as well as a separate unsized `other.dump`. A quantity alone cannot identify a size. Review the [historical counts](../audit/RemainingTagMigrations.md#dumping-size-review) before any backfill.

## Local admin interface

Install the `tag_migration_runs` and `tag_category_moves` schema migrations and open `/admin/tags` as a superadmin. The page reads the current database. Recommendations in `config/tag_migrations.php` list the reviewed categories, destination, optional type and any hold. For whole-object replacements, review every category on a shared object together. An unexpected category, existing source type or incompatible destination prevents a new confirmation.

**Update Tags** is available automatically in the local environment. Local Horizon, included in `composer dev`, starts one dedicated tag migration worker. Reload configuration and restart the worker after changing recommendations. Staging and production stay preview-only. If running without Horizon, start the worker in a separate terminal.

```bash
php artisan queue:work tag-migrations --queue=tag-migrations --timeout=7200 --tries=1
```

The preview shows before and after tags for verified public examples. The XP projection uses every observation on each affected photo, including extras and pickup credit. It compares rebuilt photo XP with stored photo XP. The net change is separate from leaderboard credit. The report in **Migration history** uses committed counts for that run, including only the batches completed on a retry.

After a passing preview, choose **Update Tags** within ten minutes. Local web runs use `--mysql-only`. The migration updates tags, saved selections where applicable, summaries, XP, MySQL metrics and processed photo snapshots. It skips the Redis counter comparison, ping and metric updates. Redis still delivers queued jobs. Cached statistics can remain stale until a separate rebuild. The standard CLI and production procedure below keep the usual Redis updates.

The worker rechecks authority and source data, then invokes `olm:migrate-tag` with the previewed mapping. A job that waits over ten minutes fails before applying. Cancel queued work on the page if necessary. After a worker timeout, use **Recover stalled run** only after inspecting the worker and command lock. A new matching preview resumes committed work. Check **Migration history** for output. When the dashboard sees a new successful run, it refreshes the loaded tag catalogue and signals other tabs on the same origin through browser storage. Open editors keep their unsaved edits.

### Crisp packet sizes

Preview and apply each source separately. Both become `food/crisp_packet`. The `crisp_small` source receives type `small` and `crisp_large` receives type `large`. Each job enables its size on the destination in the source retirement transaction. Both orders work. Existing crisp packets keep their recorded types, including null for unspecified size.

Local read-only previews

```bash
php artisan olm:migrate-tag crisp_small crisp_packet --type=small --prepare-type --mysql-only
php artisan olm:migrate-tag crisp_large crisp_packet --type=large --prepare-type --mysql-only
```

### Glass jars and washing-up bottles

`glass_jar jar --material=glass` keeps each Food observation, adds the glass material once where missing and retains other extras. The admin preview counts material additions and projects XP using the quantity on each affected observation. Saved quick tags for that source require separate review. For a retry, include the same material argument.

`washingUp bottle --type=washing_up_liquid --prepare-link=other` creates the Other link and type if absent. Existing bottle observations keep their categories. Future bottle submissions without a category follow the usual Other fallback and receive no inferred type.

### Iced tea and electronics

Both soft drink bottles and cans use the `iced_tea` type. The bottle migration enables that type while preserving `tea` for ordinary tea.

The two electronics moves target `electronics/item` with types `small` and `large`. Each command uses `--prepare-link=electronics` to create the link if needed and enable its selected type. Run them in either order. The existing `art/item` observations stay separate.

### Industrial oil

Use `php artisan olm:migrate-tag oil oil_container --repair-link=industrial` to preview the approved repair. Apply restores `industrial/oil` for future tagging and moves only unlinked, untyped legacy observations to the existing `industrial/oil_container` link. Linked oil observations and saved quick tags stay intact, including on retries. The command refuses to retire `oil`.

### Marine bag repair

**Preview** on the `bag` row counts only `marine/bag` observations with a null `category_litter_object_id`. **Apply** creates missing Marine and Other links for the existing object and fills in the Marine link on those observations. The key stays active. The repair preserves Food records and saved quick tags. It adds Other for future tagging and leaves `other/plastic_bag` separate.

The local read-only preview is `php artisan olm:migrate-tag bag bag --repair-link=marine --mysql-only`. The reviewed rule fixes the source category and the links to prepare. After an interruption, repeat the preview to see only the remaining unlinked records.

### Medium plastic replacement

Preview `marine/mediumplastics → marine/medium_plastic` and choose **Apply**. The job creates the approved object and Marine link if missing, with plastic as a material option. Catalogue creation and source retirement share a transaction. The observations keep their categories and recorded materials.

The local read-only preview is `php artisan olm:migrate-tag mediumplastics medium_plastic --prepare-link=marine --mysql-only`.

### Balloon replacement

Preview `balloons → balloon` and choose **Apply** once for both categories. The job reuses `other/balloon` and creates `marine/balloon` with plastic and latex as material options if the link is missing. Each observation keeps its original category, quantity and recorded materials.

The local read-only preview is `php artisan olm:migrate-tag balloons balloon --prepare-link=marine --mysql-only`.

### Straw replacement

Preview `straws → straw` and choose **Apply**. The job reuses `softdrinks/straw`, creates any missing `marine/straw` and `alcohol/straw` links with their configured materials, then updates both source categories in place. The alcohol link is for future tagging. Link creation and source retirement share a transaction. Photo updates use the usual resumable batches.

The equivalent local read-only preview is `php artisan olm:migrate-tag straws straw --prepare-link=marine --prepare-link=alcohol --mysql-only`.

### Category moves

An approved category move has a destination category and no hold in the recommendations. It shows as **Ready** once the destination and XP checks pass. The destination stays fixed. Preview and confirm with **Update Tags** to run it. A partially completed move keeps its recorded destination on resume.

Choose **Preview move** on a configured unlinked pair such as `sanitary/facemask`. Accept the suggested `medical/face_mask` or use **Change destination** to select an existing category, object and optional permitted type. After changing a selection click **Preview selection**, then type the custom destination when prompted. Check excluded records before choosing **Update Tags**. Web moves preserve per-item XP unless a locked recommendation specifies the exact `approved_xp_delta`. For `other/bagsLitter → civic/bags_litter` this is +9 XP per bag. Any different rate requires another review.

The equivalent command previews the move. Use both category flags together and add `--apply` only after the backup and write freeze below.

```bash
php artisan olm:migrate-tag facemask face_mask --from-category=sanitary --to-category=medical
```

Only untyped observations of the specified object in the unlinked source category move. The source object stays active. Other categories, saved quick tags and existing destination observations stay intact, including when both object keys are the same. Explicit submissions to the unlinked source pair remain invalid. Apply records the destination in `tag_category_moves` so retries must use the same mapping.

### Random litter

The targeted `2026_12_23_000002_prepare_random_litter_destination` migration adds `other/random_litter` to an existing catalogue. Fresh installs get the same link from `TagsConfig`. This step leaves the legacy observations in place. Refresh **Needs attention** and preview `randomLitter → random_litter` without a type. Choose **Update Tags** to apply the preview.

## Plastic bags first

```bash
# Preview only — no changes
php artisan olm:migrate-tag plasticBags plastic_bag

# Apply after the checks below, with writes paused
php artisan olm:migrate-tag plasticBags plastic_bag --apply

# Same preview after completion reports Already applied
php artisan olm:migrate-tag plasticBags plastic_bag
```

The old `plasticBags` object records `plastic_bag` as its replacement. Existing `photo_tags` rows get the new object ID and the destination category's CLO ID. Row IDs, categories, quantities, collection status, extras and both observation timestamps stay unchanged. Existing `plastic_bag` observations stay unchanged too.

During migration, each committed batch prints the percentage complete, migrated/total photo-tag records and batch time. Progress covers the records remaining at the start of this invocation; a resumed run starts at 0% of its remaining work. It advances only after a batch commits.

After applying, the command prints the photo-tag records and total quantity migrated, photos with regenerated summaries, saved quick tags repointed, remaining source records and quick tags, and current destination totals. Migrated counts cover **this invocation only**: a resumed run counts only its remaining work, and an already-completed replay reports zero migrated. Destination totals include existing observations across all categories and types. This summary does not certify XP, exports or Redis reconciliation; those checks remain separate.

Every affected photo gets a regenerated summary using the existing XP rules; `photos.updated_at` changes. Previously processed, non-deleted photos get metrics deltas, regardless of verification level. Unprocessed school photos wait for approval. Soft-deleted photos get corrected rows and summaries without metrics updates. The command does not approve or publish photos.

Old object submissions and old CLO submissions resolve through the recorded replacement before saving. Retired objects disappear from the catalogue, search and generated top tags. Saved quick tags move to the destination CLO; their other fields stay intact, except an explicitly recorded replacement type overrides their type.

Those discovery queries explicitly use `LitterObject::active()`, which delegates to `retired(false)`. `retired()` selects retired objects. There is no global scope: ordinary lookups must still find `plasticBags` for stale submissions, migration retries and replacement chains. See [object scopes](Tags.md#active-and-retired-objects).

## What else changes when a key is renamed?

The command updates stored data. It does **not** rename references in PHP, JavaScript, translations or the mobile app. Review these references for every approved mapping.

For `plasticBags → plastic_bag`:

- **Catalogue:** `TagsConfig` already declares `other/plastic_bag`. The replacement object and its category/object entry (CLO) already exist in the fresh local database. Confirm they exist in the deployment database too; no production seeder is needed for this mapping.
- **Brand configuration — updated:** all 12 associations in `app/Tags/BrandsConfig.php` now use `plastic_bag`. For example, Aldi's `other` objects contain `plastic_bag`. No current runtime reader of this configuration was found; the change keeps its associations consistent. It does not update stored brand relationships or require running the old brand tooling.
- **Translations — updated:** `"plastic_bag": "Plastic Bags"` is present under `litter.other` in `resources/js/langs/en.json`, which the current web app loads, and under `other` in `resources/js/langs/en/litter.json`. The old entries remain so historical data can still display a label. Deploy the rebuilt frontend to deliver the new translation.
- **Photo summaries:** the command regenerates affected summaries with the new object ID and key. For example, five `plasticBags` become five `plastic_bag`; the quantity stays five.
- **Downloads:** newly generated CSV exports read the updated catalogue and summaries, so they use `plastic_bag`. The command does not rewrite previously generated or downloaded files; generate a fresh export to see the change.
- **Suggestions and saved choices:** the server hides the retired object from new suggestions and updates saved quick tags that reference its CLO. An already-open app can still hold an old catalogue; supported stale submissions use the recorded replacement when saved. Refresh the catalogue during smoke checks.
- **Mobile app — still to check:** inspect its own key references and translations, then check a supported build with a refreshed catalogue and a stale submission. This web-repository review does not verify the mobile repository.

Keep `plasticBags` where it describes the old data:

- Historical conversion definitions in `OldTagsConfig` and `ClassifyTagsService`, and old repair scripts.
- Migration tests, command examples and audit records showing the old-to-new mapping.
- Legacy translations needed to display old data. The older `plastic_bags` database columns are separate historical fields; do not rename them with this object migration.

Before deployment, build the frontend and check the displayed label and a fresh export. The configuration and translation edits above ship with the application; running `--apply` alone does not deploy them.

## Recorded tag updates and seeding

Local database check on 2026-10-11: `olm_postmig_7` records two retired objects. This is local execution evidence, not a record of production deployment or completed reconciliation.

| Old key | New key | Replacement type | Local state |
| --- | --- | --- | --- |
| `plasticBags` | `plastic_bag` | None | Local retirement recorded on `2026-09-14`; zero old photo-tag records remain. |
| `energy_can` | `can` | `energy` | Local retirement recorded on `2026-10-11`; zero old photo-tag records remain. SQL checks passed; Redis reconciliation remains outstanding. |

The brand configuration and English translations have been updated for plastic bags. The energy-can run moved 20,498 observations representing 20,931 items locally; its subsequent Redis audit found inconsistent counters. See the [current backlog and completion notes](../audit/RemainingTagMigrations.md#completed-locally). Add further completed mappings only after checking their recorded replacements and remaining data, and record any outstanding reconciliation separately.

- **Fresh database:** `GenerateTagsSeeder` reads `TagsConfig`, which already declares `other/plastic_bag`. It creates the current object and CLO without needing to create or migrate `plasticBags`.
- **Existing database:** run the reviewed `olm:migrate-tag OLD NEW --apply` command separately, with the write freeze and verification described here. The command records the old object's replacement and updates its existing observations.
- **Normal seeding:** do not call data-migration commands automatically from `DatabaseSeeder` or `CreateAllTagsSeeder`. A seed would then change observations, summaries, XP and Redis, and a fresh database may not even contain the old object required by the command.
- **Multiple mappings** can run through the explicit [sequential command](#sequential-ready-migrations) after review. Seeding never initiates a batch.

## Supported mappings and limits

For an ordinary replacement, both objects must already exist. The destination must be active and have a CLO in each source category with observations or saved quick tags. Empty source CLOs do not require destinations. Approved link, object and type preparation are described below.

```bash
# Energy-can mapping — completed locally; review and rehearse separately for production
php artisan olm:migrate-tag energy_can can --type=energy
php artisan olm:migrate-tag energy_can can --type=energy --apply
```

The categories must already exist. Prepare destination CLOs and types separately unless the exact mapping allows `--prepare-link` or `--prepare-type` in `config/tag_migrations.php` and declares the links or type in `TagsConfig`. A missing object can be created with its approved link only when the mapping also allows `prepare_object`. The command runs no seeders. Plastic bags and energy cans already have their required destinations in the checked local catalogue.

Source observations with a null category or an existing type are refused. Incompatible destination types or saved quick-tag types stop the run before retirement. The same checks run in preview and apply.

The preview reports the per-item XP difference without blocking the migration. Every affected photo is rescored using current rules, including its other observations; XP is not frozen or deferred by this command. A zero per-item delta does not promise zero whole-photo XP drift. Changes to XP rules and any later bulk rescore remain separate work.

The latest non-null type recorded in an object replacement chain wins. Without a recorded type, a supplied type must be allowed at the final destination or the API returns 422 atomically. When no category is supplied, filter links for both active and retired objects by the effective type first. Prefer a compatible `other` CLO, then require a single remaining choice. Ambiguous choices return 422. Explicit object-format categories are preserved or rejected. See [API contract](API.md).

Matching retries resume the remaining rows; conflicting object/type arguments fail. A completed A → B can be replayed after B → C. B → C is refused while an earlier migration into B still has source rows or quick tags. The command uses one MySQL advisory lock for the entire apply, with source and destination row locks in ID order during retirement. It checks lock ownership and Redis connectivity before each batch of 200 photos. This does not replace the write freeze.

## Rehearsal and production window

The first window below covers plastic bags only. For later approved windows, take the scoped commands from the [production rehearsal order](../audit/RemainingTagMigrations.md#production-rehearsal-order). Run one at a time under the same write freeze, verifying each result before starting the next. Confirm the schema and catalogue prerequisites for every selected command during rehearsal.

1. Record the candidate commit, MySQL/Redis identities and versions, and reviewed mapping arguments. Rehearse on a **fresh disposable production copy** with production-compatible runtimes. `olm_postmig_7` initially had 10,051 `plasticBags` observations and no retirement columns, but now contains the user's completed plastic-bag run; it is no longer an untouched baseline. Use a fresh import or a verified pre-run backup for a new rehearsal, and install the retirement schema on that disposable copy before previewing the command. Earlier `_6` figures are historical evidence too.
2. Take verified database backups. Record source rows/quantities by category, destination totals, extras, saved quick tags, per-photo/user XP, MySQL metric values, and Redis object counts in every affected global/location/user scope. Record unresolved combinations separately; this command does not fix unrelated tags.
3. Measure the actual mapping, including batch time, summary regeneration and verification. Earlier estimates were about 51 photo batches for plastic bags and 103 for energy cans; size the window from the fresh rehearsal, not those estimates.
4. Freeze uploads, tag edits, approvals and other writes on **every node**. Drain in-flight requests, pause schedules and workers, and verify they are stopped. `horizon:terminate` alone allows a supervisor to restart workers.
5. Deploy the candidate code and apply its two schema migrations with `php artisan migrate --force`. Confirm no unrelated pending migrations will run. Schema and replacement-aware application code must both be live before writes reopen. Clear/restart long-lived application processes as appropriate for the deployed runtime.
6. Run the dry run and review its used categories, destinations, quantities, quick tags, type and XP warning. Apply **only** `plasticBags → plastic_bag`. Do not run `GenerateTagsSeeder`, `composer seed:tags`, `olm:v5` or the temporary brand relationship tooling in this window.
7. Confirm no source observations or source quick tags remain. Compare observation IDs and fields, extras, summary keys and totals, photo/user XP and MySQL metric values against the baseline. Verify the existing new-tag ×5 observation is unchanged. Execute wide and long CSV exports and check the new keys and quantities. Replay must be a no-op.
8. Verify Redis old-object counts decreased by the moved processed quantities and new-object counts increased by the same amount **in each affected scope**, including user scopes. Exclude unprocessed and deleted photos. Global/location object counts use `RedisKeys::objects($scope)`; user object counts use `{u:ID}:tags` fields `obj:OBJECT_ID`. Other tags, aggregate litter, XP and rankings must reconcile with the rehearsal. Do not rely on the command's success message alone.
9. Smoke-test stale object and CLO submissions, ordinary editing and school approval. A mixed photo with another unresolved category/object combination can still reject an edit; acknowledge this limitation rather than claiming it is fixed. Resume traffic only after checks pass.

An interrupted run keeps writes paused. Each completed photo batch is committed; an incomplete batch rolls back. Inspect the error and rerun the exact approved arguments. Do not roll back schema/application code after retirement: stale requests still need the resolver. Restoring pre-migration data requires the backup and a coordinated outage.

## Redis recovery

MySQL and Redis do not share a transaction. Redis failures can leave SQL committed; the collector logs failures, so even a successful command needs independent delta verification. Re-running `processPhoto` cannot repair counters when the stored fingerprint already matches.

The existing recovery command is:

```bash
php artisan olm:redis:rebuild
```

It confirms before flushing the configured Redis database, then replays **all processed non-deleted photos**, using `processed_tags` and `processed_xp`. SQL metrics totals alone cannot reconstruct per-object hashes. Check the target Redis database and all of its contents first, and measure this full rebuild on the rehearsal copy. Keep writes paused through recovery and verification. Do not use `--no-flush` against populated counters: replay adds counts again. A shared Redis database needs a separate reviewed recovery procedure.

Before flushing Redis, back up each user’s `littercoin_progress` field. Restore those fields after the rebuild and verify them before resuming writes. Photo replay cannot reconstruct [partial progress](Leaderboards.md#rewardlittercoin).

## Follow-up PRs

Use `bugs/2026/08/plastic-bag-count` as a source of reviewed implementations and regression tests. The comparison below was made against its tip `8f4e4087`. Port each useful change onto the merged command branch and test it there; the old branch's CLO redirects and historical catalogue are different from this release's object replacements.

The current PR already carries the single-object command, replacement-aware submissions, saved quick-tag migration, retired-object filtering, ownerless metrics fixes and test-database protections. Keep those implementations when bringing over follow-up work.

### Recommended order

1. **Preserve tags through every editor.** The verification branch shares `hydrateReviewTags()` and `buildReviewPayload()` across uploads, admin review, school review and team photo details. `ReviewTagRoundTripTest` exercises the JavaScript conversion functions with the actual Laravel endpoints. Keep browser checks for the card interactions and search. See [Tag editing](Tags.md#edit-mode).

2. **Allow safe edits while other tags await migration.** This is the main gap the original branch solved through global historical-CLO preparation. Do not copy that requirement into this rollout. Proposed behaviour: when a photo contains `plastic_bag ×2` and an unresolved `randomLitter` observation, changing bags to 3 should preserve the existing `randomLitter` observation unchanged. Design an explicit way to identify and preserve an existing observation, scoped to the authorised photo; do not accept arbitrary new category/object combinations. Changes to the unresolved observation itself still need a defined validation rule. Prove this with a mixed-photo round trip on an unprepared catalogue. Earlier evidence found 3,156 mixed plastic-bag photos and 179,467 other unresolved observations after a plastic-bag run; recount on the fresh rehearsal copy. PR 1 alone does not close this gap.

3. **Make integrity checks useful for staged migrations.** Adapt the original verifier's missing-combination checks, scoped-repair safeguards and recount-after-repair tests. Report remaining observations and quick tags on retired objects, and broken object replacement chains, using this branch's schema. Distinguish missing catalogue entries from stale stored CLO IDs and legitimate extra-only observations. Explain exactly what `--fix` can repair; it must not invent taxonomy. Test that a photo-scoped repair cannot modify another photo. Do not copy checks for historical or redirected CLO columns that this branch does not have.

4. **Review historical typed-object XP.** The verification changes score each observation using its object and type, including the migration preview. A later edit or migration can change XP for an existing photo. Measure the effect on a current copy and decide on any bulk rescore separately.

5. **Make achievement seeding repeatable.** Port the insert-only timestamp behaviour and repeat-execution tests, including definitions with null tag IDs. Preserve existing achievement definitions and `user_achievements`. Decide separately how achievements attached to retired objects should be treated; the timestamp fix does not transfer them. Run any approved seeding outside the tag-migration window, off peak.

6. **Support already-typed observations when needed.** Define how to preserve or replace the existing type and cover interruption and replay before enabling these migrations.

### Later migrations do not each need a new PR

- Plastic bags and energy cans have been applied locally; production runs still require separate review, rehearsal and reconciliation. Other supported mappings can follow independently from the [remaining migration list](../audit/RemainingTagMigrations.md).
- A mapping needs code changes only when its destination declarations, translations, brand configuration or required command behaviour are missing. Review those references as described above.
- Confirm meaning before execution: for example, whether a legacy size distinction should be retained. Do not turn an unreviewed inventory into an approved execution list.

### Work from the original branch that is not required for parity

- Global historical-CLO preparation, `is_selectable` and production `GenerateTagsSeeder` runs belonged to the earlier rollout plan. They are not prerequisites for individual migrations.
- Do not add the old CLO retirement schema or duplicate command alongside this command. Category-specific redirects require their own later design.
- Keep the first run manual and explicit. Use the sequential command for later reviewed batches.
- Deprecated-column removal and broad resolver refactors remain separate architectural work. Neither is needed to rename plastic bags.
- A mounted-browser automation harness was not delivered by the original branch. It remains separate new infrastructure, not missing coverage that can simply be copied.

Brand configuration and translation updates for plastic bags belong in the current release, as listed above; they are not deferred by this follow-up sequence.

## Release evidence

Local test results below do not substitute for the fresh-copy rehearsal or CI on the final commit. CI currently runs PHP 8.3/MySQL 8.0/Redis 7, without Node, for pushes and PRs targeting `master` or `upgrade/tagging-2025`. Open a PR to a configured target so the exact release candidate receives CI.

Before production, attach the tested commit, approved arguments, fresh-copy timings and reconciliation results, remaining unresolved counts, and manual smoke-check results. Production execution remains a separate action. No browser or production rehearsal is implied by endpoint-backed tests.

### Local verification — 2026-09-14

- Tested the uncommitted working tree on `fix/tags/migrate-tag`, based on `ac688aa6`, using PHP 8.3.16, local MySQL `olm_test` and Redis database 2.
- Full PHPUnit suite: **1,388 tests, 6,997 assertions, zero failures, one skipped**. The existing `TypesCheckerTest::test_it_unlocks_per_type_achievement` skips because its fixture has no types; achievement changes remain follow-up work.
- `npm run build` passes, with the existing large-chunk warning. PHP syntax and `git diff --check` pass.
- Covered missing source CLOs, dry runs, stale object/CLO submissions, type rules, quick tags, observation/extras/timestamp preservation, school approval, ownerless/deleted photos, retry agreement, chains and actual wide/long CSV output. Automatic destination creation was covered in that earlier run but has since been removed; destinations now require separate preparation.
- The interruption test commits 200 photos, fails the next batch, resumes the remaining photo and verifies replay and Redis rebuild without double-counting. A second MySQL connection verifies advisory-lock contention. This is exception-based interruption coverage, not a process-kill rehearsal.
- No mounted browser session, concurrent editor execution, final-commit CI or fresh production-copy rehearsal was run. Production and `olm_postmig_6` were not modified. Those deployment checks remain pending.
