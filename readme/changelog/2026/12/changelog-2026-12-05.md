# 2026-12-05

## Public

OpenLitterMap update 🔧 Sign-up now has a bot check to stop fake accounts. Behind the scenes we have moved the whole platform to the latest PHP, Laravel and Node, clearing every known security advisory in our dependencies.

## Session — Changelog folders (v5.13.4)

- Changelog files move from `readme/changelog/YYYY-MM-DD.md` to `readme/changelog/YYYY/MM/changelog-YYYY-MM-DD.md` (34 files moved with history); `twitter:changelog` reads the new path via `webChangelogPath()`. The mobile repo's changelog URL is unchanged. — v5.13.4
- BOOP rules in `CLAUDE.md`: every BOOP adds or extends the day's `## Public` block, and the steps spell out the year/month changelog path. — v5.13.4
- Release v5.13.4: S3 backups (see 2026-12-03), changelog folders and the BOOP rule change ship together; the public post for the Laravel 13 / PHP 8.5 upgrade moves here so the bot posts it the morning after release. — v5.13.4

## Session — Docs folder (v5.13.4)

- Move the 28 top-level `readme/*.md` docs into `readme/docs/` (history kept); update references in `CLAUDE.md`, `README.md`, `.ai/skills`, `.env.example`, one migration comment and the cross-links between docs and `readme/audit`. Past changelog entries keep the old paths as written. — v5.13.4

## Session — Dependency refresh (v5.13.4)

- `composer update` within existing constraints: AWS SDK 3.411 → 3.412, Symfony polyfills 1.43 → 1.44 and filp/whoops 2.19.3 → 2.19.4; `composer audit` still reports zero advisories. — v5.13.4

## Session — `composer dev` (v5.13.4)

- Add a `dev` Composer script that starts Vite, Reverb, Horizon, `artisan serve` (mobile, port 8000) and MinIO in one terminal via `concurrently` (new npm dev dependency); replaces the per-developer `olm.sh` tab script in `README.md` and `readme/docs/Setup.md`. — v5.13.4
