# Environment & Database Config

`bill/account_db_config.php` reads **all** portal database credentials strictly from server environment variables so secrets are never committed to source control.

## Supported Environment Variables

| Variable | Example (Local) | Purpose |
|---|---|---|
| `BILLCRAFT_ACCOUNT_DB_URI` | *(optional)* | Full `mysql://` connection URI |
| `BILLCRAFT_ACCOUNT_DB_HOST` | `localhost` | MySQL host |
| `BILLCRAFT_ACCOUNT_DB_PORT` | `3306` | MySQL TCP port |
| `BILLCRAFT_ACCOUNT_DB_NAME` | `vngpserver` | Portal account database name |
| `BILLCRAFT_ACCOUNT_DB_USER` | `root` | MySQL username |
| `BILLCRAFT_ACCOUNT_DB_PASS` | `root` | MySQL password (set a strong password in production) |
| `BILLCRAFT_ACCOUNT_DB_SSL` | *(empty = auto)* | `true` (SSL + cert verify), `false` (no SSL), or empty (`auto`) |
| `BILLCRAFT_ACCOUNT_DB_CA` | *(optional)* | Path to CA PEM certificate (e.g., `bill/ca.pem`) |

## Workspace MySQL Egress Guard

By default, workspace MySQL connections reject loopback, private, link-local, reserved, and multicast destinations. If your deployment intentionally connects to a private MySQL server, set:

```text
BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS=db.internal|3306,10.0.0.5|3307
```

## Database Schema

- Core double-entry ledger schema migration: `bill/001_double_entry_ledger.sql`
- Per-Financial-Year databases (`billcraft_YYYY-YY`) can be used for clean Apr–Mar year separation.
