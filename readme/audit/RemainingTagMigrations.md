# Remaining tag migrations

## Production rehearsal order

**24 December 2026.** Local verification on `olm_postmig_7` confirms 71 completed changes, comprising 45 object replacements, 14 category moves and 12 link repairs. The local admin backlog is empty.

Each line is a **read-only preview**. Use this sequence to rehearse on a fresh production copy and select the scope for a maintenance window. Local completion alone gives no information about production completion or approval. Keep the rollout record separately. Follow the [production runbook](../docs/PostTagMigrationClean.md#rehearsal-and-production-window), including its first-window scope, backup and write freeze.

For each approved step, preview, compare the affected categories, quantities, saved tags and XP with the rehearsal, then append `--apply` to that exact command. Omit the local-only `--mysql-only` flag. Verify the result before continuing. Stop on failure or unexpected differences. After resolving an interruption, repeat the same preview and resume with the same arguments. Skip a completed step only after verifying its destination and remaining counts.

### Dumping size review

Keep `other/dump` out of the Ready batch. A local comparison on 24 December found 1,744 photos with positive legacy size quantities and untyped v5 observations. The 1,760 size entries include 928 small (2,694 items), 508 medium (3,453 items) and 324 large (14,333 items). Fourteen photos have multiple sizes. On 69 photos, a separate `other.dump` has the same quantity as a sized entry. Preserve source identifiers before combining categories. Recheck each database independently.

The old size columns are still present. Restoring those quantities at the current 10, 25 and 50 XP rates would increase base object XP by 809,435 on this copy, before whole-photo and credit checks. Review that separately. The Civic catalogue link leaves the observations untouched.

### Earlier local replacements

These 34 replacements predate the admin run history. The recorded destination and type agree with the catalogue rules. No source observations or saved quick tags remain locally.

```bash
php artisan olm:migrate-tag plasticBags plastic_bag
php artisan olm:migrate-tag energy_can can --type=energy
php artisan olm:migrate-tag beer_can can --type=beer
php artisan olm:migrate-tag trafficCone traffic_cone
php artisan olm:migrate-tag wine_bottle bottle --type=wine
php artisan olm:migrate-tag beer_bottle bottle --type=beer
php artisan olm:migrate-tag bottletops bottle_cap
php artisan olm:migrate-tag brokenglass broken_glass
php artisan olm:migrate-tag spirits_bottle bottle --type=spirits
php artisan olm:migrate-tag buoys buoy
php artisan olm:migrate-tag fishing_nets fishing_net
php artisan olm:migrate-tag shotgun_cartridges shotgun_cartridge
php artisan olm:migrate-tag cableTie cable_tie
php artisan olm:migrate-tag overflowingBins overflowing_bin
php artisan olm:migrate-tag posters poster
php artisan olm:migrate-tag condoms condom
php artisan olm:migrate-tag earSwabs ear_swabs
php artisan olm:migrate-tag wetwipes wipes
php artisan olm:migrate-tag cigarette_box box --type=cigarette
php artisan olm:migrate-tag filters rolling_filter
php artisan olm:migrate-tag rollingPapers papers
php artisan olm:migrate-tag tobaccopouch pouch --type=tobacco
php artisan olm:migrate-tag vapeOil vape --type=e_liquid_bottle
php artisan olm:migrate-tag vapePen vape --type=pen
php artisan olm:migrate-tag fizzy_bottle bottle --type=soda
php artisan olm:migrate-tag juice_bottle bottle --type=juice
php artisan olm:migrate-tag juice_carton carton --type=juice
php artisan olm:migrate-tag milk_bottle bottle --type=milk
php artisan olm:migrate-tag milk_carton carton --type=milk
php artisan olm:migrate-tag pullRing pull_ring
php artisan olm:migrate-tag soda_can can --type=soda
php artisan olm:migrate-tag sports_bottle bottle --type=sports
php artisan olm:migrate-tag straw_packaging straw_wrapper
php artisan olm:migrate-tag water_bottle bottle --type=water
```

### Completed local admin runs

These nine runs covered 41,962 records. Each run reported zero remaining source records in its scope. Prepare [the random litter destination](../docs/PostTagMigrationClean.md#random-litter) before its preview. For `bag`, verify the Marine and Other links and count only unlinked Marine records. Existing Food tags stay intact.

```bash
php artisan olm:migrate-tag randomLitter random_litter
php artisan olm:migrate-tag facemask face_mask --from-category=sanitary --to-category=medical
php artisan olm:migrate-tag straws straw --prepare-link=marine --prepare-link=alcohol
php artisan olm:migrate-tag crisp_small crisp_packet --type=small --prepare-type
php artisan olm:migrate-tag gloves gloves --from-category=sanitary --to-category=medical
# Historical only. Reconcile dumping sizes before moving other/dump.
# php artisan olm:migrate-tag dump dumping --from-category=other --to-category=dumping
php artisan olm:migrate-tag balloons balloon --prepare-link=marine
php artisan olm:migrate-tag mediumplastics medium_plastic --prepare-link=marine
php artisan olm:migrate-tag bag bag --repair-link=marine
```

### Completed local MySQL batch

These 27 commands ran sequentially through Artisan with `--apply --mysql-only` on 24 December. They updated 9,097 records representing 14,269 items on 8,928 distinct photos. All destination checks and photo summary comparisons passed. Every command below returned zero remaining source rows on replay in preview mode. The batch excluded oil, which was approved and run separately below.

Run `dogshit` and `dogshit_in_bag` separately. The `glass_jar` change preserved six existing glass labels and added 125 (+364 XP). The approved `bagsLitter` move added 9 XP per bag (+20,151 XP). Photo, processed photo and user XP totals each rose by 20,515 locally. Recheck the totals for each environment.

```bash
php artisan olm:migrate-tag dogshit dogshit --from-category=other --to-category=pets
php artisan olm:migrate-tag crisp_large crisp_packet --type=large --prepare-type
php artisan olm:migrate-tag bagsLitter bags_litter --from-category=other --to-category=civic
php artisan olm:migrate-tag iceTea_bottle bottle --type=iced_tea --prepare-type
php artisan olm:migrate-tag icedTea_can can --type=iced_tea
php artisan olm:migrate-tag automobile car_part --from-category=other --to-category=vehicles
php artisan olm:migrate-tag bottle bottle --repair-link=marine
php artisan olm:migrate-tag plastic plastic --repair-link=industrial
php artisan olm:migrate-tag hair_tie hair_tie --repair-link=other
php artisan olm:migrate-tag dogshit_in_bag dogshit_in_bag --from-category=other --to-category=pets
php artisan olm:migrate-tag elec_small item --from-category=other --to-category=electronics --type=small --prepare-link=electronics
php artisan olm:migrate-tag elec_large item --from-category=other --to-category=electronics --type=large --prepare-link=electronics
php artisan olm:migrate-tag batteries battery --from-category=other --to-category=electronics
php artisan olm:migrate-tag toothpick toothpick --repair-link=sanitary
php artisan olm:migrate-tag tyre tyre --from-category=other --to-category=vehicles
php artisan olm:migrate-tag menstrual menstrual --repair-link=sanitary
php artisan olm:migrate-tag glass_jar jar --material=glass
php artisan olm:migrate-tag magazine magazine --repair-link=other
php artisan olm:migrate-tag washingUp bottle --type=washing_up_liquid --prepare-link=other
php artisan olm:migrate-tag lighters lighters --repair-link=marine
php artisan olm:migrate-tag sanitiser sanitiser --from-category=sanitary --to-category=medical
php artisan olm:migrate-tag item item --repair-link=art
php artisan olm:migrate-tag books book --prepare-link=other
php artisan olm:migrate-tag chemical chemical --repair-link=industrial
php artisan olm:migrate-tag ear_plugs headphones --from-category=other --to-category=electronics
php artisan olm:migrate-tag life_buoy buoy --from-category=other --to-category=marine
php artisan olm:migrate-tag lego lego --repair-link=marine
```

### Completed local oil repair

The final local MySQL run moved 57 unlinked Industrial records (69 items) to `oil_container` and restored `oil` as a separate choice. All 57 photo summaries matched. XP and existing extras stayed unchanged. Preview returned zero remaining rows after Apply. Keep the scope flag on every run so linked oil records stay intact.

```bash
php artisan olm:migrate-tag oil oil_container --repair-link=industrial
```

## Historical backlog

The counts and pending labels below describe the October audit. Use the sequence above for current decisions and the live admin page for remaining records.

Local snapshot: **11 October 2026, 15:26 Europe/Dublin**, database **`olm_postmig_7`**, branch commit **`4544e4ec`**. Production counts and completion are unverified.

**65 object keys remain proposed for remapping across 68 category/object combinations, affecting 156,355 photo-tag records.** Another **4 keys** need catalogue links rather than object migration, affecting **2,614 records**. Together: **69 keys, 72 combinations, 158,969 records, 243,292 litter items and 144,624 distinct photos**. Photo counts overlap across mappings and must not be summed.

This is a review list, not an approved batch execution plan. Proposed destinations and review decisions come from [the September audit](TagCleanupReview-2026-09-12.csv); record counts and catalogue checks were refreshed from the local database. All currently observed object/category pairs without a CLO are accounted for below. Extra-only observations are excluded. Valid pairs outside that audit are not a newly reviewed taxonomy.

| Work | Object keys | Category/object combinations | Records | Litter items |
| --- | ---: | ---: | ---: | ---: |
| Mapping approval pending | 48 | 51 | 148,651 | 228,847 |
| Disputed meaning or destination | 17 | 17 | 7,704 | 8,716 |
| Keep key; repair catalogue | 4 | 4 | 2,614 | 5,729 |

## Completed locally

| Source | Replacement | Type | Remaining source records | Local retirement recorded |
| --- | --- | --- | ---: | --- |
| `plasticBags` | `plastic_bag` | — | 0 | 14 September 2026 |
| `energy_can` | `can` | `energy` | 0 | 11 October 2026 |

Both source objects have recorded replacements and no remaining source observations. Energy-can SQL counts, collection totals, extras and aggregate photo XP matched the saved baseline; summary and processed-snapshot checks passed for 20,498 inferred affected photos. However, the subsequent Redis audit found 1,246 mismatched old-object, can-object and energy-type counters across global, location and user scopes. At that audit, the global old-object count was −20,931 instead of zero. Redis reconciliation remains outstanding; do not treat the SQL completion as a fully verified rollout.

## Proposed mappings that preserve category

All entries remain pending approval. “Catalogue present” means the destination object, category/object link (CLO), and requested type association exist locally; it is not release approval. The command retires the source object across **all** its categories. Shared sources such as `balloons`, `brokenglass` and `straws` must be reviewed together and migrated once. No remaining audited source observations have an existing type.

### alcohol

| Old object | New object | Type | Records | Items | Preparation or decision |
| --- | --- | --- | ---: | ---: | --- |
| `beer_bottle` | `bottle` | `beer` | 7,337 | 18,074 | Catalogue present; mapping approval pending |
| `beer_can` | `can` | `beer` | 19,275 | 26,488 | Catalogue present; mapping approval pending |
| `bottletops` | `bottle_cap` | — | 4,902 | 13,018 | Catalogue present; mapping approval pending |
| `brokenglass` | `broken_glass` | — | 3,370 | 8,015 | Catalogue present; mapping approval pending |
| `spirits_bottle` | `bottle` | `spirits` | 2,661 | 3,457 | Catalogue present; mapping approval pending |
| `wine_bottle` | `bottle` | `wine` | 638 | 863 | Catalogue present; mapping approval pending |

### marine

| Old object | New object | Type | Records | Items | Preparation or decision |
| --- | --- | --- | ---: | ---: | --- |
| `balloons` | `balloon` | — | 450 | 635 | Apply creates the missing marine link and handles both categories together |
| `buoys` | `buoy` | — | 145 | 189 | Catalogue present; mapping approval pending |
| `fishing_nets` | `fishing_net` | — | 894 | 1,154 | Catalogue present; mapping approval pending |
| `mediumplastics` | `medium_plastic` | — | 1,564 | 4,004 | [Apply creates the object and Marine link](../docs/PostTagMigrationClean.md#medium-plastic-replacement) |
| `shotgun_cartridges` | `shotgun_cartridge` | — | 493 | 725 | Catalogue present; mapping approval pending |
| `straws` | `straw` | — | 175 | 226 | Destination CLO missing |

### other

| Old object | New object | Type | Records | Items | Preparation or decision |
| --- | --- | --- | ---: | ---: | --- |
| `bagsLitter` | `civic/bags_litter` | — | 1,041 | 2,239 | Approved for Civic with +9 XP per bag |
| `balloons` | `balloon` | — | 1,730 | 1,856 | Reuse the Other link in the same [balloon replacement](../docs/PostTagMigrationClean.md#balloon-replacement) |
| `cableTie` | `cable_tie` | — | 1,021 | 1,203 | Catalogue present; mapping approval pending |
| `overflowingBins` | `overflowing_bin` | — | 517 | 524 | Catalogue present; mapping approval pending |
| `posters` | `poster` | — | 208 | 268 | Catalogue present; mapping approval pending |
| `randomLitter` | `random_litter` | — | 12,821 | 33,801 | Destination object missing; Destination CLO missing |
| `trafficCone` | `traffic_cone` | — | 116 | 136 | Catalogue present; mapping approval pending |

### sanitary

| Old object | New object | Type | Records | Items | Preparation or decision |
| --- | --- | --- | ---: | ---: | --- |
| `condoms` | `condom` | — | 190 | 366 | Catalogue present; mapping approval pending |
| `earSwabs` | `ear_swabs` | — | 172 | 294 | Catalogue present; mapping approval pending |
| `wetwipes` | `wipes` | — | 3,326 | 6,052 | Catalogue present; mapping approval pending |

### smoking

| Old object | New object | Type | Records | Items | Preparation or decision |
| --- | --- | --- | ---: | ---: | --- |
| `cigarette_box` | `box` | `cigarette` | 9,803 | 10,245 | Catalogue present; mapping approval pending |
| `filters` | `rolling_filter` | — | 603 | 852 | Catalogue present; mapping approval pending |
| `rollingPapers` | `papers` | — | 525 | 546 | Catalogue present; mapping approval pending |
| `tobaccopouch` | `pouch` | `tobacco` | 408 | 434 | Catalogue present; mapping approval pending |
| `vapeOil` | `vape` | `e_liquid_bottle` | 63 | 74 | Catalogue present; mapping approval pending |
| `vapePen` | `vape` | `pen` | 484 | 582 | Catalogue present; mapping approval pending |

### softdrinks

| Old object | New object | Type | Records | Items | Preparation or decision |
| --- | --- | --- | ---: | ---: | --- |
| `brokenglass` | `broken_glass` | — | 42 | 145 | Catalogue present; mapping approval pending |
| `fizzy_bottle` | `bottle` | `soda` | 6,448 | 7,831 | Catalogue present; mapping approval pending |
| `iceTea_bottle` | `bottle` | `tea` | 829 | 851 | Catalogue present; mapping approval pending |
| `icedTea_can` | `can` | `iced_tea` | 588 | 607 | Catalogue present; mapping approval pending |
| `juice_bottle` | `bottle` | `juice` | 1,862 | 1,940 | Catalogue present; mapping approval pending |
| `juice_carton` | `carton` | `juice` | 2,243 | 2,327 | Catalogue present; mapping approval pending |
| `milk_bottle` | `bottle` | `milk` | 901 | 935 | Catalogue present; mapping approval pending |
| `milk_carton` | `carton` | `milk` | 827 | 874 | Catalogue present; mapping approval pending |
| `pullRing` | `pull_ring` | — | 758 | 1,168 | Catalogue present; mapping approval pending |
| `soda_can` | `can` | `soda` | 16,462 | 18,034 | Catalogue present; mapping approval pending |
| `sports_bottle` | `bottle` | `sports` | 2,931 | 3,277 | Catalogue present; mapping approval pending |
| `straw_packaging` | `straw_wrapper` | — | 1,039 | 1,111 | Catalogue present; mapping approval pending |
| `straws` | `straw` | — | 7,368 | 8,438 | Also needs marine/straw CLO |
| `water_bottle` | `bottle` | `water` | 17,189 | 21,889 | Catalogue present; mapping approval pending |

**23 December 2026 update.** The recommended move is `other/bagsLitter → civic/bags_litter`. It changes the object score from 1 to 10 XP per item, adding 20,151 object XP across 2,239 bags before whole-photo rescoring. The +9 XP per bag change was approved on 24 December 2026.

## Proposed category moves

**24 December 2026.** Approved `other/dogshit → pets/dogshit` for the 1,146 legacy records. Existing Pets observations and `dogshit_in_bag` are outside this approval.

Review these 9 mappings using [category moves](../docs/PostTagMigrationClean.md#category-moves). Use **Preview move** in the admin page or supply both category flags to scope the command to the unlinked pair. Keep shared objects active in their other categories.

| Source category/object | Proposed destination category/object | Records | Items |
| --- | --- | ---: | ---: |
| `other/batteries` | `electronics/battery` | 291 | 363 |
| `other/dogshit` | `pets/dogshit` | 1,146 | 1,383 |
| `other/dogshit_in_bag` | `pets/dogshit_in_bag` | 506 | 649 |
| `other/dump` | `dumping/dumping` | 1,875 | 9,733 |
| `other/life_buoy` | `marine/buoy` | 6 | 11 |
| `other/tyre` | `vehicles/tyre` | 202 | 436 |
| `sanitary/facemask` | `medical/face_mask` | 7,742 | 7,910 |
| `sanitary/gloves` | `medical/gloves` | 2,422 | 2,562 |
| `sanitary/sanitiser` | `medical/sanitiser` | 42 | 53 |

## Disputed mappings

**23 December 2026 update.** Both crisp packet decisions are resolved. Use `food/crisp_packet` with type `small` for `crisp_small` and `large` for `crisp_large`. See [the migration guide](../docs/PostTagMigrationClean.md#crisp-packet-sizes). The original counts and proposed destinations below are historical.

These 17 suggestions are **not approved for execution**. Preserve the existing meaning until a destination is agreed; generic `other` replacements can discard useful information.

| Source category/object | Disputed destination | Records | Items | Reason |
| --- | --- | ---: | ---: | --- |
| `art/item` | `art/other` | 42 | 43 | Would replace a specific object with generic other |
| `food/crisp_large` | `food/crisp_packet` | 431 | 469 | May lose size/material detail or change object meaning |
| `food/crisp_small` | `food/crisp_packet` | 4,654 | 5,037 | May lose size/material detail or change object meaning |
| `food/glass_jar` | `food/jar` | 131 | 188 | May lose size/material detail or change object meaning |
| `industrial/chemical` | `industrial/chemical_container` | 27 | 36 | May lose size/material detail or change object meaning |
| `industrial/oil` | `industrial/oil_container` | 57 | 69 | May lose size/material detail or change object meaning |
| `marine/lego` | `other/other` | 3 | 3 | Would replace a specific object with generic other |
| `other/automobile` | `vehicles/car_part` | 794 | 987 | Category and object interpretation need agreement |
| `other/books` | `other/other` | 38 | 71 | Would replace a specific object with generic other |
| `other/ear_plugs` | `sanitary/other` | 26 | 46 | Would replace a specific object with generic other |
| `other/elec_large` | `electronics/other` | 60 | 100 | Would replace a specific object with generic other |
| `other/elec_small` | `electronics/other` | 291 | 385 | Would replace a specific object with generic other |
| `other/hair_tie` | `sanitary/other` | 515 | 546 | Would replace a specific object with generic other |
| `other/magazine` | `other/other` | 93 | 124 | Would replace a specific object with generic other |
| `other/washingUp` | `other/other` | 79 | 102 | Would replace a specific object with generic other |
| `sanitary/menstrual` | `sanitary/sanitary_pad` | 179 | 201 | May lose size/material detail or change object meaning |
| `sanitary/toothpick` | `sanitary/other` | 284 | 309 | Would replace a specific object with generic other |

## Catalogue repairs without renaming

These four pairs retain their keys. The [Marine bag repair](../docs/PostTagMigrationClean.md#marine-bag-repair) restores missing links and adds Other for new tags. The remaining pairs need separate review before enabling link repairs.

| Category/object | Records | Items |
| --- | ---: | ---: |
| `industrial/plastic` | 666 | 2,937 |
| `marine/bag` | 1,161 | 1,662 |
| `marine/bottle` | 741 | 1,070 |
| `marine/lighters` | 46 | 60 |

## Refresh and execution

Refresh this list after each verified mapping. Recount `photo_tags` by category/object, compare those pairs with `category_litter_object`, and inspect recorded retirements plus saved quick tags. Keep the September audit as historical evidence; this list records the current local backlog.

Before another apply, reconcile Redis, approve the mapping, review application and translation references, and follow the [migration runbook](../docs/PostTagMigrationClean.md#rehearsal-and-production-window). Preview with `php artisan olm:migrate-tag OLD NEW` and add `--type=TYPE` where listed. Add `--apply` only for the separately reviewed run with writes paused.
