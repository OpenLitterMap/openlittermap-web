# 2026-12-25

## Public

Update 29 is on the site: the year's map and tagging improvements, a call for LitterWeek school pilots and what's next with OpenLitterAI. Also today: upload retries no longer leave extra copies of your photo, and custom tag searches on the map work again. #openlittermap

## Sentry investigation

- Added regression cases for world-edge map queries, mixed custom tags, numeric impact report labels, cold Redis lookups and Artisan startup (v5.22.0)
- Shared the points and statistics viewport filter, kept boundary queries within world limits and restricted custom tag approval checks to custom tags (v5.22.0)
- Accepted numeric impact report keys, restored database lookups after Redis misses and deferred loading the tag catalogue until classification (v5.22.0)
- Tested catalogue reuse, location category visibility and retrying an upload after a geocoding rate limit (v5.22.0)
- Restored location category rankings using recorded categories, public verified photos and active objects (v5.22.0)
- Handled geocoding outages before writing images and kept provider URLs out of upload errors, with retry timing for clients (v5.22.0)
- Covered geocoding connection failures and legacy tag searches after account deletion (v5.22.0)
- Reported the original weekly screenshot exception, tested the failure path and documented location rankings and upload retries (v5.22.0)

## Frontend test dependencies

- Updated jsdom and scoped the editorconfig and glob overrides to js-beautify to address npm audit findings while keeping Vue Test Utils 2.6 (v5.22.0)

## Sentry review

- Reproduced the four failing location tag routes, validated all five routes together and restored public rankings, cleanup totals and monthly trends (v5.22.1)
- Cached verified public tag counts for ten minutes across result limits, tested photo withdrawal and fixed the Redis ranking lookup (v5.22.1)
- Compared map query plans on local data and applied exact inclusive bounds to points, summaries and statistics (v5.22.1)
- Bounded geocoding requests, shared the upload error response and tested retry and no-match responses (v5.22.1)
- Reported monthly and annual screenshot failures and checked all three report periods (v5.22.1)
- Shared custom tag searches across uploads, team photos and exports, tested mixed tag types and updated the affected docs and skills (v5.22.1)
- Preserved object totals for empty tag dimensions, bounded cached top lists and validated team custom tag input (v5.22.1)
- Fixed a flaky school approval test by checking all-time and capture-year cluster totals separately with a known capture date (v5.22.1)

## Second Sentry review

- Retired unused Redis tag lookups, migrated all ten service tests to public queries and checked that private credit cannot affect rankings (v5.22.1)
- Shared location type and ID bindings across tag and detail routes and standardized the summary and cleanup totals on `total_tags` (v5.22.1)
- Cached plain arrays for each location and tested withdrawals, school revocation, relocation, cache expiry and unrelated locations (v5.22.1)
- Reduced repeated summary reads and compared MySQL plans for country and city tag rankings before starting joins with matching photos (v5.22.1)
- Kept exact map bounds in cache keys and frontend statistics requests and tested sub-metre pans across a point (v5.22.1)

## Release

- Fixed map bounds, custom tag searches, impact reports, location rankings and upload retries, updated PHP and frontend test dependencies, and refreshed the affected docs and skills (v5.22.1)

## Update 29 email

- Rewrote the Update 29 email around map brand and contributor totals, tag corrections, tagging improvements, Bluesky and OpenLitterAI, and pointed the campaign mailable at it (v5.22.1)
- Added photo review, sign-up protection, platform upgrade and LitterWeek 2027 pilot sections to the Update 29 email (v5.22.1)
- Added amber pending points, web HEIC uploads and the Timeline page to the Update 29 email (v5.22.1)
- Kept the App Store and Google Play buttons on one line on phones in the Update 29 email (v5.22.1)
- Corrected the Update 29 email after review: timeline start year, map year and team totals, tagging list, softer tag, review and security wording, and no overflow at 320px (v5.22.1)
- Restructured the Update 29 email to lead with the global map and a button, added a schools section and a LitterWeek panel, and trimmed it to about 650 words (v5.22.1)
- Renamed the Update 29 email to "OpenLitterAI is coming & updates" (v5.22.1)
- Mentioned OpenLitterAI in the intro and inbox preview text of the Update 29 email (v5.22.1)
- Rewrote the Update 29 email in a plain first-person voice with bullet lists, fewer emojis and the tenth anniversary in the sign-off (v5.22.1)
- Renamed the map section of the Update 29 email to "Global map improvements" (v5.22.1)
- Added the Update 29 page to the website changelog, matching the email (v5.22.1)
- Renamed Update 29 to "Winter 2026 Updates, OpenLitterAI is coming" in the email and on the website changelog (v5.22.1)
- Capitalised the "Global Map Improvements" heading and removed the opening line of the map section in Update 29 (v5.22.1)
- Added the photos, tags, contributors and countries since Update 28 to the intro of Update 29 (v5.22.1)
- Added an EU Presidency section to Update 29 covering the Parliamentary Question campaign and The Democracy Gap (v5.22.1)
- Matched the Update 29 email to the edited website version, word for word (v5.22.1)
- Fixed typos and missing full stops in the Update 29 email and web page (v5.22.1)
- Italicised the litter monitoring paragraph in Update 29 and added "produces no maps" to the email to match the web page (v5.22.1)
- Matched the closing section of the Update 29 email to the edited web page and fixed two typos in both (v5.22.1)

## Release

- Released Update 29 as an email campaign and a website changelog page, and documented the steps for sending a new update (v5.22.2)
