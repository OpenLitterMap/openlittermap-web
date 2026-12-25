# OpenLitterMap API

Base URL: `/api`

## Authentication

Most endpoints require a Bearer token (Sanctum) or active session.

- **Session auth (SPA):** `POST /api/auth/login` sets a session cookie
- **Token auth (Mobile):** `POST /api/auth/token` returns a Sanctum `token`

Include the token as: `Authorization: Bearer <token>`

All `auth:sanctum` routes accept both session cookies and Bearer tokens.

---

## Auth Endpoints

### POST /api/auth/token — Mobile Token Login

**Auth:** None (guest)
**Rate limit:** 10 attempts per minute

**Request:**
```json
{
  "identifier": "email_or_username",
  "password": "secret"
}
```

Backward compat: accepts `email` or `username` field if `identifier` is absent.
Priority: `identifier` > `email` > `username`.
Auto-detects email vs username via `filter_var()`.

**Response (200):** Returns enriched profile data so mobile can skip the separate `GET /api/user/profile/index` call. Same shape as register.
```json
{
  "token": "1|abcdef1234567890...",
  "user": {
    "id": 1, "name": null, "username": "johndoe", "email": "user@example.com",
    "avatar": "default.jpg", "created_at": "2020-01-15T10:30:00+00:00",
    "member_since": "January 2020", "global_flag": "us",
    "public_profile": true, "show_name": true, "show_username": true,
    "show_name_maps": true, "show_username_maps": true,
    "picked_up": false, "previous_tags": false, "emailsub": true,
    "prevent_others_tagging_my_photos": false, "public_photos": true
  },
  "stats": { "uploads": 42, "tags": 150, "xp": 5000, "littercoin": 250 },
  "level": {
    "level": 4, "title": "Litter Wizard", "xp": 5000,
    "xp_into_level": 0, "xp_for_next": 5000, "xp_remaining": 5000, "progress_percent": 0
  },
  "rank": { "global_position": 12, "global_total": 500, "percentile": 97.6 },
  "team": { "id": 5, "name": "Team A" }
}
```

**Note:** Mobile response is lean — does NOT include `achievements`, `locations`, `global_stats`, `stats.streak`, `stats.photo_percent`, or `stats.tag_percent`. These are only returned by `GET /api/user/profile/index` for the SPA dashboard.

**Error (422):**
```json
{
  "message": "The given data was invalid.",
  "errors": { "identifier": ["The auth.failed message"] }
}
```

Previous tokens named `mobile` are revoked on each login (prevents token buildup).
Token is created with name `mobile`: `$user->createToken('mobile')`.

---

### POST /api/auth/login — Session Login (SPA)

**Auth:** None (guest)
**Rate limit:** 7 **failed** attempts per minute, keyed by `identifier` + IP (disabled on localhost). Successful logins never count toward the limit and clear the counter. Keying on the identifier means one account's failures (or a brute-force attempt) cannot lock out other users sharing the same IP — important for schools behind a single NAT. Returns `429` once the limit is hit.

**Request:**
```json
{
  "identifier": "email_or_username",
  "password": "secret",
  "remember": true
}
```

**Response (200):**
```json
{
  "success": true,
  "user": { /* full user object */ }
}
```

Session is regenerated after login. `remember` sets 2-week persistent cookie.

---

### POST /api/auth/logout

**Auth:** Required (web session)
**Middleware:** `web`, `auth:web`

**Response (200):**
```json
{ "success": true }
```

---

### POST /api/auth/register

**Aliases:** `POST /api/register` (legacy mobile)
**Auth:** None (guest)

**Request:**
```json
{
  "email": "user@example.com",
  "password": "min8chars",
  "username": "optional_3to255_alphanum"
}
```

| Field | Rules |
|-------|-------|
| `email` | required, valid email, max 75, unique |
| `password` | required, min 8 chars |
| `username` | optional (auto-generated if omitted), 3-255 chars, regex `/^[a-zA-Z0-9_-]+$/`, unique |

**Response (200):** Same enriched shape as `POST /api/auth/token` (token + user + stats + level + rank + team). Stats will be zeroed for new users.
```json
{
  "token": "1|abcdef...",
  "user": { "id": 2, "username": "newuser", "email": "new@example.com", ... },
  "stats": { "uploads": 0, "tags": 0, "xp": 0, "littercoin": 0 },
  "level": { "level": 1, "title": "Noob", "progress_percent": 0, ... },
  "rank": { "global_position": 501, "global_total": 500, "percentile": 0 },
  "team": null
}
```

**reCAPTCHA** (both routes): when `config('auth.signup.captcha')` is true, the request must carry `g-recaptcha-response`, a reCAPTCHA v2 checkbox token. It is on by default when `APP_ENV=production` and off elsewhere; `SIGNUP_CAPTCHA=true|false` overrides. The check runs after the field rules. A refused request creates nothing and sends no email.

| Case | Response |
|---|---|
| Token missing, malformed, expired, reused or from a hostname not in `SIGNUP_CAPTCHA_HOSTNAMES` (default: the `APP_URL` host) | 422, error key `g-recaptcha-response` |
| Google unreachable or replying with an error, or the secret / hostname list is not configured | 503, error key `general`, message "We could not verify you right now. Please try again in a moment." |

```json
{
  "message": "Create your account at https://openlittermap.com/signup, then sign in to the app.",
  "errors": { "g-recaptcha-response": ["Create your account at https://openlittermap.com/signup, then sign in to the app."] }
}
```

The mobile app shows `message`; the web form reads `errors`. The key pair is `MIX_GOOGLE_RECAPTCHA_KEY` / `MIX_GOOGLE_RECAPTCHA_SECRET`; the signup page gets the site key through `window.signupCaptcha = { enabled, siteKey }`. `App\Services\RecaptchaVerifier` does the check and sends Google no IP address. Invalid tokens log `signup.blocked` and provider faults log `recaptcha.unavailable`; neither carries an IP, email or user agent.

Side effects: welcome email (`WelcomeToOpenLitterMap`) sent, `Registered` and `UserSignedUp` events fired. `name` is always set to NULL regardless of input. Auto-generated usernames use pattern `{adjective}-{noun}-{number}` (e.g. `violently-enthusiastic-bin-overlord-5432`). Token created with name `mobile`.

---

### POST /api/validate-token — Check Token Validity

**Auth:** Required (Sanctum)

**Response (200):**
```json
{ "message": "valid" }
```

Returns 401 if token is invalid/expired.

---

### POST /api/password/email — Request Password Reset

**Auth:** None
**Rate limit:** 3 per minute

**Request:**
```json
{ "login": "email_or_username" }
```

**Response (200):** Always returns same message (prevents user enumeration):
```json
{ "message": "If an account with these details exists, we will send a password reset link." }
```

---

### POST /api/password/validate-token — Validate Reset Token

**Auth:** None

**Request:**
```json
{ "token": "reset_token", "email": "user@example.com" }
```

**Response:** `{ "valid": true }` (200) or `{ "valid": false }` (422).
Token is not consumed (safe to call multiple times). Tokens expire after 60 minutes.

---

### POST /api/password/reset — Complete Password Reset

**Auth:** None

**Request:**
```json
{
  "token": "reset_token",
  "email": "user@example.com",
  "password": "new_password",
  "password_confirmation": "new_password"
}
```

`password`: min 5 chars, confirmed.

**Response (200):**
```json
{
  "message": "Your password has been reset!",
  "user": { /* full user object */ }
}
```

User is auto-logged in after successful reset. Token is consumed (single-use).

---

### POST /api/settings/delete-account — Delete Account (GDPR)

**Auth:** Required (Sanctum)

**Request:**
```json
{ "password": "current_password" }
```

**Response (200):** `{ "success": true }`
**Error:** `{ "success": false, "msg": "password does not match" }`

Photos preserved as anonymous contributions (user_id set to NULL via DB CASCADE).
Cleans up: teams, metrics, Redis leaderboards, OAuth tokens, subscriptions, roles.

---

## Photo Upload

### POST /api/v3/upload — Web Photo Upload

**Auth:** Required (Sanctum)
**Content-Type:** multipart/form-data

**Request:**

| Field | Type | Rules |
|-------|------|-------|
| `photo` | file | required, jpg/png/jpeg/heif/heic/webp, max 20MB, min 1x1 (HEIC/HEIF detected by magic bytes skip the `image`/`dimensions` checks — they're server-converted to JPEG via `heif-convert`) |
| `lat` | numeric | optional, -90 to 90 (mobile: explicit latitude) |
| `lon` | numeric | optional, -180 to 180 (mobile: explicit longitude) |
| `date` | string/int | optional, ISO 8601 string or Unix timestamp **in seconds** (NOT milliseconds) |
| `picked_up` | boolean | optional, `true`=litter collected, `false`=left behind. Overrides user's default. Accepts `0`/`1` or `true`/`false`. |
| `model` | string | optional, device model (max 255 chars) |

**Two modes:**
- **Web (default):** Only `photo` required. GPS + datetime extracted from EXIF.
- **Mobile:** Send `lat` + `lon` + `date` alongside `photo`. All three must be present to use explicit mode. EXIF validation is skipped; coordinates come from the request fields. Platform is set to `'mobile'`.

Rejects `(0, 0)` coordinates when using explicit mode.

**Idempotent upload (duplicate handling).** Duplicate detection (`user_id + datetime`)
runs in the controller, not validation. A duplicate is **not** an error — the
endpoint returns the **existing** `photo_id` so a lost-response retry can recover
without an app update. The lookup is side-effect-free: no second `Photo` row, no S3
write, no XP/metrics. (Participant uploads skip dedup — students share the
facilitator's `user_id`.)

**Response (200) — new photo:**
```json
{ "success": true, "photo_id": 12345, "lat": 53.1, "lon": -7.2,
  "city": "...", "state": "...", "country": "...", "display_name": "...",
  "xp_awarded": 5, "user_xp_total": 1234 }
```

**Response (200) — duplicate (already uploaded):**
```json
{ "success": true, "photo_id": 12345, "already_uploaded": true, "tagged": false, "xp_awarded": 0 }
```
- `already_uploaded`: always `true` on this branch.
- `tagged`: `true` when the existing photo already has a `summary` (i.e. is tagged).
  Clients should **skip tagging** when `tagged` is true; otherwise tag via
  `PUT /api/v3/tags` (idempotent).
- `xp_awarded`: always `0` (the original upload already awarded it) — lets clients
  that tally session XP avoid double-counting on a re-upload.

**Validation error response (422):**

`UploadPhotoRequest::failedValidation()` returns a structured error envelope (not Laravel's default `{ errors }` format):

```json
{
  "success": false,
  "error": "no_gps",
  "message": "Sorry, no GPS on this one.",
  "errors": { "photo": ["Sorry, no GPS on this one."] }
}
```

| `error` code | Condition |
|---|---|
| `no_exif` | EXIF data missing or unreadable |
| `no_datetime` | DateTime missing from EXIF |
| `no_gps` | GPS data missing from EXIF (web mode) |
| `invalid_coordinates` | `(0, 0)` coordinates (mobile mode) |
| `validation_error` | Other validation failures (file type, size, etc.) |
| `geocoding_failed` | Reverse geocoding failed for the coordinates (controller-emitted) |
| `heic_conversion_failed` | Server could not decode/convert the HEIC to JPEG via `heif-convert` (controller-emitted; unconvertible variant or multi-image HEIC — the source is preserved in `heic_failed/`; see Upload.md). **INTERIM:** target behaviour is accept-on-failure, not a 422 |

**Temporary geocoding failure (503)** — If the provider is unavailable or rate-limits the request, the upload returns `success: false`, `error: "geocoding_failed"` and a user-facing `message`. Wait for the number of seconds in the `Retry-After` header before retrying. No photo or images are saved. An unresolvable location still returns 422.

**Note:** `geocoding_failed` and `heic_conversion_failed` are emitted by `UploadPhotoController` during processing (same envelope shape), not by `UploadPhotoRequest::failedValidation()`.

**Note:** `PhotoTagsRequest` (POST) and `ReplacePhotoTagsRequest` (PUT) for `/api/v3/tags` use Laravel's default validation response format (`{ message, errors }`), not the structured envelope above.

Side effects: S3 upload (full + bbox thumbnail), reverse geocoding via `ResolveLocationAction`, `ImageUploaded` broadcast event. No metrics/XP processing (happens at tagging time).

---

## Tags

### GET /api/tags — Get Available Tags (Nested by Category)

**Auth:** None (public)

**Query params (all optional):**

| Param | Type | Description |
|-------|------|-------------|
| `category` | string | Filter by category key (e.g. `smoking`) |
| `object` | string | Filter by object key (partial match) |
| `materials` | string | Comma-separated material keys |
| `search` | string | Prefix search across all keys |

**Response (200):**
```json
{
  "tags": {
    "smoking": {
      "id": 1,
      "key": "smoking",
      "litter_objects": [
        {
          "id": 5,
          "key": "cigarette_butt",
          "materials": [
            { "id": 10, "key": "paper" }
          ]
        }
      ]
    }
  }
}
```

---

### GET /api/tags/all — Get All Tags (Flat Arrays)

**Auth:** None (public)

This is the primary endpoint for building a tag search UI. Returns 7 flat collections that the client must join locally to build a searchable index.

**Response (200):**
```json
{
  "categories": [
    { "id": 1, "key": "smoking" },
    { "id": 2, "key": "alcohol" },
    { "id": 3, "key": "soft_drinks" }
  ],
  "objects": [
    { "id": 5, "key": "cigarette_butt", "categories": [{ "id": 1, "key": "smoking" }] },
    { "id": 12, "key": "bottle", "categories": [{ "id": 2, "key": "alcohol" }, { "id": 3, "key": "soft_drinks" }] }
  ],
  "materials": [
    { "id": 10, "key": "plastic" },
    { "id": 11, "key": "glass" }
  ],
  "brands": [
    { "id": 1, "key": "coca_cola" },
    { "id": 2, "key": "marlboro" }
  ],
  "types": [
    { "id": 1, "key": "wine" },
    { "id": 2, "key": "beer" },
    { "id": 3, "key": "spirits" }
  ],
  "category_objects": [
    { "id": 42, "category_id": 2, "litter_object_id": 12 },
    { "id": 87, "category_id": 3, "litter_object_id": 12 }
  ],
  "category_object_types": [
    { "category_litter_object_id": 42, "litter_object_type_id": 1 },
    { "category_litter_object_id": 42, "litter_object_type_id": 2 },
    { "category_litter_object_id": 42, "litter_object_type_id": 3 }
  ]
}
```

**How to build a search index from this data:**

The 7 collections relate as follows:

```
categories ←──────── category_objects ────────→ objects
                         (CLO)                    ↑
                          ↑                       │
              category_object_types          objects.categories[]
                          ↓                  (same relationship,
                        types                 eager-loaded)
```

**Step 1: Build object entries.** Each object can belong to multiple categories. Create one searchable entry per (object, category) pair, pre-resolving the `cloId` from `category_objects`:

```
bottle (alcohol)     → cloId: 42   (from category_objects where category_id=2, litter_object_id=12)
bottle (soft_drinks) → cloId: 87   (from category_objects where category_id=3, litter_object_id=12)
cigarette_butt (smoking) → cloId: 15
```

**Step 2: Build type entries.** Types add specificity to objects. Join `category_object_types` → `types` → `category_objects` → `objects`:

```
wine   → cloId: 42, typeId: 1   (wine bottle under alcohol)
beer   → cloId: 42, typeId: 2   (beer bottle under alcohol)
spirits → cloId: 42, typeId: 3  (spirits bottle under alcohol)
```

When a user selects "wine", you submit `category_litter_object_id: 42, litter_object_type_id: 1`. This is how "bottle" becomes "wine bottle".

**Step 3: Brands and materials** are standalone — no joining needed.

**Important:** `category_object_types` has no `id` column — use composite key `(category_litter_object_id, litter_object_type_id)` for dedup.

---

### POST /api/v3/tags — Add Tags to Photo

Both v3 tag writes accept an optional top-level `revision` (64 characters) from the uploads list. A stale revision checked under the photo lock returns 409 on a write. A repeated POST for an already tagged photo returns the previous result without writing. Delayed XP processing alone leaves the owner revision unchanged. Fetch the latest version and let the user compare changes before resubmitting. Ownership, existing POST verification restrictions and school approval can still produce 403. Mobile clients may continue sending requests without a revision.

**Auth:** Required (Sanctum)

**Request:**
```json
{
  "photo_id": 12345,
  "tags": [
    {
      "category_litter_object_id": 42,
      "litter_object_type_id": 1,
      "quantity": 2,
      "picked_up": true,
      "materials": [10, 11],
      "brands": [{ "id": 1, "quantity": 1 }],
      "custom_tags": ["found on bench"]
    }
  ]
}
```

| Field | Type | Rules | Notes |
|-------|------|-------|-------|
| `photo_id` | int | required | Must exist (not soft-deleted), owned by user |
| `tags` | array | required, min 1 | |
| `tags.*.category_litter_object_id` | int | required | FK to `category_litter_object` — resolved from `category_objects` in `/api/tags/all` |
| `tags.*.litter_object_type_id` | int/null | optional | FK to `litter_object_types` — this is what makes "bottle" → "wine bottle" |
| `tags.*.quantity` | int | required, min 1 | |
| `tags.*.picked_up` | bool/null | optional | |
| `tags.*.materials` | int[]\|object[] | optional | Plain IDs `[50, 51]` or objects `[{"id": 50}]`. Quantity inherits from parent tag. |
| `tags.*.brands` | int[]\|object[] | optional | Plain IDs `[10]` (qty=1) or objects `[{"id": 10, "quantity": 3}]` for per-brand quantity. |
| `tags.*.custom_tags` | string[] | optional | Free text. Sanitized server-side (`strip_tags` + `trim`), accepts any characters incl. `& . ' /`, capped to 255 chars (`custom_tags_new.key`). Empty-after-sanitize entries are silently skipped — never rejected. |

**Standalone tag types** (no `category_litter_object_id`):

The standalone `{ custom: true, key }` form (below) sanitizes `key` the same way — punctuation is accepted, never a 422/500 (a single bad custom tag must not abort the POST or roll back valid tags).

```json
{
  "tags": [
    { "brand_only": true, "brand": { "id": 1, "key": "coca_cola" }, "quantity": 1, "picked_up": true },
    { "material_only": true, "material": { "id": 10, "key": "plastic" }, "quantity": 1, "picked_up": true },
    { "custom": true, "key": "broken_glass", "quantity": 1, "picked_up": true }
  ]
}
```

**Gates:**
- 403 if user doesn't own photo
- 403 for teacher-approved photos. For `verified >= 1`, a POST is forbidden unless it supplies a revision and the photo already has a summary. That exception only returns the existing result.

**Idempotent guard (already tagged).** POST **appends** tags, so a retried POST
(lost response) would double-count. If the target photo already has a `summary`
(i.e. is tagged), the endpoint returns an idempotent no-op instead of re-adding:
```json
{ "success": true, "already_tagged": true, "photoTags": [ /* existing tags */ ] }
```
The server checks for a saved summary before comparing revisions so a lost response can be retried safely. Compare the returned state with the intended edits. Use `PUT /api/v3/tags` to replace observations.

**Response (200) — tags added:**
```json
{
  "success": true,
  "photoTags": [{ "id": 1, "photo_id": 12345, "category_litter_object_id": 42, "litter_object_type_id": 1, ... }]
}
```

The server resolves the category from `category_litter_object_id`, builds the summary and calculates tag XP. Community photos trigger metrics processing via `TagsVerifiedByAdmin` regardless of trust. School photos wait for teacher approval.

---

### Retired object submissions

- Old object IDs/keys and old `category_litter_object_id` values resolve to the current replacement before saving. A retired object need not have a CLO when submitted in object format.
- The object's recorded replacement type overrides a stale submitted type. Across a chain, the latest non-null recorded type wins. Without a recorded type, the supplied type must be valid at the final destination.
- An explicit object-format `category_id` or `category` is preserved or rejected; the API no longer silently substitutes another category. PUT now validates and retains `category_id`, as POST already does.
- For retired objects without a category, first filter destination CLOs by the effective type when present. Prefer an existing `other` CLO among those choices; otherwise require a single category. Example: `energy_can → can --type=energy` can identify `softdrinks/can` when only that category permits energy. Ambiguous choices return 422.
- Unknown objects/categories, unresolved combinations, broken replacement chains and incompatible destination types return 422. Rejected PUTs leave the existing photo, observations and extras intact. The usual response is `{ "message": "...", "errors": { "tags": ["..."] } }`; older unresolved-combination errors may contain structured details in `errors.tags`.
- Quick-tag sync resolves old CLOs and validates the final type before replacing presets. Invalid syncs preserve the old presets. GET catalogue/search/top-tags excludes retired objects.

For **active** objects submitted by key or ID, POST and PUT preserve `litter_object_type_id`. An explicit category must support the object and its supplied type. Without a category, filter the existing links by the supplied type first. Prefer `other` among compatible links, then accept a single remaining link. Incompatible or ambiguous choices return 422. No link is created.

For example, a bottle with the water type resolves to `softdrinks/bottle`. An untyped bottle defaults to `other/bottle` when that link exists. A bottle with type `unknown` requires a category because both Alcohol and Softdrinks support it. Editors should send the recorded category or CLO to preserve it. A rejected PUT leaves the original observations and summary intact.

### PUT /api/v3/tags — Replace All Tags on Photo

**Auth:** Required (Sanctum)

Same request format as POST. Key differences:
- Owners can replace or clear tags while a school photo is pending. Once a teacher approves it, both operations return HTTP 403. School reviewers can still edit through the team photo endpoint.
- Replaces tags and extras, rebuilds the summary and XP, and updates verification and metrics in one transaction. First tagging of a community photo advances Littercoin progress via either POST or PUT. Replacing existing observations, including a repair of a missing summary, leaves progress unchanged.
- **Accepts empty `tags: []`** to clear all tags from a photo. Validation uses `present|array` (not `required|array|min:1`). The photo returns to an untagged state (null summary, 0 tag XP, verified=0). For previously processed photos the same transaction removes tag credit and preserves the upload bonus. Pending school photos receive no XP.
- **Marks `onboarding_completed_at`** on first tag submission (parity with POST) when `tags` is non-empty — so clients can tag exclusively via PUT (idempotent). On a first-time, never-tagged photo, PUT produces the same `verified`/XP/metrics outcome as POST for trusted, school, and ordinary users.

For loose/extra-tag-only tags, `category`, `object`, and `category_litter_object_id` fields in the `new_tags` response may be null.

---

## User Profile

### GET /api/user/profile/index — Authenticated Profile

**Auth:** Required (Sanctum)

**Response (200):**
```json
{
  "user": {
    "id": 1,
    "name": "John",
    "username": "johndoe",
    "email": "john@example.com",
    "avatar": "https://...",
    "created_at": "2020-01-15T10:30:00Z",
    "member_since": "January 2020",
    "global_flag": "us",
    "public_profile": true,
    "show_name": true,
    "show_username": true,
    "show_name_maps": true,
    "show_username_maps": true,
    "previous_tags": true,
    "emailsub": true
  },
  "stats": {
    "uploads": 100,
    "tags": 450,
    "xp": 5000,
    "streak": 7,
    "littercoin": 250,
    "photo_percent": 0.5,
    "tag_percent": 0.8
  },
  "level": {
    "level": 3,
    "title": "Litter Wizard",
    "xp": 5000,
    "xp_into_level": 0,
    "xp_for_next": 5000,
    "xp_remaining": 0,
    "progress_percent": 100
  },
  "rank": {
    "global_position": 42,
    "global_total": 500,
    "percentile": 91.6
  },
  "locations": { "countries": 5, "states": 12, "cities": 45 },
  "team": { "id": 5, "name": "Team A" }
}
```

Stats from `ResolvesUserProfile` trait — metrics table + Redis with MySQL fallback. SPA response adds `streak`, `photo_percent`, `tag_percent`, and `locations` on top of the lean core profile. `achievements` and `global_stats` removed (unused by frontend). `team` is null if no active team.

---

### GET /api/user/profile/refresh — Lightweight User Refresh

**Auth:** Required (Sanctum)

**Response (200):**
```json
{
  "user": {
    "id": 1,
    "name": "John",
    "username": "johndoe",
    "email": "john@example.com",
    "avatar": "https://...",
    "global_flag": "us",
    "picked_up": true,
    "previous_tags": true,
    "public_photos": true
  },
  "stats": { "xp": 5000 },
  "level": {
    "level": 3,
    "title": "Litter Wizard",
    "xp": 5000,
    "xp_into_level": 0,
    "xp_for_next": 5000,
    "xp_remaining": 0,
    "progress_percent": 100
  }
}
```

Lightweight endpoint for `REFRESH_USER()` — called on app load and after uploads/tagging. Returns only user fields, XP, and level. No streak calculation, no Redis stats, no rank/achievements/locations/global stats.

---

### GET /api/user/profile/{id} — Public Profile

**Auth:** None (public)

**Path Parameters:**

| Parameter | Type | Description   |
|-----------|------|---------------|
| `id`      | int  | The user's ID |

**Response (public profile):**

```json
{
  "public": true,
  "user": {
    "id": 42,
    "name": "Sean",
    "username": "seanlynch",
    "avatar": null,
    "global_flag": "ie",
    "member_since": "January 2020"
  },
  "stats": {
    "uploads": 500,
    "litter": 2000,
    "xp": 15000
  },
  "level": {
    "level": 7,
    "title": "Trashmonster",
    "xp": 15000,
    "xp_into_level": 0,
    "xp_for_next": 35000,
    "xp_remaining": 35000,
    "progress_percent": 0
  },
  "rank": {
    "global_position": 5,
    "global_total": 1457,
    "percentile": 99.7
  },
  "achievements": {
    "unlocked": 12,
    "total": 50
  },
  "locations": {
    "countries": 3,
    "states": 8,
    "cities": 15
  }
}
```

**Response (private profile):**

```json
{
  "public": false
}
```

**Notes:**
- `name` and `username` respect the user's privacy settings (`show_name`, `show_username`). They return `null` when hidden.
- Returns `404` if the user ID does not exist.

---

### GET /api/user/profile/map — User's Photo GeoJSON

**Auth:** Required (Sanctum)

**Query params (optional):**

| Param | Type | Description |
|-------|------|-------------|
| `period` | string | `created_at`, `datetime`, `updated_at` |
| `start` | string | YYYY-MM-DD |
| `end` | string | YYYY-MM-DD |

**Response:** GeoJSON FeatureCollection. Only includes `verified >= 2` (ADMIN_APPROVED). Coordinates as `[lat, lon]`. Respects `show_name_maps` and `show_username_maps` privacy settings.

---

### POST /api/user/profile/download — Request Data Export

**Auth:** Required (Sanctum)

**Query params (optional):**

| Param | Type | Description |
|-------|------|-------------|
| `dateField` | string | `created_at`, `datetime`, `updated_at` |
| `fromDate` | string | YYYY-MM-DD (default: 2017) |
| `toDate` | string | YYYY-MM-DD (default: now) |

**Response:** `{ "success": true }`

Queues CSV export, emails S3 download link when ready.

---

## User Photos

### GET /api/v3/user/photos — User's Photos (Paginated + Filterable)

**Auth:** Required (Sanctum)

Web and mobile share this v3 endpoint. Existing callers can omit the new parameters and ignore additional response fields.

**Optional query parameters**

| Param | Type | Description |
|-------|------|-------------|
| `view` | string | `all` (default), `untagged`, `tagged`, `verified` or `pending`. Invalid views return 422. |
| `page` | integer | One-based page, default 1 |
| `include_stats` | boolean | Set to `1` to include filtered `stats` with the same fields as the standalone stats endpoint. Defaults to off. |
| `anchor` | integer | Select the page containing this photo within the filtered results. Fall back to the requested page if absent. |
| `verified` | integer | Exact verification level. The Verified view includes later approval stages. |
| `tagged` | bool | `true` = has summary (tagged), `false` = no summary (untagged). Uses `whereNull('summary')` |
| `picked_up` | bool | `true` = picked up only, `false` = not picked up only |
| `id` | int | Filter by photo ID |
| `id_operator` | string | Comparison operator: `=`, `>`, or `<` (default `=`) |
| `tag` | string | Filter by litter object key (LIKE search) |
| `custom_tag` | string | Filter by custom tag key (LIKE search) |
| `date_from` | string | Inclusive capture date (ISO) |
| `date_to` | string | Inclusive capture date (ISO). A date without a time includes that full day. |
| `per_page` | integer | Results per page (default 8, max 100) |

Filters combine with AND. The server orders the owner’s uploads by `created_at DESC, id DESC` and excludes deleted photos and placeholders. An anchor locates a page without restricting the result to one ID. Clients opening a specific photo must check for that ID on the returned page.

**Response (200):**
```json
{
  "photos": [{
    "id": 123,
    "filename": "https://...",
    "datetime": "2020-01-15T10:30:00Z",
    "lat": 40.7128,
    "lon": -74.0060,
    "model": "iPhone 12",
    "picked_up": false,
    "verified": 2,
    "status": "verified",
    "approved_at": "2026-12-21T11:00:00.000000Z",
    "team_approved_at": null,
    "school_team": false,
    "is_public": true,
    "review_on_edit": true,
    "revision": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
    "team": { "id": 5, "name": "Team A" },
    "new_tags": [{
      "id": 1,
      "category_litter_object_id": 42,
      "quantity": 3,
      "picked_up": true,
      "category": { "id": 1, "key": "smoking" },
      "object": { "id": 2, "key": "cigarette" },
      "extra_tags": [
        { "type": "brand", "quantity": 3, "tag": { "id": 10, "key": "marlboro" } },
        { "type": "material", "quantity": 3, "tag": { "id": 50, "key": "paper" } }
      ]
    }],
    "summary": ["cigarette"],
    "xp": 12,
    "total_tags": 1
  }],
  "totalUploads": 40,
  "leftToTag": 12,
  "pagination": {
    "current_page": 1,
    "last_page": 5,
    "per_page": 8,
    "total": 40
  },
  "user": { "id": 1, "name": "...", "email": "..." }
}
```

Tags are under the `new_tags` key (v5 format with nested category/object/extra_tags). For loose/extra-tag-only tags, `category`, `object`, and `category_litter_object_id` may be null. `filename` is a full URL, usable directly as image source.

Each `new_tags[].picked_up` records that observation’s own status. Preserve `true` (collected), `false` (left behind) and `null` (unknown) when editing. The photo-level `picked_up` reflects the first summary row and is null for an untagged photo. The API omits the deprecated `remaining` field.

The list’s `totalUploads` counts all eligible uploads across the owner’s account. `leftToTag` counts those with a null summary. Both ignore every filter. `pagination.total` counts the current selection. All counts are live.

| `status` | Meaning |
|---|---|
| `untagged` | No saved summary |
| `pending` | Eligible for community review |
| `teacher_pending` | Tagged school upload awaiting teacher approval |
| `unverified` | Tagged outside the review queue, including private community photos |
| `verified` | Community approval, including automatic approval for trusted contributors |
| `teacher_approved` | Teacher approval recorded. Owner tagging is read-only. |

The pending and verified views each include the corresponding school status. Visibility is separate. Use `team_approved_at` for teacher approval and `approved_at` for the current community approval. Older approvals may have no date. `review_on_edit` warns that saving edits removes the current verification. Send the opaque `revision` back on edits to detect intervening changes.

---

### PATCH /api/v3/photos/{id}/visibility — Toggle Per-Photo Visibility

**Auth:** `auth:sanctum` (photo owner only)

**Request:**
```json
{ "is_public": true }
```

**Response (200):**
```json
{ "success": true, "is_public": true }
```

**Errors:**
- `403` — Not the photo owner, or the photo belongs to a school team (school visibility is controlled by teacher approval, not per-photo toggle)
- `404` — Photo not found

Toggling `is_public` on a verified (`>= ADMIN_APPROVED`) photo marks its cluster tile dirty so map counts stay accurate. Metrics (XP, leaderboard) are unaffected — private-by-choice photos receive full metrics.

---

### GET /api/v3/user/photos/stats — Upload Statistics

All four statistics reflect the current filters, including `view`. The server calculates these values directly from the matching photos. Use the list’s `leftToTag` for the account-wide backlog.

**Auth:** Required (Sanctum)

**Response (200):**
```json
{
  "totalPhotos": 100,
  "totalTags": 450,
  "leftToTag": 10,
  "taggedPercentage": 90
}
```

---

### GET /api/v3/user/top-tags — User's Top Tagged Items

**Auth:** Required (Sanctum)

Returns the authenticated user's most-tagged items grouped by CLO + type, ordered by total quantity. Used by mobile to populate Quick Tags with personal presets via "Use my top tags."

**Query parameters:**
- `limit` — integer, 1-30, default 20

**Response (200):**
```json
{
  "success": true,
  "tags": [
    {
      "clo_id": 141,
      "category_key": "smoking",
      "object_key": "butts",
      "type_id": null,
      "type_key": null,
      "brand_id": null,
      "brand_key": null,
      "total": 9819
    },
    {
      "clo_id": 5,
      "category_key": "alcohol",
      "object_key": "can",
      "type_id": 1,
      "type_key": "beer",
      "brand_id": null,
      "brand_key": null,
      "total": 773
    },
    {
      "clo_id": 149,
      "category_key": "softdrinks",
      "object_key": "can",
      "type_id": 23,
      "type_key": "energy",
      "brand_id": 42,
      "brand_key": "redbull",
      "total": 656
    }
  ]
}
```

**Minimum threshold:** Items with total quantity < 3 are excluded (noise filter). The response may contain fewer items than `limit`.

**Brand logic:** `brand_id`/`brand_key` are populated only when a single brand accounts for >50% of that CLO+type group's total quantity. Otherwise null.

**Empty state:** User with no tags returns `{"success": true, "tags": []}`.

**Controller:** `App\Http\Controllers\API\QuickTagsController@topTags`
**Test:** `tests/Feature/QuickTags/TopTagsTest.php`

---

### POST /api/user/profile/photos/delete — Bulk Delete Photos

**Auth:** Required (Sanctum)

**Request:**
```json
{
  "selectAll": false,
  "inclIds": [123, 124, 125],
  "exclIds": [],
  "filters": { "id": "", "dateRange": { "start": null, "end": null } }
}
```

Each selected photo is checked again under lock against the owner and filters. Each deletion permanently removes the row and reverses processed credit in its own transaction. A database failure rolls back that photo and stops the request. Earlier commits stand. File removal runs after each commit and failed cleanup is queued for retry.

---

### POST /api/profile/photos/delete — Delete Single Photo

**Auth:** Required (Sanctum)

**Request:**
```json
{ "photoid": 123 }
```

**Important:** The parameter is `photoid` (all lowercase, no underscore or camelCase).

**Response (200):** `{ "message": "Photo deleted successfully!" }`
Optionally include the list’s `revision` to reject a stale deletion with 409. Missing or malformed IDs return 422, missing photos return 404 and ownership failures return 403.

Deletion reverses processed metrics and permanently deletes the photo and associated tags. Redis and image cleanup run after commit. If storage fails, a queued job retries file removal independently.

---

### GET /api/user/profile/photos/index — Unverified Photos (Legacy)

**Auth:** Required (Sanctum)

Paginated list of user's unverified photos (`verified = 0`), 300 per page, ordered by `created_at` DESC.

**Response (200):**
```json
{
  "paginate": { /* Laravel paginator */ },
  "count": 50
}
```

---

### GET /api/user/profile/photos/filter — Filter User's Photos (Legacy)

**Auth:** Required (Sanctum)

**Query params:** `filters` (JSON string), `selectAll` (bool), `inclIds` (array), `exclIds` (array)

**Response (200):**
```json
{
  "count": 50,
  "paginate": { /* Laravel paginator */ }
}
```

---

### GET /api/user/profile/photos/previous-custom-tags — Previous Custom Tags

**Auth:** Required (Sanctum)

**Response (200):**
```json
["found on bench", "near park entrance"]
```

---

## Settings

### POST /api/settings/details — Update Name/Email/Username

**Auth:** Required (Sanctum)

**Request:**
```json
{ "name": "John", "email": "john@example.com", "username": "johndoe" }
```

| Field | Rules |
|-------|-------|
| `name` | min 3, max 25 |
| `email` | required, email, max 75, unique |
| `username` | required, min 3, max 75, unique |

**Response:** `{ "message": "success", "email_changed": false }`

---

### PATCH /api/settings/details/password — Change Password

**Auth:** Required (Sanctum)

**Request:**
```json
{
  "oldpassword": "current",
  "password": "new_password",
  "password_confirmation": "new_password"
}
```

`password`: min 5, confirmed.

**Response:** `{ "message": "success" }` or `{ "message": "fail" }` (wrong old password)

---

### POST /api/settings/update — Update Setting by Key/Value

**Auth:** Required (Sanctum)

**Request:**
```json
{ "key": "username", "value": "new_value" }
```

**Allowed keys and rules:**

| Key | Rules | Notes |
|-----|-------|-------|
| `name` | string, min 3, max 25 | |
| `username` | string, min 3, max 75 | unique validation |
| `email` | email, max 75 | unique validation |
| `global_flag` | nullable, string, max 10 | ISO country code |
| `picked_up` | boolean | User's default "picked up" preference |
| `previous_tags` | boolean | |
| `emailsub` | boolean | |
| `public_profile` | boolean | |

Legacy mobile: `items_remaining` key remaps to `picked_up` (inverted value).

**Response:** `{ "success": true }` or `{ "success": false, "msg": "..." }`

---

### POST /api/settings/privacy/update — Update All Privacy Flags

**Auth:** Required (Sanctum)

**Request:**
```json
{
  "show_name": true,
  "show_username": false,
  "show_name_maps": true,
  "show_username_maps": false,
  "show_name_createdby": true,
  "show_username_createdby": false,
  "prevent_others_tagging_my_photos": false
}
```

---

### Privacy Toggle Endpoints

All POST, auth required. Each toggles a single boolean and returns the new value.

| Endpoint | Toggles | Response key |
|----------|---------|-------------|
| `/api/settings/privacy/maps/name` | show_name_maps | `show_name_maps` |
| `/api/settings/privacy/maps/username` | show_username_maps | `show_username_maps` |
| `/api/settings/privacy/leaderboard/name` | show_name | `show_name` |
| `/api/settings/privacy/leaderboard/username` | show_username | `show_username` |
| `/api/settings/privacy/createdby/name` | show_name_createdby | `show_name_createdby` |
| `/api/settings/privacy/createdby/username` | show_username_createdby | `show_username_createdby` |
| `/api/settings/privacy/toggle-previous-tags` | previous_tags | `previous_tags` |
| `/api/settings/email/toggle` | emailsub | `sub` |

---

### PATCH /api/settings — Update Social Links

**Auth:** Required (Sanctum)

**Request (all optional, must be valid URLs):**
```json
{
  "social_twitter": "https://twitter.com/user",
  "social_facebook": "https://facebook.com/user",
  "social_instagram": "https://instagram.com/user",
  "social_linkedin": "https://linkedin.com/in/user",
  "social_reddit": "https://reddit.com/u/user",
  "social_personal": "https://example.com"
}
```

**Response:** `{ "message": "success" }`

---

### POST /api/settings/save-flag — Set Country Flag

**Auth:** Required (Sanctum)

**Request:** `{ "country": "us" }`
**Response:** `{ "message": "success" }`

---

### GET /api/settings/flags/countries — Available Flag Countries

**Auth:** None (public)

**Response:** Key-value pairs of `shortcode` -> `country name`.

---

### POST /api/settings/phone/submit — Set Phone Number

**Auth:** Required (Sanctum)

**Request:** `{ "phonenumber": "+1234567890" }`

---

### POST /api/settings/phone/remove — Remove Phone Number

**Auth:** Required (Sanctum)

**Response:** `{ "message": "success" }`

---

## Leaderboard

### GET /api/leaderboard

Returns ranked users by XP. Public endpoint (no auth required). Authenticated users also receive `currentUserRank`; unauthenticated users receive `currentUserRank: null`.

**Query Parameters:**

| Parameter      | Type   | Default    | Description                                                                 |
|----------------|--------|------------|-----------------------------------------------------------------------------|
| `timeFilter`   | string | `all-time` | One of: `all-time`, `today`, `yesterday`, `this-month`, `last-month`, `this-year`, `last-year` |
| `locationType` | string | —          | Filter by location scope: `country`, `state`, `city`. Must be paired with `locationId`. |
| `locationId`   | int    | —          | ID of the location to filter by. Must be paired with `locationType`.        |
| `page`         | int    | `1`        | Page number (100 results per page).                                         |

**Response:**

```json
{
  "success": true,
  "users": [
    {
      "user_id": 42,
      "public_profile": true,
      "name": "Sean",
      "username": "@seanlynch",
      "xp": "1,234",
      "global_flag": "ie",
      "social": { "twitter": "https://twitter.com/..." },
      "team": "CleanCoast",
      "rank": 1
    }
  ],
  "hasNextPage": false,
  "total": 150,
  "activeUsers": 450,
  "totalUsers": 1000,
  "currentUserRank": 42
}
```

**User object fields:**

| Field            | Type        | Description                                                     |
|------------------|-------------|-----------------------------------------------------------------|
| `user_id`        | int         | User ID. Use to link to public profile.                         |
| `public_profile` | bool        | Whether the user's profile is publicly viewable.                |
| `name`           | string      | Display name (empty string if user hides name on leaderboards). |
| `username`       | string      | `@username` (empty string if user hides username).              |
| `xp`             | string      | Formatted XP with commas (e.g. `"1,234"`).                     |
| `global_flag`    | string/null | ISO country code for flag display (e.g. `"ie"`, `"gb"`).       |
| `social`         | object/null | Social links keyed by type (`twitter`, `facebook`, `personal`). |
| `team`           | string      | Active team name (empty string if none or hidden).              |
| `rank`           | int         | Position in the leaderboard (1-indexed).                        |

**Time filters explained:**

| Filter       | Description                        |
|--------------|------------------------------------|
| `all-time`   | Cumulative XP across all time      |
| `today`      | XP earned today (UTC)              |
| `yesterday`  | XP earned yesterday (UTC)          |
| `this-month` | XP earned in the current month     |
| `last-month` | XP earned in the previous month    |
| `this-year`  | XP earned in the current year      |
| `last-year`  | XP earned in the previous year     |

**Error responses:**

- Missing one of `locationType`/`locationId`: `{ "success": false, "msg": "Both locationType and locationId required for location filtering" }`
- Invalid `locationType`: `{ "success": false, "msg": "Invalid locationType" }`
- Invalid `timeFilter`: `{ "success": false, "msg": "Invalid time filter" }`

Filters on `xp > 0`. Users with `public_profile=true` have clickable profiles at `/profile/{user_id}`.

**Superadmin view:** when the viewer is a signed-in superadmin on the web session, each entry also carries `account` (`name`, `username`, `email`, `joined`, `verified`), regardless of the member's privacy settings. No other caller receives this key, and a response that carries it is sent with `Cache-Control: no-store, private`. See `AdminUsersPanel.md`.

---

## Achievements

### GET /api/achievements

**Auth:** Required (Sanctum)

**Response (200):**
```json
{
  "overview": {
    "uploads": {
      "progress": 42,
      "next_threshold": 50,
      "percentage": 84,
      "unlocked": [
        { "id": 1, "threshold": 10, "metadata": { "name": "First Steps", "icon": "rocket" } }
      ],
      "next": { "id": 2, "threshold": 50, "percentage": 84 }
    },
    "streak": { "..." : "..." },
    "total_categories": { "..." : "..." },
    "total_objects": { "..." : "..." }
  },
  "categories": [{
    "id": 1,
    "key": "smoking",
    "name": "Smoking",
    "achievement": { "..." : "..." },
    "objects": [{
      "id": 1,
      "key": "cigarette",
      "name": "Cigarette",
      "achievement": { "..." : "..." }
    }]
  }],
  "summary": { "total": 150, "unlocked": 42, "percentage": 28 }
}
```

Hierarchical: overview > categories > objects. Sorted by progress (highest first).

---

## Global Map

### GET /api/points — Map Points (GeoJSON)

**Auth:** None (public)

**Query params:**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `bbox` | object | required | `{left, bottom, right, top}` bounding box |
| `zoom` | int | required | Zoom level (0-22) |
| `page` | int | 1 | Page number |
| `per_page` | int | 1000 | Results per page (max 500) |
| `categories` | array | — | Category keys to filter |
| `litter_objects` | array | — | Object keys to filter |
| `materials` | array | — | Material keys to filter |
| `brands` | array | — | Brand keys to filter |
| `custom_tags` | array | — | Custom tag keys to filter |
| `from` | string | — | Start date (YYYY-MM-DD) |
| `to` | string | — | End date (YYYY-MM-DD) |
| `year` | int | — | Capture year from 2017 through the current UTC year. A valid year overrides from/to. |
| `username` | string | — | Filter by username |

On `/api/points` and `/api/points/stats`, an empty `year=` behaves like an omitted year. Any date range still applies. Malformed or out-of-range years return HTTP 422. For `/api/clusters`, omit the year for All time.

**Response (200):** GeoJSON FeatureCollection
```json
{
  "type": "FeatureCollection",
  "features": [{
    "type": "Feature",
    "geometry": { "type": "Point", "coordinates": [-74.006, 40.713] },
    "properties": {
      "id": 123,
      "datetime": "2025-02-28T10:30:00Z",
      "verified": 2,
      "picked_up": false,
      "summary": { "..." : "..." },
      "username": "johndoe",
      "name": "John",
      "team": "Team A",
      "social": null
    }
  }],
  "page": 1,
  "last_page": 10,
  "per_page": 1000,
  "total": 9500,
  "total_matching": 9500,
  "has_more_pages": true,
  "meta": {
    "bbox": [-74.006, 40.713, -74.005, 40.714],
    "zoom": 17,
    "page": 1,
    "from": null,
    "to": null,
    "from_item": 1,
    "to_item": 1000,
    "total_matching": 9500,
    "generated_at": "2025-02-28T16:30:00Z"
  }
}
```

Every `is_public = true`, non-deleted photo is returned, verified or not. Masks identity for safeguarded teams. Caches non-username-filtered requests for 2 minutes; the cache key carries the public map cache generation (see `Clustering.md`).

`total_matching` (root and `meta`) is the number of photos matching the box and filters, uncapped. `total` is the figure the paginator uses. At zoom 19 and above, pagination stops at 2,500 photos with at most 250 per page. `meta.from_item` and `meta.to_item` are the positions on the page. `meta.from` and `meta.to` are date filters.

A direct photo link sends `Cache-Control: no-cache` to the points and stats endpoints to refresh both cached responses. The drawer uses `total_matching` for the data point count. Its breakdowns cover verified photos only.

**Unverified photos** (`verified < 2`) return `summary: null` and `picked_up: null`, and have no `social` key. Their `verified`, `datetime`, `username`, `name`, `flag` and `team` follow the usual privacy rules. No image address is returned for any photo here; fetch an image through `GET /api/photos/{id}/signed-url`.

**Tag filters** (`categories`, `litter_objects`, `materials`, `brands`, `custom_tags`) match verified photos only.

`properties.picked_up` is derived from the **first tag** (`summary.tags[0].picked_up`), **not** the deprecated photo-level `photos.remaining` — so it reflects edits to a tag's picked-up status. Untagged photos return `null` (the map popup hides the pill). This is centralized in the `Photo::picked_up` accessor, so every map/profile/uploads/team response that returns `picked_up` behaves the same.

---

### GET /api/points/{id} — Single Photo Point

**Auth:** None (public)

Returns single photo data. Used as fallback when photo isn't in current GeoJSON page.

**Response (200):**
```json
{
  "id": 123,
  "lat": 40.7128,
  "lon": -74.0060,
  "datetime": "2025-02-28T10:30:00Z",
  "verified": 2,
  "username": "johndoe",
  "name": "John",
  "social": null,
  "flag": "ie",
  "team": "Team A",
  "summary": { ... }
}
```

For an unverified photo (`verified < 2`) `summary` and `social` are `null`. Identity fields (`username`, `name`, `social`, `flag`) are `null` when team has safeguarding enabled. Privacy settings (`show_name_maps`, `show_username_maps`) are respected.

---

### GET /api/points/stats — Map Stats for Viewport

**Auth:** None (public)

Use the same viewport and filters as `/api/points`, without pagination. Only verified public photos contribute. The response includes the request metadata in `meta` and the breakdowns in `data`.

- `data.counts` and the category, object, brand, material, custom tag and contributor breakdowns cover up to 1,000 photos. Each entry in `data.brands` contains a brand key and its quantity across those photos. The list includes the top 30 by quantity.
- `data.meta.truncated` indicates whether the limit applied. For nonempty results, `data.meta.total_count` gives the full verified count. The time histogram uses all matching verified photos.
- For the full data point count displayed on the map, use `total_matching` from `/api/points`.

---

### GET /api/map/summary — Public map counts

The `clustering.map_summary` flag controls both the route and the web panel. It defaults to enabled in all environments. Set `MAP_SUMMARY_ENABLED=false` to disable both. The route allows 60 requests per minute.

Pass an integer `zoom` and `bbox[left]`, `bbox[bottom]`, `bbox[right]`, `bbox[top]`. At zoom 2–16 the summary includes all members of public clusters whose centres are in view. The optional `year` parameter selects the matching annual cells and their members. Other filters apply from zoom 17, using the same selection as `/api/points` before pagination or display limits.

```json
{ "photos": 150, "brands": 12, "people": 36, "teams": 4 }
```

The web map requests this summary while the cluster overview is visible as a card. The compact card shows distinct brands. Expanding it adds people and teams. People and teams include pending public uploads. Brands count only verified public photos. The response contains no names or IDs.

At zoom 17 and above, `Cache-Control: no-cache` refreshes the point summary for the requested box. Shared cluster indexes ignore client refresh headers. If a concurrent build takes longer than the six-second wait, the endpoint returns HTTP 503 with `Retry-After: 2`.

---

### GET /api/clusters — Map Clusters (GeoJSON)

**Auth:** None (public)

**Query params:**

| Param | Type | Description |
|-------|------|-------------|
| `zoom` | numeric | Smallest configured level at or above the rounded zoom |
| `year` | integer | Optional capture year from 2017 through the current UTC year. Omit for all years. |
| `bbox` | array/string | `bbox[left]`, `bbox[bottom]`, `bbox[right]`, `bbox[top]` — or comma-separated string `-180,-90,180,90` |
| `lat`, `lon` | numeric | Optional, creates bbox if no bbox provided |

**Response:** GeoJSON FeatureCollection with cluster points containing `properties.point_count`. Cluster counts include every public, non-deleted photo, verified or not.

Supports ETag-based caching (`If-None-Match` header returns 304 if unchanged). Response includes `Cache-Control`, `ETag`, and `X-Cluster-Zoom` headers.

Every five minutes the tile worker updates world levels for All time and each year from zoom 8. Committed regional work and world publication refresh the public cluster and cluster summary caches. Backlogs and failed tiles can delay updates. Open maps receive changes on their next fetch. See [Clustering](Clustering.md) for rollout and recovery.

---

For example, `/api/clusters?zoom=6&year=2021` returns the public 2021 world level. Unsupported or malformed years return HTTP 422. Empty years return an empty feature collection.

### GET /api/clusters/years — Annual timeline

Public. Each entry contains a numeric `year` and `photos` count, ordered from 2017 through the current UTC year. These are worldwide totals from one uncapped public world level. Empty years have zero photos. Opening the timeline requests this list once, independently of the visible map box.

---

### GET /api/photos/{id}/signed-url — Photo Image URL

**Auth:** None (public, rate-limited, origin-restricted)

Returns `{ "url": "<signed S3 URL>", "expires_in": <seconds> }` for a public photo with `verified >= 2`. A public photo that is unverified, or has no file, returns the waiting placeholder `{ "url": "<placeholder>", "expires_in": 0 }`. A private or missing photo returns 404.

---

### GET /api/clusters/zoom-levels — Available Cluster Zoom Levels

**Auth:** None (public)

**Response (200):**
```json
{
  "zoom_levels": [2, 4, 6, 8, 10, 12],
  "global_zooms": [2, 4, 6],
  "tile_zooms": [8, 10, 12]
}
```

---

### GET /api/global/stats-data — Global Statistics

**Auth:** None (public)

World totals from the metrics table (all-time, timescale=0, location_type=Global). User growth from `users.created_at` (exact 24h window). Tag and photo growth from daily metric buckets (timescale=1) — "last 24 hours" uses `bucket_date >= yesterday` (daily-granularity approximation).

**Response (200):**
```json
{
  "total_tags": 150000,
  "total_images": 50000,
  "total_users": 10000,
  "new_users_last_24_hours": 12,
  "new_users_last_7_days": 85,
  "new_users_last_30_days": 320,
  "new_tags_last_24_hours": 156,
  "new_tags_last_7_days": 1230,
  "new_tags_last_30_days": 4870,
  "new_photos_last_24_hours": 45,
  "new_photos_last_7_days": 310,
  "new_photos_last_30_days": 1250,
  "new_users_today": 12,
  "new_tags_today": 156,
  "new_photos_today": 45
}
```

**Legacy compat:** `*_today` keys are aliases for `*_last_24_hours` (same values). New clients should use the `*_last_24_hours` keys.
```

**Controller:** `App\Http\Controllers\API\GlobalStatsController@index`
**Test:** `tests/Feature/Api/GlobalStatsTest.php`

---

### GET /api/levels — Level Thresholds

**Auth:** None (public)

Returns the XP threshold config for all levels. Used by mobile to render level progression UI.

**Response (200):**
```json
{
  "0": { "title": "Noob" },
  "100": { "title": "Litter Picker" },
  "1000": { "title": "Litter Wizard" },
  ...
}
```

**Test:** `tests/Feature/Api/LevelsEndpointTest.php`

---

## Locations

### GET /api/locations/global — Global Stats + Country List

**Auth:** None (public)

---

### GET /api/locations/{type} — List Locations by Type

**Auth:** None (public)
**Types:** `country`, `state`, `city`

**Query params (optional):**

| Param | Type | Description |
|-------|------|-------------|
| `period` | string | `today`, `yesterday`, `this_month`, `last_month`, `this_year` |
| `year` | int | Custom year (2015-current) |
| `month` | int | Custom month 1-12 (requires year) |

**Response (200):**
```json
{
  "stats": {
    "photos": 50000,
    "tags": 150000,
    "xp": 2500000,
    "contributors": 5000,
    "countries": 110,
    "total_users": 10000
  },
  "activity": {
    "today": { "photos": 150, "tags": 500, "xp": 15000 },
    "this_month": { "photos": 3000, "tags": 10000, "xp": 300000 }
  },
  "locations": [{
    "id": 1,
    "name": "United States",
    "shortcode": "US",
    "total_images": 20000,
    "total_tags": 60000,
    "xp": 1000000,
    "total_members": 2000,
    "pct_tags": 40.0,
    "pct_photos": 40.0,
    "avg_tags_per_person": 30.0,
    "avg_photos_per_person": 10.0,
    "created_at": "2015-01-01 00:00:00",
    "updated_at": "2025-02-28 10:30:00",
    "created_by": "John Doe",
    "last_updated_at": "2025-02-28 10:30:00",
    "last_updated_by": "Jane Smith"
  }],
  "location_type": "country",
  "breadcrumbs": [{ "name": "World", "type": "global", "id": null }]
}
```

Response keys are `locations` and `location_type` (not `children`/`children_type`).

---

### GET /api/locations/{type}/{id} — Location Detail + Children

Same query params as index. Returns `location`, `stats`, `meta`, `activity`, `locations` (children), `location_type`, `breadcrumbs`.

---

### GET /api/locations/{type}/{id}/categories — Location Category Breakdown

### GET /api/locations/{type}/{id}/timeseries — Location Time Series

### GET /api/locations/{type}/{id}/leaderboard — Location Leaderboard

### Location Tag Endpoints (all under `/api/locations/{type}/{id}/tags/`)

All five GET routes accept `country`, `state` or `city` and a positive integer ID. Invalid types and malformed IDs return 404. Only verified public photos contribute. Object rankings exclude retired objects. Each location caches its results for ten minutes. Withdrawing a photo refreshes the affected country, state and city after commit.

| Endpoint | Parameters and response |
|----------|-------------------------|
| `/top` | `dimension` accepts `objects` (default), `categories`, `brands`, `materials` or `custom` (approved only). `limit` is 1–100, default 20. Returns `items` with `id`, `name`, `count` and `percentage`, plus `total` (objects), `dimension_total` and `other` (remaining count and percentage). |
| `/summary` | Returns `total_tags` and up to ten entries each in `top_objects`, `top_brands` and `top_materials`. |
| `/by-category` | `top_per_category` is 1–20, default 5. Returns a map keyed by the category recorded on each observation, or `{}` when empty. |
| `/cleanup` | Returns `total_tags`, `total_picked_up` and `cleanup_rate` as a percentage. Counts object quantities with `picked_up=true` on each tag. |
| `/trending` | `dimension` accepts `objects` (default), `brands` or `materials`. `limit` is 1–50, default 10. Returns positive increases in quantity from the previous UTC calendar month to the current month so far, by upload date. |

In these breakdowns, `total_tags` is the summed object quantity. Rankings use quantity, with ties ordered by ID. Brands use the brand quantity. Materials and custom tags use the parent tag quantity. For example, `/by-category` may return `{"food":[{"id":42,"name":"wrapper","count":7}]}`. Trending ranks by largest increase first, as in `{"items":[{"id":42,"name":"wrapper","count":7,"previous_count":4,"change":3}]}`.

---

### Legacy: GET /api/v1/locations/{type}/{id}

Same as above, constrained to `country|state|city` types and numeric IDs.

---

## Teams

### GET /api/teams/types — Team Types (Public, no auth)

**Response:** `{ "success": true, "types": [{ "id": 1, "team": "School" }, ...] }`

Returns team types ordered by `id` descending.

---

### POST /api/teams/create — Create Team

**Auth:** Required (Sanctum)

Creates a new team. The user must have `remaining_teams > 0`. School teams require the `school_manager` role.

**Request (community team):**
```json
{
  "name": "Cork Litter Pickers",
  "identifier": "CorkLP2026",
  "teamType": 1
}
```

**Request (school team — requires `school_manager` role):**
```json
{
  "name": "St Mary's 5th Class",
  "identifier": "StMarys2026",
  "teamType": 2,
  "contact_email": "teacher@school.ie",
  "county": "Cork",
  "academic_year": "2025/2026",
  "class_group": "5th Class",
  "participant_sessions_enabled": true,
  "max_participants": 30,
  "logo": "(file upload, image, max 2MB)"
}
```

| Field | Type | Required | Notes |
|-------|------|----------|-------|
| `name` | string | Yes | 3-100 chars, unique |
| `identifier` | string | Yes | 3-100 chars, unique (join code) |
| `teamType` | int | Yes | Must match `team_types.id` (get from `GET /api/teams/types`) |
| `contact_email` | email | School only | Required for school teams |
| `county` | string | School only | Required for school teams |
| `academic_year` | string | School only | Optional, max 20 chars |
| `class_group` | string | School only | Optional, max 100 chars |
| `participant_sessions_enabled` | boolean | School only | Optional, default false |
| `max_participants` | int | School only | Optional, 1-500 |
| `logo` | file | School only | Optional, image, max 2MB |

**Response (200):** `{ "success": true, "team": { ... } }`
**Error (200):** `{ "success": false, "msg": "max-created" }` — user has no remaining team slots
**Error (403):** Regular user tried to create school team
**Error (422):** Validation errors (missing/invalid fields, duplicate name/identifier)

**Controller:** `App\Http\Controllers\API\TeamsController@create`
**Test:** `tests/Feature/Teams/CreateTeamTest.php`

---

### POST /api/teams/join — Join Team

**Auth:** Required (Sanctum)

**Request:** `{ "identifier": "team_code" }`
**Response:** `{ "success": true, "team": { ... }, "activeTeam": { ... } }`
**Error:** `{ "success": false, "msg": "already-joined" }`

---

### POST /api/teams/leave — Leave Team

**Auth:** Required (Sanctum)

**Request:** `{ "team_id": 1 }`
**Response:** `{ "success": true, "team": { ... }, "activeTeam": { ... } }`
**Errors (403):** `not-a-member`, `you-are-last-member`

User cannot be the only member.

---

### POST /api/teams/active — Set Active Team

**Auth:** Required (Sanctum)

**Request:** `{ "team_id": 1 }`
**Response:** `{ "success": true, "team": { ... } }`
**Errors:** `{ "success": false, "message": "team-not-found" | "not-a-member" }`

---

### POST /api/teams/inactivate — Deactivate All Teams

**Auth:** Required (Sanctum)

Sets active team to null.

---

### PATCH /api/teams/update/{team} — Update Team

**Auth:** Required (team leader only)

**Response:** `{ "success": true, "team": { ... } }`
**Error (403):** `{ "success": false, "message": "member-not-allowed" }`

---

### GET /api/teams/joined — User's Joined Teams

**Auth:** Required (Sanctum)

**Response:** Raw array of team objects (user's teams collection).

---

### GET /api/teams/list — List User's Teams

**Auth:** Required (Sanctum)

**Response (200):**
```json
{
  "success": true,
  "teams": [
    {
      "id": 1,
      "name": "My Team",
      "identifier": "abc123",
      "type_name": "community",
      "total_members": 5,
      "total_tags": 1200,
      "total_images": 300,
      "created_at": "2025-01-15T10:00:00.000000Z",
      "updated_at": "2026-02-28T14:30:00.000000Z"
    }
  ]
}
```

---

### GET /api/teams/members?team_id=X — Team Members

**Auth:** Required (Sanctum)

**Response:**
```json
{
  "success": true,
  "total_members": 25,
  "result": [{ "id": 123, "name": "Student 1", ... }]
}
```

School teams apply safeguarding: deterministic pseudonyms ("Student 1", "Student 2", etc.).

---

### GET /api/teams/data?team_id=X&period=all — Team Dashboard Data

**Auth:** Required (Sanctum)

| Param | Type | Description |
|-------|------|-------------|
| `team_id` | int | required (0 = all user's teams) |
| `period` | string | `today`, `week`, `month`, `year`, `all` (default) |

**Response:**
```json
{
  "photos_count": 150,
  "litter_count": 500,
  "members_count": 25,
  "verification": {
    "unverified": 10,
    "verified": 20,
    "admin_approved": 50,
    "bbox_applied": 30,
    "bbox_verified": 25,
    "ai_ready": 15
  }
}
```

---

### GET /api/teams/leaderboard — Teams Leaderboard

**Auth:** Required (Sanctum)

Teams ranked by `total_tags` (descending). Only teams with `leaderboards=true` shown.

**Response (200):**
```json
{
  "success": true,
  "teams": [
    {
      "id": 1,
      "name": "Top Team",
      "type_name": "community",
      "total_members": 25,
      "total_tags": 5000,
      "total_images": 1200,
      "created_at": "2024-06-01T00:00:00.000000Z",
      "updated_at": "2026-02-28T14:30:00.000000Z"
    }
  ]
}
```

---

### POST /api/teams/leaderboard/visibility — Toggle Leaderboard Visibility

**Auth:** Required (team leader)

**Request:** `{ "team_id": 1 }`
**Response:** `{ "success": true, "visible": true }` (where `visible` = team's `leaderboards` field)
**Error (403):** `{ "success": false, "message": "member-not-allowed" }`

---

### POST /api/teams/settings — Update Team Privacy

**Auth:** Required (Sanctum)

**Request:**
```json
{
  "team_id": 1,
  "settings": {
    "show_name_maps": true,
    "show_username_maps": true,
    "show_name_leaderboards": false,
    "show_username_leaderboards": false
  }
}
```

Use `"all": true` instead of `team_id` to apply to all user's teams.

**Response:** `{ "success": true }`
**Error (403):** `{ "message": "Not a member of this team." }`

---

### GET /api/teams/photos?team_id=X&status=pending — Team Photos

**Auth:** Required (team member)

| Param | Type | Description |
|-------|------|-------------|
| `team_id` | int | required |
| `status` | string | `pending`, `approved`, `all` (default) |
| `custom_tag` | string | Optional partial match on a custom tag key. Arrays return 422. |
| `page` | int | page number |

**Response:**
```json
{
  "success": true,
  "photos": {
    "data": [{
      "id": 123,
      "filename": "photo.jpg",
      "is_public": false,
      "verified": 1,
      "team_approved_at": null,
      "user": { "id": 42, "name": "Student 1", "username": null },
      "new_tags": [
        {
          "id": 456,
          "category_litter_object_id": 42,
          "litter_object_type_id": 1,
          "quantity": 3,
          "picked_up": true,
          "category": { "id": 2, "key": "alcohol" },
          "object": { "id": 12, "key": "bottle" },
          "extra_tags": [
            { "type": "brand", "quantity": 1, "tag": { "id": 5, "key": "heineken" } },
            { "type": "material", "quantity": 1, "tag": { "id": 11, "key": "glass" } }
          ]
        }
      ]
    }],
    "total": 50,
    "current_page": 1
  },
  "stats": { "total": 150, "pending": 50, "approved": 100 }
}
```

The list, detail and edit responses include `new_tags` and a photo `revision`. With safeguarding enabled, only the leader and viewers with `view student identities` see student names.

---

### GET /api/teams/photos/{photo} — Single Team Photo

**Auth:** Required (team member)

**Response:** `{ "success": true, "photo": { ..., "new_tags": [...] } }`

Same `new_tags` format as the index endpoint.

**Errors:** `{ "success": false, "message": "not-a-team-photo" }` (404), `{ "success": false, "message": "not-a-member" }` (403)

---

### GET /api/teams/photos/member-stats?team_id=X — Per-Student Stats

Any team member can request these stats. School teams use pseudonyms for members and slot numbers for participants.

**Response:**
```json
{
  "success": true,
  "members": [
    {
      "user_id": 42,
      "name": "Student 1",
      "username": null,
      "total_photos": 15,
      "pending": 3,
      "approved": 12,
      "litter_count": 87,
      "last_active": "2026-02-28 14:30:00"
    }
  ]
}
```

For school teams, member names stay pseudonymous and usernames stay null even if safeguarding is off.

---

### PATCH /api/teams/photos/{photo}/tags — Update Team Photo Tags

Requires the school team leader or a member of that school with `manage school team`.

Replaces all observations and recalculates the summary and tag XP for the photo owner. On school teams, pending photos stay private and approved photos retain their approval and visibility. Publishing is a separate request.

Send the photo's `revision` from the team photo list with every edit. The server checks it under a row lock before replacing tags. Older clients may omit it, in which case the server skips the conflict check.

`tags` must be a non-empty list. Each row needs a positive integer `quantity`, may include `picked_up` (boolean or null), and must have exactly one primary observation.

| Observation | Fields |
|---|---|
| Object | `category_litter_object_id` and optional `litter_object_type_id`. An `object` field or category/object strings cannot replace the CLO ID. |
| Brand | `brand_only: true`, `brand: { id, quantity? }` |
| Material | `material_only: true`, `material: { id }` |
| Custom | `custom: true`, `key` (non-empty string, up to 255 characters) |

Optional extras are lists of `brands` (objects with `id` and optional positive `quantity`), `materials` (IDs or objects with `id`) and `custom_tags` (strings or objects with `key` or `tag`). Entries must be distinct within each list and cannot duplicate the primary tag.

**Request:**
```json
{
  "revision": "38c27292d02eb20c77e3b300cdf1ea40d746967b97d6e794da0d3dcb680ce15a",
  "tags": [
    {
      "category_litter_object_id": 42,
      "litter_object_type_id": 1,
      "quantity": 3,
      "picked_up": true,
      "materials": [10],
      "brands": [{ "id": 5, "quantity": 1 }],
      "custom_tags": ["stained"]
    }
  ]
}
```

The response includes `success: true`, `photo.new_tags` and the saved `photo.revision`. Use that revision for the next edit or approval.

- **403** — The caller lacks permission.
- **409** — The supplied revision is stale. Reload the photo and review the latest tags before submitting again.
- **422** — The replacement list or an observation is invalid.

---

### POST /api/teams/photos/approve — Approve Photos

Requires the school team leader or a member of that school with `manage school team`.

**Request:**
```json
{ "team_id": 1, "photo_ids": [123, 124] }
```
Or: `{ "team_id": 1, "approve_all": true }`

**Response:** `{ "success": true, "approved_count": 2, "message": "2 photos approved and published." }`

Only private photos with a saved summary count towards `approved_count`. Untagged photos stay private. Each new approval publishes the photo and fires `TagsVerifiedByAdmin` for metrics and rewards. Send `revision` with a single photo ID to check for changes under the photo lock.

---

### POST /api/teams/photos/revoke — Revoke Photo Approval

Requires the school team leader or a member of that school with `manage school team`.

**Request:**
```json
{ "team_id": 1, "photo_ids": [123, 124] }
```
Or: `{ "team_id": 1, "revoke_all": true }`

**Response:** `{ "success": true, "revoked_count": 2, "message": "2 photos revoked." }`

Send `revision` with a single photo ID. A stale revision on an approved photo returns HTTP 409 before metrics change. Revocation reverses metrics, clears the approval and returns the photo to private review. Repeated revocations have no effect.

---

### DELETE /api/teams/photos/{photo}?team_id=X — Delete Team Photo

Requires the school team leader or a member of that school with `manage school team`.

**Response:**
```json
{
  "success": true,
  "message": "Photo deleted.",
  "stats": { "total": 149, "pending": 49, "approved": 100 }
}
```

Include `revision` in the query string. A stale revision returns HTTP 409. The server reverses processed metrics and permanently deletes the photo in one transaction, then removes its files. Failed file cleanup is queued for retry.

---

### GET /api/teams/photos/map?team_id=X — Team Photo Map Points

**Auth:** Required (team member)

Returns max 5000 points with `id`, `lat`, `lng`, `tags`, `verified`, `is_public`, `date`.

---

### GET /api/teams/clusters/{team} — Team Clusters (GeoJSON)

**Auth:** Required (Sanctum)

**Query params:** `zoom`, `bbox`

---

### GET /api/teams/points/{team} — Team Points (GeoJSON)

For safeguarded teams the response sets `name`, `username` and `social` to null for all members.

**Auth:** Required (team member)

**Query params:** `bbox`, `layers`

---

### POST /api/teams/download — Download Team Data

**Auth:** Required (Sanctum). Must be team leader or have `school_manager` role.

**Request:**
```json
{
  "team_id": 1,
  "dateField": "datetime",
  "fromDate": "2025-01-01",
  "toDate": "2025-12-31"
}
```

| Param | Type | Required | Description |
|-------|------|----------|-------------|
| `team_id` | int | Yes | Team ID |
| `dateField` | string | No | Column to filter: `created_at`, `datetime`, or `updated_at` |
| `fromDate` | string | No | Start date (YYYY-MM-DD). Default: `2017-01-01` |
| `toDate` | string | No | End date (YYYY-MM-DD). Default: today |

**Response:** `{ "success": true }`
**Errors:**
- `{ "success": false, "message": "team-not-found" }` — invalid team_id
- `{ "success": false, "message": "not-a-member" }` — user not on team
- `{ "success": false, "message": "not-authorized" }` — member but not leader/school_manager

Queues background CSV export (only `verified >= ADMIN_APPROVED` photos). Emails S3 download link when ready. See `readme/docs/ExportData.md` for full CSV column layout.

---

## Participant Sessions

### POST /api/participant/session — Enter Session

**Auth:** None (public)

**Request:** `{ "token": "64-char-session-code" }`

**Response (200):**
```json
{
  "success": true,
  "session": {
    "display_name": "Student 1",
    "slot_number": 1,
    "team_name": "St. Mary's 5th Class",
    "team_logo": "school-logos/abc.jpg"
  }
}
```

**Error (401):** `{ "success": false, "message": "Invalid or expired session code." }`

---

### GET /api/teams/{team}/participants — List Participant Slots

Requires the school team leader or a member of that school with `manage school team`.

**Response (200):**
```json
{
  "success": true,
  "participants": [
    {
      "id": 1,
      "slot_number": 1,
      "display_name": "Student 1",
      "is_active": true,
      "last_active_at": "2026-03-01T10:00:00Z",
      "photo_count": 5
    }
  ]
}
```

Note: `session_token` is hidden from JSON responses. Only revealed on create and reset-token.

---

### POST /api/teams/{team}/participants — Create Participant Slots

Requires the school team leader or a member of that school with `manage school team`.

**Request:** `{ "count": 5 }` or `{ "slots": [{ "display_name": "Alice" }, { "display_name": "Bob" }] }`

**Response (200):**
```json
{
  "success": true,
  "participants": [
    { "id": 1, "slot_number": 1, "display_name": "Student 1", "session_token": "abc...64chars" }
  ]
}
```

Tokens are only returned on creation and reset.

**Error (422):** Max participants exceeded or participant sessions not enabled.

---

### POST /api/teams/{team}/participants/{id}/deactivate — Deactivate Slot

Requires the school team leader or a member of that school with `manage school team`.

**Response (200):** `{ "success": true, "message": "Participant deactivated." }`

---

### POST /api/teams/{team}/participants/{id}/activate — Activate Slot

Requires the school team leader or a member of that school with `manage school team`.

**Response (200):** `{ "success": true, "message": "Participant activated." }`

---

### POST /api/teams/{team}/participants/{id}/reset-token — Reset Token

Requires the school team leader or a member of that school with `manage school team`.

**Response (200):** `{ "success": true, "session_token": "new-64-char-token" }`

---

### DELETE /api/teams/{team}/participants/{id} — Delete Slot

Requires the school team leader or a member of that school with `manage school team`.

Hard deletes the participant. Photos get `participant_id = NULL` (FK SET NULL).

**Response (200):** `{ "success": true, "message": "Participant deleted." }`

---

### GET /api/participant/photos — List Own Photos

**Auth:** `X-Participant-Token` header

**Response (200):**
```json
{
  "success": true,
  "photos": { "data": [...], "current_page": 1, "last_page": 1 }
}
```

---

### DELETE /api/participant/photos/{photo} — Delete Own Photo

**Auth:** `X-Participant-Token` header

Only allowed before teacher approval (`team_approved_at IS NULL`). File cleanup runs after commit and retries independently.

**Response (200):** `{ "success": true, "message": "Photo deleted." }`
**Error (403):** Not your photo
**Error (422):** Cannot delete approved photos

---

## Community & Map Data

### GET /api/community/stats — Community Statistics

**Auth:** None (public)

**Response (200):**
```json
{
  "photosPerMonth": 3000,
  "litterTagsPerMonth": 10000,
  "usersPerMonth": 50,
  "statsByMonth": {
    "photosByMonth": [100, 200, 300],
    "usersByMonth": [10, 20, 30],
    "periods": ["Jan 2024", "Feb 2024", "Mar 2024"]
  }
}
```

---

### GET /api/mobile-app-version — Mobile App Version

**Auth:** None (public)

**Response (200):**
```json
{
  "ios": {
    "url": "https://apps.apple.com/us/app/openlittermap/id1475982147",
    "version": "6.1.0"
  },
  "android": {
    "url": "https://play.google.com/store/apps/details?id=com.geotech.openlittermap",
    "version": "6.1.0"
  }
}
```

---

### GET /api/history/paginated — Paginated Tagging History

**Auth:** Optional (changes filter behavior)

**Query params:**

| Param | Type | Description |
|-------|------|-------------|
| `loadPage` | int | Page number (default: 1) |
| `filterCountry` | string | Country filter or `'all'` (default) |
| `filterDateFrom` | string | Start date filter |
| `filterDateTo` | string | End date filter |
| `filterTag` | string | Search in summary JSON |
| `filterCustomTag` | string | Search custom tags |
| `paginationAmount` | int | Results per page |

**Response (200):** `{ "success": true, "photos": { /* paginated */ } }`

If authenticated: shows user's own photos. If unauthenticated: shows `verified >= 2` and `is_public = true` photos only.

---

### GET /api/countries/names — Country Name List

**Auth:** None (public)

**Response (200):**
```json
{
  "success": true,
  "countries": [
    { "id": 1, "country": "United States", "shortcode": "US", "manual_verify": true }
  ]
}
```

Only returns countries with `manual_verify = true` (or shortcode `pr`).

---

### GET /api/global/points — Global Map Points (Legacy)

**Auth:** None (public)

GeoJSON endpoint for the global map. Filters: `is_public = true`. Supports `bbox`, `layers`, `fromDate`, `toDate`, `year`, `username` query params.

---

### GET /api/global/art-data — Litter Art Data (Deprecated)

**Auth:** None (public)

Returns GeoJSON of photos with `art_id != null`, `verified >= 2`, `is_public = true`.

---

### GET /api/global/search/custom-tags — Search Custom Tags

Suggestions and counts cover verified, public, non-deleted photos only.

**Auth:** None (public)

**Query params:** `search` (required, string prefix)

**Response (200):**
```json
{ "success": true, "tags": [{ "tag": "plastic wrapper", "total": 42 }] }
```

Returns top 20 matching custom tags ordered by frequency.

---

### GET /api/tags-search — Display Tags on Map

**Auth:** None (public)

**Query params:** `custom_tag`, `custom_tags` (comma-separated), `brand`

Returns GeoJSON FeatureCollection of matching photos (`is_public = true`, verified `>= 2`, max 5000).

---

### POST /api/download — Download Location Data

**Auth:** Optional

**Request:**
```json
{ "locationType": "city", "locationId": 42, "email": "user@example.com" }
```

`email` is optional if authenticated (uses auth user's email). Queues CSV export job, emails download link.

**Response:** `{ "success": true }` or `{ "success": false }`

---

## Cleanups

### POST /api/cleanups/create — Create Cleanup Event

**Auth:** Required

**Request:**
```json
{
  "name": "Beach Cleanup",
  "date": "2025-03-15",
  "lat": 40.7128,
  "lon": -74.0060,
  "time": "10:00 AM",
  "description": "Annual beach cleanup event",
  "invite_link": "beach-cleanup-2025"
}
```

| Field | Rules |
|-------|-------|
| `name` | required, min 5 |
| `date` | required |
| `lat` | required |
| `lon` | required |
| `time` | required, min 3 |
| `description` | required, min 5 |
| `invite_link` | required, unique, min 1 |

**Response:** `{ "success": true, "cleanup": { ... } }`

Creator is automatically joined.

---

### GET /api/cleanups/get-cleanups — Get All Cleanups (GeoJSON)

**Auth:** None (public)

**Response:** `{ "success": true, "geojson": { /* GeoJSON FeatureCollection */ } }`

---

### POST /api/cleanups/{inviteLink}/join — Join Cleanup

**Auth:** Optional (returns error message if unauthenticated)

**Response:** `{ "success": true, "cleanup": { ... } }`
**Errors:** `{ "success": false, "msg": "unauthenticated" | "already joined" | "cleanup not found" }`

---

### POST /api/cleanups/{inviteLink}/leave — Leave Cleanup

**Auth:** Required

**Response:** `{ "success": true }`
**Errors:** `{ "success": false, "msg": "not found" | "cannot leave" | "already left" }`

Creator cannot leave their own cleanup.

---

### GET /api/city — Get City Map Data (Legacy)

**Auth:** None (public)

**Query params:** `city` (required, URL-decoded name), `min` / `max` (dates, format `d-m-Y`), `hex` (optional, default 100)

**Response (200):**
```json
{
  "center_map": [40.7128, -74.0060],
  "map_zoom": 13,
  "litterGeojson": { "type": "FeatureCollection", "features": [...] },
  "hex": 100
}
```

Filters: `is_public = true`, not soft-deleted, verified `>= 2`.

---

### POST /api/littercoin/merchants — Become a Merchant

**Auth:** None specified in route

Registers interest as a Littercoin merchant.

---

### GET /api/locations/world-cup — World Cup Data

**Auth:** None (public)

Returns location data for the World Cup leaderboard.

---

### POST /api/settings/toggle — Toggle Picked Up

**Auth:** Required (Sanctum)

@deprecated — Use `POST /api/settings/update` with `key: "picked_up"` instead.

Toggles the `picked_up` boolean for the user.

**Response:** `{ "message": "success", "picked_up": true }`

---

### POST /api/user/profile/photos/tags/bulkTag — Bulk Tag Photos (Deprecated)

**Auth:** Required (Sanctum)
**Status:** 410 Gone

**Response:** `{ "message": "Use POST /api/v3/tags for tagging" }`

---

### POST /api/profile/upload-profile-photo — Upload Profile Photo (Stub)

**Auth:** Required (Sanctum)
**Status:** 501 Not Implemented

Not yet implemented.

---

## Admin Endpoints

Admin endpoints under `/api/admin/` require the `admin` middleware (`hasRole('admin')` or `hasRole('superadmin')`). Internal use — not for mobile clients.

### GET /api/admin/photos — Photo Review Queue

**Auth:** Admin middleware (admin or superadmin)

**Query params:**

| Param | Type | Description |
|-------|------|-------------|
| `country_id` | int | Existing country, required with `state_id` |
| `state_id` | int | Existing state belonging to that country |
| `missing_location` | string | `country` for absent or unresolved countries, with neither location ID. `state` for absent, unresolved or mismatched states, with a valid `country_id` and no `state_id`. |
| `user_id` | int | Filter by uploader |
| `photo_id` | int | Find specific photo |
| `include_total` | boolean | Defaults to `1`. Set to `0` on filtered queue or overview requests to skip the worldwide count and return `total_pending: null`. Unfiltered requests reuse the matching total. |
| `date_from` | date | First creation date, inclusive (YYYY-MM-DD, UTC) |
| `date_to` | date | Last creation date, inclusive (YYYY-MM-DD, UTC) |
| `per_page` | int | Results per page (default 20, max 50) |
| `page` | int | Page number |

**Response (200):**
```json
{
  "success": true,
  "reviewer_id": 7,
  "approval_run": null,
  "filter_context": {"country": null, "state": null, "user": null},
  "photos": {
    "data": [
      {
        "id": 123,
        "user_id": 42,
        "user_pending": 12,
        "lat": 40.73,
        "lon": -73.99,
        "revision": "38c27292d02eb20c77e3b300cdf1ea40d746967b97d6e794da0d3dcb680ce15a",
        "filename": "photos/abc123.jpg",
        "preview_url": null,
        "page_revision": "a14cb8194dde371c784dfa116ccb1e8ef9d4c168365ac7e3bb8258f8e5be1c52",
        "country_id": 1,
        "state_id": 5,
        "city_id": 10,
        "verified": 1,
        "summary": {"smoking": {"cigarette_butt": 3}},
        "total_tags": 3,
        "xp": 18,
        "created_at": "2025-02-27T10:00:00.000000Z",
        "user": {"id": 42, "name": "John", "username": "john42", "is_trusted": false},
        "country_relation": {"id": 1, "country": "United States", "shortcode": "us"},
        "new_tags": [
          {
            "id": 789,
            "category_litter_object_id": 45,
            "litter_object_type_id": null,
            "category": {"id": 1, "key": "smoking"},
            "object": {"id": 8, "key": "cigarette_butt"},
            "quantity": 3,
            "picked_up": false,
            "extra_tags": []
          }
        ]
      }
    ],
    "current_page": 1,
    "per_page": 20,
    "total": 342
  },
  "stats": {"total_pending": 342}
}
```

The queue uses `Photo::awaitingAdminReview()` and sorts by creation time, then ID, oldest first. The end date includes the entire day up to the next UTC midnight. Empty optional values are ignored. Invalid or reversed dates, nonpositive IDs, unknown location IDs and incompatible location filters return 422.

`filter_context` resolves the selected country `{id, country}`, state `{id, state}` and user `{id, username}` independently of the current page. Absent selections and missing users return null for their respective keys. `preview_url` is the optional square preview. A null `page_revision` means the photo requires individual review before it can be accepted in a batch.

`photos.total` counts filtered results. `stats.total_pending` counts the whole queue unless a filtered request sets `include_total=0`, in which case it returns null. Each `user_pending` counts that contributor’s eligible backlog across all filters. For a superadmin filtering by `user_id`, `approval_run` contains the latest confirmed review if one exists, even on an empty page.

#### Concurrent reviews

Send the opaque 64-character `revision` from the selected photo with `photoId` for approve, edit, delete and reset. The server checks eligibility and revision under lock. A conflict leaves the photo unchanged.

- On HTTP 409 with `code: "photo_left_queue"`, remove just that photo’s draft and warn the reviewer.
- On any other HTTP 409, keep the draft and refresh the queue. A photo may have moved to another page.

Older clients can omit `revision` and receive the legacy responses described below.

---

### POST /api/admin/verify — Approve Photo

**Auth:** Admin middleware

**Request:**
```json
{ "photoId": 123, "revision": "38c27292d02eb20c77e3b300cdf1ea40d746967b97d6e794da0d3dcb680ce15a" }
```

**Response (200):**
```json
{ "success": true, "approved": true }
```

Without a revision, an already approved photo returns `"approved": false`. An untagged or otherwise ineligible pending photo returns 422.

---

### POST /api/admin/contentsupdatedelete — Edit Tags + Approve

**Auth:** Admin middleware

**Request:**
```json
{
  "photoId": 123,
  "revision": "38c27292d02eb20c77e3b300cdf1ea40d746967b97d6e794da0d3dcb680ce15a",
  "tags": [
    {
      "category_litter_object_id": 45,
      "quantity": 3,
      "picked_up": true,
      "materials": [{"id": 1, "quantity": 1}],
      "brands": [{"id": 5, "quantity": 1}],
      "custom_tags": ["tag_text"]
    }
  ]
}
```

**Example response (200), abbreviated**
```json
{ "success": true, "approved": true, "photo": { "id": 123, "verified": 2 } }
```

Submit the complete replacement list. Each observation requires a positive integer quantity and one primary tag. Use `category_litter_object_id` with optional `litter_object_type_id`, `brand_only` with `brand.id`, `material_only` with `material.id`, or `custom` with `key`. Pickup status can be true, false or null. Empty or invalid replacements return 422 and preserve the original tags. Legacy edits of an approved public photo without a revision return `"approved": false`.

Wrapped in `DB::transaction()`: deletes existing PhotoTags, creates new via `AddTagsToPhotoAction`, then approves.

---

### POST /api/admin/destroy — Delete Photo

**Auth:** Admin middleware

**Request:**
```json
{ "photoId": 123, "revision": "38c27292d02eb20c77e3b300cdf1ea40d746967b97d6e794da0d3dcb680ce15a" }
```

**Response (200):**
```json
{ "success": true }
```

Calls `MetricsService::deletePhoto()` before soft delete (if `processed_at` set).

---

### POST /api/admin/reset-tags — Reset Tags

**Auth:** Admin middleware

**Request:**
```json
{ "photoId": 123, "revision": "38c27292d02eb20c77e3b300cdf1ea40d746967b97d6e794da0d3dcb680ce15a" }
```

**Response (200):**
```json
{ "success": true }
```

Reverses metrics and deletes PhotoTags. Clears the summary and result string and resets verification, XP, tag and brand counts to zero. A legacy reset without a revision skips already approved photos.

---

### GET /api/admin/review-overview — Pending review dashboard

Admin or superadmin with the same optional filters and validation as `GET /api/admin/photos`. The unpaginated snapshot covers every eligible match. The response is private and uncached. On filtered requests, `include_total=0` returns null for the top-level `total_pending` field. The matching `total` is always available.

| Field | Meaning |
| --- | --- |
| `as_of`, `total_pending`, `total`, `people`, `oldest` | UTC snapshot time, global photo count, matching photos, distinct matching contributors and oldest matching upload or null |
| `ages`, `undated`, `future` | Five ordered groups with `label`, `date_from`, `date_to` and `total` for today, 1–6, 7–29, 30–89 and 90+ UTC days. The oldest group has a null lower bound. `undated` counts null timestamps. `future` counts uploads from the next UTC midnight onward. |
| `bands` | Four ordered groups including empty ones, with `minimum` (1, 2, 11, 101), `label`, `people` and matching `total`. Membership uses global pending photos per contributor. |
| `contributors` | All matching contributors with `id`, `username`, `is_trusted`, `total`, `oldest` and `latest`, ordered by matching count descending then ID |
| `locations` | Countries, or states if a country is selected. Each has `id`, `name`, `people` and `total`. Unresolved or mismatched locations have null IDs. |

---

### GET /api/admin/get-countries-with-photos — Countries with Pending

Admin access required. Returns country records `{id, country, total}` keyed by ID. An empty collection serializes as `[]`.

### GET /api/admin/get-states-with-photos — States with Pending

Admin access required. Supply `country_id` as a positive integer. Missing, invalid or unknown countries return 422. Returns an alphabetical array of `{id, state, total}` or `[]`. Counts include all eligible photos in that country with a matching state, independent of other filters. Country totals also include photos without a valid state.

---

### GET /api/admin/stats — Dashboard Stats

**Auth:** Admin middleware
**Cache:** 60 seconds (`admin:dashboard:stats`)

**Response (200):**
```json
{
  "success": true,
  "stats": {
    "queue_total": 342,
    "total_users": 5420,
    "users_today": 3,
    "flagged_usernames": 7,
    "users_last_7_days": 21,
    "users_last_30_days": 85,
    "unverified_users": 310,
    "users_with_pending": 12
  }
}
```

---

### GET /api/admin/users — List Users

**Auth:** Admin middleware

**Query params:**

| Param | Type | Description |
|-------|------|-------------|
| `search` | string | Search name/username/email (LIKE) |
| `sort_by` | string | `created_at` (default), `photos_count`, `xp` |
| `sort_dir` | string | `asc` or `desc` (default) |
| `trust_filter` | string | `all` (default), `trusted`, `untrusted` |
| `flagged` | bool | Show only `username_flagged=true` users |
| `per_page` | int | Results per page (default 25, max 100) |
| `page` | int | Page number |

**Response (200):**
```json
{
  "success": true,
  "users": {
    "data": [
      {
        "id": 1,
        "name": "John Doe",
        "username": "john-doe",
        "email": "john@example.com",
        "created_at": "2025-01-15",
        "photos_count": 42,
        "xp": 500,
        "verification_required": true,
        "pending_photos": 5,
        "roles": ["user"],
        "is_trusted": false,
        "username_flagged": false
      }
    ],
    "current_page": 1,
    "per_page": 25,
    "total": 250
  }
}
```

`pending_photos` = public photos where `verified < ADMIN_APPROVED`.

---

### POST /api/admin/users/{user}/trust — Toggle Trust

**Auth:** Superadmin only (403 for admin/helper)

**Request:**
```json
{ "trusted": true }
```

**Response (200):**
```json
{
  "user_id": 42,
  "trusted": true,
  "verification_required": false
}
```

Sets `verification_required = !trusted`. Does NOT retroactively approve existing photos.

---

### POST /api/admin/users/{user}/photo-approvals/page — Accept selected photos

Superadmins with the required two-factor proof send the matching `user_id`, current queue filters and 1–20 distinct photos. Copy each photo’s non-null `page_revision` from the queue into the request’s `revision` field. The server checks only the IDs supplied, even if the order of the queue has changed.

Example request for `POST /api/admin/users/42/photo-approvals/page`

```json
{
  "user_id": 42,
  "country_id": 1,
  "photos": [
    { "id": 123, "revision": "a14cb8194dde371c784dfa116ccb1e8ef9d4c168365ac7e3bb8258f8e5be1c52" }
  ]
}
```

The server rechecks the selection under lock. This action leaves trust unchanged and sends no email.

| HTTP status | Result |
| --- | --- |
| 200 | Returns counts such as `{"approved": 1, "skipped": 0}`. Changed, ineligible or out-of-filter photos count as skipped. |
| 409 | A contributor review is already active. |
| 422 | The request failed validation. Check the contributor ID, filters, list size, duplicate IDs and revision format. Including another contributor’s photo rejects the selection. |

### Admin tag management

All paths below are relative to `/api/admin/tags`. They require a web-session superadmin and the applicable two-factor proof. Responses are private and uncached. The public tag catalogue endpoints stay unchanged.

| Method and path | Request | Result |
| --- | --- | --- |
| `GET /` | None | `rows` grouped by source, active `catalogue` links with types and usage, `completed` retirements, `history`, `active` run or null and `apply_enabled`. |
| `POST /preview` | `source_id` (object ID), optional `move` for eligible category moves | `row`, distinct `photos`, the first five verified public `samples` and `sample_pagination`, dry-run `passed`, `output` and, when enabled and eligible, a ten-minute `preview` token for this reviewer. Held rows have a reason and no token. |
| `GET /samples` | `source_id`, one-based `page`, optional `move` as in preview | `samples` and `sample_pagination` only. Keeps the original confirmation token and never queues a run. |
| `POST /migrations` | `preview` token only | 202 with the run. Repeating a confirmation returns the existing run. Disabled or wrong reviewer returns 403, malformed token 422 and expired or changed preview or a different active migration 409. |
| `GET /migrations/{run}` | Run UUID | Run state, `old_key`, `new_key`, `type_key`, nullable `source_category` and `destination_category`, `admin_id`, timestamps, `total_rows`, active `remaining` records and final `output`. |
| `POST /migrations/{run}/recover` | Run UUID | Cancel queued work or record a timed-out run as failed after the command lock is free. Returns 409 while the worker may still be running. |

Samples show five distinct verified public photos per page, ordered by photo ID. Photos with the legacy `/assets/verified.jpg` placeholder in either image path are excluded before pagination. Their tags still count toward the migration. The `sample_pagination` object gives `page`, `last_page`, `from`, `to` and `total` for these eligible photos. Empty results have null range endpoints. Page numbers below 1 return 422 and pages past the end return 409.

A passing preview includes `impact` with `with_other_tags` (photos with unaffected tag rows), `xp_changed` (photos with a different projected score) and `xp_delta` (net difference from stored photo XP, excluding upload credit). Each verified public sample includes `changes` with the original category, quantity and nullable pickup flag per affected tag, plus `other_records`, `xp_before` and `xp_after`. The destination follows the preview row. Held and refused previews return null impact and basic sample links only.

Run status includes `result` when committed counts are available for a successful run. It contains `records`, `photos`, `items`, `quick_tags` and `remaining` for that invocation. Otherwise `result` is null.

Each row has `old`, `new`, optional `type`, `categories`, `prepare_object`, `prepare_links`, `prepare_type`, `broken` records, total `records`, `items`, `quick_tags`, `xp_delta`, `status` and `reason`. Each category's `missing` flag describes its old object link. The server lists missing destination links approved for creation in `prepare_links` as category keys. This array can include a category with no source records. When `prepare_object` is true, Apply creates the approved destination object with its links in the same transaction. When `prepare_type` is true the worker will enable the specified type on the reviewed destination. An object replacement uses the server recommendation and can affect more records than the broken ones. Run states are `queued`, `running`, `succeeded`, `failed` and `cancelled`. Only the local environment returns `apply_enabled: true`, issues confirmation tokens and allows confirmation or recovery. Web runs update MySQL only, including processed photo snapshots. Redis metrics stay unchanged.

For approved material replacements, `row.material` names the material and `impact.material_additions` counts observations that will gain it. The score projection accounts for quantities and skips already attached materials.

Rows with `repair_link: true` use a fixed `source_category` and a null `destination_category`. The server rejects destination edits and limits the preview, progress and repair to observations with a null catalogue link in that category. For these repairs `prepare_links` applies to the source object, which stays active. When the recommended key differs, as for `industrial/oil` to `industrial/oil_container`, only the unlinked observations get the destination object. Existing linked records and quick tags stay unchanged.

For configured category moves the server fixes `source_category` and scopes counts, samples and progress to that pair. `excluded_records` counts other uses of the object. Omit `move` to preview the recommended `destination_category`, object and type, or supply e.g. `"move": {"category":"medical","object":"face_mask","type":null}`. Custom destinations must exist in a different category, support the optional type and preserve per-item XP. A fixed move can prepare its approved destination link and type on Apply. Only an exact locked mapping can allow a specified nonzero per-item XP change. The token binds the selection. When `move_locked` is true, a `ready` move keeps its approved destination and a resumed move keeps its recorded destination. A conflicting selection returns 409. A locked `xp_review` recommendation is read-only, rejects `move` with 422 and returns no confirmation token on inspection.

### Contributor approval runs

Superadmins with the required two-factor proof use the following paths under `/api/admin/users/{user}/photo-approvals`. Each run covers the full eligible backlog for that contributor at preview time, regardless of other queue filters.

| Method and path | Request | Result |
| --- | --- | --- |
| `POST /preview` | `photo_id` and `revision` from the queue | 200 with a ten-minute preview or `{"total":0}` |
| `POST /{run}/confirm` | Same `photo_id` and reviewer | 202 with progress. Repeating confirmation returns the existing run. |
| `GET /{run}` | No body | 200 with confirmed progress and email status |
| `POST /{run}/resume` | Original reviewer, no body | 202 after resuming a paused run with the expected trust state |
| `POST /{run}/finish` | No body | 202 after skipping a paused run’s remaining items |
| `POST /{run}/retry-mail` | No body | 202 for a failed notification only |

Example status after completion

```json
{
  "id": 21, "user_id": 42, "admin_id": 7, "photo_id": 123,
  "state": "completed", "total": 12, "approved": 11, "skipped": 1,
  "was_trusted": false, "granted_trust": true,
  "pause_reason": null, "mail_status": "accepted"
}
```

A run moves from `preview` to `running` and can become `paused` or `completed`. Only one run per contributor can be running or paused. The worker rechecks up to 100 photos per transaction and skips changed or ineligible items. The first approval grants trust if needed. A run with zero approvals sends no email.

The visible queue checks status every five seconds while running or while mail is `queued` or `sending`. Mail starts as `pending`. Final values are `accepted`, `skipped`, `failed` and `unknown`. Only `failed` permits a retry. An unknown delivery may already have reached the recipient.

Refresh on 409 for conflicting runs, stale previews or changes to trust. An expired preview removed by the scheduler returns 404. See [contributor approval operations](Admin.md#operations-and-recovery).

---

### POST /api/admin/users/{user}/approve-all — Bulk Approve

**Auth:** Superadmin only (403 for admin/helper)

**Response (200):**
```json
{ "approved_count": 15, "remaining": 0 }
```

The Users panel approves up to 500 eligible photos per request. It leaves trust unchanged and sends no notification.

---

### PATCH /api/admin/users/{user}/username — Moderate Username

**Auth:** Superadmin only (403 for admin/helper)

**Request:**
```json
{ "username": "new-username" }
```

**Response (200):**
```json
{
  "user_id": 42,
  "username": "new-username",
  "previous_username": "old-flagged-name"
}
```

Validation: 3–30 chars, alphanumeric + hyphens, unique. Clears `username_flagged`.

---

## Bounding Box Endpoints

Bbox endpoints under `/api/bbox/` require the `can_bbox` middleware. Used for bounding box annotation workflow. Includes: index, create, skip, update tags, verify.

---

## Mobile Client Integration

The React Native app consumes the **same v3 API** as the web SPA — there is no separate mobile API. Authenticate with a stateless Sanctum token (`Authorization: Bearer {token}`) from `POST /api/auth/token` (token named `mobile`, revoked on each login; returns enriched profile so the app can skip a second `profile/index` call). `POST /api/register` is the mobile alias for `/api/auth/register`.

**Core endpoints:** auth `/api/auth/token` · profile `GET /api/user/profile/index` · upload `POST /api/v3/upload` · tag `POST`/`PUT /api/v3/tags` (CLO format) · uploads list `GET /api/v3/user/photos` · stats `GET /api/global/stats-data` · leaderboard `GET /api/leaderboard` · tag catalog `GET /api/tags/all` · levels `GET /api/levels`.

**Client notes:**
- **Tag search index** — build it client-side from `GET /api/tags/all` (see that endpoint's "How to build a search index"). Cache `/api/tags/all` and `/api/levels` locally (~7 days).
- **Profile map** (`GET /api/user/profile/map`) returns coordinates as `[lat, lon]` — swap before rendering on a `[lon, lat]` map.
- **Leaderboard `xp`** is an integer — format client-side.
- **`picked_up`** is per-tag (sent in the `/api/v3/tags` payload). Legacy settings key `items_remaining` is still accepted (remapped + inverted); new code uses `picked_up`.

See `readme/docs/Mobile.md` for mobile removed-endpoint history.

---

## Reference

### Verification Pipeline

| Value | Status | Meaning |
|-------|--------|---------|
| 0 | UNVERIFIED | Uploaded, no tags |
| 1 | VERIFIED | Tagged (school students land here, awaiting teacher approval) |
| 2 | ADMIN_APPROVED | Verified by admin/trusted user OR teacher-approved |
| 3 | BBOX_APPLIED | Bounding boxes drawn |
| 4 | BBOX_VERIFIED | Bounding boxes verified |
| 5 | AI_READY | Ready for OpenLitterAI training |

### Level System

| XP Threshold | Level | Title |
|-------------|-------|-------|
| 0 | 1 | Noob |
| 100 | 2 | Litter Picker |
| 1,000 | 3 | Litter Wizard |
| 5,000 | 4 | Trash Warrior |
| 10,000 | 5 | Early Guardian |
| 15,000 | 6 | Trashmonster |
| 50,000 | 7 | Force of Nature |
| 100,000 | 8 | Planet Protector |
| 200,000 | 9 | Galactic Garbagething |
| 500,000 | 10 | Interplanetary |
| 1,000,000 | 11 | SuperIntelligent LitterMaster |

### XP Scoring

| Action | XP per unit |
|--------|------------|
| Upload | 5 |
| Object tag | 1 (special overrides exist) |
| Brand | 3 |
| Material | 2 |
| Custom tag | 1 |

Brands use their own `quantity`. Materials and custom_tags use parent tag's `quantity`.

### Error Response Patterns

Controllers use two error field names inconsistently:
- `msg` — Used by: auth endpoints, team join, legacy photo endpoints
- `message` — Used by: team member/settings endpoints, team photos, newer endpoints

Both return `success: false` with the error string.

### Auth Architecture

- **SPA (web):** Session-based via `auth:web` + Sanctum cookie
- **Mobile:** Stateless Sanctum tokens via `Authorization: Bearer {token}`
- **Dual guard:** Most routes use `auth:sanctum` (supports both session and token)
- Token login revokes previous tokens (prevents buildup)
- Registration returns both session + token (immediate use from either client)

### Removed Endpoints

All removed 2026-03-01 (legacy v1/v2 mobile + pre-v5 web). Mobile and web now use the v3 equivalents.

| Removed | Use instead |
|---------|-------------|
| `GET /api/user`, `GET /api/current-user` | `GET /api/user/profile/index` |
| `POST /api/photos/submit` / `submit-with-tags` / `upload-with-tags` / `upload/with-or-without-tags` | `POST /api/v3/upload` (+ `POST /api/v3/tags`) |
| `DELETE /api/photos/delete` | `POST /api/profile/photos/delete` |
| `GET /api/check-web-photos` | `GET /api/v3/user/photos?tagged=false` |
| `POST /api/add-tags` | `POST /api/v3/tags` (CLO format) |
| `POST /api/profile/photos/remaining/{id}` | per-tag `picked_up` via `POST`/`PUT /api/v3/tags` |
| `GET /api/v2/photos/get-untagged-uploads` / `web/index` / `web/load-more` | `GET /api/v3/user/photos?tagged=false` |
| `POST /api/v2/add-tags-to-uploaded-image` | `POST /api/v3/tags` |
| `POST /api/upload` (v2) | `POST /api/v3/upload` |

---

## Webhooks & Mailing List (non-`/api` web routes)

### POST /subscribe — Mailing list signup (public)

Body: `{ "email": "name@example.com" }`. A plain newsletter signup for anonymous visitors — it does not assume or touch user accounts. Validated with `required|max:100|email`, the shared `EmailAddress::isSendable()` deliverability check (rejects RFC-valid single-label domains like `foo@8`), and `unique:subscribers`. Returns `{ "success": true }` (200) or `422` with `email` validation errors.

### POST /webhooks/aws/ses/sns — SES bounce/complaint notifications (AWS SNS)

CSRF-exempt, no auth. Verifies the SNS signature (`aws/aws-php-sns-message-validator`) and asserts `TopicArn === config('services.ses.topic_arn')` **before** any processing — either check failing returns `403`. Reads the raw `text/plain` body (so `$request->all()` is not used).

| SNS / SES type | Action |
|----------------|--------|
| `SubscriptionConfirmation` | Confirm (GET the `SubscribeURL`), `200`, not stored |
| Bounce / Permanent | Log `email_events` + suppress recipient (`reason=bounced`) |
| Bounce / Transient | Ignore |
| Bounce / Undetermined | Log `email_events` only, no suppression |
| Complaint | Log `email_events` + suppress recipient (`reason=complained`) |

Idempotent on `(sns_id, email)` — duplicate SNS deliveries are harmless. Always returns `200` for handled/ignored events so SNS stops retrying. Suppressions are the source of truth for the `olm:send-email-to-subscribed` dispatch guard; complaint outranks bounce and is never downgraded.
