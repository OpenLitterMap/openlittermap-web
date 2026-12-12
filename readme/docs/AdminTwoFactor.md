# OpenLitterMap v5 — Admin Two-Factor Authentication

## Overview

Admin accounts can read every user's email and identity. Superadmins can also change trust and roles and log in as other users. Today the only protection is a password and a session cookie. This spec adds a second factor (a TOTP authenticator app) that must be proven before any admin data is returned or any admin action is accepted.

The design is a **step-up challenge**, not a change to login. An admin signs in as normal and is asked for a code when they first touch an admin endpoint. The SPA login and the mobile token login are untouched, and ordinary users never see 2FA.

**Scale context:** OLM has 1–3 admins and one operator with server access. Enrolment, reset and recovery-code issue are therefore **console commands**, not web flows. This removes the hardest part of the design (who is allowed to enrol the first authenticator) and most of the UI.

---

## Current State

Built, with 37 tests in `AdminTwoFactorTest`. The proof rule lives in `App\Services\Auth\AdminTwoFactor`. The feature ships with enforcement off; switching it on is an environment change (`ADMIN_2FA_ENFORCED`), not a code release.

---

## Design Decisions

| Decision | Choice | Reason |
|----------|--------|--------|
| Where to challenge | Step-up, on first admin request | Login and mobile flows unchanged |
| Factor | TOTP (RFC 6238), 6 digits, 30-second step | Any authenticator app; no third-party service |
| Who must have it | Users who **currently** hold `superadmin` or `admin` | Rules follow the role, not the enrolment column, so a demoted user is not left locked into restrictions |
| Enrolment, reset, recovery codes | Console only (`olm:2fa:enroll`) | Server access is the trust anchor. A password alone can never enrol a device |
| Where the proof lives | The server-side web session | Revocable, and a bearer token can never hold one |
| Proof lifetime | 12 hours absolute from the moment the code was entered | Configurable. Does not slide |
| Fresh proof | Code entered within the last 15 minutes | For the short list of dangerous actions below |
| Impersonation | Proof is discarded when identity switches | No dormant admin authority inside another user's session |

### The proof rule

**A request is 2FA-verified only if all of these hold:**

1. It is authenticated by the **`web` session guard** as this user (not by a bearer token).
2. The session holds a proof for **this user ID**.
3. The proof's `factor` matches the user's current factor fingerprint (so re-enrolment **or a password reset or change** kills every old proof, in every browser).
4. The proof is younger than the TTL (or the fresh window, where required).
5. The session driver is not `cookie`.

One class owns this rule. It is enforced in several places, all listed under Enforcement Points. **Any new handler that returns admin data or changes an admin account must call it.**

### Fresh-proof actions (complete list)

`impersonate start`, `trust toggle`, `school-manager grant/revoke`, and for admin-role accounts: `email change`, `password change`, `account deletion`.

Username moderation and approve-all need an ordinary proof only.

---

## Technical Spec

### Dependency (needs approval)

| Package | Purpose |
|---------|---------|
| `pragmarx/google2fa` | TOTP secret generation and code verification |

Not installed. No QR library is needed: the console prints the secret and the admin types it into their authenticator. Fortify is not used.

### Database Schema

```sql
ALTER TABLE users
    ADD COLUMN two_factor_secret TEXT NULL,                    -- encrypted cast
    ADD COLUMN two_factor_recovery_codes TEXT NULL,            -- JSON array of hashes
    ADD COLUMN two_factor_confirmed_at TIMESTAMP NULL,         -- null = not enrolled
    ADD COLUMN two_factor_last_used_step BIGINT UNSIGNED NULL; -- replay protection
```

All four go in `$hidden` on `App\Models\Users\User` and stay out of `$fillable`. The model is serialised into the SPA bootstrap HTML and the password-reset response, so `$hidden` is **non-negotiable**.

```sql
CREATE TABLE admin_action_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id INT UNSIGNED NULL,          -- null = console operator
    action VARCHAR(64) NOT NULL,
    target_user_id INT UNSIGNED NULL,
    meta JSON NULL,                      -- never codes, secrets or passwords
    ip VARCHAR(45) NULL,
    created_at TIMESTAMP NULL,
    INDEX admin_action_logs_admin_created_idx (admin_id, created_at),
    INDEX admin_action_logs_target_idx (target_user_id)
);
```

`admin_verification_logs` cannot be reused (`photo_id` is `NOT NULL`). This table also serves the Users panel audit trail.

### Session proof

```php
// app/Services/Auth/TwoFactorSession.php
TwoFactorSession::confirm(Request $request, User $user): void   // regenerates session ID, writes proof
TwoFactorSession::isConfirmed(Request $request, User $user): bool
TwoFactorSession::isFresh(Request $request, User $user): bool
TwoFactorSession::forget(Request $request): void

// Proof shape
['user_id' => 123, 'factor' => '9f2c…', 'method' => 'totp', 'confirmed_at' => 1765454400]
```

- **`factor`** is a fingerprint of the user's current credentials: `hash('sha256', $user->getRawOriginal('two_factor_secret') . $user->password)`. It changes when the factor is replaced or the password changes, with no extra column. An admin who changes their own password is challenged again on the next admin request.
- **`method`** is `totp` or `recovery`. `isFresh()` requires `totp`, which is how a recovery code is prevented from authorising fresh-proof actions.
- `confirm()` calls `$request->session()->regenerate(true)` before writing the proof, so a session cookie copied before the challenge is useless afterwards. This also rotates the CSRF token; the SPA picks up the new `XSRF-TOKEN` cookie the same way it does after login.

### Configuration

```php
// config/auth.php
'admin_two_factor' => [
    'enforced' => env('ADMIN_2FA_ENFORCED', false), // one flag, read by every enforcement point
    'ttl_minutes' => 720,
    'fresh_minutes' => 15,
],
```

### Console

```bash
php artisan olm:2fa:enroll {email}
```

1. Refuses unless the user holds `admin` or `superadmin`.
2. If already enrolled, asks for confirmation before continuing (this is also the reset).
3. Prints the account label and the new secret, then prompts for a current code.
4. **Nothing is stored until that code is correct.** An existing factor and its recovery codes keep working if the command is aborted or the code is wrong.
5. On success, in one write: stores the encrypted secret, 8 new hashed recovery codes, `two_factor_confirmed_at` and `two_factor_last_used_step`. Prints the recovery codes **once** and writes an audit row (`admin_id = null`, `target_user_id` = the user).

Re-running the command is the only way to replace a factor or get new recovery codes. The fingerprint changes, so every existing proof for that user stops working.

The console consumes the enrolment code, so the first browser challenge must use the **next** code the app shows. When enrolling another admin, read the secret and recovery codes to them over a private channel during the session; do not paste them into chat or email.

### API Endpoints

A sibling route group, **not** nested inside the `admin` group (nesting would require a proof to reach the challenge). Middleware: `auth:web`.

| Method | Route | Action |
|--------|-------|--------|
| GET | `/api/admin/two-factor/status` | `{ required, enrolled, confirmed }` |
| POST | `/api/admin/two-factor/challenge` | Verify `code` or `recovery_code`, write the proof |

`auth:web` admits any signed-in user, so the challenge handler checks **current admin role and enrolment before it looks at the code** (403 `forbidden` / `two_factor_setup_required`). A wrong role never consumes a code or a rate-limit attempt.

No secrets or recovery codes are ever returned over HTTP.

### Verification rules

- Accept the current step and one step either side.
- **Replay:** advance the step with one conditional update, and treat zero rows as a rejected code:
  ```php
  User::whereKey($user->id)
      ->where(fn ($q) => $q->whereNull('two_factor_last_used_step')
          ->orWhere('two_factor_last_used_step', '<', $matchedStep))
      ->update(['two_factor_last_used_step' => $matchedStep]);
  ```
- **Recovery code:** removed from the stored list inside a row lock, then the proof is written. A recovery code gives an ordinary proof, **never a fresh one**. Use is audited and a plain-text notification email is sent in the same request, best effort; a failed email does not undo the consumption.
- **Rate limit:** 5 failed attempts per minute per user ID, one shared budget for TOTP and recovery codes (`RateLimiter`).

### Enforcement Points

| Where | Rule |
|-------|------|
| `IsAdmin` middleware (`/api/admin/*`, `/api/redis-data/*`) | Role + proof. JSON responses, see below |
| `viewHorizon`, `viewPulse` gates | `superadmin` + proof. Remove the email allowlist |
| Horizon's `authorization()` callback | The package allows everyone in `local`. Override it in `HorizonServiceProvider` so that allowance applies only while enforcement is off |
| `ApiSettingsController::update()` with `key = email` | Admin-role accounts: fresh proof |
| `UsersController::details()` when email differs | Admin-role accounts: fresh proof, checked before saving any field |
| `UsersController::changePassword()` | Admin-role accounts: fresh proof, plus the current password |
| `DeleteAccountController` | Admin-role accounts: fresh proof, checked before any cleanup starts |
| `AdminImpersonateController::start()` | Fresh proof |
| `AdminUsersController::trust()`, `toggleSchoolManager()` | Fresh proof |

Because a bearer token can never hold a proof, an admin account changes its email or password and deletes itself **on the web only**.

```
IsAdmin
  → not authenticated ........................ 401 { code: "unauthenticated" }
  → no admin/superadmin role ................. 403 { code: "forbidden" }
  → enforcement off .......................... next
  → not enrolled ............................. 403 { code: "two_factor_setup_required" }
  → proof rule fails ......................... 403 { code: "two_factor_required" }
  → next
```

### Error Responses

| Code | Body `code` | Meaning |
|------|-------------|---------|
| 401 | `unauthenticated` | No session user |
| 403 | `forbidden` | Signed in, no admin role |
| 403 | `two_factor_setup_required` | Admin role, not enrolled — ask the operator to run `olm:2fa:enroll` |
| 403 | `two_factor_required` | No valid proof |
| 403 | `two_factor_fresh_required` | Proof older than the fresh window |
| 422 | — | Wrong code |
| 429 | — | Too many attempts |

### Session and credential lifecycle

| Event | Effect |
|-------|--------|
| Challenge passed | Session ID regenerated, proof written |
| `POST /api/auth/logout` | Already invalidates the session |
| `GET /logout` | **Change:** invalidate the session and regenerate the CSRF token, same as the API logout |
| Password reset or change (admin-role account) | Factor untouched. Every proof in every browser becomes invalid (fingerprint mismatch). On reset, all mobile tokens are revoked |
| `olm:2fa:enroll` re-run | All existing proofs invalid (fingerprint mismatch) |
| Role removed | Admin routes fail on the role check; the factor columns are ignored |

### Impersonation

- **Start:** fresh proof required. Audit row with the real admin and the target. The proof is forgotten before `Auth::login($user)`.
- **While impersonating** (`impersonating_from` in session): the admin is an observer. The `ObserveOnlyWhileImpersonating` middleware on the `api` group refuses every request that is not a read (403 `impersonating`), except stopping the impersonation and logging out. Only the account owner can change the account.
- **Stop:** confirm the stored ID still holds `superadmin`, restore the admin, write an audit row. No proof is restored — the next admin request challenges again.

### Frontend

| Piece | Behaviour |
|-------|-----------|
| Axios response interceptor | On `two_factor_required` / `two_factor_fresh_required`: open the challenge modal once (even if several requests fail together). **No automatic retry.** After success the current page refetches its data; the admin repeats a write action themselves |
| Admin pages on mount | Call `GET /two-factor/status`; if `enrolled && !confirmed`, open the challenge modal before fetching data. This works with enforcement off too, which is how admins test their factor during rollout step 1 |
| Challenge modal | Six-digit input with `autocomplete="one-time-code"`, link to use a recovery code, clear messages for wrong code and 429. Uses the existing modal store. On `two_factor_fresh_required` the recovery-code link is hidden, since a recovery code cannot satisfy it |
| `two_factor_setup_required` | Static message: enrolment is done by the operator |
| Router | New `admin` route middleware on `/admin/*` checking role, so non-admins are redirected instead of seeing an empty shell |
| Store | Clear `users`, `photos` and `stats` on logout and when impersonation starts. Success toasts require an explicit success response |

Horizon and Pulse show their own 403 page. Open `/admin/users` first to complete the challenge; the proof is in the shared session.

### Audit events

`2fa.enrolled`, `2fa.challenge_passed`, `2fa.challenge_failed`, `2fa.recovery_code_used`, `impersonate.start`, `impersonate.stop`, `user.trust_changed`, `user.school_manager_changed`

---

## What to Reuse

| Component | Status | Notes |
|-----------|--------|-------|
| `IsAdmin` middleware | ✅ Extend | Already on every admin route |
| Laravel `RateLimiter` | ✅ Use | Key on user ID. Do not copy the login policy (identifier + IP, skipped locally) |
| Spatie roles on `web` guard | ✅ Use as-is | |
| Laravel `encrypted` cast | ✅ Use as-is | For `two_factor_secret` |
| Existing modal store, `vue-toastification` | ✅ Use as-is | |
| `admin_verification_logs` | ❌ Not reusable | `photo_id` is `NOT NULL` |

## What to Delete

| Target | Reason |
|--------|--------|
| Email allowlist in `HorizonServiceProvider::gate()` | Bypasses the role and would bypass 2FA |
| `viewWebSocketsDashboard` gate in `AuthServiceProvider` | Stale email allowlist; confirm no consumer, then remove |
| `redirect('/')` in `IsAdmin` | API callers need 401/403 JSON |
| Constructor `$this->middleware('admin')` in `AdminUsersController`, `AdminStatsController` | Duplicates the route group |

---

## Migration Path

### Build (one release)
1. ✅ Approve and install `pragmarx/google2fa`
2. ✅ Migration: `users` columns, `admin_action_logs`
3. ✅ `TwoFactorSession`, `olm:2fa:enroll`, status and challenge endpoints, rate limiter
4. ✅ All rows in Enforcement Points, each reading the one config flag
5. ✅ Impersonation rules and audit rows
6. ✅ `GET /logout` invalidates the session; password reset revokes tokens for admin accounts
7. ✅ `IsAdmin` JSON 401/403 (independent of the flag); router `admin` middleware; challenge modal, interceptor, store clearing

### Rollout

Two steps, both operational: enrol every admin by console while enforcement is off, then set `ADMIN_2FA_ENFORCED=true` and refresh the cached config. The session driver must not be `cookie`, and the cache driver must not be `file`.

**Lockout recovery** is `olm:2fa:enroll`, never turning enforcement off.

**Acceptance:** an admin can enrol, open Users, pass one challenge and carry on working; a mobile token cannot open the panel; replacing the factor or resetting the password makes a previously verified browser challenge again.

### Future (not planned)
- 2FA at login for admin accounts. Needs a pending-login state in `LoginController`, deferred token revoke-and-issue in `AuthTokenController`, and a challenge screen in the mobile app
- WebAuthn / passkeys
- `helper` role, once queue access is defined
- Email-change confirmation for all users (confirm the new address before it replaces the old one)

---

## Tests

### Existing tests affected
Redirect assertions for unauthorised access exist in **nine** admin test files (`AdminUsersTest`, `AdminRoleTest`, `AdminImpersonateTest`, `AdminStatsTest`, `AdminQueueTest`, `AdminTrustTest`, `AdminUsernameModerationTest`, `AdminResetTagsTest`, `AdminVerificationTest`). All become 401 / 403 JSON.

Admin tests run with **enforcement on**. A small test helper signs in an enrolled admin and seeds a valid proof, so existing tests change one line each.

### Tests needed
- **Proof rule:** guest 401; non-admin 403; unenrolled admin `two_factor_setup_required`; no proof; expired proof; proof for another user ID; proof with a stale `factor` after re-enrolment; `cookie` session driver rejected
- **Credentials:** admin bearer token only → `401` on `/api/admin/users` (web guard sees no user) and `403` on `/api/redis-data` (Sanctum sees the user, no browser proof); a token cannot call the challenge endpoint
- **Challenge entry:** signed-in non-admin gets 403 and no rate-limit hit; unenrolled admin gets `two_factor_setup_required`
- **Challenge:** valid code writes the proof and changes the session ID; wrong code 422; same code twice rejected; 6th failure in a minute 429 across TOTP and recovery attempts
- **Recovery code:** works once; proof has `method = recovery` and fails `isFresh()` immediately after use
- **Console:** refuses non-admins; wrong confirmation code stores nothing and leaves the old factor and recovery codes working; re-enrol invalidates an existing proof; audit row has null `admin_id`
- **Sensitive changes:** email (both handlers), password and deletion on an admin account need a fresh proof; ordinary users unaffected; token requests rejected; `details()` saves nothing when rejected
- **Lifecycle:** `GET /logout` clears the proof; password reset deletes tokens and invalidates a proof held in a **different** session; a normal write succeeds after the challenge rotates the session
- **Impersonation:** start needs a fresh proof; proof gone after start; blocked changes while impersonating; stop rechecks the role; admin route after stop challenges again
- **Dashboards:** HTTP requests to `/horizon` and `/pulse` with and without proof, including `local` with enforcement on (a gate-only test misses Horizon's `local` allowance)
- **Serialisation:** `two_factor_*` absent from the SPA bootstrap HTML, login, profile and password-reset responses

---

## Open Questions

None. The `helper` role is admitted to no admin page, and the nav no longer shows it admin links.

---

## Related Docs

| Document | Covers |
|----------|--------|
| **Admin.md** | Roles, admin routes, queue and user management |
| **API.md** | Admin endpoints now return 401/403 JSON. |
| **Profile.md** | Settings handlers that gain the fresh-proof rule |
| **Mobile.md** | Admin accounts change email and password on the web only |

---

## Changes after code review (2026-12-11)

- **Dashboards:** Horizon checks proof in its own authorization callback and Pulse runs the `admin` middleware before its gate, so a Spatie permission named after either gate cannot stand in for proof.
- **Challenge:** refused with 500 `session_unsupported` on the `cookie` session driver, before any code is verified or consumed. The attempt is counted before verification, so overlapping failures cannot exceed the limit. The TOTP step update also matches the stored secret, so a challenge racing a re-enrolment cannot advance the new factor's counter.
- **Fresh check:** an unenrolled admin gets `two_factor_setup_required`, not `two_factor_fresh_required`. A proof with a negative age (clock moved back) is rejected.
- **SPA login** returns `user.roles` (names only), so the admin route guard works without a page refresh.
- **Frontend:** a `two_factor_required` or `two_factor_setup_required` denial resets the admin store, so data loaded earlier is not left on screen. The first prompt stands while it is open. A recovery code is never submitted to a fresh prompt. After an ordinary challenge the page reloads; after a fresh one the admin repeats the action. The route guard's status call only serves the enforcement-off rehearsal.
- **Audit:** school-manager changes are logged after the role change; enrolment saves the factor and its audit row in one transaction. `user.username_changed` is an extra audit event. Password reset revokes every Sanctum token for admin-role accounts.

### Second review pass (2026-12-11)

- **Pulse** lists the middleware by class name (`IsAdmin::class.':superadmin'`), so Livewire re-applies it on dashboard updates; an alias is not matched. `IsAdmin` takes an optional role argument.
- **Horizon and Pulse** check the `superadmin` role and proof outside their gates, so no permission grant can widen either.
- **Challenge limiter:** the value returned by the increment decides admission. This is atomic on Redis, Memcached and database caches; the `file` cache increment is not, so production must not use `file` for cache.
- **Frontend:** the admin store is also reset on `unauthenticated` and `forbidden`. The Redis page clears its data on any failed fetch and no longer logs responses to the console.
