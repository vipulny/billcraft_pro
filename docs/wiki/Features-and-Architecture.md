# Features & Architecture

## Key Capabilities

- **Indian Financial Year (Apr 1 – Mar 31):** Dashboard KPIs, GST periods, Tax Computation, Profit & Loss, and Charts align to `FY YYYY-YY`.
- **Double-Entry Accounting:** Balanced journal posting (`JournalValidator.php`, `LedgerService.php`), FIFO inventory costing (`FifoCosting.php`), FY helpers (`FinancialYear.php`), and GST rate repository (`TaxRateRepository.php`).
- **Atomic Invoice Numbering:** Sequential FY invoice numbers (`INV-9999` → `INV-10000`) with idempotent draft-ID verification to prevent duplicate invoices or stock deductions.
- **Analytical Charts:** Executive Bento dashboard and SVG exports in `bill/billcraft-charts.js`.
- **Role-Based Portal & Admin Console:** Owner/client roles, read-only/read-write permissions, support inbox (`bill/contact.php`), and host allow/block governance in `admin.php`.

## Directory Overview

- `index.html` — Portal landing, Sign-In/Register + CAPTCHA
- `billcraft_pro.html` — Main GST & Accounting workspace
- `admin.php` — Host Admin & Support Inbox Console
- `bill/api.php` — REST/JSON API, encryption, auth, invoicing, and reporting
- `bill/account_db_config.php` — Environment-based portal DB config
- `bill/portal_storage.php` — Portal schema & encrypted host storage
- `bill/billcraft.js` / `billcraft.css` / `billcraft-charts.js` / `billcraft-tax.js`
- `bill/language.js` / `bill/qrcode-local.js` / `bill/vngp-pay.js` / `bill/sw.js`
- `tests/` & `tools/` — Automated checks and helper scripts
