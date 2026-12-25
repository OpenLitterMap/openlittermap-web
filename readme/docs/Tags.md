# OpenLitterMap v5 Tagging System

The v5 tagging system classifies litter with a flexible, hierarchical model. Each photo can carry multiple tags organised by category, object, and type, with optional materials, brands, and custom tags as extras. This document is the operational reference for the **currently deployed** architecture.

## Core Concepts

### What a tag records

When a person tags litter, they record:

```
I found [QUANTITY] × [OBJECT]
  that was a [TYPE] product          (optional)
  made of [MATERIAL(s)]              (optional)
  branded [BRAND(s)]                 (optional)
  in the [CATEGORY] of litter
  and I [PICKED IT UP / LEFT IT]     (optional)
  with optional [CUSTOM NOTE]        (optional)
```

| Dimension | Cardinality | Stored on |
|-----------|-------------|-----------|
| Category | 0 or 1 | `photo_tags.category_id` (derived from CLO). Null for extra-tag-only tags |
| LitterObject | 0 or 1 | `photo_tags.litter_object_id` (derived from CLO). Null for extra-tag-only tags |
| LitterObjectType | 0 or 1 | `photo_tags.litter_object_type_id` |
| Material | 0 to many (set membership, qty=1 in DB, weighted by tag qty in metrics) | `photo_tag_extra_tags` |
| Brand | 0 to many (independent quantities) | `photo_tag_extra_tags` |
| Custom tag | 0 to many (set membership, qty=1 in DB, weighted by tag qty in metrics) | `photo_tag_extra_tags` |
| Quantity | exactly 1 | `photo_tags.quantity` |
| Picked up | 0 or 1 | `photo_tags.picked_up` |

**Rule:** 1:1 dimensions live on the tag row. 1:many dimensions live in the extras table.

### Design principles

1. **An object key represents the physical thing** — `bottle`, `can`, `cup` (not `beer_bottle`, `water_bottle`).
2. **Product context is a separate dimension** — `beer`, `water`, `soda` via `LitterObjectType`.
3. **Category + Object pairing is always explicit** via a `category_litter_object_id` (CLO) — no `categories()->first()` inference, which breaks when an object belongs to multiple categories.
4. **Optional dimensions don't block data collection** — students can skip type/material/brand.
5. **Extra-tag-only tags allow null CLO** — brand-only, material-only, and custom-only PhotoTags have nullable `category_id`, `litter_object_id`, and `category_litter_object_id`. They are not forced into `unclassified/other`.
6. **Types depend on the category and object.** Bottles use contents such as beer, water or juice. Crisp packets, rope and dumping use size types.
7. **Materials are set membership, not counted** — a bottle is glass, full stop. Only brands carry independent quantities.

### Tag hierarchy

```
Photo
└── PhotoTag (one row per tagged item)
    ├── Category          (e.g. "alcohol", "food", "smoking")
    ├── LitterObject      (e.g. "bottle", "wrapper", "butts")
    ├── LitterObjectType  (optional, e.g. "beer", "water")
    ├── Quantity          (how many of this item)
    ├── PickedUp          (nullable boolean)
    └── PhotoTagExtraTags (additional properties)
        ├── Materials     (e.g. "plastic", "glass", "aluminium")
        ├── Brands        (e.g. "coca-cola", "marlboro", "mcdonalds")
        └── CustomTags    (user-defined notes)
```

The category+object pairing is identified by a single `category_litter_object_id` (CLO). Each (category, object) combination is a row in the `category_litter_object` pivot with its own auto-increment ID, so `bottle` in alcohol (e.g. CLO id 42) is a different selection than `bottle` in beverages (e.g. CLO id 43). `category_id` and `litter_object_id` on `photo_tags` are denormalised from the CLO and resolved on write (see [Denormalisation](#denormalisation-integrity)).

## Database Schema

### Lookup tables (seeded, small)

| Table | Model | Role |
|-------|-------|------|
| `categories` | `Category` | Category lookup (16 public + 1 hidden `unclassified`) |
| `litter_objects` | `LitterObject` | Canonical physical objects: `bottle`, `can`, `cup`, `butts`, `wrapper`… |
| `litter_object_types` | `LitterObjectType` | ~17 product/contents types: `beer`, `wine`, `water`, `soda`, `unknown`… |
| `materials` | `Materials` | ~30 material rows |
| `brandslist` | `BrandList` | Brand lookup |
| `custom_tags_new` | `CustomTagNew` | User-generated custom tags |
| `litter_states` | `LitterState` | Physical condition (degraded, micro, macro) — orthogonal, wired via `taggables` |

### Active and retired objects

```php
LitterObject::active()       // Same as retired(false): retired_at is null.
LitterObject::retired()      // retired_at is not null.
LitterObject::retired(false) // Objects that have not been retired.
```

- Use `active()` explicitly for the tag catalogue, search and generated top tags.
- There is **no global scope** hiding retired objects. Ordinary lookups can find both active and retired records.
- Keep retired objects available to migration retries, replacement-chain resolution and historical observations.
- Example: looking up `plasticBags` must still find the retired record so a stale submission can resolve to `plastic_bag`.
- An ordinary lookup does not authorise saving a retired object. Tag writes must follow its recorded replacement before choosing the CLO.

### Relationship pivots

```sql
category_litter_object (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PK,
    category_id         FK → categories NOT NULL,
    litter_object_id    FK → litter_objects NOT NULL,
    UNIQUE(category_id, litter_object_id)
)
-- Model: CategoryObject (Pivot). This IS the CLO. Each row's id is the
-- category_litter_object_id stored on photo_tags.

category_object_types (
    category_litter_object_id   FK → category_litter_object NOT NULL,
    litter_object_type_id       FK → litter_object_types NOT NULL,
    UNIQUE(category_litter_object_id, litter_object_type_id)
)
-- Controls which type options appear per category+object combo.
-- Dedicated pivot (not polymorphic) — types are structural, not user-generated.
```

### Tag tables (per-photo data)

```sql
photo_tags (
    id                          BIGINT UNSIGNED AUTO_INCREMENT PK,
    photo_id                    FK → photos NOT NULL,
    category_litter_object_id   FK → category_litter_object NULL,   -- null for extra-tag-only tags
    category_id                 FK → categories NULL,                -- denormalised from CLO; null for extra-tag-only tags
    litter_object_id            FK → litter_objects NULL,            -- denormalised from CLO; null for extra-tag-only tags
    litter_object_type_id       FK → litter_object_types NULL,
    custom_tag_primary_id       FK → custom_tags_new NULL,           -- legacy custom-only support (see PostMigrationCleanup.md)
    quantity                    INT UNSIGNED NOT NULL DEFAULT 1,
    picked_up                   BOOLEAN NULL                         -- true / false / null
)

photo_tag_extra_tags (
    id              BIGINT UNSIGNED AUTO_INCREMENT PK,
    photo_tag_id    FK → photo_tags NOT NULL,
    tag_type        ENUM('material', 'brand', 'custom_tag') NOT NULL,
    tag_type_id     INT UNSIGNED NOT NULL,
    quantity        INT UNSIGNED DEFAULT 1
)
-- Upsert dedup key: (photo_tag_id, tag_type, tag_type_id).
-- Materials/custom tags: quantity always 1 in DB (set membership).
-- Brands: independent count (e.g. 3 Heineken + 2 Coca-Cola out of 5 bottles).
```

> **Denormalisation note:** `category_id` and `litter_object_id` are derived from `category_litter_object_id` and must always match. They are resolved from the CLO on write in `AddTagsToPhotoAction`. They exist because `MetricsService` and Redis keys reference `category_id`/`object_id` directly, avoiding joins in the hottest code path. See [Denormalisation integrity](#denormalisation-integrity).

> **Pending cleanup:** `custom_tag_primary_id` on `photo_tags` and the `brand_id` legacy column are slated for removal. See `readme/docs/PostMigrationCleanup.md`.

### Loose / extra-tag-only PhotoTags

A PhotoTag does **not** require a category/object (CLO). The `category_id`, `litter_object_id`, and `category_litter_object_id` columns are all nullable. This lets brand-only, material-only, and custom-tag-only tags exist independently without being forced into `unclassified/other`.

How it works:
- `AddTagsToPhotoAction::createExtraTagOnly()` creates a PhotoTag with null CLO fields and attaches the brand, material, or custom tag as an extra tag.
- `GeneratePhotoSummaryService` only counts `totals.litter` when `object_id > 0` — extra-tag-only tags do not inflate litter counts.
- Object XP is only awarded when `object_id > 0` — extra-tag-only tags earn no object XP but still earn their own extra-tag XP (brand=3, material=2, custom=1).
- Frontend `getTagsList()` renders extra-tag-only items directly with their tag key (no category/object prefix).

## Photo Summary JSON

Summary generation and both editors read observations and their extras in insertion order. Each `photo_tags` row has one entry in `summary.tags`, including repeated objects with different sizes. The first entry supplies the photo-level `picked_up` value.

```json
{
  "tags": [
    {
      "clo_id": 42,
      "category_id": 1,
      "object_id": 5,
      "type_id": 3,
      "quantity": 2,
      "picked_up": true,
      "materials": [1, 4],
      "brands": {"7": 1},
      "custom_tags": [45]
    }
  ],
  "totals": {
    "litter": 3,
    "materials": 3,
    "brands": 1,
    "custom_tags": 0
  },
  "keys": {
    "categories": {"1": "alcohol"},
    "objects": {"5": "bottle"},
    "types": {"3": "beer"},
    "materials": {"1": "glass"},
    "brands": {"7": "heineken"}
  }
}
```

### Format rules

- **`tags[]`** — one entry per `photo_tags` row (1:1). `clo_id` is the `category_litter_object_id` (null for extra-tag-only tags); `category_id`/`object_id` are the denormalised ids (`0` when absent); `type_id` is the optional `litter_object_type_id`; `picked_up` preserves true, false or null (unknown).
- **`materials`** and **`custom_tags`** are **ID arrays** — set membership, no per-item quantity (the parent tag's `quantity` weights them in metrics).
- **`brands`** is an **`{id: quantity}` map** — brands carry independent quantities. Serialised as a JSON object (empty = `{}`).
- **`totals.litter`** = sum of object quantities across all tags (extra-tag-only tags excluded). `totals.materials`/`custom_tags` are weighted by parent tag quantity (2 glass beer bottles + 1 glass wine bottle = 3 glass items). `totals.brands` = sum of independent brand quantities.
- **`keys`** is a reverse-lookup of id → key for human-readable display. Each sub-map (`categories`, `objects`, `types`, `materials`, `brands`, `custom_tags`) is **omitted when empty** (`array_filter`), and the entire `keys` block is omitted if all sub-maps are empty.

### What the service writes

Alongside `summary`, `GeneratePhotoSummaryService::run()` updates the photo:
- `xp` — see [XP System](#xp-experience-points-system).
- `total_tags` = `litter + materials + brands + custom_tags` (combined count).
- `total_brands` = total brand quantity.
- `result_string` — write-only legacy map-display string (`category.object qty,…`); active code reads `summary`/`total_tags`.

## XP (Experience Points) System

XP is defined by the `XpScore` enum (`app/Enums/XpScore.php`) — never hardcode XP values.

| Action | XP value |
|--------|----------|
| Upload | 5 (per photo) |
| Standard object | 1 per item (× quantity) |
| Brand | 3 per item (× brand's own quantity) |
| Material | 2 per item (× parent tag quantity) |
| Custom tag | 1 per item (× parent tag quantity) |
| Picked up | +5 per object × quantity where `photo_tags.picked_up = true` (objects only) |
| Special object — Small (`dumping_small` / `dumping`+`small`) | 10 per item |
| Special object — Medium (`dumping_medium` / `dumping`+`medium`) | 25 per item |
| Special object — Large (`dumping_large` / `dumping`+`large`) | 50 per item |
| Special object — Bags of litter (`bags_litter`) | 10 per item |

### How XP is computed

`GeneratePhotoSummaryService::run()` scores each object with `XpScore::getObjectXp(objectKey, typeKey)` and multiplies by quantity. This keeps different dumping sizes on one photo separate. Two small, one medium and one large earn 95 tag XP before pickup and extras. An object with `picked_up = true` earns another 5 XP per item.

The service uses the summary totals to score brands, materials and custom tags. Each brand has its own quantity. Materials and custom tags use the parent observation’s quantity. Extra-only observations receive no object or pickup XP. The upload controller awards the 5 XP upload bonus separately.

Existing photos keep their saved XP until their summaries are regenerated. Edits and tag migrations can recalculate the entire photo. Metrics processing applies the difference against stored XP.

### Worked example

```
Photo with one tag:
- 3 cigarette butts (object, quantity = 3, picked_up = true)
- 2 materials (plastic, paper)
- 1 brand (marlboro, brand quantity = 2)
- 1 custom tag

Tag XP = 3 × 1            (3 objects @ 1 XP)
       + 2 × (3 × 2)      (2 materials × parentQty 3 × 2 XP each = 12)
       + 2 × 3            (brand: brandQty 2 × 3 XP = 6)
       + 3 × 1            (custom: parentQty 3 × 1 XP = 3)
       = 3 + 12 + 6 + 3 = 24

Picked-up bonus = 3 × 5 = 15      (object qty 3 × PickedUp 5)
Upload base (added by UploadPhotoController) = 5

Total photo XP = 24 + 15 + 5 = 44
```

XP details and level thresholds: see `readme/docs/XP.md`.

## Tagging Pipeline (`AddTagsToPhotoAction`)

`AddTagsToPhotoAction::run($userId, $photoId, $tags, $skipVerification = false)` is the single entry point for adding tags. Everything runs inside a `DB::transaction()`:

1. **Create rows** — `addTagsToPhoto()` iterates the payload, detecting the format per tag:
   - `createPhotoTagFromClo()` when `category_litter_object_id` is present (follows retired-object replacements, then takes the category and object from the destination CLO).
   - `createExtraTagOnly()` when the tag is brand-only / material-only / custom-only (null CLO fields).
   - `createPhotoTagFromObject()` for an object/category payload, such as `{ object: {id, key}, category_id, quantity }` (preserves an explicit category and resolves retired objects before creating the PhotoTag).
2. **Generate summary + XP** — `$photo->generateSummary()` calls `GeneratePhotoSummaryService`, populating `summary`, `xp`, `total_tags`, `total_brands`.
3. **Verification** — unless `skipVerification` is true, `updateVerification()` runs. For trusted/non-school users it fires `TagsVerifiedByAdmin`, which drives `ProcessPhotoMetrics → MetricsService::processLockedPhoto()`. Admin controllers pass `skipVerification = true` because they handle verification + metrics atomically themselves.

A null summary (zero tags) yields zero metrics. Summary + XP are generated regardless of trust level; metrics processing is what's gated by trust/school status (see `readme/docs/SchoolPipeline.md`).

### Validation rules

1. `category_litter_object_id` must exist in the `category_litter_object` pivot (when present — null for extra-tag-only tags).
2. If `litter_object_type_id` is present, it must exist in `category_object_types` for this CLO.
3. `quantity` must be a positive integer (`max(1, …)` — never 0). IDs are always positive, never 0.
4. Each material ID must exist in `materials`; each brand ID in `brandslist`.
5. **Material extras:** quantity forced to 1 on write; metrics weight by parent tag quantity.
6. **Brand extras:** quantity is an independent count; sum of brand quantities per tag ≤ tag quantity.
7. **Custom tag extras:** quantity forced to 1 on write; metrics weight by parent tag quantity.
8. **`other` object:** require at least one extra tag (brand, material, or custom_tag) to prevent empty tags.
9. **Extra-tag-only (loose) tags:** null `category_id`/`litter_object_id`/`category_litter_object_id`, created via `createExtraTagOnly()`. No object XP, only extra-tag XP. Do not count toward `totals.litter`.

### Denormalisation integrity

`category_id` and `litter_object_id` on `photo_tags` must match the referenced CLO. This is enforced on write in `AddTagsToPhotoAction` (resolved from the CLO). The `olm:verify-tag-integrity` artisan command detects and repairs CLO↔denorm drift — run it after migrations, seeders, and data scripts.

### Deduplication & uniqueness

- **PhotoTags:** there is no DB unique constraint on `(photo_id, category_litter_object_id, litter_object_type_id)`. Duplicate CLO+type combinations are theoretically possible under a concurrent-request race, but in practice prevented by the transaction wrapping in `AddTagsToPhotoAction::run()`.
- **PhotoTagExtraTags:** extras are deduplicated within a single PhotoTag via `upsert()` on the composite key `(photo_tag_id, tag_type, tag_type_id)`. Duplicate extras in one request are merged, not inserted twice.

## Categories & Objects

`TagsConfig` defines 16 active categories (ordered alphabetically): `alcohol`, `art`, `civic`, `coffee`, `dumping`, `electronics`, `food`, `industrial`, `marine`, `medical`, `other`, `pets`, `sanitary`, `smoking`, `softdrinks`, `vehicles`.

The `unclassified` system category is NOT in `TagsConfig`; it is created by `GenerateTagsSeeder` and used by `ClassifyTagsService` / `UpdateTagsService` as the catch-all for legacy null-null tags. It is hidden from the UI.

`TagsConfig` helper methods (use these instead of hardcoding lists): `buildObjectMap()`, `buildObjectMaps()`, `allMaterialKeys()`, `allTypeKeys()`.

### Shared objects (multi-category via pivot)

Each category and object pair has its own CLO. These examples come from `TagsConfig`. Existing databases gain new links through the [reviewed migrations](PostTagMigrationClean.md).

| Object | Categories |
|--------|------------|
| bag | food, marine, other |
| bags_litter | civic, other |
| balloon | marine, other |
| battery | electronics, vehicles |
| bottle | alcohol, marine, other, softdrinks |
| broken_glass | alcohol, softdrinks |
| can | alcohol, food, softdrinks |
| cup | alcohol, coffee, softdrinks |
| dumping | civic, dumping |
| item | art, electronics |
| lid | coffee, food, softdrinks |
| lighters | marine, smoking |
| other | all 16 active categories |
| overflowing_bin | civic, other |
| packaging | alcohol, coffee, food, smoking, softdrinks |
| plastic | industrial, other |
| straw | alcohol, coffee, food, marine, softdrinks |

Preserve the recorded category when editing a shared object. When an object arrives without a category, `ResolveLitterObject` first filters the links by the supplied type. It prefers a compatible Other link, then a single remaining link. An untyped `bottle` defaults to Other once that link exists. A bottle with type `water` resolves to Softdrinks and keeps its type. Incompatible and ambiguous choices return 422.

### LitterObjectTypes

Each observation can have one optional type. For containers it usually describes the contents. For crisp packets, rope and dumping it describes size.

| Key | Name | Example use |
|-----|------|-------------|
| beer | Beer | alcohol/bottle, alcohol/can, alcohol/glass |
| wine | Wine | alcohol/bottle, alcohol/glass |
| spirits | Spirits | alcohol/bottle, alcohol/can, alcohol/glass |
| cider | Cider | alcohol/bottle, alcohol/can, alcohol/glass |
| water | Water | softdrinks/bottle |
| soda | Soda | softdrinks/bottle, softdrinks/can, softdrinks/cup |
| juice | Juice | softdrinks/bottle, softdrinks/can, softdrinks/carton |
| energy | Energy Drink | softdrinks/bottle, softdrinks/can |
| sports | Sports Drink | softdrinks/bottle |
| tea | Tea | softdrinks/bottle, softdrinks/cup |
| milk | Milk | softdrinks/bottle, softdrinks/carton |
| smoothie | Smoothie | softdrinks/bottle, softdrinks/cup |
| iced_tea | Iced Tea | softdrinks/bottle, softdrinks/can, softdrinks/carton |
| washing_up_liquid | Washing-up liquid | other/bottle |
| sparkling_water | Sparkling Water | softdrinks/can |
| plant_milk | Plant Milk | softdrinks/carton |
| unknown | Unknown | available on selected containers when contents are unidentifiable |
| small, large | Small, Large | food/crisp_packet, electronics/item, marine/rope, civic/dumping, dumping/dumping |
| medium | Medium | marine/rope, civic/dumping, dumping/dumping |

The editor offers only the types allowed for the selected category and object. A crisp packet with no recorded size keeps a null type. Small and large packets have the same per-item XP.

### Naming convention & i18n

Use lowercase `snake_case` for new catalogue keys and migration destinations. Separate words with underscores, as in `medium_plastic`, `iced_tea` and `crisp_packet`. Keys are permanent, locale-independent identifiers. For a published key, add the replacement and retire the original through a reviewed migration.

Display names are resolved client-side from translation files (`lang/{locale}/tags.json`). The `name` column on lookup tables stores the English display name as a fallback. The backend never sees locale — it only receives and stores IDs; translation is purely a display/search concern. Frontend tag search (`UnifiedTagSearch.vue`) filters locally-loaded tag data against translated names for the user's locale.

## Supporting Services

| Service | Responsibility |
|---------|----------------|
| `AddTagsToPhotoAction` | Create PhotoTag + extras, generate summary, handle verification (see pipeline above) |
| `GeneratePhotoSummaryService` | Build the flat-array `summary`, compute `xp` / `total_tags` / `total_brands` |
| `ClassifyTagsService` | Resolve raw tag/category keys to models; normalise deprecated v4 keys and category aliases |

### ClassifyTagsService — deprecated key mapping

`ClassifyTagsService` loads the catalogue once per instance on the first lookup. Constructing the service during Artisan command discovery and calling the static normalization method both work without a database connection.

`ClassifyTagsService::normalizeDeprecatedTag()` maps legacy v4 object keys to canonical objects, auto-adding implied materials:

| Old tag | New object | Materials added |
|---------|------------|-----------------|
| `beerBottle` | `beer_bottle` | `[glass]` |
| `beerCan` | `beer_can` | `[aluminium]` |
| `coffeeCups` | `cup` | `[paper]` |
| `plasticFoodPackaging` | `packaging` | `[plastic]` |
| `waterBottle` | `water_bottle` | `[plastic]` |

`ClassifyTagsService::CATEGORY_ALIASES` maps deprecated v4 category keys to v5 equivalents. `getCategory(string $rawKey)` (public) checks aliases before querying the DB:

| Deprecated key | Resolves to |
|----------------|-------------|
| `coastal` | `marine` |
| `trashdog` | `pets` |
| `dogshit` | `pets` |
| `automobile` | `vehicles` |
| `pathway` | `unclassified` |
| `drugs` | `unclassified` |
| `political` | `unclassified` |
| `stationery` | `unclassified` |

Unknown object keys are created on the fly: `LitterObject::firstOrCreate(['key' => …], ['crowdsourced' => true])`.

> The v4→v5 data migration is complete. For the remaining post-migration code cleanup (dropping `custom_tag_primary_id`, the legacy `brand_id` column, orphaned prefixed `litter_object` rows, etc.), see `readme/docs/PostMigrationCleanup.md`. The mobile v4→v5 tag shim (`ConvertV4TagsAction`) is documented in `readme/docs/Mobile.md`.

## API

### Tag data loading — `GET /api/tags/all`

Returns everything the frontend needs to render the tagging UI as flat arrays:

```json
{
  "categories": [{"id": 1, "key": "alcohol", "name": "Alcohol"}],
  "objects": [{"id": 5, "key": "bottle", "name": "Bottle"}],
  "types": [{"id": 3, "key": "beer", "name": "Beer"}],
  "materials": [{"id": 1, "key": "glass", "name": "Glass"}],
  "brands": [{"id": 7, "key": "heineken", "name": "Heineken"}],
  "category_objects": [{"id": 42, "category_id": 1, "object_id": 5}],
  "category_object_types": [
    {"category_litter_object_id": 42, "litter_object_type_id": 3},
    {"category_litter_object_id": 42, "litter_object_type_id": 8}
  ]
}
```

Objects include their categories via eager load (`LitterObject::with(['categories:id,key'])`). `category_object_types` returns only `category_litter_object_id` and `litter_object_type_id` (no `id` column). The frontend uses `category_objects` to filter objects per selected category, and `category_object_types` to show the type options per selected category+object.

### Add tags — `POST /api/v3/tags`

`PhotoTagsController` → `AddTagsToPhotoAction`. The preferred (CLO-based) payload:

```json
{
  "photo_id": 123,
  "tags": [
    {
      "category_litter_object_id": 42,
      "litter_object_type_id": 3,
      "quantity": 2,
      "picked_up": true,
      "materials": [1, 4],
      "brands": [{"id": 7, "quantity": 1}],
      "custom_tags": ["found-near-school"]
    }
  ]
}
```

Materials are sent as a flat array of IDs (set membership, quantity always 1). Brands include explicit quantities. The backend resolves denormalised `category_id`/`litter_object_id` from the CLO.

The action also accepts the **legacy per-tag formats** the current Vue frontend still uses:

1. **Object tag** — `{ "object": {"id": 5, "key": "butts"}, "quantity": 3, "picked_up": true, "materials": [{"id": 2, "key": "plastic"}], "brands": [{"id": 1, "key": "marlboro"}], "custom_tags": ["dirty-bench"] }`. Category is auto-resolved from the object; it need not be sent.
2. **Custom-only** — `{ "custom": true, "key": "dirty-bench", "quantity": 1, "picked_up": null }`. Creates a `CustomTagNew` from `key` and a loose PhotoTag (null CLO).
3. **Brand-only** — `{ "brand_only": true, "brand": {"id": 1, "key": "coca-cola"}, "quantity": 1, "picked_up": null }`. Loose PhotoTag with the brand as an extra tag.
4. **Material-only** — `{ "material_only": true, "material": {"id": 2, "key": "plastic"}, "quantity": 1, "picked_up": null }`. Same loose-PhotoTag pattern.

### Replace / edit tags — `PUT /api/v3/tags`

The `/tag?photo=<id>` URL loads a specific photo for editing. If it already has tags, `AddTags.vue` enters **edit mode** and uses `PUT /api/v3/tags` to replace all tags. An empty `tags: []` clears the tags and their XP while retaining any existing upload credit.

Both tag endpoints lock the photo and check school approval before writing. Owners can edit pending photos. Once a teacher approves a school photo, it opens in a read-only view and owner tag writes return HTTP 403. School reviewers can correct tags through the team photo endpoint.

`PhotoTagsController::update()` replaces the observations, summary and XP in one transaction. The tagging action checks the previous summary to distinguish a new submission from an edit. A failed replacement leaves the original tags intact.

Owner clears and admin resets share `Photo::resetTagSummary()`. It clears the summary, tag XP, tag and brand counts, result string and both verification fields (`verified` and `verification`). An owner clear preserves existing upload credit. An admin reset reverses all processed credit, including the upload.

**Metrics delta handling:** when `TagsVerifiedByAdmin` fires, `ProcessPhotoMetrics → MetricsService::processLockedPhoto()` detects the photo was previously processed (has `processed_at`) and calls `doUpdate()`, which diffs old `processed_tags` against the new summary and applies positive/negative adjustments to all MySQL + Redis metrics.

Both tag requests enforce ownership. The editor uses `GET /api/v3/user/photos?anchor=<id>` to load the containing page within the owner’s filters. It checks the ID before displaying a photo and sends the list revision when saving.

Tests: `tests/Feature/Tags/ReplacePhotoTagsTest.php` (replace tags, already-tagged photos, ownership, auth, extra-tag cleanup).

### Uploads serializer

`UsersUploadsController::index()` uses `ReviewTags::forPhoto($photo, upload: true)` for both `new_tags` and the owner revision. `UploadRevision` excludes `updated_at` and XP so that delayed metrics processing preserves the owner’s revision.

- `category` and `object` keys are included only when **both** relations resolve (`category_id != null && litter_object_id != null`). Extra-tag-only PhotoTags omit them.
- `extra_tags` is omitted when empty. On objectless rows, the first saved detail supplies the card label. Additional details stay on the same card.
- `litter_object_type_id` is **always** included — required for edit round-trips to restore the type dimension.
- `quantity` is always ≥ 1. Each observation keeps its own `picked_up` value, including `null` for unknown.

## MetricsService Impact

`MetricsService` reads the flat-array summary and aggregates counts. `MetricsService` is the single writer for all metrics (the MySQL `metrics` table + Redis) — never increment Redis or `metrics` directly.

```php
foreach ($summary['tags'] as $tag) {
    $metrics['categories'][$tag['category_id']] += $tag['quantity'];
    $metrics['objects'][$tag['object_id']]     += $tag['quantity'];

    if ($tag['type_id']) {
        $metrics['types'][$tag['type_id']] += $tag['quantity'];
    }

    // Materials: set membership, WEIGHTED by parent tag quantity
    foreach ($tag['materials'] as $materialId) {
        $metrics['materials'][$materialId] += $tag['quantity'];
    }
    // Brands: independent quantities
    foreach ($tag['brands'] as $brandId => $count) {
        $metrics['brands'][$brandId] += $count;
    }
    // Custom tags: weighted by parent tag quantity (same as materials)
    foreach ($tag['custom_tags'] as $customTagId) {
        $metrics['custom_tags'][$customTagId] += $tag['quantity'];
    }
}
```

Delta calculation fingerprints old vs new and diffs the flattened counts. Redis adds a `types` dimension following the existing pattern (`{prefix}:types`, `{prefix}:rank:types`, per-user `tags → types` sub-hash). Achievements add a `TypesChecker` following the `MaterialsChecker` pattern. See `readme/docs/Metrics.md` and `readme/docs/Achievements.md`.

## Web Frontend Tagging

The Vue tagging page (`/tag` route → `AddTags.vue`) builds a search index, lets the user select tags, and submits via `POST /api/v3/tags` (or `PUT` in edit mode).

### Tagging UX flow

```
1. Pick CATEGORY     →  Alcohol              (required)
2. Pick OBJECT       →  Bottle               (required, filtered by category)
3. Pick TYPE         →  Beer                 (optional, filtered by category+object)
4. Pick MATERIAL     →  Glass                (optional)
5. Pick BRAND        →  Heineken             (optional)
6. QUANTITY          →  1                    (required, default 1)
7. PICKED UP?        →  Yes                  (optional)
```

Use the main search for each additional object. A cup and lid have separate cards with their own category, quantity and pickup status. Add brands, materials and custom tags as details on a card. Type choices appear when the category and object have matching types.

### Search index (category disambiguation)

The shared tag search builds a `searchableTags` computed that generates **one entry per (object, category) pair** instead of one per object. This prevents corruption when the same object exists in multiple categories (e.g. "bottle" in alcohol, beverages, and food). Each entry has:

- `id`: composite `obj-{objectId}-cat-{categoryId}` for deduplication.
- `cloId`: pre-resolved `category_litter_object_id` from the store's `getCloId(categoryId, objectId)`.
- `categoryId`, `categoryKey`: the specific category for this entry.
- `lowerKey`: precomputed `key.toLowerCase()` for fast filtering.

**Type entries** are generated from `categoryObjectTypes` with composite id `type-{cloId}-{typeId}`; results show the parent object and category as context.

### Display formatting

`formatKey(key)` converts `snake_case` to `Title Case`: `key.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase())`. Tag cards show `"Bottle · Alcohol"` (object + category). Type pills replace the old `<select>` — clicking an active pill deselects it.

### Browsing and editing uploads

A bare `/tag` starts with **Not tagged yet** and ignores previous grid filters. A link such as `/tag?view=verified&page=2&photo=4831&per_page=50` restores the selection from the URL. The grid and editor use the same filter serializer. **Not tagged yet** always opens the entire backlog and preserves page size. The count describes the whole account. The position describes the current view.

Browser Back and Forward step through views in both the uploads grid and the editor. Previous and Next wrap across pages and update the current history entry. Returning to a view restores its filters and last selected photo. **My uploads** goes directly to the original grid page and focuses the original card or its nearest remaining neighbour. Selecting another view keeps the current photo if it still matches. **Clear filters** in the editor preserves the current view and page size.

Click a tag name, summary or blank card area to toggle its details. Type, quantity, pickup and removal controls work independently. Opening one card closes another. **Undo removal** restores the last removed observation or cleared group.

### Saving and conflicts

- A first submission requires both an absent summary and no observations. If only one exists, **Repair tags** asks the owner to confirm a non-empty replacement via PUT. Teacher-approved photos remain read-only for owners.
- The shared serializer preserves category, type, pickup, extras and independent brand quantities. Unresolved tags, missing images, unchanged drafts and active writes disable saving.
- **Save changes** keeps the current photo. Select **Next after save** for batch editing. **Not tagged yet** advances automatically. When a photo leaves the selection, its successor takes its place. Clearing all saved tags and deleting a photo require confirmation.
- Drafts stay in memory across pages and views. Return to a photo with the arrows or use browser Back to revisit a previous view. The editor restores your draft automatically. Leaving the editor or reloading warns about unsaved changes. A new session clears them.
- After a conflicting write, compare the latest saved tags and the draft. Keeping the draft requires confirmation and a separate save. Retry after a successful save reloads the selection without replaying the write. A successful write refreshes user XP. Submitted cards remain visible until the refreshed selection arrives. A retried first save that already matches the saved tags clears the draft.

### Keyboard shortcuts

| Key | Action |
|---|---|
| ← or J, → or K | Previous or next photo outside text fields and zoom |
| / | Focus search |
| Enter or Space on a card heading | Toggle details |
| Enter outside controls, Ctrl/Cmd + Enter from a text field | Save when enabled |
| 1–9 | Adjust the last tag quantity outside controls |
| M or Z | Toggle magnifier |
| Escape | Close details or reset zoom |
| ? | Show shortcuts |

### Implementation and tests

`AddTags.vue` uses `useUploadNavigation` for selection and `useUploadDrafts` for per-photo edits. Both live under `resources/js/composables/tagging`. The owner flow shares tag serialization, snapshot comparison and the photo viewer with review screens. The photos store owns pagination and API calls. See [the v3 API](API.md#user-photos), `tests/js/uploadEditor.test.js`, `tests/js/tagging.test.js` and `tests/Feature/User/UploadNavigationTest.php`.

## Related Docs

- `readme/docs/XP.md` — XP scoring, quantity rules, special objects, levels
- `readme/docs/Metrics.md` — metrics pipeline and aggregation
- `readme/docs/Achievements.md` — achievements (incl. types/materials checkers)
- `readme/docs/Upload.md` — upload/tagging architecture, metrics pipeline, Redis key alignment
- `readme/docs/Mobile.md` — mobile v4→v5 tag shim (`ConvertV4TagsAction`)
- `readme/docs/PostMigrationCleanup.md` — remaining post-migration code cleanup (legacy columns, orphaned rows)
- `readme/docs/API.md` — full API endpoint reference (source of truth for request/response contracts)
