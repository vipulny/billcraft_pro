# BillCraft security learning

Use **Admin Panel → Security Mind → Security AI training** to save the automatic training interval (5, 15, 30 or 60 minutes) or pause learning. The worker checks whether training is due each time it runs. The Security Mind page also checks when opened. A database lock prevents concurrent training cycles. Pausing automatic learning leaves scheduled signal scans enabled.

**Train now** and `php tools/security-learn.php --train-now` request one cycle even while paused. Both respect resource and containment limits. Each cycle checks up to eight feedback entries in order. Reviews from the current UTC hour wait for that window to close. Only verified host administrator reviews can supply labels. An empty queue leaves the trained weights unchanged. The displayed time is the last completed check in UTC.

Training replays prior examples from both classes when available. With at least eight examples of each class in validation, a rise of more than ten percentage points in either missed threats or false alarms relative to the champion restores the champion weights. The average loss check also remains active. Shadow training cannot change account permissions or promote a model to enforcement.

Run PHP from the application root. The security package is signed for the local installation. Keep the external runtime key outside the web root. Back up the key and the dedicated tables together under restricted access.

The local XAMPP installation uses the Windows task `BillCraft Security Learning` every five minutes while the installing user is signed in. It runs php-win.exe with tools/security-learn.php at limited privilege. Disable this task in Task Scheduler to stop scheduled runs. The CLI scores up to 64 pending event buckets from the past 24 hours and records the UTC scan time in Admin Security. An empty scan adds no training labels.

After testing a new synthetic package, `php tools/security-learn.php --refresh-graph --stage` stages its shadow weights only if there is no live training or holdout history. It preserves the champion.

- `php tools/security-train.php` regenerates the synthetic package, reference graph and report. The 16 test examples are separate from epoch selection. A new package does not replace installed weights.
- `php tools/security-learn.php --install` provisions the 14 security tables in the configured portal database after the existing portal schema is installed. Use `--refresh-graph` after rebuilding for a changed release. Release approval remains a separate operator action.
- `php tools/security-learn.php` runs one batch. For unattended work schedule this command every five minutes under a restricted account with access to the runtime key. Without an external scheduler the authenticated Security dashboard triggers one shutdown run at most every five minutes per session. Some PHP hosts wait for shutdown before returning the response.
- `php tests/security-learning.php` requires the local test database. All fixtures use temporary tables.

Each batch reuses one PDO connection. BC_SECURITY_THREADS (6) limits observed running DB threads. BC_SECURITY_MS (350), BC_SECURITY_CPU_MS (150) and BC_SECURITY_MB (64) are cooperative admission checks between rows. CPU time falls back to elapsed time where unavailable. In-flight SQL and checkpoint work can exceed these budgets. Dashboard and CLI defer in containment mode.

Only signed, closed-hour host reviews matching the original event qualify. A pending open hour delays later entries. Older unsigned reviews are excluded. A keyed split reserves roughly one fifth for evaluation. Live training updates threat labels and successful response labels. Anomaly and impact targets remain synthetic. Response ratings adjust suggestions by signal. The latest 64 validation examples and 32 replay examples are retained in signed state. Review labels reflect operator judgment and can be wrong. HMAC detects edits but cannot prevent restoring an entire old database snapshot.

The network is advisory. The performance table stores signed compressed comparisons, including loss, confusion counts and timing. Counterfactual containment and disruption remain unknown. Automatic promotion is disabled. Guardian decisions remain independent. No automatic code changes or counterattacks.
