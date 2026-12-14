# BillCraft AI migration

Use the matching BillCraft release. The encrypted archive contains AI data for one company database, all its saved years, the central portal security model and local training assets. It does not replace a business database or portal account backup. Keep the archive and the 32-byte recovery key separately outside the public website. Losing the recovery key makes the archive unreadable.

## Before moving

1. Keep the source installation unchanged until the destination has been tested. For a later cutover, pause writes and make a fresh backup using new filenames. Use the PHP CLI from the application root. Examples below use PowerShell.
2. For each browser and year with local learning, sign in as the owner on the old site. Open **Micro-AI → Browser AI backup & restore → Export learning**. Save the encrypted .bclearn file and its own passphrase separately. Hashed chat phrases tied to the old scope may not match after a database rename. Client profiles, unsaved tabs and session caches are excluded.
3. Use the same app files on the destination, including tools, training assets and the new browser script. Protect the tools and training directories from public HTTP access. Configure the new portal database and the company database separately. Initialize private defence storage using the installation guide in tools/DEFENCE.md. Use the destination runtime key. Do not copy the old runtime key into the website.
4. Restore company business records separately and keep the AI tables empty for the book import. Retain account identities and financial years. Create the destination portal owner and note their numeric portal account ID. Pause the destination security worker during migration. Use a fresh portal for the security import. Both imports refuse conflicting live learning. Each uses its own transaction.

## Restore

Run from the installed app root after finalizing the files and before the first workspace session. Set BILLCRAFT_MYSQL_HOST, BILLCRAFT_MYSQL_PORT, BILLCRAFT_MYSQL_USER and BILLCRAFT_MYSQL_PASS for the destination company through the private process environment. Set BC_SCOPE_HOST if the website uses a different host spelling from the CLI. The exact workspace host, port, new database name and portal owner ID must match the website for the new checkpoint signature. Portal access comes from the site's portal storage configuration.

```powershell
$archive = 'D:\PrivateBackup\BillCraft-All-AI.bcai'
$key = 'D:\PrivateKeys\All-AI.key'
php tools/ai-transfer.php verify $archive $key
php tools/ai-transfer.php book $archive $key NEW_COMPANY_DATABASE NEW_PORTAL_OWNER_ID
php tools/ai-transfer.php security $archive $key
php tools/security-learn.php
```

Replace NEW_COMPANY_DATABASE and NEW_PORTAL_OWNER_ID. Use 0 only for installations without a portal identity. Import security once per fresh portal. Check the portal AI training schedule and set up its five-minute worker on the new host. Access controls, audit records, event IDs, old pending security reviews and scheduled OS tasks do not migrate with the weights.

The book import retains live model parameters where present. A missing active model uses the verified trained snapshot of the same format. It signs the result for the new workspace and verifies it using the runtime policy. Old cached counts are discarded. The security import signs the champion and shadow independently. Old feedback cursors start at zero in the new portal.

Sign in as the same owner on the destination, select the same year, and use **Micro-AI → Browser AI backup & restore → Import learning**. Reopen the app. Verify Diagnostics and Admin Panel → Security Mind. Compare balances and saved invoices separately before switching traffic.

## Optional commands

```powershell
php tools/ai-transfer.php extract $archive $key 'D:\PrivateBackup\NewAssetFolder'
php tools/ai-transfer.php backup 'D:\PrivateBackup\Next.bcai' 'D:\PrivateKeys\Next.key' SOURCE_DATABASE SOURCE_PORTAL_OWNER_ID
```

Extract writes a private reference copy of the assets. Compare it with the deployed release before replacing any files. Signed training seeds are installation specific. The portable security state contains the learned weights. Keep future backups private and never send either key to the browser or a public URL.
