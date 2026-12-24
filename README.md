# BillCraft Pro

**Privacy-First Indian GST Billing, Double-Entry Accounting & Cloud-Synced MySQL Workspace**

- **GitHub Repository:** https://github.com/vipulny/billcraft_pro
- **Developer:** Vipul (`@vipulny`)
- **Portal Entry:** `index.html` · **Workspace:** `billcraft_pro.html` · **Admin Console:** `admin.php`

---

## Overview

BillCraft Pro is a self-hosted, modern GST billing and double-entry accounting system built with PHP, MySQL/MariaDB, and vanilla JavaScript. Unlike closed SaaS platforms where your financial ledger lives on someone else's proprietary servers, BillCraft Pro puts **you in full control of your own `billcraft_pro*` MySQL database** while keeping host credentials, secrets, and legal profiles strongly encrypted.

---

## Core Security & Privacy Architecture

Your business privacy and security are built directly into the server-side architecture:

1. **Your Business Data Stays on Your Own MySQL Database**
   - All invoices, customers, suppliers, stock items, GST calculations, financial-year records (optional separate `billcraft_YYYY-YY` databases), double-entry journal ledgers, and company profiles stay inside your connected MySQL database.
   - Browser `localStorage` and `sessionStorage` **never** store database host passwords, SSL certificates, or secret keys.

2. **Dual-Layer Authenticated Encryption (`AES-256-GCM` + `ChaCha20-Poly1305` + `HMAC`)**
   - Stored portal host credentials (`pq2.`) and company legal profiles (`enc:pq3:`) are encrypted on the server using **HKDF-SHA512** keys seeded from **SHA3-512 / SHA-512** with per-secret 256-bit random salts.
   - Outer authentication uses HMAC-SHA512/SHA3-512 and associated data (AAD) so tampered ciphertext is immediately rejected.

3. **Zero Plaintext Passwords & Hardened Authentication**
   - Portal user passwords, workspace owner/client passwords, security recovery answers, and 6-digit recovery PINs are hashed with **`Argon2id`** (or strongest available PHP `PASSWORD_DEFAULT`).
   - Account recovery requires **2 personal security questions + a 6-digit PIN** configured at registration.
   - **Single-use 6-character raster image CAPTCHA** (2-minute expiry, per-challenge server token) protects:
     - Portal Sign-In & Create Account (`index.html`)
     - Workspace Sign-In & Create Account (`billcraft_pro.html`)
     - Host Admin Console Sign-In & First-Time Setup (`admin.php`)
   - Progressive **3-stage brute-force lockout** (`10m -> 30m -> 24h`), CSRF token enforcement, and encrypted `HttpOnly` / `SameSite=Lax` remember sessions.
   - Five failed password attempts for one account trigger a persistent suspicious-activity block and revoke its sessions. Requests to an unapproved MySQL host block the account until an administrator approves that exact host and port. Host approval clears only the untrusted-host block; administrator and suspicious-activity blocks remain for explicit admin review.
   - Blocked account holders can sign in with the correct account password to send a support message. The inbox derives their email and saved host from server-side account data; it does not accept database credentials in the message.

4. **Local-First Privacy (Zero External Tracking or Remote Fonts/QR APIs)**
   - **QR Code Generation:** Generated strictly in-browser via `bill/qrcode-local.js` (no external QR image API calls).
   - **Bilingual EN/HI Interface:** Local dictionary and language switcher in `bill/language.js` without third-party translation requests.
   - **Barcode Scanning:** Uses native `BarcodeDetector` when supported and falls back to the locally bundled ZXing decoder in `bill/barcode/`.
   - **PWA App Shell (`bill/sw.js`):** Caches UI/static assets for fast loading and offline shell recovery while keeping all PHP/MySQL/API requests strictly live (`network-only`).

5. **Workspace MySQL Egress Guard**
   - Before opening a workspace MySQL connection, the PHP API resolves the destination and rejects loopback, private, link-local, reserved, and multicast addresses by default. `mysqlHostIsAllowed()` remains unchanged.
   - Deployments that intentionally connect to a private MySQL host may set `BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS` in the PHP process environment to a comma-separated list of exact `host|port` pairs, for example `db.internal|3306,10.0.0.5|3307`. Only add destinations you control.
   - This application-level check does not pin the DNS answer used by the native PDO driver. Enforce outbound network rules at the host or provider firewall as well, especially when DNS names can change.

6. **Security Mind (Bounded, Policy-Separated Monitoring)**
   - Portal and administrator lockouts plus selected support-attachment rejections, backup import/export, MCP authorization denials, session endings, and audited financial deletions are aggregated into hourly buckets. Raw IP addresses, request bodies, passwords, tokens, attachment data, and financial records are not copied into this telemetry; old buckets and feedback are pruned after 90 days.
   - The Security Mind dashboard derives Normal, Elevated, or Containment monitoring modes from rate-limit lockouts only. Other operational signals are review cues and do not escalate the mode. These states are not proof of an attack and do not disable business operations. Account blocking is enforced separately by the deterministic host-approval and account-authentication policies above.
   - A host administrator may label a signal bucket as confirmed or a false positive. The resulting smoothed label share is descriptive feedback only and never modifies security policy or enforcement.
   - Rejected SQLite backup integrity checks are recorded without retaining uploaded bytes. This bounded monitoring is not endpoint detection, malware scanning, session anomaly detection, or protection against unknown vulnerabilities and zero-day attacks.

---

## Key Functional Capabilities

- **Indian Financial Year (April 1 – March 31) Alignment:** Dashboard KPIs, GST periods, Tax Computation, Profit & Loss, and Charts follow Indian Apr–Mar financial years (`FY YYYY-YY`), including year carry-forward and per-FY database workflows.
- **Executive Bento Dashboard & Analytical Charts:** Live cash/bank liquidity hero, receivables & GST KPI cards, interactive trend charts, and full multi-period charts & SVG exports inside **Reports → Charts**.
- **Invoice Numbering & Idempotent Save Recovery:** Auto-fills the next sequential FY invoice number (`INV-9999` → `INV-10000` → `INV-10001`), assigns final numbers atomically on the server, verifies save status by draft ID on timeouts to avoid duplicate invoices/stock deductions, and opens the bill preview immediately on save.
- **Double-Entry Accounting & Tax Foundation:** Includes balanced journal posting (`JournalValidator.php`, `LedgerService.php`), FIFO inventory costing (`FifoCosting.php`), FY helpers (`FinancialYear.php`), GST rate management (`TaxRateRepository.php`), and normalized SQL schema (`bill/001_double_entry_ledger.sql`).
- **Role-Based Client Portal & Admin Governance:** Owner vs. client roles (read-only / read-write), client access windows, support ticketing (`bill/contact.html`, `bill/contact.php`), and `admin.php` host allow/block & inquiry management.
- **Auto-Synced PWA Version Tag:** Workspace Settings displays the active Service Worker cache tag synced directly from `bill/sw.js`.

---

## Project Structure

```text
BillCraft_Pro/
├── index.html                    # Portal landing page, Sign-In/Register + CAPTCHA, Security & Developer Profile
├── billcraft_pro.html            # Main GST & Accounting Workspace shell
├── admin.php                     # Host Admin & Contact Inbox Console (Argon2id + CAPTCHA protected)
├── LICENSE.txt                   # Proprietary personal-device-only license
├── README.md                     # Project documentation
└── bill/
    ├── api.php                   # Backend REST/JSON API, auth, encryption, invoicing & reporting engine
    ├── account_db_config.php     # Portal account MySQL/SSL connection configuration
    ├── portal_storage.php        # Portal schema & encrypted host account storage helpers
    ├── billcraft.js              # Workspace SPA state, caching, billing, GST, reports & settings logic
    ├── billcraft-charts.js       # 3D/SVG financial charts & analytics renderer
    ├── billcraft-tax.js          # Tax & TDS computation module
    ├── billcraft.css             # Cream-mint modern executive UI & responsive layout styles
    ├── language.js               # Offline English <-> Hindi UI translator
    ├── qrcode-local.js           # Local canvas/SVG QR generator
    ├── vngp-pay.js              # UPI payment QR helper
    ├── sw.js                     # Root-scoped PWA Service Worker app-shell cache
    ├── manifest.webmanifest      # Web App Manifest
    ├── contact.html / contact.php# Developer contact form & backend handler
    ├── 001_double_entry_ledger.sql
    └── FinancialYear.php / FifoCosting.php / JournalValidator.php / LedgerService.php / TaxRateRepository.php
```

---

## Requirements & Quick Setup

### Requirements
- **PHP 8.2+** with `pdo_mysql`, `openssl`, `json`, and `gd` extensions (GD is used for raster CAPTCHA image rendering).
- **MySQL 8.0+** or **MariaDB** (InnoDB, `utf8mb4`).
- **HTTPS** or `localhost` for Service Worker (`sw.js`) and camera barcode scanner permissions.

### Setup Steps
1. Place the `BillCraft_Pro/` files on your PHP web root (`index.html`, `billcraft_pro.html`, `admin.php`, `bill/`, etc.).
2. Configure your portal account database in `bill/account_db_config.php` (or via `BILLCRAFT_ACCOUNT_DB_*` environment variables). For Cloud MySQL SSL servers (e.g., Aiven), place your CA certificate at `bill/ca.pem`.
3. Open `admin.php` in your browser for one-time admin setup (email, password, 2 security questions, 6-digit PIN, and CAPTCHA).
4. Open `index.html` to register your account and enter your approved MySQL host, credentials and exact workspace database name. Existing databases are opened directly. A missing database is created if the MySQL user has permission. Accounts without a linked database must save the host settings once.
5. Optional: Install PHPUnit dependencies via Composer inside `bill/` (`composer install`) to run unit tests (`FifoCostingTest.php`, `FinancialYearTest.php`, `JournalValidatorTest.php`).

---

## Developer & License

- **Creator & Lead Developer:** Vipul (`@vipulny`)
- **Source & Updates:** https://github.com/vipulny/billcraft_pro
- **License:** Proprietary Software — Personal-Device-Only License. See [LICENSE.txt](LICENSE.txt) for exact terms and restrictions.

## Admin AI storage and server migration

Use a separate admin database with credentials unavailable to workspace users. Micro-AI Settings in the admin panel controls learning and routing. Workspace chat reads business records through the workspace connection. AI profiles, event history and snapshots use the admin connection, scoped by account, database connection and financial year.

Before moving servers, open Admin → AI Mind Hub and update `bill/training/pretrained-all-ai.bcai`. Wait for success and securely copy the file to the same path on the new server before opening the admin panel. The first admin initialization imports the seed into a fresh admin database. The file combines existing training with verified shared learning. Back up the admin database separately for private profiles and settings. Keep the training directory inaccessible over HTTP.

Existing workspace AI tables are left untouched. Review and archive legacy data separately before removing those tables.

### Admin signing storage

On first use BillCraft creates a random 32-byte signing key in the admin database table `billcraft_defence_keys`. The application reuses it across workers and server moves. Include this table in a complete, encrypted admin database backup. AI model archives alone do not contain the signing key. Restrict access to the admin database and its backups. Anyone who can read this key can forge signatures. Use separate credentials for workspace databases.

For an upgrade, open Admin → Micro-AI Settings and refresh diagnostics on the original host before moving the database. BillCraft imports the existing `runtime.key` or decrypts the existing recovery row with `runtime.recovery` (or `BILLCRAFT_DEFENCE_RECOVERY_FILE`). Keep the original private backup until migration is verified. If signed state exists without a usable key, restore the original key or matching backup. Automatic provisioning will not replace it. Set `BILLCRAFT_AUTO_PROVISION=0` to disable creation and migration.

Signing does not require a local file after migration. Audit logs, integrity baselines and operator holds still use private storage. Keep `BILLCRAFT_DEFENCE_DIR` outside the web root, persistent and shared by all workers for these controls.

### Workspace traffic control

Authenticated workspace reads use a shared admission pool automatically on hosts
that support nonblocking file locks in the private defence directory. Set
`BILLCRAFT_READ_SLOTS` in the PHP worker environment to tune the default of 32
(range 4–512). Workers sharing that directory share the pool. Independent nodes
have independent limits. If locks are unavailable, requests proceed without this
limit. Background sync and support polling may use up to one eighth of the pool.
A bounded search for a free slot can defer reads before every slot is occupied.

A busy response has HTTP 429, `Retry-After: 1` and `X-BillCraft-Read-Busy: 1`.
Preserve those headers through the reverse proxy. Eligible interactive reads wait while the server signals admission pressure,
with randomized spacing adjusted by the workload predictor. Heartbeats use their
own backoff. The pool excludes saves, login and payments. Budget separate PHP and
database capacity for those requests when choosing the read limit.

This limit applies after PHP starts. Size the reverse proxy, PHP workers and
database connections against measured peak demand. Monitor busy responses,
latency and failed writes before increasing concurrency. The slot count measures
in-flight reads, not active user capacity.

### Workspace save queues

The updated workspace requests a ticket using `X-BillCraft-Save-Ticket`. Deploy
the browser scripts and PHP together. The admin MySQL account needs permission
to create the queue table. Workers must use the same writable admin MySQL
primary with connection-scoped named locks. Keep the custom headers intact.

The server partitions books by host, port, database and FY into 256 buckets.
Each has four independent FIFO lanes for payments, inventory, accounting entries
and other mutations. Order means server ticket order in one lane. Independent
lanes can finish in any order. Existing validation and transaction checks still
apply. Unticketed legacy clients do not participate in the queue.

HTTP 202 with `X-BillCraft-Wait` means the operation has not run. The browser
retains the original request and submits it with that ticket after a delay.
`X-BillCraft-Wait-Ms` shortens the delay near the head. The portal stores only
ticket metadata. Inactive tickets expire after 120 seconds. Keep the workspace
open until confirmation. A closed browser, interrupted connection or expired
session can prevent completion. Check the record before resubmitting an
unconfirmed operation. Queue tickets are not a durable offline job store.

### Portal two-step verification

Open **Profile → Google Authenticator · Manage 2FA**, confirm the portal password, scan the QR or enter the time-based key, and verify the six-digit code. Store the ten single-use recovery codes offline. They appear once. Each new portal login requires a fresh code or one recovery code. Existing sessions and the separate workspace PIN follow their usual flow. Password reset leaves 2FA enabled.

To turn 2FA off, open the same menu and enter the portal password plus a fresh Authenticator code or an unused recovery code. Turning it off invalidates the whole set. To replace a phone or regenerate recovery codes, turn it off and enroll again.

Serve over HTTPS. The portal schema update creates `billcraft_portal_2fa` in the account database. Keep the existing portal encryption key stable and backed up. The app uses `BILLCRAFT_PORTAL_ENC_KEY` or, if unset, derives its key from portal database settings. Changing those settings without migrating encrypted data can prevent decryption. Run `php tests/portal-two-factor.php` with OpenSSL and PDO SQLite for the lifecycle tests.

### Administrator two-step verification

In the admin header, open **Manage 2FA** beside **Sign Out**. Confirm the admin password and enroll the separate **BillCraft Admin** entry in Google Authenticator. Save the ten single-use codes. New admin logins require a fresh code or an unused recovery code. **Turn off 2FA** requires the admin password and a valid code. Changing this setting expires other admin sessions. Password resets preserve the factor.

The admin schema creates `billcraft_admin_2fa`. Keep the configured `BILLCRAFT_PORTAL_ENC_KEY` stable or, when unset, preserve the existing DefenceStore signing key. Use a recovery code to turn off 2FA if the original key becomes unavailable. Run `php tests/admin-two-factor.php` with OpenSSL and PDO SQLite to test the admin flow.
