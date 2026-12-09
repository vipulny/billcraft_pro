# Changelog

## 2026-11-16 — Modular foundation build
- Added normalized double-entry ledger tables and authenticated API actions.
- Added balanced journal validation, reversal entries, period locks, trial balance and balance-sheet aggregates.
- Added effective-dated GST rate repository and GST calculator.
- Added FIFO layer costing and financial-year helper.
- Added PHPUnit tests, Composer PSR-4 metadata and GitHub Actions CI workflow.
- Kept the existing frontend and legacy data flows intact pending controlled migration.

## 2026-11-16 — Offline assets update
- Bundled local QR encoder and removed remote QR image generation calls.
- Removed Google Fonts and Google Website Translator network dependencies; system fonts are used and Hindi coverage is limited to the local dictionary.
- Added app-shell service worker and PWA manifest; backend API remains online-only.
- Removed remote ZXing script loader; camera barcode decoding uses native BarcodeDetector where supported.
- Updated implementation status to distinguish completed foundation from outstanding phase work.

## 2026-11-16 — Offline app-shell hardening

- Added root-scoped service worker so it can control the app page.
- Added local PWA icons and corrected manifest scope.
- Cached local app shell/static files with offline navigation fallback.
- Explicitly bypassed PHP/API and non-GET requests to avoid stale or unsafe accounting data.
- Added an offline connectivity notice and documented server-only features.

## 2026-11-16 — Offline Hindi and API dependencies
- Removed the Google Translate runtime request and added a local Hindi dictionary for common interface labels.
- Saved the language preference on this browser so Hindi selection works without the MySQL server.
- Advanced the service-worker cache version so installed clients receive the updated app shell.
