# Micro AI training

Run from the repository root with PHP 8.1+ (with `pdo_sqlite`) and Node 20+.

    php tools/training_data.php
    node tools/train.cjs
    node --test tests/micro-ai.test.cjs

The generator builds a 10 MiB SQLite fixture and a 5 MiB UTF-8 JSONL corpus without credentials or production inputs. The SQLite file uses the records and fields layout for test reads. It is not a restorable workspace backup. The generator checks foreign keys, file integrity, stock levels and payment reconciliation.

The trainer runs eight batches of 27 page reads through the worker’s existing SGD update, starting from the v3 timing weights. Timings vary by machine. It separately learns word and phrase weights for 12 intents in Hindi, Hinglish and English. The last phrase template in each class and language is reserved for synthetic evaluation. This development set was used to improve vocabulary coverage. Its score measures intent identification on generated examples, not production answer accuracy. Rebuild and deploy the worker, client and JSON profile together, updating the asset versions for cached deployments.

The browser uses the compact model, without fetching either dataset. The PHP API reads the JSON profile. Keep training and build directories out of the public web root or block them as in the Apache configuration. With page learning enabled, active workspaces adapt page policies from aggregate timings. Owners can persist those updates in MySQL by financial year. Raw chat and customer records are not added to training data. The base language classifier changes on a new build. A separate online vocabulary stores up to 512 normalized phrase hashes, usage counts and verified report labels per browser, account, role, database and financial year. It needs Web Crypto (HTTPS or localhost). A user can teach a report shortcut with `yaad rakho galla = turnover` or clarify a failed question with `mera matlab expenses hai`. These labels only request fresh read-only reports. Use Forget phrases in Micro-AI settings to remove them.

With weekly learning enabled, the owner’s background sync fits a model from completed daily sales, expenses, purchase cost and output GST totals. Edits are coalesced for 30 seconds. The model is shared within the selected book and year. Trend questions check the ledger revision and date before reusing a fit. A weekly estimate requires four complete weeks and at least seven active days. Missing dates after the first observed date count as zero. An incomplete ledger can bias forecasts. Run `php tests/weekly-model.php` to check smoothing and sparse histories.

## Workspace training release

Run `PHP_BIN=php node tools/train.cjs --workspace` from the repository root with PDO SQLite and mbstring available. It uses synthetic invoice references from the bundled SQLite fixture and generates the chat dataset in the sibling `billcraft-training-build` directory. Run `php tools/pack-workspace.php` to verify the dataset hash, replace the four model and chat assets and publish the verified BCAI file. Keep the build directory outside the served site.

Run `node --test --test-force-exit tests/micro-ai.test.cjs` to check the held-out intent results. Accounting and stock calculations remain server operations. The Admin DB upgrades the previous stock model only if the four original asset hashes match. Custom releases retain the administrator's existing import path.
