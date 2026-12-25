# Setup Guide

## Requirements

- **PHP 8.2+** with `pdo_mysql`, `openssl`, `json`, `mbstring`, `gd` (GD is required for raster CAPTCHA images)
- **MySQL 8.0+** (or MariaDB), InnoDB, `utf8mb4`
- **Apache 2.4+** with `mod_rewrite` and `.htaccess` enabled
- **HTTPS** or `localhost` for Service Worker (`bill/sw.js`) and barcode scanner permissions

## Option 1: Using vngpServer (Recommended for Windows)

1. Download **vngpServer** from https://github.com/vipulny/vngpSarver/releases/tag/v1.0.0.
2. In vngpServer Control Panel, download & start **Apache**, **PHP**, and **MySQL**.
3. Open **Env Variables** in vngpServer — the `BILLCRAFT_ACCOUNT_DB_*` defaults are already pre-configured (`localhost`, `root`, `3306`, `root`, `vngpserver`).
4. Click **`Open site.vngp`** (or open `http://localhost/`) to launch BillCraft Pro.

## Option 2: Manual PHP + MySQL Setup

1. Place the `BillCraft_Pro` files inside your web root (`index.html`, `billcraft_pro.html`, `admin.php`, `bill/`).
2. Configure portal database connection via `BILLCRAFT_ACCOUNT_DB_*` server environment variables (see [[Environment & Database Config|Environment-and-Database-Config]]).
3. Open `admin.php` for first-time administrator setup (email, password, 2 security questions, 6-digit PIN, and CAPTCHA).
4. Open `index.html` to create your workspace account and connect your MySQL database.

## Optional: PHPUnit Tests

Inside `bill/`, install Composer dependencies (`composer install`) to run unit tests (`FifoCostingTest.php`, `FinancialYearTest.php`, `JournalValidatorTest.php`).
