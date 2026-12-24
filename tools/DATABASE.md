# Workspace database operations

New payment amount columns use DECIMAL(30,6). New invoice, customer and product references use VARCHAR(190), matching record_id. Existing columns retain their original representation. This release leaves user IDs, existing invoice history, and existing backups intact.

## Deployment checks

- Use PHP 8.1 or newer, PDO MySQL, mbstring and sodium. Run schema initialization outside business hours. Adding a payment reference index can require a table lock.
- For remote workspaces, configure a trusted CA, turn on SSL and set BILLCRAFT_REQUIRE_MYSQL_TLS=1. For the portal set BILLCRAFT_ACCOUNT_DB_SSL=1 and BILLCRAFT_ACCOUNT_DB_CA to a trusted CA file. Check the actual SSL cipher on a new connection. Local Unix sockets can remain local.
- Use a separate database login per installation. Limit access to the required schemas. Schema setup needs DDL privileges. The audit table uses BEFORE UPDATE and BEFORE DELETE triggers. If the hosting plan denies TRIGGER, an administrator can install the following two statements manually. The database diagnostic checks trigger presence. Accounts with DROP or TRUNCATE privileges can still erase history. Keep an independent protected copy off-host.

~~~sql
CREATE TRIGGER bc_audit_no_update BEFORE UPDATE ON billcraft_audit_trail FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='BillCraft audit history is append-only';
CREATE TRIGGER bc_audit_no_delete BEFORE DELETE ON billcraft_audit_trail FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='BillCraft audit history is append-only';
~~~

Enable tablespace, log and disk encryption using the hosting provider's key management. Keep application encryption keys and backup keys separate. Existing revision-keyed report caching, request caching and connection reuse remain available without a Redis service.

## Scheduled encrypted backup

Use an OS account with a private backup directory outside the document root and a mode 0600 MySQL client file containing a [client] section with restricted backup credentials and CA verification for remote hosts. Use the dump utility matching the database version. Set BILLCRAFT_DUMP_BIN to the absolute path to mariadb-dump for MariaDB. The default is mysqldump. Provision the key once and store a recovery copy separately.

~~~sh
php tools/db-backup.php keygen /etc/vngp/backup.key
php tools/db-backup.php create /etc/vngp/backup.key /backups/first.vngp books /etc/vngp/backup.cnf
php tools/db-backup.php verify /etc/vngp/backup.key /backups/first.vngp
~~~

Example crontab for a nightly backup of one database. Adjust paths, database name and time, and configure failure notifications. Schedule the portal and each workspace separately. No existing backup is overwritten or automatically deleted.

~~~cron
15 2 * * * /usr/bin/flock -n /backups/books.lock /usr/bin/php /srv/vngp/tools/db-backup.php create /etc/vngp/backup.key /backups/books-$(date +\%Y\%m\%d).vngp books /etc/vngp/backup.cnf
~~~

Use InnoDB and avoid concurrent schema changes during the dump. Copy verified encrypted files to independent storage. Test restoration into a new empty database on an isolated server with no production access. The dump includes table definitions and can replace tables. Retain the application keys needed to open encrypted fields.

~~~sh
set -o pipefail
php tools/db-backup.php read /etc/vngp/backup.key /backups/first.vngp | mysql --defaults-file=/etc/vngp/restore.cnf empty_restore
~~~

## Regression test

Set BC_LOOKUP_DSN, BC_LOOKUP_USER and BC_LOOKUP_PASSWORD for an isolated MySQL or MariaDB test instance with database creation and trigger privileges. Run php tests/db-performance.php and php tests/workspace-lookup.php. The first measures SQL writes for one synthetic receivable and checks zero writes on unchanged calculations. Its timings exclude network traffic to a production web server.
