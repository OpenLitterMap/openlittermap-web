# Admin Two-Factor Authentication

## Overview

Admin accounts can read every user's email, and superadmins can change trust and roles and view the site as another user. An admin therefore proves a second factor, a code from an authenticator app, before any admin data is returned or any admin action is accepted.

With enforcement enabled, an admin signs in as normal and is asked for a code when an admin page first requests protected data. Ordinary users and the mobile app never see it.

All of the logic is in one class, `App\Services\Auth\AdminTwoFactor`.

---

## How it works

| Topic | Rule |
|-------|------|
| Who needs it | Anyone who currently holds `admin` or `superadmin` |
| Factor | TOTP, 6 digits, 30-second step (`pragmarx/google2fa`) |
| Enrolment | Console only: `php artisan olm:2fa:enroll {email}` |
| Proof | Stored in the server-side web session after a correct code |
| Lifetime | 12 hours from when the code was entered (`ttl_minutes`). It does not slide |
| Levels | One. The same proof covers every admin page and action |
| Recovery | Re-run the enrol command. There are no recovery codes |

### When a request counts as verified

All of these must hold:

1. The request is signed in through the `web` session guard. A bearer token can never hold a proof.
2. The session holds a proof for this user.
3. The proof's fingerprint matches the user's current secret and password. Replacing the authenticator or changing the password ends every proof in every browser.
4. The proof is younger than 12 hours.
5. The session driver is not `cookie`.

### Configuration

| `APP_ENV` | Default | Effect of `ADMIN_2FA_ENFORCED` |
|---|---|---|
| `production` or unset | On | Always on, even if set to `false` |
| `local` | Off | Set to `true` to test 2FA locally |
| Other environments | On | Set to `false` to disable enforcement |

Roles are always checked. Enrol every admin before deploying to production. Build the configuration cache in the target environment and rebuild it after changing settings.

The session driver must not be `cookie`, and the cache driver must not be `file` (the attempt limiter needs an atomic increment).

---

## Enrolling

```bash
php artisan olm:2fa:enroll {email}
```

1. Refuses accounts without an admin role.
2. If the account is already enrolled, asks before replacing its authenticator.
3. Prints a secret. Add it to an authenticator app as a time-based key.
4. Asks for the current code. Nothing is saved until that code is correct, so an existing authenticator keeps working if the command is abandoned.

The command uses up the code typed into it, so the first browser prompt needs the next code the app shows.

If an authenticator is lost, run the command again. That is also the fix for a lockout; do not turn enforcement off.

---

## Endpoints

Both sit outside the `admin` route group, under `auth:web`, because an admin must be able to reach them before they have a proof.

| Method | Route | Returns |
|--------|-------|---------|
| GET | `/api/admin/two-factor/status` | `{ required, enrolled, confirmed }` |
| POST | `/api/admin/two-factor/challenge` | Checks `code`; on success writes the proof |

The challenge checks the admin role and enrolment before it looks at the code. It allows 5 attempts a minute per user. After 10 wrong codes within an hour the challenge is closed for that user until the hour is up, and a `2fa.locked_out` row is written to the action log; a correct code clears the count. Each code works once.

A correct code regenerates the session ID, so a session cookie copied earlier stops working.

### Responses

| Status | `code` | Meaning |
|--------|--------|---------|
| 401 | `unauthenticated` | Not signed in |
| 403 | `forbidden` | No admin role |
| 403 | `role_required` | Admin, but the route needs `superadmin` |
| 403 | `two_factor_setup_required` | Admin role, not enrolled |
| 403 | `two_factor_required` | No valid proof |
| 403 | `impersonating` | A change was attempted while viewing as another user |
| 422 | | Wrong code |
| 429 | | Too many attempts this minute, or locked after 10 wrong codes in an hour |
| 500 | `session_unsupported` | The session driver is `cookie` |

---

## Where it is enforced

| Where | Rule |
|-------|------|
| `IsAdmin` middleware (`/api/admin/*`, `/api/redis-data/*`) | Role, then proof. `admin:superadmin` restricts a route to superadmins |
| Horizon and Pulse | `superadmin` in every environment, including local. When enforcement is on, open an admin page first to enter the code |
| An admin changing their own email or password, or deleting their account | `AdminTwoFactor::protectAdminAccount()`: proof as well as the password |

Because a token cannot hold a proof, an admin account makes those three changes on the web only. Accounts without an admin role are not affected.

Any new handler that returns admin data must sit behind `IsAdmin`.

---

## Impersonation

- **Start:** superadmin only. The admin's proof is dropped before the session switches to the other user.
- **During:** view only. `ObserveOnlyWhileImpersonating` refuses every request that is not a read, except stopping and logging out. The member's data export (`GET /api/user/profile/download`) is refused too: it is a GET, but it queues a file and sends an email. If stopping fails part-way, the session stays view only.
- **Stop:** the original account is restored if it is still a superadmin; otherwise the session is signed out. The next admin request asks for a code again.

---

## Frontend

- With enforcement off, even enrolled admins can open admin pages without a prompt.
- With enforcement on, `bootstrap.js` watches for `two_factor_required` and `two_factor_setup_required`, clears the admin store and opens the prompt (`Modal/Auth/TwoFactor.vue`).
- After a successful required challenge the review queue reloads the current page of photos and location options while retaining filters and drafts. Other admin pages reload in full. The reviewer must submit a refused action again.
- Guests and non-admins opening `/admin` or an admin page go straight to `/` without a login prompt. Admins and superadmins can load the queue before completing the required challenge. The API checks their proof before returning protected data.

### Logout and impersonation across tabs

The app, Horizon and Pulse load `/js/session-sync.js`. When logout succeeds or impersonation starts or stops, other tabs on the same origin hide their contents and return home to load the current identity. The tab that stops impersonation returns to `/admin/users`. Only the initiating tab submits the request.

Each app tab clears the previous user, admin stores and unsaved review drafts and unmounts its current view. The user store ignores late authentication and profile responses from a previous session, even when the same account signs back in.

Logout and impersonation both trigger `olm:session-ended`. Only the initiating tab sends a signal over BroadcastChannel and writes a timestamp to local storage. Pages restored from the browser's back-forward cache check the timestamp for missed changes. The signal contains no account data or credentials. Laravel handles session changes independently of these browser notifications.

---

## Audit log

`admin_action_logs` records who did what, to whom, and when. It never stores codes, secrets or passwords.

Events: `2fa.enrolled`, `2fa.challenge_passed`, `2fa.challenge_failed`, `impersonate.start`, `impersonate.stop`, `user.trust_changed`, `user.school_manager_changed`, `user.username_changed`, `user.username_reviewed`, `user.photos_approved`.

A row with no `admin_id` was written from the console.

---

## Database

Three columns on `users`, all hidden from serialisation and not fillable:

| Column | Purpose |
|--------|---------|
| `two_factor_secret` | Encrypted secret |
| `two_factor_confirmed_at` | Null means not enrolled |
| `two_factor_last_used_step` | Stops a code being used twice |

---

## Tests

`tests/Feature/Admin/AdminTwoFactorTest.php` covers the proof rule, the challenge, the console command, account protection and the dashboards. `AdminImpersonateTest.php` covers impersonation.

Admin feature tests sign in with `actingAsAdmin($user)`, which seeds a valid proof.

---

## Related docs

| Document | Covers |
|----------|--------|
| **Admin.md** | Roles, admin routes, the review queue |
| **AdminUsersPanel.md** | The Users page |
| **API.md** | Request and response shapes |
