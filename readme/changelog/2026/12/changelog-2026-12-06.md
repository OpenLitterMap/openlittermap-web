# 2026-12-06

## Public

OpenLitterMap update 🔧 A small one for contributors: our setup guide now covers the snags that can stop photo uploads working when you run OpenLitterMap and the mobile app on your own machine, so new developers can get started faster.

## Session — Local upload debugging (v5.13.5)

- `readme/docs/Setup.md` Common Issues: MinIO failing to start because Homebrew php-fpm's default `www.conf` pool holds port 9000, local photo URLs unreachable from a physical device without `AWS_URL`, and how to read an empty `laravel.log` when mobile uploads fail (422/500 are logged, 401/429 are not). No code changes. — v5.13.5
