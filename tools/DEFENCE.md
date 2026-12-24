# BillCraft Guardian operations

The Guardian adds preflight checks to the owner, accounting, AI and MCP actions listed in bill/SecurityGuardian.php. Existing handlers remain responsible for authentication, record ownership, fiscal year, business validation and database transactions. The Guardian cannot authorize an operation. First-time SQLite provisioning retains its handler's check for an empty account. Full backups require owner access. A session can be asked to verify a repeated payment, large adjustment, bulk change, rapid export or a sensitive sequence. Verify the voucher and ledger before proceeding. These are review cues. Never treat similarity as a duplicate settlement verdict.

## Deployment and approval

Run PHP CLI from the workspace root. The current workstation has private runtime storage initialized. For another installation set BILLCRAFT_DEFENCE_DIR to a fresh private path outside every public root. Run `php tools/defence.php init` once using the deployment identity. Use OS permissions to grant only the PHP service and authorized operators access. Back up runtime.key separately, encrypted. Never put these files in a web share or source control. Missing storage defers model saves and pauses covered database deletion, privilege and backup actions. Do not initialize a replacement directory during an incident.

Run `php tools/defence.php inventory`. Inspect the resulting private file against a trusted release, deployment permissions and vendor records. Names from PHP references and static host strings can include inactive examples. They are not grants. The report includes runtime extensions, routes, public assets, control boundaries and tool scope. Review unclassified entries and check enabled capabilities against actual usage before removing any. The QR encoder's upstream version is unknown. `php tools/defence.php advisories` sends only the named public ZXing package and version to OSV. An empty result is inconclusive. Never install an update from an alert.

After independent approval, set BILLCRAFT_RELEASE_SHA256 to the reviewed inventory version in protected hosting configuration, outside PHP write access. On standalone systems `php tools/defence.php approve DIGEST` creates a local HMAC baseline with the runtime key. This fallback cannot protect against compromise of the runtime identity. The external pin takes priority. Run `php tools/defence.php status` after restart. The administrator dashboard checks when opened. No code, dependency or baseline auto-update runs. File changes between checks, process activity, encryption by another process, worker queues and machine-wide ransomware require independent host monitoring.

## Evidence and containment

Security Mind shows policy observations and feedback metrics against reviewed event buckets. Counts alone never promote a model. Only completed reviews enter the rolling classifier. The volume reference uses reviewed false alarms. An isolated canary records at most one interaction per UTC hour without a user identity. Do not infer attribution. More than 100 delta deletions in a rolling 60-second session window trigger a denial. A mass deletion or a critical neural denial pauses further deletions, backups and MCP learning in the affected session for 120 seconds. Data retrieval remains subject to normal permissions. The learning scheduler independently defers work under load.

Daily JSONL audit segments carry HMAC links and pseudonymous scope references. Run `php tools/defence.php audit YYYY-MM-DD` after the UTC day closes. Copy the anchor and log to separate append-only storage. Check with `php tools/defence.php audit YYYY-MM-DD EXPECTED_ANCHOR`. Without independent anchors, tail deletion cannot reliably be detected. Rotate archived logs according to the owner's retention policy. Protect the existing transactional MySQL audit separately. The file chain records selected requests and outcomes, not individual ledger lines or every PHP failure. A pending operation with no outcome requires manual reconciliation.

Use the tenant reference from validated audit evidence. Example CLI sequence for an authorized operator with a verified need to pause workspace backups follows.

~~~text
php tools/defence.php simulate TENANT backup 15
php tools/defence.php hold TENANT backup 15 APPROVAL_FROM_SIMULATION
php tools/defence.php release TENANT backup
~~~

Categories include backup, mcp, privileges, assistant, accounting and database. Scope is limited to the listed routes. Holds expire in 1 to 60 minutes. Use the narrowest action. Verified compromise calls for revoking affected sessions, isolating the component, reviewing affected users and dependent services, and coordinating credential rotation through the host administrator. Rotate database credentials with a separate service identity and minimum grants. Test new credentials before revoking the old ones except where immediate revocation is necessary. Preserve old audit verification material securely. Replacing the runtime key invalidates existing model seals and changes scope pseudonyms. Plan migration before replacement. A compromised model is excluded from service. Retain evidence from a protected snapshot and retrain from verified samples.

## Recovery drill

Use separate private volumes with an operator account outside the PHP service. Generate a recovery key once with `php tools/defence.php keygen PRIVATE_KEY_FILE`. Supply the path through BC_OFFLINE_KEY only to the operator CLI. Do not use runtime.key. Take an authorized consistent export and store it outside the public tree.

~~~text
php tools/defence.php vault PRIVATE_EXPORT PRIVATE_ARCHIVE_DIRECTORY
php tools/defence.php verify ARCHIVE.bcv
php tools/defence.php recover ARCHIVE.bcv NEW_PRIVATE_FILE
~~~

Each archive uses a unique derived key and authenticated AES-256-GCM chunks including an authenticated end marker. Each new archive is read back and checked against the export. The recovery tool stages plaintext in the operator's temporary directory. Use a protected encrypted temporary volume. Copy versions and digests to offline or immutable storage with separate credentials. No live exports, schedules or restores are initiated by these tools.

Provisional owner-review targets are a 24-hour recovery point and four-hour recovery time. They require daily protected exports, independent database snapshots including audit and model tables, and timed isolated restoration rehearsals. Validate release hashes, backup authentication, database consistency, roles, balances, invoice/payment reconciliation and signed model state before reopening writes. Keep unverified models offline. A local round trip measures archive processing only. No live recovery objective has been demonstrated.

Run tests/guardian.php, tests/live-mind.php, tests/security-mind.php --mysql, tests/human-access.php and tests/portal-access.php with PHP CLI. Tests use synthetic cases and temporary MySQL tables. Track reviewed incident detection delay, resolution time, legitimate disruption and recovery drills separately. Missing evidence is unknown.
