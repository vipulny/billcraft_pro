# BillCraft Pro

**Privacy-First Indian GST Billing, Double-Entry Accounting & MySQL Workspace**

[![Latest Release](https://img.shields.io/badge/release-v1.0.0-0f766e.svg)](https://github.com/vipulny/billcraft_pro/releases/tag/v1.0.0)
[![License](https://img.shields.io/badge/license-Proprietary-334155.svg)](LICENSE.txt)

This repository distributes **BillCraft Pro** deployment packages through **GitHub Releases**, while keeping this `main` branch clean with only the documentation, license, and wiki.

---

## Download (`v1.0.0`)

Download the ready-to-deploy package from the **Releases** page:

- **Latest Package:** [`billcraft_v1.0.0.zip`](https://github.com/vipulny/billcraft_pro/releases/tag/v1.0.0) *(~20.92 MB, includes app files, `.htaccess`, `Dockerfile`, `docker/`, `docker-compose.yml`, `nginx.conf.example`, and pre-trained AI seed `bill/training/`)*
- **Windows Server Companion App:** [`vngpServer v1.0.0`](https://github.com/vipulny/vngpSarver/releases/tag/v1.0.0)

> **Important:** Download **`billcraft_v1.0.0.zip`** from the Release assets. Do **not** download GitHub's automatic *"Source code (zip)"* archive — it contains only `README.md`, `LICENSE.txt`, and `docs/wiki/`.

---

## Quick Deploy

Extract `billcraft_v1.0.0.zip` and choose your platform:

### 1. Shared Hosting (cPanel / Hostinger / Apache / LiteSpeed)
1. Upload and extract `billcraft_v1.0.0.zip` into your web root (`public_html` or subdomain directory).
2. The included `.htaccess` automatically configures routing, GZIP, caching, and blocks direct HTTP access to sensitive files.
3. Configure server environment variables (see below).

### 2. Docker / Container Hosts (Railway, Render, Fly.io, Cloud Run, Coolify, Dokploy, VPS)
1. Build and run with the included `Dockerfile` (`php:8.3-apache`, `pdo_mysql`, `opcache`, `apcu`, `ca-certificates`, dynamic `$PORT`, healthcheck).
2. On a VPS with Docker Compose: create a `.env` file (never commit it) and run:
   ```sh
   docker compose up -d --build
   ```

### 3. Nginx + PHP-FPM VPS
1. Extract `billcraft_v1.0.0.zip` to `/var/www/html`.
2. Copy the `server { ... }` block from `nginx.conf.example` into your Nginx site config and adjust `server_name`, `root`, TLS, and `fastcgi_pass`.

---

## Required Environment Variables

Never hardcode credentials in `bill/account_db_config.php`. Set these in your host/server environment:

| Variable | Description |
| --- | --- |
| `BILLCRAFT_ACCOUNT_DB_HOST` | Portal MySQL host |
| `BILLCRAFT_ACCOUNT_DB_PORT` | Portal MySQL port (e.g. `3306`) |
| `BILLCRAFT_ACCOUNT_DB_NAME` | Portal MySQL database name |
| `BILLCRAFT_ACCOUNT_DB_USER` | Portal MySQL username |
| `BILLCRAFT_ACCOUNT_DB_PASS` | Portal MySQL password |
| `BILLCRAFT_PORTAL_ENC_KEY` | Strong server encryption key |
| `BILLCRAFT_ACCOUNT_DB_SSL` | Optional: `true` (SSL + cert check), `false` (no SSL), or unset (`auto`) |
| `BILLCRAFT_ACCOUNT_DB_CA` | Optional: CA PEM file path (or place cert at `bill/ca.pem`) |
| `BILLCRAFT_ALLOWED_ORIGIN` | Optional: explicit allowed CORS origin |

Full reference: [Environment & Database Config](docs/wiki/Environment-and-Database-Config.md)

---

## Key Features

- **Indian GST Billing & Compliance:** CGST/SGST/IGST, Bill of Supply, HSN/SAC, GSTR-1 & GSTR-3B exports, FY (Apr–Mar) management, and TDS calculations.
- **Inventory & Manufacturing:** FIFO costing, batch/stock-in history with pagination, raw materials workflow, and barcode scanner integration.
- **Double-Entry Accounting:** Ledger, journal, contra, suppliers, receivables, payroll, fixed assets, loans, banking passbook, day book, and Balance Sheet/Trial Balance exports.
- **Multi-User Workspace & 2FA:** Owner & client roles (read-only / read-write, working-hours windows), Google Authenticator 2FA, backup recovery codes, and 2FA-gated Owner PIN reset.
- **Privacy & Security:** MySQL-backed portal & workspace sessions, server-side authenticated encryption, `Argon2id` hashing, raster image CAPTCHA, rate-limit lockout, and local-only QR/barcode/translation assets.

---

## Documentation (Wiki)

- [Wiki Home](docs/wiki/Home.md)
- [Setup Guide](docs/wiki/Setup-Guide.md)
- [Environment & Database Config](docs/wiki/Environment-and-Database-Config.md)
- [Features & Architecture](docs/wiki/Features-and-Architecture.md)
- [Security & Privacy Architecture](docs/wiki/Security-and-Privacy-Architecture.md)
- [Troubleshooting & FAQ](docs/wiki/Troubleshooting-and-FAQ.md)

---

## Developer & License

- **Creator & Lead Developer:** Vipul (`@vipulny`)
- **Repository:** https://github.com/vipulny/billcraft_pro
- **License:** Proprietary Software — Personal-Device-Only License. See [LICENSE.txt](LICENSE.txt) for exact terms and restrictions.
