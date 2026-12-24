<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL_RW')) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>');
}
    if ($action === 'search_suggestions') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') {
            throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        }
        if (!accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before searching records.']);
        }
        $collection = $request['collection'] ?? '';
        if (!is_string($collection) || !in_array($collection, ['customers', 'products', 'suppliers', 'expenses'], true)) {
            throw new InvalidArgumentException('Suggestion collection is invalid.');
        }
        $search = trim((string)($request['query'] ?? ''));
        if (mb_strlen($search, 'UTF-8') > 128) {
            throw new InvalidArgumentException('Enter a search term of up to 128 characters.');
        }
        $supplierType = (string)($request['supplierType'] ?? '');
        if (($collection === 'suppliers' && !in_array($supplierType, ['regular', 'expense'], true)) ||
            ($collection !== 'suppliers' && $supplierType !== '')) {
            throw new InvalidArgumentException('Supplier suggestion type is invalid.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $pdo = databaseConnection($database, $config);
        $invoiceLookup = !empty($request['invoiceLookup']);
        $records = BillCraftServerCalc::loadSuggestions(
            $pdo,
            $collection,
            $financialYear,
            $search,
            max(1, min(80, (int)($request['limit'] ?? 8))),
            $supplierType, $invoiceLookup, !empty($request['indexedFirst']), isset($request['offset']) ? max(0,(int)$request['offset']) : null,
            is_array($request['after']??null) ? $request['after'] : null
        );
        if ($collection === 'products') {
            enrichProductsWithCurrentStock($pdo, $financialYear, $records, false, $invoiceLookup);
        } elseif ($collection === 'expenses') {
            $records = array_map(static fn($record) => ['id'=>$record['id'] ?? '', 'party'=>$record['party'] ?? ''], $records);
        }
        respond(200, ['ok' => true, 'collection' => $collection, 'records' => $records]);
    }

    if ($action === 'lookup_barcode') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $rawCode = trim((string)($request['code'] ?? ''));
        if ($rawCode === '') {
            respond(200, ['ok' => true, 'found' => false]);
        }
        $pdo = databaseConnection($database, $config);
        $normalized = strtoupper((string)preg_replace('/\s+/u', '', $rawCode));

        $prodTable = BILLCRAFT_TABLES['products'];
        $unitTable = BILLCRAFT_TABLES['unitBarcodes'];

        if (($request['checkPurchaseAvailability'] ?? false) === true) {
            if ($normalized === '' || strlen($rawCode) > 128) {
                throw new InvalidArgumentException('Enter a valid unit barcode.');
            }
            $variants = array_values(array_unique([$rawCode, $normalized]));
            $registered = loadRecordsByFieldValues($pdo, $unitTable, $financialYear, ['normalized'=>$variants, 'code'=>$variants], 1);
            if ($registered) respond(200, ['ok'=>true, 'available'=>false]);
            $catalogMatch = loadRecordsByFieldValues($pdo, $prodTable, $financialYear, ['sku'=>$variants, 'barcode'=>$variants], 1);
            if ($catalogMatch) respond(200, ['ok'=>true, 'available'=>false]);

            // Older catalogs may store extra barcodes only in product JSON.
            foreach (loadRecordTableChunks($pdo, $prodTable, $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['sku','barcode','barcodes','extraBarcodes']) as $product) {
                $codes = [$product['sku'] ?? '', $product['barcode'] ?? ''];
                foreach (productExtraBarcodeEntries($product) as $entry) $codes[] = $entry['code'];
                foreach ($codes as $code) {
                    if (is_scalar($code) && strtoupper((string)preg_replace('/\s+/u', '', (string)$code)) === $normalized) {
                        respond(200, ['ok'=>true, 'available'=>false]);
                    }
                }
            }
            respond(200, ['ok'=>true, 'available'=>true]);
        }

        $foundProduct = null;
        $matchedCode = $rawCode;
        $qtyPerScan = 1;
        $source = 'primary';
        $barcodeRecord = null;
        $uniqueUnit = false;

        // 1. Check unit barcodes in billcraft_unit_barcodes table (individual piece barcodes)
        $unitMatches = loadRecordsByFieldValues($pdo, $unitTable, $financialYear, [
            'normalized' => [$normalized, $rawCode],
            'code' => [$rawCode, $normalized]
        ], 1);
        if (!empty($unitMatches)) {
            $unitRecord = $unitMatches[0];
            $pid = (string)($unitRecord['productId'] ?? '');
            if ($pid !== '') {
                $pRow = loadRecordById($pdo, $prodTable, $financialYear, $pid);
                if ($pRow) {
                    $foundProduct = $pRow;
                    $matchedCode = $unitRecord['code'] ?? $rawCode;
                    $qtyPerScan = max(1, (float)($unitRecord['qtyPerScan'] ?? 1));
                    $source = 'unit-barcode';
                    $uniqueUnit = ($unitRecord['uniqueUnit'] ?? false) === true;
                    $barcodeRecord = $unitRecord;
                }
            }
        }

        // 2. Check product SKU or barcode in billcraft_products table
        if (!$foundProduct) {
            $prodMatches = loadRecordsByFieldValues($pdo, $prodTable, $financialYear, [
                'sku' => [$normalized, $rawCode],
                'barcode' => [$normalized, $rawCode]
            ], 1);
            if (!empty($prodMatches)) {
                $foundProduct = $prodMatches[0];
                $matchedCode = ($foundProduct['sku'] ?? '') ?: (($foundProduct['barcode'] ?? '') ?: $rawCode);
                $qtyPerScan = max(1, (float)($foundProduct['barcodeQty'] ?? 1));
                $source = 'product-sku';
            }
        }

        // 3. Check extra barcodes JSON on products (barcodes or extraBarcodes)
        if (!$foundProduct) {
            $escapedNorm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $normalized);
            $escapedRaw = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $rawCode);
            $prodCols = bcTableColumns($pdo, $prodTable);
            $barcodeCols = [];
            if (isset($prodCols[fieldColumnName('barcodes')])) $barcodeCols[] = quoteColumn(fieldColumnName('barcodes'));
            if (isset($prodCols[fieldColumnName('extraBarcodes')])) $barcodeCols[] = quoteColumn(fieldColumnName('extraBarcodes'));
            if (!empty($barcodeCols)) {
                $likes = [];
                $params = [$financialYear];
                foreach ($barcodeCols as $col) {
                    $likes[] = "{$col} LIKE ? ESCAPE '!' OR {$col} LIKE ? ESCAPE '!'";
                    $params[] = "%{$escapedNorm}%";
                    $params[] = "%{$escapedRaw}%";
                }
                $stmt = $pdo->prepare("SELECT * FROM `{$prodTable}` WHERE financial_year = ? AND (" . implode(' OR ', $likes) . ") LIMIT 10");
                $stmt->execute($params);
                while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $p = decodeRecord($pdo, $r);
                    foreach (productExtraBarcodeEntries($p) as $b) {
                        $bCode = $b['code'];
                        $bNorm = strtoupper((string)preg_replace('/\s+/u', '', $bCode));
                        if ($bNorm === $normalized || $bCode === $rawCode) {
                            $foundProduct = $p;
                            $matchedCode = $bCode;
                            $qtyPerScan = max(1, (float)$b['qty']);
                            $source = 'extra-barcode';
                            break 2;
                        }
                    }
                }
            }
        }

        // 4. Exact product name match fallback
        if (!$foundProduct) {
            $nameMatches = loadRecordsByFieldValues($pdo, $prodTable, $financialYear, [
                'name' => [$rawCode]
            ], 1);
            if (!empty($nameMatches)) {
                $foundProduct = $nameMatches[0];
                $matchedCode = $foundProduct['name'];
                $qtyPerScan = 1;
                $source = 'name';
            }
        }

        // 5. Fallback full scan of all products in active financial year if not yet found
        if (!$foundProduct) {
            $rawLower = strtolower($rawCode);
            foreach (loadRecordTableChunks($pdo, $prodTable, $financialYear, 250) as $p) {
                $skuNorm = strtoupper((string)preg_replace('/\s+/u', '', (string)($p['sku'] ?? '')));
                $barNorm = strtoupper((string)preg_replace('/\s+/u', '', (string)($p['barcode'] ?? '')));
                $nameNorm = strtoupper((string)preg_replace('/\s+/u', '', (string)($p['name'] ?? '')));
                $pSkuLower = strtolower(trim((string)($p['sku'] ?? '')));
                $pBarLower = strtolower(trim((string)($p['barcode'] ?? '')));
                $pNameLower = strtolower(trim((string)($p['name'] ?? '')));
                if (($normalized !== '' && ($skuNorm === $normalized || $barNorm === $normalized || $nameNorm === $normalized))
                    || ($rawLower !== '' && ($pSkuLower === $rawLower || $pBarLower === $rawLower || $pNameLower === $rawLower))) {
                    $foundProduct = $p;
                    $matchedCode = ($p['sku'] ?? '') ?: (($p['barcode'] ?? '') ?: ($p['name'] ?? $rawCode));
                    $qtyPerScan = max(1, (float)($p['barcodeQty'] ?? 1));
                    $source = 'product-sku';
                    break;
                }
                foreach (productExtraBarcodeEntries($p) as $b) {
                    $bCode = $b['code'];
                    $bNorm = strtoupper((string)preg_replace('/\s+/u', '', (string)$bCode));
                    if (($normalized !== '' && $bNorm === $normalized) || ($rawLower !== '' && strtolower(trim((string)$bCode)) === $rawLower)) {
                        $foundProduct = $p;
                        $matchedCode = (string)$bCode;
                        $qtyPerScan = max(1, (float)$b['qty']);
                        $source = 'extra-barcode';
                        break 2;
                    }
                }
            }
        }

        // 6. Fallback full scan of all unit barcodes in active financial year if not yet found
        if (!$foundProduct) {
            $rawLower = strtolower($rawCode);
            foreach (loadRecordTableChunks($pdo, $unitTable, $financialYear, 250) as $u) {
                $uNorm = strtoupper((string)preg_replace('/\s+/u', '', (string)($u['normalized'] ?? $u['code'] ?? '')));
                if (($normalized !== '' && $uNorm === $normalized) || ($rawLower !== '' && strtolower(trim((string)($u['code'] ?? ''))) === $rawLower)) {
                    $pid = (string)($u['productId'] ?? '');
                    if ($pid !== '') {
                        $pRow = loadRecordById($pdo, $prodTable, $financialYear, $pid);
                        if ($pRow) {
                            $foundProduct = $pRow;
                            $matchedCode = $u['code'] ?? $rawCode;
                            $qtyPerScan = max(1, (float)($u['qtyPerScan'] ?? 1));
                            $source = 'unit-barcode';
                            $uniqueUnit = true;
                            $barcodeRecord = $u;
                            break;
                        }
                    }
                }
            }
        }

        if ($foundProduct) {
            $wrapped = [&$foundProduct];
            enrichProductsWithCurrentStock($pdo, $financialYear, $wrapped);
            respond(200, [
                'ok' => true,
                'found' => true,
                'product' => $foundProduct,
                'code' => $matchedCode,
                'qtyPerScan' => $qtyPerScan,
                'source' => $source,
                'uniqueUnit' => $uniqueUnit,
                'barcodeRecord' => $barcodeRecord
            ]);
        }

        respond(200, ['ok' => true, 'found' => false]);
    }

    if ($action === 'load_page') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') {
            throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        }
        if (!accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before loading records.']);
        }
        // Release PHP's per-session mutex before SQL pagination and record enrichment.
        // This allows independent page requests to load concurrently instead of queueing.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $collection = $request['collection'] ?? '';
        if (!is_string($collection) || !isset(BILLCRAFT_TABLES[$collection])) {
            throw new InvalidArgumentException("Unknown collection '{$collection}'.");
        }
        $page = max(1, (int)($request['page'] ?? 1));
        $limit = max(1, min(1000, (int)($request['limit'] ?? 25)));
        $search = (string)($request['search'] ?? '');
        $sort = (string)($request['sort'] ?? 'record_id');
        $dir = (string)($request['dir'] ?? 'DESC');

        $pdo = databaseConnection($database, $config);
        $table = BILLCRAFT_TABLES[$collection];

        if ($collection === 'products' && isset($request['fifoIds'])) {
            $ids = $request['fifoIds'];
            if (!is_array($ids) || count($ids) > 1000) throw new InvalidArgumentException('Invalid product page.');
            $products = loadRecordsByIds($pdo, $table, $financialYear, $ids);
            enrichProductsWithServerFifo($pdo, $financialYear, $products, true);
            $fields = array_flip(['id','fifoActiveSaleRate','fifoActiveBuyRate','fifoLatestPurchaseBuyRate',
                'fifoHasNewBatch','fifoActiveBatchIndex','fifoActiveBatchType']);
            respond(200, ['ok'=>true, 'rates'=>array_map(static fn($row) => array_intersect_key($row, $fields), $products)]);
        }
        $slot = bcRegisterSlot($pdo, $financialYear, $collection, $request);
        if ($slot !== null) {
            $cachedPage = bcReadRegister($pdo, $financialYear, $slot);
            if ($cachedPage !== null) respond(200, $cachedPage);
            $GLOBALS['bc_capture_register_revision'] = true;
        }
        $deferredRates = false;
        $result = BillCraftServerCalc::loadPaginatedTable($pdo, $table, $financialYear, $page, $limit, $search, $sort, $dir, !empty($request['lowStock']), $collection === 'invoices' ? (string)($request['status'] ?? '') : '', $collection === 'suppliers');

        if ($collection === 'purchases' && $result['records'] && !empty($request['registerOnly'])) {
            BillCraftServerCalc::purchaseRegisterStatuses($pdo, $financialYear, $result['records']);
        } elseif ($collection === 'purchases' && $result['records']) {
            $settlements = BillCraftServerCalc::calculateSupplierLedger($pdo, $financialYear)['purchaseSettlements'];
            foreach ($result['records'] as &$purchase) {
                $purchase = array_replace($purchase, $settlements[(string)($purchase['id'] ?? '')] ?? []);
            }
            unset($purchase);
        }

        if ($collection === 'expenses' && $result['records']) {
            $today=date('Y-m-d');
            foreach($result['records'] as &$expense){
                $cycle = bcComputeExpenseCycleState($expense, $financialYear, $today);
                $expense['paidAmount'] = $cycle['paidAmount'];
                $expense['balanceDue'] = $cycle['balanceDue'];
                $expense['advanceAmount'] = $cycle['advanceAmount'];
                $expense['totalDue'] = $cycle['totalDue'];
                $expense['unpaidMonthsCount'] = $cycle['unpaidMonthsCount'];
                $expense['serviceStatus'] = $cycle['serviceStatus'];
                $expense['dueDate'] = $cycle['dueDate'];
                $expense['paymentStatus'] = $cycle['paymentStatus'];
                $expense['isOverdue'] = $cycle['isOverdue'];
            }
            unset($expense);
        }

        $pageSummary = null;
        if ($collection === 'invoices') {
            $paymentsByInv = [];
            $invoiceIds = array_values(array_filter(array_map(static fn($inv) => (string)($inv['id'] ?? ''), $result['records'])));
            $invoiceNumbers = array_values(array_filter(array_map(static fn($inv) => (string)($inv['no'] ?? ''), $result['records'])));
            foreach (bcReceiptTotals($pdo,$financialYear,$invoiceIds) as $id=>$totals) {
                $paymentsByInv[$id] = $totals['paid'];
            }

            $creditByInvoice = [];
            $invoiceIdByNumber = [];
            foreach ($result['records'] as $pageInvoice) {
                $numberKey = strtolower(trim((string)($pageInvoice['no'] ?? '')));
                if ($numberKey !== '') $invoiceIdByNumber[$numberKey] = (string)($pageInvoice['id'] ?? '');
            }
            $creditTable = BILLCRAFT_TABLES['creditNotes'];
            $creditColumns = bcTableColumns($pdo, $creditTable);
            $creditIdColumn = fieldColumnName('origInvId');
            $creditNoColumn = fieldColumnName('origInv');
            $creditConditions = [];
            $creditParams = [$financialYear];
            if ($invoiceIds && isset($creditColumns[$creditIdColumn])) {
                $marks = implode(',', array_fill(0, count($invoiceIds), '?'));
                $creditConditions[] = quoteColumn($creditIdColumn) . ' IN (' . $marks . ')';
                array_push($creditParams, ...$invoiceIds);
            }
            if ($invoiceNumbers && isset($creditColumns[$creditNoColumn])) {
                $marks = implode(',', array_fill(0, count($invoiceNumbers), '?'));
                $creditConditions[] = quoteColumn($creditNoColumn) . ' IN (' . $marks . ')';
                array_push($creditParams, ...$invoiceNumbers);
            }
            if ($creditConditions) {
                $creditQuery = $pdo->prepare('SELECT * FROM `' . $creditTable . '` WHERE financial_year = ? AND (' . implode(' OR ', $creditConditions) . ')');
                $creditQuery->execute($creditParams);
                foreach ($creditQuery->fetchAll() as $creditRow) {
                    $note = decodeRecord($pdo, $creditRow);
                    $impact = (($note['type'] ?? '') === 'Credit Note' ? 1 : -1) * (float)($note['total'] ?? 0);
                    $origId = (string)($note['origInvId'] ?? '');
                    $origNo = strtolower(trim((string)($note['origInv'] ?? '')));
                    $targetInvoiceId = $origId !== ''
                        ? $origId
                        : ($invoiceIdByNumber[$origNo] ?? '');
                    if ($targetInvoiceId !== '') {
                        $creditByInvoice[$targetInvoiceId] = ($creditByInvoice[$targetInvoiceId] ?? 0.0) + $impact;
                    }
                }
            }

            // Ensure the FY projection exists, then retrieve per-invoice margin
            // from indexed SQL aggregates instead of re-summing JSON line items.
            $paymentPicker = ($request['status'] ?? '') === 'Open';
            $pageSummary = $paymentPicker ? null : billcraftInvoiceRegisterSummary($pdo, $financialYear);
            $invSettings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
            $marginByInvoice = $paymentPicker ? [] : bcDeltaLookupDimensions(
                $pdo, $financialYear, 'invoice_margin_record', 'invoice',
                array_map(static fn($invoice) => (string)($invoice['id'] ?? ''), $result['records'])
            );
            foreach ($result['records'] as &$inv) {
                $invId = (string)($inv['id'] ?? '');
                $invNo = strtolower(trim((string)($inv['no'] ?? '')));
                $paidAmount = ($paymentsByInv[$invId] ?? 0.0) + (float)($inv['tds194qAmount'] ?? 0);
                $creditImpact = $creditByInvoice[$invId] ?? 0.0;
                $balance = max(0.0, (float)($inv['total'] ?? $inv['grandTotal'] ?? 0) - $paidAmount - $creditImpact);
                $dueDate = (string)($inv['due'] ?? '');
                $msmeInfo = BillCraftServerCalc::calculateInvoiceMsmeInterest($invSettings, $inv, $balance, $dueDate);
                $effectiveDueDate = (string)($msmeInfo['dueDate'] ?: $dueDate);
                $invoiceStatus = $balance <= 0.005 ? 'Paid'
                    : (($paidAmount > 0.005 || $creditImpact > 0.005) ? 'Partially Paid'
                    : (($effectiveDueDate !== '' && $effectiveDueDate < date('Y-m-d')) ? 'Overdue' : 'Unpaid'));
                $margin = round((float)($marginByInvoice[$invId] ?? 0.0), 2);
                $inv['paid'] = round($paidAmount, 2);
                $inv['creditImpact'] = round($creditImpact, 2);
                $inv['dueDate'] = $effectiveDueDate;
                $inv['due'] = round($balance, 2);
                $inv['amountDue'] = round($balance, 2);
                $inv['msmeInterest'] = $msmeInfo;
                $inv['amountAfterTds'] = round(max(0.0, (float)($inv['total'] ?? $inv['grandTotal'] ?? 0) - (float)($inv['tds194qAmount'] ?? 0)), 2);
                $inv['netTotal'] = $inv['amountAfterTds'];
                $inv['status'] = $invoiceStatus;
                if ($paymentPicker) {
                    $inv = array_intersect_key($inv, array_flip(['id','no','customer','amountDue','msmeInterest']));
                } else {
                    $inv['margin'] = $margin;
                }
            }
            unset($inv);
        }

        if ($collection === 'employees' && $result['records']) {
            foreach ($result['records'] as &$employee) {
                $salary = max(0.0, (float)($employee['salary'] ?? 0));
                $pfRate = min(100.0, max(0.0, (float)($employee['pfRate'] ?? 0)));
                $employee['monthlyPfEstimate'] = round($salary * $pfRate / 100, 2);
            }
            unset($employee);
        }

        if ($collection === 'products' && $result['records']) {
            $deferredRates = enrichProductsWithCurrentStock($pdo, $financialYear, $result['records'], !empty($request['allowDeferredRates']));
        }

        // Aggregate the entire purchase register in SQL rather than inferring totals from one browser page.
        if ($collection === 'purchases' && $search === '' && !$result['pagination']['totalRecords'] && $limit > 1) {
            $pageSummary = ['recordCount'=>0, 'totalValue'=>0.0];
        } elseif ($collection === 'purchases') {
            $pageSummary = bcCachedFinancialYearReport($pdo, $financialYear, 'purchase-register-totals-v1',
                static function () use ($pdo, $financialYear): array {
                    if (bcMasterTotalGet($pdo, $financialYear, 'registers_ready_v1')) {
                        $t = bcMasterCardTotals($pdo, $financialYear, 'pnl', ['purchase_register_count','purchase_register_value']);
                        return ['recordCount'=>(int)$t['purchase_register_count'], 'totalValue'=>round($t['purchase_register_value'], 2)];
                    }
                    $purchaseTable = BILLCRAFT_TABLES['purchases'];
                    $purchaseColumns = bcTableColumns($pdo, $purchaseTable);
                    $purchaseTotalColumn = isset($purchaseColumns[fieldColumnName('total')])
                        ? fieldColumnName('total')
                        : (isset($purchaseColumns[fieldColumnName('grandTotal')]) ? fieldColumnName('grandTotal') : null);
                    $purchaseSum = $purchaseTotalColumn
                        ? "SUM(CAST(COALESCE(NULLIF(" . quoteColumn($purchaseTotalColumn) . ", ''), '0') AS DECIMAL(20,4)))"
                        : '0';
                    $purchaseSummaryQuery = $pdo->prepare('SELECT COUNT(*) AS record_count, ' . $purchaseSum . ' AS total_value FROM `' . $purchaseTable . '` WHERE financial_year = ?');
                    $purchaseSummaryQuery->execute([$financialYear]);
                    $purchaseSummary = $purchaseSummaryQuery->fetch() ?: [];
                    return [
                        'recordCount' => (int)($purchaseSummary['record_count'] ?? 0),
                        'totalValue' => round((float)($purchaseSummary['total_value'] ?? 0), 2),
                    ];
                });
        }

        // Customer invoice count and sales aggregates are calculated in MySQL/PHP,
        // never inferred from the small customer/invoice page held by the browser.
        $customerStats = null;
        if ($collection === 'customers') {
            $invoiceTable = BILLCRAFT_TABLES['invoices'];
            $pageCustomerNames = array_values(array_unique(array_filter(array_map(
                static fn($customer): string => strtolower(trim((string)($customer['name'] ?? ''))),
                $result['records']
            ))));
            $customerStats = [];
            $projected = false;
            if ($pageCustomerNames) {
                // One indexed lookup for both sales and counts, including the migration guard.
                $keys = [];
                foreach ($pageCustomerNames as $name) {
                    $keys[bcMasterMetricKey('invoice_customer_count','customer',$name)] = [$name,'count'];
                    $keys[bcMasterMetricKey('invoice_customer_sales','customer',$name)] = [$name,'sales'];
                }
                $marks = implode(',',array_fill(0,count($keys),'?'));
                $q = $pdo->prepare("SELECT metric_key,metric_value FROM billcraft_master_totals
                    WHERE financial_year=? AND ((card_group='dashboard' AND metric_key='registers_ready_v1')
                    OR (card_group='pnl' AND metric_key IN ($marks)))");
                $q->execute([$financialYear,...array_keys($keys)]);
                foreach ($q as $row) {
                    $key = $row['metric_key'];
                    if ($key === 'registers_ready_v1') {
                        $projected = (int)$row['metric_value'] === 1;
                        continue;
                    }
                    [$name,$field] = $keys[$key];
                    $customerStats[$name] ??= ['count'=>0,'sales'=>0.0];
                    $customerStats[$name][$field] = $field === 'count' ? (int)$row['metric_value'] : round((float)$row['metric_value'],2);
                }
                $customerStats = array_filter($customerStats, static fn($r)=>$r['count'] > 0);
            }
            if (!$projected && $pageCustomerNames) {
                $invoiceColumns = bcTableColumns($pdo, $invoiceTable);
                $customerColumn = fieldColumnName('customer');
                $totalColumn = isset($invoiceColumns[fieldColumnName('total')]) ? fieldColumnName('total') : fieldColumnName('grandTotal');
                $customerStats = [];
            }
            if (!$projected && $pageCustomerNames && isset($invoiceColumns[$customerColumn])) {
                $customerMarks = implode(',', array_fill(0, count($pageCustomerNames), '?'));
                $conditions = ['financial_year = ?', quoteColumn($customerColumn) . " IS NOT NULL", "TRIM(" . quoteColumn($customerColumn) . ") <> ''", 'LOWER(TRIM(' . quoteColumn($customerColumn) . ')) IN (' . $customerMarks . ')'];
                $statsParams = array_merge([$financialYear], $pageCustomerNames);
                $openingColumn = fieldColumnName('openingBalance');
                if (isset($invoiceColumns[$openingColumn])) $conditions[] = "LOWER(COALESCE(" . quoteColumn($openingColumn) . ", '0')) NOT IN ('1','true','yes')";
                $typeColumn = fieldColumnName('invType');
                if (isset($invoiceColumns[$typeColumn])) $conditions[] = "COALESCE(" . quoteColumn($typeColumn) . ", '') <> 'Proforma Invoice'";
                $salesExpr = isset($invoiceColumns[$totalColumn])
                    ? "SUM(CAST(COALESCE(NULLIF(" . quoteColumn($totalColumn) . ", ''), '0') AS DECIMAL(20,4)))"
                    : '0';
                $statsSql = 'SELECT LOWER(TRIM(' . quoteColumn($customerColumn) . ')) AS customer_key, COUNT(*) AS invoice_count, ' . $salesExpr . ' AS sales FROM `' . $invoiceTable . '` WHERE ' . implode(' AND ', $conditions) . ' GROUP BY LOWER(TRIM(' . quoteColumn($customerColumn) . '))';
                $statsQuery = $pdo->prepare($statsSql);
                $statsQuery->execute($statsParams);
                $customerStats = [];
                foreach ($statsQuery->fetchAll() as $statRow) {
                    $customerStats[(string)$statRow['customer_key']] = ['count' => (int)$statRow['invoice_count'], 'sales' => round((float)$statRow['sales'], 2)];
                }

            }
        }

        $pageResponse = [
            'ok' => true,
            'collection' => $collection,
            'total' => $result['pagination']['totalRecords'],
            'page' => $result['pagination']['currentPage'],
            'limit' => $result['pagination']['limit'],
            'totalPages' => $result['pagination']['totalPages'],
            'hasPrev' => $result['pagination']['hasPrev'],
            'hasNext' => $result['pagination']['hasNext'],
            'records' => $result['records'],
            'summary' => $pageSummary,
            'customerStats' => $customerStats,
            'deferredRates' => $deferredRates,
        ];
        if ($slot !== null && !$deferredRates && isset($GLOBALS['bc_register_revision'])) {
            bcSaveRegister($slot, $GLOBALS['bc_register_revision'], $pageResponse);
        }
        respond(200, $pageResponse);
    }

    if ($action === 'load_record') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before loading a record.']);
        }
        $collection = $request['collection'] ?? '';
        $allowedCollections = array_merge(BILLCRAFT_COLLECTIONS, ['settings', 'openingBalances']);
        if (!is_string($collection) || !in_array($collection, $allowedCollections, true) || !isset(BILLCRAFT_TABLES[$collection])) {
            throw new InvalidArgumentException('Unknown record collection.');
        }
        $recordId = trim((string)($request['recordId'] ?? ''));
        if ($recordId === '' || strlen($recordId) > 190) {
            throw new InvalidArgumentException('A valid record ID is required.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $table = BILLCRAFT_TABLES[$collection];
        if ($collection === 'invoices' && !empty($request['registerOnly'])) {
            $record = bcPaymentHeader($pdo,$financialYear,$recordId);
            if (!$record) throw new InvalidArgumentException('Requested invoice was not found.');
        } else {
            $statement = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE financial_year = ? AND record_id = ? LIMIT 1');
            $statement->execute([$financialYear, $recordId]);
            $row = $statement->fetch();
            if (!$row) respond(404, ['ok' => false, 'error' => 'Requested record was not found.']);
            $record = decodeRecord($pdo, $row);
        }
        if ($collection === 'purchases' && !empty($request['registerOnly'])) {
            $rows = [$record];
            BillCraftServerCalc::purchaseRegisterStatuses($pdo, $financialYear, $rows);
            $record = $rows[0];
        } elseif ($collection === 'purchases') {
            $settlements = BillCraftServerCalc::calculateSupplierLedger($pdo, $financialYear)['purchaseSettlements'];
            $record = array_replace($record, $settlements[$recordId] ?? []);
        } elseif ($collection === 'invoices') {
            $invSettings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
            $paidAmount = (bcReceiptTotals($pdo,$financialYear,[$recordId])[$recordId]['paid'] ?? 0.0)
                + (float)($record['tds194qAmount'] ?? 0);
            $creditImpact = bcDeltaInvoiceCredit($pdo, $financialYear, ['id' => $recordId, 'no' => (string)($record['no'] ?? '')]);
            $balance = max(0.0, (float)($record['total'] ?? $record['grandTotal'] ?? 0) - $paidAmount - $creditImpact);
            $record['paid'] = round($paidAmount, 2);
            $record['creditImpact'] = round($creditImpact, 2);
            $record['amountDue'] = round($balance, 2);
            $record['amountAfterTds'] = round(max(0.0, (float)($record['total'] ?? $record['grandTotal'] ?? 0) - (float)($record['tds194qAmount'] ?? 0)), 2);
            $record['msmeInterest'] = BillCraftServerCalc::calculateInvoiceMsmeInterest(
                $invSettings,
                $record,
                $balance,
                (string)($record['due'] ?? '')
            );
        }
        respond(200, [
            'ok' => true,
            'collection' => $collection,
            'recordId' => $recordId,
            'record' => $record
        ]);
    }

    if ($action === 'load_counts') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') {
            throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        }
        if (!accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before loading counts.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $counts = [];
        $unions = [];
        $params = [];
        foreach (BILLCRAFT_TABLES as $coll => $table) {
            $counts[$coll] = 0;
            $unions[] = 'SELECT ? AS coll, COUNT(*) AS cnt FROM `' . $table . '` WHERE financial_year = ?';
            $params[] = $coll;
            $params[] = $financialYear;
        }
        if ($unions) {
            $stmt = $pdo->prepare(implode(' UNION ALL ', $unions));
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $counts[(string)$row['coll']] = (int)$row['cnt'];
            }
        }
        respond(200, [
            'ok' => true,
            'counts' => $counts,
        ]);
    }

    
    if ($action === 'dashboard_metrics') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        if (!accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in to this database first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config); createSchema($pdo);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['view']);
        $cardsOnly = ($request['view'] ?? '') === 'cards';
        $todayKey = date('Y-m-d');
        $metricsCacheKey = ($cardsOnly ? 'dashboard_cards_v1_' : 'dashboard_full_v2_') . $todayKey;
        $lookup = $pdo->prepare(
            'SELECT s.revision, c.payload
               FROM billcraft_delta_state s
               LEFT JOIN billcraft_report_cache c
                 ON c.financial_year = s.financial_year AND c.report_key = ? AND c.source_revision = s.revision
              WHERE s.financial_year = ? AND s.initialized = 1 AND s.projection_version >= ?'
        );
        $lookup->execute([$metricsCacheKey, $financialYear, BILLCRAFT_DELTA_PROJECTION_VERSION]);
        $state = $lookup->fetch(PDO::FETCH_ASSOC);
        $lookup->closeCursor();
        $cachedMetrics = is_string($state['payload'] ?? null) ? json_decode($state['payload'], true) : null;
        if (is_array($cachedMetrics)) respond(200, bcTabSave($pdo, $ticket, $cachedMetrics));
        $revision = $state === false ? bcLedgerProjectionRevision($pdo, $financialYear) : (int)$state['revision'];

        $lock = bcReportCacheLock($pdo, $financialYear, $metricsCacheKey, $revision);
        try {
            $cachedMetrics = bcReportCacheGet($pdo, $financialYear, $metricsCacheKey, $revision);
            if ($cachedMetrics !== null) respond(200, bcTabSave($pdo, $ticket, $cachedMetrics));

            $metrics = bcDeltaDashboard($pdo, $financialYear, $cardsOnly);
            $asOf = new DateTimeImmutable('today');
            $yesterday = $asOf->modify('-1 day')->format('Y-m-d');
            $previousMonth = $asOf->modify('first day of last month');
            $elapsedDays = (int)$asOf->format('j');
            $previousMonthEnd = $previousMonth->modify('+' . ($elapsedDays - 1) . ' days')->format('Y-m-d');
            $fyStart = substr($financialYear, 3, 4) . '-04-01';
            $fyEnd = ((int)substr($financialYear, 3, 4) + 1) . '-04-01';
            $withinYear = $asOf->format('Y-m-d') >= $fyStart && $asOf->format('Y-m-d') < $fyEnd;
            $metrics['salesComparison'] = [
                'day' => $withinYear && $yesterday >= $fyStart ? bcDeltaTotal($pdo, $financialYear, 'sales_total', $yesterday, $yesterday) : null,
                'month' => $withinYear && $elapsedDays <= (int)$previousMonth->format('t') && $previousMonth->format('Y-m-d') >= $fyStart
                    ? bcDeltaTotal($pdo, $financialYear, 'sales_total', $previousMonth->format('Y-m-d'), $previousMonthEnd) : null,
            ];
            if ($cardsOnly) {
                $fields = ['todaySales','monthSales','todayPnl','monthPnl','fyTurnover','accounts','totalBalance','gstDue','itcAvailable','supplierCount','supplierDue','outstanding','unpaidBillsCount','lowStockCount','companyCategory','profitRouting','salesComparison'];
                $payload = ['ok'=>true,'metrics'=>array_intersect_key($metrics,array_flip($fields))];
            } else {
                $taxSettings = loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0] ?? [];
                $annualTax = bcBookIncomeTaxCalculation($financialYear,$taxSettings,bcDeltaPnL($pdo,$financialYear));
                $taxAsOf = min($todayKey,(new DateTimeImmutable($fyEnd))->modify('-1 day')->format('Y-m-d'));
                $metrics['incomeTax'] = ['annualGrossTax'=>$annualTax['grossTax'], 'taxableIncome'=>$annualTax['taxableIncome'],
                    'usesAdvancedTaxProfile'=>$annualTax['usesAdvancedTaxProfile'], 'asOfDate'=>$taxAsOf,
                    'cumulativeProvision'=>bcCumulativeTaxProvision($financialYear,$annualTax,$taxAsOf)['grossTax']];
                $state = $pdo->prepare('SELECT revision, initialized_at FROM billcraft_delta_state WHERE financial_year=?');
                $state->execute([$financialYear]); $meta = $state->fetch(PDO::FETCH_ASSOC) ?: [];
                $payload = ['ok'=>true,'metrics'=>$metrics,'cardTotals'=>bcMasterCardTotals($pdo,$financialYear,'dashboard',['customer_count','product_count','invoice_record_count','inventory_value','inventory_units','low_stock_count','receivables','unpaid_invoice_count','loan_movement','tds_payable','pf_payable']),'summary'=>['mode'=>'incremental','revision'=>(int)($meta['revision']??0),'builtAt'=>$meta['initialized_at']??null]];
            }
            bcReportCachePut($pdo, $financialYear, $metricsCacheKey, $revision, $payload);
            respond(200, bcTabSave($pdo, $ticket, $payload));
        } finally {
            bcReportCacheUnlock($pdo, $lock);
        }
    }

    if ($action === 'dashboard_chart_data') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        if (!accountAuthenticatedFor($database)) respond(401, ['ok'=>false,'error'=>'Sign in to this database first.']);
        $range = is_string($request['range'] ?? null) ? $request['range'] : 'fy';
        if (!in_array($range, ['fy','last12','lastMonth','thisMonth','yesterday','today'], true)) {
            throw new InvalidArgumentException('Dashboard chart date range is invalid.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config); createSchema($pdo);
        // Other ranges may span financial years and use the chart's multi-year revision key.
        $ticket = $range === 'fy' ? bcOpenTab($pdo, $financialYear, $action, $request, []) : null;
        respond(200, bcTabSave($pdo, $ticket, ['ok'=>true,'chart'=>bcDeltaDashboardChart($pdo, $range, $financialYear)]));
    }

    if ($action === 'get_pnl') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        if (!accountAuthenticatedFor($database)) respond(401, ['ok'=>false,'error'=>'Sign in to this database first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config); createSchema($pdo);
        $section = $request['section'] ?? 'full';
        if (!in_array($section, ['overview','charts','operations','tax','parties','position','statement','analytics','income','full'], true)) {
            respond(400, ['ok'=>false,'error'=>'Invalid report section.']);
        }
        $needsCharts = in_array($section, ['overview','charts','statement','analytics','full'], true);
        $needsTrend = in_array($section, ['charts','analytics','full'], true);
        $needsMetrics = !in_array($section, ['tax','position','income'], true);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['start','end','section']);
        $reportRevision = $ticket[5] ?? bcLedgerProjectionRevision($pdo,$financialYear,false);
        $businessDate = date('Y-m-d');
        $start = isset($request['start']) && is_string($request['start']) ? $request['start'] : null;
        $end = isset($request['end']) && is_string($request['end']) ? $request['end'] : null;
        foreach ([$start,$end] as $reportDate) {
            if ($reportDate && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$reportDate) || !checkdate((int)substr($reportDate,5,2),(int)substr($reportDate,8,2),(int)substr($reportDate,0,4)))) throw new InvalidArgumentException('Report date filter is invalid.');
        }
        if ($start || $end) {
            $fyYear = (int)substr($financialYear,3,4);
            $start = $start ?: sprintf('%04d-04-01',$fyYear);
            $end = $end ?: sprintf('%04d-03-31',$fyYear+1);
            if ($start>$end) throw new InvalidArgumentException('Report start date must be on or before the end date.');
        } else {
            $start = $end = null;
        }
        $pnlCacheKey = 'pnl_v2_' . $section . '_' . $businessDate . '_' . sha1(($start ?? '') . '|' . ($end ?? ''));
        $cachedPnlPayload = bcReportCacheGet($pdo, $financialYear, $pnlCacheKey, $reportRevision);
        if (is_array($cachedPnlPayload)) {
            respond(200, bcTabSave($pdo, $ticket, $cachedPnlPayload));
        }
        $pnl = bcDeltaPnL($pdo,$financialYear,$start,$end,false,$needsTrend);
        $gst = BillCraftServerCalc::calculateGstSummary($pdo, $financialYear, $start, $end);
        $pnl['outputGst'] = $gst['netOutputGst'];
        $pnl['inputItc'] = $gst['totalInputGst'];
        $pnl['gstPaidInPeriod'] = $gst['totalGstPaid'];
        $pnl['periodAvailableItc'] = $gst['excessCredit'];
        $pnl['periodGstDue'] = $gst['netPayable'];
        $pnl['periodGstCredit'] = $gst['excessCredit'];
        $pnl['periodGstPosition'] = $gst['netPayable'] > 0 ? $gst['netPayable'] : -$gst['excessCredit'];
        $settings = loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0] ?? [];
        $settings['companyCategory'] = ($settings['companyCategory'] ?? 'corporate') === 'personal' ? 'personal' : 'corporate';
        $settings['personalProfitBankAccount'] = trim((string)($settings['personalProfitBankAccount'] ?? ''));
        $settings['corporateProfitBankAccount'] = trim((string)($settings['corporateProfitBankAccount'] ?? ''));
        $settings['personalTaxSlabs'] = is_array($settings['personalTaxSlabs'] ?? null) ? $settings['personalTaxSlabs'] : null;
        $isPeriod = (bool)($start && $end);
        $opening = loadRecordTable($pdo,BILLCRAFT_TABLES['openingBalances'],$financialYear)[0] ?? [];
        // Use the persisted incremental totals for the selected period. Do not
        // reload the complete income-tax and TDS tables here: these values are
        // already maintained by the record-level delta engine. The previous
        // implementation overwrote them using undefined $incomePayments and
        // $tdsEntries variables, which caused a PHP TypeError and left both
        // Reports and Profit & Loss stuck on their loading placeholders.
        $fyStart = substr($financialYear,3,4) . '-04-01';
        $fyEnd = sprintf('%04d-03-31',(int)substr($financialYear,3,4) + 1);
        $periodThrough = min($end ?: $businessDate,$businessDate,$fyEnd);
        $directTaxPaid = bcDeltaTotal($pdo,$financialYear,'income_tax_paid',$start ?: $fyStart,$periodThrough);
        $tdsPaid = bcDeltaTotal($pdo,$financialYear,'tds_income_credit',$start ?: $fyStart,$periodThrough);
        $annualPnl = $isPeriod ? bcDeltaPnL($pdo, $financialYear) : $pnl;
        $annualTax = bcBookIncomeTaxCalculation($financialYear,$settings,$annualPnl);
        $annualGrossTax = $annualTax['grossTax'];
        $accruedTax = bcCumulativeTaxProvision($financialYear,$annualTax,$periodThrough);
        $taxCalculation = array_replace($annualTax,$isPeriod
            ? bcPeriodTaxProvision($financialYear,$annualTax,$start,$periodThrough) : $accruedTax);
        $rate = $taxCalculation['rate'];
        $baseTax = $taxCalculation['baseTax'];
        $cess = $taxCalculation['cess'];
        $grossTax = $taxCalculation['grossTax'];
        $openingPayable = ($start && $end) ? 0.0 : (float)($opening['incomeTaxPayable'] ?? 0);
        $paidTax = $directTaxPaid + $tdsPaid;
        $tax = [
            'netProfit' => (float)($pnl['netProfit'] ?? 0),
            'taxableProfit' => $taxCalculation['taxableIncome'],
            'rateConfigured' => $taxCalculation['rateConfigured'],
            'taxUnavailable' => $taxCalculation['taxUnavailable'] ?? !$taxCalculation['rateConfigured'],
            'unavailableReason' => $taxCalculation['unavailableReason'] ?? null,
            'taxLoss' => $taxCalculation['taxLoss'],
            'companyCategory' => $taxCalculation['companyCategory'],
            'profitRouting' => $taxCalculation['profitRouting'],
            'calculationType' => $taxCalculation['calculationType'],
            'rebate' => $taxCalculation['rebate'],
            'rebateMarginalRelief' => $taxCalculation['rebateMarginalRelief'],
            'adjustments' => $taxCalculation['adjustments'],
            'annualGrossTax' => $annualGrossTax,
            'usesAdvancedTaxProfile' => $taxCalculation['usesAdvancedTaxProfile'],
            'isPeriodEstimate' => $isPeriod,
            'provisionThrough' => $periodThrough,
            'cumulativeProvision' => $accruedTax['grossTax'],
            'statutorySettlement' => (!$isPeriod || $start <= $fyStart) && $periodThrough === $fyEnd && $annualGrossTax !== null
                ? bcTaxSettlement($annualGrossTax,$paidTax) : null,
            'taxBeforeRebate' => $taxCalculation['taxBeforeRebate'],
            'rebateLimit' => $taxCalculation['rebateLimit'],
            'slabBreakdown' => $taxCalculation['slabBreakdown'],
            'defaultPersonalSlabs' => $taxCalculation['defaultPersonalSlabs'],
            'personalTaxSlabs' => $taxCalculation['personalTaxSlabs'] ?? null,
            'configuredRate' => $taxCalculation['configuredRate'],
            'rate' => $taxCalculation['rateConfigured'] ? $rate : null,
            'baseTax' => $baseTax,
            'surcharge' => $taxCalculation['surcharge'],
            'surchargeRate' => $taxCalculation['surchargeRate'],
            'specialSurchargeRate' => $taxCalculation['specialSurchargeRate'],
            'surchargeRelief' => $taxCalculation['surchargeRelief'],
            'cess' => $cess,
            'applyCess' => $taxCalculation['applyCess'],
            'grossTax' => $taxCalculation['rateConfigured'] ? $grossTax : null,
            'openingPayable' => $openingPayable,
            'directTaxPaid' => $directTaxPaid,
            'tdsTcsPaid' => $tdsPaid,
            'paidTax' => $paidTax,
            'netPayable' => $grossTax === null ? null : max(0.0, $openingPayable + $grossTax - $paidTax),
            'knownOpeningPayable' => max(0.0, $openingPayable - $paidTax),
            'refundDue' => $taxCalculation['rateConfigured'] ? max(0.0, $paidTax - $openingPayable - $grossTax) : null,
        ];
        if ($isPeriod) {
            $gstThrough = min($businessDate, $fyEnd);
            $gstDirectPaid = bcDeltaTotal($pdo, $financialYear, 'income_tax_paid', $fyStart, $gstThrough);
            $gstTdsPaid = bcDeltaTotal($pdo, $financialYear, 'tds_income_credit', $fyStart, $gstThrough);
            $gstPaidTotal = $gstDirectPaid + $gstTdsPaid;
            $gstOpeningPayable = (float)($opening['incomeTaxPayable'] ?? 0);
            $gstAccrued = bcCumulativeTaxProvision($financialYear, $annualTax, $gstThrough);
            $gstCalc = array_replace($annualTax, $gstAccrued);
            $gstGross = $gstCalc['grossTax'];
            $gstIncomeTax = [
                'netProfit' => (float)($annualPnl['netProfit'] ?? 0),
                'taxableProfit' => $gstCalc['taxableIncome'],
                'rateConfigured' => $gstCalc['rateConfigured'],
                'rate' => $gstCalc['rateConfigured'] ? $gstCalc['rate'] : null,
                'configuredRate' => $gstCalc['configuredRate'],
                'baseTax' => $gstCalc['baseTax'],
                'surcharge' => $gstCalc['surcharge'],
                'cess' => $gstCalc['cess'],
                'applyCess' => $gstCalc['applyCess'],
                'grossTax' => $gstGross,
                'openingPayable' => $gstOpeningPayable,
                'directTaxPaid' => $gstDirectPaid,
                'tdsTcsPaid' => $gstTdsPaid,
                'paidTax' => $gstPaidTotal,
                'netPayable' => $gstGross === null ? null : max(0.0, $gstOpeningPayable + $gstGross - $gstPaidTotal),
                'refundDue' => $gstCalc['rateConfigured'] ? max(0.0, $gstPaidTotal - $gstOpeningPayable - $gstGross) : null,
            ];
        } else {
            $gstIncomeTax = $tax;
        }
        $periodIncomeTaxProvision = $tax['grossTax'];
        // All financial values consumed by report charts are aggregated here in PHP.
        $metrics = $needsMetrics ? bcDeltaDashboard($pdo, $financialYear, false, $needsTrend) : null;
        // The position statement uses the same current ledger snapshot as the balance cards.
        $turnoverForMargin = (float)($pnl['turnover'] ?? 0);
        $pnl['grossMarginPct'] = abs($turnoverForMargin) > 0.000001 ? round((float)($pnl['grossProfit'] ?? 0) * 100 / $turnoverForMargin, 2) : null;
        $pnl['netMarginPct'] = abs($turnoverForMargin) > 0.000001 ? round((float)($pnl['netProfit'] ?? 0) * 100 / $turnoverForMargin, 2) : null;
        $pnl['incomeTaxProvision'] = $periodIncomeTaxProvision;
        $pnl['profitAfterTax'] = $periodIncomeTaxProvision === null ? null : round((float)($pnl['netProfit'] ?? 0) - (float)$periodIncomeTaxProvision, 2);
        $sheetDate = min($end ?: $businessDate,$businessDate);
        $sheet = bcCachedFinancialYearReport($pdo,$financialYear,'authoritative-balance-v4-' . $sheetDate,
            static fn(): array => BillCraftServerCalc::calculateTallyBalanceSheet($pdo,$financialYear,$sheetDate,$annualTax));
        $assets = $sheet['currentAssets'];
        $liabilities = $sheet['currentLiabilities'];
        $accountBalances = bcDeltaAccountBalances($pdo,$financialYear,$sheet['asOfDate']);
        $pnl['balanceSheet'] = array_replace($sheet, [
            'totalLiabilities'=>$sheet['totalLiabilitiesOutside'],
            'totalLiabilitiesAndEquity'=>$sheet['totalLiabilities'],
            'cashAsset'=>$assets['cashInHand'], 'bankAsset'=>$assets['bankBalances'],
            'cashShortfall'=>max(0.0,-$accountBalances['cash']), 'bankOverdraft'=>max(0.0,-$accountBalances['bank']),
            'negativeCashBank'=>$liabilities['overdraft'], 'netPosition'=>$sheet['netWorth'],
            'incomeTaxRateConfigured'=>$liabilities['incomeTaxRateConfigured'],
            'totalTaxProvision'=>$liabilities['incomeTaxProvision'] === null ? null : round($liabilities['incomeTaxProvision']+$liabilities['dutiesAndTaxes']+$liabilities['tdsPayable']+$liabilities['payrollPayable'],2),
            'customerAdvances'=>$liabilities['customerAdvances'],
        ]);
        $pnl['totalReceivables'] = $assets['sundryDebtors'];
        $pnl['fixedAssetsGrossBlock'] = (float)($sheet['fixedAssets']['grossBlock'] ?? 0);
        $pnl['accumulatedDepreciation'] = (float)($sheet['fixedAssets']['accumulatedDepreciation'] ?? 0);
        $pnl['priorAccumulatedDepreciation'] = (float)($sheet['fixedAssets']['priorAccumulatedDepreciation'] ?? 0);
        if (in_array($section, ['overview','statement','full'], true)) {
            $pnl['belowCostSales'] = bcBelowCostProductSales($pdo, $financialYear, $start, $end, false);
        }
        $pnl['interestSummary']['loanInterest']['accruedEstimate'] = round((float)($sheet['loans']['accruedInterestEstimate'] ?? 0.0), 2);
        if ($needsCharts) {
            $pat = $pnl['profitAfterTax'];
            $expenseRows = is_array($pnl['expenseBreakdown'] ?? null) ? $pnl['expenseBreakdown'] : [];
            $expenseSegments = [];
            foreach (array_slice($expenseRows, 0, 6) as $row) {
                $expenseSegments[] = ['label'=>(string)($row['name'] ?? 'Other'), 'value'=>max(0.0,(float)($row['amount'] ?? 0))];
            }
            if (count($expenseRows) > 6) {
                $otherExpense = 0.0;
                foreach (array_slice($expenseRows, 6) as $row) $otherExpense += (float)($row['amount'] ?? 0);
                $expenseSegments[] = ['label'=>'Other expense heads','value'=>max(0.0,$otherExpense)];
            }
            $assetMix = [
                ['label'=>'Cash in Hand','value'=>$assets['cashInHand']],
                ['label'=>'Bank / UPI','value'=>$assets['bankBalances']],
                ['label'=>'Trade Receivables','value'=>max(0.0,(float)($pnl['totalReceivables'] ?? 0))],
                ['label'=>'Inventory Estimate','value'=>$assets['closingStock']],
                ['label'=>'Available ITC','value'=>$assets['gstItc']],
                ['label'=>'Fixed Assets · Net','value'=>$sheet['fixedAssets']['netBlock']],
            ];
            $pnlBars = [
                ['label'=>'Taxable Turnover','value'=>(float)($pnl['turnover'] ?? 0),'tone'=>'positive'],
                ['label'=>'Cost of Goods Sold','value'=>-(float)($pnl['cogs'] ?? 0),'tone'=>'warning'],
                ['label'=>'Gross Profit','value'=>(float)($pnl['grossProfit'] ?? 0),'tone'=>'info'],
                ['label'=>'Operating & Finance Expenses','value'=>-(float)($pnl['operatingExpenses'] ?? 0),'tone'=>'warning'],
                ['label'=>'Fixed Asset Depreciation','value'=>-(float)($pnl['depreciation'] ?? 0),'tone'=>'warning'],
                ['label'=>'Business Losses & ITC Reversals','value'=>-(float)($pnl['losses'] ?? 0),'tone'=>'negative'],
                ['label'=>'Profit Before Tax','value'=>(float)($pnl['netProfit'] ?? 0),'tone'=>((float)($pnl['netProfit'] ?? 0)) >= 0 ? 'positive' : 'negative'],
                ['label'=>'Profit After Tax · Estimate','value'=>$pat,'tone'=>$pat === null || $pat >= 0 ? 'info' : 'negative'],
            ];
            $pnlMix = [
                ['label'=>'Cost of Goods Sold','value'=>max(0.0,(float)($pnl['cogs'] ?? 0))],
                ['label'=>'Operating & Finance Expenses','value'=>max(0.0,(float)($pnl['operatingExpenses'] ?? 0))],
                ['label'=>'Fixed Asset Depreciation','value'=>max(0.0,(float)($pnl['depreciation'] ?? 0))],
                ['label'=>'Business Losses / ITC Reversals','value'=>max(0.0,(float)($pnl['losses'] ?? 0))],
                ['label'=>'Estimated Income Tax Provision','value'=>$periodIncomeTaxProvision === null ? null : max(0.0,(float)$periodIncomeTaxProvision)],
                ['label'=>'Profit After Tax','value'=>$pat === null ? null : max(0.0,$pat)],
            ];
            $outputGst = (float)($pnl['outputGst'] ?? 0);
            $inputItc = (float)($pnl['inputItc'] ?? 0);
            $gstPaid = (float)($pnl['gstPaidInPeriod'] ?? 0);
            $gstPosition = (float)($pnl['periodGstPosition'] ?? 0);
            $periodGstDue = (float)($pnl['periodGstDue'] ?? 0);
            $chartIncomeTaxPayable = $tax['netPayable'];
            $totalTaxCombined = $chartIncomeTaxPayable === null ? null : round($periodGstDue + (float)$chartIncomeTaxPayable, 2);
            $pnlOverviewBars = [
                ['key' => 'sales', 'label' => 'Sales', 'value' => isset($pnl['turnover']) && is_numeric($pnl['turnover']) ? round((float)$pnl['turnover'], 2) : null],
                ['key' => 'cogs', 'label' => 'Cost of Goods Sold', 'value' => isset($pnl['cogs']) && is_numeric($pnl['cogs']) ? round((float)$pnl['cogs'], 2) : null],
                ['key' => 'grossProfit', 'label' => 'Gross Profit', 'value' => isset($pnl['grossProfit']) && is_numeric($pnl['grossProfit']) ? round((float)$pnl['grossProfit'], 2) : null],
                ['key' => 'totalExpenses', 'label' => 'Total Expenses', 'value' => isset($pnl['expenses']) && is_numeric($pnl['expenses']) ? round((float)$pnl['expenses'], 2) : null],
                ['key' => 'pbt', 'label' => 'Profit Before Tax (PBT)', 'value' => isset($pnl['netProfit']) && is_numeric($pnl['netProfit']) ? round((float)$pnl['netProfit'], 2) : null],
                ['key' => 'totalMargin', 'label' => 'Total Margin (Item Sales)', 'value' => isset($pnl['itemSalesMargin']) && is_numeric($pnl['itemSalesMargin']) ? round((float)$pnl['itemSalesMargin'], 2) : null],
                ['key' => 'totalTax', 'label' => 'Total Tax Payable (GST + Income Tax)', 'value' => $totalTaxCombined],
            ];
            $gstBars = [
                ['label'=>'Output GST','value'=>$outputGst,'tone'=>'info'],
                ['label'=>'Eligible Input ITC','value'=>$inputItc,'tone'=>'positive'],
                ['label'=>'GST Challans Paid','value'=>$gstPaid,'tone'=>'warning'],
                ['label'=>$gstPosition < 0 ? 'Period Credit / Excess' : 'Net GST Payable','value'=>abs($gstPosition),'tone'=>$gstPosition < 0 ? 'positive' : 'negative'],
            ];
            // Precompute chart proportions and bar scales on the server as well.
            foreach ([$pnlMix, $assetMix, $expenseSegments] as &$donutRows) {
                $donutTotal = array_sum(array_map(static fn($row) => max(0.0,(float)($row['value'] ?? 0)), $donutRows));
                foreach ($donutRows as &$donutRow) { $donutRow['pct'] = $donutTotal > 0 ? round(max(0.0,(float)$donutRow['value']) * 100 / $donutTotal, 1) : 0.0; $donutRow['serverTotal'] = round($donutTotal, 2); }
                unset($donutRow);
            }
            unset($donutRows);
            foreach ([$pnlBars, $gstBars] as &$barRows) {
                $barMax = 1.0;
                foreach ($barRows as $barRow) $barMax = max($barMax, abs((float)($barRow['value'] ?? 0)));
                foreach ($barRows as &$barRow) $barRow['widthPct'] = round(abs((float)($barRow['value'] ?? 0)) * 100 / $barMax, 2);
                unset($barRow);
            }
            unset($barRows);
            $monthlyTrendMax = 1.0;
            foreach (($pnl['monthlyTrend'] ?? []) as $monthRow) $monthlyTrendMax = max($monthlyTrendMax, (float)($monthRow['sales'] ?? 0), (float)($monthRow['costs'] ?? 0), abs((float)($monthRow['profit'] ?? 0)));
            $pnl['chartData'] = [
                'fixedAssetsAsOf'=>date('Y-m-d'),
                'fixedAssetMix'=>array_map(static fn($label,$value)=>['label'=>$label,'value'=>round($value,2)],array_keys($metrics['fixedAssetMix']),array_values($metrics['fixedAssetMix'])),
                'pnlBars'=>$pnlBars,'pnlMix'=>$pnlMix,'assetMix'=>$assetMix,
                'expenseSegments'=>$expenseSegments,'gstBars'=>$gstBars,
                'workingCapital'=>[
                    ['label'=>'Cash and bank', 'value'=>(float)($accounts['cash'] ?? 0) + (float)($accounts['bank'] ?? 0)],
                    ['label'=>'Trade receivables', 'value'=>(float)($metrics['outstanding'] ?? 0)],
                    ['label'=>'Trade payables', 'value'=>(float)($metrics['supplierDue'] ?? 0)],
                    ['label'=>'Stock valuation', 'value'=>(float)($metrics['inventoryValue'] ?? 0)],
                ],
                'gstByHead'=>array_map(static fn($head) => [
                    'label'=>strtoupper($head),
                    'value'=>(float)($gst['headWisePayable']['remainingByHead'][$head] ?? 0),
                ], ['igst','cgst','sgst']),
                'profitAfterTax'=>$pat,'monthlyTrendMax'=>$monthlyTrendMax,
                'currentAssetTotal'=>array_sum(array_column($assetMix,'value')),
                'turnoverTotal'=>(float)($pnl['turnover'] ?? 0),
                'expenseTotal'=>(float)($pnl['expenses'] ?? 0),
                'totalTaxCombined'=>$totalTaxCombined,
                'pnlOverviewBars'=>$pnlOverviewBars,
            ];
        }
        // Reuse the dashboard aggregation already calculated for the report so
        // Reports and Profit & Loss do not need a second dashboard_metrics request.
        $pnl['companyCategory'] = $tax['companyCategory'];
        $pnl['profitRouting'] = $tax['profitRouting'];
        $cardTotals = bcMasterCardTotals($pdo,$financialYear,'pnl',['turnover','cogs','operating_expense','depreciation','other_income','losses','invoice_value','invoice_count','receivables','purchase_cost']);
        if (bcLedgerProjectionRevision($pdo,$financialYear,false) !== $reportRevision || date('Y-m-d') !== $businessDate) respond(409,['ok'=>false,'error'=>'The ledger changed while building the report. Reload the report.']);
        $context = ['financialYear'=>$financialYear,'start'=>$start,'end'=>$end,'revision'=>(string)$reportRevision,'businessDate'=>$businessDate];
        $pnlResponse = ['ok'=>true,'pnl'=>$pnl,'incomeTax'=>$tax,'gstIncomeTax'=>$gstIncomeTax,'metrics'=>$metrics,'cardTotals'=>$cardTotals,'reportContext'=>$context];
        bcReportCachePut($pdo, $financialYear, $pnlCacheKey, $reportRevision, $pnlResponse);
        respond(200, bcTabSave($pdo, $ticket, $pnlResponse));
    }

    if ($action === 'get_below_cost_sales') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database first.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        bcDeltaInitialize($pdo, $financialYear);
        $start = isset($request['start']) && is_string($request['start']) && $request['start'] !== '' ? $request['start'] : null;
        $end = isset($request['end']) && is_string($request['end']) && $request['end'] !== '' ? $request['end'] : null;
        foreach ([$start, $end] as $dVal) {
            if ($dVal !== null && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $dVal) || !checkdate((int)substr($dVal, 5, 2), (int)substr($dVal, 8, 2), (int)substr($dVal, 0, 4)))) {
                throw new InvalidArgumentException('Report date filter is invalid.');
            }
        }
        $page = max(1, (int)($request['page'] ?? 1));
        $limit = max(1, min(200, (int)($request['limit'] ?? 25)));
        $search = is_string($request['search'] ?? null) ? trim($request['search']) : '';
        $belowCost = bcBelowCostProductSales($pdo, $financialYear, $start, $end, true, $page, $limit, $search);
        respond(200, ['ok' => true, 'belowCostSales' => $belowCost]);
    }

    if ($action === 'export_balance_sheet') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before exporting the Balance Sheet.']);
        }
        $pdo = databaseConnection($database, $config);
        $asOf = is_string($request['asOfDate'] ?? null) ? $request['asOfDate'] : null;
        $sheet = BillCraftServerCalc::calculateTallyBalanceSheet($pdo,$financialYear,$asOf);
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
        $currency = $settings['currency'] ?? 'INR';
        $company = is_array($settings['company'] ?? null) ? $settings['company'] : [];
        $rows = [
            ['BALANCE SHEET & SCHEDULES', (string)($company['name'] ?? 'Company')],
            ['GSTIN', (string)($company['gstin'] ?? 'Not entered')],
            ['PAN', (string)($company['pan'] ?? 'Not entered')],
            ['Financial Year', $financialYear],
            ['Balance Sheet As Of', $sheet['asOfDate']],
            ['Generated On', date('Y-m-d')],
            ['Note', 'Management statement from BillCraft Pro records. Sum only Group Total or Grand Total rows to avoid double-counting.'],
            [], ['BALANCE SHEET', 'Row Type', 'Particulars', 'Amount (' . $currency . ')'],
        ];
        foreach (['assets'=>'Assets','liabilities'=>'Liabilities / Equity'] as $section => $label) {
            foreach ($sheet[$section] as $group) {
                if (!is_array($group)) continue;
                foreach ($group['breakdown'] as $line) $rows[] = [$label, 'Line Item', $line['name'], $line['amount'] ?? 'N/A'];
                $rows[] = [$label, 'Group Total', $group['name'], $group['amount'] ?? 'N/A'];
            }
            $rows[] = [$label, 'Grand Total', 'Total ' . $label, $sheet[$section]['total'] ?? 'N/A'];
        }
        foreach ($sheet['balanceIssues'] as $issue) $rows[] = ['Reconciliation', 'Check', $issue, ''];
        $rows[] = [];
        $rows[] = ['FIXED ASSETS SCHEDULE', 'Asset Name', 'Category', 'Purchase Date', 'Cost (' . $currency . ')'];
        $assetCostTotal = 0.0;
        foreach (loadRecordTable($pdo, BILLCRAFT_TABLES['fixedAssets'], $financialYear) as $asset) {
            $acquisitions = is_array($asset['acquisitions'] ?? null) && $asset['acquisitions'] ? $asset['acquisitions'] : [$asset];
            foreach ($acquisitions as $acq) {
                $pDate = (string)($acq['purchaseDate'] ?? $asset['purchaseDate'] ?? '');
                if ($pDate <= $sheet['asOfDate']) {
                    $cost = (float)($acq['cost'] ?? $asset['cost'] ?? 0);
                    $assetCostTotal += $cost;
                    $rows[] = ['Fixed Asset', (string)($asset['name'] ?? 'Asset'), (string)($asset['category'] ?? 'Equipment'), $pDate, round($cost, 2)];
                }
            }
        }
        $rows[] = ['TOTAL', 'Total Fixed Assets (Gross Cost)', '', '', round($assetCostTotal, 2)];
        $rows[] = [];
        $rows[] = ['INVENTORY SCHEDULE', 'Product', 'Quantity', 'Avg Landed Rate (' . $currency . ')', 'Stock Value (' . $currency . ')'];
        $invQtyTotal = 0.0;
        $invValTotal = 0.0;
        foreach (loadRecordTableChunks($pdo,BILLCRAFT_TABLES['products'],$financialYear) as $product) {
            $fifo = buildServerFifoBatches($product,serverFifoProductMoves($pdo,$financialYear,(string)$product['id']),$financialYear,$sheet['asOfDate']);
            $qty = $value = 0.0;
            foreach ($fifo['batches'] as $lot) {
                $qty += $lot['remaining'];
                $value += $lot['remaining']*($lot['buy']+($lot['capitalizedGstPerUnit']??0));
            }
            $invQtyTotal += $qty;
            $invValTotal += $value;
            $invQtyStr = rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
            $rows[] = ['Inventory',(string)($product['name']??''),$invQtyStr !== '' ? $invQtyStr : '0',$qty>0 ? round($value/$qty,2) : 0.0,round($value,2)];
        }
        $invQtyTotalStr = rtrim(rtrim(number_format($invQtyTotal, 3, '.', ''), '0'), '.');
        $rows[] = ['TOTAL', 'Total Closing Inventory', $invQtyTotalStr !== '' ? $invQtyTotalStr : '0', '', round($invValTotal, 2)];
        $rows[] = [];
        $rows[] = ['RECEIVABLES SCHEDULE', 'Invoice #', 'Customer', 'Date', 'Total (' . $currency . ')', 'Paid (' . $currency . ')', 'Outstanding (' . $currency . ')'];
        $recTotalSum = $recPaidSum = $recBalSum = 0.0;
        BillCraftServerCalc::calculateAgingAnalysis($pdo,$financialYear,$sheet['asOfDate'],null,null,
            static function (array $debtor) use (&$rows, &$recTotalSum, &$recPaidSum, &$recBalSum): void {
                $dTotal = (float)($debtor['total'] ?? 0);
                $dPaid = (float)($debtor['paid'] ?? 0);
                $dBal = (float)($debtor['bal'] ?? 0);
                $recTotalSum += $dTotal;
                $recPaidSum += $dPaid;
                $recBalSum += $dBal;
                $rows[] = ['Receivable',$debtor['no'],$debtor['customer'],$debtor['date'],round($dTotal,2),round($dPaid,2),round($dBal,2)];
            });
        $rows[] = ['TOTAL', 'Total Customer Receivables', '', '', round($recTotalSum, 2), round($recPaidSum, 2), round($recBalSum, 2)];
        $sanitizeCell = static function ($cell): string {
            if (is_int($cell)) return (string)$cell;
            if (is_float($cell)) return is_finite($cell) ? number_format($cell, 2, '.', '') : '0.00';
            $text = (string)($cell ?? '');
            if ($text !== '' && preg_match('/\A\s*[=+\-@]/', $text)) $text = "'" . $text;
            return $text;
        };
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) throw new RuntimeException('Could not prepare Balance Sheet CSV.');
        fwrite($stream, "\xEF\xBB\xBF");
        foreach ($rows as $row) fputcsv($stream, array_map($sanitizeCell, $row), ',', '"', '\\');
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
        if (!is_string($csv)) throw new RuntimeException('Could not encode Balance Sheet CSV.');
        respond(200, ['ok' => true, 'filename' => 'Balance_Sheet_' . preg_replace('/[^0-9-]/', '', $financialYear) . '_' . date('Y-m-d') . '.csv', 'csvBase64' => base64_encode($csv), 'summary' => ['totalAssets'=>(float)($sheet['totalAssets'] ?? 0),'totalLiabilities'=>(float)($sheet['totalLiabilitiesOutside'] ?? 0),'netPosition'=>$sheet['liabilities']['capitalAccount']['amount'] ?? null]]);
    }

    if ($action === 'get_stock_fifo') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database first.']);
        }
        $productId = trim((string)($request['id'] ?? ''));
        if ($productId === '') throw new InvalidArgumentException('Product ID is required for FIFO stock history.');
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $context = loadServerFifoContext($pdo, $financialYear, [['pid' => $productId]]);
        $product = $context['products'][$productId] ?? null;
        if (!$product) throw new InvalidArgumentException('Product was not found in the active financial year.');
        $fifo = buildServerFifoBatches($product, serverFifoProductMoves($pdo, $financialYear, $productId), $financialYear, (string)($request['asOfDate'] ?? ''));
        $inwardQty = 0.0;
        $inwardValue = 0.0;
        $remainingValue = 0.0;
        foreach ($fifo['batches'] as $batch) {
            $inwardQty += (float)($batch['qty'] ?? 0);
            $inwardValue += (float)($batch['qty'] ?? 0) * (float)($batch['buy'] ?? 0);
            $remainingValue += (float)($batch['remaining'] ?? 0) * (float)($batch['buy'] ?? 0);
        }
        $active = $fifo['activeBatch'];
        $activeSaleRate = $active && (float)($active['sale'] ?? 0) > 0
            ? (float)$active['sale']
            : ((float)($product['sale'] ?? 0) > 0 ? (float)$product['sale'] : (float)($product['buy'] ?? 0));
        $activeBuyRate = $active && (float)($active['buy'] ?? 0) > 0
            ? (float)$active['buy'] : (float)($product['buy'] ?? 0);
        $product['stock'] = round(max(0.0, $inwardQty - (float)$fifo['outwardQty']), 6);
        $data = [
            'batches' => $fifo['batches'],
            'activeBatch' => $active,
            'activeSaleRate' => $activeSaleRate,
            'activeBuyRate' => $activeBuyRate,
            'totalInwardQty' => round($inwardQty, 3),
            'totalOutwardQty' => round((float)$fifo['outwardQty'], 3),
            'currentStock' => $product['stock'],
            'inwardValuation' => round($inwardValue, 2),
            'activeRemainingValuation' => round($remainingValue, 2),
        ];
        respond(200, ['ok' => true, 'product' => $product, 'fifo' => $data]);
    }

    if ($action === 'get_stock_valuation') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') {
            throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        }
        if (!accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database first.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, []);
        $stock = BillCraftServerCalc::calculateStockValuation($pdo, $financialYear, date('Y-m-d'));
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'stock' => $stock, 'cardTotals'=>bcMasterCardTotals($pdo,$financialYear,'stock',['inventory_value','retail_inventory_value','inventory_units','low_stock_count','product_count'])]));
    }


    if ($action === 'get_stock_supplier_options') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before loading stock suppliers.']);$productId=trim((string)($request['productId']??''));if($productId==='')throw new InvalidArgumentException('Select a product first.');$pdo=databaseConnection($database,$config);$supplierMap=[];$movementCriteria=[];foreach(['pid','productId','product_id','productID'] as $field)$movementCriteria[$field]=[$productId];foreach(loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$movementCriteria) as $move){if(($move['type']??'')!=='Purchase'||(string)($move['pid']??$move['productId']??$move['product_id']??$move['productID']??'')!==$productId)continue;$name=trim((string)($move['supplier']??''));if($name==='')continue;$supplierMap[strtolower($name)]=['name'=>$name,'buy'=>max(0.0,(float)($move['buy']??0)),'gst'=>max(0.0,(float)($move['gst']??0)),'supplierState'=>(string)($move['supplierState']??'')];}respond(200,['ok'=>true,'suppliers'=>array_values($supplierMap)]);
    }

    if ($action === 'preview_supplier_return') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before calculating supplier return.']);$productId=trim((string)($request['productId']??''));$supplierName=trim((string)($request['supplierName']??''));$qty=(float)($request['quantity']??0);if($productId===''||$supplierName===''||!is_finite($qty)||$qty<=0)throw new InvalidArgumentException('Choose supplier and enter return quantity.');$pdo=databaseConnection($database,$config);$source=null;$movementCriteria=[];foreach(['pid','productId','product_id','productID'] as $field)$movementCriteria[$field]=[$productId];foreach(loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$movementCriteria) as $move)if(($move['type']??'')==='Purchase'&&(string)($move['pid']??$move['productId']??$move['product_id']??$move['productID']??'')===$productId&&strcasecmp(trim((string)($move['supplier']??'')),$supplierName)===0)$source=$move;if(!$source)throw new InvalidArgumentException('Supplier purchase rate was not found for this product.');[$base,$gst,$refund]=bcSupplierReturnTotals($qty,(float)($source['buy']??0),(float)($source['gst']??0));$input=max(0.0,(float)($source['inputGst']??0));$factor=$input>0.005?$gst/$input:0.0;$cgst=round((float)($source['cgst']??0)*$factor,2);$sgst=round((float)($source['sgst']??0)*$factor,2);$igst=round((float)($source['igst']??0)*$factor,2);if($cgst+$sgst+$igst<=0.005){$settings=loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];$company=is_array($settings['company']??null)?$settings['company']:[];$companyState=(string)($company['code']??substr((string)($company['gstin']??''),0,2));$supplierState=(string)($source['supplierState']??'');if($companyState!==''&&$supplierState!==''&&str_pad($companyState,2,'0',STR_PAD_LEFT)!==str_pad($supplierState,2,'0',STR_PAD_LEFT))$igst=$gst;else{$cgst=round($gst/2,2);$sgst=round($gst-$cgst,2);}}respond(200,['ok'=>true,'calculation'=>['supplier'=>$supplierName,'quantity'=>$qty,'unitRate'=>(float)($source['buy']??0),'taxable'=>$base,'gstRate'=>(float)($source['gst']??0),'cgst'=>$cgst,'sgst'=>$sgst,'igst'=>$igst,'gst'=>$gst,'refund'=>$refund]]);
    }

    if ($action === 'get_customer_invoices') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok'=>false,'error'=>'Sign in before searching customer invoices.']);
        $customer = trim((string)($request['customer'] ?? ''));
        if (mb_strlen($customer) < 2) respond(200, ['ok'=>true,'invoices'=>[]]);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $options = customerReturnInvoiceOptions($pdo, $financialYear, $customer, trim((string)($request['productId'] ?? '')));
        respond(200, ['ok'=>true,'invoices'=>$options]);
    }

    if ($action === 'get_customer_return_lines') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before searching return invoices.']);$productId=trim((string)($request['productId']??''));if($productId==='')throw new InvalidArgumentException('Choose a product before searching its returnable invoices.');$pdo=databaseConnection($database,$config);$returnedByLine=[];foreach(loadRecordTableChunks($pdo,BILLCRAFT_TABLES['moves'],$financialYear,BILLCRAFT_DB_BATCH_SIZE,['type','inv','pid','returnLineIndex','qty']) as $move)if(($move['type']??'')==='Customer Return'&&(string)($move['pid']??'')===$productId){$key=(string)($move['inv']??'')."\t".(int)($move['returnLineIndex']??-1);$returnedByLine[$key]=($returnedByLine[$key]??0.0)+(float)($move['qty']??0);}$rows=[];foreach(loadRecordTableChunks($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,BILLCRAFT_DB_BATCH_SIZE,['id','no','customer','items']) as $invoice){$items=is_array($invoice['items']??null)?$invoice['items']:(json_decode((string)($invoice['items']??'[]'),true)??[]);foreach($items as $lineIndex=>$line){if(!is_array($line)||(string)($line['pid']??$line['productId']??'')!==$productId)continue;$sold=max(0.0,(float)($line['net']??$line['qty']??$line['quantity']??0));$returned=(float)($returnedByLine[(string)($invoice['id']??'')."\t".(int)$lineIndex]??0.0);$remaining=round(max(0.0,$sold-$returned),3);if($remaining<=0.0001)continue;$rows[]=['invoiceId'=>(string)($invoice['id']??''),'invoiceNo'=>(string)($invoice['no']??''),'customer'=>(string)($invoice['customer']??''),'productId'=>$productId,'lineIndex'=>(int)$lineIndex,'remainingQuantity'=>$remaining,'unit'=>(string)($line['unit']??'units')];}}usort($rows,static fn($a,$b)=>strcmp($b['invoiceNo'],$a['invoiceNo']));respond(200,['ok'=>true,'lines'=>$rows]);
    }

    if ($action === 'search_gst_note_invoices') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before searching invoices.']);$query=strtolower(trim((string)($request['query']??'')));$queryDigits=preg_replace('/\D/','',$query);if(strlen($query)<2)respond(200,['ok'=>true,'invoices'=>[]]);$pdo=databaseConnection($database,$config);$rows=[];foreach(loadRecordTableChunks($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,BILLCRAFT_DB_BATCH_SIZE,['no','customer','total','date']) as $invoice){$no=(string)($invoice['no']??'');if($no===''||!(stripos($no,$query)!==false||(strlen($queryDigits)>=2&&str_contains(preg_replace('/\D/','',$no),$queryDigits))))continue;$rows[]=['no'=>$no,'customer'=>(string)($invoice['customer']??''),'total'=>(float)($invoice['total']??0),'date'=>(string)($invoice['date']??'')];usort($rows,static fn($a,$b)=>((stripos($a['no'],$query)===0?0:1)<=>(stripos($b['no'],$query)===0?0:1))?:strcmp($a['no'],$b['no']));if(count($rows)>12)array_pop($rows);}respond(200,['ok'=>true,'invoices'=>$rows]);
    }
    if ($action === 'get_gst_note_invoice_lines') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before loading invoice items.']);$invoiceNo=trim((string)($request['invoiceNo']??''));$pdo=databaseConnection($database,$config);$invoice=findRecordTableMatch($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,static fn($row)=>strcasecmp(trim((string)($row['no']??'')),$invoiceNo)===0,['id','no','customer','items','isIgst','igst','cgst','sgst']);if(!$invoice)throw new InvalidArgumentException('Choose a valid customer invoice.');$items=is_array($invoice['items']??null)?$invoice['items']:(json_decode((string)($invoice['items']??'[]'),true)??[]);$usedReturnByLine=[];foreach(loadRecordTableChunks($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,BILLCRAFT_DB_BATCH_SIZE,['origInvId','returnProductId','returnLineIndex','returnQty']) as $note)if((string)($note['origInvId']??'')===(string)($invoice['id']??'')){$key=(string)($note['returnProductId']??'')."\t".(int)($note['returnLineIndex']??-1);$usedReturnByLine[$key]=($usedReturnByLine[$key]??0.0)+(float)($note['returnQty']??0);}$lines=[];foreach($items as $lineIndex=>$line){if(!is_array($line))continue;$pid=(string)($line['pid']??$line['productId']??'');$sold=max(0.0,(float)($line['net']??$line['qty']??$line['quantity']??0));$used=(float)($usedReturnByLine[$pid."\t".(int)$lineIndex]??0.0);$remaining=max(0.0,$sold-$used);if($remaining>0.000001)$lines[]=['lineIndex'=>(int)$lineIndex,'productId'=>$pid,'productName'=>(string)($line['name']??$line['product']??'Product'),'soldQuantity'=>$sold,'remainingQuantity'=>$remaining,'unit'=>(string)($line['unit']??'units'),'gstRate'=>(float)($line['gst']??$line['gstRate']??0)];}respond(200,['ok'=>true,'lines'=>$lines]);
    }
    if ($action === 'preview_gst_note_return') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before calculating returned units.']);$invoiceNo=trim((string)($request['invoiceNo']??''));$lineIndex=(int)($request['lineIndex']??-1);$quantity=(float)($request['quantity']??0);if(!is_finite($quantity)||$quantity<=0)throw new InvalidArgumentException('Enter return quantity greater than zero.');$pdo=databaseConnection($database,$config);$invoice=findRecordTableMatch($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,static fn($row)=>strcasecmp(trim((string)($row['no']??'')),$invoiceNo)===0,['id','no','customer','items','isIgst','igst','cgst','sgst']);if(!$invoice)throw new InvalidArgumentException('Choose a valid customer invoice.');$items=is_array($invoice['items']??null)?$invoice['items']:(json_decode((string)($invoice['items']??'[]'),true)??[]);if(!isset($items[$lineIndex])||!is_array($items[$lineIndex]))throw new InvalidArgumentException('Choose an invoice product line.');$line=$items[$lineIndex];$productId=(string)($line['pid']??$line['productId']??'');$sold=max(0.0,(float)($line['net']??$line['qty']??$line['quantity']??0));$returned=0.0;foreach(loadRecordTableChunks($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,BILLCRAFT_DB_BATCH_SIZE,['origInvId','returnProductId','returnLineIndex','returnQty']) as $note)if((string)($note['origInvId']??'')===(string)($invoice['id']??'')&&(string)($note['returnProductId']??'')===$productId&&(int)($note['returnLineIndex']??-1)===$lineIndex)$returned+=(float)($note['returnQty']??0);$remaining=max(0.0,$sold-$returned);if($quantity>$remaining+0.000001)throw new InvalidArgumentException('Return quantity exceeds remaining invoice quantity of '.number_format($remaining,3,'.','').'.'); $rate=(float)($line['gst']??$line['gstRate']??0);$isIgst=!empty($invoice['isIgst'])||(float)($invoice['igst']??0)>0;[$taxable,$cgst,$sgst,$igst]=bcInvoiceReturnAmounts($line,$quantity,$sold,$isIgst,$returned);$gst=round($cgst+$sgst+$igst,2);$deductionPercent=(float)($request['deductionPercent']??0);$settlement=calculateReturnSettlement($taxable,$cgst,$sgst,$igst,$deductionPercent);respond(200,['ok'=>true,'preview'=>['lineIndex'=>$lineIndex,'productId'=>$productId,'productName'=>(string)($line['name']??$line['product']??'Product'),'quantity'=>$quantity,'remainingQuantity'=>$remaining,'taxable'=>$taxable,'gstRate'=>$rate,'gstAmt'=>$gst,'cgst'=>$cgst,'sgst'=>$sgst,'igst'=>$igst,'total'=>round($taxable+$gst,2),'deductionPercent'=>$deductionPercent,'deduction'=>$settlement['deduction'],'refund'=>$settlement['refund'],'netTaxable'=>$settlement['taxable'],'netCgst'=>$settlement['cgst'],'netSgst'=>$settlement['sgst'],'netIgst'=>$settlement['igst'],'isIgst'=>$isIgst]]);
    }
    if ($action === 'get_gst_note_invoice') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before loading invoice details.']);$number=trim((string)($request['invoiceNo']??''));if($number==='')throw new InvalidArgumentException('Choose an invoice number.');$pdo=databaseConnection($database,$config);createSchema($pdo);$invoice=findRecordTableMatch($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,static fn($row)=>strcasecmp(trim((string)($row['no']??'')),$number)===0,['id','no','customer','items','isIgst','igst','cgst','sgst']);if(!$invoice)throw new InvalidArgumentException('Invoice was not found.');$items=is_array($invoice['items']??null)?$invoice['items']:(json_decode((string)($invoice['items']??'[]'),true)??[]);$taxable=round(array_sum(array_map(static fn($line)=>(float)($line['taxable']??((float)($line['price']??0)*(float)($line['qty']??1))),$items)),2);$rates=array_values(array_unique(array_map(static fn($line)=>(string)(float)($line['gst']??$line['gstRate']??0),$items))); $isIgst=!empty($invoice['isIgst'])||(float)($invoice['igst']??0)>0;respond(200,['ok'=>true,'invoice'=>['id'=>$invoice['id']??'','no'=>$invoice['no']??'','customer'=>$invoice['customer']??'','taxable'=>$taxable,'gstRate'=>count($rates)===1?(float)$rates[0]:null,'isIgst'=>$isIgst,'cgst'=>(float)($invoice['cgst']??0),'sgst'=>(float)($invoice['sgst']??0),'igst'=>(float)($invoice['igst']??0)],'message'=>'Invoice details loaded from PHP backend.']);
    }

    if ($action === 'calculate_invoice') {
        $financialYear=financialYearFrom($request); $database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in to this database before calculating invoices.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $input=$request['invoice']??null; if(!is_array($input)||!is_array($input['items']??null))throw new InvalidArgumentException('Invoice rows are required for calculation.');
        $pdo=databaseConnection($database,$config); createSchema($pdo);
        // On item-add stock checks, skip unused settings and warm the revision-keyed FIFO cache so the immediate preview skips re-scanning moves.
        if (($input['checkStockOnly'] ?? false) === true) {
            $fifoMeta = [];
            allocateInvoiceItemsByFifoServer($pdo, $financialYear, $input['items'],
                (string)($input['id'] ?? ''), (string)($input['date'] ?? ''), true, $fifoMeta);
            foreach ($input['items'] as $idx => $checkItem) {
                if (!is_array($checkItem)) throw new InvalidArgumentException('Invoice item row is invalid.');
                $checkPid = trim((string)($checkItem['pid'] ?? $checkItem['productId'] ?? $checkItem['product_id'] ?? $checkItem['productID'] ?? ''));
                $checkName = trim((string)($checkItem['name'] ?? ''));
                $checkProduct = $fifoMeta['products'][$checkPid] ?? null;
                if (!$checkProduct || $checkPid === '' || $checkName === ''
                    || mb_strtolower($checkName, 'UTF-8') !== mb_strtolower(trim((string)($checkProduct['name'] ?? '')), 'UTF-8')) {
                    throw new InvalidArgumentException('Invoice item ' . ((int)$idx + 1)
                        . ' must match a saved product. Select it from suggestions or add it in Products first.');
                }
            }
            respond(200, ['ok'=>true, 'stockChecked'=>true]);
        }
        $settings=loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];
        $company=is_array($settings['company']??null)?$settings['company']:[];
        $allocateFifo = !array_key_exists('allocateFifo', $input) || $input['allocateFifo'] !== false;
        $fifoMeta = [];
        if ($allocateFifo) {
            $input['items'] = allocateInvoiceItemsByFifoServer($pdo, $financialYear, $input['items'], (string)($input['id'] ?? ''), (string)($input['date'] ?? ''), true, $fifoMeta);
        } else {
            foreach ($input['items'] as $sourceIndex => &$sourceItem) if (is_array($sourceItem)) $sourceItem['sourceIndex'] = $sourceIndex;
            unset($sourceItem);
        }
        $totals=calculateInvoiceServerPayload($input,$company);
        $totals['rateWarnings'] = invoiceGstRateWarnings($pdo, $financialYear, $totals['lines'], (string)($input['date'] ?? ''), $fifoMeta['products'] ?? []);
        $date=(string)($input['date']??''); $customerName=trim((string)($input['customer']??'')); $gstin=strtoupper(trim((string)($input['gstin']??'')));
        $buyerPan=strtoupper(trim((string)($input['customerPan']??'')));
        if($buyerPan===''&&strlen($gstin)===15)$buyerPan=substr($gstin,2,10);
        $customer=bcFindInvoiceCustomer($pdo,$financialYear,$buyerPan,$gstin,$customerName);
        if($buyerPan===''&&is_array($customer))$buyerPan=strtoupper(trim((string)($customer['pan']??'')));
        $base=round(max(0.0,(float)$totals['taxable']-(float)$totals['transportTaxableAmount']),2); $tds=0.0; $tdsError='';
        if(($customer['tds194qEligible']??false)===true && $base>0 && ($input['invType']??'')!=='Proforma Invoice'){
            if(!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$buyerPan))$tdsError='ग्राहक के 194Q TDS के लिए वैध PAN दर्ज करें।';
            elseif(!preg_match('/\A(\d{4})-(\d{2})-\d{2}\z/',$date,$dateMatch))$tdsError='चालान दिनांक सही दर्ज करें।';
            else{
                $startYear=(int)$dateMatch[1]-((int)$dateMatch[2]<4?1:0); $id=(string)($input['id']??'');
                $prior=bcInvoicePrior194QBase($pdo,$financialYear,$buyerPan,sprintf('%04d-04-01',$startYear),$date,$id);
                $chargeable=max(0.0,$prior+$base-5000000)-max(0.0,$prior-5000000);
                $companyPan=strtoupper(trim((string)($company['pan']??(strlen((string)($company['gstin']??''))===15?substr((string)$company['gstin'],2,10):''))));
                if($chargeable>0&&!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$companyPan))$tdsError='194Q TDS लागू करने से पहले Company Settings में वैध PAN दर्ज करें।'; else $tds=round($chargeable*0.001,2);
            }
        }
        $totals['tds194qBase']=$base; $totals['tds194qAmount']=$tds; $totals['tds194qError']=$tdsError; $totals['amountAfterTds']=round(max(0.0,(float)$totals['total']-$tds),2);
        $paid=0.0; $id=(string)($input['id']??'');
        if($id!=='')$paid=(bcReceiptTotals($pdo,$financialYear,[$id])[$id]['paid'] ?? 0.0);
        $creditImpact=bcDeltaInvoiceCredit($pdo,$financialYear,['id'=>$id,'no'=>(string)($input['no']??'')]);
        $totals['paid']=round($paid,2);
        $totals['creditImpact']=round($creditImpact,2);
        $totals['amountDue']=round(max(0.0,(float)$totals['total']-$tds-$paid-$creditImpact),2);
        $totals['msmeInterest']=BillCraftServerCalc::calculateInvoiceMsmeInterest($settings,$input,(float)$totals['amountDue'],(string)($input['due']??''));
        $totals['dueDateEffective']=(string)($totals['msmeInterest']['dueDate']??($input['due']??''));
        InvoiceMath::verifyBalance($totals,$paid,$creditImpact);
        respond(200,['ok'=>true,'totals'=>$totals,'invoiceMathVerified'=>true]);
    }

    if ($action === 'next_invoice_number') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database first.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $invType = trim((string)($request['invType'] ?? 'Tax Invoice'));
        $prefix = trim((string)($request['prefix'] ?? ''));
        $nextNumber = bcNextInvoiceNumberForSeries($pdo, $financialYear, $invType, $prefix);
        respond(200, ['ok' => true, 'financialYear' => $financialYear, 'invType' => $invType, 'number' => $nextNumber]);
    }

    if ($action === 'check_invoice_save_status') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database first.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $draftId = trim((string)($request['draftId'] ?? ''));
        $invoiceId = trim((string)($request['invoiceId'] ?? ''));
        if ($draftId === '' && $invoiceId === '') {
            respond(200, ['ok' => true, 'saved' => false]);
        }
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        bcEnsureInvoiceDraftsTable($pdo);
        $savedId = '';
        if ($draftId !== '') {
            $stmt = $pdo->prepare('SELECT invoice_id FROM billcraft_invoice_drafts WHERE financial_year = ? AND draft_id = ? LIMIT 1');
            $stmt->execute([$financialYear, $draftId]);
            $foundId = $stmt->fetchColumn();
            if (is_string($foundId) && $foundId !== '') $savedId = $foundId;
        }
        if ($savedId === '' && $invoiceId !== '') {
            $savedId = $invoiceId;
        }
        if ($savedId !== '') {
            $record = loadRecordById($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, $savedId);
            if (is_array($record)) {
                $record = bcEnrichInvoiceRecord($pdo, $financialYear, $record);
                respond(200, ['ok' => true, 'saved' => true, 'invoice' => $record]);
            }
        }
        respond(200, ['ok' => true, 'saved' => false]);
    }


    if ($action === 'get_compliance_summary' || $action === 'get_gstr1_export') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $section = $action === 'get_gstr1_export' ? 'full' : ($request['section'] ?? 'full');
        if (!in_array($section, ['full','hub','hsn','eway'], true)) respond(400, ['ok'=>false,'error'=>'Invalid compliance section.']);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['section','ewayPage','ewayLimit','start','end']);
        $ewayPage = max(1, (int)($request['ewayPage'] ?? 1));
        $ewayLimit = min(100, max(10, (int)($request['ewayLimit'] ?? 25)));
        $gstr1Start = isset($request['start']) && is_string($request['start']) ? $request['start'] : null;
        $gstr1End   = isset($request['end'])   && is_string($request['end'])   ? $request['end']   : null;
        $data = BillCraftServerCalc::calculateComplianceSummary($pdo, $financialYear, $ewayPage, $ewayLimit, $section, $gstr1Start, $gstr1End);
        if ($section === 'hsn' || $section === 'eway') {
            respond(200, bcTabSave($pdo, $ticket, ['ok'=>true, 'compliance'=>$data]));
        }
        $lockedThrough = bcAccountingPeriodLockedThrough($pdo, $financialYear);
        if ($action === 'get_gstr1_export') {
            $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
            $company = is_array($settings['company'] ?? null) ? $settings['company'] : [];
            $companyGstin = strtoupper(trim((string)($company['gstin'] ?? '')));
            $gstnB2b = [];
            foreach ($data['b2b'] as $invRow) {
                $ctin = $invRow['gstin'];
                if (!isset($gstnB2b[$ctin])) $gstnB2b[$ctin] = ['ctin' => $ctin, 'inv' => []];
                $gstnB2b[$ctin]['inv'][] = [
                    'inum' => (string)$invRow['no'],
                    'idt' => date('d-m-Y', strtotime((string)$invRow['date'] ?: 'now')),
                    'val' => round((float)$invRow['total'], 2),
                    'pos' => str_pad(preg_replace('/\D/', '', (string)$invRow['place']), 2, '0', STR_PAD_LEFT),
                    'rchrg' => (($invRow['rcm'] ?? 'N') === 'Y') ? 'Y' : 'N',
                    'inv_typ' => 'R',
                    'txval' => round((float)$invRow['taxable'], 2),
                    'camt' => round((float)$invRow['cgst'], 2),
                    'samt' => round((float)$invRow['sgst'], 2),
                    'iamt' => round((float)$invRow['igst'], 2),
                ];
            }
            $gstnJson = [
                'gstin' => $companyGstin,
                'fp' => $financialYear,
                'gt' => round((float)($data['totalTurnover'] ?? 0), 2),
                'b2b' => array_values($gstnB2b),
                'b2cl' => $data['b2cl'],
                'b2cs' => $data['b2cs'],
                'cdnr' => $data['cdnr'],
                'cdnur' => $data['cdnur'],
                'hsn' => ['data' => $data['hsnSummary']],
            ];
            respond(200, ['ok'=>true, 'periodLockedThrough'=>$lockedThrough, 'gstr1'=>[
                'financialYear'=>$financialYear,
                'periodStart'=>$gstr1Start ?: '',
                'periodEnd'=>$gstr1End ?: '',
                'companyName'=>trim((string)($company['name'] ?? '')),
                'companyGstin'=>$companyGstin,
                'companyPan'=>strtoupper(trim((string)($company['pan'] ?? ''))),
                'generatedAt'=>date('Y-m-d'),
                'totalTurnover'=>round((float)($data['totalTurnover'] ?? 0), 2),
                'exemptSupplyTotal'=>round((float)($data['exemptSupplyTotal'] ?? 0), 2),
                'billOfSupplyCount'=>(int)($data['billOfSupplyCount'] ?? 0),
                'b2b'=>$data['b2b'], 'b2cl'=>$data['b2cl'], 'b2cs'=>$data['b2cs'],
                'cdnr'=>$data['cdnr'], 'cdnur'=>$data['cdnur'], 'creditNotes'=>$data['creditNotes'],
                'netOutputGst'=>round((float)($data['netOutputGst'] ?? 0), 2), 'hsnSummary'=>$data['hsnSummary'],
                'gstnJson'=>$gstnJson, 'b2clThresholdApplied'=>$data['b2clThresholdApplied'] ?? null,
                'b2bMissingHsnCount'=>(int)($data['b2bMissingHsnCount'] ?? 0),
                'stateWarnings'=>array_values($data['stateWarnings'] ?? []),
            ]]);
        }
        unset($data['b2b'], $data['b2cl']);
        $data['periodLockedThrough'] = $lockedThrough;
        respond(200, bcTabSave($pdo, $ticket, ['ok'=>true, 'compliance'=>$data]));
    }

    if ($action === 'get_gstr3b_summary') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['start','end']);
        $start = isset($request['start']) && is_string($request['start']) ? $request['start'] : null;
        $end   = isset($request['end'])   && is_string($request['end'])   ? $request['end']   : null;
        $gst = BillCraftServerCalc::calculateGstSummary($pdo, $financialYear, $start, $end);
        // Filter compliance summary by the exact selected period so Table 3.2 never mixes months.
        $compliance = BillCraftServerCalc::calculateComplianceSummary($pdo, $financialYear, 1, 25, 'full', $start, $end);
        $settingsRow = loadRecordTableFields($pdo, BILLCRAFT_TABLES['settings'], $financialYear, ['company'])[0] ?? [];
        $company = is_array($settingsRow['company'] ?? null) ? $settingsRow['company'] : [];
        $heads = is_array($gst['headWisePayable'] ?? null) ? $gst['headWisePayable'] : [];
        $itcByHead = is_array($heads['inputCreditByHead'] ?? null) ? $heads['inputCreditByHead'] : [];
        $itcUsed = is_array($heads['creditUsedByHead'] ?? null) ? $heads['creditUsedByHead'] : [];
        $paidByHead = is_array($heads['paidByHead'] ?? null) ? $heads['paidByHead'] : [];
        $remByHead = is_array($heads['remainingByHead'] ?? null) ? $heads['remainingByHead'] : [];
        $damageRev = is_array($gst['damageItcReversalByHead'] ?? null) ? $gst['damageItcReversalByHead'] : [];
        // GSTR-3B Table 3.2 covers ALL inter-state supplies to unregistered persons (B2CL + inter-state B2CS netted for small notes + inter-state CDNUR).
        $t32Taxable = 0.0; $t32Igst = 0.0; $t32Count = 0; $t32ByPlace = [];
        $addT32 = static function (string $place, float $tx, float $ig, int $cnt) use (&$t32Taxable, &$t32Igst, &$t32Count, &$t32ByPlace): void {
            $posKey = $place !== '' ? $place : 'Unspecified';
            if (!isset($t32ByPlace[$posKey])) $t32ByPlace[$posKey] = ['place'=>$posKey,'count'=>0,'taxable'=>0.0,'igst'=>0.0];
            $t32ByPlace[$posKey]['count'] += $cnt;
            $t32ByPlace[$posKey]['taxable'] += $tx;
            $t32ByPlace[$posKey]['igst'] += $ig;
            $t32Count += $cnt;
            $t32Taxable += $tx;
            $t32Igst += $ig;
        };
        foreach (($compliance['b2cl'] ?? []) as $row) {
            $addT32((string)($row['place'] ?? ''), (float)($row['taxable'] ?? 0), (float)($row['igst'] ?? 0), 1);
        }
        foreach (($compliance['b2cs'] ?? []) as $row) {
            if (($row['supplyType'] ?? '') === 'Inter-state') {
                $addT32((string)($row['place'] ?? ''), (float)($row['taxable'] ?? 0), (float)($row['igst'] ?? 0), (int)($row['count'] ?? 0));
            }
        }
        foreach (($compliance['cdnur'] ?? []) as $row) {
            if (($row['isInter'] ?? true) === true) {
                $addT32((string)($row['place'] ?? ''), (float)($row['taxable'] ?? 0), (float)($row['igst'] ?? 0), 0);
            }
        }
        ksort($t32ByPlace);
        foreach ($t32ByPlace as &$t32StateRow) {
            $t32StateRow['taxable'] = round($t32StateRow['taxable'], 2);
            $t32StateRow['igst'] = round($t32StateRow['igst'], 2);
        }
        unset($t32StateRow);
        $outCgst = round((float)($gst['netCgst'] ?? 0), 2);
        $outSgst = round((float)($gst['netSgst'] ?? 0), 2);
        $outIgst = round((float)($gst['netIgst'] ?? 0), 2);
        $itcCgst = round((float)($itcByHead['cgst'] ?? 0), 2);
        $itcSgst = round((float)($itcByHead['sgst'] ?? 0), 2);
        $itcIgst = round((float)($itcByHead['igst'] ?? 0), 2);
        $revCgst = round((float)($damageRev['cgst'] ?? 0), 2);
        $revSgst = round((float)($damageRev['sgst'] ?? 0), 2);
        $revIgst = round((float)($damageRev['igst'] ?? 0), 2);
        $netItcCgst = round(max(0.0, $itcCgst - $revCgst), 2);
        $netItcSgst = round(max(0.0, $itcSgst - $revSgst), 2);
        $netItcIgst = round(max(0.0, $itcIgst - $revIgst), 2);
        $complianceReversal = round((float)($gst['complianceItcReversal'] ?? 0), 2);
        $unallocReversal = round((float)($heads['unallocatedReversalPayable'] ?? 0), 2);
        $gstr3b = [
            'financialYear' => $financialYear,
            'periodStart' => $start ?: '',
            'periodEnd' => $end ?: '',
            'companyName' => trim((string)($company['name'] ?? '')),
            'companyGstin' => strtoupper(trim((string)($company['gstin'] ?? ''))),
            'companyPan' => strtoupper(trim((string)($company['pan'] ?? ''))),
            'generatedAt' => date('Y-m-d'),
            'periodLockedThrough' => bcAccountingPeriodLockedThrough($pdo, $financialYear),
            'table3_1' => [
                'outwardTaxable' => [
                    // Use period-filtered netTaxable (excludes Bill of Supply) so monthly/quarterly exports match CGST/SGST/IGST.
                    'taxable' => round((float)($gst['netTaxable'] ?? 0), 2),
                    'cgst' => $outCgst,
                    'sgst' => $outSgst,
                    'igst' => $outIgst,
                    'cess' => round((float)($gst['gstCessPayable'] ?? 0), 2),
                    'totalGst' => round($outCgst + $outSgst + $outIgst, 2),
                ],
                'exemptNilRated' => [
                    'count' => (int)($gst['billOfSupplyCount'] ?? 0),
                    'taxable' => round((float)($gst['exemptSupplyTotal'] ?? 0), 2),
                ],
                'inwardRcm' => [
                    'count' => (int)($gst['rcmInvoiceCount'] ?? 0),
                    'taxable' => round((float)($gst['rcmInvoiceTaxable'] ?? 0), 2),
                    'tax' => round((float)($gst['rcmPayable'] ?? 0), 2),
                ],
            ],
            'table3_2' => [
                'interStateUnregisteredB2CL' => [
                    'taxable' => round($t32Taxable, 2),
                    'igst' => round($t32Igst, 2),
                    'count' => $t32Count,
                    'isFullFy' => false,
                    'byPlace' => array_values($t32ByPlace),
                ],
            ],
            'table4' => [
                'eligibleItc' => [
                    'cgst' => $itcCgst,
                    'sgst' => $itcSgst,
                    'igst' => $itcIgst,
                    'unallocated' => round((float)($heads['unallocatedInputCredit'] ?? 0), 2),
                    'total' => round((float)($gst['totalInputGst'] ?? 0), 2),
                ],
                'itcReversed' => [
                    'damagedStock17_5_h' => round((float)($gst['damageItcReversalTotal'] ?? 0), 2),
                    'complianceReversal' => $complianceReversal,
                    'unallocatedReversal' => $unallocReversal,
                    'cgst' => $revCgst,
                    'sgst' => $revSgst,
                    'igst' => $revIgst,
                ],
                'netItcAvailable' => [
                    'cgst' => $netItcCgst,
                    'sgst' => $netItcSgst,
                    'igst' => $netItcIgst,
                    'total' => round($netItcCgst + $netItcSgst + $netItcIgst, 2),
                ],
            ],
            'table6_1' => [
                'grossLiability' => [
                    'cgst' => $outCgst,
                    'sgst' => $outSgst,
                    'igst' => $outIgst,
                    'total' => round($outCgst + $outSgst + $outIgst, 2),
                ],
                'itcSetOff' => $itcUsed,
                'cashPaid' => $paidByHead,
                'unallocatedCashPaid' => round((float)($heads['unallocatedCashPayments'] ?? 0), 2),
                'openingGstPayable' => round((float)($gst['openingGstPayable'] ?? 0), 2),
                'balancePayable' => $remByHead,
                'netPayableTotal' => round((float)($gst['netPayable'] ?? 0), 2),
                'excessCredit' => round((float)($gst['excessCredit'] ?? 0), 2),
                'limitations' => (string)($heads['limitations'] ?? ''),
            ],
            'slabBreakdown' => array_values($gst['slabRows'] ?? []),
            'healthAlerts' => [
                'missingEwayCount' => (int)($compliance['missingEwayCount'] ?? 0),
                'b2bMissingHsnCount' => (int)($compliance['b2bMissingHsnCount'] ?? 0),
                'sec269stCount' => (int)($compliance['sec269stCount'] ?? 0),
                'sec40a3Count' => (int)($compliance['sec40a3Count'] ?? 0),
                'sec40a3DisallowedTotal' => round((float)($compliance['sec40a3DisallowedTotal'] ?? 0), 2),
                'stateWarnings' => array_values($compliance['stateWarnings'] ?? []),
            ],
        ];
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'gstr3b' => $gstr3b]));
    }

    if ($action === 'get_gst_summary') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo  = databaseConnection($database, $config);
        $section = $request['section'] ?? 'full';
        if (!in_array($section, ['full','gst','notes','compliance'], true)) respond(400,['ok'=>false,'error'=>'Invalid GST section.']);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['start','end','section']);
        $start = isset($request['start']) && is_string($request['start']) ? $request['start'] : null;
        $end = isset($request['end']) && is_string($request['end']) ? $request['end'] : null;
        if ($section === 'notes') {
            $notes = BillCraftServerCalc::gstNotesOnly($pdo,$financialYear,$start,$end);
            respond(200, bcTabSave($pdo,$ticket,['ok'=>true,'gst'=>['noteTotals'=>$notes]]));
        }
        $gst = BillCraftServerCalc::calculateGstSummary($pdo, $financialYear, $start, $end);
        if ($section === 'gst') {
            respond(200, bcTabSave($pdo,$ticket,['ok'=>true,'gst'=>$gst]));
        }
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
        $compliance = is_array($settings['advancedTaxCompliance'] ?? null) ? $settings['advancedTaxCompliance'] : [];
        $entries = is_array($compliance['entries'] ?? null) ? $compliance['entries'] : [];
        $complianceTotals = [
            'rcm'=>0.0, 'itc37'=>0.0, 'itc4243'=>0.0, 'gstInterestLateTotal'=>0.0,
            'tdsInterestLateTotal'=>0.0, 'msme'=>0.0
        ];
        $complianceMap = [
            'RCM payable'=>'rcm',
            'Rule 37 ITC reversal'=>'itc37',
            'Rule 42/43 ITC reversal'=>'itc4243',
            'Rule 42 ITC reversal'=>'itc4243',
            'Rule 43 ITC reversal'=>'itc4243',
            'GST late fee'=>'gstInterestLateTotal',
            'GST Section 50 interest'=>'gstInterestLateTotal',
            'TDS Section 201(1A) interest'=>'tdsInterestLateTotal',
            'TDS Section 234E late fee'=>'tdsInterestLateTotal',
            'TDS late statement fee'=>'tdsInterestLateTotal',
            'Section 43B(h) MSME add-back'=>'msme',
            'Section 37(2)(g) MSME add-back'=>'msme'
        ];
        foreach ($entries as $entry) {
            if (!is_array($entry)) continue;
            $key = $complianceMap[(string)($entry['type'] ?? '')] ?? null;
            $amount = $entry['amount'] ?? null;
            if ($key === null || !is_numeric($amount) || !is_finite((float)$amount)) continue;
            $complianceTotals[$key] += (float)$amount;
        }
        foreach ($complianceTotals as $key=>$amount) $complianceTotals[$key] = round($amount, 2);
        $complianceSummary = $complianceTotals;
        $complianceSummary['hasEntries'] = count($entries) > 0;
        $gstr2bCounts = $compliance['gstr2bStatusCounts'] ?? null;
        $complianceSummary['gstr2bReviewCount'] = null;
        if (!empty($compliance['gstr2bImportedAt']) && is_array($gstr2bCounts)) {
            $complianceSummary['gstr2bReviewCount'] =
                (int)($gstr2bCounts['Mismatch'] ?? 0)
                + (int)($gstr2bCounts['Only in 2B'] ?? 0)
                + (int)($gstr2bCounts['Only in Books'] ?? 0);
        }
        $rule37 = bcComplianceRule37Review($pdo, $financialYear, date('Y-m-d'), false);
        $complianceSummary['rule37CandidateCount'] = $rule37['count'];
        $complianceSummary['rule37CandidateAmount'] = $rule37['candidateAmount'];
        $gst['advancedComplianceSummary'] = $complianceSummary;
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'gst' => $gst, 'cardTotals'=>bcMasterCardTotals($pdo,$financialYear,'gst',['output_gst','input_itc','gst_paid','gst_reversal','rcm_payable'])]));
    }

    if (in_array($action, ['get_bank_passbook', 'export_bank_passbook'], true)) {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo      = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['account','dateFrom','dateTo','category','page','limit']);
        $account  = is_string($request['account'] ?? null) ? strtolower($request['account']) : 'all';
        $dateFrom = is_string($request['dateFrom'] ?? null) ? $request['dateFrom'] : null;
        $dateTo   = is_string($request['dateTo']   ?? null) ? $request['dateTo']   : null;
        $category = is_string($request['category'] ?? null) ? $request['category'] : 'all';
        $validCategories = ['all','invoice','suppliers','purchases','income','payroll','assets','loans','expenses','loss','tax','compliance','manual'];
        if (!in_array($account, ['all','cash','bank'], true)) throw new InvalidArgumentException('Bank account filter is invalid.');
        if (!in_array($category, $validCategories, true)) throw new InvalidArgumentException('Bank passbook category filter is invalid.');
        foreach (['dateFrom'=>$dateFrom, 'dateTo'=>$dateTo] as $label=>$value) {
            if ($value !== null && $value !== '' &&
                (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) || !checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4)))) {
                throw new InvalidArgumentException('Bank passbook date filter is invalid.');
            }
        }
        $dateFrom = $dateFrom !== '' ? $dateFrom : null;
        $dateTo = $dateTo !== '' ? $dateTo : null;
        if ($dateFrom && $dateTo && $dateFrom > $dateTo) throw new InvalidArgumentException('Bank passbook start date must be on or before its end date.');
        $page = max(1, (int)($request['page'] ?? 1));
        $limit = max(1, min(100000, (int)($request['limit'] ?? 25)));
        $passbook = BillCraftServerCalc::calculateBankPassbook($pdo, $financialYear, $account, $dateFrom, $dateTo, $category, $page, $limit);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'passbook' => $passbook]));
    }

    if ($action === 'get_supplier_ledger') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo  = databaseConnection($database, $config);
        $section = $request['section'] ?? 'full';
        if (!in_array($section, ['full','directory','msme'], true)) respond(400, ['ok'=>false,'error'=>'Invalid supplier section.']);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['section']);
        $data = BillCraftServerCalc::calculateSupplierLedger($pdo, $financialYear, $section);
        if ($section === 'msme') respond(200, bcTabSave($pdo,$ticket,['ok'=>true,'suppliers'=>$data]));
        unset($data['purchaseSettlements'], $data['supplierCreditByRecord']);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'suppliers' => $data, 'cardTotals'=>bcMasterCardTotals($pdo,$financialYear,'supplier',['supplier_total','supplier_paid','supplier_repayment','opening_supplier_payable'])]));
    }

    if ($action === 'get_tds_summary') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo  = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, []);
        $data = BillCraftServerCalc::calculateTdsSummary($pdo, $financialYear);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'tds' => $data, 'cardTotals'=>bcMasterCardTotals($pdo,$financialYear,'tds',['tds_income_credit','tds_payable','tds_receivable','income_tax_paid'])]));
    }

    if ($action === 'get_payroll_summary') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo  = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, []);
        $data = BillCraftServerCalc::calculatePayrollSummary($pdo, $financialYear);
        $cards = ['pf_payable'=>$data['pfPayable'], 'employee_count'=>$data['employeeCount'],
            'payroll_gross'=>$data['totalGrossPay'], 'payroll_net'=>$data['totalNetPay']];
        respond(200, bcTabSave($pdo, $ticket, ['ok'=>true, 'payroll'=>$data, 'cardTotals'=>$cards]));
    }

    if ($action === 'get_loan_summary') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo  = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['activePage','activeLimit']);
        $data = BillCraftServerCalc::calculateLoanSummary($pdo, $financialYear);
        if (isset($request['activePage'])) {
            $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $activeLoans = BillCraftServerCalc::activeBorrowings($pdo, $financialYear, $today);
            $principal = round(array_sum(array_column($activeLoans, 'balance')), 2);
            $interest = round(array_sum(array_column($activeLoans, 'interestDueEstimate')), 2);
            $data['activeTotals'] = [
                'principal'=>$principal, 'interest'=>$interest, 'total'=>bcLoanOutstanding($principal,$interest),
                'missingTerms'=>count(array_filter($activeLoans, static fn($loan) => $loan['interestDueEstimate'] === null)),
                'bookedInterest'=>round((float)(bcDeltaCategoryGroup($pdo, $financialYear, null, $today)['Bank Loan Interest'] ?? 0), 2),
            ];
            $data['activePage'] = bcPaginateReportRows(
                $activeLoans,
                max(1, (int)$request['activePage']), max(1, min(100, (int)($request['activeLimit'] ?? 25)))
            );
        }
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'loans' => $data, 'cardTotals'=>bcMasterCardTotals($pdo,$financialYear,'loan',['loan_movement','opening_loan_payable'])]));
    }

    if ($action === 'get_expense_summary') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo   = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['start','end','section']);
        $start = is_string($request['start'] ?? null) ? $request['start'] : null;
        $end   = is_string($request['end']   ?? null) ? $request['end']   : null;
        $lossOnly = ($request['section'] ?? '') === 'loss';
        $data = BillCraftServerCalc::calculateExpenseSummary($pdo, $financialYear, $start, $end, $lossOnly);
        if ($lossOnly) respond(200, bcTabSave($pdo,$ticket,['ok'=>true,'expenses'=>$data]));
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'expenses' => $data, 'cardTotals'=>bcMasterCardTotals($pdo,$financialYear,'expense',['operating_expense','expense_category','losses','other_income'])]));
    }

    if ($action === 'get_asset_register') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo  = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, []);
        $data = BillCraftServerCalc::calculateAssetRegister($pdo, $financialYear);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'assets' => $data]));
    }

    if ($action === 'get_party_ledger') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo       = databaseConnection($database, $config);
        $partyId   = is_string($request['partyId']   ?? null) ? trim($request['partyId'])   : '';
        $partyName = is_string($request['partyName'] ?? null) ? trim($request['partyName']) : '';
        $data      = BillCraftServerCalc::calculatePartyLedger($pdo, $financialYear, $partyId, $partyName);
        respond(200, ['ok' => true, 'ledger' => $data]);
    }

    if ($action === 'get_tally_day_book') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['startDate','endDate','voucherType','page','limit','cursor']);
        $startDate = is_string($request['startDate'] ?? null) && trim($request['startDate']) !== '' ? trim($request['startDate']) : null;
        $endDate = is_string($request['endDate'] ?? null) && trim($request['endDate']) !== '' ? trim($request['endDate']) : null;
        foreach (['startDate' => $startDate, 'endDate' => $endDate] as $label => $value) {
            if ($value !== null && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) || !checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4)))) {
                throw new InvalidArgumentException('Day Book date filter is invalid: ' . $label . '.');
            }
        }
        if ($startDate !== null && $endDate !== null && $startDate > $endDate) throw new InvalidArgumentException('Day Book start date must be on or before its end date.');
        $voucherType = is_string($request['voucherType'] ?? null) && trim($request['voucherType']) !== '' ? trim($request['voucherType']) : 'all';
        $dayPage=max(1,(int)($request['page']??1));$dayLimit=max(1,min(100000,(int)($request['limit']??25)));
        $data = BillCraftServerCalc::calculateDayBook($pdo, $financialYear, $startDate, $endDate, $voucherType, $dayPage, $dayLimit, is_array($request['cursor'] ?? null) ? $request['cursor'] : null);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'dayBook' => $data]));
    }

    if ($action === 'get_tally_trial_balance') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $asOfDate = is_string($request['asOfDate'] ?? null) ? trim($request['asOfDate']) : null;
        if ($asOfDate !== null && $asOfDate !== '' && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $asOfDate) || !checkdate((int)substr($asOfDate, 5, 2), (int)substr($asOfDate, 8, 2), (int)substr($asOfDate, 0, 4)))) {
            throw new InvalidArgumentException('Trial Balance as-of date is invalid.');
        }
        if (($request['invoiceCheckOnly'] ?? false) === true) {
            if (!$asOfDate) throw new InvalidArgumentException('Select a statement date.');
            respond(200, ['ok'=>true, 'invoiceCheck'=>StatementChecks::invoices($pdo, $financialYear, $asOfDate)]);
        }
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['asOfDate']);
        $data = BillCraftServerCalc::calculateTrialBalance($pdo, $financialYear, $asOfDate);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'trialBalance' => $data]));
    }

    if ($action === 'get_tally_balance_sheet') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $asOfDate = is_string($request['asOfDate'] ?? null) ? trim($request['asOfDate']) : null;
        if ($asOfDate !== null && $asOfDate !== '' && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $asOfDate) || !checkdate((int)substr($asOfDate, 5, 2), (int)substr($asOfDate, 8, 2), (int)substr($asOfDate, 0, 4)))) {
            throw new InvalidArgumentException('Balance Sheet as-of date is invalid.');
        }
        if (($request['invoiceCheckOnly'] ?? false) === true) {
            if (!$asOfDate) throw new InvalidArgumentException('Select a statement date.');
            respond(200, ['ok'=>true, 'invoiceCheck'=>StatementChecks::invoices($pdo, $financialYear, $asOfDate)]);
        }
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['asOfDate']);
        $data = BillCraftServerCalc::calculateTallyBalanceSheet($pdo, $financialYear, $asOfDate);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'balanceSheet' => $data]));
    }

    if ($action === 'get_tally_aging_analysis') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['asOfDate','page','limit']);
        $asOfDate = is_string($request['asOfDate'] ?? null) ? trim($request['asOfDate']) : null;
        $page = max(1, (int)($request['page'] ?? 1));
        $limit = max(1, min(100, (int)($request['limit'] ?? 25)));
        $data = BillCraftServerCalc::calculateAgingAnalysis($pdo, $financialYear, $asOfDate, $page, $limit);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'aging' => $data]));
    }

    if ($action === 'get_tally_ratio_analysis') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $ticket = bcOpenTab($pdo, $financialYear, $action, $request, ['asOfDate']);
        $asOfDate = is_string($request['asOfDate'] ?? null) ? trim($request['asOfDate']) : null;
        $data = BillCraftServerCalc::calculateRatioAnalysis($pdo, $financialYear, $asOfDate);
        respond(200, bcTabSave($pdo, $ticket, ['ok' => true, 'ratios' => $data]));
    }

    if ($action === 'export_tally_xml') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $companyName = is_string($request['companyName'] ?? null) ? trim($request['companyName']) : 'BillCraft Enterprise';
        $xml = BillCraftServerCalc::generateTallyXml($pdo, $financialYear, $companyName);
        respond(200, ['ok' => true, 'xml' => $xml, 'filename' => 'Tally_Import_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $financialYear) . '.xml']);
    }

    if ($action === 'get_audit_trail') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo = databaseConnection($database, $config);
        $limit = isset($request['limit']) ? max(1, min(500, (int)$request['limit'])) : 100;
        $page = isset($request['page']) ? max(1, (int)$request['page']) : 1;
        $data = BillCraftServerCalc::getAuditTrail($pdo, $financialYear, $page, $limit, is_string($request['afterId'] ?? null) ? $request['afterId'] : null);
        respond(200, ['ok' => true, 'auditTrail' => $data]);
    }

