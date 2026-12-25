# 2026-12-24

## Public

We’ve added tools to help reviewers spot and correct older litter tags. They can compare labels on photos and check how corrections affect counts and contributor scores before making a change.

## Tag cleanup

- Enabled a single Apply for balloons in Other and Marine that creates the missing Marine link and preserves each observation’s category (v5.21.1)
- Enabled one Apply to create marine/medium_plastic and migrate legacy mediumplastics observations, and documented underscore separators for new multiword tag keys (v5.21.1)
- Added a one-click repair for unlinked Marine bags that enables bag in Other and preserves the original key, Food observations and saved quick tags (v5.21.1)
- Approved other/dogshit → pets/dogshit as a fixed category move while leaving dogshit_in_bag for separate review (v5.21.1)
- Reconciled 43 completed local tag changes and two approved mappings into an ordered rehearsal list with read-only commands for each step (v5.21.1)
- Approved +9 XP per bag for the fixed Civic move, iced_tea for both bottles and cans, and vehicles/car_part for legacy automobile tags (v5.21.1)
- Approved a scoped link repair for marine/bottle (v5.21.1)
- Approved a scoped link repair for industrial/plastic (v5.21.1)
- Approved a scoped link repair for other/hair_tie (v5.21.1)
- Approved other/dogshit_in_bag → pets/dogshit_in_bag (v5.21.1)
- Approved other/elec_small → electronics/item with type small (v5.21.1)
- Approved other/elec_large → electronics/item with type large (v5.21.1)
- Approved other/batteries → electronics/battery (v5.21.1)
- Approved a scoped link repair for sanitary/toothpick (v5.21.1)
- Approved other/tyre → vehicles/tyre (v5.21.1)
- Approved a scoped link repair for sanitary/menstrual (v5.21.1)
- Approved food/glass_jar → food/jar with glass as a material, adding it only where absent (v5.21.1)
- Approved a scoped link repair for other/magazine (v5.21.1)
- Approved other/washingUp → other/bottle with type washing_up_liquid (v5.21.1)
- Approved a scoped link repair for marine/lighters (v5.21.1)
- Approved sanitary/sanitiser → medical/sanitiser (v5.21.1)
- Tested that the Sanitary move preserves existing Medical tags on retries and recorded the glass material preview in the rehearsal list (v5.21.1)
- Approved a scoped link repair for art/item (v5.21.1)
- Extended the Electronics migration tests to verify that repairing Litter Art leaves both size types on Electronics only (v5.21.1)
- Approved other/books → other/book (v5.21.1)
- Approved a scoped link repair for industrial/chemical (v5.21.1)
- Tested the book rename with the new-object workflow, including category, quantity and paper availability (v5.21.1)
- Approved other/ear_plugs → electronics/headphones (v5.21.1)
- Approved other/life_buoy → marine/buoy (v5.21.1)
- Approved a scoped link repair for marine/lego (v5.21.1)
- Covered the approved headphone, buoy, car part and battery moves in the admin migration tests with existing destination records (v5.21.1)
- Verified all 70 rehearsal commands in local preview, including 27 ready mappings for 9,097 records, with 57 Industrial oil records held for review (v5.21.1)
- Applied and verified 27 local MySQL tag migrations across 9,097 records and 8,928 photos, leaving all 57 industrial/oil records unchanged (v5.21.1)
- Kept Industrial oil available, moved only 57 unlinked legacy records to oil_container locally and verified zero remaining object repairs, unchanged XP and safe retries (v5.21.1)

## Release

- Added the admin tag catalogue, photo previews and local migration workflow, verified 71 mappings locally and updated the migration guidance and project skills (v5.22.0)

## Typed bottle submissions

- Preserved types on object-format submissions, checked category compatibility before choosing a default and added POST and PUT regression tests for typed bottles and rejected edits (v5.22.0)

## Tag migration previews

- Removed stale review holds on energy cans, beer cans and plastic bags so each database can preview the reviewed mappings after catalogue checks, with production kept read-only (v5.22.0)

## Sequential tag migrations

- Added a terminal command to preview Ready tag mappings and apply them one at a time with a shared lock, optional limit, Redis checks and stop-on-failure tests (v5.22.0)

## Civic dumping

- Shared Dumping and its three size options with Civic, tested preservation of existing observations and audited the legacy size fields separately (v5.22.0)
