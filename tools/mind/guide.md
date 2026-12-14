# BillCraft domain data

Use PHP CLI from the project root with PDO SQLite and mbstring. Run `php tools/mind/build.php advanced-v2` for a fresh destination using trusted local sources. The generator runs selected local PHP definitions. Review code before rebuilding after changes. It never evaluates training text. Verify with `php tools/mind/verify.php advanced-v1` (substitute your directory name). Keep DB files private.

## File map

manifest.json lists SHA-256, counts, provenance, validation level and use per stream. schema.json lists observed top-level field types by file stem and abstract target shapes. Variant keys may be absent. JSONL files mirror SQLite records. Use one representation per run. SQLite tables have id, origin, split and payload. command_groups indexes original labels. knowledge_versions links to source digests. Original synthetic books stay in the parent folder. book_audit contains full-period checks and must never supply features.

## Evaluation protocol

* Fit vocabulary and incremental classifiers using only text and optionally lang from commands_train. Predict intent, sub_intent, entities and parameters. Heuristic labels need human review. Exclude IDs, groups, templates, split, line numbers and labels from features. Tune on validation and freeze before test. Report macro F1, slot exact match, unsupported requests and unsafe writes separately. The legacy split is archival.
* Primary splits keep normalized template families together. Aliases and within-intent character trigram Jaccard >= 0.72 are merged transitively. This catches lexical variants, not all paraphrases. For unseen customer, product, numeric_group (explicit qty, sale or GST), invoice or period, refit from scratch on one axis at a time. Use only the corresponding view for **all three** splits. Example query below. Other records are excluded. Avoid dictionaries populated from held-out records.
* For dates join dated_invoices to calculation_knowledge by id. Train before 2026-12-01, validate until 2027-01-31 inclusive, test from 2027-02-01. These are simulated dates. No summary or future balances. Keep synthetic arithmetic boundary tests separate from date scoring.
* scenarios files use disjoint workflow families. Join workflows and reasoning_plans only inside their split. Hold back test plans as well as their prompts. They are small safety probes. decision_history includes recovery cases. They are policy examples, never rewards or evidence of live success.

~~~sql
SELECT c.payload FROM strict_holdouts h JOIN command_knowledge c USING(id)
WHERE h.axis='customer' AND h.split='train';
~~~

## Execution and learning

Treat API names and call edges as reference data. PHP tokens and JS lexical matches cannot prove complete runtime contracts or transitive effects. Only use authorized runtime tools and enforce current server validation, permissions, scope, CSRF and confirmation. Unknown contracts and candidate symbols are ineligible for automatic execution. Fields and calls may include nested helpers. Never derive access from absence of a blocked role.

observedSchema groups direct request paths, adjacent casts and literal response keys by HTTP status. Empty or unknown means unresolved. A cast does not prove a required type. The CSRF flag describes the shared guard with an empty request, with a separate marker for operation-dependent protection.

Use rules for tool selection and regression checks. Compare money in paise with each rule's rounding. Invoice expected outputs project selected server fields. Original invoice totals correspond to rawTotal. Cess covers explicit compliance entries and supplied balances only. Report expressions test individual terms with supplied aggregates. They do not certify a full ledger, tax rate or report. Run the application for authoritative amounts. Never predict financial values with learned weights.

For PHP or JS stream JSONL line by line. Use workflow steps as graph edges and retrieve cases by task, route and size. Restrict a contextual bandit to approved equivalent read strategies. Learn latency, errors and query cost only from verified observations with the correct scope. No off-policy estimates without logged selection probabilities. optimization has no measured rewards. The benchmark used temporary MySQL tables with 5000 rows each and 300 calls. trainingShare is learning time divided by query time. profileBytes measures serialized size. Rerun tests/mind-measure.php after changing code and refresh tools/mind/measurement.json before rebuilding.

Live learning remains in MySQL through DigitalMind receipt verification, holdout scoring, promotion and rollback. The shipped DB has empty live tables. For optional snapshots set BILLCRAFT_MIND_DSN (mysql), BILLCRAFT_MIND_USER and BILLCRAFT_MIND_PASSWORD for a read-only account. Run `php tools/mind/sync.php advanced-v1 2026-27 D:/private/mind.db` with a private directory outside the web root. Repeat after training batches. Use a separate file per book and FY. Never merge production, benchmark and offline splits. The export is a one-way aggregate snapshot with no automatic model import.
