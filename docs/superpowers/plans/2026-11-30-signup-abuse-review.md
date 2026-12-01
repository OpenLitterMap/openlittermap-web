# Stop automated signups — revised implementation plan

> **For agentic workers:** After approval, use `superpowers:executing-plans` or `superpowers:subagent-driven-development`. Track implementation with the checkboxes below.

**Goal** — Stop the reported 50–100 fake accounts a day while giving genuine web and mobile users a working signup path. Existing accounts belong to a separate cleanup decision.

**Architecture** — Require a server-verified reCAPTCHA before account creation on both public registration aliases. Use the existing mobile-friendly web signup for people joining from the app. Keep login and the existing successful registration response contract.

**Stack** — Laravel, Sanctum, Vue 3, the installed reCAPTCHA v2 packages, and the companion React Native app.

**Spec for review** — The two-phase request and [Claude’s original proposal](2026-11-30-stop-fake-account-signups.md). This document proposes a replacement for its route split and daily ceilings.

## What changes the decision

| Finding | Evidence and consequence |
|---|---|
| Current mobile and web clients use the same route. | The web store posts to `/api/auth/register`. The mobile checkout (7.11.3, commit `a7d0475`) and tag `v7.7.3` post email and password there too. Both backend aliases use the same controller. Claude’s web-only rule would reject signup from these app versions on the first attempt. Installed production versions still need a device check. |
| The suggested mobile fallback would be invisible. | The mobile reducer replaces every 429 with “Too many attempts. Please wait a minute and try again.” For other responses it can show the API’s top-level message. Use a distinct challenge-required response and verify the actual screen on devices. |
| The web widget needs a working loader. | `resources/js/app.js` never installs the Vue reCAPTCHA plugin. Installed version 2.1.0 reads injected options on mount. Its script-load error handler also emits no component error event. A server rule plus a widget reset would leave some people with a permanently disabled form. |
| The account signature is suggestive. | The controller explicitly creates every new account with a null name. The web form lets people edit the generated username. The September report describes a cluster. Its fields alone establish neither the client used nor who owns the mailbox. Treat the current volume as reported and the email-abuse motive as unconfirmed. |
| The proposed ceilings can deny genuine signups and still exceed their limits. | A worldwide allocation of 15 can be exhausted before a genuine user arrives. A hard daily limit of 20 also blocks a classroom on shared Wi-Fi. Checking a counter before insertion and incrementing it afterwards allows concurrent requests to exceed either ceiling. The draft also disables its global ceiling whenever CAPTCHA enforcement is switched off. |

Claude correctly identified the missing server check, the generic API throttle, the wildcard proxy trust setting and the missing suppression lookup in the welcome-mail path. Commit `debef228` removed a line that was **already** commented out. The current gap is verifiable independently of when it began.

## Decision for review

**Recommend browser-based account creation for mobile during containment.** Existing app versions would show the signup address. A small app update would open the system browser directly from “Create account.” Users would return to the app and sign in with their usual credentials. This adds one sign-in for new mobile users and allows both endpoints to enforce the same rule. Existing users can continue to sign in directly.

If uninterrupted account creation inside the app is essential, ship a challenge-capable app flow first and schedule enforcement once the supported builds can use it. During that interval the existing tokenless flow remains exposed. Throttling can reduce the volume during the transition. A daily allowance cannot establish that the wave has stopped.

## Phase 1 — prevent new fake registrations

### 1. Establish the baseline and validate deployment assumptions

**First production observations, 30 November.** The operator identified two fake registrations 21 minutes 11 seconds apart. The access-log excerpts show two different addresses. Both user agents include `Safari/419.3` and `Arora/`, while the claimed OS, locale, WebKit and Arora versions differ. The excerpts omit the route and timezone offset. A shared client-string template is a plausible explanation. Use the paired strings as a lead when reviewing the rest of the wave.

- [ ] Over the period covered by the new site log, count successful registrations by route, the subset containing both strings in the user-agent field, and distinct logged addresses in that subset. Match these requests back to account creation times. Record the proportion of independently reviewed fake accounts with the marker and how often the marker appears on known genuine signups. Two samples alone are insufficient to justify blocking or deletion.
- [ ] **Investigate the source IP first**, while recent access logs are still retained. Choose the most recent complete 24-hour UTC interval with a reported wave. Extend to three days if the logs cover them. The registration controller writes no client address to the account. Use these two read-only extracts from the same interval:

  | Source | Minimum fields |
  |---|---|
  | Production users table | Account ID, creation timestamp, and a candidate flag for currently unverified accounts with null name and a ten-character alphanumeric username. Include other signups for comparison. Emails and usernames can stay on the server. |
  | Production site access logs, including rotations or CDN logs as necessary | Timestamp with offset, route, HTTP status, trusted client IP and request duration or request ID if already logged. Select POST requests to the two registration aliases. Start with HTTP 200, the controller’s success status. Inspect unmatched creation times separately because a request can fail after inserting the account. |

- [ ] Verify which access-log field identifies the client from the actual ingress configuration. A proxy peer or an untrusted forwarded header cannot support attribution. Normalize timestamps to UTC, confirm the database timezone, and account for nginx logging at request completion. Match against the measured request duration or a small documented clock tolerance. Mark multiple plausible matches ambiguous. Keep unmatched accounts in the denominator.
- [ ] Produce a restricted incident summary with the window, candidate count, uniquely matched count, ambiguous/unmatched counts, and each leading address’s share of matched candidates and ordinary signups. Check whether the pattern recurs on another day. Record one dominant IP, several sources, or insufficient evidence according to those results. Keep exact IPs in the private incident record and aggregate counts in this tracked plan. This step authorizes investigation only.
- [ ] Compare the intervals between signups, route, HTTP status, user-agent string and surrounding request sequence for each leading source. Compare against ordinary traffic in the same window and against a known web and native signup. Use a request ID for exact joins only if it exists in both records. If addresses rotate, record whether the same sequence and cadence recur across the addresses and whether they share a network provider. Client headers, provider and timing each have legitimate shared uses.
- [ ] Compare later verification, onboarding, uploads, team activity and retained Sanctum token usage across candidate and ordinary accounts of the same age. Both web and mobile registrations receive a token named `mobile`. A populated `last_used_at` shows later bearer-token use, while a null value is compatible with ordinary browser-session use. Treat SES bounces and complaints as evidence of mail impact. The recipient address does not identify who submitted the form.
- [ ] Use the existing production logs and read-only database access to compare the last seven complete days with the preceding three weeks. Count POSTs by route and status, successful creations by day, accounts matching the reported pattern, and how many later verify or contribute. Include event days when estimating shared-network bursts. Label the unmatched cohort “other signups” and keep unknown clients unattributed. Use existing SES bounce and complaint figures to assess mail impact.
- [ ] Record the signup and login experience on supported iOS and Android builds, including an older build. Inspect the actual CDN/load balancer, origin ingress rules, nginx real-IP/FastCGI settings and Laravel’s observed client address. Log address distributions alone cannot establish the proxy topology. Keep findings aggregated, without copying emails, tokens or IPs into the report.
- [ ] Confirm the production v2 public key, allowed hostname and private key pairing through deployment configuration and a staging solve. Record the cache store and whether all application workers share it before relying on a signup-specific throttle. The repository defaults to file cache.

### 2. Make web signup work through a challenge and a retry

**Files** — `config/auth.php`, `config/captcha.php`, `.env.example`, `resources/views/app.blade.php`, `resources/js/app.js`, `resources/js/views/Account/CreateAccount.vue`, `resources/js/stores/user/requests.js`, `resources/js/langs/en.json`.

- [ ] Reproduce the current key-enabled widget mount and blocked-script cases in a browser. Use Laravel’s existing SPA bootstrap to expose only the public site key and signup mode. Install the plugin with that key. Remove the fallback key and independent build-time switch from the signup form. Keep the private key server-side.
- [ ] Support three deployment modes: **off** for initial compatibility, **preview** to exercise the widget with backend verification of submitted tokens while older clients still work, and **enforced** for required proof on both aliases. A missing key in either active mode is a deployment error. Preview still admits requests without proof and is temporary.
- [ ] Verify on desktop and a phone that the form renders, supports keyboard submission, clears expired tokens, resets the correct widget after rejection, keeps input values, and surfaces a retry action when the script never loads. Use widget readiness with a bounded timeout. In active modes guard the submit handler as well as the button. Show the actionable server message for throttling or provider unavailability.
- [ ] Run `npm run build` and complete a real staging signup and duplicate-email retry. A token expires after two minutes and is single-use. [Google verification contract](https://developers.google.com/recaptcha/docs/verify)

### 3. Enforce one registration policy before side effects

**Files** — `routes/api.php`, `app/Http/Controllers/Auth/RegisterController.php`, `app/Providers/RouteServiceProvider.php`, `tests/Feature/Auth/RegisterAbuseProtectionTest.php`. Adjust `app/Http/Middleware/TrustProxies.php` and deployment config only where the verified topology requires it.

- [ ] First write feature tests for both aliases covering missing, malformed, invalid, expired, reused and valid proof. In enforced mode a challenge rejection must leave the user and token tables untouched, keep the caller a guest, dispatch neither signup event, and queue no welcome mail. A valid signup must preserve its 200, enriched profile, web session and usable Sanctum token. Explicitly exercise the deployed mode alongside the existing compatibility tests.
- [ ] Apply identical mode handling in the shared controller. Validate ordinary fields and the token’s type before calling the verifier. Return 422 with an error on `g-recaptcha-response` and the top-level message “Create your account at https://openlittermap.com/signup, then sign in to the app.” for missing proof in enforced mode. Give the web form a fresh challenge for rejected proof. Give provider timeouts a bounded wait and a retryable 503 with no account creation. Preserve existing email and password validation errors.
- [ ] Keep attempt throttling independent of the challenge switch. Add a shared signup-only burst limit across aliases, with a threshold chosen from the measured peak for legitimate shared networks. Use 429 with an accurate `Retry-After`. Test requests sharing a trusted client address, separate networks, and legitimate event traffic. Verify trusted proxy chains, direct connections and HTTPS URL generation before changing global proxy settings. Keep limiter keys short-lived and use aggregate diagnostics.
- [ ] Record aggregate counts by alias, mode and outcome at the registration decision and after creation. Distinguish accepted with proof, accepted without proof, rejected challenge, provider failure and throttled. Reconcile accepted totals with new rows so a zero count for tokenless success is meaningful. Omit request bodies and identifying fields.
- [ ] In the existing welcome-mail branch, consult `EmailSuppression` using `EmailAddress::normalize`. Test that an accepted mixed-case suppressed address creates the account without queuing the welcome email, and an eligible unsuppressed one queues exactly one. This protects already-known addresses. The challenge is what prevents mail to newly targeted addresses. Retain the current verification link for eligible recipients.
- [ ] Run `php artisan test --compact tests/Feature/Auth` and `php artisan test --compact tests/Feature/Signup` against isolated test services. Run the full suite if global proxy handling changes. Exercise provider failure, recovery and cross-request token reuse in staging.

### 4. Roll out with a usable mobile path and measure the result

**Files** — Web `readme/API.md`, `readme/Mobile.md`, `readme/Setup.md`, `readme/Email.md`. Companion app `screens/auth/authComponents/SignupForm.js` and its auth tests for the browser handoff.

- [ ] In preview, verify the web form and both API aliases, plus login on iOS and Android. In staging enforcement, check that a supported older app visibly displays the full signup address and that a person can finish signup in the browser, return to the app and sign in. Give the updated app a direct “Create account” link to `/signup`. Never pass credentials or tokens in that URL.
- [ ] Enable enforcement only after the fallback works on supported builds and the mobile tradeoff is approved. Refresh Laravel’s config cache on each instance and smoke-test through the public entry points. If legitimate onboarding fails, restore preview, refresh caches and verify recovery on web and mobile. If the widget itself caused the outage, use off mode. Both rollback modes reopen tokenless signup. Keep burst limits, suppression and monitoring active while repairing it.
- [ ] Check the first hour and daily for seven days. The acceptance criteria are zero accepted tokenless registrations in enforced mode across both aliases, a sustained drop in reviewed suspicious creations from the reported 50–100/day, and successful real-user onboarding on both platforms. Compare accepted signups, subsequent verification or contribution, challenge failures, 429/503 counts and SES outcomes against the baseline. Keep cohort measures separate from confirmed abuse. Investigate continued suspicious creations with valid proof or a drop in genuine completions before declaring success.

## Phase 2 — separate cleanup proposal after prevention is verified

Prepare a read-only candidate manifest of account IDs with reasons. Bound it to the confirmed wave dates. Review samples and exclude ambiguous cases, verified users, contributors, team members or owners, payers, subscribers, privileged users and accounts with later genuine activity. Include counts and false positives in the approval request. A ten-character username and an unused account can both belong to a real person.

The later deletion plan should define a recoverable backup, a reviewed fixed set of IDs, a fresh eligibility check at execution, and an audit of database, Sanctum and Redis cleanup. The self-service deletion controller requires an authenticated user and password, changes related records, and performs cleanup in multiple stages. Review its underlying operations before reuse in a batch. Preserve address-level suppressions and rely on actual deliverability evidence for new ones. Authorize deletion separately after reviewing the dry run.
