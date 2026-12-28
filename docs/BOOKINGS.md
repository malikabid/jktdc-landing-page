# Online Property Booking Module

This document describes the Online Booking Module for DOTK properties (marriage halls and tourist huts), covering architecture, status lifecycle, configuration settings, automated maintenance, security/rate-limiting caveats, concurrency testing, and production rollout.

Visibility is controlled only by the site-wide setting in `/admin/booking-settings`; see [URL-PARAMETERS.md](URL-PARAMETERS.md).

---

## 1. Architecture Overview

### Public Pages (Flag-Gated)
Public booking pages live under `pub/pages/` (served cleanly via `.htaccess` rewrites) and are **hidden** unless both conditions hold:
`module_settings.module_enabled` is `true` (checked dynamically via `GET /admin/api/public/booking-config`). No URL parameter is needed.

| Public Route | Backing File | Purpose |
| --- | --- | --- |
| `/properties.html` | `pub/pages/properties.html` | Published property directory with district and type filters |
| `/property.html?slug=<slug>` | `pub/pages/property.html` | Property details, gallery, availability rules, email OTP, and booking form |
| `/booking-status.html` | `pub/pages/booking-status.html` | Reference + email lookup and offline payment UTR/screenshot upload |

### Admin Booking Detail Popups
On `/admin/bookings/{id}`, ID and payment proofs open in an in-page overlay (images and PDFs, with a Download link). Verify and Cancel ask for confirmation in a custom popup instead of the browser's `confirm()`.

### Payment Proof Upload
Offline payment proof (UTR and optional screenshot) can be sent in two places, both using `pub/js/booking-proof.js` and `POST /admin/api/public/bookings/{ref}/proof`:
- **On the booking confirmation** (property page), right after the booking is created while it is pending payment. The guest's email is read from the booking form and sent in the request body, never in the URL.
- **On the status page** (`booking-status.html`), after the guest looks up their booking with reference and email.

The endpoint accepts proof only while the booking is `pending_payment`. Once accepted, the booking moves to processing and the form is no longer shown.

### Booking Calendar (property page)
The date picker in `pub/js/booking-calendar.js` shows one month at a time and disables any date the guest cannot book, using the same availability ranges as the server:
- **Check-in** is disabled inside a booked, blackout, or maintenance range, and outside the lead-time or advance window.
- **Check-out** is enabled only when the stay length is within the property's min and max stay, every night before it is free, and no booking or blackout starts inside the maintenance buffer after it.
- Selecting a blocked date does nothing. Clicking a date on or before the chosen check-in starts a new selection.

The calendar is a guide. The server (`AvailabilityService::assertBookable`) still checks every booking, so a stale page fails safely with an error. The calendar writes to the hidden `checkIn` and `checkOut` fields, which the booking form submits.

### Dev Mode Test Bookings
While `dev_mode` is on (super-admin only, see Section 3), every booking created is stored with `is_test = true`. Test bookings are invalid and exist only for testing:
- They block dates in availability checks and on the booking calendar, exactly like real bookings, so a test booking that is confirmed holds its dates.
- They send no guest email (booking received, payment proof, confirmed, cancelled), unless **Send emails while Dev Mode is on** (`dev_mode_send_email`) is enabled. That option can be ticked only while Dev Mode is on, and turning Dev Mode off clears it. With it on, the booking emails for test bookings get a `[TEST] ` subject prefix, and the OTP is a real random code emailed to the guest instead of the fixed `123456`.
- They are excluded from admin stats and shown with a TEST badge. The admin Bookings list accepts `?test=only` or `?test=exclude`.
- They follow the normal lifecycle and retention rules, so their uploads are deleted on the usual schedule.
- The notice appears only on `properties.html`, `property.html`, and `booking-status.html`, and only while Dev Mode is on. Its text is the `dev_mode_banner_text` setting (default: "DEV MODE IS ON. Bookings and payments made on this site are NOT VALID."). The text must be non-empty, at most 200 characters, and contain no `<` or `>`. The banner inserts it as plain text.

### SMTP Debug Errors (test email only)
The `smtp_debug_errors` setting (super-admin only, default off) makes a failed **Send Test Email** on `/admin/booking-settings` return a `details` object with the exception class, PHPMailer's `error_info`, and the SMTP reply code (when there is one). The settings page shows these as plain text. Rules:
- The details go only in that one HTTP response. They are never logged, and guest booking emails never return them.
- The SMTP password is never included. SMTP debug transcripts (`SMTPDebug`) stay off, because they would print the AUTH exchange.
- Turn the setting off when done. It is off by default.

### Admin UI & Access Control (RBAC)
All admin API endpoints require a valid JWT (`AuthMiddleware`). Role enforcement is split across three roles:

| Role | Properties (`/admin/properties`, `/admin/api/properties*`) | Bookings (`/admin/bookings`, `/admin/api/bookings*`) | Booking Settings (`/admin/booking-settings`, `/admin/api/booking-settings*`) |
| --- | --- | --- | --- |
| `super_admin` | Full access | Full access | Full access (all 19 keys, encrypted secrets, test email) |
| `admin` | Full access | Full access | **Forbidden (`403`)** |
| `editor` | **Forbidden (`403`)** | **Forbidden (`403`)** | **Forbidden (`403`)** |

---

## 2. Booking Statuses & Transitions

All status changes go through `App\Services\BookingStatusService::transition()`, which enforces the transition graph and records an immutable row in `booking_events`.

| Status | Label | Meaning | Allowed Next Statuses |
| --- | --- | --- | --- |
| `pending_payment` | Pending Payment | Dates held until `expires_at` (`hold_hours`); awaiting the guest's advance payment reference/proof | `processing`, `expired`, `cancelled` |
| `processing` | Processing | Guest submitted UTR/payment reference (and optional receipt); awaiting admin verification | `confirmed`, `cancelled` |
| `confirmed` | Confirmed | Advance verified by admin (`verified_by`, `verified_at`); `balance_due_at` set to `verified_at` plus `balance_due_hours`; confirmation email sent | `cancelled`, `completed` |
| `completed` | Completed | Automatically set by cron once `check_out < today` | *(terminal)* |
| `cancelled` | Cancelled | Cancelled by admin with mandatory `cancelled_reason` and optional `refund_note`; releases dates | *(terminal)* |
| `expired` | Expired | Automatically set by cron once `pending_payment` passes `expires_at`; releases dates | *(terminal)* |

### Key Business Rules
- **Availability & Concurrency:** Booking creation (`BookingController::store()`) runs inside a MySQL database transaction using `SELECT ... FOR UPDATE` on the property row (`properties.id`) before checking active holds/bookings (`pending_payment`, `processing`, `confirmed`), per-property `maintenance_days` buffer, `property_blackouts`, and `min_stay_days` / `max_stay_days` / `advance_booking_days`. `cancelled` and `expired` bookings release their dates immediately. `completed` bookings release the stay dates themselves while preserving any post-checkout `maintenance_days` buffer.
- **1-Day Cancellation Rule:** `Booking::canBeCancelledByAdmin()` and `BookingStatusService` block cancellation when `check_in` is less than 1 calendar day away (`check_in < tomorrow`, i.e., same-day or past check-in). Admin cancel always requires a non-empty `reason` (max 500 chars) and returns `422` if blocked.
- **Reference Format:** Non-guessable 10-character uppercase alphanumeric codes (`BK-XXXXX-XXXXX`) generated with `random_int()`.
- **Advance & Balance:** Each property has a required fixed `advance_amount` (INR). `BookingController::store()` charges `min(advance_amount, total_amount)` now and stores the rest as `balance_amount` (`total_amount` stays the full stay total). Admin confirmation sets `balance_due_at` to `verified_at` plus `balance_due_hours`. A property without an advance amount refuses online bookings with a `422`. Bookings made before this feature have null advance and balance fields and show the full total as before.
- **Balance Access:** While a confirmed booking still has a balance, the status lookup returns `payment_account` so the guest can pay the balance. The balance is not marked paid automatically; admin records it outside this module.

---

## 3. Module Settings Reference

Settings are stored in `module_settings`, seeded by `ModuleSettingsSeeder` (27 keys), and editable only by `super_admin` via `/admin/booking-settings`. Secret values (`bank_account_number`, `smtp_password`) are encrypted with AES-256-GCM (`App\Services\SettingsCrypto`) using `APP_SETTINGS_KEY` from `admin/.env`. Changes write audit rows (excluding secret values) to `settings_audit`.

| Key | Default | Bounds / Rule | Notes |
| --- | --- | --- | --- |
| `module_enabled` | `false` | boolean | Master switch for public booking APIs & UI |
| `offline_payment_enabled` | `true` | boolean | When `true`, requires all 5 bank/UPI keys below |
| `bank_account_name` | `""` | required if offline payment enabled | Shown after booking creation & in receipt email |
| `bank_name` | `""` | required if offline payment enabled | Bank name |
| `bank_account_number` | `""` | encrypted (`is_secret=true`) | Never returned by API; masked / `is_set` only |
| `bank_ifsc` | `""` | required if offline payment enabled; max 255 chars | Normalized to uppercase |
| `upi_id` | `""` | required if offline payment enabled | UPI VPA shown to guest |
| `hold_hours` | `24` | integer `1..168` | Hold duration before `pending_payment` expires |
| `otp_expiry_minutes` | `10` | integer `1..60` | Email OTP validity window |
| `otp_max_attempts` | `5` | integer `1..20` | Failed verification tries before OTP locks |
| `dev_mode` | `false` | `true` / `false` | **Testing only.** While `true`, the booking OTP is the fixed code `123456`, no OTP email is sent, and every page shows a notice that bookings are not valid. Works on every environment, including production, so keep it off on the live site. |
| `id_proof_retention_days` | `30` | integer `1..365` | Days after `check_out` before `completed` booking ID file deletion |
| `cancelled_expired_id_retention_days` | `15` | integer `1..365` | Days after entering `cancelled`/`expired` (from `booking_events`, falling back to `updated_at`) before ID file deletion |
| `payment_proof_retention_days` | `90` | integer `1..365` | Days after `check_out` (`completed`) or entering `cancelled`/`expired` before payment screenshot deletion |
| `guest_min_lead_days` | `3` | integer `1..30` | Minimum days ahead a guest may book |
| `balance_due_hours` | `48` | integer `1..336` | Hours after admin confirmation within which the guest pays the balance. Shown to guests as the balance deadline |
| `show_unavailable_dates` | `false` | boolean | Lists blocked date ranges on property pages for guests. Independent of Dev Mode |
| `smtp_host` | `""` | hostname / IP | SMTP server host |
| `smtp_port` | `587` | integer `1..65535` | SMTP port |
| `smtp_encryption` | `tls` | `tls`, `ssl`, or `none` | `none` disables PHPMailer AutoTLS |
| `smtp_username` | `""` | string | Blank disables SMTP authentication |
| `smtp_password` | `""` | encrypted (`is_secret=true`) | Blank preserves existing secret unless `clear_smtp_password=true` |
| `mail_from_address` | `""` | valid email address | Sender address used by `Mailer` |
| `mail_from_name` | `Kashmir Tourism` | string | Sender display name |

Public config endpoint `GET /admin/api/public/booking-config` exposes **only** `module_enabled`, `offline_payment_enabled`, `hold_hours`, `otp_expiry_minutes`, `guest_min_lead_days`, `balance_due_hours`, `dev_mode`, `dev_mode_banner_text`, and `show_unavailable_dates` (the last two drive the public Dev Mode notice). Bank and UPI details are exposed only on `GET /admin/api/public/properties/{slug}` as `payment_account` (the property's own account, or the global account as fallback), so the property page can show them. SMTP and retention settings are never exposed. The same `payment_account` block is returned by the booking status lookup while the booking is `pending_payment`, so the status page can show it beside the rate totals, and again after confirmation while a balance is still due. The global account number is shown there too, as decided for the property page.

---

## 4. Private File Storage & Retention

- **Location:** Uploaded guest ID proofs and payment receipts are stored under `admin/storage/private/bookings/` with random generated filenames (`id_proof/...` and `payment_proof/...`).
- **Download Security:** `PrivateStorage::resolvePath()` validates extension, `finfo` MIME type (`pdf`, `jpg`, `jpeg`, `png`, max 5 MB), and canonical path confinement inside the private base directory. Admin downloads via `GET /admin/api/bookings/{id}/files/{type}` enforce JWT + `admin`/`super_admin` auth and send `Content-Disposition: inline` with `X-Content-Type-Options: nosniff`.
- **Retention Policy (`ExpireBookingsCommand`):**
  Every file is evaluated individually against its anchor + setting (`*_deleted_at` is set per deleted file, a file is never deleted before `anchor + setting`, and `bookings` rows / `booking_events` audit history are always preserved):
  1. **`completed` ID proofs:** Deleted `id_proof_retention_days` (default `30`) days after the booking's `check_out` date.
  2. **`cancelled` and `expired` ID proofs:** Deleted `cancelled_expired_id_retention_days` (default `15`) days after the booking entered that final status (read from `booking_events`, falling back to `updated_at` if no matching event exists).
  3. **Payment screenshots (`payment_proof_path`):** Deleted `payment_proof_retention_days` (default `90`) days after `check_out` for `completed` bookings, and `90` days after entering the final status (`booking_events`, fallback `updated_at`) for `cancelled` and `expired` bookings. *(Note: payment screenshots on `cancelled` and `expired` bookings are now deleted after 90 days; earlier draft code had left them intact pending policy confirmation.)*

---

## 5. Automated Cron & Housekeeping

The maintenance script is idempotent and handles:
1. Expiring `pending_payment` bookings past `expires_at` (`pending_payment` -> `expired`) and sending `emails/bookings/expired.html.twig` best-effort (never logging PII).
2. Completing `confirmed` stays whose `check_out` date is strictly in the past (`confirmed` -> `completed`).
3. Enforcing the three retention rules above for `completed`, `cancelled`, and `expired` ID proofs and payment screenshots.
4. Pruning stale `rate_limits` rows older than 24 hours and consumed/expired `booking_otps` older than 7 days.

### Files & Crontab Entry
- PHP entry point: `admin/expire-bookings.php` (`App\Commands\ExpireBookingsCommand`)
- Shell wrapper: `scripts/cron/expire-bookings.sh`
- Log file: `admin/storage/logs/booking-cron.log`

Following the deployment path conventions in [TENDER-AUTO-CLOSURE-CRON.md](TENDER-AUTO-CLOSURE-CRON.md), add the crontab entry (every 15 minutes):

```cron
*/15 * * * * /bin/bash /path/to/DOTK/scripts/cron/expire-bookings.sh >> /path/to/DOTK/admin/storage/logs/booking-cron.log 2>&1
```

If running via Docker (matching `TENDER-AUTO-CLOSURE-CRON.md`) or GoDaddy cPanel (matching [GODADDY-CPANEL-CRON-SETUP.md](GODADDY-CPANEL-CRON-SETUP.md)):

```cron
# Docker host crontab:
*/15 * * * * docker exec dotk-php-fpm /usr/bin/php /var/www/admin/expire-bookings.php

# GoDaddy cPanel PHP CLI:
*/15 * * * * /usr/local/bin/php /home/yourusername/public_html/admin/expire-bookings.php
```

---

## 6. Rate Limiting & Reverse Proxy (`REMOTE_ADDR`) Caveat

All public write routes and `POST /admin/api/booking-settings/test-email` use database-backed fixed-window rate limits (`App\Services\RateLimiter` -> `rate_limits` table):

| Action | Bucket Limit | Window |
| --- | --- | --- |
| Send Email OTP (`POST /admin/api/public/bookings/otp`) | 5 / email, 20 / IP | 1 hour |
| Verify Email OTP (`POST /admin/api/public/bookings/otp/verify`) | 30 / email, 60 / IP | 1 hour |
| Create Booking (`POST /admin/api/public/bookings`) | 10 / IP | 1 hour |
| Booking Lookup (`POST /admin/api/public/bookings/lookup`) | 20 / IP | 1 hour |
| Upload Payment Proof (`POST /admin/api/public/bookings/{ref}/proof`) | 10 / IP | 1 hour |
| Send Test Email (`POST /admin/api/booking-settings/test-email`) | 10 / authenticated user | 1 hour |

**Proxy Caveat:** `BookingController::getClientIp()` reads `$_SERVER['REMOTE_ADDR']` directly and intentionally **ignores** untrusted `X-Forwarded-For` / `X-Real-IP` headers to prevent client-header spoofing. If production runs behind a reverse proxy, load balancer, or CDN (Cloudflare, Nginx, ALB), configure the web server (`mod_remoteip` in Apache with `RemoteIPTrustedProxy`) to rewrite `REMOTE_ADDR` from trusted proxy IPs only; otherwise all guests will share the proxy's IP rate-limit bucket.

---

## 7. Verification & Concurrency Race Test

### PHPUnit Suite
Runs unit and SQLite-backed feature tests covering availability rules, state transitions, encryption, rate limiting, RBAC/settings validation, full booking lifecycle, and cron idempotency:

```bash
cd site/admin
./vendor/bin/phpunit
```

### Concurrency Race Test (`admin/tests/Concurrency/concurrent-booking-race.php`)
Verifies MySQL row locking (`SELECT ... FOR UPDATE`) under true parallel booking attempts against MySQL:

```bash
cd site/admin
php tests/Concurrency/concurrent-booking-race.php
```

What it does:
- Connects to MySQL using `admin/.env`, creates a temporary published property and pre-seeded verified OTPs, forks two simultaneous worker PHP CLI processes via a file barrier targeting overlapping dates on that property, and asserts **exactly one `201 Created` and one `409 Conflict`**, then cleans up temporary rows and uploaded test PDFs.
- Run manually against a local/staging MySQL instance (not inside isolated sandbox environments without MySQL access).

### Playwright E2E Suite
Covers `401` unauthenticated checks, booking-page gating (`module_enabled`), `admin`/`editor` `403` RBAC checks, full Chromium browser booking flow through email OTP capture, booking lookup and payment proof upload, admin verification and cancellation (`>= 1 day` allowed and `< 1 day` blocked), and `429` OTP rate limiting. The spec refuses to run (skipping cleanly before `beforeAll`) unless `BASE_URL` is `https://kashmirtourismofficial.test`, so it never modifies staging or production:

```bash
cd site/tests
npm run test:local -- e2e/booking.spec.js
```

---

## 8. Production Rollout Checklist

Run on the target server **without** exposing `APP_SETTINGS_KEY` or `admin/.env` in version control:

1. **Install dependencies:**
   ```bash
   cd admin
   composer install --no-dev --optimize-autoloader
   ```
2. **Generate and configure `APP_SETTINGS_KEY` in `admin/.env`:**
   ```bash
   php -r 'require "vendor/autoload.php"; echo App\Services\SettingsCrypto::generateKey() . PHP_EOL;'
   ```
   Add the printed base64 key to `admin/.env` as `APP_SETTINGS_KEY=<generated-key>`. Keep an offline backup of this key—losing it makes stored `bank_account_number` and `smtp_password` values unreadable until re-entered.
3. **Run database migrations and seed all 27 default settings:**
   ```bash
   vendor/bin/phinx migrate -e production
   vendor/bin/phinx seed:run -s ModuleSettingsSeeder -e production
   ```
4. **Verify private storage protection:**
   Ensure `admin/storage/private/bookings/` is writable by the PHP-FPM/Apache user and returns `403`/`404` over HTTP (never directly downloadable without passing through `/admin/api/bookings/{id}/files/{type}`).
5. **Configure cron:**
   Install the `scripts/cron/expire-bookings.sh` crontab entry and confirm one manual dry execution:
   ```bash
   php expire-bookings.php
   ```
6. **Configure Booking Settings as `super_admin`:**
   Log into `/admin/booking-settings`, configure SMTP credentials, bank/UPI details, hold/retention windows, and send a test email using **Send Test Email**. Keep `module_enabled` set to `false` until UAT passes if desired.
7. **Set an advance amount on every property:**
   Each property needs an advance amount in the admin property form before its bookings can be taken. Bookings for a property without one are refused. Check every live property before enabling `module_enabled`.
8. **Smoke-test the public flow:**
   Temporarily enable `module_enabled = true`, create a published property, test a full end-to-end booking on `/properties.html`, then verify cron & admin actions before linking the booking URLs publicly.
