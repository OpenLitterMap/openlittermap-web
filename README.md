# OpenLitterMap

**Open-source platform for mapping litter and plastic pollution.**

Built in Cork, Ireland. Used in 110+ countries. 500,000+ geotagged observations. 850,000+ classified tags. Cited in [98+ peer-reviewed publications](https://openlittermap.com/references) including Nature and the World Bank. Previously identified as a Digital Public Good by the Digital Public Goods Alliance.

**Code:** [GPL v3](https://www.gnu.org/licenses/gpl-3.0.en.html) | **Data:** [ODbL](https://opendatacommons.org/licenses/odbl/) | **Privacy:** [Anonymous by default](https://openlittermap.com/privacy)

---

## Tech Stack

- **Backend:** PHP 8.5, Laravel 13
- **Frontend:** Vue 3 (Composition API), Pinia, Vue Router 4, Tailwind CSS 3, Vite 6
- **Database:** MySQL 8.0+, Redis 7+
- **Auth:** Laravel Passport + Sanctum
- **Real-time:** Laravel Reverb (WebSockets)
- **Storage:** AWS S3 (prod), MinIO (dev)
- **Payments:** Stripe via Laravel Cashier

---

## Getting Started

### Prerequisites

- PHP 8.5+, Composer
- Node v24.22.1, npm v12.2.1
- MySQL 8.0+, Redis 7+
- [Laravel Valet](https://laravel.com/docs/11.x/valet) (macOS)

### Install

```bash
git clone https://github.com/OpenLitterMap/openlittermap-web.git
cd openlittermap-web

composer install
npm install

cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
```

### HTTPS with Valet

The app runs at `https://olm.test`. Set up Valet:

```bash
valet trust
valet secure olm
valet restart
```

Update `.env`:

```env
APP_URL=https://olm.test
```

See [readme/docs/Setup.md](readme/docs/Setup.md) for Reverb TLS configuration and troubleshooting.

### Start Everything

The app needs several processes running at once. One command starts them all:

```bash
composer dev
```

| Name | Command | Purpose |
|------|---------|---------|
| vite | `npm run dev` | Frontend HMR |
| reverb | `php artisan reverb:start` | WebSocket server |
| horizon | `php artisan horizon` | Queue workers and dashboard |
| serve | `php artisan serve --host=0.0.0.0 --port=8000` | HTTP server for mobile dev |
| minio | `minio server ~/Code/minio-data --console-address :9001` | Local S3 storage (API on 9000, console on 9001) |

Output from all five is interleaved in one terminal, prefixed by name. `Ctrl+C` stops them all.

MinIO stores its data in `~/Code/minio-data`. Set `MINIO_DATA_DIR` in your shell to use another folder.

Tinker is interactive, so it is not part of the script. Run `php artisan tinker` in its own terminal when you need it.

---

## Running Tests

```bash
php artisan test                                          # All tests (~1000+)
php artisan test tests/Feature/Teams/CreateTeamTest.php   # Single file
php artisan test --filter=test_method_name                # Single test
```

---

## Project Structure

```
app/
  Actions/           # Command-pattern action classes
  Http/Controllers/  # Thin controllers
  Http/Requests/     # Form request validation
  Http/Resources/    # API response transformers
  Models/            # Eloquent models
  Services/          # Business logic (MetricsService, ClassifyTagsService, etc.)
  Enums/             # VerificationStatus, CategoryKey, etc.

resources/js/
  views/             # Page components (by feature)
  components/        # Reusable components
  stores/            # Pinia stores
  router/index.js    # Vue Router config
  langs/             # Translation files (i18n)

routes/
  api.php            # API routes (v3)
  web.php            # SPA catch-all

tests/
  Feature/           # Integration tests
  Unit/              # Unit tests
```

---

## Documentation

Detailed docs live in `readme/docs/`:

| Doc | What it covers |
|-----|---------------|
| [Setup.md](readme/docs/Setup.md) | Full local dev setup, HTTPS, Reverb TLS, troubleshooting |
| [API.md](readme/docs/API.md) | API endpoint reference (source of truth for all contracts) |
| [Tags.md](readme/docs/Tags.md) | Tagging system, categories, litter objects |
| [Teams.md](readme/docs/Teams.md) | Teams, permissions, safeguarding |
| [SchoolPipeline.md](readme/docs/SchoolPipeline.md) | School approval pipeline |
| [Metrics.md](readme/docs/Metrics.md) | Metrics pipeline and aggregation |
| [Clustering.md](readme/docs/Clustering.md) | Map clustering system |
| [Leaderboards.md](readme/docs/Leaderboards.md) | Leaderboard system |
| [XP.md](readme/docs/XP.md) | XP scoring and levels |
| [Admin.md](readme/docs/Admin.md) | Admin verification system |
| [Profile.md](readme/docs/Profile.md) | User profile, privacy, account deletion |
| [Upload.md](readme/docs/Upload.md) | Photo upload pipeline |
| [Locations.md](readme/docs/Locations.md) | Location and geography system |
| [Terms.md](readme/docs/Terms.md) | Terms & Conditions |
| [Privacy.md](readme/docs/Privacy.md) | Privacy Policy (GDPR) |

---

## Contributing

1. Fork the repo
2. Create a branch: `git checkout -b feature/your-feature`
3. Make your changes, add tests
4. Submit a pull request

File issues and feature requests at [github.com/OpenLitterMap](https://github.com/OpenLitterMap).

---

## Links

- **Website:** [openlittermap.com](https://openlittermap.com)
- **Global Map:** [openlittermap.com/global](https://openlittermap.com/global)
- **Training:** [LitterWeek.org](https://litterweek.org)
- **Contact:** info@openlittermap.com
