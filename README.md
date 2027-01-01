# h-dashboard-core

> هستهٔ داشبورد سازمانی: احراز هویت و کنترل دسترسی، واحدهای سازمانی و سلسله‌مراتب آن‌ها، زیرساخت GIS (استان/شهرستان، مرزها، PostGIS و نقشه‌های قابل‌استفادهٔ مجدد)، منابع انسانی/پرسنل، تم/رابط کاربری مشترک و پشتیبان‌گیری.

[![Tests](https://github.com/asgarimehdi/h-dashboard-core/actions/workflows/test.yml/badge.svg)](https://github.com/asgarimehdi/h-dashboard-core/actions/workflows/test.yml)

## English

### Overview

h-dashboard-core is the core Laravel application extracted from h-dashboard. It keeps authentication and role-based access, organizational units and their hierarchy, GIS infrastructure (provinces/counties, boundaries, PostGIS and reusable maps), HR/personnel, the shared theme/UI, and backup/restore. Built with Livewire, MaryUI, and Tailwind CSS; Persian-first RTL UI with English translation (`lang/fa` + `lang/en`).

**Removed functionality (not in core):** ticketing, diseases/patient registry, the GIS disease dashboard and heatmap, Zabbix monitoring, hardware inventory/audit/import, todos/calendar (with the daily-reports chain), periodic maintenance, and generic notifications (in-app bell, notification API and browser notifications). Their routes, models, migrations, seeders, permissions and UI were removed in stages 1–4 and 6–8; see [`docs/core-removal-plan.md`](docs/core-removal-plan.md).

### Tech Stack

| Component | Technology |
|-----------|-----------|
| Backend | Laravel 13, PHP 8.4 (CI runs 8.5) |
| Frontend | Livewire 4, MaryUI (DaisyUI 5), Tailwind CSS 4, Alpine.js |
| Database | PostgreSQL 16 with PostGIS |
| Cache/Queue | Redis |
| Auth | Laravel Sanctum (session for web, bearer tokens for API) |
| Tests | Pest, Playwright (e2e), Vitest (JS) |

The backup registry covers **20 application tables** (`app/Support/Backup/TableRegistry.php`): activity logs and archives, boundaries, employment/education/rank lookups, persons, regions, roles/permissions and their pivots, semats, unit populations, unit types and type relationships, units, user-unit assignments, and users.

### Quick Start

**Prerequisites:** Docker, Composer, Node.js 24+, and PHP 8.4+ with `mbstring`, `xml` (dom), `curl`, `zip` and `gd` (phpspreadsheet's hard requirement), plus `pdo_pgsql` and `redis` (phpredis) at runtime. The full system-package list, including nginx/FPM/OPcache for a production host, is in [`install-guid.md` §2](install-guid.md).

```bash
git clone https://github.com/asgarimehdi/h-dashboard-core.git
cd h-dashboard-core
composer install
npm install

# Configure environment BEFORE `docker compose up`: the compose file
# interpolates ${DB_DATABASE}, ${DB_USERNAME}, ${DB_PASSWORD} and
# ${REDIS_PASSWORD} from .env; empty values stop PostGIS initialising.
cp .env.example .env
# Edit .env: set DB_PASSWORD to a non-empty value and keep
# REDIS_PASSWORD in sync with it.
php artisan key:generate

docker compose -f docker-compose-pgsql-.yml up -d

# Migrate from an empty database and seed — `--seed` is NOT optional:
# roles, permissions, lookups, regions/units and (outside production)
# the login users come from the seeders.
php artisan migrate --seed

npm run build
composer dev   # server + Vite + one queue worker (default `redis` queue)
```

Background work needs its own processes, each in its own terminal: `php artisan schedule:work`, `php artisan queue:work redis-reports` (confirmed person/unit imports) and `php artisan queue:work redis-maintenance` (retention jobs). Production uses systemd units and a `schedule:run` cron instead — see `install-guid.md` §11.

### Testing

```bash
composer test                                  # full Pest suite
composer test -- --filter=Unit                 # narrowed suite
npm test                                       # Vitest (tests/js/)
bash scripts/e2e-test.sh                       # Playwright e2e (isolated DB)
composer verify                                # full local gates before push
```

### Contributing

See [AGENTS.md](AGENTS.md) for development guidelines and conventions, and [docs/README.md](docs/README.md) for the documentation index. `docs/api/openapi.json` is generated (`composer openapi`) and must be regenerated with PHP after any route/response change — never hand-edit it.

---

## فارسی

### معرفی

h-dashboard-core هستهٔ اپلیکیشن لاراولی جداشده از h-dashboard است: احراز هویت و کنترل دسترسی نقش‌محور، واحدهای سازمانی و سلسله‌مراتب، زیرساخت GIS (استان/شهرستان، مرزها، PostGIS و نقشه‌های قابل‌استفادهٔ مجدد)، منابع انسانی/پرسنل، تم و رابط کاربری مشترک، و پشتیبان‌گیری/بازیابی. رابط کاربری فارسی‌محور و RTL است و ترجمهٔ انگلیسی هم دارد (`lang/fa` + `lang/en`).

**قابلیت‌های حذف‌شده (در هسته نیستند):** تیکتینگ، بیماری‌ها/ثبت بیماران، داشبورد GIS بیماری و نقشهٔ حرارتی، پایش Zabbix، موجودی/ممیزی/ایمپورت سخت‌افزار، کارها/تقویم (همراه زنجیرهٔ گزارش روزانه)، نگهداری دوره‌ای و اعلان‌های عمومی (زنگولهٔ درون‌برنامه‌ای، API اعلان و اعلان مرورگر). مسیرها، مدل‌ها، مایگریشن‌ها، سیدرها، مجوزها و رابط کاربری آن‌ها در مراحل ۱ تا ۴ و ۶ تا ۸ حذف شدند؛ ببینید [`docs/core-removal-plan.md`](docs/core-removal-plan.md).

رجیستری پشتیبان‌گیری **۲۰ جدول کاربردی** را پوشش می‌دهد (`app/Support/Backup/TableRegistry.php`).

### نصب و راه‌اندازی

پیش‌نیاز: Docker، Composer، Node.js 24+ و PHP 8.4+ با اکستنشن‌های `mbstring`، `xml`، `curl`، `zip` و `gd`، به‌علاوهٔ `pdo_pgsql` و `redis` در زمان اجرا. فهرست کامل بسته‌های سیستمی و نصب production در [`install-guid.md`](install-guid.md) است.

```bash
git clone https://github.com/asgarimehdi/h-dashboard-core.git
cd h-dashboard-core
composer install
npm install
cp .env.example .env   # پیش از docker compose؛ DB_PASSWORD و REDIS_PASSWORD را تنظیم کنید
php artisan key:generate
docker compose -f docker-compose-pgsql-.yml up -d
php artisan migrate --seed   # از دیتابیس خالی؛ --seed اختیاری نیست
npm run build
composer dev
```

کارهای پس‌زمینه هر کدام ترمینال جدا می‌خواهند: `php artisan schedule:work`، `php artisan queue:work redis-reports` (ایمپورت پرسنل/واحد) و `php artisan queue:work redis-maintenance` (کارهای نگهداری داده). در production از unitهای systemd و cron استفاده می‌شود (install-guid.md §11).

### تست‌ها

```bash
composer test
npm test
bash scripts/e2e-test.sh
composer verify
```

### مستندات

- [ایندکس مرکزی اسناد](docs/README.md)
- [راهنمای توسعه (AGENTS.md)](AGENTS.md)
- [برنامهٔ حذف ماژول‌ها و وضعیت هسته](docs/core-removal-plan.md)
