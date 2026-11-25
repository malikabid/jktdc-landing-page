# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

One repo, two halves:

- **Public site** (`index.html`, `pub/`): static, vanilla JS and CSS, no build step. Served by Apache on GoDaddy. `.htaccess` maps clean URLs like `/notifications.html` to `pub/pages/*.html` via explicit rewrite lists.
- **Admin CMS** (`admin/`): Slim 4 + PHP-DI + Eloquent, Twig pages, JSON API. Served under `/admin`.

The Docker stack (MySQL, PHP-FPM, Apache on :8080, phpMyAdmin on :8081) is defined in `../docker-compose.yml`, one level above this repo. See `README-DOCKER.md`.

## Commands

**One-time setup (per clone):**
```bash
bash scripts/setup-git-hooks.sh   # sets core.hooksPath=.githooks
```
The pre-commit hook runs `scripts/update-versions.sh` when `pub/css` or `pub/js` files are staged. It stamps a new `?v=` hash into all HTML and adds those HTML files to the same commit.

**Local stack:**
```bash
docker-compose up -d              # from ../ (where docker-compose.yml lives)
cp admin/.env.docker admin/.env
```

**Admin (run from `admin/`):**
```bash
composer install
vendor/bin/phinx migrate -e development      # or -e production
vendor/bin/phinx status -e production
vendor/bin/phinx create MigrationName
vendor/bin/phinx seed:run -e development
composer phpcs                               # PSR-12 on src/
composer phpcbf
composer test                                # phpunit; no admin/tests/ dir exists yet
```

**End-to-end tests (run from `tests/`):**
```bash
npm install && npx playwright install chromium
npm run test:local                           # BASE_URL=https://kashmirtourismofficial.test
npm run test:staging
npx playwright test e2e/security.spec.js     # single file
npx playwright test -g "upload"              # single test by name
```
Login-based suites (`admin-*.spec.js`) skip unless `ADMIN_USER` and `ADMIN_PASS` are set. Tests run serially (`workers: 1`) because they share server state.

## Architecture

**Public site: how a page is built**
- Header and footer are HTML fragments in `pub/pages/` loaded into placeholder divs by `loadComponent()` in `pub/js/header.js`.
- Each feature is a standalone script in `pub/js/` (`events-manager.js`, `tenders-manager.js`, `notifications-manager.js`, and others).
- Optional features are toggled by URL params (`?theme=`, `?showServiceCards=`). Do not hardcode visibility. Document new params in `docs/URL-PARAMETERS.md`.
- Theming: `pub/css/theme.css` defines CSS custom properties. `theme-switcher.js` sets `data-theme` on `<html>`. Every color in `style.css` must use `var(--…)`.

**Data flow: admin to public**
- Admin writes go to MySQL (events, tenders, notifications, users).
- The public JS fetches `/admin/api/public/{events,tenders,notifications}`. These endpoints are unauthenticated and filter by publish and expiry windows.
- `pub/data/*.json.backup` files are archives. The application does not read them.

**Admin: request lifecycle**
- `admin/public/index.php` loads dotenv, builds the PHP-DI container from `config/dependencies.php` (DB via Capsule, Twig, logger, JWT, 2FA), sets `basePath('/admin')`, then loads `config/routes.php`.
- `config/routes.php` has three parts: health and index routes, Twig page routes (`/tenders`, `/events`, `/notifications`, `/users`, and their create and edit pages), and API groups (`/api/auth`, `/api/users`, `/api/tenders`, `/api/events`, `/api/notifications`, plus `/api/public/*`).
- Auth is a JWT Bearer token. Middleware runs inside-out: `AuthMiddleware` first, then `AdminMiddleware` or `SuperAdminMiddleware`. `/api/users` is super-admin only. The `/api/public/*` routes have no auth.
- Controllers live in `src/Controllers/`, models in `src/Models/`, and the CLI close-tenders command in `src/Commands/`.

**Database and seeds**
- Phinx migrations are in `admin/database/migrations/`. Seeders are in `admin/database/seeds/` and must stay idempotent, because they run on every deploy.

**Deploy**
- Push to `main` deploys production. Push to `staging` deploys staging. Both use the SamKirkland FTP action (`.github/workflows/deploy-to-godaddy*.yml`).
- After FTP, SSH runs `composer install --no-dev`, `phinx migrate`, and `phinx seed:run`. A seed failure is logged to `admin/storage/logs/seed.log` and does not fail the job.
- `admin/.env` is managed by hand on each server and is git-ignored. Never commit it.
- Where `staging` and `main` conflict, keep `main`.
- `render.yaml` is legacy.

## Gotchas

- **Cache-busting:** edit CSS or JS from a clone with the hooks enabled (`setup-git-hooks.sh`). Edits made in the GitHub web UI skip the hook, so `?v=` stamps go stale.
- **New public pages** need a rewrite entry in the root `.htaccess` (the lists are per section, not wildcards).
- **Upload directories** `pub/tenders/`, `pub/events/`, and `pub/notifications/` are git-ignored except their `.htaccess` hardening files. Keep those `.htaccess` files tracked.
- **Do not reinstate the `/info` route.** It was removed on 16 Aug 2026 because it exposed secrets. Use `php -i` on the server instead.
- **`.gitignore` lists `tests`** (line 21), but `tests/e2e/` is tracked. The ignore rule matches only as written and does not cover the tracked files already in the index.
- **Stale links in `.github/copilot-instructions.md`:** the `URL-PARAMETERS.md`, `AUTOMATED-VERSIONING.md`, and `DEPLOYMENT.md` references point to paths that now live under `docs/`.
- **Conventions** (from `.github/copilot-instructions.md`): vanilla JS only, `fetch()` plus `innerHTML` for fragments, FontAwesome 6.7.2, Open Sans, mobile-first breakpoints 768 / 1024 / 1200px, BEM-style class names, and section banners like `/* ==================== NAME ==================== */`. Test all three themes (`blue`, `eggplant`, `purple`) before committing style changes.

## Further reading

- `docs/`: `PAGE-CREATION-GUIDE.md`, `NOTIFICATIONS-SYSTEM.md`, `URL-PARAMETERS.md`, `DEPLOYMENT.md`, `DOCKER-SETUP.md`, `TENDER-AUTO-CLOSURE-CRON.md`
- `admin/database/README.md` (migration details), `admin/README-ADMIN-AUTH.md` (auth design)
- `tests/README.md` (what each Playwright spec covers)
