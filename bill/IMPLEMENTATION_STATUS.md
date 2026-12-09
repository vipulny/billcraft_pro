# Implementation status — verified scope

Last updated: 2026-11-16

## Delivered in this package

- Existing BillCraft Pro frontend/backend retained as the compatibility baseline.
- Additive Composer classmap/autoload project skeleton and normalized double-entry ledger schema.
- Ledger service foundation: balanced journal validation, transactional journal posting, trial-balance/balance-sheet aggregation, reversal entries, period-lock checks and hash-linked audit event support.
- Starter chart of accounts, effective-date tax-rate repository, GST split/IGST calculation helper, FIFO layer costing helper and financial-year boundary helper.
- Starter PHPUnit tests, PHPUnit config and a GitHub Actions workflow at the repository root. The workflow runs PHP syntax checks, PHPUnit and JavaScript syntax checks.
- Local QR encoder bundled as `qrcode-local.js`; known QR image generation call sites now use local canvas QR generation rather than `api.qrserver.com`.
- Google Fonts remote stylesheet references removed; system font fallbacks remain.
- Google Website Translator remote script removed. A built-in offline Hindi dictionary covers common navigation, actions, and accounting labels; full application translation remains incomplete.
- Offline phrase/word translation and language-switching logic are kept in `language.js`, separate from the main `index.html`; user-entered table data is left unchanged.
- PWA manifest, local 192/512 PNG install icons, and a root-scoped app-shell service worker added. App navigation and local static assets are cached; all PHP/API/database/auth/upload requests are network-only. An offline status notice explains that server-backed operations need connectivity.
- Camera scanning uses native browser `BarcodeDetector` where supported and the bundled ZXing decoder otherwise. The decoder is cached with the offline app shell.

## Not yet complete — do not treat as delivered

### Phase 1 — accounting
- Historical migration and reconciliation from legacy EAV/LONGTEXT data into normalized ledger.
- Automatic journal generation for every invoice, purchase, payment, expense, payroll, fixed asset, loan, GST/TDS payment, stock adjustment, credit note and return.
- UI workflows for chart of accounts, journals, bank import/matching, BRS, trial balance, balance sheet, period close, year-end closing and opening carry-forward.
- Complete bank statement CSV matching and reconciliation.
- Full verification of reversal/lock/audit behavior against production data.

### Phase 2 — GST / tax
- Validated portal-compatible GSTR-1/3B JSON exports, GSTR-2B import and ITC matching.
- GSP/NIC sandbox/production IRN, signed QR and E-Way Bill generation/cancellation.
- Statutory TDS/TCS FVU-ready outputs and Form 16/16A PDFs.
- Complete RCM, cess, SEZ/export, composition and turnover-based HSN validation in every invoice flow.

### Phase 3 — architecture / quality
- Full typed relational migration of every legacy collection and data migration tooling.
- Complete extraction of domain logic from the legacy monolithic `api.php`.
- Vue/React/Vite frontend rewrite and component migration.
- Full PHPUnit domain coverage, Playwright end-to-end suite and verified CI execution.
- Complete local Hindi/English dictionary, structured request-ID logging and 500k-row performance benchmark.

### Phase 4 — business features
- Quotation/order/invoice and PO/GRN/bill workflows.
- Multi-branch/godown, batch/serial/expiry tracking, recurring invoices and reminders.
- Email/WhatsApp Business delivery, cost centres, budgets and cash-flow tools.
- XLSX/PDF generation, encrypted offsite backups with restore verification.
- Full offline data entry with durable local transaction queue and conflict-safe sync; the current service worker only caches the app shell.
- REST API, webhooks and mobile PWA workflows.

## External services and offline boundary

The local QR encoder works without a QR API. Government portals, GSP/NIC, WhatsApp Business, SMTP and remote backup are remote services: their client code/SDK may be stored locally, but submitting or verifying information still requires connectivity and provider credentials. No live external integration is claimed.

## Offline asset update (2026-11-16)

- Moved service-worker registration to a root-level `sw.js` so it can control the app page, rather than being limited to the `public/` subdirectory.
- Added local PWA install icons and explicit manifest scope/start URL.
- Service worker now uses network-first navigation with cached app-shell fallback and cache-first same-origin static assets. It deliberately bypasses PHP/API endpoints and all non-GET requests.
- Added a visible offline notice; it does not imply that server/database operations can run offline.
- No CDN-hosted JavaScript, CSS, web fonts, or QR endpoint is referenced by the current HTML. WhatsApp links and government/provider integrations remain online-only by design.
- Common Hindi interface labels use the local dictionary in `language.js` and need no public translation API. The service worker caches this bundle for offline use.

## Checks performed in this packaging pass

- `php -l api.php`: passed.
- Inline JavaScript syntax checks using Node.js: passed for the extracted inline script blocks.
- Local QR bundle smoke test: passed for library loading and data-URL generation path (canvas output was mocked in this environment; no physical scanner/device test was performed).
- Full PHPUnit suite, MySQL migration/integration tests, browser/PWA tests, accounting reconciliation and 500k-row benchmark: not run in this environment.

## Production gate

Do not use the new ledger for statutory books until legacy account mapping, transaction hooks, historical migration, opening balances and full debit/credit reconciliation have been completed and independently signed off by an accountant.
