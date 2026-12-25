# 2026-12-25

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
