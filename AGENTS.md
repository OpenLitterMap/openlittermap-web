# OpenLitterMap Web

Open-source platform for mapping and tagging litter worldwide. Laravel 13 + Vue 3 SPA.

## Quick Reference

```
node v24.22.1
npm v12.2.1
```

```bash
# Install
composer install && npm install
cp .env.example .env && php artisan key:generate

# Dev servers
php artisan serve          # Backend (localhost:8000)
npm run dev                # Frontend Vite HMR

# Build
npm run build

# Tests (PHPUnit 11)
php artisan test                                          # All tests
php artisan test tests/Feature/Teams/CreateTeamTest.php   # Single file
php artisan test --filter=test_method_name                # Single test

# Database
php artisan migrate
php artisan migrate:rollback

# Queues & WebSockets
php artisan queue:work
php artisan reverb:start
php artisan horizon

```

## Tech Stack

- **Backend:** PHP 8.5, Laravel 13
- **Frontend:** Vue 3 (Composition API + `<script setup>`), Pinia, Vue Router 4, Tailwind CSS 3.4, Vite 6
- **Database:** MySQL 8.0+, Redis 7+
- **Auth:** Laravel Passport (OAuth2) + Sanctum
- **Storage:** AWS S3 (prod), MinIO (dev)
- **Real-time:** Laravel Reverb / Pusher + Echo
- **Payments:** Stripe via Laravel Cashier
- **Permissions:** Spatie Laravel Permission 6

## Project Structure

```
app/
  Actions/           # Command-pattern action classes
  Http/Controllers/  # Thin controllers
  Http/Requests/     # Form request validation
  Http/Resources/    # API response transformers
  Models/            # Eloquent models
  Services/          # Business logic
  Jobs/              # Queued background jobs
  Events/            # Domain events
  Listeners/         # Event handlers
  Traits/            # Shared traits
  Console/Commands/  # Artisan commands

resources/js/
  app.js             # Vue entry point
  App.vue            # Root component
  components/        # Reusable components
  views/             # Page components (by feature)
  stores/            # Pinia stores
  router/index.js    # Vue Router config
  i18n.js            # Internationalization
  echo.js            # WebSocket setup
  langs/             # Translation files

routes/
  web.php            # SPA catch-all
  api.php            # API routes (v1, v2, v3)

tests/
  Feature/           # Integration tests
  Unit/              # Unit tests
  Helpers/           # Test utilities
```

## Code Style

**PHP:** Laravel StyleCI preset (PSR-4 autoloading)
**JS/Vue:** Prettier — 4-space indent, 120 char width, single quotes, trailing commas (ES5)
**General:** UTF-8, LF line endings, no trailing whitespace

## Conventions

- Vue components use Composition API with `<script setup>`
- PascalCase for Vue component filenames
- camelCase for JS functions/variables
- Business logic goes in Actions or Services, not controllers
- Tests use `RefreshDatabase` trait for isolation
- Factories in `database/factories/`, seeders in `database/seeds/`
- Vite aliases: `@` = `resources/js/`, `@stores` = `resources/js/stores/`

## API

- Current version: v3 (`/api/v3/...`)
- Auth: Passport/Sanctum tokens or session-based web guard
- Resources in `app/Http/Resources/` for response formatting

## CI (GitHub Actions)

Runs on pushes and PRs targeting `master` or another branch.
Pipeline: PHP 8.5, MySQL 8.0, Redis 7 — composer install, migrations and PHPUnit. Node 24.22.1 runs `npm ci` and `npm test`. CI builds the app and runs `npm run test:map-browser`. Run `npm run test:queue-browser` separately.

## Current State (v5 — shipped to `master`)

Teams v5, tagging v5.1 (category disambiguation, type pills, level titles), clustering fixes, school facilitator queue (3-panel with tag editing, delete/revoke/safeguarding, member stats), user journey bug fixes, uploads page (delete/edit photos), map popup v5.1 fix, public profiles, leaderboard immediate credit, global stats, translations, lifecycle tests — all merged to `master`. Admin dashboard update (v5.13.6): Users panel with filters and URL state, admin two-factor, shared pending-review scope, superadmin leaderboard details. 1500+ tests passing. Post-migration code cleanup pending — see `readme/docs/PostMigrationCleanup.md`.

## OpenLitterMap Context
UN-endorsed Digital Public Good for environmental citizen science.
500k+ uploads, 110+ countries, 98+ peer-reviewed citations.
Built by a single developer over 17 years.

## Key Architectural Invariants
- `photos.remaining` is deprecated (drop post-migration) — `picked_up` is now per-tag on `photo_tags.picked_up` (nullable boolean: true/false/null). XP bonus is +5 per object quantity where `picked_up=true` (not photo-level). Brand-only, material-only, and custom-only tags don't get the picked_up bonus.
- `users.total_images` is deprecated — profile upload counts use `Photo::where('user_id', $id)->count()` as fallback when Redis is empty. Do NOT increment/decrement `total_images` in new code.
- School team photos: `is_public=false` until teacher approval (see `readme/docs/SchoolPipeline.md`)
- `users.public_photos` boolean (default true) — user-level default for photo visibility. Precedence: school team override > request `is_public` param > `users.public_photos` > `true`
- `PATCH /api/v3/photos/{id}/visibility` toggles per-photo visibility (owner only, school photos rejected with 403)
- Private-by-choice photos (user sets `public_photos=false`) get immediate metrics (XP, leaderboard) — only hidden from map/clusters/points API. Metrics gate checks `team->isSchool()`, NOT `is_public`
- PhotoObserver marks dirty tiles when a public photo is created, deleted or moved, and when `is_public` changes. Verification changes mark nothing; approval marks a tile only when it publishes the photo or moves its tile
- Own-user profile queries (geojson, location counts) include private photos. Public profile `show()` excludes them
- `UsersUploadsController::index()` returns `is_public` and `school_team` fields per photo
- `TagsVerifiedByAdmin` fires for ALL non-school users at tag time (leaderboard credit is immediate). Only school students wait for teacher approval
- All public/global queries MUST use `Photo::public()` scope or `where('is_public', true)`
- On the global map = `is_public = 1` and not soft-deleted, at any verification level. Verified (`isPublicReady()`, level 2+) unlocks image, tags, summary, `picked_up` and social links; unverified points are amber, show date and contributor only, and public map endpoints omit their image address, summary and tag data. The member-only team map retains review access. Tag filters match verified photos only. Never compare verification to a literal in new code
- `PublicMapCache::version()` is the cache generation in `pts:v2:g{v}:`, `pts:stats:v1:g{v}:` and `clusters:v5:g{v}:` keys. `PublicMapCache::invalidate()` runs after commit when a photo is made private, deleted or loses verification, and on teacher revoke. Rebuild affected public cells on withdrawal. Direct photo links refresh the cached box and stats. Apply the public coordinate index and `photos.map_identity_hidden` migrations before switching releases. Use `Photo::hidesMapIdentity()` on map responses
- School teams must NOT be `is_trusted` (aggregate data would leak before teacher review)
- `AddTagsToPhotoAction` generates summary + XP regardless of trust level (null summary = zero metrics)
- `VerificationStatus` enum cast is on Photo model — use `->value` for `>=`/`<` comparisons, direct enum for `===`
- `Photo.geom` column is binary spatial data — hidden from JSON via `$hidden` array
- `photo_tags` table uses FK columns (`category_id`, `litter_object_id`), NOT string columns. All three (`category_litter_object_id`, `category_id`, `litter_object_id`) are **nullable** — extra-tag-only PhotoTags have null CLO
- `AddTagsToPhotoAction` preserves explicit categories. Without one, prefer an existing `other` CLO, then a sole category; reject ambiguity. Editors should send the recorded category or CLO. Brand-only, material-only, and custom-only tags use `createExtraTagOnly()` with null CLO
- Replace tags (`PUT /api/v3/tags`) accepts empty `tags: []` to clear all tags from a photo
- Object retirement uses `litter_objects.retired_at`, `merged_into_id` and `merged_into_type_id`; resolve the object replacement before choosing its CLO. `olm:migrate-tag` needs no source CLO or production seeder. See `readme/docs/PostTagMigrationClean.md`.
- `LitterObject::active()` delegates to `retired(false)`; `retired()` selects retired objects. Use `active()` explicitly for catalogue/search/top tags. No global scope: stale submissions, migration retries and historical reads need retired records. See `readme/docs/Tags.md#active-and-retired-objects`.
- `TagsConfig` provides helper methods: `buildObjectMap()`, `buildObjectMaps()`, `allMaterialKeys()`, `allTypeKeys()` — use these instead of hardcoding lists
- Use lowercase `snake_case` for new catalogue keys and migration destinations. Separate each word with an underscore, as in `medium_plastic`. Keep legacy source keys exact.
- Track approved tag mappings and verified local runs in the production rehearsal order in `readme/audit/RemainingTagMigrations.md`. Preserve the exact preview arguments, including category, link and type options. Keep approval, local completion and production execution distinct.
- Legacy v1/v2 mobile endpoints removed (2026-03-01) — mobile uses v3 endpoints with CLO format only
- `Photo` model has `SoftDeletes`. Owner, teacher and participant deletes use `forceDelete()` (cascading FKs on `photo_tags` → `photo_tag_extras` handle cleanup); the admin delete soft-deletes. Every public map query excludes soft-deleted rows (`Photo::public()` in Eloquent, `ClusteringService::ON_PUBLIC_MAP_SQL` in raw SQL)
- Locations API uses `locations`/`location_type` keys (not `children`/`children_type`)
- `UsersUploadsController` returns tags under key `'new_tags'` (frontend reads `photo.new_tags`)
- Untagged photo filter uses `whereNull('summary')` — summary is set by `GeneratePhotoSummaryService` when tags are added, regardless of verification status
- Public clusters use `team_id = 0` and `year = 0` for all dates or a supported capture year. Year filtering is always available. Backfill tile keys and historical clusters as described in `readme/docs/Clustering.md`. Public rebuilds, committed tile work and world updates rotate the cluster cache revision.
- Map cluster layer MUST be added to Leaflet map unconditionally (not gated on initial feature count)
- Teacher delete/revoke MUST call `MetricsService::deletePhoto()` before state change to reverse metrics
- PointsController masks student identity on global map when `team.hasSafeguarding()` (name/username/social = null)
- Points API returns `page` (not `current_page`) at root level — frontend normalizes to `current_page`
- Nav.vue `isAdmin` is `userStore.hasRole('admin', 'superadmin')` — helpers see no admin links (every admin page refuses them); the Horizon link is superadmin only
- `MetricsService` is the SINGLE WRITER for all metrics (MySQL `metrics` table + Redis). Never use `DB::table('metrics')->increment()` or `Redis::hincrby()` directly
- Redis is a derived cache; per-object counts rebuild from processed photo snapshots, not the totals-only `metrics` table. Never treat Redis as source of truth
- Location tables store identity only (no aggregate counters). Stats live in Redis + `metrics` table
- `auth:sanctum` routes in tests: use `actingAs($user)` with NO guard arg, NOT `actingAs($user, 'api')`
- `result_string` and `total_litter` columns are write-only — all active endpoints use `summary` and `total_tags`
- `PhotoTagsController::update()` (replace tags) MUST use `DB::transaction()` — delete+reset+add must be atomic
- `UsersUploadsController::getNewTags()` returns `litter_object_type_id` — required for edit round-trips
- `readme/docs/API.md` is the API source of truth — consult before modifying any endpoint, update docs when changing response shapes
- Admin roles: `superadmin` (all access), `admin` (photo review + user list), `helper` (no admin pages) — Spatie Permission on `web` guard
- `Photo::scopeAwaitingAdminReview()` is the SINGLE definition of "pending admin review" (queue list, stats, per-user counts, Approve All, single approve). Never re-write its conditions inline. Factory state: `Photo::factory()->awaitingAdminReview()`
- Admin feature tests sign in with `actingAsAdmin($user)` (seeds a valid two-factor proof), not `actingAs()`
- `GET /api/leaderboard` adds an `account` object per entry for a web-session superadmin only. Never add account fields to the public entry shape
- Impersonation is view only: `ObserveOnlyWhileImpersonating` (api middleware group) refuses every non-read request while `impersonating_from` is in the session, except stop and logout. A GET that acts rather than reads (the profile data export) goes in its `NOT_READS` list. Do not add per-controller impersonation checks
- Admin Users page keeps filters, sort and page in the URL; free-text search stays out of the URL (it may contain an email)
- Photo deletion must reverse metrics first: call `MetricsService::deletePhoto()` BEFORE `$photo->delete()`
- Consistent API field naming: all list/leaderboard endpoints use `total_tags`, `total_images`, `total_members`, `created_at`, `updated_at` — never `total_litter`, `tags`, `photos`, `contributors`
- `GET /api/global/stats-data` is public (no auth) — returns `total_tags`, `total_images`, `total_users`, `new_users_last_24_hours`, `new_users_last_7_days`, `new_users_last_30_days`, `new_tags_last_24_hours`, `new_tags_last_7_days`, `new_tags_last_30_days`, `new_photos_last_24_hours`, `new_photos_last_7_days`, `new_photos_last_30_days` from metrics table + users table. Also returns legacy `*_today` aliases (`new_users_today`, `new_tags_today`, `new_photos_today`) for pre-v5.7 mobile compat

## Level System
XP-threshold based levels defined in `config/levels.php`. `LevelService::getUserLevel($xp)` returns level info.
- Thresholds (11 levels): 0 (Noob), 100 (Litter Picker), 1000 (Litter Wizard), 5000 (Trash Warrior), 10000 (Early Guardian), 15000 (Trashmonster), 50000 (Force of Nature), 100000 (Planet Protector), 200000 (Galactic Garbagething), 500000 (Interplanetary), 1000000 (SuperIntelligent LitterMaster)
- User model `next_level` accessor calls `LevelService::getUserLevel()` — returns `level`, `title`, `xp_for_next`, `xp_into_level`, `progress_percent`
- Frontend reads `user.next_level.title` and `user.next_level.xp_for_next` for display

## Verification Pipeline
- 0 UNVERIFIED: uploaded, no tags. After tagging by non-trusted user: stays at 0. A public photo at level 0 is on the global map as an amber point and counted in clusters, with image and tags hidden; metrics ARE processed (user appears on leaderboard)
- 1 VERIFIED: tagged by school student (awaiting teacher approval). Metrics NOT processed yet
- 2 ADMIN_APPROVED: verified by admin/trusted user OR teacher-approved. Reveals image, tags and summary on the global map
- 3 BBOX_APPLIED: bounding boxes drawn
- 4 BBOX_VERIFIED: bounding boxes verified
- 5 AI_READY: ready for OpenLitterAI training

## Teams v5 Status
Fully deployed. 1500+ tests passing. Facilitator queue (3-panel admin-like UI for school teachers) complete. See `readme/docs/Teams.md` and `readme/docs/SchoolPipeline.md` for architecture.

## Code Preferences
- Do not over-engineer
- Do not create new files unless asked
- Do not rename files unless asked

## Domain Documentation (read the relevant file before working in that area)
- `readme/docs/Achievements.md` — Achievements system audit and architecture
- `readme/docs/ArtisanCommands.md` — All custom artisan commands and scheduler config
- `readme/docs/Clustering.md` — Map clustering system (tile keys, zoom levels, dirty tiles, GeoJSON API)
- `readme/docs/Leaderboards.md` — Leaderboard system (Redis ZSETs + MySQL per-user metrics)
- `readme/docs/Locations.md` — Location and geography system
- `readme/docs/Metrics.md` — Metrics pipeline and aggregation
- `readme/docs/PostMigrationCleanup.md` — Post-migration cleanup tasks (pending v4 code removal; links the v5 migration tooling)
- `readme/docs/SchoolPipeline.md` — School approval pipeline (critical data flow)
- `readme/docs/Tags.md` — Tagging system and categories
- `readme/docs/Teams.md` — Teams architecture, permissions, safeguarding, API routes
- `readme/docs/Upload.md` — Photo upload pipeline
- `readme/docs/Admin.md` — Admin verification system, queue UI, roles/permissions
- `readme/docs/AdminTwoFactor.md` — Admin 2FA spec
- `readme/docs/AdminUsersPanel.md` — Admin Users panel, the single definition of "pending", review history
- `readme/docs/AdminLocal.md` — Known gaps and production specifics (local only, gitignored — see below)
- `readme/docs/API.md` — Comprehensive API endpoint reference (source of truth for all request/response contracts)
- `readme/docs/Mobile.md` — Mobile app (v3 API surface) & removed-endpoint history
- `readme/docs/Profile.md` — User profile, settings, privacy, public profiles, account deletion
- `readme/docs/Setup.md` — Local dev setup, HTTPS with Valet, Reverb TLS configuration
- `readme/docs/Translations.md` — Frontend i18n setup (vue-i18n v9)
- `readme/docs/Onboarding.md` — New user onboarding flow (Welcome → Upload → Tag → Celebration), GPS instructions, route guards, geolink
- `readme/docs/XP.md` — XP scoring, quantity rules, special objects, levels, admin XP
- `readme/docs/Terms.md` — Terms & Conditions source content (Vue component renders this)
- `readme/docs/Privacy.md` — Privacy Policy source content with GDPR legal basis (Vue component renders this)
- `readme/docs/Twitter.md` — Automated Twitter/X commands (schedule, data sources, tweet format, Browsershot config)
- `readme/docs/Email.md` — Email subsystem (campaign send + ledger, SNS bounce/complaint suppression loop, backfill import, subscribe/unsubscribe, resend runbook)
- `readme/docs/TagSuggestions.md` — Quick tags sync API (mobile presets, bulk-replace, cross-device sync)
- `readme/docs/ExportData.md` — CSV data export system (user/team/location exports, column layout, date filters, S3 pipeline)
- `readme/docs/ViteUpgradePlan.md` — Vite 8 / Rolldown upgrade plan (why the 6→8 bump was reverted, CJS/UMD interop root cause, at-risk deps, fix options, de-risk path, readiness checklist)

## Admin Docs
This is an open-source repo. The admin docs are tracked; one file of sensitive notes is not.
- `readme/docs/Admin.md`, `AdminTwoFactor.md` and `AdminUsersPanel.md` are tracked and describe how the admin system works
- `readme/docs/AdminLocal.md` is gitignored. Never commit, force-add (`git add -f`) or un-ignore it
- These belong in `AdminLocal.md` only, never in tracked files, changelog entries, `## Public` blocks, `README.md`, commit messages or PR descriptions:
    - known gaps and weaknesses (anything of the form "X is not yet checked / logged / enforced")
    - hardening that was considered and declined, and security paths that were not tested
    - production specifics: which admin settings are on, who holds which role, rollout status, incidents
- Admin features and how they work may be described normally everywhere else
- `AdminLocal.md` is not backed up by git and does not exist in a fresh clone. If it is missing, ask the user rather than recreating it from memory
- Once a gap is fixed, its description can move to the tracked docs

## Specs and Plans
Design specs and implementation plans are working files, not part of the repo.
- Write them under `docs/superpowers/` (`specs/`, `plans/`), which is gitignored. Never commit, force-add (`git add -f`) or un-ignore them
- Do not cite a spec or plan path in tracked files, changelog entries, commit messages or PR descriptions
- Anything from a spec that should last goes in the relevant `readme/docs/*.md` file once the work ships

## Daily Changelog
After every change in a session, append a one-line entry to `readme/changelog/YYYY/MM/changelog-YYYY-MM-DD.md` (create the file, and its year/month folders, if they don't exist for today's date). Group entries by session. This is the running record of all work done each day.

### `## Public` block (what OLMbot posts)
A changelog file MAY include a single `## Public` block — curated, plain-language release notes that the `twitter:changelog` bot posts to the social feeds (Bluesky; X gated off). Rules:
- **Audience:** OLM users, educators/schools, the citizen-science community, funders. NOT contributors — they read the PR. No file paths, class/function names, route/throttle internals. If a teacher couldn't follow it, rewrite it.
- **0–3 plain-language points written as tight prose** (not a bullet list). The whole post must fit ONE Bluesky post (300 chars) — write to that ceiling. If it genuinely needs more it threads, but one post under 300 is the default unit.
- **Lead with what matters most to an observer:** privacy/safeguarding and access changes first, usability/speed after.
- **One `## Public` per release, on the day the release lands.** A multi-day feature gets a single public post on its completion day — do NOT fragment it across each day the work spanned (that re-buries the headline change). When the release day arrives, consolidate the user-facing story into one block and leave the earlier days' blocks absent.
- **Every BOOP gets a `## Public` block.** A BOOP is a release, so it always adds or extends the day's block — including maintenance, security and infrastructure work, described in plain language by what it means for users (safer, faster, more reliable) rather than what changed in the code. Days with no BOOP stay silent: leave the block absent and the bot posts nothing. The detailed session entries above stay as the internal record regardless.
- The block runs from the `## Public` heading to the next heading; place it directly under the `# YYYY-MM-DD` title. See `readme/changelog/2026/06/changelog-2026-06-27.md`, `changelog-2026-06-28.md` and `2026/05/changelog-2026-05-04.md` for worked examples.

The mobile app (react-native) repo follows the same `## Public` convention in its own changelog; the bot fetches that file and adds a second post on days both have content (mobile after web). Mobile blocks self-label (e.g. "OpenLitterMap app update 📱…").

## Versioning
- The single source of truth for the app version is `package.json` `"version"` field
- Vite exposes it as `__APP_VERSION__` (defined in `vite.config.js`) — Footer.vue reads it from there
- Format: `MAJOR.MINOR.PATCH` (e.g. `5.1.0`)
- **Patch bump** (`5.0.3` → `5.0.4`): bug fixes, config changes, docs, refactors, template updates, test additions
- **Minor bump** (`5.0.25` → `5.1.0`): new user-facing features (new page, new command, new API endpoint, new UI component, new email campaign, new integration). Resets patch to 0
- **Major bump**: reserved for full platform rewrites (v5 → v6). Only bump on explicit user request
- If unsure whether a change is patch or minor, **ask the user**
- Include the version number in each `readme/changelog/YYYY/MM/changelog-YYYY-MM-DD.md` entry

## BOOP
When the user says "BOOP", perform all of the following:
1. Determine if the change is a new feature (minor bump) or a fix/improvement (patch bump). Ask if unsure
2. Bump the appropriate version in `package.json` (and the matching `version` fields at the top of `package-lock.json`)
3. Append a one-line entry, ending with the version, to today's changelog at `readme/changelog/YYYY/MM/changelog-YYYY-MM-DD.md` (e.g. `readme/changelog/2026/12/changelog-2026-12-03.md`). Create the year and month folders and the file if they don't exist. Never write to the old flat `readme/changelog/YYYY-MM-DD.md` path — the bot no longer reads it
4. Add or extend that file's `## Public` block, directly under the `# YYYY-MM-DD` title (see Daily Changelog). Every BOOP is posted by OLMbot, so internal-only work still gets a plain-language line; keep the whole block within one Bluesky post (300 chars)
5. Update any readme docs (`readme/docs/*.md`) affected by the changes
6. Update any skills files affected by the changes

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.5.11
- laravel/cashier (CASHIER) - v16
- laravel/framework (LARAVEL) - v13
- laravel/horizon (HORIZON) - v5
- laravel/passport (PASSPORT) - v12
- laravel/prompts (PROMPTS) - v0
- laravel/pulse (PULSE) - v1
- laravel/reverb (REVERB) - v1
- laravel/sanctum (SANCTUM) - v4
- livewire/livewire (LIVEWIRE) - v4
- laravel/boost (BOOST) - v2
- laravel/mcp (MCP) - v0
- phpunit/phpunit (PHPUNIT) - v11
- laravel-echo (ECHO) - v1
- tailwindcss (TAILWINDCSS) - v3
- vue (VUE) - v3
- prettier (PRETTIER) - v3

## Skills Activation

This project has domain-specific skills available. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

- `olm-architecture` — **Start here.** OpenLitterMap v5 architecture reference. Tag pipeline, MetricsService, VerificationStatus, school privacy, Redis keys, roles, clustering, levels. Use BEFORE writing any OLM code.
- `tailwindcss-development` — Styles applications using Tailwind CSS v3 utilities. Activates when adding styles, restyling components, working with gradients, spacing, layout, flex, grid, responsive design, dark mode, colors, typography, or borders; or when the user mentions CSS, styling, classes, Tailwind, restyle, hero section, cards, buttons, or any visual/UI changes.
- `achievements-system` — AchievementEngine, AchievementRepository, milestone checkers, AchievementsSeeder, user_achievements pivot, AchievementsController API, and achievement evaluation flow.
- `admin-system` — AdminController, photo approval, tag editing, deletion, MetricsService integration, admin middleware, verification queue, and admin XP.
- `api-endpoints` — REST API endpoints, route structure, auth guards, request/response contracts, error patterns, and the full API surface for web SPA and mobile clients.
- `clustering-system` — ClusteringService, tile keys, dirty tiles/teams, clustering commands, ClusterController GeoJSON API, PhotoObserver dirty marking, and map cluster rendering.
- `leaderboard-system` — LeaderboardController, Redis sorted sets for all-time XP rankings, per-user metrics rows for time-filtered rankings, rewardXpToAdmin, and leaderboard privacy.
- `location-system` — Countries, states, cities, ResolveLocationAction, Location base model, LocationType enum, geocoding, and location-level Redis data.
- `metrics-pipeline` — MetricsService, RedisMetricsCollector, ProcessPhotoMetrics, metrics table, Redis stats, leaderboards, XP processing, and photo processing state (processed_at/fp/tags/xp).
- `mobile-shim` — Mobile API surface (v3 only), removed legacy endpoints, and the v5-native tag format for mobile clients.
- `photo-pipeline` — Photo upload, tagging, verification status, summary generation, XP calculation, AddTagsToPhotoAction, UploadPhotoController, and the VerificationStatus enum.
- `profile-system` — ProfileController, ApiSettingsController, DeleteAccountController, user stats, LevelService, privacy toggles, public profiles, and account deletion.
- `tagging-system` — PhotoTag, PhotoTagExtraTags, categories, litter objects, materials, brands, ClassifyTagsService, GeneratePhotoSummaryService, tag migration, and the v4-to-v5 conversion.
- `teams-safeguarding` — Teams, school teams, team photos, approval flow, TeamPhotosController, facilitator queue (3-panel), privacy, is_public, PhotoObserver, MasksStudentIdentity, and safeguarding.
- `testing-patterns` — Writing and fixing tests, test factories, Event::fake patterns, auth guard testing, PHPUnit configuration, deprecated test groups, and common test pitfalls.
- `v5-migration` — The olm:v5 migration script, UpdateTagsService, batch processing, migrated_at, ClassifyTagsService deprecated mappings, and data migration from v4 category tables.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

- Laravel Boost is an MCP server that comes with powerful tools designed specifically for this application. Use them.

## Artisan

- Use the `list-artisan-commands` tool when you need to call an Artisan command to double-check the available parameters.

## URLs

- Whenever you share a project URL with the user, you should use the `get-absolute-url` tool to ensure you're using the correct scheme, domain/IP, and port.

## Tinker / Debugging

- You should use the `tinker` tool when you need to execute PHP to debug code or query Eloquent models directly.
- Use the `database-query` tool when you only need to read from the database.
- Use the `database-schema` tool to inspect table structure before writing migrations or models.

## Reading Browser Logs With the `browser-logs` Tool

- You can read browser logs, errors, and exceptions using the `browser-logs` tool from Boost.
- Only recent browser logs will be useful - ignore old logs.

## Searching Documentation (Critically Important)

- Boost comes with a powerful `search-docs` tool you should use before trying other approaches when working with Laravel or Laravel ecosystem packages. This tool automatically passes a list of installed packages and their versions to the remote Boost API, so it returns only version-specific documentation for the user's circumstance. You should pass an array of packages to filter on if you know you need docs for particular packages.
- Search the documentation before making code changes to ensure we are taking the correct approach.
- Use multiple, broad, simple, topic-based queries at once. For example: `['rate limiting', 'routing rate limiting', 'routing']`. The most relevant results will be returned first.
- Do not add package names to queries; package information is already shared. For example, use `test resource table`, not `filament 4 test resource table`.

### Available Search Syntax

1. Simple Word Searches with auto-stemming - query=authentication - finds 'authenticate' and 'auth'.
2. Multiple Words (AND Logic) - query=rate limit - finds knowledge containing both "rate" AND "limit".
3. Quoted Phrases (Exact Position) - query="infinite scroll" - words must be adjacent and in that order.
4. Mixed Queries - query=middleware "rate limit" - "middleware" AND exact phrase "rate limit".
5. Multiple Queries - queries=["authentication", "middleware"] - ANY of these terms.

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.

## Constructors

- Use PHP 8 constructor property promotion in `__construct()`.
    - `public function __construct(public GitHub $github) { }`
- Do not allow empty `__construct()` methods with zero parameters unless the constructor is private.

## Type Declarations

- Always use explicit return type declarations for methods and functions.
- Use appropriate PHP type hints for method parameters.

<!-- Explicit Return Types and Method Params -->
```php
protected function isAccessible(User $user, ?string $path = null): bool
{
    ...
}
```

## Enums

- Typically, keys in an Enum should be TitleCase. For example: `FavoritePerson`, `BestLake`, `Monthly`.

## Comments

- Prefer PHPDoc blocks over inline comments. Never use comments within the code itself unless the logic is exceptionally complex.

## PHPDoc Blocks

- Add useful array shape type definitions when appropriate.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using the `list-artisan-commands` tool.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

## Database

- Always use proper Eloquent relationship methods with return type hints. Prefer relationship methods over raw queries or manual joins.
- Use Eloquent models and relationships before suggesting raw database queries.
- Avoid `DB::`; prefer `Model::query()`. Generate code that leverages Laravel's ORM capabilities rather than bypassing them.
- Generate code that prevents N+1 query problems by using eager loading.
- Use Laravel's query builder for very complex database operations.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `list-artisan-commands` to check the available options to `php artisan make:model`.

### APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## Controllers & Validation

- Always create Form Request classes for validation rather than inline validation in controllers. Include both validation rules and custom error messages.
- Check sibling Form Requests to see if the application uses array or string based validation rules.

## Authentication & Authorization

- Use Laravel's built-in authentication and authorization features (gates, policies, Sanctum, etc.).

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Queues

- Use queued jobs for time-consuming operations with the `ShouldQueue` interface.

## Configuration

- Use environment variables only in configuration files - never use the `env()` function directly outside of config files. Always use `config('app.name')`, not `env('APP_NAME')`.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== laravel/v13 rules ===

# Laravel 13

- CRITICAL: ALWAYS use `search-docs` tool for version-specific Laravel documentation and updated code examples.
- This project upgraded from Laravel 10 without migrating to the streamlined file structure introduced in Laravel 11.
- This is perfectly fine and recommended by Laravel. Follow the existing structure from Laravel 10. We do not need to migrate to the Laravel 11 structure unless the user explicitly requests it.

## Laravel 10 Structure

- Middleware typically lives in `app/Http/Middleware/` and service providers in `app/Providers/`.
- There is no `bootstrap/app.php` application configuration in a Laravel 10 structure:
    - Middleware registration is in `app/Http/Kernel.php`
    - Exception handling is in `app/Exceptions/Handler.php`
    - Console commands and schedule registration is in `app/Console/Kernel.php`
    - Rate limits likely exist in `RouteServiceProvider` or `app/Http/Kernel.php`

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel 11 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

## New Artisan Commands

- List Artisan commands using Boost's MCP tool, if available. New commands available in Laravel 11:
    - `php artisan make:enum`
    - `php artisan make:class`
    - `php artisan make:interface`

=== phpunit/core rules ===

# PHPUnit

- This application uses PHPUnit for testing. All tests must be written as PHPUnit classes. Use `php artisan make:test --phpunit {name}` to create a new test.
- If you see a test using "Pest", convert it to PHPUnit.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should cover all happy paths, failure paths, and edge cases.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files; these are core to the application.

## Running Tests

- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test --compact`.
- To run all tests in a file: `php artisan test --compact tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --compact --filter=testName` (recommended after making a change to a related file).

=== tailwindcss/core rules ===

# Tailwind CSS

- Always use existing Tailwind conventions; check project patterns before adding new ones.
- IMPORTANT: Always use `search-docs` tool for version-specific Tailwind CSS documentation and updated code examples. Never rely on training data.
- IMPORTANT: Activate `tailwindcss-development` every time you're working with a Tailwind CSS or styling-related task.

</laravel-boost-guidelines>
