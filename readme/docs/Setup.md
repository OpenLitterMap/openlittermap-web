# Local Development Setup

## Prerequisites

- PHP 8.5+, Composer
- Node v24.22.1, npm v12.2.1 (npm 12 blocks install scripts, so Puppeteer no longer downloads Chrome on install — run `npx puppeteer browsers install chrome` once before using `_puptest.cjs`)
- MySQL 8.0+, Redis 7+
- Laravel Valet (macOS)
- `heif-convert` (for HEIC/HEIF uploads — see below)

### HEIC uploads (heif-convert)

iPhone HEIC uploads are converted to JPEG server-side via `heif-convert` (from libheif):

```bash
brew install libheif    # provides /opt/homebrew/bin/heif-convert
which heif-convert       # confirm
```

**Valet gotcha:** Valet's php-fpm runs under launchd with a restricted PATH that excludes `/opt/homebrew/bin`, so the web process can't find `heif-convert` by name (HEIC uploads fail with `heic_conversion_failed`, exit 127). Point the app at the absolute path in your local `.env` (not `.env.testing`):

```dotenv
HEIF_CONVERT_PATH=/opt/homebrew/bin/heif-convert
```

Then `php artisan config:clear`. Production needs no override — `heif-convert` is on the web user's PATH (`/usr/bin`). See `readme/docs/Upload.md` → "Server dependencies".

## Quick Start

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan db:seed
```

This will run migrations and seed the database with 3 test users.

### Frontend test dependencies

Use `npm ci` to reproduce the lockfile and `npm test` to run Vitest. The component tests use jsdom 27 and Vue Test Utils 2.6. The overrides for `js-beautify@2.0.3` select patched versions of glob and editorconfig. When upgrading the formatter, check whether its own dependencies pass `npm audit` before removing the overrides.

## Running the App

The app requires several processes running simultaneously. One command starts them all:

```bash
composer dev
```

The `dev` script in `composer.json` runs them with `concurrently` (an npm dev dependency).

### Processes

| Name | Command | Purpose |
|------|---------|---------|
| vite | `npm run dev` | Frontend HMR at `https://olm.test` |
| reverb | `php artisan reverb:start` | WebSocket server (wss://olm.test:8080) |
| horizon | `php artisan horizon` | Queue workers and dashboard, including one dedicated tag migration worker in the local environment |
| serve | `php artisan serve --host=0.0.0.0 --port=8000` | HTTP server for mobile dev |
| minio | `minio server ~/Code/minio-data --console-address :9001` | Local S3 storage (API on 9000, console on 9001) |

Output from all five is interleaved in one terminal, prefixed by name. `Ctrl+C` stops them all.

MinIO stores its data in `~/Code/minio-data`. Set `MINIO_DATA_DIR` in your shell to use another folder.

Tinker is interactive, so it is not part of the script. Run `php artisan tinker` in its own terminal when you need it.

### Mobile Development

The browser uses `https://olm.test` (Valet + HTTPS), but React Native rejects self-signed certificates. The `serve` process provides a plain HTTP endpoint for mobile:

- **iOS Simulator:** `http://localhost:8000`
- **Android Emulator:** `http://10.0.2.2:8000`
- **Physical device:** `http://<your-local-ip>:8000`

## HTTPS with Valet

Valet can serve the site over HTTPS with a self-signed certificate. This is required for WebSocket (wss://) connections.

### 1. Secure the site and trust the CA

```bash
valet trust          # Adds Valet CA to macOS Keychain as trusted root
valet secure olm     # Generates TLS cert for olm.test
valet restart
```

If the browser still shows "Not Secure", open **Keychain Access**, find **"Laravel Valet CA Self Signed CN"** in the **System** keychain, double-click it, expand **Trust**, and set **"When using this certificate"** to **"Always Trust"**. Then fully quit and reopen your browser (`Cmd+Q`).

### 2. Update `.env` for HTTPS

```env
APP_URL=https://olm.test
```

### 3. Configure Reverb for TLS

Reverb must serve over TLS so the browser can connect via `wss://`. Add these to `.env`:

```env
REVERB_HOST=olm.test
REVERB_PORT=8080
REVERB_SCHEME=https

# TLS for the Reverb WebSocket server (uses Valet's certs)
REVERB_SERVER_TLS_CERT=/Users/<you>/.config/valet/Certificates/olm.test.crt
REVERB_SERVER_TLS_KEY=/Users/<you>/.config/valet/Certificates/olm.test.key
REVERB_SERVER_SCHEME=https

# Frontend
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"
```

### 4. Clear config and restart all processes

After any `.env` or config change:

```bash
php artisan config:clear
php artisan queue:restart    # Queue workers cache config in memory
php artisan reverb:restart   # Or Ctrl+C and re-run reverb:start
```

## How Reverb TLS Works

There are three separate concerns:

| Concern | Config | Purpose |
|---------|--------|---------|
| **Reverb server binding** | `REVERB_SERVER_HOST` (default `0.0.0.0`), `REVERB_SERVER_PORT` (default `8080`) | IP/port the server process listens on |
| **Reverb server TLS** | `REVERB_SERVER_TLS_CERT`, `REVERB_SERVER_TLS_KEY` in `config/reverb.php` | Enables TLS on the WebSocket server |
| **Broadcasting client** | `REVERB_HOST`, `REVERB_SERVER_SCHEME` in `config/broadcasting.php` | How Laravel's backend connects to Reverb to push events |
| **Frontend client** | `VITE_REVERB_HOST`, `VITE_REVERB_SCHEME` in `resources/js/echo.js` | How the browser connects via Echo/Pusher.js |

Key detail: `REVERB_SERVER_HOST` must be an IP (e.g., `0.0.0.0`) for the server to bind, but the broadcasting client host (`REVERB_HOST` in `config/broadcasting.php`) must be a hostname matching the TLS cert (e.g., `olm.test`). These are intentionally different.

## Common Issues

### "cURL error 60: SSL: no alternative certificate subject name matches target ipv4 address '127.0.0.1'"
The broadcasting client is connecting to `127.0.0.1` but the cert is for `olm.test`. Ensure `config/broadcasting.php` uses `REVERB_HOST` (not `REVERB_SERVER_HOST`) for the client connection host.

### "InvalidArgumentException: Given URI does not contain a valid host IP"
`REVERB_SERVER_HOST` is set to a hostname instead of an IP. It must be an IP like `0.0.0.0` or `127.0.0.1`.

### "Received HTTP/0.9 when not allowed"
The broadcasting client is connecting over HTTP to a TLS-enabled server. Set `REVERB_SERVER_SCHEME=https`.

### Config changes not taking effect
Long-running processes (queue workers, Reverb) cache config in memory. After `.env` changes, run `php artisan config:clear`, then restart all processes.

### Browser still shows "Not Secure"
1. Run `valet trust` then regenerate: `valet unsecure olm && valet secure olm && valet restart`
2. Trust the CA in Keychain Access (System keychain → Always Trust)
3. Fully quit browser (`Cmd+Q`) — closing tabs is not enough

### MinIO exits with "Specified port is already in use"
Homebrew PHP ships a default php-fpm pool (`/opt/homebrew/etc/php/<version>/php-fpm.d/www.conf`) that listens on `127.0.0.1:9000`, the same port as MinIO. Valet only needs `valet-fpm.conf`, but a PHP install or upgrade can recreate `www.conf`. The php-fpm master runs as root, so `lsof` without `sudo` shows nothing on the port. Rename the file (e.g. to `www.conf-disabled`), then run `sudo brew services restart php` and start `composer dev` again. Uploads fail while MinIO is down because `AWS_ENDPOINT` points at port 9000.

### Photos uploaded locally don't display on a physical device
With `AWS_URL` unset, new photos are stored with URLs built from `AWS_ENDPOINT` (`http://127.0.0.1:9000/...`), which a phone cannot reach. Set `AWS_URL=http://<your-local-ip>:9000/olm-public` in `.env`; it applies to new uploads only and must change when the Mac's IP does.

### Mobile uploads fail with nothing in `laravel.log`
Upload validation failures (422) and server errors (500) are always logged. A 401 or 429 is not. If the log is empty, watch the `[serve]` output for `POST /api/v3/upload`: no line means the request never arrived.

## Test Database

See AGENTS.md for test database setup (`olm_test` with `GenerateTagsSeeder`).
