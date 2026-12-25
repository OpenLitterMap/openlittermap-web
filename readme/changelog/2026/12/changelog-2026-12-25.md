# 2026-12-25

## Public

If the location service is busy, you can retry your upload without leaving extra copies of your photo behind. We also fixed custom tag searches on the map and a bug that stopped impact reports from loading when a brand name was a number.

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
