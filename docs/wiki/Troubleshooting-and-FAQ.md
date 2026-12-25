# Troubleshooting & FAQ

## `Account service unavailable (HTTP 503)`

1. Verify **MySQL** is running.
2. Verify all `BILLCRAFT_ACCOUNT_DB_*` environment variables match your MySQL server (**Host**, **Port**, **User**, **Password**, **Database Name**).
3. In **vngpServer**, open **Database & Backups** or **Env Variables**, check port (`3306`), and click **Save & Apply**.

## CAPTCHA Image Not Showing

Ensure the PHP **`gd`** extension is enabled in `php.ini` (and restart Apache).

## Slow `localhost` Connections on Windows

Bind both IPv4 (`127.0.0.1`) and IPv6 (`::1`) in Apache and MySQL (and ensure `'root'@'::1'` exists in MySQL). vngpServer configures dual-stack loopback automatically.

## Can Visitors Edit This Repository or Wiki?

No — only the repository owner (`vipulny`) can edit code or push branches. Ensure **Settings → Features → Wikis → Restrict editing to collaborators only** is checked so only the owner can edit Wiki pages.
