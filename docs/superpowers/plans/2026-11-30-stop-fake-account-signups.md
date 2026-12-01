# Stop Fake Account Signups — Plan

**Status:** proposal for final review, 30 November 2026. No code written. Two decisions are open (section 9).
**For whoever builds it:** work test-first, one work item per commit. The test cases are listed under each item; write them before the code.

## 1. The problem

Anyone can create an account with one anonymous request. The server asks for an email and a password and nothing else. It then emails whatever address was typed.

An automated campaign is using this dozens of times a day. Production logs from 30 November and 1 December show:

- Where the full sequence was examined (two signups), it loaded the real signup page and submitted the form within seconds.
- Every successful signup in the first 11 hours claimed an obsolete desktop browser (Arora, BonEcho, Camino, Internet Explorer 5.5 to 8, AOL).
- Each came from a different address, nearly all in three small ranges on unrelated networks. Blocking addresses is not a fix, and a firewall block would also cut off ordinary visitors in those ranges.
- The accounts reported as fake are unverified, have no name and a random 10-character username. That they use other people's addresses and never return is the working assumption; it has not been checked account by account.

## 2. The principle

**The server cannot tell the real mobile app from a script.** Anything the app sends, a script can send. A user agent, a header, a secret baked into the app: all of them can be copied.

So there is only one rule that actually closes the door:

> **No account is created unless the request carries proof that a person is present, and the server checks that proof itself.**

The proof is a reCAPTCHA token. The server verifies it with Google before creating the account or sending any email. This rule is the same for the web form, the mobile app, and anything calling the API directly. There are no exemptions, because any exemption is the door the bot will use next.

## 3. What that means for each client

| Client | How it gets a token | Result |
|---|---|---|
| **Web** | The reCAPTCHA checkbox on the signup form | Works as now, with one extra tick |
| **Mobile app, today's version** | It cannot | Signup in the app is refused with a message: "Create your account at openlittermap.com/signup, then sign in to the app." Sign-in is unaffected |
| **Mobile app, next version** | Shows the same reCAPTCHA inside the app before submitting (Item 6) | In-app signup works again |
| **Script calling the API** | It cannot, unless it pays a solving service | Refused |

Existing users are not affected on either platform. Only creating a new account changes.

## 4. What about the API

The API is protected by the same rule, in three parts.

**Signup.** Both register routes (`/api/auth/register` and `/api/register`) run the same code and get the same rule. No token, no account.

**Everything behind a login.** Uploading, tagging, teams and settings all need an account. Once accounts need a person, so does everything behind them.

**The other anonymous endpoints.** These were checked on 30 November:

| Endpoint | Today | Change |
|---|---|---|
| Contact form | Already has a server-checked captcha | None |
| Newsletter subscribe (`POST /subscribe`) | **No protection.** Anyone can add any address to the mailing list | Same captcha rule |
| Password reset request | Only emails people who have an account, at most once a minute each. Low risk | Also limit to 3 an hour per account. Low priority |
| Login, token | Already limited per account and address | None |

**Rate limits that can't be dodged.** Laravel currently trusts the `X-Forwarded-For` header from anyone, so a script can claim a new address on every request. The server appears to have no proxy in front of it, in which case that header must be ignored. Item 5 confirms this before changing anything.

## 5. The work

Items 1–3 are the fix. Items 4 and 5 are independent hardening and can ship separately. Item 6 is the mobile app.

### Item 1 — Stopgap: refuse obsolete browsers (ship first, alone)

Refuse signup when the user agent is an obsolete desktop browser. Every successful signup logged between 30 November 20:35 and 1 December 07:50 UTC matches; current browsers, the mobile app and UC Browser on Android do not. It applies to the two signup routes only, never to login, uploads or browsing.

- **Files:** `config/auth.php` (new `signup.blocked_user_agents` pattern), `app/Http/Controllers/Auth/RegisterController.php`
- **Pattern:** `/\((Windows|X11|Macintosh); U;|Gecko\/200\d|MSIE [1-9]\.|MSIE 10\.|AOL \d/i`
- **Response:** 422 with the text "We could not create your account. Please update your browser and try again." in both `message` and `errors.general[0]`. The web form today reads only `errors` on a 422 and already displays `errors.general[0]`; the mobile app reads `message`. Sending both means a real user caught by the rule sees why, from the first deploy, with no frontend change.
- **Tests:** a sample of the logged bot user agents (Arora, BonEcho, Camino, `MSIE 5.5; AOL 4.0`, `MSIE 8.0 ... Acoo Browser`, Cheshire) are refused on both routes, with the text present in `message` and in `errors.general[0]`, and no user or email is created; current Chrome, Firefox, Safari, IE 11, UC Browser on Android, `okhttp`, and an empty user agent are accepted.
- **Logging:** each refusal writes `signup.blocked` with reason `user_agent`, so matches can be counted.
- **Check by hand after deploy:** set a browser's user agent to one of the logged strings, submit the web form, and confirm the message appears above the form.
- **Rollback:** set `SIGNUP_BLOCKED_USER_AGENTS` to an empty value.
- **Limit:** the operator can defeat this by changing one setting. It buys days, not a fix. The pattern is deliberately broad (it also matches Internet Explorer 10 and AOL's old browser); none of those can run this site's JavaScript, so no working browser is refused.

### Item 2 — The rule: verified captcha on every signup

- **Files:** `config/auth.php` (`signup.captcha_mode`, `signup.captcha_hostnames`), `RegisterController.php`, `tests/Feature/Auth/RegisterAbuseProtectionTest.php`, and one new class, `app/Services/RecaptchaVerifier.php`
- **Modes,** set by `SIGNUP_CAPTCHA_MODE`:

| Mode | Behaviour |
|---|---|
| `off` | Token ignored. For local development and tests |
| `report` | Nobody is refused. Every signup is logged as one of: token missing, valid, invalid, or Google unreachable. For rollout |
| `enforce` | Token required and must be valid, on both routes |

- **Refusal in `enforce`:** 422, error on `g-recaptcha-response` only (as built: a `general` error would show the "create your account on the website" text to someone already on the website), and top-level `message`: "Create your account at https://openlittermap.com/signup, then sign in to the app." The web form shows its own "Please complete the reCAPTCHA" text for that field; the current mobile app shows the top-level message (checked in its code: it shows `message` on any error except 429).
- **Order:** check username, email and password first with the existing inline rules, so a typo in the email does not waste a token. Then verify the token once, before the user is created. No Form Request class; the three modes read more plainly in the controller.
- **Verification:** a small `RecaptchaVerifier` service that calls Google's `siteverify` with Laravel's HTTP client (2 seconds to connect, 5 in total) and returns one of three results: valid, invalid, or unavailable. It does not use the installed `anhskohbo/no-captcha` rule for signup, for three reasons checked in the installed code (v3.8.0):
  - It reduces Google's answer to true or false, so "bad token" and "Google broken" cannot be told apart, and this plan needs both.
  - It sends the visitor's IP address to Google. That field is optional; the new service leaves it out.
  - It does not check which site the token was issued for.
  
  The contact form keeps using the package unchanged.
- **Outcomes in `enforce`.** Google reports ordinary token failures and operational failures through the same `error-codes` field, so the service sorts them by code:

| Google's answer | Result | Signup behaviour |
|---|---|---|
| `success: true`, hostname in `signup.captcha_hostnames` (default: the host of `APP_URL`), no error code | Valid | Continue |
| No token sent (refused locally, Google is not called); `missing-input-response`, `invalid-input-response` or `timeout-or-duplicate` (expired or already used); hostname not in the list | Invalid | **422.** The form offers a fresh challenge |
| Timeout or connection failure; non-200 or unreadable reply; `missing-input-secret`, `invalid-input-secret`, `bad-request`; a quota error; any code not listed above | Unavailable | **503.** Create nothing, log the reason. `message`: "We could not verify you right now. Please try again in a moment." |

  An operational code wins over `success: true`: Google documents that a migrated key over its free quota can answer success together with a quota error. The v2 checkbox has no score, so there is no threshold to tune. A token is single-use, so the service never retries.
- **Rollback:** set `SIGNUP_CAPTCHA_MODE` to `report` or `off`. This does not undo Items 1, 4 or 5; each has its own.
- **Tests:** in `enforce`, both routes refuse a missing token and an invalid token, with no user, no token row and no email created; a valid token succeeds and the response shape is unchanged; a bad email is reported without calling Google; Google timing out, answering with a bad-secret error, an unknown error code, or `success: true` with a quota error each gives 503 and creates nothing; `timeout-or-duplicate` gives 422, not 503; a token for another hostname is refused with 422; a missing token is refused without calling Google; the request to Google carries no IP address; `report` never refuses and logs each of the four outcomes; `off` ignores the token. The existing register tests pass unchanged in `off`.

### Item 3 — Make the web widget work

Today the widget is imported but the plugin is never installed, and the frontend and backend read their keys from different settings.

- **Files:** `resources/views/app.blade.php`, `resources/js/app.js`, `resources/js/views/Account/CreateAccount.vue`, `resources/js/stores/user/requests.js`, `resources/js/langs/en.json`
- **Changes:** the page receives the site key from the server (the same pair the server verifies with, so they cannot drift apart); the page also receives the mode; install the `vue3-recaptcha-v2` plugin with that site key; keep `@loadCallback` as the token event (checked in the installed v2.1.0 source: it is the success callback, and `widgetId` means the widget has drawn); in `enforce` the form cannot be submitted without a token, and in `report` it can, so that a widget that fails to load is recorded by the server instead of silently stopping a real user; after any failed submit the widget resets and the typed values are kept; if reCAPTCHA cannot load, say so and offer a retry (in `enforce` the form stays blocked; in `report` it can still be submitted). The package swallows a failed script load without telling the form, so the form detects it itself: no `widgetId` within 10 seconds counts as failed to load; show the server's message on a refusal.
- **Verified by hand** (the project has no JavaScript tests): signup succeeds; a duplicate email shows the error and a fresh widget; with Google blocked, in `enforce` the form cannot be submitted, including with the Enter key, and in `report` it can and the server logs "token missing"; on a phone browser the page works, because this is where app users are sent. Two checks for the load-failure handling: with Google's script delayed past 10 seconds and then allowed, the warning clears when the widget arrives (a widget ID of `0` counts as arrived); with the script blocked entirely, Retry redraws the widget and the typed fields are kept.

### Item 4 — The other anonymous endpoints (independent of Items 1–3)

- **Newsletter subscribe:** require the same verified token (`app/Http/Controllers/SubscribersController.php`) and add the widget to the subscribe form (the request is made from `resources/js/stores/subscriber/`; find the component that calls it). Same three modes.
- **Password reset request:** low priority. It already resolves the login to an account, gives the same reply either way, and Laravel allows one reset email per account per 60 seconds (`config/auth.php`, `throttle`). That still permits many emails a day to one person; add a limit of 3 an hour per target account (`routes/api.php:153`).
- **Welcome email:** do not send it to an address on the suppression list (`RegisterController.php:62-64`, using `EmailSuppression` and `EmailAddress::normalize`).
- **Tests:** subscribe refuses a missing or invalid token and stores nothing; a fourth reset request for one email within an hour is refused whatever address it comes from; a suppressed address gets an account and no email.

### Item 5 — Rate limits that hold (independent of Items 1–3)

- **First:** read the production nginx and FastCGI configuration to confirm which address PHP receives as the client. A DNS lookup showing one server is supporting evidence, not proof. Change the middleware only once that is known.
- **Files:** `app/Http/Middleware/TrustProxies.php`, `config/app.php`, `app/Providers/RouteServiceProvider.php`, `routes/api.php:151-152`
- **Changes:** trust proxy headers only from addresses listed in `TRUSTED_PROXIES`, default none; add a signup limit of 10 attempts a minute per address on both routes.
- **Tests:** a forged `X-Forwarded-For` header does not reset the limit; the eleventh attempt in a minute gets 429.
- **After deploy:** confirm the app still sees the real client address and that links in emails still start with `https://`. If either is wrong, revert this item and re-examine the server configuration.
- **Rollback:** the two changes roll back separately. Proxy trust: set `TRUSTED_PROXIES=*`. Signup limit: raise `SIGNUP_ATTEMPTS_PER_MINUTE` (a config value, so a school event can be given room without a deploy).

### Item 6 — Mobile app: add reCAPTCHA to in-app signup (separate repository, separate release)

The app can show a reCAPTCHA and send the token like the web form does. There are two ways.

| | A. The web checkbox in an embedded web view | B. Google's native mobile SDK |
|---|---|---|
| What the user sees | The same "I'm not a robot" box, in a small panel in the signup screen | Usually nothing; Google scores the device silently |
| Server change | None. Same token field, same key, same check as the web | A second verification path, against Google's reCAPTCHA Enterprise API |
| Setup | Add `react-native-webview` to the app (it has no web view today) and a small page on openlittermap.com that renders the widget and hands the token to the app | A Google Cloud project, new keys for iOS and Android, a new native dependency |
| Recommended | **Yes** | Only if the checkbox proves too easy to solve |

With option A the app sends `g-recaptcha-response` alongside the email and password, and Item 2 accepts it like any web signup. The small widget page is built in this repository; the rest is in the app's.

- **Old app versions** cannot be changed. Anyone still on one sees the "create your account on the website" message until they update. So the detour shrinks as people update, and never applies to anyone on the new version.
- **Quicker interim option:** the "Create account" button opens `openlittermap.com/signup` in the phone's browser. It needs no new dependency and can ship first.
- **Not scoped yet.** The app's signup code has been read (React Native 0.84, version 7.11.3). The change has not been planned in detail, and option A has not been tried on a device.

## 6. Rollout

1. **Ship Item 1** on its own, on both routes. Count refusals, and for 24 hours look at every new account. If refusals appear and suspicious accounts stop, it is working.
2. **Build Items 2 and 3.** With the variable unset, the mode is `enforce` in production and `off` elsewhere (decided 1 December). Production must set `SIGNUP_CAPTCHA_MODE=report` (or `off`) before this deploys, or enforcement starts with the deploy and steps 3–4 are skipped.
3. **Switch to `report`.** The widget appears and nobody is refused. A missing token here can mean the app, a web visitor who skipped the box, or a widget that failed to load, so the log gives an estimate, not a verdict.
4. **Pass these checks.** They are the gate for enforcement, not a number of quiet days:
   - A known web signup completes and is logged as "valid".
   - The detour works end to end on a released iOS build and a released Android build against a backend in `enforce`: see the message, reach `/signup` on the phone, create the account, return to the app, sign in. There is no staging server today, so this needs either a temporary one or a short, announced window of `enforce` on production.
   - Switching back to `report` has been rehearsed, including `php artisan config:cache`.
5. **Enforce,** at the point chosen below.
6. **Mobile update.**

**When to enforce (proposed answer to Decision 1):**

- **If Item 1 contains the wave:** use the time to release the mobile browser hand-off first, then enforce. Nobody on the new app version meets a dead end.
- **If suspicious accounts continue after Item 1:** enforce on both routes as soon as the checks in step 4 pass, and ship the mobile hand-off after.

Items 4 and 5 ship whenever convenient. Each change has its own rollback, listed under the item.

## 7. How we know it worked

Count signups daily for a week, split by the fake signature (unverified, no name, 10-character random username):

- **No account is created without a valid token.** In `enforce`, the count of accepted tokenless signups is zero.
- **Suspicious accounts fall to zero or near it.** Count two things each day: refused requests, and new accounts a person has looked at and judged suspicious. The signature selects accounts to look at; it does not decide.
- **Real web and app users still complete signup.** Both use the same route, so tell them apart by user agent in the access log, not by route.
- **If fakes continue with valid tokens,** the challenge is being satisfied somehow: by a solving service, by people, or by a tool that passes it. See section 8.
- **If real signups fall,** switch to `report` and investigate.

The nginx access log that was switched on for the investigation stays on for this week, then goes back off.

## 8. What this does not do

- **It cannot make abuse impossible.** A person and a well-built bot look alike. A challenge can be satisfied by a solving service for a few dollars per thousand, or by people. If that happens, accounts will still be created and the welcome email will still be sent. The next step would be a stronger challenge, or signup that creates no account until a link in the email is clicked.
- **It does not delete anything.** The fake accounts already created stay until a separate, reviewed clean-up.
- **It costs some new app users a detour.** If the rule is enforced before Item 6 ships, every new app user signs up on the website until it does. After that, only people on an old app version do. How many people that affects is not yet known; the `report` stage counts app signups.

## 9. Decisions for Seán

1. **When to enforce on the API.** Proposed: let the result of Item 1 decide, as set out in section 6. Confirm or change.
2. **Mobile change.** Proposed: the browser hand-off first. Leave the in-app checkbox (option A) until there is evidence that the extra sign-in is costing real signups.
3. **Keep or replace the Vue reCAPTCHA package.** `vue3-recaptcha-v2` has had no release in about two years and hides script-load failures. Proposed: keep it for this release and work around the one defect with the 10-second check in Item 3; that needs no new file and no dependency change. The alternative is a small `SignupCaptcha.vue` that calls Google's `grecaptcha.render()` directly and removes the package, about 60 lines.
4. **Provider.** Proposed: stay on the Google v2 checkbox. The keys exist, it gives a yes or no with nothing to tune, and 10,000 free checks a month is far above signup volume. If fakes continue with valid tokens, Cloudflare Turnstile is the first alternative; the verifier service is the only backend code that would change.

## 10. Checks before `enforce`

- The reCAPTCHA key in production is a "v2 checkbox" key for `openlittermap.com`, and the secret is its pair.
- The key's allowed domains in the Google console match `signup.captcha_hostnames`.
- `readme/Privacy.md` and the page built from it say that Google reCAPTCHA runs on the signup page, and describe the flow exactly: the visitor's browser connects to Google to load the widget, so Google sees that connection; our server's verification request does not pass the visitor's IP address on. The widget loads on signup only, not site-wide.
- The three checks in Rollout step 4.

## Appendix — Evidence

| | Fake 1 | Fake 2 | Fake 3 |
|---|---|---|---|
| Created (UTC, 30 Nov) | 20:35:48 | 20:56:59 | 21:13:41 |
| Network | Windstream block, anonymised holder | Pilot Fiber, rented range | Same rented range |
| Claimed browser | Arora 0.10.0 | Arora 0.4 | BonEcho 2.0a3 |
| Route | `POST /api/auth/register` | Same | Same |
| Before it | `/signup`, app CSS, app JS, `/sanctum/csrf-cookie`, `/check-auth` | Same | Not examined |
| Page load to signup | 5 seconds | 18 seconds | Not examined |

Also: a failed attempt from the rented range one minute before fake 1; no real signups in the same 38 minutes; the site resolves to one server with no CDN in front. The mobile app posts email and password to `/api/auth/register` with no token and no browser headers (React Native repo, commit `a7d0475`). Exact addresses are in the private incident notes.

**Overnight, 30 November 20:35 to 1 December 07:50 UTC (11 hours 15 minutes):**

- Successful signup requests: 17 in the list reviewed here; a second review of the same output counted 19. The difference is probably lines lost in copying. Confirm with `wc -l` on the server before quoting either figure.
- Every one claimed an obsolete desktop browser, and every one matches the Item 1 pattern (17 of 17 checked by running the pattern here; 19 of 19 reported by the second review).
- Every one came from a different address. All but one fall in three small ranges.
- None had a current browser or a mobile app client. That is what the log shows; whether each account is fake needs the timestamps matched against the `users` table.
- Gaps between signups ran from 21 seconds to about 3 hours.
- Who holds or rents the addresses is inferred from registry records, not established.

A second proposal, `2026-11-30-signup-abuse-review.md`, reached the same rule independently.
