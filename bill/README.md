# BillCraft Pro — Professional Build (offline-assets update)

This package contains the existing BillCraft Pro application plus an additive accounting foundation and a small offline asset layer. It is **not yet a complete production implementation of all four requested phases**. See `IMPLEMENTATION_STATUS.md` for exact boundaries.

## Package layout

- `../index.html` — existing frontend, updated to generate QR images locally and avoid remote QR/font/translation endpoints.
- `../api.php` — existing backend with additive authenticated ledger/tax actions.
- `qrcode-local.js` — local QR encoder; no QR image API required.
- `language.js` — offline Hindi dictionary and language switching logic.
- `manifest.webmanifest`, `icon-192.png`, and `icon-512.png` — installable PWA assets; root `sw.js` provides the offline app-shell fallback. PHP/API requests are intentionally network-only.
- `001_double_entry_ledger.sql` — normalized double-entry ledger schema.
- `JournalValidator.php`, `LedgerService.php`, `FifoCosting.php`, `FinancialYear.php`, and `TaxRateRepository.php` — accounting foundation.
- `FifoCostingTest.php`, `FinancialYearTest.php`, and `JournalValidatorTest.php` — starter PHPUnit tests; require Composer dependencies.

## Requirements

- PHP 8.2+ and MySQL 8.0+ (InnoDB, `utf8mb4`).
- PHP PDO, pdo_mysql and JSON extensions.
- Composer 2 for PHPUnit/autoloading.
- HTTPS or localhost for service-worker/PWA features.

## Offline behavior in this build

- QR images (UPI/payment and invoice information) are generated in the browser using the bundled local QR encoder. No external QR server is called.
- Google Fonts links were removed; system font fallbacks are used.
- Google Website Translator was removed to avoid a remote translation request. The offline language bundle translates recognized interface phrases and individual words in both directions; user-entered table data remains unchanged. Some uncommon interface terms may still remain untranslated.
- The root-scoped service worker caches the app shell, offline language bundle, manifest, local QR encoder and install icons. Offline navigation can reopen the cached UI, but it does not cache or replace the PHP API/database. Invoice persistence, ledger, login, reports and other server-backed operations still need the server/database connection. An offline notice is shown when connectivity is lost.
- Camera barcode scanning uses native `BarcodeDetector` when it supports the app's barcode formats, then falls back to the bundled ZXing decoder in `barcode/`. The service worker caches the decoder for offline use.

## Ledger API actions currently available

- `ledger_setup`
- `ledger_post`
- `ledger_trial_balance`
- `ledger_balance_sheet`
- `ledger_reverse`
- `ledger_lock_period`
- `tax_rate_add`, `tax_rate_resolve`, `tax_calculate`

Invoice and product GST rates are entered directly as numeric values; invoice calculations accept rates from 0% to 100%, with up to three decimal places. HSN/SAC rate mappings remain available for advisory warnings.

See the implementation status document before using these for statutory accounting.

## Install / deploy

1. Keep `index.html`, `api.php`, and the `bill/` directory at the same web-root level.
2. Back up the database and deploy to a staging copy first.
3. Run Composer install in `bill/` and execute the provided tests.
4. Run ledger setup for a test financial year, map legacy accounts, migrate transactions, and reconcile against existing books before enabling official ledger reports.
5. Serve over HTTPS or localhost to enable service-worker caching.

## Local assets and external-service boundary

The current HTML does not load CDN-hosted JavaScript, CSS or web fonts. QR generation uses the bundled local encoder. Camera access requires HTTPS or localhost and browser permission. WhatsApp links require the WhatsApp service and internet.

## External services

GSP/NIC e-invoice and E-Way Bill, GST portal upload, WhatsApp Business, SMTP/email, and remote backup providers are not made into offline services. They require internet access and authorized credentials/configuration. Local SDKs can be bundled, but the external authority/provider remains remote.
