<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL') && !defined('BILLCRAFT_INTERNAL_RW')) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>');
}

class BillCraftServerCalc {
    public static function calculatePnL(PDO $pdo, string $financialYear, ?string $start = null, ?string $end = null): array {
        bcBusinessStep(__FUNCTION__);
        // Headline P&L figures come from the projection; debtor details are
        // aggregated and bounded to the top 100 in SQL.
        bcDeltaInitialize($pdo,$financialYear);
        $summary=bcDeltaPnL($pdo,$financialYear,$start,$end);
        $summary['debtorInvoices'] = bcCachedFinancialYearReport($pdo, $financialYear, 'pnl-debtor-invoices-v1',
            static fn(): array => self::calculatePnLDebtorInvoices($pdo, $financialYear));
        return $summary;
    }

    private static function calculatePnLDebtorInvoices(PDO $pdo, string $financialYear): array {
        bcBusinessStep(__FUNCTION__);
        $invoiceTable=BILLCRAFT_TABLES['invoices'];$paymentTable=BILLCRAFT_TABLES['payments'];$noteTable=BILLCRAFT_TABLES['creditNotes'];
        $invoiceColumns=bcTableColumns($pdo,$invoiceTable);$paymentColumns=bcTableColumns($pdo,$paymentTable);$noteColumns=bcTableColumns($pdo,$noteTable);
        $col=static function(array $columns,string $alias,array $names,string $fallback='NULL'):string{foreach($names as $name){$column=fieldColumnName($name);if(isset($columns[$column]))return $alias.'.'.quoteColumn($column);}return $fallback;};
        $numeric=static function(string $expression):string{return "CAST(COALESCE(NULLIF(".$expression.",''),'0') AS DECIMAL(30,6))";};
        $invoiceId=$col($invoiceColumns,'i',['id'],"''");$invoiceNo=$col($invoiceColumns,'i',['no'],"''");
        $totalExpr=$numeric('COALESCE('.$col($invoiceColumns,'i',['total']).','.$col($invoiceColumns,'i',['grandTotal'],'0').')');
        $tdsExpr=$numeric($col($invoiceColumns,'i',['tds194qAmount'],'0'));
        $paidJoin='';$paidExpr='0';$paymentInv=$col($paymentColumns,'p',['inv']);$paymentAmount=$col($paymentColumns,'p',['amount']);
        if($paymentInv!=='NULL'&&$paymentAmount!=='NULL'){$paidJoin=' LEFT JOIN (SELECT '.$paymentInv.' AS invoice_id, SUM('.$numeric($paymentAmount).') AS paid FROM `'.$paymentTable.'` p WHERE p.financial_year=? GROUP BY '.$paymentInv.') pay ON pay.invoice_id='.$invoiceId;$paidExpr='COALESCE(pay.paid,0)';}
        $noteJoin='';$noteExpr='0';$noteId=$col($noteColumns,'n',['origInvId']);$noteNo=$col($noteColumns,'n',['origInv']);$noteTotal=$col($noteColumns,'n',['total']);$noteType=$col($noteColumns,'n',['type'],"''");
        if($noteTotal!=='NULL'&&($noteId!=='NULL'||$noteNo!=='NULL')){
            $signed='(CASE WHEN '.$noteType."='Credit Note' THEN 1 ELSE -1 END * ".$numeric($noteTotal).')';
            if($noteId!=='NULL')$noteJoin=' LEFT JOIN (SELECT '.$noteId.' AS invoice_id, SUM('.$signed.') AS credit FROM `'.$noteTable.'` n WHERE n.financial_year=? AND COALESCE('.$noteId.",'')<>'' GROUP BY ".$noteId.') cnid ON cnid.invoice_id='.$invoiceId;
            if($noteNo!=='NULL')$noteJoin.=' LEFT JOIN (SELECT '.$noteNo.' AS invoice_no, SUM('.$signed.') AS credit FROM `'.$noteTable.'` n WHERE n.financial_year=?'.($noteId!=='NULL'?' AND COALESCE('.$noteId.",'')=''":'').' GROUP BY '.$noteNo.') cnno ON cnno.invoice_no='.$invoiceNo;
            $noteExpr='('.($noteId!=='NULL'?'COALESCE(cnid.credit,0)':'0').'+'.($noteNo!=='NULL'?'COALESCE(cnno.credit,0)':'0').')';
        }
        $balanceExpr='GREATEST(0,'.$totalExpr.'-'.$paidExpr.'-'.$tdsExpr.'-'.$noteExpr.')';
        $select=[$invoiceNo.' AS no',$col($invoiceColumns,'i',['customer'],"''").' AS customer',$col($invoiceColumns,'i',['phone'],"''").' AS phone',$col($invoiceColumns,'i',['date'],"''").' AS date',$totalExpr.' AS total','('.$paidExpr.'+'.$tdsExpr.') AS paid','ROUND('.$balanceExpr.',2) AS bal'];
        $sql='SELECT '.implode(',',$select).' FROM `'.$invoiceTable.'` i'.$paidJoin.$noteJoin.' WHERE i.financial_year=? AND '.$balanceExpr.'>0.01 ORDER BY bal DESC, i.record_id ASC LIMIT 100';
        $params=[];if($paidJoin!=='')$params[]=$financialYear;if($noteJoin!==''){if($noteId!=='NULL')$params[]=$financialYear;if($noteNo!=='NULL')$params[]=$financialYear;}$params[]=$financialYear;
        $query=$pdo->prepare($sql);$query->execute($params);$debtorInvoices=[];
        foreach($query->fetchAll(PDO::FETCH_ASSOC) as $invoice)$debtorInvoices[]=['no'=>trim((string)($invoice['no']??''))!==''?(string)$invoice['no']:"\u{2014}",'customer'=>trim((string)($invoice['customer']??''))!==''?(string)$invoice['customer']:"\u{2014}",'phone'=>$invoice['phone']??'','date'=>$invoice['date']??'','total'=>(float)$invoice['total'],'paid'=>(float)$invoice['paid'],'bal'=>(float)$invoice['bal']];
        return $debtorInvoices;
    }


    private static function fifoStockValue(PDO $pdo, string $financialYear, ?string $asOfDate): float
    {
        bcBusinessStep(__FUNCTION__);
        $total = 0.0;
        $products = [];
        $valueBatch = static function (array $batch) use ($pdo,$financialYear,$asOfDate): float {
            $value = 0.0;
            foreach ($batch as $id => $product) {
                $moves = serverFifoProductMoves($pdo, $financialYear, (string)$id);
                $fifo = buildServerFifoBatches($product,$moves,$financialYear,$asOfDate ?? '');
                foreach ($fifo['batches'] as $lot) {
                    $value += max(0.0,(float)$lot['remaining']) *
                        (max(0.0,(float)$lot['buy']) + (float)($lot['capitalizedGstPerUnit'] ?? 0));
                }
            }
            return $value;
        };
        foreach (loadRecordTableChunks($pdo,BILLCRAFT_TABLES['products'],$financialYear,64,['id','opening','openingDate','buy','sale','gst']) as $product) {
            $id = trim((string)($product['id'] ?? ''));
            if ($id === '') continue;
            $products[$id] = $product;
            if (count($products) >= 64) {
                $total += $valueBatch($products);
                $products = [];
            }
        }
        return round($total + $valueBatch($products),2);
    }

    private static function stockValueForStatements(PDO $pdo, string $financialYear, string $asOfDate): array
    {
        bcBusinessStep(__FUNCTION__);
        bcDeltaInitialize($pdo, $financialYear);
        return bcCachedFinancialYearReport($pdo, $financialYear, 'statement-fifo-v2-' . $asOfDate,
            static fn(): array => ['totalStockValue'=>self::fifoStockValue($pdo,$financialYear,$asOfDate)]);
    }

    public static function calculateStockValuation(PDO $pdo, string $financialYear, ?string $asOfDate = null, bool $requireFifo = false): array {
        bcBusinessStep(__FUNCTION__);
        bcDeltaInitialize($pdo, $financialYear);
        $useMasterCardTotals = !$requireFifo && ($asOfDate === null || $asOfDate >= date('Y-m-d'));
        $productTable = BILLCRAFT_TABLES['products'];
        $moveTable = BILLCRAFT_TABLES['moves'];
        $productColumns = bcTableColumns($pdo, $productTable);
        $moveColumns = bcTableColumns($pdo, $moveTable);

        $productField = static function(string $field) use ($productColumns): ?string {
            $column = fieldColumnName($field);
            return isset($productColumns[$column]) ? 'p.' . quoteColumn($column) : null;
        };
        $numericProductExpr = static function(array $fields, string $default = '0') use ($productField): string {
            $parts = [];
            foreach ($fields as $field) {
                $column = $productField($field);
                if ($column !== null) $parts[] = $column;
            }
            $value = $parts ? 'COALESCE(' . implode(', ', $parts) . ', ' . $default . ')' : $default;
            return 'CAST(' . $value . ' AS DECIMAL(30,6))';
        };

        // Moves are now reduced to one SUM per product inside MySQL. This
        // avoids decoding every stock movement row in PHP for this report.
        $moveIdParts = [];
        foreach (['pid', 'productId', 'product_id', 'productID'] as $field) {
            $column = fieldColumnName($field);
            if (isset($moveColumns[$column])) $moveIdParts[] = "NULLIF(TRIM(" . quoteColumn($column) . "), '')";
        }
        $moveQtyColumn = fieldColumnName('qty');
        $moveDateColumn = fieldColumnName('date');
        $hasMovementAggregate = $moveIdParts && isset($moveColumns[$moveQtyColumn]);
        $movementParams = [];
        if ($hasMovementAggregate) {
            $moveKeyExpr = 'COALESCE(' . implode(', ', $moveIdParts) . ", '')";
            // Keep the SQL aggregate independent of optional date-column schemas.
            // The report's FIFO valuation below applies the as-of cutoff in PHP.
            $movementWhere = ['financial_year = ?', $moveKeyExpr . " <> ''"];
            $movementParams[] = $financialYear;
            $movementJoin = '(SELECT BINARY ' . $moveKeyExpr . ' AS product_key, '
                . 'SUM(CAST(COALESCE(NULLIF(' . quoteColumn($moveQtyColumn) . ", ''), '0') AS DECIMAL(30,6))) AS movement_qty "
                . 'FROM `' . $moveTable . '` WHERE ' . implode(' AND ', $movementWhere)
                . ' GROUP BY BINARY ' . $moveKeyExpr . ') m';
        } else {
            $movementJoin = "(SELECT '' AS product_key, 0 AS movement_qty WHERE 1=0) m";
        }

        $productIdColumn = $productField('id');
        // Product records are keyed by id in the old PHP implementation. Do
        // not silently substitute record_id if an id field is absent/blank.
        $productIdExpr = $productIdColumn !== null ? "COALESCE(NULLIF(TRIM({$productIdColumn}), ''), '')" : "''";
        $openingExpr = $numericProductExpr(['opening']);
        $buyExpr = $numericProductExpr(['purchasePrice', 'costPrice', 'buy']);
        $saleExpr = $numericProductExpr(['price']);
        $minimumExpr = $numericProductExpr(['min'], '5');
        $stockExpr = '(' . $openingExpr . ' + COALESCE(m.movement_qty, 0))';
        $fromSql = ' FROM `' . $productTable . '` p LEFT JOIN ' . $movementJoin
            . ' ON BINARY m.product_key = BINARY ' . $productIdExpr . ' WHERE p.financial_year = ?';
        $aggregateParams = $hasMovementAggregate ? array_merge($movementParams, [$financialYear]) : [$financialYear];
        $totals = [];
        if (!$useMasterCardTotals) {
            $aggregateSql = 'SELECT COUNT(*) AS total_products, '
                . 'COALESCE(SUM(ROUND(' . $stockExpr . ' * ' . $buyExpr . ', 2)),0) AS total_stock_value, '
                . 'COALESCE(SUM(ROUND(' . $stockExpr . ' * ' . $saleExpr . ', 2)),0) AS total_retail_value, '
                . 'COALESCE(SUM(CASE WHEN ' . $stockExpr . ' > 0 THEN FLOOR(' . $stockExpr . ') ELSE 0 END),0) AS total_items, '
                . 'COALESCE(SUM(CASE WHEN ' . $stockExpr . ' <= ' . $minimumExpr . ' THEN 1 ELSE 0 END),0) AS low_stock_count'
                . $fromSql;
            $aggregate = $pdo->prepare($aggregateSql);
            $aggregate->execute($aggregateParams);
            $totals = $aggregate->fetch(PDO::FETCH_ASSOC) ?: [];
        }

        $nameColumn = $productField('name');
        $nameExpr = $nameColumn !== null ? 'COALESCE(' . $nameColumn . ", '')" : "''";
        $lowSql = 'SELECT ' . $productIdExpr . ' AS product_id, ' . $nameExpr . ' AS product_name, '
            . $stockExpr . ' AS current_stock, ' . $minimumExpr . ' AS minimum_stock'
            . $fromSql . ' AND ' . $stockExpr . ' <= ' . $minimumExpr . ' ORDER BY p.record_id ASC';
        $low = $pdo->prepare($lowSql);
        $low->execute($aggregateParams);
        $lowStockProducts = [];
        foreach ($low->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lowStockProducts[] = [
                'id' => (string)($row['product_id'] ?? ''),
                'name' => (string)($row['product_name'] ?? ''),
                'stock' => (float)($row['current_stock'] ?? 0),
                'min' => (float)($row['minimum_stock'] ?? 5),
            ];
        }

        $fifoStockValue = $useMasterCardTotals ? 0.0 : self::fifoStockValue($pdo,$financialYear,$asOfDate);

        return [
            'totalStockValue' => round($useMasterCardTotals ? bcMasterTotalGet($pdo, $financialYear, 'inventory_value') : $fifoStockValue, 2),
            'totalRetailValue' => round($useMasterCardTotals ? bcMasterTotalGet($pdo, $financialYear, 'retail_inventory_value') : (float)($totals['total_retail_value'] ?? 0), 2),
            'totalProducts' => (int)round($useMasterCardTotals ? bcMasterTotalGet($pdo, $financialYear, 'product_count') : (float)($totals['total_products'] ?? 0)),
            'totalItems' => (int)round($useMasterCardTotals ? bcMasterTotalGet($pdo, $financialYear, 'inventory_units') : (float)($totals['total_items'] ?? 0)),
            'lowStockCount' => (int)round($useMasterCardTotals ? bcMasterTotalGet($pdo, $financialYear, 'low_stock_count') : (float)($totals['low_stock_count'] ?? 0)),
            'lowStockProducts' => $lowStockProducts,
        ];
    }

    public static function calculateGstSnapshot(PDO $pdo,string $financialYear,?string $start,?string $end): array {
        bcBusinessStep(__FUNCTION__);
        $fyStart=(int)substr($financialYear,3,4); $fyDate=sprintf('%04d-04-01',$fyStart);$fyEnd=sprintf('%04d-03-31',$fyStart+1);
        $rangeStart=max($start?:$fyDate,$fyDate); $rangeEnd=min($end?:$fyEnd,$fyEnd);
        // The period snapshot needs FY-to-date rows for ITC carry-forward, but
        // never needs records after the selected period end. Read only fields
        // used by this calculation and let MySQL perform the date filtering.
        $invoices=new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,
            ['date','openingBalance','invType','rcm','gst','items'],$fyDate,$rangeEnd);
        $moves=new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['moves'],$financialYear,
            ['id','type','date','itcPaid','rcm','rcmPaid','pid','productId','cost','qty','buy','gst','inputGst','inputGstReversal','damageItcReversal'],$fyDate,$rangeEnd);
        $purchases=new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['purchases'],$financialYear,
            ['date','moveId','itcPaid','rcm','rcmPaid','inputGst','gstAmount','cgst','sgst','igst'],$fyDate,$rangeEnd);
        $expenses=new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['expenses'],$financialYear,
            ['date','itcPaid','rcm','rcmPaid','inputGst','amount'],$fyDate,$rangeEnd);
        $assets=loadRecordTableFields($pdo,BILLCRAFT_TABLES['fixedAssets'],$financialYear,
            ['itcPaid','purchaseDate','date','inputGst','acquisitions']);
        $notes=new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,
            ['date','supplierId','supplierName','gstAmt','taxable','gstRate','type'],$fyDate,$rangeEnd);
        $payments=new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['gstPayments'],$financialYear,
            ['date','amount'],$fyDate,$rangeEnd);
        $products=loadRecordTableFields($pdo,BILLCRAFT_TABLES['products'],$financialYear,
            ['id','itcPaid','openingInputGst','opening','buy','gst']);
        $opening=loadRecordTableFields($pdo,BILLCRAFT_TABLES['openingBalances'],$financialYear,['itc'])[0]??[];
        $productMap=[];$openingItc=max(0.0,(float)($opening['itc']??0));
        foreach($products as $product){$id=(string)($product['id']??'');$productMap[$id]=$product;if(($product['itcPaid']??true)!==false)$openingItc+=max(0.0,(float)($product['openingInputGst']??((float)($product['opening']??0)*(float)($product['buy']??0)*(float)($product['gst']??0)/100)));}
        $inRange=static fn($date,$from,$to)=>($date=(string)$date)!==''&&$date>=$from&&$date<=$to&&$date>=$fyDate&&$date<=$fyEnd;
        $outputBetween=static function(string $from,string $to)use($invoices,$notes,$inRange):float{
            $sum=0.0;
            foreach($invoices as $invoice){$date=(string)($invoice['date']??'');if(!$inRange($date,$from,$to)||!empty($invoice['openingBalance'])||($invoice['invType']??'')==='Proforma Invoice'||($invoice['rcm']??'')==='Yes')continue;
                $gst=(float)($invoice['gst']??0);if(!$gst&&is_array($invoice['items']??null))foreach($invoice['items'] as $line)$gst+=(float)($line['tax']??0);$sum+=$gst;
            }
            foreach($notes as $note){if(!empty($note['supplierId'])||!empty($note['supplierName']))continue;if(!$inRange($note['date']??'',$from,$to))continue;$gst=(float)($note['gstAmt']??((float)($note['taxable']??0)*(float)($note['gstRate']??0)/100));$sign=strcasecmp(trim((string)($note['type']??'')),'Debit Note')===0?1.0:-1.0;$sum+=$sign*max(0.0,$gst);}
            return $sum;
        };
        $inputBetween=static function(string $from,string $to)use($moves,$purchases,$expenses,$assets,$productMap,$inRange):float{
            $sum=0.0;
            foreach($moves as $move){if(($move['type']??'')!=='Purchase'||($move['itcPaid']??true)===false||(($move['rcm']??'')==='Yes'&&($move['rcmPaid']??false)!==true)||!$inRange($move['date']??'',$from,$to))continue;$id=(string)($move['pid']??$move['productId']??'');$product=$productMap[$id]??[];$cost=max(0.0,(float)($move['cost']??((float)($move['qty']??0)*(float)($move['buy']??$product['buy']??0))));$sum+=max(0.0,(float)($move['inputGst']??($cost*(float)($move['gst']??$product['gst']??0)/100)));}
            $moveIds=[];foreach($moves as $move)if(($move['id']??'')!=='')$moveIds[(string)$move['id']]=true;
            foreach($purchases as $purchase){if(!empty($purchase['moveId'])&&isset($moveIds[(string)$purchase['moveId']]))continue;if(($purchase['itcPaid']??true)===false||(($purchase['rcm']??'')==='Yes'&&($purchase['rcmPaid']??false)!==true)||!$inRange($purchase['date']??'',$from,$to))continue;$gst=(float)($purchase['inputGst']??$purchase['gstAmount']??((float)($purchase['cgst']??0)+(float)($purchase['sgst']??0)+(float)($purchase['igst']??0)));$sum+=max(0.0,$gst);}
            foreach($expenses as $expense)if(($expense['itcPaid']??false)===true&&(($expense['rcm']??'')!=='Yes'||($expense['rcmPaid']??false)===true)&&$inRange($expense['date']??'',$from,$to))$sum+=max(0.0,(float)($expense['inputGst']??0));
            foreach($assets as $asset){$acquisitions=is_array($asset['acquisitions']??null)&&$asset['acquisitions']?$asset['acquisitions']:[$asset];foreach($acquisitions as $acq)if(($acq['itcPaid']??$asset['itcPaid']??false)===true&&$inRange($acq['purchaseDate']??$asset['purchaseDate']??'',$from,$to))$sum+=max(0.0,(float)($acq['inputGst']??$asset['inputGst']??0));}
            return $sum;
        };
        $reversedBetween=static function(string $from,string $to)use($moves,$productMap,$inRange):float{
            $sum=0.0;
            foreach($moves as $move){
                $type=(string)($move['type']??'');
                if(!in_array($type,['Damaged','Replacement','Supplier Return'],true)||!$inRange($move['date']??'',$from,$to))continue;
                if($type==='Supplier Return'){
                    $sum+=max(0.0,(float)($move['inputGstReversal']??0));
                    continue;
                }
                $damageRev = max(0.0, (float)($move['damageItcReversal'] ?? 0));
                if ($damageRev > 0.005) {
                    $sum += $damageRev;
                } elseif (($move['itcPaid'] ?? true) !== false) {
                    $id=(string)($move['pid']??$move['productId']??'');
                    $product=$productMap[$id]??[];
                    $cost=max(0.0,(float)($move['cost']??((float)($move['qty']??0)*(float)($move['buy']??$product['buy']??0))));
                    $sum+=$cost*max(0.0,(float)($move['gst']??$product['gst']??0))/100;
                }
            }
            return $sum;
        };
        $carry=$openingItc;
        if($rangeStart>$fyDate){$priorEnd=(new DateTimeImmutable($rangeStart))->modify('-1 day')->format('Y-m-d');$carry=max(0.0,$openingItc+$inputBetween($fyDate,$priorEnd)-$reversedBetween($fyDate,$priorEnd)-$outputBetween($fyDate,$priorEnd));}
        $output=max(0.0,$outputBetween($rangeStart,$rangeEnd));
        $input=max(0.0,$carry+$inputBetween($rangeStart,$rangeEnd)-$reversedBetween($rangeStart,$rangeEnd));
        $paid=0.0;foreach($payments as $payment)if($inRange($payment['date']??'',$rangeStart,$rangeEnd))$paid+=(float)($payment['amount']??0);
        return ['outputGst'=>round($output,2),'inputItc'=>round($input,2),'gstPaidInPeriod'=>round($paid,2),'periodAvailableItc'=>round(max(0.0,$input-$output),2),'periodGstPosition'=>round($output-$input-$paid,2)];
    }

    public static function calculateMonthlyTrend(PDO $pdo,string $financialYear): array {
        bcBusinessStep(__FUNCTION__);
        // Monthly trend cards use the same maintained SQL projection as P&L.
        // This avoids loading invoices, stock moves, expenses, payroll, assets,
        // notes and products into PHP on every dashboard refresh.
        bcDeltaInitialize($pdo,$financialYear);
        return bcDeltaMonthlyTrend($pdo,$financialYear);
    }

    public static function loadSuggestions(PDO $pdo, string $collection, string $financialYear, string $search, int $limit, string $supplierType = '', bool $invoiceLookup = false, bool $indexedFirst = false, ?int $offset = null, ?array $after=null): array {
        bcBusinessStep(__FUNCTION__);
        $table = BILLCRAFT_TABLES[$collection] ?? '';
        if ($table === '') throw new InvalidArgumentException('Suggestion collection is invalid.');
        if ($offset !== null && isset(BC_LOOKUP_FIELDS[$collection]) && mb_strlen($search,'UTF-8') <= 255
            && bcSearchIndexIsReady($pdo,$financialYear,$collection)) {
            return bcLookupSuggestions($pdo,$financialYear,$collection,$search,max(1,min(80,$limit)),max(0,$offset),$after);
        }
        $columns = bcTableColumns($pdo, $table);
        $searchFields = match ($collection) {
            'customers' => ['name', 'phone', 'gstin', 'email'],
            'products' => ['name', 'productCode', 'sku', 'barcode', 'barcodes', 'extraBarcodes'],
            'suppliers' => ['name'],
            'expenses' => ['party'],
            default => [],
        };
        $searchColumns = [];
        foreach ($searchFields as $field) {
            $column = fieldColumnName($field);
            if (isset($columns[$column])) $searchColumns[$column] = true;
        }
        if (!$searchColumns) return [];

        // Use the FY/name prefix index first. Keep substring and barcode
        // matching as a fallback and avoid sorting the entire catalogue.
        $limit = max(1, min(80, $limit));
        $invoiceLookup = $invoiceLookup && in_array($collection, ['customers', 'products'], true);
        $matches = [];
        if ($offset === null && $indexedFirst && $search !== '' && in_array($collection, ['products','customers'], true)) {
            // Each branch can use its own FY index. Prioritize exact identifiers.
            $codes = $collection === 'products' ? ['productCode','barcode','sku'] : (preg_match('/^[0-9]{2}/', $search) ? ['gstin'] : []);
            $parts = $args = [];
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            foreach ([0 => $codes, 1 => array_merge(['name'], $codes)] as $priority => $fields) {
                foreach ($fields as $field) {
                    $column = fieldColumnName($field);
                    if (!isset($searchColumns[$column])) continue;
                    $predicate = quoteColumn($column) . ($priority ? " LIKE ? ESCAPE '!'" : " = ?");
                    $parts[] = "(SELECT *, $priority AS bc_match_rank FROM `$table` WHERE financial_year = ? AND $predicate LIMIT $limit)";
                    array_push($args, $financialYear, $priority ? $prefix : $search);
                }
            }
            if ($parts) {
                $stmt = $pdo->prepare(implode(' UNION ALL ', $parts) . ' ORDER BY bc_match_rank, record_id');
                $stmt->execute($args);
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $matches[$row['record_id']] = decodeRecord($pdo, $row);
                    if (count($matches) === $limit) return array_values($matches);
                }
            }
        } elseif ($offset === null && $invoiceLookup && isset($columns[fieldColumnName('name')])) {
            $name = quoteColumn(fieldColumnName('name'));
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $sql = "SELECT * FROM `$table` WHERE financial_year = ? AND $name LIKE ? ESCAPE '!' LIMIT $limit";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$financialYear, $prefix]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) $matches[$row['record_id']] = decodeRecord($pdo, $row);
            if (count($matches) === $limit || $search === '') return array_values($matches);
        }

        $where = ['financial_year = ?'];
        $params = [$financialYear];
        if ($collection === 'suppliers') {
            $expenseColumn = fieldColumnName('expenseVendor');
            if (isset($columns[$expenseColumn])) {
                $where[] = '(' . quoteColumn($expenseColumn) . " IS NULL OR " . quoteColumn($expenseColumn) . " <> '1')";
            }
        }
        if ($search !== '') {
            $escapedSearch = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $where[] = '(' . implode(' OR ', array_map(
                static fn($column) => quoteColumn($column) . " LIKE ? ESCAPE '!'",
                array_keys($searchColumns)
            )) . ')';
            foreach ($searchColumns as $_column) $params[] = ($offset === null ? '%' : '') . $escapedSearch . '%';
        }

        $nameColumn = fieldColumnName($collection === 'expenses' ? 'party' : 'name');
        $orderBy = isset($columns[$nameColumn]) ? quoteColumn($nameColumn) . ' ASC, record_id ASC' : 'record_id ASC';
        $query = $pdo->prepare(
            'SELECT * FROM `' . $table . '` WHERE ' . implode(' AND ', $where) .
            ' ORDER BY ' . $orderBy . ' LIMIT ' . $limit . ' OFFSET ' . max(0, (int)$offset)
        );
        $query->execute($params);
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $matches[$row['record_id']] = decodeRecord($pdo, $row);
            if (count($matches) >= $limit) break;
        }
        return array_values($matches);
    }

    public static function loadPaginatedTable(PDO $pdo, string $table, string $financialYear, int $page, int $limit, string $search = '', string $sort = 'record_id', string $dir = 'DESC', bool $lowStockOnly = false, string $invoiceStatus = '', bool $hideExpenseVendors = false): array {
        bcBusinessStep(__FUNCTION__);
        $page = max(1, $page);
        $limit = max(1, min(1000, $limit));
        $columns = bcTableColumns($pdo, $table);
        $search = trim($search);
        $where = ['financial_year = ?'];
        $params = [$financialYear];
        $quotedTable = quoteColumn($table);
        $fromSql = $quotedTable;
        $searchParams = [];
        if ($hideExpenseVendors && $table === BILLCRAFT_TABLES['suppliers']) {
            $expenseColumn = fieldColumnName('expenseVendor');
            if (isset($columns[$expenseColumn])) $where[] = '(COALESCE(' . quoteColumn($expenseColumn) . ', 0) <> 1)';
        }
        if ($lowStockOnly && $table === BILLCRAFT_TABLES['products']) {
            $openingColumn = fieldColumnName('opening');
            $minimumColumn = fieldColumnName('min');
            $openingExpr = isset($columns[$openingColumn]) ? 'CAST(COALESCE(' . quoteColumn($openingColumn) . ', 0) AS DECIMAL(20,6))' : '0';
            $minimumExpr = isset($columns[$minimumColumn]) ? 'CAST(COALESCE(' . quoteColumn($minimumColumn) . ', 5) AS DECIMAL(20,6))' : '5';
            $moveTable = BILLCRAFT_TABLES['moves'];
            $moveColumns = bcTableColumns($pdo, $moveTable);
            $idColumns = [];
            foreach (['pid', 'productId', 'product_id', 'productID'] as $field) {
                $column = fieldColumnName($field);
                if (isset($moveColumns[$column])) $idColumns[] = quoteColumn($column);
            }
            $qtyColumn = fieldColumnName('qty');
            $movementExpr = '0';
            if ($idColumns && isset($moveColumns[$qtyColumn])) {
                $movePredicates = array_map(static fn($column) => $column . ' = `' . $table . '`.record_id', $idColumns);
                $movementExpr = "(SELECT COALESCE(SUM(CAST(COALESCE(NULLIF(" . quoteColumn($qtyColumn) . ", ''), '0') AS DECIMAL(20,6))), 0) FROM `" . $moveTable . "` WHERE financial_year = ? AND (" . implode(' OR ', $movePredicates) . "))";
                $params[] = $financialYear;
            }
            $where[] = '(' . $openingExpr . ' + ' . $movementExpr . ') <= ' . $minimumExpr;
        }
        if ($search !== '') {
            // Search the compact, separately indexed document table. Avoid ALTER
            // or FULLTEXT DDL against the 500k-row EAV source table at request time.
            bcSearchIndexEnsureSchema($pdo);
            $booleanSearch = bcSearchBooleanQuery($search);
            $collection = bcSearchIndexCollection($table);
            $searchIndexReady = bcSearchIndexIsReady($pdo, $financialYear, $collection);
            if ($searchIndexReady && $booleanSearch !== '') {
                $fromSql = '(SELECT record_id AS search_record_id FROM billcraft_search_index
                    WHERE financial_year = ? AND collection_name = ? AND MATCH(search_text) AGAINST (? IN BOOLEAN MODE)) AS matched
                    STRAIGHT_JOIN ' . $quotedTable . ' ON ' . $quotedTable . '.record_id = matched.search_record_id';
                $searchParams = [$financialYear, $collection, $booleanSearch];
            } elseif ($searchIndexReady) {
                // FULLTEXT ignores very short tokens. Preserve those searches against
                // the single sidecar document instead of scanning every source LONGTEXT.
                $where[] = "EXISTS (SELECT 1 FROM billcraft_search_index si WHERE si.financial_year = `{$table}`.financial_year AND si.collection_name = ? AND si.record_id = `{$table}`.record_id AND si.search_text LIKE ? ESCAPE '!')";
                $params[] = $collection;
                $params[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            } else {
                // One-time migration is incomplete: keep the legacy-compatible EAV
                // fallback until this FY/collection is fully populated in the sidecar.
                $fieldColumns = array_values(array_filter(array_keys($columns), static fn($column) => str_starts_with($column, 'field_')));
                $searchable = array_merge(['record_id'], $fieldColumns);
                $where[] = '(' . implode(' OR ', array_map(static fn($column) => 'CAST(' . quoteColumn($column) . " AS CHAR) LIKE ? ESCAPE '!'", $searchable)) . ')';
                $escapedSearch = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
                foreach ($searchable as $_) $params[] = '%' . $escapedSearch . '%';
            }
        }
        if ($table === BILLCRAFT_TABLES['invoices'] && $invoiceStatus !== '') {
            if (!in_array($invoiceStatus, ['Paid', 'Unpaid', 'Partially Paid', 'Overdue', 'Open'], true)) {
                throw new InvalidArgumentException('Invoice status filter is invalid.');
            }
            $outer = quoteColumn($table);
            $mainField = static function (string $name, string $fallback = '0') use ($columns, $outer): string {
                $column = fieldColumnName($name);
                return isset($columns[$column]) ? $outer . '.' . quoteColumn($column) : $fallback;
            };
            $numericField = static function (string $name, string $fallback = '0') use ($mainField): string {
                $value = $mainField($name, $fallback);
                return $value === $fallback ? $fallback : "CAST(COALESCE(NULLIF({$value}, ''), '0') AS DECIMAL(20,4))";
            };
            $totalField = isset($columns[fieldColumnName('total')])
                ? $numericField('total')
                : $numericField('grandTotal');
            $tdsField = $numericField('tds194qAmount');
            $invoiceNumberField = $mainField('no', "''");
            $businessDateSql = $pdo->quote(date('Y-m-d'));
            $dueDateField = $mainField('due', "''");
            if ($invoiceStatus === 'Overdue') {
                // Reduce candidates before the payment and note aggregates are evaluated.
                $where[] = "({$dueDateField} <> '' AND {$dueDateField} < {$businessDateSql})";
            }

            $paymentTable = BILLCRAFT_TABLES['payments'];
            $paymentColumns = bcTableColumns($pdo, $paymentTable);
            $paymentInv = fieldColumnName('inv');
            $paymentAmount = fieldColumnName('amount');
            $paidExpr = '0';
            foreach ([$paymentInv,fieldColumnName('invoiceId')] as $key) {
                if (!isset($paymentColumns[$key],$paymentColumns[$paymentAmount])) continue;
                $fallback = $key !== $paymentInv && isset($paymentColumns[$paymentInv])
                    ? " AND COALESCE(TRIM(p.".quoteColumn($paymentInv)."),'')=''" : '';
                $paidExpr .= " + (SELECT COALESCE(SUM(CAST(NULLIF(p.".quoteColumn($paymentAmount).", '') AS DECIMAL(30,6))),0)"
                    ." FROM ".quoteColumn($paymentTable)." p WHERE p.financial_year = {$outer}.financial_year AND p."
                    .quoteColumn($key)." = {$outer}.record_id".$fallback.")";
            }
            $paidExpr = '(' . $paidExpr . ' + ' . $tdsField . ')';

            $creditTable = BILLCRAFT_TABLES['creditNotes'];
            $creditColumns = bcTableColumns($pdo, $creditTable);
            $creditId = fieldColumnName('origInvId');
            $creditNo = fieldColumnName('origInv');
            $creditType = fieldColumnName('type');
            $creditTotal = fieldColumnName('total');
            $creditConditions = [];
            if (isset($creditColumns[$creditId])) $creditConditions[] = 'n.' . quoteColumn($creditId) . " = {$outer}.record_id";
            if (isset($creditColumns[$creditNo]) && $invoiceNumberField !== "''") $creditConditions[] = '(n.' . quoteColumn($creditNo) . " = {$invoiceNumberField}"
                .(isset($creditColumns[$creditId]) ? " AND COALESCE(TRIM(n.".quoteColumn($creditId)."),'')=''" : '').')';
            $creditExpr = '0';
            if ($creditConditions && isset($creditColumns[$creditTotal])) {
                $signExpr = isset($creditColumns[$creditType])
                    ? "CASE WHEN n." . quoteColumn($creditType) . " = 'Credit Note' THEN 1 ELSE -1 END"
                    : '1';
                $creditExpr = "(SELECT COALESCE(SUM(({$signExpr}) * CAST(COALESCE(NULLIF(n." . quoteColumn($creditTotal) . ", ''), '0') AS DECIMAL(20,4))),0) FROM `{$creditTable}` n WHERE n.financial_year = {$outer}.financial_year AND (" . implode(' OR ', $creditConditions) . '))';
            }
            $balanceExpr = 'GREATEST(0, (' . $totalField . ') - (' . $paidExpr . ') - (' . $creditExpr . '))';
            $statusExpr = "CASE WHEN {$balanceExpr} <= 0.005 THEN 'Paid' WHEN (({$paidExpr}) > 0.005 OR ({$creditExpr}) > 0.005) THEN 'Partially Paid' WHEN ({$dueDateField}) <> '' AND ({$dueDateField}) < {$businessDateSql} THEN 'Overdue' ELSE 'Unpaid' END";
            if ($invoiceStatus === 'Open') {
                $where[] = $balanceExpr . ' > 0.005';
            } else {
                $where[] = '(' . $statusExpr . ') = ?';
                $params[] = $invoiceStatus;
            }
        }
        $whereSql = implode(' AND ', $where);
        $params = [...$searchParams, ...$params];
        $ownsSnapshot = !$pdo->inTransaction();
        // A bounded probe answers a small register in one round trip. Never sort
        // the entire table just to discover that it exceeds the first page.
        if ($page === 1 && $limit <= 50 && $ownsSnapshot && $search === '' && !$lowStockOnly
            && $invoiceStatus === '' && $params === [$financialYear] && $fromSql === $quotedTable
            && in_array($table, BILLCRAFT_TABLES, true)) {
            $base = billcraftSchemaCacheKey($pdo);
            $hint = $base ? $base . ':large:' . $financialYear . ':' . $table . ':' . $limit : null;
            if ($hint && !bcRuntimeCacheGet($hint)) {
                $order = implode(', ', self::registerOrder($table, $columns, $sort, $dir));
                $condition = str_replace('financial_year = ?', 'financial_year = ' . $pdo->quote($financialYear), $whereSql);
                $revision = !empty($GLOBALS['bc_capture_register_revision'])
                    ? ', (SELECT revision FROM billcraft_delta_state WHERE initialized=1 AND financial_year=' .
                        $pdo->quote($financialYear) . ') AS bc_register_revision' : '';
                $rows = $pdo->query("SELECT first_rows.*$revision FROM (SELECT * FROM $quotedTable WHERE $condition LIMIT " .
                    ($limit + 1) . ") AS first_rows ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) <= $limit) {
                    if (isset($rows[0]['bc_register_revision'])) {
                        $GLOBALS['bc_register_revision'] = (string)$rows[0]['bc_register_revision'];
                    }
                    return ['records'=>array_map(static fn($row)=>decodeRecord($pdo,$row), bcInvoiceRows($pdo,$financialYear,$rows)),
                        'pagination'=>['totalRecords'=>count($rows),'totalPages'=>1,'currentPage'=>1,
                            'limit'=>$limit,'hasPrev'=>false,'hasNext'=>false]];
                }
                // This hint only skips the probe. It never supplies data or counts.
                bcRuntimeCacheSet($hint, true, 600);
                unset($rows);
            }
        }
        $countCacheKey = null;
        if ($ownsSnapshot && $where === ['financial_year = ?'] && !$searchParams
            && in_array($table, BILLCRAFT_TABLES, true)) {
            bcReportCacheEnsureSchema($pdo);
            $countCacheKey = 'register-count-v1-' . $table;
        }
        $countRevision = null;
        $cachedCount = null;
        $firstPage = $page === 1 && $sort === 'record_id' && strtoupper($dir) === 'DESC';
        $pageIds = [];
        if ($countCacheKey !== null) {
            // Read the revision and matching count in one round trip.
            try {
                $lookup = $pdo->prepare('SELECT s.revision, c.payload FROM billcraft_delta_state s
                    LEFT JOIN billcraft_report_cache c ON c.financial_year = s.financial_year
                    AND c.report_key = ? AND c.source_revision = s.revision
                    WHERE s.financial_year = ?');
                $lookup->execute([$countCacheKey, $financialYear]);
                $state = $lookup->fetch(PDO::FETCH_ASSOC);
                $lookup->closeCursor();
                if ($state) {
                    $countRevision = (int)$state['revision'];
                    $payload = json_decode((string)($state['payload'] ?? ''), true);
                    if ($firstPage && is_array($payload['firstIds'] ?? null)) $pageIds = $payload['firstIds'];
                    if (is_int($payload['count'] ?? null) && $payload['count'] >= 0) $cachedCount = $payload['count'];
                }
                if (getenv('BILLCRAFT_API_TIMING') === '1') bcPerfAdd($cachedCount === null ? 'misses' : 'hits');
            } catch (PDOException $e) {
                // Existing cache reader repairs a missing report table after a restore.
                if (($e->errorInfo[0] ?? '') !== '42S02') throw $e;
                $countRevision = bcLedgerProjectionRevision($pdo, $financialYear, false);
                $cachedCount = bcReportCacheGet($pdo, $financialYear, $countCacheKey, $countRevision)['count'] ?? null;
            }
        }
        // Reuse just the ordering, never cached customer or product data.
        // Recheck the revision in the same statement that reads the live rows.
        $needed = min($limit, $cachedCount ?? 0);
        if ($firstPage && $needed > 0 && count($pageIds) >= $needed) {
            $ids = array_slice($pageIds, 0, $needed);
            $marks = implode(',', array_fill(0, $needed, '?'));
            $read = $pdo->prepare("SELECT r.* FROM $quotedTable r JOIN billcraft_delta_state s
                ON s.financial_year = r.financial_year AND s.revision = ?
                WHERE r.financial_year = ? AND r.record_id IN ($marks)");
            $read->execute([$countRevision, $financialYear, ...$ids]);
            $byId = [];
            foreach (bcInvoiceRows($pdo,$financialYear,$read->fetchAll(PDO::FETCH_ASSOC)) as $row) $byId[$row['record_id']] = decodeRecord($pdo, $row);
            if (count($byId) === $needed && !array_diff($ids, array_keys($byId))) {
                $pages = intdiv($cachedCount + $limit - 1, $limit);
                return ['records'=>array_map(static fn($id) => $byId[$id], $ids),
                    'pagination'=>['totalRecords'=>$cachedCount, 'totalPages'=>$pages, 'currentPage'=>1,
                        'limit'=>$limit, 'hasPrev'=>false, 'hasNext'=>$pages > 1]];
            }
            $cachedCount = $countRevision = null;
        }
        // Page one never needs clamping or a reverse offset. Its count and
        // rows share a statement snapshot, avoiding a separate read transaction.
        $needsSnapshotTx = $page > 1 && $ownsSnapshot && $cachedCount === null;
        if ($needsSnapshotTx) {
            // The exact count and reverse offset must refer to the same source rows.
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $pdo->beginTransaction();
        }
        try {
            $result = self::readPaginatedTableSnapshot($pdo, $quotedTable, $table, $columns, $financialYear,
                $fromSql, $whereSql, $params, $page, $limit, $sort, $dir, $needsSnapshotTx || !$ownsSnapshot, $cachedCount);
        } finally {
            if ($needsSnapshotTx && $pdo->inTransaction()) $pdo->rollBack();
        }
        if ($countRevision !== null && ($cachedCount === null || ($firstPage && count($pageIds) < count($result['records'])))) {
            $payload = ['count' => $result['pagination']['totalRecords']];
            if ($firstPage) $payload['firstIds'] = $result['pageIds'];
            bcReportCachePut($pdo, $financialYear, $countCacheKey, $countRevision, $payload);
        }
        unset($result['pageIds']);
        return $result;
    }

    private static function registerOrder(string $table, array $columns, string $sort, string $dir): array
    {
        $sortColumn = $sort === 'record_id' ? 'record_id' : fieldColumnName($sort);
        if (!isset($columns[$sortColumn])) $sortColumn = 'record_id';
        $direction = strtoupper($dir) === 'ASC' ? 'ASC' : 'DESC';
        $order = [];
        if ($sortColumn === 'record_id' && $direction === 'DESC') {
            $dateFields = match ($table) {
                BILLCRAFT_TABLES['fixedAssets'] => ['purchaseDate', 'date'],
                BILLCRAFT_TABLES['payroll'] => ['month', 'date'],
                default => ['date'],
            };
            $dateColumns = [];
            foreach ($dateFields as $field) {
                $column = fieldColumnName($field);
                if (isset($columns[$column])) $dateColumns[] = "NULLIF(" . quoteColumn($column) . ", '')";
            }
            if (count($dateColumns) > 1) $order[] = 'COALESCE(' . implode(', ', $dateColumns) . ') DESC';
            elseif ($dateColumns) $order[] = $dateColumns[0] . ' DESC';
            $createdColumn = fieldColumnName('createdAt');
            if (isset($columns[$createdColumn])) $order[] = quoteColumn($createdColumn) . ' DESC';
            if (!$order && isset($columns['updated_at'])) $order[] = 'updated_at DESC';
        } elseif ($sortColumn !== 'record_id') {
            $order[] = quoteColumn($sortColumn) . ' ' . $direction;
        }
        $order[] = 'record_id ' . $direction;
        return $order;
    }

    private static function readPaginatedTableSnapshot(PDO $pdo, string $quotedTable, string $table, array $columns,
        string $financialYear, string $fromSql, string $whereSql, array $params,
        int $page, int $limit, string $sort, string $dir, bool $canReverse, ?int $totalRecords): array {
        $inlineCount = $page === 1 && $totalRecords === null;
        if (!$inlineCount) {
            if ($totalRecords === null) {
                $count = $pdo->prepare('SELECT COUNT(*) FROM ' . $fromSql . ' WHERE ' . $whereSql);
                $count->execute($params);
                $totalRecords = (int)$count->fetchColumn();
            }
            $totalPages = max(1, intdiv($totalRecords + $limit - 1, $limit));
            $page = min($page, $totalPages);
        }

        $order = self::registerOrder($table, $columns, $sort, $dir);
        $orderBy = implode(', ', $order);
        $offset = ($page - 1) * $limit;
        $canReverse = $canReverse && !$inlineCount;
        $pageLength = $canReverse ? min($limit, max(0, $totalRecords - $offset)) : $limit;
        $reverseOffset = $canReverse ? $totalRecords - $offset - $pageLength : 0;
        $keyOrder = $orderBy;
        // For pages nearer the end, seek from the other end and restore display order outside.
        if ($canReverse && $reverseOffset < $offset) {
            $offset = $reverseOffset;
            $keyOrder = implode(', ', array_map(static fn(string $term): string =>
                str_ends_with($term, ' DESC') ? substr($term, 0, -5) . ' ASC' : substr($term, 0, -4) . ' DESC', $order));
        }
        // Paginate narrow keys first, then read the wide records for the requested page only.
        $source = ' FROM ' . $fromSql . ' WHERE ' . $whereSql;
        $keys = 'SELECT record_id AS page_record_id' . $source .
            ' ORDER BY ' . $keyOrder . ' LIMIT ' . $pageLength . ' OFFSET ' . $offset;
        // Uncorrelated aggregate runs once. Keep it outside the limited keys
        // so MySQL can still stop the ordered scan after the requested rows.
        $countSql = $inlineCount ? ', (SELECT COUNT(*)' . $source . ') AS bc_page_total' : '';
        $query = $pdo->prepare('SELECT r.*' . $countSql . ' FROM (' . $keys .
            ') AS page_keys INNER JOIN ' . $quotedTable . ' AS r ON r.financial_year = ? AND r.record_id = page_keys.page_record_id' .
            ' ORDER BY ' . $orderBy);
        $query->execute($inlineCount ? [...$params, ...$params, $financialYear] : [...$params, $financialYear]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($inlineCount) {
            $totalRecords = (int)($rows[0]['bc_page_total'] ?? 0);
            $totalPages = max(1, intdiv($totalRecords + $limit - 1, $limit));
        }
        $pageSlice = array_map(static fn(array $row) => decodeRecord($pdo, $row), bcInvoiceRows($pdo,$financialYear,$rows));

        return [
            'pageIds' => array_column($rows, 'record_id'),
            'records' => $pageSlice,
            'pagination' => [
                'totalRecords' => $totalRecords,
                'totalPages' => max(1, $totalPages),
                'currentPage' => $page,
                'limit' => $limit,
                'hasPrev' => $page > 1,
                'hasNext' => $page < $totalPages,
            ]
        ];
    }

    // ─── GST COLLECTION BREAKDOWN ───────────────────────────────────────────
    public static function calculateGstSummary(PDO $pdo, string $financialYear, ?string $start = null, ?string $end = null): array {
        bcBusinessStep(__FUNCTION__);
        $fyOpeningDate = sprintf('%04d-04-01', (int)substr($financialYear, 3, 4));
        $prior = $start && $start > $fyOpeningDate
            ? self::calculateGstWindow($pdo, $financialYear, null, (new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d'))
            : null;
        return self::calculateGstWindow($pdo, $financialYear, $start, $end, $prior);
    }

    private static function gstNoteRows(PDO $pdo,string $financialYear,?string $start,?string $end): BillCraftRecordTableView {
        return new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,['date','type','taxable','gstAmt','gstRate','cgst','sgst','igst','isIgst','origInvId','origInv','supplierId','supplierName','supplier','moveId','sourceMoveId','itcPaid','rcm','rcmPaid'],$start,$end);
    }

    public static function gstNotesOnly(PDO $pdo,string $fy,?string $start,?string $end): array {
        $invoices = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['invoices'],$fy,['id','no','date','isIgst','igst'],$start,$end);
        $slabs = [];
        [$totals] = self::aggregateGstNotes($invoices, self::gstNoteRows($pdo,$fy,$start,$end), $slabs);
        foreach ($totals as $key=>$value) $totals[$key] = round((float)$value,2);
        return $totals;
    }

    private static function aggregateGstNotes(iterable $invoices, iterable $creditNotes, array &$slabs): array {
        $noteTotals = [
            'taxable' => 0.0, 'gst' => 0.0,
            'creditTaxable' => 0.0, 'creditGst' => 0.0, 'creditCgst'=>0.0, 'creditSgst'=>0.0, 'creditIgst'=>0.0,
            'debitTaxable' => 0.0, 'debitGst' => 0.0, 'debitCgst'=>0.0, 'debitSgst'=>0.0, 'debitIgst'=>0.0,
        ];
        $invoiceTaxTypes=[];foreach($invoices as $sourceInvoice){$sourceId=(string)($sourceInvoice['id']??'');$sourceNo=strtolower(trim((string)($sourceInvoice['no']??'')));$isInter=!empty($sourceInvoice['isIgst'])||(float)($sourceInvoice['igst']??0)>0;if($sourceId!=='')$invoiceTaxTypes[$sourceId]=$isInter;if($sourceNo!=='')$invoiceTaxTypes['no:'.$sourceNo]=$isInter;}
        $supplierItc = ['credit'=>[], 'debit'=>[]];
        foreach ($creditNotes as $cn) {
            $noteType = strtolower(trim((string)($cn['type'] ?? 'credit note')));
            $isDebitNote = str_contains($noteType, 'debit');
            $noteTaxable = (float)($cn['taxable'] ?? 0);
            $storedHeads = (float)($cn['cgst'] ?? 0) + (float)($cn['sgst'] ?? 0) + (float)($cn['igst'] ?? 0);
            $noteGst = (float)($cn['gstAmt'] ?? ($storedHeads > 0.005 ? $storedHeads : round($noteTaxable * (float)($cn['gstRate'] ?? 0) / 100, 2)));
            $noteCgst=(float)($cn['cgst']??0);$noteSgst=(float)($cn['sgst']??0);$noteIgst=(float)($cn['igst']??0);
            if($noteCgst+$noteSgst+$noteIgst<=0.005&&$noteGst>0.005){$noteIsIgst=!empty($cn['isIgst']);if(!array_key_exists('isIgst',$cn)||$cn['isIgst']===null||$cn['isIgst']===''){$noteId=(string)($cn['origInvId']??'');$noteNo=strtolower(trim((string)($cn['origInv']??'')));$noteIsIgst=$invoiceTaxTypes[$noteId]??$invoiceTaxTypes['no:'.$noteNo]??false;}if($noteIsIgst)$noteIgst=$noteGst;else{$cnRate=(float)($cn['gstRate']??0);if($cnRate>0&&$noteTaxable>0){[$cp,$sp]=InvoiceMath::splitTax((int)round($noteTaxable*100),$cnRate,false);$noteCgst=$cp/100.0;$noteSgst=$sp/100.0;}else{$noteCgst=round($noteGst/2,2);$noteSgst=round($noteGst-$noteCgst,2);}}}
            $noteGst = round($noteCgst + $noteSgst + $noteIgst, 2);
            if (!empty($cn['supplierId']) || !empty($cn['supplierName']) || !empty($cn['supplier'])) {
                if (empty($cn['moveId']) && empty($cn['sourceMoveId'])
                    && ($isDebitNote ? (($cn['itcPaid'] ?? false) === true && (($cn['rcm'] ?? '') !== 'Yes' || ($cn['rcmPaid'] ?? false) === true))
                        : (($cn['itcPaid'] ?? true) !== false))) {
                    $supplierItc[$isDebitNote ? 'debit' : 'credit'][] = ['cgst'=>$noteCgst,'sgst'=>$noteSgst,'igst'=>$noteIgst,'total'=>$noteGst];
                }
                continue;
            }
            $noteSlabKey=number_format((float)($cn['gstRate']??0),3,'.','');if(!isset($slabs[$noteSlabKey]))$slabs[$noteSlabKey]=['cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'taxable'=>0.0];$noteSign=$isDebitNote?1:-1;$slabs[$noteSlabKey]['taxable']+=$noteSign*$noteTaxable;$slabs[$noteSlabKey]['cgst']+=$noteSign*$noteCgst;$slabs[$noteSlabKey]['sgst']+=$noteSign*$noteSgst;$slabs[$noteSlabKey]['igst']+=$noteSign*$noteIgst;
            if ($isDebitNote) {
                $noteTotals['debitTaxable'] += $noteTaxable;
                $noteTotals['debitGst'] += $noteGst;$noteTotals['debitCgst']+=$noteCgst;$noteTotals['debitSgst']+=$noteSgst;$noteTotals['debitIgst']+=$noteIgst;
            } else {
                $noteTotals['creditTaxable'] += $noteTaxable;
                $noteTotals['creditGst'] += $noteGst;$noteTotals['creditCgst']+=$noteCgst;$noteTotals['creditSgst']+=$noteSgst;$noteTotals['creditIgst']+=$noteIgst;
            }
        }
        $noteTotals['taxable'] = round($noteTotals['debitTaxable'] - $noteTotals['creditTaxable'], 2);
        $noteTotals['gst'] = round($noteTotals['debitGst'] - $noteTotals['creditGst'], 2);
        return [$noteTotals, $supplierItc];
    }

    private static function calculateGstWindow(PDO $pdo, string $financialYear, ?string $start, ?string $end, ?array $prior = null): array {
        bcBusinessStep(__FUNCTION__);
        $reportRevision = bcLedgerProjectionRevision($pdo, $financialYear, false);
        $reportKey = 'gst_summary_heads_v7_' . substr(hash('sha256', json_encode([$start, $end], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), 0, 40);
        $cachedReport = bcReportCacheGet($pdo, $financialYear, $reportKey, $reportRevision);
        if ($cachedReport !== null) return $cachedReport;
        $reportLock = bcReportCacheLock($pdo, $financialYear, $reportKey, $reportRevision);
        try {
            $cachedReport = bcReportCacheGet($pdo, $financialYear, $reportKey, $reportRevision);
            if ($cachedReport !== null) return $cachedReport;
        $invoices   = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,['id','no','date','items','isIgst','isInter','cgst','sgst','igst','rcm','taxable','total','grandTotal','invType','openingBalance','transportChargeApplied','transportChargeAmount','transportTaxableAmount','transportGstRate','transportCgst','transportSgst','transportIgst'],$start,$end);
        $purchases  = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['purchases'],$financialYear,['date','cgst','sgst','igst','inputGst','gstAmount','itcPaid','rcm','rcmPaid','moveId'],$start,$end);
        $moves      = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['moves'],$financialYear,['id','type','date','itcPaid','cost','qty','buy','inputGst','gst','cgst','sgst','igst','rcm','rcmPaid','inputGstReversal','damageItcReversal','damageIgstReversal','damageCgstReversal','damageSgstReversal','supplierReturnIgst','supplierReturnCgst','supplierReturnSgst'],$start,$end);
        $assets     = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['fixedAssets'],$financialYear,['acquisitions','itcPaid','purchaseDate','date','inputGst','cgst','sgst','igst']);
        $expenses   = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['expenses'],$financialYear,['date','gstRate','gst','amount','inputGst','itcPaid','cgst','sgst','igst','rcm','rcmPaid','payrollId'],$start,$end);
        $gstPayments= new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['gstPayments'],$financialYear,['date','amount','method','note','taxHead'],$start,$end);
        $creditNotes = self::gstNoteRows($pdo,$financialYear,$start,$end);

        $filter = static fn($row) =>
            (!$start || ($row['date'] ?? '') >= $start) &&
            (!$end   || ($row['date'] ?? '') <= $end);

        // Output GST by slab from invoices
        $slabs = [];
        $grandCgst = $grandSgst = $grandIgst = $grandTaxable = 0.0;
        $billOfSupplyTotal = 0.0;
        $billOfSupplyCount = 0;
        $rcmInvoiceCount = 0;
        $rcmInvoiceTaxable = 0.0;

        foreach ($invoices as $inv) {
            if (!empty($inv['openingBalance']) || ($inv['invType'] ?? '') === 'Proforma Invoice') continue;
            $items = is_array($inv['items'] ?? null) ? $inv['items'] : (json_decode($inv['items'] ?? '[]', true) ?? []);
            // Bill of Supply represents exempt/nil-rated supplies and belongs in GSTR-3B Table 3.1(c), never 3.1(a).
            if (strcasecmp(trim((string)($inv['invType'] ?? '')), 'Bill of Supply') === 0) {
                $bosAmt = 0.0;
                if ($items) {
                    foreach ($items as $item) {
                        if (!is_array($item)) continue;
                        $bosAmt += (float)($item['taxable'] ?? ($item['price'] ?? 0) * ($item['qty'] ?? 1));
                    }
                    if (($inv['transportChargeApplied'] ?? '') === 'Yes' && (float)($inv['transportChargeAmount'] ?? 0) > 0) {
                        $bosAmt += (float)($inv['transportTaxableAmount'] ?? $inv['transportChargeAmount']);
                    }
                } else {
                    $bosAmt = (float)($inv['taxable'] ?? $inv['total'] ?? $inv['grandTotal'] ?? 0);
                }
                $billOfSupplyTotal += max(0.0, $bosAmt);
                $billOfSupplyCount++;
                continue;
            }
            if (strtolower(trim((string)($inv['rcm'] ?? ''))) === 'yes') {
                if (!empty($inv['openingBalance']) || ($inv['invType'] ?? '') === 'Proforma Invoice') continue;
                $rcmInvoiceCount++;
                if ($items) {
                    foreach ($items as $item) {
                        if (!is_array($item)) continue;
                        $rcmInvoiceTaxable += (float)($item['taxable'] ?? ($item['price'] ?? 0) * ($item['qty'] ?? 1));
                    }
                } else {
                    $rcmInvoiceTaxable += (float)($inv['taxable'] ?? 0);
                }
                continue;
            }
            if (!$items) {
                $legacySlab = $slabs['unknown'] ?? ['taxable'=>0.0,'cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0];
                foreach ($legacySlab as $head => $value) $legacySlab[$head] += (float)($inv[$head] ?? 0);
                $slabs['unknown'] = $legacySlab;
                $grandTaxable += (float)($inv['taxable'] ?? 0);
                $grandCgst += (float)($inv['cgst'] ?? 0);
                $grandSgst += (float)($inv['sgst'] ?? 0);
                $grandIgst += (float)($inv['igst'] ?? 0);
                continue;
            }
            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $rate = (float)($item['gst'] ?? $item['gstRate'] ?? 0);
                $key  = number_format($rate, 3, '.', '');
                if (!isset($slabs[$key])) $slabs[$key] = ['cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'taxable'=>0.0];
                $taxable= (float)($item['taxable'] ?? ($item['price'] ?? 0) * ($item['qty'] ?? 1));
                $isIgst = !empty($inv['isIgst']) || !empty($inv['isInter']) || !empty($inv['igst']);
                [$halfPaise, , $igstPaise] = InvoiceMath::splitTax((int)round($taxable * 100), $rate, $isIgst);
                $half = $halfPaise / 100.0;
                $cgst = (float)($item['cgstAmount'] ?? $half);
                $sgst = (float)($item['sgstAmount'] ?? $half);
                $igst = (float)($item['igstAmount'] ?? ($igstPaise / 100.0));
                $slabs[$key]['taxable'] += $taxable;
                $slabs[$key]['cgst'] += $cgst;
                $slabs[$key]['sgst'] += $sgst;
                $slabs[$key]['igst'] += $igst;
                $grandCgst += $cgst;
                $grandSgst += $sgst;
                $grandIgst += $igst;
                $grandTaxable += $taxable;
            }
            if (($inv['transportChargeApplied'] ?? '') === 'Yes' && (float)($inv['transportChargeAmount'] ?? 0) > 0) {
                $trTaxable = (float)($inv['transportTaxableAmount'] ?? $inv['transportChargeAmount']);
                $trRate = (float)($inv['transportGstRate'] ?? 0);
                $trKey = number_format($trRate, 3, '.', '');
                if (!isset($slabs[$trKey])) $slabs[$trKey] = ['cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'taxable'=>0.0];
                $trCgst = (float)($inv['transportCgst'] ?? 0);
                $trSgst = (float)($inv['transportSgst'] ?? 0);
                $trIgst = (float)($inv['transportIgst'] ?? 0);
                if ($trCgst + $trSgst + $trIgst <= 0.005 && $trRate > 0) {
                    if (!empty($inv['isInter']) || !empty($inv['isIgst']) || (float)($inv['igst'] ?? 0) > 0) {
                        $trIgst = round($trTaxable * $trRate / 100, 2);
                        $trCgst = 0.0;
                        $trSgst = 0.0;
                    } else {
                        $trCgst = round($trTaxable * ($trRate / 2) / 100, 2);
                        $trSgst = $trCgst;
                        $trIgst = 0.0;
                    }
                }
                $slabs[$trKey]['taxable'] += $trTaxable;
                $slabs[$trKey]['cgst'] += $trCgst;
                $slabs[$trKey]['sgst'] += $trSgst;
                $slabs[$trKey]['igst'] += $trIgst;
                $grandTaxable += $trTaxable;
                $grandCgst += $trCgst;
                $grandSgst += $trSgst;
                $grandIgst += $trIgst;
            }
        }
        $grandOutputGst = round($grandCgst + $grandSgst + $grandIgst, 2);

        // Credit/debit note adjustments are calculated by PHP and returned explicitly.
        [$noteTotals, $supplierItc] = self::aggregateGstNotes($invoices, $creditNotes, $slabs);
        $netTaxable = round($grandTaxable + $noteTotals['taxable'], 2);
        foreach ($noteTotals as $key => $value) $noteTotals[$key] = round((float)$value, 2);
        $creditNoteGst = $noteTotals['creditGst'] - $noteTotals['debitGst'];
        $netOutputGst = round($grandOutputGst - $creditNoteGst, 2);

        // Presentation-ready GST slab rows are calculated here, not in the browser.
        $slabRows = [];
        foreach ($slabs as $rateKey => &$slab) {
            $slab['total'] = round((float)$slab['cgst'] + (float)$slab['sgst'] + (float)$slab['igst'], 2);
            $slab['sharePct'] = $netOutputGst > 0 ? round($slab['total'] * 100 / $netOutputGst, 1) : 0.0;
            $slabRows[] = array_merge($slab, [
                'label' => is_numeric($rateKey) ? rtrim(rtrim((string)$rateKey, '0'), '.') . '%' : 'दर दर्ज नहीं',
                'rate' => $rateKey === 'unknown' ? null : (float)$rateKey,
            ]);
        }
        unset($slab);
        usort($slabRows, static fn($a,$b) => ($a['rate'] ?? INF) <=> ($b['rate'] ?? INF));

        $purchaseInputGst = $expenseInputGst = $assetInputGst = $purchaseTaxableValue = $rcmPayable = 0.0;
        $hasSupplierItc = false;
        $inputHeads = ['igst'=>0.0,'cgst'=>0.0,'sgst'=>0.0,'unallocated'=>0.0];
        $addInputHeads = static function (array $row, float $gst) use (&$inputHeads): void {
            $known = 0.0;
            foreach (['igst','cgst','sgst'] as $head) {
                $amount = max(0.0, (float)($row[$head] ?? 0));
                $inputHeads[$head] += $amount;
                $known += $amount;
            }
            $inputHeads['unallocated'] += max(0.0, $gst - $known);
        };
        $damageReversals = ['igst'=>0.0,'cgst'=>0.0,'sgst'=>0.0];
        $stockReversalUnallocated = 0.0;
        foreach ($moves as $move) {
            $type = (string)($move['type'] ?? '');
            $cost = max(0.0, bcDeltaNumber($move, ['cost','amount'], bcDeltaNumber($move,['qty']) * bcDeltaNumber($move,['buy'])));
            if ($type === 'Purchase') {
                $gst = max(0.0, bcDeltaNumber($move,['inputGst'], $cost * bcDeltaNumber($move,['gst']) / 100));
                $rcm = ($move['rcm'] ?? '') === 'Yes';
                if ($rcm) $rcmPayable += $gst;
                if (($move['itcPaid'] ?? true) !== false && (!$rcm || ($move['rcmPaid'] ?? false) === true)) {
                    if (($move['itcPaid'] ?? false) === true && (!empty($move['supplierId']) || !empty($move['supplier']))) $hasSupplierItc = true;
                    $purchaseInputGst += $gst;
                    $purchaseTaxableValue += $cost;
                    $addInputHeads($move, $gst);
                }
                continue;
            }
            if (!in_array($type, ['Damaged','Replacement','Supplier Return'], true)) continue;
            $reversal = $type === 'Supplier Return' ? max(0.0,(float)($move['inputGstReversal'] ?? 0))
                : max(0.0, (float)($move['damageItcReversal']
                    ?? (($move['itcPaid'] ?? true) !== false ? $cost * bcDeltaNumber($move,['gst']) / 100 : 0)));
            $allocated = 0.0;
            foreach (['igst','cgst','sgst'] as $head) {
                $key = $type === 'Supplier Return' ? 'supplierReturn' . ucfirst($head) : 'damage' . ucfirst($head) . 'Reversal';
                $amount = max(0.0, (float)($move[$key] ?? 0));
                if ($type === 'Supplier Return') $amount = min($amount, max(0.0,$reversal - $allocated));
                else $damageReversals[$head] += $amount;
                $allocated += $amount;
                $inputHeads[$head] -= $amount;
            }
            $stockReversalUnallocated += max(0.0, $reversal - $allocated);
        }
        foreach ($purchases as $purchase) {
            if (!empty($purchase['moveId'])) continue;
            $gst = max(0.0, bcDeltaNumber($purchase, ['inputGst','gstAmount'],
                bcDeltaNumber($purchase,['igst']) + bcDeltaNumber($purchase,['cgst']) + bcDeltaNumber($purchase,['sgst'])));
            $rcm = ($purchase['rcm'] ?? '') === 'Yes';
            if ($rcm) $rcmPayable += $gst;
            if (($purchase['itcPaid'] ?? true) !== false && (!$rcm || ($purchase['rcmPaid'] ?? false) === true)) {
                if (($purchase['itcPaid'] ?? false) === true && (!empty($purchase['supplierId']) || !empty($purchase['supplier']))) $hasSupplierItc = true;
                $purchaseInputGst += $gst;
                $purchaseTaxableValue += max(0.0,(float)($purchase['taxable'] ?? 0));
                $addInputHeads($purchase, $gst);
            }
        }
        foreach ($expenses as $expense) {
            $gst = max(0.0, (float)($expense['inputGst'] ?? 0));
            $rcm = ($expense['rcm'] ?? '') === 'Yes';
            if ($rcm && empty($expense['payrollId'])) $rcmPayable += $gst;
            if (($expense['itcPaid'] ?? false) === true && (!$rcm || ($expense['rcmPaid'] ?? false) === true)) {
                $expenseInputGst += $gst;
                $purchaseTaxableValue += max(0.0,(float)($expense['amount'] ?? 0) - $gst);
                $expKnown = max(0.0, (float)($expense['igst'] ?? 0)) + max(0.0, (float)($expense['cgst'] ?? 0)) + max(0.0, (float)($expense['sgst'] ?? 0));
                if ($expKnown <= 0.005 && $gst > 0.005) {
                    $isInterExp = !empty($expense['isInterState']) || strtoupper(trim((string)($expense['gstType'] ?? ''))) === 'IGST';
                    if ($isInterExp) {
                        $expense['igst'] = round($gst, 2); $expense['cgst'] = 0.0; $expense['sgst'] = 0.0;
                    } else {
                        $halfExp = round($gst / 2.0, 2);
                        $expense['cgst'] = $halfExp; $expense['sgst'] = round($gst - $halfExp, 2); $expense['igst'] = 0.0;
                    }
                }
                $addInputHeads($expense, $gst);
            }
        }
        foreach ($assets as $asset) {
            $acquisitions = is_array($asset['acquisitions'] ?? null) && $asset['acquisitions'] ? $asset['acquisitions'] : [$asset];
            foreach ($acquisitions as $acq) {
                if (!is_array($acq) || ($acq['itcPaid'] ?? $asset['itcPaid'] ?? false) !== true
                    || !$filter(['date'=>$acq['purchaseDate'] ?? $asset['purchaseDate'] ?? ''])) continue;
                $gst = max(0.0,(float)($acq['inputGst'] ?? $asset['inputGst'] ?? 0));
                $assetInputGst += $gst;
                $purchaseTaxableValue += max(0.0,(float)($acq['taxableAmount'] ?? ((float)($acq['quantity'] ?? 0)*(float)($acq['unitRate'] ?? 0))));
                $addInputHeads($acq, $gst);
            }
        }
        foreach ($supplierItc['debit'] as $note) $addInputHeads($note, $note['total']);
        $fyOpeningDate = sprintf('%04d-04-01', (int)substr($financialYear, 3, 4));
        $openingGstPayable = 0.0;
        if (!$start || $start <= $fyOpeningDate) {
            $opening = loadRecordTableFields($pdo, BILLCRAFT_TABLES['openingBalances'], $financialYear, ['gstPayable','itc','itcIgst','itcCgst','itcSgst'])[0] ?? [];
            $openingGstPayable = max(0.0, (float)($opening['gstPayable'] ?? 0));
        }
        $netCgst = round($grandCgst + $noteTotals['debitCgst'] - $noteTotals['creditCgst'], 2);
        $netSgst = round($grandSgst + $noteTotals['debitSgst'] - $noteTotals['creditSgst'], 2);
        $netIgst = round($grandIgst + $noteTotals['debitIgst'] - $noteTotals['creditIgst'], 2);
        $settings = loadRecordTableFields($pdo, BILLCRAFT_TABLES['settings'], $financialYear, ['advancedTaxCompliance'])[0] ?? [];
        $advanced = is_array($settings['advancedTaxCompliance'] ?? null) ? $settings['advancedTaxCompliance'] : [];
        $complianceReversal = $complianceUnallocated = $gstCessPayable = 0.0;
        foreach(($advanced['entries']??[]) as $entry){if(!is_array($entry)||!$filter($entry))continue;$entryType=(string)($entry['type']??'');$amount=max(0.0,(float)($entry['amount']??0));$details=is_array($entry['details']??null)?$entry['details']:[];if($entryType==='RCM payable'){$rcmPayable+=$amount;continue;}if($entryType==='GST cess'){$gstCessPayable+=$amount;continue;}if(!in_array($entryType,['Rule 37 ITC reversal','Rule 42 ITC reversal','Rule 43 ITC reversal','Rule 42/43 ITC reversal','Section 16(4) ineligible ITC'],true))continue;$complianceReversal+=$amount;$h=['igst'=>max(0.0,(float)($details['igst']??0)),'cgst'=>max(0.0,(float)($details['cgst']??0)),'sgst'=>max(0.0,(float)($details['sgst']??0))];$known=array_sum($h);if($known>0.005){foreach($h as $k=>$v)$inputHeads[$k]-=$v;$complianceUnallocated+=max(0.0,$amount-$known);}else $complianceUnallocated+=$amount;}
        $priorCredit = ['igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
        if ($prior !== null) {
            $prior = $prior['headWisePayable'];
            foreach ($priorCredit as $head => $_) {
                $priorCredit[$head] = max(0.0, (float)($prior['inputCreditByHead'][$head] ?? 0)
                    - (float)($prior['creditUsedByHead'][$head] ?? 0));
            }
            foreach ($priorCredit as $head => $balance) $inputHeads[$head] += $balance;
            $inputHeads['unallocated'] += (float)($prior['unallocatedInputCredit'] ?? 0);
        } elseif (!$start || $start <= $fyOpeningDate) {
            $openIgst = max(0.0, (float)($opening['itcIgst'] ?? 0));
            $openCgst = max(0.0, (float)($opening['itcCgst'] ?? 0));
            $openSgst = max(0.0, (float)($opening['itcSgst'] ?? 0));
            $openHeadSum = $openIgst + $openCgst + $openSgst;
            $openAggItc = max(0.0, (float)($opening['itc'] ?? 0));
            if ($openHeadSum > 0.005) {
                $inputHeads['igst'] += $openIgst;
                $inputHeads['cgst'] += $openCgst;
                $inputHeads['sgst'] += $openSgst;
                $inputHeads['unallocated'] += max(0.0, $openAggItc - $openHeadSum);
            } elseif ($openAggItc > 0.005) {
                $halfOpen = round($openAggItc / 2.0, 2);
                $inputHeads['cgst'] += $halfOpen;
                $inputHeads['sgst'] += round($openAggItc - $halfOpen, 2);
            }
            foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['products'], $financialYear, BILLCRAFT_DB_BATCH_SIZE,
                ['itcPaid','openingInputGst','openingCgst','openingSgst','openingIgst','opening','buy','gst']) as $product) {
                if (($product['itcPaid'] ?? true) !== false) {
                    $pOpenGst = max(0.0, (float)($product['openingInputGst']
                        ?? ((float)($product['opening'] ?? 0) * (float)($product['buy'] ?? 0) * (float)($product['gst'] ?? 0) / 100)));
                    if ($pOpenGst <= 0.005) continue;
                    $pIgst = max(0.0, (float)($product['openingIgst'] ?? 0));
                    $pCgst = max(0.0, (float)($product['openingCgst'] ?? 0));
                    $pSgst = max(0.0, (float)($product['openingSgst'] ?? 0));
                    if (($pIgst + $pCgst + $pSgst) > 0.005) {
                        $inputHeads['igst'] += $pIgst;
                        $inputHeads['cgst'] += $pCgst;
                        $inputHeads['sgst'] += $pSgst;
                    } else {
                        $pHalf = round($pOpenGst / 2.0, 2);
                        $inputHeads['cgst'] += $pHalf;
                        $inputHeads['sgst'] += round($pOpenGst - $pHalf, 2);
                    }
                }
            }
        }
        foreach ($supplierItc['credit'] as $note) {
            foreach (['igst','cgst','sgst'] as $head) {
                $inputHeads[$head] -= $note[$head];
            }
        }
        foreach (['igst','cgst','sgst'] as $head) {
            if ($inputHeads[$head] >= 0) continue;
            $stockReversalUnallocated -= $inputHeads[$head];
            $inputHeads[$head] = 0.0;
        }
        $inputHeads['unallocated'] -= $stockReversalUnallocated;
        $damageReversalTotal = round(array_sum($damageReversals), 2);
        $grossInputGst = round(max(0.0, array_sum($inputHeads) + ($complianceReversal - $complianceUnallocated)), 2);
        $inputHeads['unallocated'] = max(0.0, $inputHeads['unallocated'] - $complianceUnallocated);
        foreach (['igst','cgst','sgst'] as $head) $inputHeads[$head] = max(0.0, $inputHeads[$head]);
        $totalInputGst = round(max(0.0, $grossInputGst - $complianceReversal), 2);
        $liability=['igst'=>max(0.0,$netIgst),'cgst'=>max(0.0,$netCgst),'sgst'=>max(0.0,$netSgst)];$creditUsed=['igst'=>0.0,'cgst'=>0.0,'sgst'=>0.0];
        $useCredit=static function(string $credit,array $targets)use(&$liability,&$creditUsed,&$inputHeads):void{$available=max(0.0,$inputHeads[$credit]-$creditUsed[$credit]);foreach($targets as $target){$used=min($available,$liability[$target]);$liability[$target]-=$used;$available-=$used;$creditUsed[$credit]+=$used;if($available<=0.005)break;}};
        // Allocate residual IGST credit to the heads with the largest uncovered liability first.
        $localHeads = ['cgst', 'sgst'];
        usort($localHeads, static fn($a, $b) =>
            max(0.0, $liability[$b] - $inputHeads[$b]) <=> max(0.0, $liability[$a] - $inputHeads[$a]));
        $useCredit('igst', ['igst']);
        $igstRemaining = max(0.0, $inputHeads['igst'] - $creditUsed['igst']);
        foreach ($localHeads as $head) {
            $used = min($igstRemaining, max(0.0, $liability[$head] - $inputHeads[$head]));
            $liability[$head] -= $used;
            $creditUsed['igst'] += $used;
            $igstRemaining -= $used;
        }
        $useCredit('igst', $localHeads);
        $useCredit('cgst', ['cgst', 'igst']);
        $useCredit('sgst', ['sgst', 'igst']);
        $totalGstPaid=0.0;$gstPaymentsForResponse=[];$gstPaidByHead=['igst'=>0.0,'cgst'=>0.0,'sgst'=>0.0];foreach($gstPayments as $gstPayment){$gstPaymentsForResponse[]=$gstPayment;$amount=(float)($gstPayment['amount']??0);$totalGstPaid+=$amount;$paidHead=strtolower((string)($gstPayment['taxHead']??''));if(isset($gstPaidByHead[$paidHead]))$gstPaidByHead[$paidHead]+=$amount;}$unallocatedGstPaid=max(0.0,$totalGstPaid-array_sum($gstPaidByHead));
        $remainingByHead=['igst'=>round(max(0.0,$liability['igst']-$gstPaidByHead['igst']),2),'cgst'=>round(max(0.0,$liability['cgst']-$gstPaidByHead['cgst']),2),'sgst'=>round(max(0.0,$liability['sgst']-$gstPaidByHead['sgst']),2)];
        $otherCashDue = $complianceUnallocated + $rcmPayable + $gstCessPayable + $openingGstPayable;
        $cashPayableBeforeChallan = round(array_sum($liability) + $otherCashDue, 2);
        $netGstPosition = round(array_sum($remainingByHead) + $otherCashDue - $unallocatedGstPaid, 2);
        $netPayable = max(0.0, $netGstPosition);
        $cashOverpayment = round(max(0.0, $unallocatedGstPaid - array_sum($remainingByHead) - $otherCashDue)
            + array_sum(array_map(static fn($head) => max(0.0, $gstPaidByHead[$head] - $liability[$head]), ['igst','cgst','sgst'])), 2);
        $headWisePayable=['igst'=>round($liability['igst'],2),'cgst'=>round($liability['cgst'],2),'sgst'=>round($liability['sgst'],2),'totalBeforeCashPayments'=>round(array_sum($liability)+$complianceUnallocated+$rcmPayable+$gstCessPayable+$openingGstPayable,2),'inputCreditByHead'=>array_map(static fn($v)=>round(max(0.0,$v),2),$inputHeads),'inputCreditTotal'=>round($inputHeads['igst']+$inputHeads['cgst']+$inputHeads['sgst'],2),'creditUsedByHead'=>array_map(static fn($v)=>round($v,2),$creditUsed),'unallocatedInputCredit'=>round(max(0.0,$inputHeads['unallocated']),2),'unallocatedReversalPayable'=>round($complianceUnallocated,2),'rcmPayable'=>round($rcmPayable,2),'gstCessPayable'=>round($gstCessPayable,2),'openingGstPayable'=>round($openingGstPayable,2),'outputAfterItcTotal'=>round(array_sum($liability),2),'paidByHead'=>array_map(static fn($v)=>round($v,2),$gstPaidByHead),'paidByHeadTotal'=>round(array_sum($gstPaidByHead),2),'remainingByHead'=>$remainingByHead,'remainingTotal'=>round(array_sum($remainingByHead),2),'suggestedPaymentByHead'=>['igst'=>round(min($remainingByHead['igst'],$netPayable),2),'cgst'=>round(min($remainingByHead['cgst'],$netPayable),2),'sgst'=>round(min($remainingByHead['sgst'],$netPayable),2)],'unallocatedCashPayments'=>round($unallocatedGstPaid,2),'limitations'=>'Only component-wise recorded ITC is offset. Aggregate/legacy ITC and challan payments without tax-head splits are not assigned to a ledger head.' ];
        $excessCredit = round(max(0.0, array_sum(array_intersect_key($inputHeads, $creditUsed)) - array_sum($creditUsed)), 2);

        $result = [
            'slabs'          => $slabs,
            'slabRows'       => $slabRows,
            'grandTaxable'   => round($grandTaxable, 2),
            'netTaxable'     => $netTaxable,
            'exemptSupplyTotal' => round($billOfSupplyTotal, 2),
            'billOfSupplyCount' => $billOfSupplyCount,
            'grandCgst'      => round($grandCgst, 2),
            'grandSgst'      => round($grandSgst, 2),
            'grandIgst'      => round($grandIgst, 2),
            'netCgst'        => round($netCgst,2), 'netSgst'=>round($netSgst,2), 'netIgst'=>round($netIgst,2),
            'netCgstPct'     => $netOutputGst > 0 ? round($netCgst * 100 / $netOutputGst, 1) : 0.0,
            'netSgstPct'     => $netOutputGst > 0 ? round($netSgst * 100 / $netOutputGst, 1) : 0.0,
            'netIgstPct'     => $netOutputGst > 0 ? round($netIgst * 100 / $netOutputGst, 1) : 0.0,
            'grandOutputGst' => $grandOutputGst,
            'creditNoteGst'  => round($creditNoteGst, 2),
            'noteTotals'     => $noteTotals,
            'netOutputGst'   => $netOutputGst,
            'rcmInvoiceCount' => $rcmInvoiceCount,
            'rcmInvoiceTaxable' => round($rcmInvoiceTaxable, 2),
            'netTaxDifference' => round($netOutputGst - $totalInputGst, 2),
            'purchaseInputGst'=> round($purchaseInputGst, 2),
            'expenseInputGst' => round($expenseInputGst, 2),
            'assetInputGst'  => round($assetInputGst, 2),
            'purchaseTaxableValue'=>round($purchaseTaxableValue,2),
            'hasSupplierItc'=>$hasSupplierItc,
            'totalInputGst'  => $totalInputGst,
            'grossInputGst'  => $grossInputGst,
            'complianceItcReversal'=>round($complianceReversal,2),
            'rcmPayable'=>round($rcmPayable,2),
            'gstCessPayable'=>round($gstCessPayable,2),
            'openingGstPayable'=>round($openingGstPayable,2),
            'headWisePayable'=>$headWisePayable,
            'damageItcReversalByHead'=>array_map(static fn($v)=>round($v,2),$damageReversals),
            'damageItcReversalTotal'=>round(array_sum($damageReversals),2),
            'totalGstPaid'   => round($totalGstPaid, 2),
            'netPayable'     => $netPayable,
            'netGstPosition' => $netGstPosition,
            'excessCredit'   => $excessCredit,
            'cashPayableBeforeChallan' => $cashPayableBeforeChallan,
            'cashOverpayment' => $cashOverpayment,
            'gstPayments'    => $gstPaymentsForResponse,
        ];
        bcReportCachePut($pdo, $financialYear, $reportKey, $reportRevision, $result);
        return $result;
        } finally {
            bcReportCacheUnlock($pdo, $reportLock);
        }
    }

    // ─── BANK PASSBOOK ───────────────────────────────────────────────────────
    public static function calculateBankPassbook(PDO $pdo, string $financialYear, string $account = 'all', ?string $dateFrom = null, ?string $dateTo = null, string $category = 'all', int $page = 1, int $limit = 25): array {
        bcBusinessStep(__FUNCTION__);
        $page = max(1, $page); $limit = max(1, min(500, $limit));
        bcLedgerProjectionEnsureSchema($pdo);
        $sourceRevision = bcLedgerProjectionRevision($pdo, $financialYear);
        $projectionKey = bcLedgerProjectionKey('passbook', $financialYear, $sourceRevision, ['created-by-v1']);
        if (bcLedgerProjectionIsReady($pdo, $projectionKey, $sourceRevision)) {
            return bcReadBankPassbookProjection($pdo, $projectionKey, $financialYear, $account, $dateFrom, $dateTo, $category, $page, $limit);
        }
        $projectionLock = bcLedgerProjectionLock($pdo, $projectionKey);
        if (bcLedgerProjectionIsReady($pdo, $projectionKey, $sourceRevision)) {
            $cachedResult = bcReadBankPassbookProjection($pdo, $projectionKey, $financialYear, $account, $dateFrom, $dateTo, $category, $page, $limit);
            bcLedgerProjectionUnlock($pdo, $projectionLock);
            return $cachedResult;
        }
        $pdo->prepare('DELETE FROM billcraft_ledger_entries WHERE projection_key = ?')->execute([$projectionKey]);
        $invoices    = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['id','no','invNo','customer']);
        $payments    = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['payments'], $financialYear);
        $purchases   = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['purchases'], $financialYear);
        $moves       = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['moves'], $financialYear);
        $expenses    = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['expenses'], $financialYear);
        $loans       = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['loans'], $financialYear);
        $payroll     = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['payroll'], $financialYear);
        $bankEntries = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['bankEntries'], $financialYear);
        $gstPayments = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['gstPayments'], $financialYear);
        $incomeTaxPay = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['incomeTaxPayments'], $financialYear);
        $otherEarnings = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['otherEarnings'], $financialYear);
        $losses      = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['losses'], $financialYear);
        $fixedAssets = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['fixedAssets'], $financialYear);
        $tdsEntries  = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['tdsEntries'], $financialYear);
        $journalEntries = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['journalEntries'], $financialYear);
        $opening     = loadRecordTable($pdo, BILLCRAFT_TABLES['openingBalances'], $financialYear)[0] ?? [];

        $openingCash = (float)($opening['cash'] ?? 0);
        $openingBank = (float)($opening['bank'] ?? 0);
        $entryBuffer = [];
        $flushPassbookEntries = static function() use (&$entryBuffer, $pdo, $projectionKey, $financialYear, $sourceRevision): void {
            if (!$entryBuffer) return;
            // Multi-row insert: 500 entries per statement, keeping bind count well
            // below MySQL's prepared-statement placeholder ceiling.
            $tuple = "(?, ?, 'passbook', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $sql = 'INSERT INTO billcraft_ledger_entries (projection_key, financial_year, ledger_kind, source_revision, entry_date, created_at, description, debit, credit, account_name, entry_type, entry_category, payload) VALUES ' . implode(',', array_fill(0, count($entryBuffer), $tuple));
            $params = [];
            foreach ($entryBuffer as $row) {
                array_push($params, $projectionKey, $financialYear, $sourceRevision, ...$row);
            }
            $pdo->prepare($sql)->execute($params);
            $entryBuffer = [];
        };
        $addEntry = static function($date, $desc, $cashAmt, $bankAmt, $type, $category, $createdAt = '', ?string $creator = null) use (&$entryBuffer, $flushPassbookEntries): void {
            $cashAmt = (float)$cashAmt;
            $bankAmt = (float)$bankAmt;
            if (abs($cashAmt) < 0.0001 && abs($bankAmt) < 0.0001) return;
            $acc = abs($bankAmt) > 0.001 ? 'bank' : 'cash';
            $entryBuffer[] = [
                (string)($date ?: '0000-00-00'), (string)($createdAt ?: $date), (string)$desc,
                max(0.0, $cashAmt > 0 ? $cashAmt : ($bankAmt > 0 ? $bankAmt : 0.0)),
                max(0.0, $cashAmt < 0 ? -$cashAmt : ($bankAmt < 0 ? -$bankAmt : 0.0)),
                $acc, (string)$type, (string)$category, $creator,
            ];
            if (count($entryBuffer) >= 500) $flushPassbookEntries();
        };        $isBankMethod = static function($method): bool {
            $mode = strtolower(trim((string)$method));
            return str_contains($mode, 'bank') || str_contains($mode, 'upi') ||
                str_contains($mode, 'neft') || str_contains($mode, 'rtgs') ||
                str_contains($mode, 'cheque') || str_contains($mode, 'imps');
        };

        $invoiceById = [];
        foreach ($invoices as $invoice) $invoiceById[(string)($invoice['id'] ?? '')] = $invoice;
        foreach ($payments as $payment) {
            $invoiceId = (string)($payment['inv'] ?? '');
            $invoice = $invoiceById[$invoiceId] ?? null;
            $amount = max(0.0, (float)($payment['amount'] ?? 0));
            $isBank = $isBankMethod($payment['method'] ?? $payment['mode'] ?? 'cash');
            $label = $invoice
                ? 'Invoice ' . (string)($invoice['no'] ?? $invoice['invNo'] ?? $invoiceId) . ' · ' . (string)($invoice['customer'] ?? $payment['customerName'] ?? 'Customer')
                : 'Payment: ' . (string)($payment['party'] ?? $payment['customerName'] ?? $payment['customer'] ?? 'Customer');
            $addEntry($payment['date'] ?? '', $label, $isBank ? 0 : $amount, $isBank ? $amount : 0, 'payment', 'invoice', $payment['createdAt'] ?? '', $payment['createdBy'] ?? null);
        }

        $purchaseMoveIds = [];
        foreach ($purchases as $purchase) {
            $moveId = (string)($purchase['moveId'] ?? '');
            if ($moveId !== '') $purchaseMoveIds[$moveId] = true;
            $method = $purchase['method'] ?? $purchase['payMode'] ?? 'cash';
            $total = max(0.0, (float)($purchase['total'] ?? $purchase['grandTotal'] ?? 0));
            $paid = array_key_exists('paidAmount', $purchase)
                ? max(0.0, (float)$purchase['paidAmount'])
                : (strtolower((string)$method) === 'credit' ? 0.0 : $total);
            $isBank = $isBankMethod($method);
            $amount = min($total, $paid);
            $addEntry($purchase['date'] ?? '', 'Purchase: ' . (string)($purchase['supplierName'] ?? $purchase['supplier'] ?? ''), $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'purchase', 'purchases', $purchase['createdAt'] ?? '', $purchase['createdBy'] ?? null);
        }
        foreach ($moves as $move) {
            if (($move['type'] ?? '') !== 'Purchase' || isset($purchaseMoveIds[(string)($move['id'] ?? '')])) continue;
            $method = $move['method'] ?? 'cash';
            $base = max(0.0, (float)($move['cost'] ?? ((float)($move['qty'] ?? 0) * (float)($move['buy'] ?? 0))));
            $total = $base * (1 + max(0.0, (float)($move['gst'] ?? 0)) / 100);
            $paid = array_key_exists('paidAmount', $move)
                ? max(0.0, (float)$move['paidAmount'])
                : (strtolower((string)$method) === 'credit' ? 0.0 : $total);
            $isBank = $isBankMethod($method);
            $amount = min($total, $paid);
            $addEntry($move['date'] ?? '', 'Purchase: ' . (string)($move['supplier'] ?? $move['name'] ?? ''), $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'purchase', 'purchases', $move['createdAt'] ?? '', $move['createdBy'] ?? null);
        }
        foreach ($expenses as $expense) {
            $label='Expense: '.(string)($expense['party']??$expense['description']??$expense['desc']??$expense['category']??'');
            if (in_array($expense['category'] ?? '', ['Bank Loan Interest','MSME Late Payment Interest'], true)) {
                $label = $expense['category'] . ' · ' . ($expense['party'] ?? '') . ' · ' . ($expense['note'] ?? '');
            }
            $expensePayments=is_array($expense['payments']??null)?$expense['payments']:[];$paymentStatus=strtolower((string)($expense['paymentStatus']??''));
            if($expensePayments||in_array($paymentStatus,['unpaid','partially paid'],true)){
                foreach($expensePayments as $payment){$amount=max(0.0,(float)($payment['amount']??0));if($amount<=0)continue;$method=$payment['method']??$expense['method']??'Cash';$isBank=$isBankMethod($method);$paymentNote=trim((string)($payment['note']??''));$addEntry($payment['date']??$expense['date']??'', $label.($paymentNote!==''?' · '.$paymentNote:''), $isBank?0:-$amount,$isBank?-$amount:0,'expense','expenses',$payment['createdAt']??$expense['createdAt']??'');}
            }elseif(strtolower((string)($expense['paymentStatus']??''))!=='unpaid'){
                $method=$expense['method']??$expense['payMode']??'cash';$amount=max(0.0,(float)($expense['cashAmount']??$expense['amount']??0));$isBank=$isBankMethod($method);$addEntry($expense['date']??'', $label,$isBank?0:-$amount,$isBank?-$amount:0,'expense','expenses',$expense['createdAt']??'', $expense['createdBy'] ?? null);
            }
        }
        foreach ($gstPayments as $payment) {
            $amount = max(0.0, (float)($payment['amount'] ?? 0));
            $isBank = $isBankMethod($payment['method'] ?? 'Bank Transfer');
            $addEntry($payment['date'] ?? '', 'GST Payment · ' . strtoupper((string)($payment['taxHead'] ?? 'ALL')) . (($payment['note'] ?? '') !== '' ? ' · ' . (string)$payment['note'] : ''), $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'gst', 'tax', $payment['createdAt'] ?? '', $payment['createdBy'] ?? null);
        }
        foreach ($incomeTaxPay as $payment) {
            $amount = max(0.0, (float)($payment['amount'] ?? 0));
            $isBank = $isBankMethod($payment['method'] ?? 'Bank Transfer');
            $addEntry($payment['date'] ?? '', 'Income Tax Payment', $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'tax', 'tax', $payment['createdAt'] ?? '', $payment['createdBy'] ?? null);
        }
        foreach ($tdsEntries as $payment) {
            if (($payment['kind'] ?? '') !== 'payment') continue;
            $amount = max(0.0, (float)($payment['amount'] ?? 0));
            $isBank = $isBankMethod($payment['method'] ?? 'Bank Transfer');
            $addEntry($payment['date'] ?? '', 'TDS Payment', $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'tax', 'tax', $payment['createdAt'] ?? '', $payment['createdBy'] ?? null);
        }
        foreach ($otherEarnings as $income) {
            $amount = max(0.0, (float)($income['amount'] ?? 0));
            $isBank = $isBankMethod($income['method'] ?? 'Cash');
            $addEntry($income['date'] ?? '', 'Other Income: ' . (string)($income['note'] ?? ''), $isBank ? 0 : $amount, $isBank ? $amount : 0, 'income', 'income', $income['createdAt'] ?? '', $income['createdBy'] ?? null);
        }
        foreach ($losses as $loss) {
            $method = trim((string)($loss['method'] ?? 'Non-cash'));
            if ($method === '' || strcasecmp($method, 'Non-cash') === 0 || !empty($loss['stockMoveId'])) continue;
            $amount = max(0.0, (float)($loss['amount'] ?? 0));
            if ($amount <= 0.001) continue;
            $method = (string)($loss['method'] ?? 'Cash');
            $isBank = $isBankMethod($method);
            $desc = 'Loss: ' . (string)($loss['category'] ?? 'Business loss') . (!empty($loss['note']) ? ' · ' . (string)$loss['note'] : '');
            $addEntry($loss['date'] ?? '', $desc, $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'loss', 'loss', $loss['createdAt'] ?? '', $loss['createdBy'] ?? null);
        }
        foreach ($loans as $loan) {
            $direction = strtolower((string)($loan['type'] ?? 'taken'));
            $amount = max(0.0, (float)($loan['amount'] ?? 0));
            $isIncoming = in_array($direction, ['taken', 'received'], true);
            $isBank = $isBankMethod($loan['method'] ?? 'Bank Transfer');
            $loanCategory = $direction === 'supplier-repayment' ? 'suppliers' : 'loans';
            $label = $direction === 'supplier-repayment'
                ? 'Supplier Repayment: ' . (string)($loan['supplier'] ?? $loan['lender'] ?? '')
                : ($isIncoming ? 'Loan Received: ' : 'Loan Repaid: ') . (string)($loan['lender'] ?? $loan['party'] ?? '');
            if ($loanCategory === 'loans' && !empty($loan['method'])) $label .= ' · ' . $loan['method'];
            if (trim((string)($loan['note'] ?? '')) !== '') {
                $label .= ' · ' . trim((string)$loan['note']);
            }
            $signed = $isIncoming ? $amount : -$amount;
            $addEntry($loan['date'] ?? '', $label, $isBank ? 0 : $signed, $isBank ? $signed : 0, $loanCategory === 'suppliers' ? 'supplier' : 'loan', $loanCategory, $loan['createdAt'] ?? '', $loan['createdBy'] ?? null);
        }
        foreach ($payroll as $pay) {
            $amount = max(0.0, (float)($pay['netPay'] ?? $pay['net'] ?? 0));
            $isBank = $isBankMethod($pay['method'] ?? 'Bank Transfer');
            $addEntry($pay['date'] ?? $pay['payDate'] ?? '', 'Payroll: ' . (string)($pay['employeeName'] ?? $pay['employee'] ?? ''), $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'payroll', 'payroll', $pay['createdAt'] ?? '', $pay['createdBy'] ?? null);
        }
        foreach ($fixedAssets as $asset) {
            $acquisitions = is_array($asset['acquisitions'] ?? null) && $asset['acquisitions'] ? $asset['acquisitions'] : [$asset];
            foreach ($acquisitions as $acquisition) {
                if (!is_array($acquisition)) continue;
                $paymentsForAsset = $acquisition['payments'] ?? null;
                if (is_array($paymentsForAsset) && $paymentsForAsset) {
                    foreach ($paymentsForAsset as $payment) {
                        if (!is_array($payment)) continue;
                        $amount = max(0.0, (float)($payment['amount'] ?? 0));
                        $isBank = $isBankMethod($payment['method'] ?? $acquisition['method'] ?? 'Bank Transfer');
                        $addEntry($payment['date'] ?? $acquisition['purchaseDate'] ?? $asset['purchaseDate'] ?? '', 'Fixed Asset: ' . (string)($asset['name'] ?? ''), $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'asset', 'assets', $payment['createdAt'] ?? '', $payment['createdBy'] ?? null);
                    }
                } else {
                    $method = $acquisition['method'] ?? $asset['method'] ?? 'Credit';
                    $amount = array_key_exists('paidAmount', $acquisition)
                        ? max(0.0, (float)$acquisition['paidAmount'])
                        : (strtolower((string)$method) === 'credit' ? 0.0 : max(0.0, (float)($acquisition['cost'] ?? $asset['cost'] ?? 0)));
                    $isBank = $isBankMethod($method);
                    $addEntry($acquisition['purchaseDate'] ?? $asset['purchaseDate'] ?? '', 'Fixed Asset: ' . (string)($asset['name'] ?? ''), $isBank ? 0 : -$amount, $isBank ? -$amount : 0, 'asset', 'assets', $acquisition['createdAt'] ?? $asset['createdAt'] ?? '');
                }
            }
        }
        foreach ($bankEntries as $entry) {
            $isBank = strtolower((string)($entry['account'] ?? 'cash')) === 'bank';
            $amount = max(0.0, (float)($entry['amount'] ?? 0));
            $signed = strtolower((string)($entry['type'] ?? 'debit')) === 'deposit' ? $amount : -$amount;
            $sourceCategory=(string)($entry['category']??'');
            $sourceMap=[
                'supplier-stock-return-refund'=>['purchases','purchase'],
                'customer-return-refund'=>['tax','gst'],
                'employee-pf-epfo-deposit'=>['payroll','payroll'],
                'other-deduction-government-remittance'=>['payroll','payroll'],
            ];
            $sourceMap += array_fill_keys(['invoice','suppliers','purchases','income','payroll','assets','loans','expenses','loss','tax','compliance','manual'],[$sourceCategory,'manual']);
            [$passbookCategory,$passbookType]=$sourceMap[$sourceCategory]??['manual','manual'];
            $description=trim((string)($entry['notes']??$entry['description']??$entry['desc']??'Bank Entry'));
            $addEntry($entry['date'] ?? '', $description, $isBank ? 0 : $signed, $isBank ? $signed : 0, $passbookType, $passbookCategory, $entry['createdAt'] ?? '', $entry['createdBy'] ?? null);
        }
        foreach ($journalEntries as $je) {
            $amt = max(0.0, (float)($je['amount'] ?? 0));
            if ($amt <= 0.001) continue;
            $vType = (string)($je['voucherType'] ?? 'Journal');
            if ($vType === 'Contra') {
                $fromAcc = (string)($je['fromAccount'] ?? 'Cash');
                $toAcc = (string)($je['toAccount'] ?? 'Bank');
                $isFromBank = stripos($fromAcc, 'bank') !== false;
                $isToBank = stripos($toAcc, 'bank') !== false;
                $desc = 'Contra: ' . $fromAcc . ' -> ' . $toAcc . (!empty($je['narration']) ? ' · ' . (string)$je['narration'] : '');
                $addEntry($je['date'] ?? '', $desc, $isFromBank ? 0 : -$amt, $isFromBank ? -$amt : 0, 'contra', 'manual', $je['createdAt'] ?? '', $je['createdBy'] ?? null);
                $addEntry($je['date'] ?? '', $desc, $isToBank ? 0 : $amt, $isToBank ? $amt : 0, 'contra', 'manual', $je['createdAt'] ?? '', $je['createdBy'] ?? null);
            } else {
                $dr = strtolower(trim((string)($je['debitLedger'] ?? '')));
                $cr = strtolower(trim((string)($je['creditLedger'] ?? '')));
                $desc = 'Journal: Dr ' . (string)($je['debitLedger'] ?? '') . ' / Cr ' . (string)($je['creditLedger'] ?? '') . (!empty($je['narration']) ? ' · ' . (string)$je['narration'] : '');
                $cashDelta = 0.0;
                $bankDelta = 0.0;
                if ($dr !== '') {
                    if (str_contains($dr, 'bank')) $bankDelta += $amt;
                    elseif (str_contains($dr, 'cash')) $cashDelta += $amt;
                }
                if ($cr !== '') {
                    if (str_contains($cr, 'bank')) $bankDelta -= $amt;
                    elseif (str_contains($cr, 'cash')) $cashDelta -= $amt;
                }
                if (abs($cashDelta) > 0.001 || abs($bankDelta) > 0.001) {
                    $addEntry($je['date'] ?? '', $desc, $cashDelta, $bankDelta, 'journal', 'manual', $je['createdAt'] ?? '', $je['createdBy'] ?? null);
                }
            }
        }

        $flushPassbookEntries();
        bcLedgerProjectionMarkReady($pdo, $projectionKey, $financialYear, 'passbook', $sourceRevision);
        $result = bcReadBankPassbookProjection($pdo, $projectionKey, $financialYear, $account, $dateFrom, $dateTo, $category, $page, $limit);
        bcLedgerProjectionUnlock($pdo, $projectionLock);
        return $result;
    }

    // ─── SUPPLIER LEDGER / MSME AGING ───────────────────────────────────────
    // ─── INDIA COMPLIANCE / GSTR-1 SUMMARY ───────────────────────────────────
    public static function calculateComplianceSummary(PDO $pdo, string $financialYear, int $ewayPage = 1, int $ewayLimit = 25, string $section = 'full', ?string $start = null, ?string $end = null): array {
        if (!in_array($section, ['full','hub','hsn','eway'], true)) throw new InvalidArgumentException('Invalid compliance section.');
        $ewayOnly = $section === 'eway';
        $hsnOnly = $section === 'hsn';
        $summaryOnly = $section === 'hub';
        $start = is_string($start) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $start) ? $start : null;
        $end = is_string($end) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $end) ? $end : null;
        bcBusinessStep(__FUNCTION__);
        $ewayPage = max(1, $ewayPage);
        $ewayLimit = min(100, max(10, $ewayLimit));
        $revision = bcLedgerProjectionRevision($pdo, $financialYear);
        $rangeTag = ($start !== null || $end !== null) ? ('_' . substr(hash('sha256', ($start ?? '') . '|' . ($end ?? '')), 0, 12)) : '';
        $cacheKey = 'gst_compliance_v4_' . $section . '_' . $ewayPage . '_' . $ewayLimit . $rangeTag;
        $cached = bcReportCacheGet($pdo, $financialYear, $cacheKey, $revision);
        if ($cached !== null) return $cached;
        $lock = bcReportCacheLock($pdo, $financialYear, $cacheKey, $revision);
        try {
        $cached = bcReportCacheGet($pdo, $financialYear, $cacheKey, $revision);
        if ($cached !== null) return $cached;
        $invoiceFields = $ewayOnly ? ['id','no','date','customer','invType','openingBalance','total','grandTotal','ewayBill'] : [
            'id','no','date','customer','gstin','place','isInter','isIgst','igst','invType','openingBalance','rcm',
            'total','grandTotal','taxable','cgst','sgst','ewayBill','items','transportChargeApplied','transportChargeAmount','transportTaxableAmount','transportGstRate','transportCgst','transportSgst','transportIgst'
        ];
        // Keep full-FY invoice reference map for credit/debit notes that reference an earlier month's invoice.
        $invoices = new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, $invoiceFields);
        $creditNotes = $ewayOnly ? [] : new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['creditNotes'], $financialYear, [
            'id','no','date','customer','gstin','place','isIgst','igst','gstAmt','taxable','cgst','sgst',
            'total','gstRate','type','origInv','origInvId','supplierId','supplierName'
        ], $start, $end);
        $products = $ewayOnly ? [] : loadRecordTableFields($pdo, BILLCRAFT_TABLES['products'], $financialYear, ['id','name','hsn','unit']);
        $settings = loadRecordTableFields($pdo, BILLCRAFT_TABLES['settings'], $financialYear, ['company'])[0] ?? [];
        $company = is_array($settings['company'] ?? null) ? $settings['company'] : [];
        $companyState = trim((string)($company['code'] ?? ''));
        if ($companyState === '') $companyState = substr(trim((string)($company['gstin'] ?? '')), 0, 2);
        if (preg_match('/\A\d\z/', $companyState)) $companyState = '0' . $companyState;
        if (!preg_match('/\A(?:0[1-9]|[1-3]\d)\z/', $companyState) || (int)$companyState > 38) {
            $companyState = '';
        }
        $productMap = [];
        foreach ($products as $product) $productMap[(string)($product['id'] ?? '')] = $product;

        $b2b = [];
        $b2cl = [];
        $b2csMap = [];
        $b2csInvSets = [];
        $cdnr = [];
        $cdnur = [];
        $hsnMap = [];
        $invoiceByRef = [];
        $highValueRows = [];
        $totalTurnover = 0.0;
        $exemptSupplyTotal = 0.0;
        $billOfSupplyCount = 0;
        $b2bInvoiceCount = $b2cInvoiceCount = 0;
        $registeredNotes = $otherNotes = 0;
        $missingEwayCount = 0;
        $recordedEwayCount = 0;
        $b2bMissingHsnCount = 0;
        $netOutputGst = 0.0;
        $stateWarnings = $companyState === '' ? ['Company GST state is missing or invalid. Recorded invoice tax heads were used.'] : [];
        $addB2csBucket = static function (string $pos, bool $inter, float $rateVal, float $taxableAmt, float $cgstAmt, float $sgstAmt, float $igstAmt, float $totalAmt, string $invKey = '') use (&$b2csMap, &$b2csInvSets): void {
            $supplyType = $inter ? 'Inter-state' : 'Intra-state';
            $cleanRate = round(max(0.0, $rateVal), 2);
            $rateKey = number_format($cleanRate, 2, '.', '');
            $key = $pos . '|' . $supplyType . '|' . $rateKey;
            if (!isset($b2csMap[$key])) {
                $b2csMap[$key] = ['place'=>$pos,'supplyType'=>$supplyType,'rate'=>$cleanRate,'count'=>0,'taxable'=>0.0,'cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'total'=>0.0];
            }
            if ($invKey !== '') $b2csInvSets[$key][$invKey] = true;
            $b2csMap[$key]['taxable'] += $taxableAmt;
            $b2csMap[$key]['cgst'] += $cgstAmt;
            $b2csMap[$key]['sgst'] += $sgstAmt;
            $b2csMap[$key]['igst'] += $igstAmt;
            $b2csMap[$key]['total'] += $totalAmt;
        };

        $recordEway = static function(array $invoice, float $total) use (&$missingEwayCount, &$recordedEwayCount, &$highValueRows, $summaryOnly): void {
            if ($total > 50000.0) {
                $eway = trim((string)($invoice['ewayBill'] ?? ''));
                if ($eway === '') $missingEwayCount++; else $recordedEwayCount++;
                if (!$summaryOnly) $highValueRows[] = [
                    'id'=>(string)($invoice['id'] ?? ''), 'no'=>(string)($invoice['no'] ?? ''),
                    'date'=>(string)($invoice['date'] ?? ''), 'customer'=>(string)($invoice['customer'] ?? ''),
                    'total'=>$total, 'ewayBill'=>$eway,
                ];
            }
        };
        foreach ($invoices as $invoice) {
            if (!$ewayOnly) {
                $invoiceReference = array_intersect_key($invoice, array_flip(['no','customer','gstin','place','isIgst','isInter','total','grandTotal','date','invType']));
                $invoiceByRef[(string)($invoice['id'] ?? '')] = $invoiceReference;
                $invoiceByRef[strtolower(trim((string)($invoice['no'] ?? '')))] = $invoiceReference;
            }
            if (!empty($invoice['openingBalance']) || ($invoice['invType'] ?? '') === 'Proforma Invoice') continue;
            $invDateCheck = (string)($invoice['date'] ?? '');
            if (($start !== null && $invDateCheck < $start) || ($end !== null && $invDateCheck > $end)) continue;
            // Bill of Supply represents exempt/nil-rated supplies (GSTR-3B 3.1(c) / GSTR-1 Table 8).
            if (strcasecmp(trim((string)($invoice['invType'] ?? '')), 'Bill of Supply') === 0) {
                $bosItems = is_array($invoice['items'] ?? null) ? $invoice['items'] : [];
                $bosAmt = 0.0;
                if ($bosItems) {
                    foreach ($bosItems as $bItem) {
                        if (!is_array($bItem)) continue;
                        $bQty = max(0.0, (float)($bItem['net'] ?? ((float)($bItem['qty'] ?? 0) - (float)($bItem['ret'] ?? 0))));
                        $bRate = max(0.0, (float)($bItem['rate'] ?? $bItem['price'] ?? 0));
                        $bDisc = min(100.0, max(0.0, (float)($bItem['disc'] ?? 0)));
                        $bosAmt += round((float)($bItem['taxable'] ?? ($bQty * $bRate * (1 - $bDisc / 100))), 2);
                    }
                    if (($invoice['transportChargeApplied'] ?? '') === 'Yes' && (float)($invoice['transportChargeAmount'] ?? 0) > 0) {
                        $bosAmt += round((float)($invoice['transportTaxableAmount'] ?? $invoice['transportChargeAmount']), 2);
                    }
                } else {
                    $bosAmt = (float)($invoice['taxable'] ?? $invoice['total'] ?? $invoice['grandTotal'] ?? 0);
                }
                $bosAmt = round(max(0.0, $bosAmt), 2);
                $recordEway($invoice, $bosAmt);
                $exemptSupplyTotal += $bosAmt;
                $billOfSupplyCount++;
                continue;
            }
            // Legacy invoices without a stored total still need the original line tax fallback.
            if ($ewayOnly && (isset($invoice['total']) || isset($invoice['grandTotal']))) {
                $recordEway($invoice, round((float)($invoice['total'] ?? $invoice['grandTotal']), 2));
                continue;
            }
            if ($ewayOnly) {
                $invoice += loadRecordById($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, (string)$invoice['id']) ?? [];
            }
            $items = is_array($invoice['items'] ?? null) ? $invoice['items'] : [];
            $itemTaxable = $itemCgst = $itemSgst = $itemIgst = 0.0;
            $b2csLineParts = [];
            $placeRaw = trim((string)($invoice['place'] ?? ''));
            $place = preg_match('/\A(\d{2})(?:\b|$)/', $placeRaw, $placeMatch) ? $placeMatch[1] : '';
            $invoiceGstin = strtoupper(trim((string)($invoice['gstin'] ?? '')));
            $buyerStateValid = false;
            if ($invoiceGstin !== '') {
                if (preg_match('/\A(\d{2})[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]\z/', $invoiceGstin, $buyerStateMatch)
                    && (int)$buyerStateMatch[1] >= 1 && (int)$buyerStateMatch[1] <= 38) {
                    $buyerStateValid = true;
                    if ($place !== '' && $place !== $buyerStateMatch[1]) {
                        $stateWarnings[] = 'Invoice ' . (string)($invoice['no'] ?? '') . ': place of supply differs from the buyer GSTIN state; GSTIN state was used.';
                    }
                    $place = $buyerStateMatch[1];
                } else {
                    $stateWarnings[] = 'Invoice ' . (string)($invoice['no'] ?? '') . ': buyer GSTIN state could not be validated.';
                }
            } elseif ($place === '') {
                $stateWarnings[] = 'Invoice ' . (string)($invoice['no'] ?? '') . ': delivery/place-of-supply state is missing or invalid.';
            }
            $supplyStateValid = $buyerStateValid || (preg_match('/\A(?:0[1-9]|[1-3]\d)\z/', $place) && (int)$place <= 38);
            $isInter = $supplyStateValid && $companyState !== ''
                ? $place !== $companyState
                : (array_key_exists('isInter', $invoice)
                ? (bool)$invoice['isInter']
                : (!empty($invoice['isIgst']) || (float)($invoice['igst'] ?? 0) > 0));

            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $qty = max(0.0, (float)($item['net'] ?? ((float)($item['qty'] ?? 0) - (float)($item['ret'] ?? 0))));
                $rate = max(0.0, (float)($item['rate'] ?? $item['price'] ?? 0));
                $discount = min(100.0, max(0.0, (float)($item['disc'] ?? 0)));
                $taxable = round((float)($item['taxable'] ?? ($qty * $rate * (1 - $discount / 100))), 2);
                $gstRate = max(0.0, (float)($item['gst'] ?? $item['gstRate'] ?? 0));
                [$fbCgstP, $fbSgstP, $fbIgstP] = InvoiceMath::splitTax((int)round($taxable * 100), $gstRate, $isInter);
                $fallbackCgst = $fbCgstP / 100.0;
                $fallbackSgst = $fbSgstP / 100.0;
                $fallbackIgst = $fbIgstP / 100.0;
                $cgst = array_key_exists('cgstAmount', $item) ? (float)$item['cgstAmount'] : $fallbackCgst;
                $sgst = array_key_exists('sgstAmount', $item) ? (float)$item['sgstAmount'] : $fallbackSgst;
                $igst = array_key_exists('igstAmount', $item) ? (float)$item['igstAmount'] : $fallbackIgst;
                $itemTaxable += $taxable;
                $itemCgst += $cgst;
                $itemSgst += $sgst;
                $itemIgst += $igst;
                $b2csLineParts[] = [$gstRate, $taxable, $cgst, $sgst, $igst, $taxable + $cgst + $sgst + $igst];

                if ($ewayOnly) continue;
                $pid = (string)($item['pid'] ?? $item['productId'] ?? '');
                $product = $productMap[$pid] ?? [];
                $hsn = trim((string)($item['hsn'] ?? $product['hsn'] ?? ''));
                $hsnDigits = (string)preg_replace('/\D/', '', $hsn);
                $isB2bInv = strtoupper(trim((string)($invoice['gstin'] ?? ''))) !== '';
                if ($isB2bInv && strlen($hsnDigits) < 4) {
                    $b2bMissingHsnCount++;
                }
                if (strlen($hsnDigits) < 6) {
                    $missingSixDigitHsnCount = ($missingSixDigitHsnCount ?? 0) + 1;
                }
                $description = trim((string)($item['name'] ?? $product['name'] ?? 'Goods / Services'));
                $unit = trim((string)($item['unit'] ?? $product['unit'] ?? 'OTH')) ?: 'OTH';
                $hsnKey = implode('|', [$hsn, $description, $unit, (string)$gstRate]);
                if ($summaryOnly) { $hsnMap[$hsnKey] = true; continue; }
                if (!isset($hsnMap[$hsnKey])) {
                    $hsnMap[$hsnKey] = ['hsn'=>$hsn ?: '—','desc'=>$description,'unit'=>$unit,'gstRate'=>$gstRate,'qty'=>0.0,'taxable'=>0.0,'cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'total'=>0.0];
                }
                $hsnMap[$hsnKey]['qty'] += $qty;
                $hsnMap[$hsnKey]['taxable'] += $taxable;
                $hsnMap[$hsnKey]['cgst'] += $cgst;
                $hsnMap[$hsnKey]['sgst'] += $sgst;
                $hsnMap[$hsnKey]['igst'] += $igst;
                $hsnMap[$hsnKey]['total'] += $taxable + $cgst + $sgst + $igst;
            }

            if (!$ewayOnly && ($invoice['transportChargeApplied'] ?? '') === 'Yes' && (float)($invoice['transportChargeAmount'] ?? 0) > 0) {
                $trTax = round((float)($invoice['transportTaxableAmount'] ?? $invoice['transportChargeAmount']), 2);
                $trRate = max(0.0, (float)($invoice['transportGstRate'] ?? 0));
                [$trCgstP, $trSgstP, $trIgstP] = InvoiceMath::splitTax((int)round($trTax * 100), $trRate, $isInter);
                $trCgst = round((float)($invoice['transportCgst'] ?? ($trCgstP / 100.0)), 2);
                $trSgst = round((float)($invoice['transportSgst'] ?? ($trSgstP / 100.0)), 2);
                $trIgst = round((float)($invoice['transportIgst'] ?? ($trIgstP / 100.0)), 2);
                $b2csLineParts[] = [$trRate, $trTax, $trCgst, $trSgst, $trIgst, $trTax + $trCgst + $trSgst + $trIgst];
                $trKey = implode('|', ['9965', 'Freight / Transport Charges', 'OTH', (string)$trRate]);
                if ($summaryOnly) {
                    $hsnMap[$trKey] = true;
                } else {
                    if (!isset($hsnMap[$trKey])) {
                        $hsnMap[$trKey] = ['hsn'=>'9965','desc'=>'Freight / Transport Charges','unit'=>'OTH','gstRate'=>$trRate,'qty'=>0.0,'taxable'=>0.0,'cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'total'=>0.0];
                    }
                    $hsnMap[$trKey]['qty'] += 1.0;
                    $hsnMap[$trKey]['taxable'] += $trTax;
                    $hsnMap[$trKey]['cgst'] += $trCgst;
                    $hsnMap[$trKey]['sgst'] += $trSgst;
                    $hsnMap[$trKey]['igst'] += $trIgst;
                    $hsnMap[$trKey]['total'] += $trTax + $trCgst + $trSgst + $trIgst;
                }
            }
            if ($hsnOnly) continue;
            $taxable = round((float)($invoice['taxable'] ?? $itemTaxable), 2);
            $cgst = round((float)($invoice['cgst'] ?? $itemCgst), 2);
            $sgst = round((float)($invoice['sgst'] ?? $itemSgst), 2);
            $igst = round((float)($invoice['igst'] ?? $itemIgst), 2);
            $total = round((float)($invoice['total'] ?? $invoice['grandTotal'] ?? ($taxable + $cgst + $sgst + $igst)), 2);
            $recordEway($invoice, $total);
            if ($ewayOnly) continue;
            $isRcmInv = strcasecmp(trim((string)($invoice['rcm'] ?? '')), 'Yes') === 0;
            if (!$isRcmInv) $netOutputGst += $cgst + $sgst + $igst;
            $totalTurnover += $taxable;
            $gstin = strtoupper(trim((string)($invoice['gstin'] ?? '')));
            if ($summaryOnly) {
                if ($gstin !== '') $b2bInvoiceCount++; else $b2cInvoiceCount++;
                continue;
            }
            $row = [
                'id'=>(string)($invoice['id'] ?? ''), 'no'=>(string)($invoice['no'] ?? ''),
                'date'=>(string)($invoice['date'] ?? ''), 'customer'=>(string)($invoice['customer'] ?? ''),
                'gstin'=>$gstin, 'place'=>$place, 'taxable'=>$taxable,
                'cgst'=>$cgst, 'sgst'=>$sgst, 'igst'=>$igst, 'total'=>$total,
                'rcm'=>$isRcmInv ? 'Y' : 'N'
            ];
            if ($gstin !== '') {
                $b2b[] = $row;
            } else {
                $b2cInvoiceCount++;
                // Notification No. 12/2024-CT reduced GSTR-1 B2CL threshold from Rs 2.5L to Rs 1.0L w.e.f. 2024-08-01.
                $invDate = (string)($invoice['date'] ?? '');
                $b2clLimit = ($invDate !== '' && $invDate < '2024-08-01') ? 250000.0 : 100000.0;
                if ($isInter && $total > $b2clLimit) {
                    $b2cl[] = $row;
                } else {
                    $invKey = (string)($invoice['id'] ?? $invoice['no'] ?? '');
                    if ($b2csLineParts) {
                        foreach ($b2csLineParts as [$partRate, $partTax, $partCgst, $partSgst, $partIgst, $partTot]) {
                            $addB2csBucket($place, $isInter, $partRate, $partTax, $partCgst, $partSgst, $partIgst, $partTot, $invKey);
                        }
                    } else {
                        $legacyRate = $taxable > 0.005 ? round(($cgst + $sgst + $igst) * 100 / $taxable, 2) : 0.0;
                        $addB2csBucket($place, $isInter, $legacyRate, $taxable, $cgst, $sgst, $igst, $total, $invKey);
                    }
                }
            }


        }

        foreach ($creditNotes as $note) {
            if (!empty($note['supplierId']) || !empty($note['supplierName'])) continue;
            $noteDateCheck = (string)($note['date'] ?? '');
            if (($start !== null && $noteDateCheck < $start) || ($end !== null && $noteDateCheck > $end)) continue;
            $original = $invoiceByRef[(string)($note['origInvId'] ?? '')]
                ?? $invoiceByRef[strtolower(trim((string)($note['origInv'] ?? '')))]
                ?? [];
            $gstin = strtoupper(trim((string)($note['gstin'] ?? $original['gstin'] ?? '')));
            $placeRaw = trim((string)($note['place'] ?? $original['place'] ?? ''));
            $place = preg_match('/\A\d{2}/', $placeRaw, $placeMatch)
                ? $placeMatch[0]
                : ($placeRaw !== '' ? $placeRaw : $companyState);
            $taxable = round(abs((float)($note['taxable'] ?? 0)), 2);
            $cgst = round(abs((float)($note['cgst'] ?? 0)), 2);
            $sgst = round(abs((float)($note['sgst'] ?? 0)), 2);
            $igst = round(abs((float)($note['igst'] ?? 0)), 2);
            $gst = round((float)($note['gstAmt'] ?? ($cgst + $sgst + $igst)), 2);
            $noteIsInter = array_key_exists('isInter', $original)
                ? (bool)$original['isInter']
                : ((preg_match('/\A(?:0[1-9]|[1-3]\d)\z/', $place) && (int)$place <= 38 && $companyState !== '')
                    ? $place !== $companyState
                    : (!empty($note['isIgst']) || !empty($original['isIgst']) || $igst > 0.005));
            $noteRate = max(0.0, (float)($note['gstRate'] ?? 0));
            if ($noteRate <= 0.0 && $taxable > 0.005 && $gst > 0.005) {
                $noteRate = round($gst * 100 / $taxable, 2);
            }
            if ($gst <= 0.0 && $taxable > 0.0 && $noteRate > 0.0) {
                [$noteCp, $noteSp, $noteIp] = InvoiceMath::splitTax((int)round($taxable * 100), $noteRate, $noteIsInter);
                $cgst = $noteCp / 100.0;
                $sgst = $noteSp / 100.0;
                $igst = $noteIp / 100.0;
                $gst = round($cgst + $sgst + $igst, 2);
            }
            $sign = strcasecmp(trim((string)($note['type'] ?? '')), 'Debit Note') === 0 ? 1.0 : -1.0;
            $row = [
                'id'=>(string)($note['id'] ?? ''), 'no'=>(string)($note['no'] ?? ''),
                'date'=>(string)($note['date'] ?? ''),
                'customer'=>(string)($note['customer'] ?? $original['customer'] ?? ''),
                'gstin'=>$gstin, 'place'=>$place,
                'origInv'=>(string)($note['origInv'] ?? $original['no'] ?? ''),
                'rate'=>round($noteRate, 2),
                'isInter'=>$noteIsInter,
                'taxable'=>round($sign * $taxable, 2), 'cgst'=>round($sign * $cgst, 2),
                'sgst'=>round($sign * $sgst, 2), 'igst'=>round($sign * $igst, 2),
                'total'=>round($sign * ($taxable + $gst), 2),
                'type'=>(string)($note['type'] ?? 'Credit Note')
            ];
            $netOutputGst += $sign * $gst;
            // Per GST Portal GSTR-1 rules, small unregistered B2C notes net into Table 7 (B2CS); only B2CL notes go to Table 9B (CDNUR).
            $refDate = (string)($original['date'] ?? $noteDateCheck);
            $noteB2clLimit = ($refDate !== '' && $refDate < '2024-08-01') ? 250000.0 : 100000.0;
            $origTotal = !empty($original)
                ? round((float)($original['total'] ?? $original['grandTotal'] ?? 0), 2)
                : round($taxable + $gst, 2);
            $isB2clNote = $gstin === '' && $noteIsInter && $origTotal > $noteB2clLimit;
            if ($summaryOnly) {
                if ($gstin !== '') $registeredNotes++;
                elseif ($isB2clNote) $otherNotes++;
            } elseif (!$hsnOnly) {
                if ($gstin !== '') $cdnr[] = $row;
                elseif ($isB2clNote) $cdnur[] = $row;
                else $addB2csBucket($place, $noteIsInter, $noteRate, $sign * $taxable, $sign * $cgst, $sign * $sgst, $sign * $igst, $sign * ($taxable + $gst));
            }
            $noteHsn = trim((string)($note['hsn'] ?? ''));
            $noteKey = implode('|', [$noteHsn ?: 'CN/DN', $noteHsn ? 'Goods / Services (Credit/Debit Note)' : 'Credit / Debit Note Adjustment', 'OTH', (string)$noteRate]);
            if ($summaryOnly) { $hsnMap[$noteKey] = true; continue; }
            if (!isset($hsnMap[$noteKey])) {
                $hsnMap[$noteKey] = ['hsn'=>$noteHsn ?: '—','desc'=>($noteHsn ? 'Goods / Services (Note)' : 'Credit / Debit Note Adjustment'),'unit'=>'OTH','gstRate'=>$noteRate,'qty'=>0.0,'taxable'=>0.0,'cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'total'=>0.0];
            }
            $hsnMap[$noteKey]['qty'] += $sign * max(0.0, (float)($note['returnQty'] ?? 0));
            $hsnMap[$noteKey]['taxable'] += $sign * $taxable;
            $hsnMap[$noteKey]['cgst'] += $sign * $cgst;
            $hsnMap[$noteKey]['sgst'] += $sign * $sgst;
            $hsnMap[$noteKey]['igst'] += $sign * $igst;
            $hsnMap[$noteKey]['total'] += $sign * ($taxable + $gst);
        }

        if (!$summaryOnly) foreach ($hsnMap as &$hsnRow) {
            foreach (['qty','taxable','cgst','sgst','igst','total'] as $field) $hsnRow[$field] = round((float)$hsnRow[$field], 3);
        }
        unset($hsnRow);
        foreach ($b2csMap as $bKey => &$b2csRow) {
            $b2csRow['count'] = count($b2csInvSets[$bKey] ?? []);
            foreach (['taxable','cgst','sgst','igst','total'] as $field) $b2csRow[$field] = round((float)$b2csRow[$field], 2);
        }
        unset($b2csRow);
        usort($b2csMap, static fn($a, $b) => [$a['place'], $a['supplyType'], $a['rate']] <=> [$b['place'], $b['supplyType'], $b['rate']]);

        if (!$summaryOnly && !$ewayOnly) usort($hsnMap, static fn($a, $b) => strcmp((string)$a['hsn'], (string)$b['hsn']));
        if ($hsnOnly) {
            $result = ['hsnSummary'=>array_values($hsnMap)];
            bcReportCachePut($pdo, $financialYear, $cacheKey, $revision, $result);
            return $result;
        }
        usort($highValueRows, static fn($a,$b) => [$b['date'],$b['id']] <=> [$a['date'],$a['id']]);
        $highValuePage = bcPaginateReportRows($highValueRows, $ewayPage, $ewayLimit);
        $highValueCount = $highValuePage['total'];
        $totalPages = $highValuePage['totalPages'];
        $ewayPage = $highValuePage['page'];
        $pagedHighValue = $highValuePage['rows'];
        if ($ewayOnly) {
            $result = ['highValueInvoices'=>$pagedHighValue, 'highValueCount'=>$highValueCount,
                'missingEwayCount'=>$missingEwayCount, 'recordedEwayCount'=>$recordedEwayCount,
                'ewayPage'=>$ewayPage, 'ewayPageSize'=>$ewayLimit, 'ewayTotalPages'=>$totalPages];
            bcReportCachePut($pdo, $financialYear, $cacheKey, $revision, $result);
            return $result;
        }
        $b2cs = array_values($b2csMap);

        if ($totalTurnover > 50000000.0 && ($missingSixDigitHsnCount ?? 0) > 0) {
            $stateWarnings[] = "Notification 78/2020-CT (Turnover > Rs 5 Cr): {$missingSixDigitHsnCount} B2B/B2C invoice line(s) require mandatory 6-digit HSN/SAC codes.";
        } elseif ($b2bMissingHsnCount > 0) {
            $stateWarnings[] = "Notification 78/2020-CT: {$b2bMissingHsnCount} B2B invoice line(s) are missing mandatory 4-digit HSN/SAC codes.";
        }

        // Section 269ST: cash receipts >= Rs 2,00,000 per single transaction, per invoice, or aggregate per person per day
        $sec269stAlerts = [];
        $cashByInvoice = [];
        $cashByPersonDay = [];
        $paymentRows = new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['payments'], $financialYear, ['id','date','inv','invoiceNo','customerName','amount','method']);
        foreach ($paymentRows as $pmt) {
            $method = strtolower(trim((string)($pmt['method'] ?? '')));
            if (!str_contains($method, 'cash')) continue;
            $amt = round((float)($pmt['amount'] ?? 0), 2);
            if ($amt <= 0) continue;
            $custName = trim((string)($pmt['customerName'] ?? 'Customer')) ?: 'Customer';
            $pDate = (string)($pmt['date'] ?? '');
            $personDayKey = strtolower($custName) . '|' . $pDate;
            if (!isset($cashByPersonDay[$personDayKey])) {
                $cashByPersonDay[$personDayKey] = ['party'=>$custName, 'date'=>$pDate, 'amount'=>0.0, 'refs'=>[]];
            }
            $cashByPersonDay[$personDayKey]['amount'] += $amt;
            $cashByPersonDay[$personDayKey]['refs'][] = (string)($pmt['invoiceNo'] ?? $pmt['inv'] ?? $pmt['id'] ?? '');
            $invId = (string)($pmt['inv'] ?? $pmt['id'] ?? '');
            if ($invId !== '') {
                if (!isset($cashByInvoice[$invId])) {
                    $cashByInvoice[$invId] = ['invoiceNo'=>(string)($pmt['invoiceNo']??$invId),'customer'=>$custName,'date'=>$pDate,'amount'=>0.0];
                }
                $cashByInvoice[$invId]['amount'] += $amt;
            }
        }
        $flagged269Keys = [];
        foreach ($cashByPersonDay as $pdKey => $pdAgg) {
            if ($pdAgg['amount'] >= 200000.0) {
                $flagged269Keys[$pdKey] = true;
                $refLabel = implode(', ', array_slice(array_unique(array_filter($pdAgg['refs'])), 0, 3)) ?: 'Same-day cash aggregate';
                $sec269stAlerts[] = ['ref'=>$refLabel,'party'=>$pdAgg['party'],'date'=>$pdAgg['date'],'amount'=>round($pdAgg['amount'], 2),'rule'=>'Per-person per-day >= Rs 2L'];
            }
        }
        foreach ($cashByInvoice as $invRef => $cashAgg) {
            $pdKey = strtolower($cashAgg['customer']) . '|' . $cashAgg['date'];
            if ($cashAgg['amount'] >= 200000.0 && empty($flagged269Keys[$pdKey])) {
                $sec269stAlerts[] = ['ref'=>$cashAgg['invoiceNo'] ?: $invRef,'party'=>$cashAgg['customer'],'date'=>$cashAgg['date'],'amount'=>round($cashAgg['amount'], 2),'rule'=>'Per-invoice >= Rs 2L'];
            }
        }

        // Section 40A(3): aggregate cash payments per person per day > Rs 10,000 (Rs 35,000 for goods carriage/freight)
        $sec40a3Alerts = [];
        $sec40a3DisallowedTotal = 0.0;
        $cashOutByPayeeDay = [];
        $addCashOut = static function (string $type, string $party, string $category, string $date, float $amt) use (&$cashOutByPayeeDay): void {
            if ($amt <= 0.0) return;
            $cleanParty = trim($party) ?: 'Vendor';
            $key = strtolower($cleanParty) . '|' . $date;
            $isCarriage = (bool)preg_match('/freight|transport|carriage|lorry|truck|gta/i', $category . ' ' . $cleanParty);
            if (!isset($cashOutByPayeeDay[$key])) {
                $cashOutByPayeeDay[$key] = ['type'=>$type,'party'=>$cleanParty,'category'=>$category,'date'=>$date,'amount'=>0.0,'allCarriage'=>$isCarriage];
            } else {
                $cashOutByPayeeDay[$key]['allCarriage'] = $cashOutByPayeeDay[$key]['allCarriage'] && $isCarriage;
            }
            $cashOutByPayeeDay[$key]['amount'] += $amt;
        };
        $expenseRows = new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, ['id','date','party','category','amount','paidAmount','method','payments']);
        foreach ($expenseRows as $exp) {
            $pmtList = is_array($exp['payments'] ?? null) ? $exp['payments'] : [];
            if ($pmtList) {
                foreach ($pmtList as $ep) {
                    if (!is_array($ep) || !str_contains(strtolower((string)($ep['method'] ?? '')), 'cash')) continue;
                    $addCashOut('Expense', (string)($exp['party']??'Vendor'), (string)($exp['category']??'Expense'), (string)($ep['date'] ?? $exp['date'] ?? ''), (float)($ep['amount'] ?? 0));
                }
            } elseif (str_contains(strtolower((string)($exp['method'] ?? '')), 'cash')) {
                $addCashOut('Expense', (string)($exp['party']??'Vendor'), (string)($exp['category']??'Expense'), (string)($exp['date']??''), (float)($exp['amount'] ?? 0));
            }
        }
        $purchaseRows = new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['purchases'], $financialYear, ['id','date','supplier','billNo','paidAmount','method']);
        foreach ($purchaseRows as $pur) {
            if (str_contains(strtolower((string)($pur['method'] ?? '')), 'cash')) {
                $addCashOut('Purchase', (string)($pur['supplier']??'Supplier'), (string)($pur['billNo']??'Purchase'), (string)($pur['date']??''), (float)($pur['paidAmount'] ?? 0));
            }
        }
        foreach ($cashOutByPayeeDay as $agg) {
            $limit40a3 = $agg['allCarriage'] ? 35000.0 : 10000.0;
            if ($agg['amount'] > $limit40a3) {
                $cashAmt = round($agg['amount'], 2);
                $sec40a3DisallowedTotal += $cashAmt;
                $sec40a3Alerts[] = ['type'=>$agg['type'],'party'=>$agg['party'],'category'=>$agg['category'],'date'=>$agg['date'],'amount'=>$cashAmt,'limit'=>$limit40a3];
            }
        }

        $result = $summaryOnly ? [
            'b2bCount'=>$b2bInvoiceCount, 'b2cCount'=>$b2cInvoiceCount,
            'cdnrCount'=>$registeredNotes, 'cdnurCount'=>$otherNotes, 'hsnCount'=>count($hsnMap),
            'netOutputGst'=>round($netOutputGst, 2), 'totalTurnover'=>round($totalTurnover, 2),
            'exemptSupplyTotal'=>round($exemptSupplyTotal, 2), 'billOfSupplyCount'=>$billOfSupplyCount,
            'missingEwayCount'=>$missingEwayCount, 'recordedEwayCount'=>$recordedEwayCount,
            'b2bMissingHsnCount'=>$b2bMissingHsnCount, 'stateWarnings'=>array_values(array_unique($stateWarnings)),
            'sec269stCount'=>count($sec269stAlerts), 'sec40a3Count'=>count($sec40a3Alerts),
            'sec40a3DisallowedTotal'=>round($sec40a3DisallowedTotal, 2)
        ] : [
            'b2b'=>$b2b, 'b2cl'=>$b2cl, 'b2cs'=>$b2cs, 'cdnr'=>$cdnr, 'cdnur'=>$cdnur,
            'creditNotes'=>array_merge($cdnr, $cdnur), 'netOutputGst'=>round($netOutputGst, 2),
            'exemptSupplyTotal'=>round($exemptSupplyTotal, 2), 'billOfSupplyCount'=>$billOfSupplyCount,
            'hsnSummary'=>array_values($hsnMap),
            'b2bCount'=>count($b2b), 'b2cCount'=>$b2cInvoiceCount,
            'b2clThresholdApplied'=>'100000 (from 2024-08-01 per Notif. 12/2024-CT)',
            'b2bMissingHsnCount'=>$b2bMissingHsnCount,
            'totalTurnover'=>round($totalTurnover, 2),
            'highValueInvoices'=>$pagedHighValue, 'highValueCount'=>$highValueCount,
            'missingEwayCount'=>$missingEwayCount, 'recordedEwayCount'=>$recordedEwayCount, 'stateWarnings'=>array_values(array_unique($stateWarnings)),
            'sec269stAlerts'=>array_slice($sec269stAlerts, 0, 25), 'sec269stCount'=>count($sec269stAlerts),
            'sec40a3Alerts'=>array_slice($sec40a3Alerts, 0, 25), 'sec40a3Count'=>count($sec40a3Alerts),
            'sec40a3DisallowedTotal'=>round($sec40a3DisallowedTotal, 2),
            'ewayPage'=>$ewayPage, 'ewayPageSize'=>$ewayLimit, 'ewayTotalPages'=>$totalPages
        ];
        bcReportCachePut($pdo, $financialYear, $cacheKey, $revision, $result);
        return $result;
        } finally {
            bcReportCacheUnlock($pdo, $lock);
        }
    }

    public static function normalizedMsmeRules(array $settings): array {
        $raw = is_array($settings['msmeRules'] ?? null) ? $settings['msmeRules'] : [];
        $rules = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) continue;
            $id = trim((string)($entry['id'] ?? ''));
            $rbiRate = round((float)($entry['rbiRate'] ?? 0), 4);
            $effectiveFrom = trim((string)($entry['effectiveFrom'] ?? ''));
            if ($id === '' || $rbiRate <= 0 || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $effectiveFrom)) continue;
            $creditDays = max(1, min(45, (int)($entry['creditDays'] ?? 15)));
            $targetType = strtolower(trim((string)($entry['targetType'] ?? 'customer')));
            if (!in_array($targetType, ['supplier', 'customer'], true)) $targetType = 'customer';
            $rules[] = [
                'id' => $id,
                'targetType' => $targetType,
                'title' => trim((string)($entry['title'] ?? 'MSMED Act Sec 15/16 RBI Rule')) ?: 'MSMED Act Sec 15/16 RBI Rule',
                'rbiRate' => $rbiRate,
                'multiplier' => 3,
                'effectiveRate' => round($rbiRate * 3, 2),
                'creditDays' => $creditDays,
                'effectiveFrom' => $effectiveFrom,
                'applyToInvoices' => array_key_exists('applyToInvoices', $entry) ? (bool)$entry['applyToInvoices'] : true,
                'verified' => (bool)($entry['verified'] ?? false),
                'verifiedAt' => isset($entry['verifiedAt']) && is_string($entry['verifiedAt']) ? $entry['verifiedAt'] : null,
                'createdAt' => (string)($entry['createdAt'] ?? ''),
                'updatedAt' => (string)($entry['updatedAt'] ?? ''),
            ];
        }
        usort($rules, static fn(array $a, array $b): int => strcmp($a['effectiveFrom'], $b['effectiveFrom']) ?: strcmp($a['createdAt'], $b['createdAt']));
        return $rules;
    }

    public static function verifiedMsmeRules(array $settings, string $targetType = 'all', bool $forInvoicesOnly = false): array {
        return array_values(array_filter(
            self::normalizedMsmeRules($settings),
            static function (array $rule) use ($targetType, $forInvoicesOnly): bool {
                if (empty($rule['verified'])) return false;
                if ($targetType !== 'all' && ($rule['targetType'] ?? 'customer') !== $targetType) return false;
                if ($forInvoicesOnly && empty($rule['applyToInvoices'])) return false;
                return true;
            }
        ));
    }

    public static function estimateMsmeInterest(float $principal, DateTimeImmutable $due, DateTimeImmutable $asOf, array $verifiedRules = []): ?float {
        bcBusinessStep(__FUNCTION__);
        $start = $due->modify('+1 day');
        if ($start > $asOf || $principal <= 0) return 0.0;
        // Strict rule verification gate: never charge MSME interest unless a verified rule exists.
        if (!$verifiedRules) return 0.0;
        $rates = [];
        $count = count($verifiedRules);
        for ($i = 0; $i < $count; $i++) {
            $fromDate = (string)$verifiedRules[$i]['effectiveFrom'];
            $toDate = ($i + 1 < $count) ? (string)$verifiedRules[$i + 1]['effectiveFrom'] : '9999-12-31';
            if ($toDate <= $fromDate) $toDate = '9999-12-31';
            $rates[] = [$fromDate, $toDate, (float)$verifiedRules[$i]['rbiRate']];
        }
        if ($asOf->format('Y-m-d') < $rates[0][0]) return 0.0;
        $end = $asOf->modify('+1 day');
        $balance = $principal;
        for ($cursor = $start; $cursor < $end; $cursor = $nextRest) {
            $nextRest = $cursor->modify('first day of next month');
            $periodEnd = min($nextRest, $end);
            $fraction = 0.0;
            foreach ($rates as [$effective, $until, $rate]) {
                $from = max($cursor, new DateTimeImmutable($effective, $cursor->getTimezone()));
                $to = min($periodEnd, new DateTimeImmutable($until, $cursor->getTimezone()));
                if ($from < $to) $fraction += $rate * 3 / 1200 * $from->diff($to)->days / (int)$cursor->format('t');
            }
            $balance += $balance * $fraction;
        }
        return round($balance - $principal, 2);
    }

    public static function calculateInvoiceMsmeInterest(array $settings, array $invoice, float $principalBalance, string $rawDueDate = '', ?DateTimeImmutable $asOf = null): array {
        bcBusinessStep(__FUNCTION__);
        $tz = new DateTimeZone('Asia/Kolkata');
        $asOfDate = $asOf ?? new DateTimeImmutable('today', $tz);
        $principal = round(max(0.0, $principalBalance), 2);
        $agreementTicked = !empty($invoice['msmeAgreementApplied']);
        $verifiedRules = self::verifiedMsmeRules($settings, 'customer', true);
        if (!$agreementTicked || !$verifiedRules || ($invoice['invType'] ?? '') === 'Proforma Invoice' || ($invoice['documentStatus'] ?? '') === 'cancelled') {
            return [
                'enabled' => false,
                'agreementTicked' => $agreementTicked,
                'verified' => !empty($verifiedRules),
                'applicable' => false,
                'rbiRate' => 0.0,
                'annualRate' => 0.0,
                'multiplier' => 3,
                'creditDays' => 15,
                'dueDate' => $rawDueDate,
                'dueDateSource' => $rawDueDate !== '' ? 'invoice' : 'none',
                'overdueDays' => 0,
                'principal' => $principal,
                'interestAmount' => 0.0,
                'totalWithInterest' => $principal,
                'asOfDate' => $asOfDate->format('Y-m-d'),
                'note' => ''
            ];
        }
        $activeRule = $verifiedRules[array_key_last($verifiedRules)];
        foreach ($verifiedRules as $ruleCandidate) {
            if ($ruleCandidate['effectiveFrom'] <= $asOfDate->format('Y-m-d')) $activeRule = $ruleCandidate;
        }
        $creditDays = (int)$activeRule['creditDays'];
        $isValidDate = static fn(string $value): bool => preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
        $dueSource = 'invoice';
        $effectiveDue = trim($rawDueDate);
        if (!$isValidDate($effectiveDue)) {
            $invDate = trim((string)($invoice['date'] ?? ''));
            if ($isValidDate($invDate)) {
                $effectiveDue = (new DateTimeImmutable($invDate, $tz))->modify('+' . $creditDays . ' days')->format('Y-m-d');
                $dueSource = 'msme_rule';
            } else {
                $effectiveDue = '';
                $dueSource = 'none';
            }
        }
        $overdueDays = 0;
        $interestAmount = 0.0;
        $dueLabel = $effectiveDue;
        if ($effectiveDue !== '') {
            $dueObj = new DateTimeImmutable($effectiveDue, $tz);
            $dueLabel = $dueObj->format('d-m-Y');
            $daysAfterDue = (int)$dueObj->diff($asOfDate)->format('%r%a');
            $overdueDays = max(0, $daysAfterDue);
            if ($principal > 0.005 && $overdueDays > 0) {
                $estimated = self::estimateMsmeInterest($principal, $dueObj, $asOfDate, $verifiedRules);
                $interestAmount = round(max(0.0, (float)($estimated ?? 0.0)), 2);
            }
        }
        $rbiRate = (float)$activeRule['rbiRate'];
        $annualRate = (float)$activeRule['effectiveRate'];
        $applicable = ($principal > 0.005 && $overdueDays > 0 && $interestAmount > 0);
        if ($applicable) {
            $note = 'MSME Late Payment Interest Notice (MSMED Act, 2006 · Sec 15 & 16): Per signed customer MSME agreement, this credit invoice is overdue by '
                . $overdueDays . ' day(s) past due date ' . $dueLabel
                . '. Compound interest with monthly rests @ ' . number_format($annualRate, 2) . '% p.a. (3× RBI Bank Rate '
                . number_format($rbiRate, 2) . '%) = Rs. ' . number_format($interestAmount, 2)
                . ' has been added on unpaid principal Rs. ' . number_format($principal, 2) . '.';
        } elseif ($principal > 0.005 && $effectiveDue !== '') {
            $note = 'MSME Agreement Term (MSMED Act, 2006 · Sec 15 & 16): Due Date ' . $dueLabel
                . ' (' . $creditDays . '-day agreed term). If unpaid after the due date, compound interest with monthly rests @ '
                . number_format($annualRate, 2) . '% p.a. (3× RBI Bank Rate ' . number_format($rbiRate, 2)
                . '%) will apply automatically.';
        } else {
            $note = '';
        }
        return [
            'enabled' => true,
            'agreementTicked' => true,
            'verified' => true,
            'applicable' => $applicable,
            'ruleId' => (string)$activeRule['id'],
            'ruleTitle' => (string)$activeRule['title'],
            'rbiRate' => $rbiRate,
            'annualRate' => $annualRate,
            'multiplier' => 3,
            'creditDays' => $creditDays,
            'effectiveFrom' => (string)$activeRule['effectiveFrom'],
            'dueDate' => $effectiveDue,
            'dueDateSource' => $dueSource,
            'overdueDays' => $overdueDays,
            'principal' => $principal,
            'interestAmount' => $interestAmount,
            'totalWithInterest' => round($principal + $interestAmount, 2),
            'asOfDate' => $asOfDate->format('Y-m-d'),
            'note' => $note
        ];
    }

    private static function purchasePaid(array $purchase, float $amount): float
    {
        $initialPayment = $purchase['paidAmount'] ?? $purchase['paid'] ?? null;
        return $initialPayment === null && strcasecmp((string)($purchase['status'] ?? ''), 'Paid') === 0
            ? $amount : (float)$initialPayment + max(0.0, (float)($purchase['tdsWithheld'] ?? 0));
    }

    private static function supplierBills(PDO $pdo, string $financialYear, array $supplierNamesById): Generator
    {
        $purchases = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['purchases'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['id','supplierName','supplier','date','moveId','billNo','ref','total','grandTotal','paidAmount','paid','tdsWithheld','status','productName','acceptanceDate','msmeDueDate','msmeType','msmeWrittenAgreement','msmeAgreedDays','createdAt','createdBy']);
        $moves = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['moves'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['id','type','supplier','supplierId','date','ref','cost','qty','buy','gst','method','paidAmount','tdsWithheld','name','acceptanceDate','msmeDueDate','msmeType','msmeWrittenAgreement','msmeAgreedDays','createdAt','createdBy']);
        $fixedAssets = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['fixedAssets'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['id','acquisitions','supplierName','cost','method','paidAmount','tdsWithheld','name','purchaseDate','acceptanceDate','msmeDueDate','msmeType','msmeWrittenAgreement','msmeAgreedDays','createdAt','createdBy']);
        $purchaseMoveIds = [];
        $purchaseKeys = [];
        $billKey = static fn(string $supplier, string $date, string $bill): string =>
            strtolower(trim($supplier)) . '|' . $date . '|' . strtolower(trim($bill));
        foreach ($purchases as $purchase) {
            $key = strtolower(trim((string)($purchase['supplierName'] ?? $purchase['supplier'] ?? '')));
            if ($key === '') continue;
            $supplierName = (string)($purchase['supplierName'] ?? $purchase['supplier'] ?? '');
            $date = (string)($purchase['date'] ?? '');
            $moveId = (string)($purchase['moveId'] ?? '');
            if ($moveId !== '') $purchaseMoveIds[$moveId] = true;
            $billNo = (string)($purchase['billNo'] ?? $purchase['ref'] ?? '');
            $purchaseKeys[$billKey($supplierName, $date, $billNo)] = true;
            $amount = (float)($purchase['total'] ?? $purchase['grandTotal'] ?? 0);
            $settledAtPurchase = self::purchasePaid($purchase, $amount);
            yield $key => [
                'amount'=>$amount,
                'paid'=>$settledAtPurchase,
                'source'=>'Purchase Bill',
                'purchaseId'=>(string)($purchase['id'] ?? ''),
                'moveId'=>$moveId,
                'billNo'=>$billNo,
                'item'=>(string)($purchase['productName'] ?? ''),
                'date'=>$date,
                'acceptanceDate'=>(string)($purchase['acceptanceDate'] ?? $date),
                'dueDate'=>(string)($purchase['msmeDueDate'] ?? ''),
                'msmeType'=>(string)($purchase['msmeType'] ?? ''),
                'writtenAgreement'=>(string)($purchase['msmeWrittenAgreement'] ?? ''),
                'agreedDays'=>$purchase['msmeAgreedDays'] ?? null,
                'createdAt'=>(string)($purchase['createdAt'] ?? ''),
                'createdBy'=>$purchase['createdBy'] ?? null,
            ];
        }
        foreach ($moves as $move) {
            if (($move['type'] ?? '') !== 'Purchase' || isset($purchaseMoveIds[(string)($move['id'] ?? '')])) continue;
            $supplierName = trim((string)($move['supplier'] ?? ''));
            if ($supplierName === '') $supplierName = $supplierNamesById[(string)($move['supplierId'] ?? '')] ?? '';
            if ($supplierName === '') continue;
            $date = (string)($move['date'] ?? '');
            $billNo = (string)($move['ref'] ?? '');
            if ($billNo !== '' && isset($purchaseKeys[$billKey($supplierName, $date, $billNo)])) continue;
            $key = strtolower($supplierName);
            $amount = max(0.0, (float)($move['cost'] ?? ((float)($move['qty'] ?? 0) * (float)($move['buy'] ?? 0))));
            $amount += $amount * max(0.0, (float)($move['gst'] ?? 0)) / 100;
            $method = strtolower(trim((string)($move['method'] ?? '')));
            $paid = array_key_exists('paidAmount', $move)
                ? max(0.0, (float)$move['paidAmount'])
                : ($method === 'credit' ? 0.0 : $amount);
            yield $key => [
                'amount'=>$amount,
                'paid'=>$paid + max(0.0, (float)($move['tdsWithheld'] ?? 0)),
                'source'=>'Stock Purchase',
                'moveId'=>(string)($move['id'] ?? ''),
                'billNo'=>$billNo,
                'item'=>(string)($move['name'] ?? ''),
                'date'=>$date,
                'acceptanceDate'=>(string)($move['acceptanceDate'] ?? $date),
                'dueDate'=>(string)($move['msmeDueDate'] ?? ''),
                'msmeType'=>(string)($move['msmeType'] ?? ''),
                'writtenAgreement'=>(string)($move['msmeWrittenAgreement'] ?? ''),
                'agreedDays'=>$move['msmeAgreedDays'] ?? null,
                'createdAt'=>(string)($move['createdAt'] ?? ''),
                'createdBy'=>$move['createdBy'] ?? null,
            ];
        }
        foreach ($fixedAssets as $asset) {
            $acquisitions = is_array($asset['acquisitions'] ?? null) && $asset['acquisitions'] ? $asset['acquisitions'] : [$asset];
            foreach ($acquisitions as $acquisitionIndex => $acquisition) {
                if (!is_array($acquisition)) continue;
                $supplierName = trim((string)($acquisition['supplierName'] ?? $asset['supplierName'] ?? ''));
                if ($supplierName === '') continue;
                $key = strtolower($supplierName);
                $amount = max(0.0, (float)($acquisition['cost'] ?? $asset['cost'] ?? 0));
                $payments = $acquisition['payments'] ?? null;
                if (is_array($payments) && $payments) {
                    $paid = array_sum(array_map(static fn($payment) => is_array($payment) ? max(0.0, (float)($payment['amount'] ?? 0)) : 0.0, $payments));
                } elseif (array_key_exists('paidAmount', $acquisition)) {
                    $paid = max(0.0, (float)$acquisition['paidAmount']);
                } else {
                    $paid = strtolower((string)($acquisition['method'] ?? $asset['method'] ?? 'credit')) === 'credit' ? 0.0 : $amount;
                }
                $date = (string)($acquisition['purchaseDate'] ?? $asset['purchaseDate'] ?? '');
                yield $key => [
                    'amount'=>$amount,
                    'paid'=>$paid + max(0.0, (float)($acquisition['tdsWithheld'] ?? $asset['tdsWithheld'] ?? 0)),
                    'source'=>'Fixed Asset',
                    'assetId'=>(string)($asset['id'] ?? ''),
                    'acquisitionKey'=>(string)($acquisition['id'] ?? $acquisitionIndex),
                    'billNo'=>(string)($acquisition['billNo'] ?? $acquisition['reference'] ?? ''),
                    'item'=>(string)($asset['name'] ?? ''),
                    'date'=>$date,
                    'acceptanceDate'=>(string)($acquisition['acceptanceDate'] ?? $date),
                    'dueDate'=>(string)($acquisition['msmeDueDate'] ?? $asset['msmeDueDate'] ?? ''),
                    'msmeType'=>(string)($acquisition['msmeType'] ?? $asset['msmeType'] ?? ''),
                    'writtenAgreement'=>(string)($acquisition['msmeWrittenAgreement'] ?? $asset['msmeWrittenAgreement'] ?? ''),
                    'agreedDays'=>$acquisition['msmeAgreedDays'] ?? $asset['msmeAgreedDays'] ?? null,
                    'createdAt'=>(string)($acquisition['createdAt'] ?? $asset['createdAt'] ?? ''),
                ];
            }
        }
    }

    private static function supplierReductions(PDO $pdo, string $financialYear): array
    {
        // Scalar credit-note and supplier-repayment totals are aggregated in MySQL.
        // Bill-level chronological rows remain in PHP for unchanged FIFO/MSME allocation.
        $creditTotalBySupplier = [];
        $creditTable = BILLCRAFT_TABLES['creditNotes'];
        $creditColumns = bcTableColumns($pdo, $creditTable);
        $creditNameColumn = fieldColumnName('supplierName');
        $creditAmountColumn = fieldColumnName('amount');
        $creditTotalColumn = fieldColumnName('total');
        if (isset($creditColumns[$creditNameColumn]) && (isset($creditColumns[$creditAmountColumn]) || isset($creditColumns[$creditTotalColumn]))) {
            $creditAmountExpr = (isset($creditColumns[$creditAmountColumn]) && isset($creditColumns[$creditTotalColumn]))
                ? 'COALESCE(' . quoteColumn($creditAmountColumn) . ', ' . quoteColumn($creditTotalColumn) . ", '0')"
                : quoteColumn(isset($creditColumns[$creditAmountColumn]) ? $creditAmountColumn : $creditTotalColumn);
            $creditType = fieldColumnName('type');
            $sign = isset($creditColumns[$creditType])
                ? 'CASE WHEN LOWER(TRIM(' . quoteColumn($creditType) . ")) = 'debit note' THEN -1 ELSE 1 END" : '1';
            $unlinked = '';
            foreach (['moveId','sourceMoveId'] as $field) {
                $column = fieldColumnName($field);
                if (isset($creditColumns[$column])) $unlinked .= ' AND COALESCE(' . quoteColumn($column) . ", '') = ''";
            }
            $creditSql = 'SELECT LOWER(TRIM(' . quoteColumn($creditNameColumn) . ')) AS supplier_key, '
                . 'COALESCE(SUM((' . $sign . ') * CAST(' . $creditAmountExpr . " AS DECIMAL(30,6))),0) AS amount_total "
                . 'FROM `' . $creditTable . '` WHERE financial_year=? AND TRIM(COALESCE(' . quoteColumn($creditNameColumn) . ", '')) <> '' "
                . $unlinked . ' GROUP BY LOWER(TRIM(' . quoteColumn($creditNameColumn) . '))';
            $creditQuery = $pdo->prepare($creditSql);
            $creditQuery->execute([$financialYear]);
            foreach ($creditQuery->fetchAll(PDO::FETCH_ASSOC) as $aggregate) $creditTotalBySupplier[(string)$aggregate['supplier_key']] = (float)$aggregate['amount_total'];
        }

        $repaymentTotalBySupplier = [];
        $repaymentByPurchase = [];
        $loanTable = BILLCRAFT_TABLES['loans'];
        $loanColumns = bcTableColumns($pdo, $loanTable);
        $loanTypeColumn = fieldColumnName('type');
        $loanSupplierColumn = fieldColumnName('supplier');
        $loanLenderColumn = fieldColumnName('lender');
        $loanAmountColumn = fieldColumnName('amount');
        $loanPurchaseColumn = fieldColumnName('purchaseId');
        $loanBillKeyColumn = fieldColumnName('creditBillKey');
        if (isset($loanColumns[$loanTypeColumn], $loanColumns[$loanAmountColumn]) && (isset($loanColumns[$loanSupplierColumn]) || isset($loanColumns[$loanLenderColumn]))) {
            $supplierExpr = (isset($loanColumns[$loanSupplierColumn]) && isset($loanColumns[$loanLenderColumn]))
                ? '(CASE WHEN ' . quoteColumn($loanSupplierColumn) . ' IS NULL THEN ' . quoteColumn($loanLenderColumn) . ' ELSE ' . quoteColumn($loanSupplierColumn) . ' END)'
                : quoteColumn(isset($loanColumns[$loanSupplierColumn]) ? $loanSupplierColumn : $loanLenderColumn);
            $purchaseExpr = isset($loanColumns[$loanPurchaseColumn])
                ? 'COALESCE(' . quoteColumn($loanPurchaseColumn) . ", '')" : "''";
            if (isset($loanColumns[$loanBillKeyColumn])) {
                $purchaseExpr = 'COALESCE(NULLIF(' . quoteColumn($loanBillKeyColumn) . ", ''), $purchaseExpr)";
            }
            $loanSql = 'SELECT LOWER(TRIM(' . $supplierExpr . ')) AS supplier_key, ' . $purchaseExpr . ' AS purchase_id, '
                . 'COALESCE(SUM(CAST(COALESCE(' . quoteColumn($loanAmountColumn) . ", '0') AS DECIMAL(30,6))),0) AS amount_total "
                . 'FROM `' . $loanTable . '` WHERE financial_year=? AND BINARY ' . quoteColumn($loanTypeColumn) . " = BINARY 'supplier-repayment' "
                . 'AND TRIM(COALESCE(' . $supplierExpr . ", '')) <> '' GROUP BY supplier_key, purchase_id";
            $loanQuery = $pdo->prepare($loanSql);
            $loanQuery->execute([$financialYear]);
            foreach ($loanQuery->fetchAll(PDO::FETCH_ASSOC) as $aggregate) {
                $key = (string)$aggregate['supplier_key'];
                $amount = (float)$aggregate['amount_total'];
                $repaymentTotalBySupplier[$key] = ($repaymentTotalBySupplier[$key] ?? 0.0) + $amount;
                if ($aggregate['purchase_id'] !== '') $repaymentByPurchase[$key][(string)$aggregate['purchase_id']] = $amount;
            }
        }

        return [$creditTotalBySupplier, $repaymentTotalBySupplier, $repaymentByPurchase];
    }

    // Register rows only need payment status. Avoid building a year of ledger,
    // reminder and MSME report rows. Only pooled reductions need earlier bills.
    public static function purchaseRegisterStatuses(PDO $pdo, string $fy, array &$records): void
    {
        [$credits, $payments, $linked] = self::supplierReductions($pdo, $fy);
        $targets = $applied = $before = [];
        foreach ($records as $index => $row) {
            $key = strtolower(trim((string)($row['supplierName'] ?? $row['supplier'] ?? '')));
            if ($key === '' || empty($row['id'])) continue;
            if (($credits[$key] ?? 0) + ($payments[$key] ?? 0) > 0) {
                $targets[$key][$index] = [(string)($row['date'] ?? ''), (string)($row['createdAt'] ?? ''), (string)$row['id']];
            }
        }
        if ($targets) {
            $names = [];
            foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['suppliers'], $fy, BILLCRAFT_DB_BATCH_SIZE, ['id','name']) as $supplier) {
                $names[(string)($supplier['id'] ?? '')] = (string)($supplier['name'] ?? '');
            }
            // Same ordering and linked-payment priority as calculateSupplierLedger.
            // Keep running sums only for the requested page, even for large suppliers.
            foreach (self::supplierBills($pdo, $fy, $names) as $key => $bill) {
                if (!isset($targets[$key])) continue;
                $due = max(0.0, $bill['amount'] - max(0.0, $bill['paid']));
                if ($due <= 0) continue;
                $paymentKey = bcSupplierBillPaymentKey($bill);
                $offset = $paymentKey === '' ? 0 : min($due, max(0.0, $linked[$key][$paymentKey] ?? 0));
                $applied[$key] = ($applied[$key] ?? 0) + $offset;
                $order = [$bill['date'], $bill['createdAt'], $bill['purchaseId'] ?? ''];
                foreach ($targets[$key] as $index => $target) {
                    if ($order < $target) $before[$index] = ($before[$index] ?? 0) + ($due - $offset);
                }
            }
        }
        foreach ($records as $index => &$row) {
            $key = strtolower(trim((string)($row['supplierName'] ?? $row['supplier'] ?? '')));
            if ($key === '' || empty($row['id'])) continue;
            $amount = (float)($row['total'] ?? $row['grandTotal'] ?? 0);
            $paid = max(0.0, self::purchasePaid($row, $amount));
            $direct = max(0.0, $linked[$key][$row['id']] ?? 0);
            $pool = max(0.0, ($credits[$key] ?? 0) + ($payments[$key] ?? 0) - ($applied[$key] ?? 0) - ($before[$index] ?? 0));
            $balance = round(max(0.0, $amount - $paid - $direct - $pool), 2);
            $settled = round(max(0.0, $amount - $balance), 2);
            $row['balanceDue'] = $balance;
            $row['settledAmount'] = $settled;
            $row['status'] = $balance === 0.0 ? 'Paid' : ($settled > 0.0 ? 'Part Paid' : 'Unpaid');
        }
        unset($row);
    }

    public static function calculateSupplierLedger(PDO $pdo, string $financialYear, string $section = 'full'): array {
        if (!in_array($section,['directory','msme','full'],true)) throw new InvalidArgumentException('Invalid supplier section.');
        bcBusinessStep(__FUNCTION__);
        bcDeltaInitialize($pdo, $financialYear);
        $reportRevision = bcLedgerProjectionRevision($pdo, $financialYear);
        $reportKey = 'supplier_ledger_v10_' . $section . '_' . (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Ymd');
        $cachedReport = bcReportCacheGet($pdo, $financialYear, $reportKey, $reportRevision);
        if ($cachedReport !== null) return $cachedReport;
        $reportLock = bcReportCacheLock($pdo, $financialYear, $reportKey, $reportRevision);
        try {
            $cachedReport = bcReportCacheGet($pdo, $financialYear, $reportKey, $reportRevision);
            if ($cachedReport !== null) return $cachedReport;
        // Stream source rows in bounded keyset pages instead of materializing six
        // full-year PHP arrays. Nested fixed-asset acquisitions remain decoded in PHP.
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
        $verifiedMsmeRules = self::verifiedMsmeRules($settings, 'supplier', false);
        $suppliers = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['suppliers'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['id','name','gstin','pan','msmeType','msme','udyamNo','udyam','msmeRegistration','msmeReg','msmeVerificationPending','msmeWrittenAgreement','msmeAgreedDays']);
        $asOf = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
        $today = $asOf->format('Y-m-d');

        $supplierMap = [];
        $supplierNamesById = [];
        foreach ($suppliers as $supplier) {
            $key = strtolower(trim((string)($supplier['name'] ?? '')));
            if ($key !== '') {
                $supplierMap[$key] = $supplier;
                $supplierNamesById[(string)($supplier['id'] ?? '')] = (string)$supplier['name'];
            }
        }
        $billRowsBySupplier = [];
        foreach (self::supplierBills($pdo, $financialYear, $supplierNamesById) as $key => $bill) {
            $billRowsBySupplier[$key][] = $bill;
        }
        [$creditTotalBySupplier, $repaymentTotalBySupplier, $repaymentByPurchase] = self::supplierReductions($pdo, $financialYear);
        $ledger = [];
        $msmeAlertEntries = [];
        $creditReminderEntries = [];
        $purchaseSettlements = [];
        $supplierCreditByRecord = [];
        $allKeys = array_unique(array_merge(array_keys($supplierMap), array_keys($billRowsBySupplier), array_keys($repaymentTotalBySupplier), array_keys($creditTotalBySupplier)));
        foreach ($allKeys as $key) {
            $supplier = $supplierMap[$key] ?? [];
            $supplierBills = $billRowsBySupplier[$key] ?? [];
            $name = $supplier['name'] ?? ucwords($key);
            $totalPurchase = 0.0;
            $totalPaid = 0.0;
            $overdue45 = 0.0;
            $overdueEntries = [];
            $billRows = [];

            foreach ($supplierBills as $bill) {
                $amount = max(0.0, (float)$bill['amount']);
                $paid = max(0.0, (float)$bill['paid']);
                $due = max(0.0, $amount - $paid);
                $totalPurchase += $amount;
                $totalPaid += min($amount, $paid);
                $billRows[] = ['bill'=>$bill, 'unpaid'=>$due];
            }
            usort($billRows, static fn($a, $b) => [$a['bill']['date'], $a['bill']['createdAt'], $a['bill']['purchaseId'] ?? '']
                <=> [$b['bill']['date'], $b['bill']['createdAt'], $b['bill']['purchaseId'] ?? '']);

            $creditTotal = (float)($creditTotalBySupplier[$key] ?? 0.0);
            $repaymentTotal = (float)($repaymentTotalBySupplier[$key] ?? 0.0);
            // Apply bill-linked payments first. Legacy supplier-only payments
            // and supplier credit notes retain the ledger's oldest-first policy.
            $appliedToBills = 0.0;
            foreach ($billRows as &$billRow) {
                $paymentKey = bcSupplierBillPaymentKey($billRow['bill']);
                if ($paymentKey === '') continue;
                $offset = min($billRow['unpaid'], max(0.0, $repaymentByPurchase[$key][$paymentKey] ?? 0.0));
                $billRow['unpaid'] -= $offset;
                $appliedToBills += $offset;
            }
            unset($billRow);
            $unallocatedReductions = max(0.0, $creditTotal + $repaymentTotal - $appliedToBills);
            foreach ($billRows as &$billRow) {
                $offset = min((float)$billRow['unpaid'], $unallocatedReductions);
                $billRow['unpaid'] = max(0.0, (float)$billRow['unpaid'] - $offset);
                $unallocatedReductions = max(0.0, $unallocatedReductions - $offset);
            }
            unset($billRow);

            $supplierMsme = strtolower(trim((string)($supplier['msmeType'] ?? $supplier['msme'] ?? '')));
            $udyamNo = trim((string)($supplier['udyamNo'] ?? $supplier['udyam'] ?? $supplier['msmeRegistration'] ?? $supplier['msmeReg'] ?? ''));
            $verifiedMsme = $udyamNo !== '' && empty($supplier['msmeVerificationPending']);
            $oldestUnpaidBill = null;
            foreach ($billRows as $billRow) {
                $bill = $billRow['bill'];
                $unpaid = (float)$billRow['unpaid'];
                $purchaseId = $bill['purchaseId'] ?? '';
                $paymentKey = bcSupplierBillPaymentKey($bill);
                if ($section === 'full' && $paymentKey !== '') {
                    $balance = round($unpaid, 2);
                    $settled = round(max(0.0, (float)$bill['amount'] - $balance), 2);
                    $purchaseSettlements[$paymentKey] = ['paymentSupplier'=>$name, 'balanceDue'=>$balance, 'settledAmount'=>$settled,
                        'status'=>$balance === 0.0 ? 'Paid' : ($settled > 0.0 ? 'Part Paid' : 'Unpaid'),
                        'olderUnpaidBill'=>$oldestUnpaidBill, 'purchaseId'=>$purchaseId,
                        'billNo'=>$bill['billNo'], 'billDate'=>$bill['date']];
                }
                if ($unpaid <= 0.005) continue;
                foreach (['moves'=>'moveId', 'fixedAssets'=>'assetId'] as $collection => $field) {
                    $sourceId = (string)($bill[$field] ?? '');
                    if ($sourceId !== '') {
                        $supplierCreditByRecord[$collection][$sourceId] = round(
                            ($supplierCreditByRecord[$collection][$sourceId] ?? 0.0) + $unpaid, 2
                        );
                    }
                }
                $oldestUnpaidBill ??= ['billNo'=>$bill['billNo'], 'date'=>$bill['date'], 'balance'=>round($unpaid, 2)];
                if ($section !== 'directory' && !$verifiedMsmeRules && in_array($bill['source'], ['Purchase Bill', 'Stock Purchase'], true)) {
                    $billDate = (string)$bill['date'];
                    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $billDate, $asOf->getTimezone());
                    if ($start && $start->format('Y-m-d') === $billDate) {
                        $reminder = $start->modify('+15 days');
                        $creditReminderEntries[] = [
                            'supplier'=>$name, 'billNo'=>$bill['billNo'], 'item'=>$bill['item'], 'paymentKey'=>$paymentKey,
                            'date'=>$billDate, 'reminderDate'=>$reminder->format('Y-m-d'),
                            'daysLeft'=>(int)$asOf->diff($reminder)->format('%r%a'),
                            'unpaid'=>round($unpaid, 2),
                        ];
                    }
                }
                $billMsme = strtolower(trim((string)($bill['msmeType'] ?? '')));
                if ($billMsme === '' || in_array($billMsme, ['not msme', 'not verified', 'not msme / not verified'], true)) {
                    $billMsme = $supplierMsme;
                }
                $type = $billMsme;
                if (!in_array($type, ['micro','small'], true)) continue;
                $acceptanceDate = (string)($bill['acceptanceDate'] ?: $bill['date']);
                if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $acceptanceDate, $acceptanceParts) ||
                    !checkdate((int)$acceptanceParts[2], (int)$acceptanceParts[3], (int)$acceptanceParts[1])) continue;
                $writtenValue = $bill['writtenAgreement'] !== '' ? $bill['writtenAgreement'] : ($supplier['msmeWrittenAgreement'] ?? 'no');
                $written = strtolower((string)$writtenValue) === 'yes';
                $daysValue = $bill['agreedDays'] ?? $supplier['msmeAgreedDays'] ?? 45;
                $agreedDays = $written ? min(45, max(1, (int)$daysValue)) : 15;
                $dueDate = (string)$bill['dueDate'];
                $dueDateValid = preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $dueDate, $dueParts) &&
                    checkdate((int)$dueParts[2], (int)$dueParts[3], (int)$dueParts[1]);
                $latestDue = (new DateTimeImmutable($acceptanceDate, $asOf->getTimezone()))->modify('+' . $agreedDays . ' days')->format('Y-m-d');
                $dueDate = $written && $dueDateValid && $dueDate >= $acceptanceDate ? min($dueDate, $latestDue) : $latestDue;
                $due = new DateTimeImmutable($dueDate, $asOf->getTimezone());
                $daysLeft = (int)$asOf->diff($due)->format('%r%a');
                $overdueDays = max(0, -$daysLeft);
                $principal = round($unpaid, 2);
                $interest = self::estimateMsmeInterest($principal, $due, $asOf, $verifiedMsmeRules);
                $provision = $financialYear >= 'FY 2026-27'
                    ? 'Income-tax Act 2025 · Sec 37(2)(g)'
                    : 'Income-tax Act 1961 · Sec 43B(h)';
                $entry = [
                    'supplier'=>$name, 'classification'=>ucfirst($type), 'source'=>(string)$bill['source'],
                    'billNo'=>(string)$bill['billNo'], 'item'=>(string)$bill['item'], 'purchaseId'=>$purchaseId, 'paymentKey'=>$paymentKey,
                    'udyamNo'=>$udyamNo, 'verificationPending'=>!$verifiedMsme,
                    'ruleVerified'=>!empty($verifiedMsmeRules),
                    'date'=>(string)$bill['date'], 'acceptanceDate'=>$acceptanceDate,
                    'dueDate'=>$dueDate, 'unpaid'=>$principal, 'daysLeft'=>$daysLeft,
                    'overdueDays'=>$overdueDays, 'interestEstimate'=>$interest,
                    'totalEstimate'=>$interest === null ? null : round($principal + $interest, 2),
                    'provision'=>$provision, 'createdAt'=>(string)$bill['createdAt'], 'createdBy'=>$bill['createdBy'] ?? null
                ];
                if ($section !== 'directory' || $daysLeft <= 2) $msmeAlertEntries[] = $entry;
                if ($overdueDays > 0) {
                    $overdue45 += $unpaid;
                    $overdueEntries[] = ['date'=>$entry['date'],'due'=>round($unpaid,2),'daysOverdue'=>$overdueDays];
                }
            }

            if ($section === 'msme') continue;
            $netPayable = max(0.0, round($totalPurchase - $totalPaid - $creditTotal - $repaymentTotal, 2));
            $ledger[] = [
                'name'=>$name, 'gstin'=>$supplier['gstin'] ?? '', 'pan'=>$supplier['pan'] ?? '',
                'msmeType'=>$supplier['msmeType'] ?? '', 'msmeReg'=>$udyamNo,
                'totalPurchase'=>round($totalPurchase,2), 'totalPaid'=>round($totalPaid,2),
                'creditNotes'=>round($creditTotal,2), 'repayments'=>round($repaymentTotal,2),
                'netPayable'=>$netPayable, 'overdue45'=>round($overdue45,2),
                'overdueEntries'=>$overdueEntries, 'msmeAlert'=>$overdue45 > 0.001
            ];
        }

        usort($ledger, static fn($a,$b) => $b['netPayable'] <=> $a['netPayable']);
        usort($creditReminderEntries, static fn($a,$b) => [$a['reminderDate'], $a['supplier'], $a['billNo']]
            <=> [$b['reminderDate'], $b['supplier'], $b['billNo']]);
        usort($msmeAlertEntries, static function($a, $b): int {
            $dateOrder = strcmp((string)$b['date'], (string)$a['date']);
            return $dateOrder !== 0 ? $dateOrder : strcmp((string)$b['createdAt'], (string)$a['createdAt']);
        });
        if ($section === 'msme') {
            $result = ['creditReminderEntries'=>$creditReminderEntries, 'msmeAlertEntries'=>$msmeAlertEntries];
            bcReportCachePut($pdo, $financialYear, $reportKey, $reportRevision, $result);
            return $result;
        }
        $msmeOverdueCount = count(array_filter($msmeAlertEntries, static fn($entry) => (int)$entry['daysLeft'] < 0));
        $msmeUrgentEntries = array_filter($msmeAlertEntries, static fn($entry) => (int)$entry['daysLeft'] <= 2);
        $computedPayable = round(array_sum(array_column($ledger, 'netPayable')), 2);
        $masterSupplierPayable = bcMasterTotalGet($pdo, $financialYear, 'supplier_total')
            - bcMasterTotalGet($pdo, $financialYear, 'supplier_paid')
            - bcMasterTotalGet($pdo, $financialYear, 'supplier_repayment')
            + bcMasterTotalGet($pdo, $financialYear, 'opening_supplier_payable');
        $totalPayable = abs($masterSupplierPayable) > 0.005 || abs($computedPayable) <= 0.005
            ? round(max(0.0, $masterSupplierPayable), 2)
            : $computedPayable;
        if ($section === 'directory') {
            $result = ['ledger'=>$ledger,'totalPayable'=>$totalPayable,'dueSoon'=>[],'overdueBills'=>[]];
            foreach ($msmeAlertEntries as $entry) {
                if ($entry['daysLeft'] < 0) $result['overdueBills'][] = $entry;
                else $result['dueSoon'][] = ['unpaid'=>$entry['unpaid']];
            }
            bcReportCachePut($pdo, $financialYear, $reportKey, $reportRevision, $result);
            return $result;
        }
        $result = [
            'ledger'=>$ledger,
            'purchaseSettlements'=>$purchaseSettlements,
            'supplierCreditByRecord'=>$supplierCreditByRecord,
            'totalPayable'=>$totalPayable,
            'msmeAlerts'=>array_values(array_filter($ledger, static fn($row) => $row['msmeAlert'])),
            'supplierCount'=>count($ledger),
            'msmeAlertEntries'=>$msmeAlertEntries,
            'creditReminderEntries'=>$creditReminderEntries,
            'msmeAlertCount'=>count($msmeAlertEntries),
            'msmeOverdueCount'=>$msmeOverdueCount,
            'msmeUrgentCount'=>count($msmeUrgentEntries),
            'msmeAlertTotal'=>round(array_sum(array_column($msmeAlertEntries, 'unpaid')), 2),
            'msmeUrgentTotal'=>round(array_sum(array_column($msmeUrgentEntries, 'unpaid')), 2)
        ];
        bcReportCachePut($pdo, $financialYear, $reportKey, $reportRevision, $result);
        return $result;
        } finally {
            bcReportCacheUnlock($pdo, $reportLock);
        }
    }

    // ─── TDS SUMMARY ─────────────────────────────────────────────────────────
    public static function calculateTdsSummary(PDO $pdo, string $financialYear, ?string $asOfDate = null): array {
        bcBusinessStep(__FUNCTION__);
        if ($asOfDate === null) {
            $tdsPayable = round(bcMasterTotalGet($pdo, $financialYear, 'tds_payable'), 2);
            $tdsReceivable = round(bcMasterTotalGet($pdo, $financialYear, 'tds_receivable'), 2);
            $tdsIncomeCredit = round(bcMasterTotalGet($pdo, $financialYear, 'tds_income_credit'), 2);
            $incomeTaxPaid = round(bcMasterTotalGet($pdo, $financialYear, 'income_tax_paid'), 2);
            $openingPayable = round(bcMasterTotalGet($pdo, $financialYear, 'opening_tds_payable'), 2);
            $tdsTableFast = BILLCRAFT_TABLES['tdsEntries'];
            $tdsColsFast = bcTableColumns($pdo, $tdsTableFast);
            $amtColFast = fieldColumnName('amount');
            $kindColFast = fieldColumnName('kind');
            $typeColFast = fieldColumnName('type');
            $amtExprFast = isset($tdsColsFast[$amtColFast]) ? "CAST(COALESCE(NULLIF(" . quoteColumn($amtColFast) . ", ''), '0') AS DECIMAL(30,6))" : '0';
            $tExprFast = isset($tdsColsFast[$typeColFast]) ? "LOWER(COALESCE(" . quoteColumn($typeColFast) . ", 'payable'))" : "'payable'";
            $kExprFast = isset($tdsColsFast[$kindColFast]) ? "LOWER(COALESCE(" . quoteColumn($kindColFast) . ", " . $tExprFast . "))" : $tExprFast;
            $nTypeFast = "CASE WHEN {$kExprFast}='payment' THEN 'deposited' WHEN {$kExprFast} IN ('payable','receivable','deposited') THEN {$kExprFast} ELSE {$tExprFast} END";
            $fastAggQ = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN {$nTypeFast}='deposited' THEN {$amtExprFast} ELSE 0 END),0) AS deposited_total, SUM(CASE WHEN {$nTypeFast} IN ('payable','receivable') THEN 1 ELSE 0 END) AS register_count FROM `{$tdsTableFast}` WHERE financial_year=?");
            $fastAggQ->execute([$financialYear]);
            $fastAgg = $fastAggQ->fetch(PDO::FETCH_ASSOC) ?: [];
            $tdsDepositedFast = round((float)($fastAgg['deposited_total'] ?? 0), 2);
            $registerCountFast = (int)($fastAgg['register_count'] ?? 0);
            $tdsRows = loadRecentRecordTable($pdo, $tdsTableFast, $financialYear, ['date','party','partyName','section','amount','kind','type','deposited','challanNo','sourceType','sourceRef','status','ref']);
            $entries = [];
            foreach ($tdsRows as $row) {
                $type = strtolower((string)($row['kind'] ?? $row['type'] ?? 'payable'));
                if ($type === 'payment') $type = 'deposited';
                if (!in_array($type, ['payable','receivable','deposited'], true)) $type = strtolower((string)($row['type'] ?? 'payable'));
                $entries[] = [
                    'date'=>$row['date'] ?? '', 'party'=>$row['party'] ?? $row['partyName'] ?? '',
                    'section'=>$row['section'] ?? '', 'amount'=>round((float)($row['amount'] ?? 0), 2),
                    'type'=>$type, 'deposited'=>!empty($row['deposited']), 'challan'=>$row['challanNo'] ?? '',
                    'source'=>$row['sourceType'] ?? '', 'sourceRef'=>$row['sourceRef'] ?? '',
                    'status'=>$row['status'] ?? '', 'reference'=>$row['ref'] ?? '',
                ];
            }
            return [
                'entries'=>$entries, 'tdsPayable'=>$tdsPayable, 'tdsReceivable'=>$tdsReceivable,
                'tdsDeposited'=>$tdsDepositedFast, 'tdsRegisterTotal'=>round($tdsPayable + $tdsReceivable, 2),
                'tdsRegisterCount'=>$registerCountFast, 'tdsOnSales'=>$tdsIncomeCredit,
                'openingPayable'=>$openingPayable,
                'netTdsPayable'=>max(0.0, round($openingPayable + $tdsPayable, 2)),
                'netTdsReceivable'=>$tdsReceivable,
                'incomeTaxPaid'=>$incomeTaxPaid, 'summaryOnly'=>true,
            ];
        }
        bcDeltaInitialize($pdo, $financialYear);
        // Only select fields required by the TDS calculation; purchases are not used here.
        $tdsTable=BILLCRAFT_TABLES['tdsEntries'];$tdsColumns=bcTableColumns($pdo,$tdsTable);
        $amountColumn=fieldColumnName('amount');$kindColumn=fieldColumnName('kind');$typeColumn=fieldColumnName('type');
        $sourceTypeColumn=fieldColumnName('sourceType');
        $amountExpr='0';
        if(isset($tdsColumns[$amountColumn])) $amountExpr="CAST(COALESCE(NULLIF(".quoteColumn($amountColumn).", ''), '0') AS DECIMAL(30,6))";
        $typeExpr=isset($tdsColumns[$typeColumn])?"LOWER(COALESCE(".quoteColumn($typeColumn).", 'payable'))":"'payable'";
        $kindExpr=isset($tdsColumns[$kindColumn])?"LOWER(COALESCE(".quoteColumn($kindColumn).", ".$typeExpr."))":$typeExpr;
        $sourceTypeExpr=isset($tdsColumns[$sourceTypeColumn])?"LOWER(COALESCE(".quoteColumn($sourceTypeColumn).", ''))":"''";
        $normalizedType="CASE WHEN {$kindExpr}='payment' THEN 'deposited' WHEN {$kindExpr} IN ('payable','receivable','deposited') THEN {$kindExpr} ELSE {$typeExpr} END";
        // Aggregate the register without optional date SQL; apply the cutoff to
        // decoded rows below so older EAV schemas remain compatible.
        $tdsDateFilter='';$tdsTotalsParams=[$financialYear];
        $tdsTotalsSql='SELECT '
            ."COALESCE(SUM(CASE WHEN {$normalizedType}='payable' THEN {$amountExpr} ELSE 0 END),0) AS payable_total, "
            ."COALESCE(SUM(CASE WHEN {$normalizedType}='receivable' THEN {$amountExpr} ELSE 0 END),0) AS receivable_total, "
            ."COALESCE(SUM(CASE WHEN {$normalizedType}='receivable' AND {$sourceTypeExpr}='sales invoice tds' THEN {$amountExpr} ELSE 0 END),0) AS sales_invoice_receivable_total, "
            ."COALESCE(SUM(CASE WHEN {$normalizedType}='deposited' THEN {$amountExpr} ELSE 0 END),0) AS deposited_total, "
            ."COALESCE(SUM(CASE WHEN {$normalizedType} IN ('payable','receivable') THEN {$amountExpr} ELSE 0 END),0) AS register_total, "
            ."SUM(CASE WHEN {$normalizedType} IN ('payable','receivable') THEN 1 ELSE 0 END) AS register_count "
            ."FROM `{$tdsTable}` WHERE financial_year=?".$tdsDateFilter;
        $tdsTotalsQuery=$pdo->prepare($tdsTotalsSql);$tdsTotalsQuery->execute($tdsTotalsParams);$tdsTotals=$tdsTotalsQuery->fetch(PDO::FETCH_ASSOC)?:[];
        $tdsPayable=(float)($tdsTotals['payable_total']??0);$tdsReceivable=(float)($tdsTotals['receivable_total']??0);$tdsDeposited=(float)($tdsTotals['deposited_total']??0);
        $salesInvoiceTdsReceivable=(float)($tdsTotals['sales_invoice_receivable_total']??0);
        $registerTotal=(float)($tdsTotals['register_total']??0);$registerCount=(int)($tdsTotals['register_count']??0);

        // Keep detailed rows for the register UI, but let MySQL calculate every
        // headline total and count in one aggregate query.
        $tdsEntries  = iterator_to_array(loadRecordTableChunks($pdo, $tdsTable, $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['date','party','partyName','section','amount','kind','type','deposited','challanNo','sourceType','sourceRef','status','ref']), false);
        if($asOfDate!==null){$tdsEntries=array_values(array_filter($tdsEntries,static function($entry)use($asOfDate){$date=trim((string)($entry['date']??''));return $date!==''&&$date<=$asOfDate;}));
            $tdsPayable=$tdsReceivable=$tdsDeposited=$salesInvoiceTdsReceivable=$registerTotal=0.0;$registerCount=0;
            foreach($tdsEntries as $entry){$kind=strtolower((string)($entry['kind']??$entry['type']??'payable'));if($kind==='payment')$kind='deposited';if(!in_array($kind,['payable','receivable','deposited'],true))$kind=strtolower((string)($entry['type']??'payable'));$amount=(float)($entry['amount']??0);if($kind==='payable')$tdsPayable+=$amount;elseif($kind==='receivable'){$tdsReceivable+=$amount;if(strtolower((string)($entry['sourceType']??''))==='sales invoice tds')$salesInvoiceTdsReceivable+=$amount;}elseif($kind==='deposited')$tdsDeposited+=$amount;if(in_array($kind,['payable','receivable'],true)){$registerTotal+=$amount;$registerCount++;}}
        }
        $invoiceTable=BILLCRAFT_TABLES['invoices'];$invoiceColumns=bcTableColumns($pdo,$invoiceTable);
        $tds194qCol=fieldColumnName('tds194qAmount');$tdsLegacyCol=fieldColumnName('tdsAmount');
        if(isset($invoiceColumns[$tds194qCol])) {
            $invoiceTdsExpr="COALESCE(".quoteColumn($tds194qCol).", ".(isset($invoiceColumns[$tdsLegacyCol])?quoteColumn($tdsLegacyCol):"'0'").")";
        } elseif(isset($invoiceColumns[$tdsLegacyCol])) {
            $invoiceTdsExpr=quoteColumn($tdsLegacyCol);
        } else {
            $invoiceTdsExpr='0';
        }
        $invoiceTdsSql="SELECT COALESCE(SUM(CAST(COALESCE(NULLIF(".$invoiceTdsExpr.", ''), '0') AS DECIMAL(30,6))),0) FROM `".$invoiceTable."` WHERE financial_year = ?";
        if($asOfDate===null){$invoiceTdsQuery=$pdo->prepare($invoiceTdsSql);$invoiceTdsQuery->execute([$financialYear]);$tdsOnSales=(float)$invoiceTdsQuery->fetchColumn();}
        else{$tdsOnSales=0.0;foreach(loadRecordTableChunks($pdo,$invoiceTable,$financialYear,BILLCRAFT_DB_BATCH_SIZE,['date','tds194qAmount','tdsAmount']) as $invoice){$invoiceDate=trim((string)($invoice['date']??''));if($invoiceDate===''||$invoiceDate>$asOfDate)continue;$primary=$invoice['tds194qAmount']??null;$amount=($primary===null||trim((string)$primary)==='')?($invoice['tdsAmount']??0):$primary;$tdsOnSales+=(float)$amount;}}
        $opening     = loadRecordTableFields($pdo, BILLCRAFT_TABLES['openingBalances'], $financialYear, ['tdsPayable'])[0] ?? [];
        $entries = [];

        foreach ($tdsEntries as $e) {
            $type = strtolower((string)($e['kind'] ?? $e['type'] ?? 'payable'));
            if ($type === 'payment') $type = 'deposited';
            if (!in_array($type, ['payable','receivable','deposited'], true)) $type = strtolower((string)($e['type'] ?? 'payable'));
            $amt  = (float)($e['amount'] ?? 0);
            $entries[] = [
                'date'    => $e['date'] ?? '',
                'party'   => $e['party'] ?? $e['partyName'] ?? '',
                'section' => $e['section'] ?? '',
                'amount'  => round($amt, 2),
                'type'    => $type,
                'deposited'=> !empty($e['deposited']),
                'challan' => $e['challanNo'] ?? '',
                'source'  => $e['sourceType'] ?? '',
                'sourceRef'=> $e['sourceRef'] ?? '',
                'status'  => $e['status'] ?? '',
                'reference'=> $e['ref'] ?? '',
            ];
        }

        $openingPayable = (float)($opening['tdsPayable'] ?? 0);
        $netTdsPayable  = max(0.0, round($openingPayable + $tdsPayable - $tdsDeposited, 2));
        $netTdsReceivable = round($tdsReceivable + $tdsOnSales - $salesInvoiceTdsReceivable, 2);
        if ($asOfDate === null) {
            $masterTdsPayable = bcMasterTotalGet($pdo, $financialYear, 'tds_payable');
            $masterTdsReceivable = bcMasterTotalGet($pdo, $financialYear, 'tds_receivable');
            $masterOpeningTdsPayable = bcMasterTotalGet($pdo, $financialYear, 'opening_tds_payable');
            if (abs($masterTdsPayable) > 0.005 || $netTdsPayable <= 0.005) {
                $netTdsPayable = max(0.0, round($masterOpeningTdsPayable + $masterTdsPayable, 2));
            }
            if (abs($masterTdsReceivable) > 0.005 || $tdsReceivable <= 0.005) {
                $tdsReceivable = round($masterTdsReceivable, 2);
                $netTdsReceivable = round($tdsReceivable + $tdsOnSales - $salesInvoiceTdsReceivable, 2);
            }
        }

        usort($entries, static fn($a,$b) => strcmp($b['date'], $a['date']));

        return [
            'entries'          => $entries,
            'tdsPayable'       => round($tdsPayable, 2),
            'tdsReceivable'    => round($tdsReceivable, 2),
            'tdsDeposited'     => round($tdsDeposited, 2),
            'tdsRegisterTotal' => round($registerTotal, 2),
            'tdsRegisterCount' => $registerCount,
            'tdsOnSales'       => round($tdsOnSales, 2),
            'openingPayable'   => $openingPayable,
            'netTdsPayable'    => $netTdsPayable,
            'netTdsReceivable' => $netTdsReceivable,
        ];
    }

    // ─── PAYROLL SUMMARY ─────────────────────────────────────────────────────
    public static function calculatePayrollSummary(PDO $pdo, string $financialYear, ?string $asOfDate = null): array {
        bcBusinessStep(__FUNCTION__);
        $effectiveDate = $asOfDate ?: date('Y-m-d');
        $employees = loadRecordTableFields($pdo, BILLCRAFT_TABLES['employees'], $financialYear, ['id','name','department','salary','status','joinDate','createdAt','activeCycleStartMonth','frozenSalaryDue','lastAccruedMonth']);
        $allPayroll = loadRecordTableFields($pdo, BILLCRAFT_TABLES['payroll'], $financialYear, ['date','payDate','month','employeeId','employee','gross','netPay','net','pfDeduction','salaryTds','pfEmployee','epf','pfEmployer','employer_epf','tds','pfPayments']);
        $nameCounts = array_count_values(array_map(static fn($e) => strtolower(trim((string)($e['name'] ?? ''))), $employees));
        $opening = loadRecordTable($pdo, BILLCRAFT_TABLES['openingBalances'], $financialYear)[0] ?? [];
        $pfPayable = (float)($opening['pfPayable'] ?? 0);
        $totalNetPay = $totalGrossPay = $totalPfEmployee = $totalPfEmployer = $totalTds = 0.0;
        $rows = $recentPayroll = [];
        foreach ($allPayroll as $pr) {
            $date = trim((string)($pr['date'] ?? '')) ?: trim((string)($pr['payDate'] ?? ''));
            if ($date > $effectiveDate || ($date === '' && $asOfDate !== null)) continue;
            $id = trim((string)($pr['employeeId'] ?? ''));
            $name = strtolower(trim((string)($pr['employee'] ?? '')));
            $key = $id !== '' ? 'id:' . $id : 'name:' . $name;
            $rows[$key][] = $pr;
            $recentPayroll[] = $pr;
            $totalGrossPay += (float)($pr['gross'] ?? 0);
            $totalNetPay += (float)($pr['net'] ?? $pr['netPay'] ?? 0);
            $totalPfEmployee += (float)($pr['pfDeduction'] ?? $pr['pfEmployee'] ?? $pr['epf'] ?? 0);
            $totalPfEmployer += (float)($pr['pfEmployer'] ?? $pr['employer_epf'] ?? 0);
            $totalTds += (float)($pr['salaryTds'] ?? $pr['tds'] ?? 0);
            $pfPayable += bcPayrollPfOutstanding($pr, $effectiveDate);
        }
        usort($recentPayroll, static fn($a,$b) => strcmp($b['date'] ?? $b['payDate'] ?? '', $a['date'] ?? $a['payDate'] ?? ''));
        $recentPayroll = array_slice($recentPayroll, 0, 50);
        $register = [];
        $employeeCount = count($employees);
        $monthlySalaryTotal = $unpaidSalaryTotal = 0.0;
        foreach ($employees as $emp) {
            $eid = trim((string)($emp['id'] ?? ''));
            $name = strtolower(trim((string)($emp['name'] ?? '')));
            $empPrs = $rows['id:' . $eid] ?? [];
            // Name-only legacy payments cannot safely be assigned to namesakes.
            if ($name !== '' && $nameCounts[$name] === 1) {
                $empPrs = array_merge($empPrs, $rows['name:' . $name] ?? []);
            }
            $netPaid = $pfTotal = $tdsPaid = $pfOutstanding = 0.0;
            foreach ($empPrs as $pr) {
                $netPaid += (float)($pr['net'] ?? $pr['netPay'] ?? 0);
                $pfTotal += (float)($pr['pfDeduction'] ?? $pr['pfEmployee'] ?? $pr['epf'] ?? 0)
                    + (float)($pr['pfEmployer'] ?? $pr['employer_epf'] ?? 0);
                $tdsPaid += (float)($pr['salaryTds'] ?? $pr['tds'] ?? 0);
                $pfOutstanding += bcPayrollPfOutstanding($pr, $effectiveDate);
            }
            if (strtolower(trim((string)($emp['status'] ?? ''))) === 'active') $monthlySalaryTotal += (float)($emp['salary'] ?? 0);
            $cycle = bcEvaluateEmployeeSalaryCycle($emp, $empPrs, $financialYear, $effectiveDate);
            $unpaidSalaryTotal += $cycle['salaryDue'];
            $register[] = [
                'id'       => $emp['id'] ?? '',
                'name'     => $emp['name'] ?? '',
                'dept'     => $emp['department'] ?? '',
                'salary'   => (float)($emp['salary'] ?? 0),
                'entries'  => count($empPrs),
                'netPaid'  => round($netPaid, 2),
                'pfTotal'  => round($pfTotal, 2),
                'tdsPaid'  => round($tdsPaid, 2),
                'pfOutstanding' => round($pfOutstanding, 2),
                'salaryStatus' => $cycle['salaryStatus'],
                'salaryDue' => $cycle['salaryDue'],
                'advancePaid' => $cycle['advancePaid'],
                'totalGrossPaid' => $cycle['totalGrossPaid'],
                'unpaidMonths' => $cycle['unpaidMonths'],
                'dueMonths' => $cycle['dueMonths'],
                'unpaidMonthCount' => $cycle['unpaidMonthCount'],
            ];
        }

        return [
            'totalGrossPay' => round($totalGrossPay, 2),
            'monthlySalaryTotal' => round($monthlySalaryTotal, 2),
            'unpaidSalaryTotal' => round($unpaidSalaryTotal, 2),
            'summaryOnly' => $asOfDate === null,
            'register'        => $register,
            'recentPayroll'   => $recentPayroll,
            'totalNetPay'     => round($totalNetPay, 2),
            'totalPfEmployee' => round($totalPfEmployee, 2),
            'totalPfEmployer' => round($totalPfEmployer, 2),
            'totalTds'        => round($totalTds, 2),
            'pfPayable'       => max(0.0, round($pfPayable, 2)),
            'employeeCount'   => $employeeCount,
        ];
    }

    // ─── LOAN SUMMARY ────────────────────────────────────────────────────────
    public static function activeBorrowings(PDO $pdo, string $financialYear, string $asOf, ?array $replacement = null): array {
        $rows = loadRecordTableFields($pdo, BILLCRAFT_TABLES['loans'], $financialYear,
            ['id','date','createdAt','createdBy','type','lender','party','amount','loanId','annualRate','interestFreeDays','method','note','securityType','loanSecurity','isSecured','maturityDate','dueDate','isShortTerm','currentPortion']);
        if ($replacement !== null) {
            $rows = array_values(array_filter($rows, static fn($row) => $row['id'] !== $replacement['id']));
            $rows[] = $replacement;
        }
        usort($rows, static fn($a,$b) => [$a['date'] ?? '', $a['createdAt'] ?? '', $a['id'] ?? '']
            <=> [$b['date'] ?? '', $b['createdAt'] ?? '', $b['id'] ?? '']);
        $active = [];
        $byLender = [];
        $accrue = static function (array &$loan, string $through): void {
            $from = $loan['interestThrough'] ?? null;
            if ($from === null || $through <= $from) return;
            $days = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($through))->days;
            $loan['accruedInterest'] += $loan['remaining'] / 100 * (float)$loan['annualRate'] / 100 * $days / 365;
            $loan['interestThrough'] = $through;
        };
        foreach ($rows as $row) {
            $date = (string)($row['date'] ?? '');
            $lender = trim((string)($row['lender'] ?? $row['party'] ?? ''));
            if ($date === '' || $date > $asOf || $lender === '') continue;
            $key = strtolower($lender);
            $amount = (int)round((float)($row['amount'] ?? 0) * 100);
            if ($amount <= 0) continue;
            $type = strtolower((string)($row['type'] ?? ''));
            if (in_array($type, ['received','taken','received_borrowed'], true)) {
                $id = (string)$row['id'];
                $row['lender'] = $lender;
                $row['remaining'] = $amount;
                $row['accruedInterest'] = 0.0;
                if (isset($row['annualRate'], $row['interestFreeDays'])) {
                    $row['interestStartDate'] = (new DateTimeImmutable($date))
                        ->modify('+' . (int)$row['interestFreeDays'] . ' days')->format('Y-m-d');
                    $row['interestThrough'] = $row['interestStartDate'];
                }
                $active[$id] = $row;
                $byLender[$key][$id] = true;
                continue;
            }
            if (!in_array($type, ['repayment','repaid','paid_back'], true)) continue;
            $linked = (string)($row['loanId'] ?? '');
            if ($replacement !== null && $linked !== '' && ($linked === $replacement['id'] || $row['id'] === $replacement['id'])
                && (!isset($byLender[$key][$linked]) || $amount > $active[$linked]['remaining'])) {
                throw new InvalidArgumentException('The edit would leave a linked repayment ahead of its loan or above the outstanding principal.');
            }
            $targets = $linked !== '' ? (isset($byLender[$key][$linked]) ? [$linked] : []) : array_keys($byLender[$key] ?? []);
            foreach ($targets as $id) {
                $applied = min($amount, $active[$id]['remaining']);
                $accrue($active[$id], $date);
                $active[$id]['remaining'] -= $applied;
                $amount -= $applied;
                if ($active[$id]['remaining'] === 0) unset($active[$id], $byLender[$key][$id]);
                if ($amount === 0) break;
            }
        }
        $interestPaid = [];
        $interestBooked = [];
        foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, BILLCRAFT_DB_BATCH_SIZE,
            ['date','category','note','loanId','financeCostType','paidAmount','cashAmount','amount','paymentStatus'], null, $asOf) as $expense) {
            $expCat = (string)($expense['category'] ?? '');
            $expLoanId = (string)($expense['loanId'] ?? '');
            $note = (string)($expense['note'] ?? '');
            if ($expLoanId === '' && str_starts_with($note, 'Loan interest · ')) $expLoanId = substr($note, strlen('Loan interest · '));
            $financeType = strtolower(trim((string)($expense['financeCostType'] ?? '')));
            $isLoanFinanceExpense = in_array($financeType, ['interest','borrowing_fee','finance_lease_interest'], true)
                || preg_match('/^(?:finance costs?|borrowing costs?|(?:bank |business |vehicle |term )?loan interest|interest (?:expense|on (?:loans?|borrowings?|overdrafts?))|overdraft interest|bank loan processing fees?)$/i', $expCat);
            if (!$isLoanFinanceExpense) continue;
            if (!isset($active[$expLoanId])) continue;
            $expTotal = max(0.0, (float)($expense['cashAmount'] ?? $expense['amount'] ?? 0));
            $expStatus = strtolower((string)($expense['paymentStatus'] ?? 'paid'));
            $expPaidAmt = isset($expense['paidAmount'])
                ? max(0.0, (float)$expense['paidAmount'])
                : ($expStatus === 'unpaid' ? 0.0 : $expTotal);
            $interestBooked[$expLoanId] = ($interestBooked[$expLoanId] ?? 0.0) + $expTotal;
            $interestPaid[$expLoanId] = ($interestPaid[$expLoanId] ?? 0.0) + min($expTotal, $expPaidAmt);
        }
        foreach ($active as &$loan) {
            $loan['balance'] = $loan['remaining'] / 100;
            $accrue($loan, $asOf);
            $loan['interestPaid'] = round($interestPaid[$loan['id']] ?? 0.0, 2);
            $loan['interestBooked'] = round($interestBooked[$loan['id']] ?? 0.0, 2);
            $loan['interestDueEstimate'] = isset($loan['interestThrough'])
                ? round(max(0.0, $loan['accruedInterest'] - $loan['interestBooked']), 2) : null;
            $loan['totalDueEstimate'] = $loan['interestDueEstimate'] === null
                ? null : round($loan['balance'] + $loan['interestDueEstimate'], 2);
            unset($loan['remaining'], $loan['accruedInterest'], $loan['interestThrough']);
        }
        unset($loan);
        return array_reverse(array_values($active));
    }

    public static function calculateLoanSummary(PDO $pdo, string $financialYear, ?string $asOfDate = null): array {
        bcBusinessStep(__FUNCTION__);
        if ($asOfDate === null) {
            $loanMovement = round(bcMasterTotalGet($pdo, $financialYear, 'loan_movement'), 2);
            $openingLoanPayable = round(bcMasterTotalGet($pdo, $financialYear, 'opening_loan_payable'), 2);
            $loanRows = loadRecentRecordTable($pdo, BILLCRAFT_TABLES['loans'], $financialYear, ['date','type','amount','interest','party','lender','borrower','purpose','note','status']);
            $loans = [];
            foreach ($loanRows as $row) {
                $storedType = strtolower((string)($row['type'] ?? 'taken'));
                $type = $storedType === 'received' ? 'taken' : ($storedType === 'repayment' ? 'repaid' : $storedType);
                $loans[] = ['date'=>$row['date'] ?? '', 'party'=>$row['party'] ?? $row['lender'] ?? $row['borrower'] ?? '',
                    'type'=>$type, 'amount'=>round((float)($row['amount'] ?? 0), 2), 'interest'=>(float)($row['interest'] ?? 0),
                    'purpose'=>$row['purpose'] ?? $row['note'] ?? '', 'status'=>$row['status'] ?? 'active'];
            }
            return [
                'loans'=>$loans, 'loanTaken'=>max(0.0, $loanMovement), 'loanGiven'=>0.0,
                'loanRepaid'=>max(0.0, -$loanMovement), 'loanReceived'=>0.0,
                'openingLoanPayable'=>$openingLoanPayable, 'openingLoanReceivable'=>0.0,
                'netLoanPayable'=>max(0.0, round($openingLoanPayable + $loanMovement, 2)),
                'netLoanReceivable'=>0.0, 'loanMovement'=>$loanMovement,
                'summaryOnly'=>true,
            ];
        }
        bcDeltaInitialize($pdo, $financialYear);
        $loans   = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['loans'],   $financialYear);
        $opening = loadRecordTable($pdo, BILLCRAFT_TABLES['openingBalances'],$financialYear)[0] ?? [];

        $loanTaken = $loanGiven = $loanRepaid = $loanReceived = 0.0;
        $loanList = [];

        foreach ($loans as $ln) {
            if ($asOfDate && !empty($ln['date']) && (string)$ln['date'] > $asOfDate) continue;
            $storedType = strtolower($ln['type'] ?? 'taken');
            $type = match ($storedType) {
                'received' => 'taken',
                'repayment' => 'repaid',
                default => $storedType,
            };
            $amt  = (float)($ln['amount'] ?? 0);
            $entry = [
                'date'    => $ln['date'] ?? '',
                'party'   => $ln['party'] ?? $ln['lender'] ?? $ln['borrower'] ?? '',
                'type'    => $type,
                'amount'  => round($amt, 2),
                'interest'=> (float)($ln['interest'] ?? 0),
                'purpose' => $ln['purpose'] ?? $ln['note'] ?? '',
                'status'  => $ln['status'] ?? 'active',
            ];
            $loanList[] = $entry;
            if ($type === 'taken' || $type === 'received_borrowed') $loanTaken += $amt;
            elseif ($type === 'given' || $type === 'lent')           $loanGiven  += $amt;
            elseif ($type === 'repaid' || $type === 'paid_back')     $loanRepaid += $amt;
            elseif ($type === 'received_repayment')                  $loanReceived += $amt;
        }

        $openingLoanPayable    = (float)($opening['loanPayable'] ?? 0);
        $openingLoanReceivable = (float)($opening['loanReceivable'] ?? 0);
        $netLoanPayable    = max(0.0, round($openingLoanPayable + $loanTaken - $loanRepaid, 2));
        $netLoanReceivable = max(0.0, round($openingLoanReceivable + $loanGiven - $loanReceived, 2));
        if ($asOfDate === null) {
            $masterOpeningLoanPayable = bcMasterTotalGet($pdo, $financialYear, 'opening_loan_payable');
            $masterLoanMovement = bcMasterTotalGet($pdo, $financialYear, 'loan_movement');
            $openingLoanPayable = $masterOpeningLoanPayable;
            if (abs($masterLoanMovement) > 0.005 || $netLoanPayable <= 0.005) {
                $netLoanPayable = max(0.0, round($masterOpeningLoanPayable + $masterLoanMovement, 2));
            }
        }

        usort($loanList, static fn($a,$b) => strcmp($b['date'], $a['date']));

        return [
            'loans'               => $loanList,
            'loanTaken'           => round($loanTaken, 2),
            'loanGiven'           => round($loanGiven, 2),
            'loanRepaid'          => round($loanRepaid, 2),
            'loanReceived'        => round($loanReceived, 2),
            'openingLoanPayable'  => $openingLoanPayable,
            'openingLoanReceivable'=> $openingLoanReceivable,
            'netLoanPayable'      => $netLoanPayable,
            'netLoanReceivable'   => $netLoanReceivable,
        ];
    }

    // ─── EXPENSE SUMMARY ─────────────────────────────────────────────────────
    public static function calculateExpenseSummary(PDO $pdo, string $financialYear, ?string $start = null, ?string $end = null, bool $lossOnly = false): array {
        bcBusinessStep(__FUNCTION__);
        if (!$lossOnly && $start === null && $end === null) {
            $totalExpense = round(bcMasterTotalGet($pdo, $financialYear, 'operating_expense'), 2);
            $totalLoss = round(bcMasterTotalGet($pdo, $financialYear, 'losses'), 2);
            $otherIncome = round(bcMasterTotalGet($pdo, $financialYear, 'other_income'), 2);
            $currentMonth = date('Y-m');
            $monthExpense = round(bcMasterTotalGet($pdo, $financialYear, 'operating_expense', 'month', $currentMonth), 2);
            $expenses = loadRecentRecordTable($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, ['date','id','amount','category','type','gstAmount','inputGst','itcPaid','tdsWithheld','payments','paidAmount','cashAmount','paymentStatus','dueDate','serviceStatus','activeCycleStartMonth','frozenDueAmount','lastAccruedMonth','createdAt']);
            $today = date('Y-m-d');
            foreach ($expenses as &$exp) {
                $cycle = bcComputeExpenseCycleState($exp, $financialYear, $today);
                $exp['paidAmount'] = $cycle['paidAmount'];
                $exp['balanceDue'] = $cycle['balanceDue'];
                $exp['advanceAmount'] = $cycle['advanceAmount'];
                $exp['totalDue'] = $cycle['totalDue'];
                $exp['unpaidMonthsCount'] = $cycle['unpaidMonthsCount'];
                $exp['serviceStatus'] = $cycle['serviceStatus'];
                $exp['dueDate'] = $cycle['dueDate'];
                $exp['paymentStatus'] = $cycle['paymentStatus'];
                $exp['isOverdue'] = $cycle['isOverdue'];
            }
            unset($exp);
            return [
                'expenses'=>$expenses, 'losses'=>[], 'categories'=>[], 'totalExpense'=>$totalExpense,
                'monthExpense'=>$monthExpense, 'expenseGst'=>0.0, 'inputItc'=>0.0,
                'tdsWithheld'=>0.0, 'unpaidCount'=>0, 'overdueCount'=>0,
                'unpaidAmount'=>0.0, 'overdueAmount'=>0.0, 'dueThisMonthAmount'=>0.0,
                'averageExpense'=>0.0, 'topCategory'=>'', 'topCategoryAmount'=>0.0,
                'totalLoss'=>$totalLoss, 'otherIncome'=>$otherIncome,
                'totalDiscount'=>0.0, 'discountCount'=>0, 'totalCount'=>0,
                'lossCount'=>0, 'recurringServices'=>[], 'summaryOnly'=>true,
            ];
        }
        bcDeltaInitialize($pdo, $financialYear);
        $expenses = [];
        if (!$lossOnly) foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['date','id','amount','category','type','gstAmount','inputGst','itcPaid','tdsWithheld','payments','paidAmount','cashAmount','paymentStatus','dueDate','serviceStatus','activeCycleStartMonth','frozenDueAmount','lastAccruedMonth','createdAt'], $start, $end) as $exp) {
            $expenses[] = $exp;
        }

        $losses = [];
        $existingLossMoveIds = [];
        foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['losses'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['date','id','amount','method','category','note','stockMoveId','productId','productName','qty','itcReversal','createdAt'], $start, $end) as $l) {
            if (!empty($l['stockMoveId'])) $existingLossMoveIds[(string)$l['stockMoveId']] = true;
            $losses[] = $l;
        }

        foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['moves'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['id','type','date','cost','damageItcReversal','method','name','pid','qty','createdAt'], $start, $end) as $m) {
            $mType = (string)($m['type'] ?? '');
            if (!in_array($mType, ['Damaged', 'Replacement'], true)) continue;
            $mId = (string)($m['id'] ?? '');
            if (isset($existingLossMoveIds[$mId])) continue;
            $mCost = max(0.0, (float)($m['cost'] ?? 0));
            $mItc = max(0.0, (float)($m['damageItcReversal'] ?? 0));
            $losses[] = [
                'id' => $mId,
                'date' => (string)($m['date'] ?? ''),
                'amount' => round($mCost + $mItc, 2),
                'method' => (string)($m['method'] ?? 'Cash'),
                'category' => $mType === 'Replacement' ? 'Customer Replacement' : 'Damaged Stock',
                'note' => $mType . ': ' . ($m['name'] ?? 'Product') . ' · Qty ' . abs((float)($m['qty'] ?? 0)) . ' · Cost ₹' . number_format($mCost, 2) . ($mItc > 0 ? ' · ITC Reversal ₹' . number_format($mItc, 2) : ''),
                'stockMoveId' => $mId,
                'productId' => (string)($m['pid'] ?? ''),
                'productName' => (string)($m['name'] ?? ''),
                'qty' => abs((float)($m['qty'] ?? 0)),
                'itcReversal' => $mItc,
                'createdAt' => (string)($m['createdAt'] ?? '')
            ];
        }

        $categories = [];
        $totalExpense = 0.0;
        $monthExpense = 0.0;
        $expenseGst = 0.0;
        $inputItc = 0.0;
        $tdsWithheld = 0.0;
        $currentMonth = date('Y-m');
        $today=date('Y-m-d');$unpaidCount=0;$overdueCount=0;$unpaidAmount=0.0;$overdueAmount=0.0;$dueThisMonthAmount=0.0;
        foreach ($expenses as &$exp) {
            $cat = $exp['category'] ?? $exp['type'] ?? 'General';
            $amt = (float)($exp['amount'] ?? 0);
            $categories[$cat] = ($categories[$cat] ?? 0.0) + $amt;
            $totalExpense += $amt;
            if (substr((string)($exp['date'] ?? ''), 0, 7) === $currentMonth) $monthExpense += $amt;
            $expenseGst += max(0.0, (float)($exp['gstAmount'] ?? 0));
            if (($exp['itcPaid'] ?? false) === true) $inputItc += max(0.0, (float)($exp['inputGst'] ?? 0));
            $tdsWithheld += max(0.0, (float)($exp['tdsWithheld'] ?? 0));
            $cycle = bcComputeExpenseCycleState($exp, $financialYear, $today);
            $due = (float)$cycle['balanceDue'];
            $dueDate = (string)$cycle['dueDate'];
            $exp['paidAmount'] = $cycle['paidAmount'];
            $exp['balanceDue'] = $due;
            $exp['advanceAmount'] = $cycle['advanceAmount'];
            $exp['totalDue'] = $cycle['totalDue'];
            $exp['unpaidMonthsCount'] = $cycle['unpaidMonthsCount'];
            $exp['serviceStatus'] = $cycle['serviceStatus'];
            $exp['dueDate'] = $dueDate;
            $isUnpaid = $due > 0.005;
            $exp['paymentStatus'] = $cycle['paymentStatus'];
            $exp['isOverdue'] = $cycle['isOverdue'];
            if($isUnpaid){$unpaidCount++;$unpaidAmount+=$due;if($exp['isOverdue']){$overdueCount++;$overdueAmount+=$due;}if(substr($dueDate,0,7)===$currentMonth)$dueThisMonthAmount+=$due;}
        }
        unset($exp);
        arsort($categories);
        $topCategory = $categories ? (string)array_key_first($categories) : '';

        $totalLoss = array_sum(array_map(static fn($l) => (float)($l['amount'] ?? 0), $losses));
        if ($start === null && $end === null) {
            $masterOperatingExpense = bcMasterTotalGet($pdo, $financialYear, 'operating_expense');
            $masterLosses = bcMasterTotalGet($pdo, $financialYear, 'losses');
            if (abs($masterOperatingExpense) > 0.005 || $totalExpense <= 0.005) $totalExpense = $masterOperatingExpense;
            if (abs($masterLosses) > 0.005 || $totalLoss <= 0.005) $totalLoss = $masterLosses;
        }

        // Invoice trade discounts (Sales discount given / बट्टा खाता)
        $totalDiscount = 0.0;
        $discountCount = 0;
        foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['date','openingBalance','invType','items','discountTotal','discount'], $start, $end) as $inv) {
            if (!empty($inv['openingBalance']) || ($inv['invType'] ?? '') === 'Proforma Invoice') continue;
            $items = is_array($inv['items'] ?? null) ? $inv['items'] : [];
            $invDiscount = 0.0;
            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $qty = max(0.0, (float)($item['net'] ?? ((float)($item['qty'] ?? 0) - (float)($item['ret'] ?? 0))));
                $rate = max(0.0, (float)($item['rate'] ?? $item['price'] ?? 0));
                $discPct = min(100.0, max(0.0, (float)($item['disc'] ?? 0)));
                $lineGross = $qty * $rate;
                $lineTaxable = round((float)($item['taxable'] ?? ($lineGross * (1 - $discPct / 100))), 2);
                $discAmt = max(0.0, round((float)($item['discountAmount'] ?? ($lineGross - $lineTaxable)), 2));
                if ($discAmt <= 0.0 && $discPct > 0) {
                    $discAmt = round($lineGross * $discPct / 100, 2);
                }
                $invDiscount += $discAmt;
            }
            if ($invDiscount <= 0.0 && isset($inv['discountTotal']) && (float)$inv['discountTotal'] > 0) {
                $invDiscount = (float)$inv['discountTotal'];
            } elseif ($invDiscount <= 0.0 && isset($inv['discount']) && (float)$inv['discount'] > 0) {
                $invDiscount = (float)$inv['discount'];
            }
            if ($invDiscount > 0.005) {
                $totalDiscount += $invDiscount;
                $discountCount++;
            }
        }

        if ($lossOnly) {
            return ['totalLoss'=>round($totalLoss,2), 'lossCount'=>count($losses),
                'totalDiscount'=>round($totalDiscount,2), 'discountCount'=>$discountCount];
        }
        usort($expenses, static fn($a,$b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));
        usort($losses,   static fn($a,$b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));

        return [
            'expenses'      => array_values($expenses),
            'losses'        => array_values($losses),
            'categories'    => $categories,
            'totalExpense'  => round($totalExpense, 2),
            'monthExpense'  => round($monthExpense, 2),
            'expenseGst'    => round($expenseGst, 2),
            'inputItc'      => round($inputItc, 2),
            'tdsWithheld'   => round($tdsWithheld, 2),
            'unpaidCount'   => $unpaidCount,
            'overdueCount'  => $overdueCount,
            'unpaidAmount'  => round($unpaidAmount, 2),
            'overdueAmount' => round($overdueAmount, 2),
            'dueThisMonthAmount' => round($dueThisMonthAmount, 2),
            'averageExpense'=> count($expenses) ? round($totalExpense / count($expenses), 2) : 0.0,
            'topCategory'   => $topCategory,
            'topCategoryAmount' => round((float)($categories[$topCategory] ?? 0), 2),
            'totalLoss'     => round($totalLoss, 2),
            'totalDiscount' => round($totalDiscount, 2),
            'discountCount' => $discountCount,
            'totalCount'    => count($expenses),
            'lossCount'     => count($losses),
            'recurringServices' => [],
        ];
    }

    // ─── ASSET REGISTER (DEPRECIATION) ───────────────────────────────────────
    public static function calculateAssetRegister(PDO $pdo, string $financialYear, ?string $asOfDate = null): array {
        bcBusinessStep(__FUNCTION__);
        $assets = loadRecordTableChunks($pdo, BILLCRAFT_TABLES['fixedAssets'], $financialYear);
        $today = bcFixedAssetValidDate(['asOf'=>$asOfDate ?? ''], ['asOf']) ?: date('Y-m-d');
        $register = [];
        $totalCost = $totalDepreciation = $totalCurrentYearDepreciation = $totalHistoricalDepreciation = $totalNetBook = 0.0;

        foreach ($assets as $asset) {
            $assetCost = $assetDepreciation = $assetCurrentYearDepreciation = $assetHistoricalDepreciation = $assetNetBook = 0.0;
            $purchaseDates = [];
            $schedRate = 0.0;
            $schedLife = 0.0;
            $schedSalvage = 0.0;
            $schedMethod = 'wdv';
            $schedPolicyMissing = true;
            foreach (bcFixedAssetAcquisitions($asset) as $acquisition) {
                if (!is_array($acquisition)) continue;
                $schedule = bcFixedAssetAcquisitionSchedule($asset, $acquisition, $financialYear, $today);
                if (($schedule['date'] ?? '') !== '' && (string)$schedule['date'] > $today) continue;
                $assetCost += (float)$schedule['cost'];
                $assetDepreciation += (float)$schedule['accumulatedDepreciation'];
                $assetHistoricalDepreciation += (float)($schedule['historicalDepreciation'] ?? 0);
                $assetCurrentYearDepreciation += (float)$schedule['currentYearDepreciation'];
                $assetNetBook += (float)$schedule['netBookValue'];
                if ($schedule['date'] !== '') $purchaseDates[] = $schedule['date'];
                $schedMethod = (string)($schedule['method'] ?? $schedMethod);
                $schedRate = (float)($schedule['rate'] ?? $schedRate);
                $schedLife = (float)($schedule['usefulLife'] ?? $schedLife);
                $schedSalvage += (float)($schedule['salvageValue'] ?? 0.0);
                $schedPolicyMissing = $schedPolicyMissing && !empty($schedule['policyMissing']);
            }
            $assetCost = round($assetCost, 2);
            $assetDepreciation = round($assetDepreciation, 2);
            $assetHistoricalDepreciation = round($assetHistoricalDepreciation, 2);
            $assetCurrentYearDepreciation = round($assetCurrentYearDepreciation, 2);
            $assetNetBook = round($assetNetBook, 2);
            $purchaseDate = $purchaseDates ? min($purchaseDates) : (string)($asset['purchaseDate'] ?? $asset['date'] ?? '');
            $yearsOwned = 0.0;
            if (bcFixedAssetValidDate(['date'=>$purchaseDate], ['date']) !== '' && $purchaseDate <= $today) {
                $yearsOwned = max(0.0, ((new DateTimeImmutable($purchaseDate))->diff(new DateTimeImmutable($today))->days) / 365.25);
            }
            $totalCost += $assetCost;
            $totalDepreciation += $assetDepreciation;
            $totalHistoricalDepreciation += $assetHistoricalDepreciation;
            $totalCurrentYearDepreciation += $assetCurrentYearDepreciation;
            $totalNetBook += $assetNetBook;

            $register[] = [
                'id' => $asset['id'] ?? '',
                'name' => $asset['name'] ?? $asset['assetName'] ?? '',
                'category' => $asset['category'] ?? '',
                'cost' => $assetCost,
                'purchaseDate' => $purchaseDate,
                'method' => $schedMethod,
                'policyMissing' => $schedPolicyMissing,
                'rate' => round($schedRate, 2),
                'life' => round($schedLife, 2),
                'salvageValue' => round($schedSalvage, 2),
                'historicalDepreciation' => $assetHistoricalDepreciation,
                'accumulated' => $assetDepreciation,
                'currentYearDepreciation' => $assetCurrentYearDepreciation,
                'netBookValue' => $assetNetBook,
                'yearsOwned' => round($yearsOwned, 2),
            ];
        }

        usort($register, static fn($a,$b) => strcmp($a['purchaseDate'] ?? '', $b['purchaseDate'] ?? ''));
        return [
            'assets' => $register,
            'totalCost' => round($totalCost, 2),
            'totalDepreciation' => round($totalDepreciation, 2),
            'historicalDepreciation' => round($totalHistoricalDepreciation, 2),
            'currentYearDepreciation' => round($totalCurrentYearDepreciation, 2),
            'totalNetBook' => round($totalNetBook, 2),
            'assetCount' => count($register),
        ];
    }

    // ─── PARTY LEDGER (CUSTOMER-WISE OUTSTANDING) ─────────────────────────────
    public static function calculatePartyLedger(PDO $pdo, string $financialYear, string $partyId = '', string $partyName = ''): array {
        bcBusinessStep(__FUNCTION__);
        $reportRevision = bcLedgerProjectionRevision($pdo, $financialYear);
        $reportKey = 'party_ledger_' . substr(hash('sha256', $partyId . '|' . $partyName), 0, 40);
        $cachedReport = bcReportCacheGet($pdo, $financialYear, $reportKey, $reportRevision);
        if ($cachedReport !== null) return $cachedReport;
        $invoiceTable = BILLCRAFT_TABLES['invoices'];
        $invoiceColumns = bcTableColumns($pdo, $invoiceTable);
        $where = ['financial_year = ?'];
        $params = [$financialYear];

        // Filter invoices in MySQL first instead of loading the full FY into PHP.
        if ($partyId !== '') {
            $partyColumns = [];
            foreach (['customerId', 'cid', 'customer'] as $field) {
                $column = fieldColumnName($field);
                if (isset($invoiceColumns[$column])) $partyColumns[] = quoteColumn($column) . ' = ?';
            }
            if ($partyColumns) {
                $where[] = '(' . implode(' OR ', $partyColumns) . ')';
                foreach ($partyColumns as $_) $params[] = $partyId;
            } else {
                $where[] = '1 = 0';
            }
        } elseif ($partyName !== '') {
            $nameColumn = fieldColumnName('customerName');
            $legacyNameColumn = fieldColumnName('customer');
            $nameParts = [];
            if (isset($invoiceColumns[$nameColumn])) $nameParts[] = quoteColumn($nameColumn);
            if (isset($invoiceColumns[$legacyNameColumn])) $nameParts[] = quoteColumn($legacyNameColumn);
            if ($nameParts) {
                $nameExpr = count($nameParts) > 1
                    ? 'COALESCE(' . implode(', ', $nameParts) . ', \'\')'
                    : $nameParts[0];
                $where[] = 'LOWER(TRIM(' . $nameExpr . ')) = LOWER(TRIM(?))';
                $params[] = $partyName;
            } else {
                $where[] = '1 = 0';
            }
        }

        $invoiceQuery = $pdo->prepare(
            'SELECT * FROM `' . $invoiceTable . '` WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . quoteColumn('record_id')
        );
        $invoiceQuery->execute($params);
        $invoices = array_map(static fn(array $row) => decodeRecord($pdo, $row), $invoiceQuery->fetchAll(PDO::FETCH_ASSOC));

        $invoiceIds = [];
        foreach ($invoices as $invoice) {
            $id = (string)($invoice['id'] ?? '');
            if ($id !== '') $invoiceIds[$id] = true;
        }
        $invoiceIds = array_keys($invoiceIds);

        // Aggregate only matching party payments in SQL; chunk IN lists safely.
        $payByInv = [];
        $paymentTable = BILLCRAFT_TABLES['payments'];
        $paymentColumns = bcTableColumns($pdo, $paymentTable);
        $paymentInvColumn = fieldColumnName('inv');
        $paymentLegacyInvColumn = fieldColumnName('invoiceId');
        $hasPaymentInv = isset($paymentColumns[$paymentInvColumn]);
        $hasLegacyPaymentInv = isset($paymentColumns[$paymentLegacyInvColumn]);
        $paymentAmountColumn = fieldColumnName('amount');
        if ($invoiceIds && ($hasPaymentInv || $hasLegacyPaymentInv) && isset($paymentColumns[$paymentAmountColumn])) {
            $invoiceExpr = $hasPaymentInv && $hasLegacyPaymentInv
                ? 'COALESCE(' . quoteColumn($paymentInvColumn) . ', ' . quoteColumn($paymentLegacyInvColumn) . ')'
                : quoteColumn($hasPaymentInv ? $paymentInvColumn : $paymentLegacyInvColumn);
            $amountColumn = quoteColumn($paymentAmountColumn);
            foreach (array_chunk($invoiceIds, 500) as $idChunk) {
                $marks = implode(',', array_fill(0, count($idChunk), '?'));
                $matchExpr = $hasPaymentInv && $hasLegacyPaymentInv
                    ? '(' . quoteColumn($paymentInvColumn) . ' IN (' . $marks . ') OR (' . quoteColumn($paymentInvColumn) . ' IS NULL AND ' . quoteColumn($paymentLegacyInvColumn) . ' IN (' . $marks . ')))'
                    : $invoiceExpr . ' IN (' . $marks . ')';
                $sql = 'SELECT ' . $invoiceExpr . ' AS invoice_id, ' .
                    'COALESCE(SUM(CAST(COALESCE(NULLIF(' . $amountColumn . ', \'\'), \'0\') AS DECIMAL(30,6))),0) AS paid_amount ' .
                    'FROM `' . $paymentTable . '` WHERE financial_year = ? AND ' . $matchExpr . ' GROUP BY ' . $invoiceExpr;
                $query = $pdo->prepare($sql);
                $query->execute($hasPaymentInv && $hasLegacyPaymentInv
                    ? array_merge([$financialYear], $idChunk, $idChunk)
                    : array_merge([$financialYear], $idChunk));
                foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $payByInv[(string)$row['invoice_id']] = (float)$row['paid_amount'];
                }
            }
        }

        // Aggregate credit/debit notes by original invoice ID in SQL as well.
        $cnByInv = [];
        $creditTable = BILLCRAFT_TABLES['creditNotes'];
        $creditColumns = bcTableColumns($pdo, $creditTable);
        $origIdColumn = fieldColumnName('origInvId');
        $creditTotalColumn = fieldColumnName('total');
        $creditAmountColumn = fieldColumnName('amount');
        $hasCreditTotal = isset($creditColumns[$creditTotalColumn]);
        $hasCreditAmount = isset($creditColumns[$creditAmountColumn]);
        if ($invoiceIds && isset($creditColumns[$origIdColumn]) && ($hasCreditTotal || $hasCreditAmount)) {
            foreach (array_chunk($invoiceIds, 500) as $idChunk) {
                $marks = implode(',', array_fill(0, count($idChunk), '?'));
                $conditions = ['financial_year = ?', quoteColumn($origIdColumn) . ' IN (' . $marks . ')'];
                $creditParams = array_merge([$financialYear], $idChunk);
                foreach (['supplierId', 'supplierName','supplier'] as $supplierField) {
                    $supplierColumn = fieldColumnName($supplierField);
                    if (isset($creditColumns[$supplierColumn])) {
                        $conditions[] = '(' . quoteColumn($supplierColumn) . ' IS NULL OR ' .
                            quoteColumn($supplierColumn) . ' = \'\' OR ' . quoteColumn($supplierColumn) . ' = \'0\')';
                    }
                }
                $typeColumn = fieldColumnName('type');
                $signExpr = isset($creditColumns[$typeColumn])
                    ? 'CASE WHEN LOWER(TRIM(COALESCE(' . quoteColumn($typeColumn) . ', \'\'))) = \'debit note\' THEN -1 ELSE 1 END'
                    : '1';
                $amountExpr = $hasCreditTotal && $hasCreditAmount
                    ? 'COALESCE(' . quoteColumn($creditTotalColumn) . ', ' . quoteColumn($creditAmountColumn) . ', \'0\')'
                    : quoteColumn($hasCreditTotal ? $creditTotalColumn : $creditAmountColumn);
                $refundColumn = fieldColumnName('refundAmount');
                $refundExpr = isset($creditColumns[$refundColumn]) ? "CAST(COALESCE(NULLIF(" . quoteColumn($refundColumn) . ", ''), '0') AS DECIMAL(30,6))" : '0';
                $sql = 'SELECT ' . quoteColumn($origIdColumn) . ' AS invoice_id, ' .
                    'COALESCE(SUM((' . $signExpr . ') * CAST(COALESCE(' . $amountExpr . ', \'0\') AS DECIMAL(30,6)) - GREATEST(0,' . $refundExpr . ')),0) AS credit_total ' .
                    'FROM `' . $creditTable . '` WHERE ' . implode(' AND ', $conditions) .
                    ' GROUP BY ' . quoteColumn($origIdColumn);
                $query = $pdo->prepare($sql);
                $query->execute($creditParams);
                foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $cnByInv[(string)$row['invoice_id']] = (float)$row['credit_total'];
                }
            }
        }

        $entries = [];
        $totalInvoiced = $totalPaid = $totalCn = $totalDue = $unappliedCredit = 0.0;
        foreach ($invoices as $inv) {
            $invId = (string)($inv['id'] ?? '');
            $total = (float)($inv['total'] ?? $inv['grandTotal'] ?? 0);
            $paid = ($payByInv[$invId] ?? 0.0) + (float)($inv['tds194qAmount'] ?? $inv['tdsAmount'] ?? 0);
            $cn = $cnByInv[$invId] ?? 0.0;
            $due = max(0.0, $total - $paid - $cn);
            $advance = round(max(0.0,$paid + $cn - $total),2);
            $unappliedCredit += $advance;
            $totalDue += $due;
            $entries[] = [
                'date' => $inv['date'] ?? '',
                'invNo' => $inv['invNo'] ?? $invId,
                'customer' => $inv['customerName'] ?? $inv['customer'] ?? '',
                'total' => round($total, 2),
                'paid' => round($paid, 2),
                'creditNote' => round($cn, 2),
                'due' => round($due, 2),
                'unappliedCredit' => $advance,
                'status' => $due < 0.5 ? 'paid' : ($paid > 0.5 ? 'partial' : 'unpaid'),
            ];
            $totalInvoiced += $total;
            $totalPaid += $paid;
            $totalCn += $cn;
        }
        usort($entries, static fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));

        $result = [
            'entries' => $entries,
            'totalInvoiced' => round($totalInvoiced, 2),
            'totalPaid' => round($totalPaid, 2),
            'totalCreditNote' => round($totalCn, 2),
            'totalDue' => round($totalDue,2),
            'unappliedCredit' => round($unappliedCredit,2),
            'invoiceCount' => count($entries),
        ];
        bcReportCachePut($pdo, $financialYear, $reportKey, $reportRevision, $result);
        return $result;
    }

    public static function calculateDayBook(PDO $pdo, string $financialYear, ?string $dateFrom = null, ?string $dateTo = null, ?string $voucherType = 'all', int $page = 1, int $limit = 25, ?array $cursor = null): array {
        bcBusinessStep(__FUNCTION__);
        $page=max(1,$page);$limit=max(1,min(500,$limit));
        $voucherType = ($voucherType !== null && trim($voucherType) !== '') ? trim($voucherType) : 'all';
        bcLedgerProjectionEnsureSchema($pdo);
        $sourceRevision = bcLedgerProjectionRevision($pdo, $financialYear);
        $projectionKey = bcLedgerProjectionKey('daybook', $financialYear, $sourceRevision, [$dateFrom, $dateTo, strtolower(trim($voucherType)), 'tally-daybook-v4']);
        if (bcLedgerProjectionIsReady($pdo, $projectionKey, $sourceRevision)) {
            return bcReadDayBookProjection($pdo, $projectionKey, $financialYear, $dateFrom, $dateTo, $voucherType, $page, $limit, $cursor);
        }
        $projectionLock = bcLedgerProjectionLock($pdo, $projectionKey);
        if (bcLedgerProjectionIsReady($pdo, $projectionKey, $sourceRevision)) {
            $cachedResult = bcReadDayBookProjection($pdo, $projectionKey, $financialYear, $dateFrom, $dateTo, $voucherType, $page, $limit, $cursor);
            bcLedgerProjectionUnlock($pdo, $projectionLock);
            return $cachedResult;
        }
        $pdo->prepare('DELETE FROM billcraft_ledger_entries WHERE projection_key = ?')->execute([$projectionKey]);
        $wantedType = strtolower(trim($voucherType));
        $needs = static fn(array $types): bool => $wantedType === 'all' || in_array($wantedType, array_map('strtolower', $types), true);
        $emptyRows = static fn(): ArrayIterator => new ArrayIterator([]);
        // A specific voucher filter should not scan unrelated collections.
        // Source tables that can produce more than one voucher type are retained
        // only for the matching type families; the final check still runs below.
        $invoices = $needs(['Sales']) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, ['createdBy','id','date','openingBalance','invType','total','grandTotal','taxable','cgst','sgst','igst','gst','isInter','isIgst','no','customer','roundOff'], $dateFrom, $dateTo) : $emptyRows();
        $purchases = ($needs(['Purchase']) || $needs(['Payment'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['purchases'], $financialYear, ['createdBy','id','moveId','date','total','grandTotal','taxable','cgst','sgst','igst','gstAmount','inputGst','isInter','isIgst','billNo','ref','supplier','supplierName','productName','roundOff','status','paidAmount','method','payMode','tdsWithheld'], $dateFrom, $dateTo) : $emptyRows();
        $moves = ($needs(['Purchase']) || $needs(['Payment']) || $needs(['Debit Note']) || $needs(['Journal'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['moves'], $financialYear, ['createdBy','id','type','date','cost','qty','buy','gstAmount','taxAmount','inputGst','gst','cgst','sgst','igst','isInter','isIgst','ref','supplier','roundOff','name','damageItcReversal','paidAmount','method','supplierReturnGstAmount','supplierReturnRefund','tdsWithheld'], $dateFrom, $dateTo) : $emptyRows();
        $fixedAssets = ($needs(['Purchase']) || $needs(['Payment']) || $needs(['Fixed Asset'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['fixedAssets'], $financialYear, ['createdBy','id','name','category','purchaseDate','date','acceptanceDate','cost','paidAmount','method','paymentMode','payments','supplierName','tdsWithheld','tdsSection','taxableAmount','gstAmount','cgst','sgst','igst','inputGst','itcPaid','notes','acquisitions','createdAt']) : $emptyRows();
        $payments = $needs(['Receipt']) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['payments'], $financialYear, ['createdBy','id','date','amount','ref','customerName','invoiceNo','inv','method'], $dateFrom, $dateTo) : $emptyRows();
        $otherEarnings = $needs(['Receipt']) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['otherEarnings'], $financialYear, ['createdBy','id','date','amount','method','category','party','note','invoiceNo'], $dateFrom, $dateTo) : $emptyRows();
        $bankEntries = ($needs(['Receipt']) || $needs(['Payment']) || $needs(['Contra']) || $needs(['Payroll'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['bankEntries'], $financialYear, ['createdBy','id','date','category','amount','type','method','notes','account','reference'], $dateFrom, $dateTo) : $emptyRows();
        $expenses = ($needs(['Payment']) || $needs(['Journal']) || $needs(['Expense'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, ['createdBy','id','date','dueDate','payrollId','amount','cashAmount','paidAmount','payments','party','category','note','method','payMode','paymentStatus','serviceStatus','activeCycleStartMonth','frozenDueAmount','lastAccruedMonth'], $dateFrom, $dateTo) : $emptyRows();
        $payroll = ($needs(['Payroll']) || $needs(['Journal'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['payroll'], $financialYear, ['createdBy','id','date','gross','net','employee','employeeId','month','method','salaryTds','tds','pfDeduction','pfEmployee','epf','netPay','otherDeductions'], $dateFrom, $dateTo) : $emptyRows();
        $creditNotes = ($needs(['Credit Note']) || $needs(['Debit Note'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['creditNotes'], $financialYear, ['createdBy','id','date','total','type','no','customer','supplier','reason','origInv'], $dateFrom, $dateTo) : $emptyRows();
        $losses = ($needs(['Journal']) || $needs(['Payment']) || $needs(['Loss'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['losses'], $financialYear, ['createdBy','id','date','amount','method','category','note','stockMoveId','productName','qty','itcReversal','createdAt'], $dateFrom, $dateTo) : $emptyRows();
        $loans = ($needs(['Receipt']) || $needs(['Payment']) || $needs(['Loan'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['loans'], $financialYear, ['createdBy','id','date','amount','type','lender','supplier','party','method','note'], $dateFrom, $dateTo) : $emptyRows();
        $gstPayments = ($needs(['Payment']) || $needs(['Tax Payment']) || $needs(['Journal'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['gstPayments'], $financialYear, ['createdBy','id','date','amount','ref','note','taxHead','method'], $dateFrom, $dateTo) : $emptyRows();
        $incomeTaxPayments = ($needs(['Payment']) || $needs(['Tax Payment']) || $needs(['Journal'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['incomeTaxPayments'], $financialYear, ['createdBy','id','date','amount','ref','note','type','method'], $dateFrom, $dateTo) : $emptyRows();
        $tdsEntries = ($needs(['Payment']) || $needs(['Tax Payment']) || $needs(['Journal'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['tdsEntries'], $financialYear, ['createdBy','id','date','kind','section','party','amount','method','ref','sourceType','cancelled'], $dateFrom, $dateTo) : $emptyRows();
        $journalEntries = ($needs(['Contra']) || $needs(['Journal'])) ? new BillCraftRecordTableView($pdo, BILLCRAFT_TABLES['journalEntries'], $financialYear, ['createdBy','id','date','amount','voucherType','fromAccount','toAccount','debitLedger','creditLedger','no','narration'], $dateFrom, $dateTo) : $emptyRows();

        // Build vouchers into the permanent, indexed projection. A source-revision
        // key makes the projection immutable for this snapshot and reusable by all
        // users; no per-request TEMPORARY TABLE or table-wide lock is required.
        $voucherBuffer = [];
        $flushVoucherBuffer = static function() use (&$voucherBuffer, $pdo): void {
            if (!$voucherBuffer) return;
            $tuple = "(?, ?, 'daybook', ?, ?, ?, ?, ?, ?, ?)";
            $sql = 'INSERT INTO billcraft_ledger_entries (projection_key, financial_year, ledger_kind, source_revision, entry_date, voucher_no, voucher_type, debit, credit, payload) VALUES ' . implode(',', array_fill(0, count($voucherBuffer), $tuple));
            $params = [];
            foreach ($voucherBuffer as $row) array_push($params, ...$row);
            $pdo->prepare($sql)->execute($params);
            $voucherBuffer = [];
        };
        $addVoucher = static function(array $voucher) use (&$voucherBuffer, $flushVoucherBuffer, $dateFrom, $dateTo, $voucherType, $projectionKey, $financialYear, $sourceRevision): void {
            $date = (string)($voucher['date'] ?? '');
            if ($dateFrom !== null && trim($dateFrom) !== '' && ($date === '' || $date < trim($dateFrom))) return;
            if ($dateTo !== null && trim($dateTo) !== '' && ($date === '' || $date > trim($dateTo))) return;
            $debitVal = round(max(0.0, (float)($voucher['debit'] ?? 0)), 2);
            $creditVal = round(max(0.0, (float)($voucher['credit'] ?? 0)), 2);
            if ($debitVal <= 0.0001 && $creditVal <= 0.0001) return;
            $voucher['debit'] = $debitVal;
            $voucher['credit'] = $creditVal;
            $voucher['voucherType'] = (string)($voucher['vchType'] ?? 'Regular');
            $voucher['voucherNo'] = (string)($voucher['vchNo'] ?? '');
            $voucherGroup = strtolower(trim((string)($voucher['voucherGroup'] ?? '')));
            unset($voucher['voucherGroup']);
            $wantedFilter = strtolower(trim((string)($voucherType ?? '')));
            if ($wantedFilter !== '' && $wantedFilter !== 'all'
                && strtolower(trim($voucher['voucherType'])) !== $wantedFilter
                && ($voucherGroup === '' || $voucherGroup !== $wantedFilter)) return;
            $voucherBuffer[] = [
                $projectionKey, $financialYear, $sourceRevision, $date,
                (string)($voucher['vchNo'] ?? ''), (string)$voucher['voucherType'],
                $debitVal, $creditVal,
                json_encode($voucher, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ];
            if (count($voucherBuffer) >= 500) $flushVoucherBuffer();
        };

        // 1. Sales Invoices (F8) — Customer A/c Debited (Dr)
        foreach ($invoices as $inv) {
            if (!empty($inv['openingBalance']) || ($inv['invType'] ?? '') === 'Proforma Invoice') continue;
            $d = (string)($inv['date'] ?? '');
            $total = max(0.0, (float)($inv['total'] ?? $inv['grandTotal'] ?? 0));
            $taxable = (float)($inv['taxable'] ?? 0);
            $cgst = (float)($inv['cgst'] ?? 0); $sgst = (float)($inv['sgst'] ?? 0); $igst = (float)($inv['igst'] ?? 0);
            $gst = (float)($inv['gst'] ?? 0);
            if ($gst <= 0.005) $gst = $cgst + $sgst + $igst;
            if ($cgst + $sgst + $igst <= 0.005 && $gst > 0.005) {
                if (!empty($inv['isInter']) || !empty($inv['isIgst'])) $igst = $gst;
                else { $cgst = round($gst / 2, 2); $sgst = $cgst; }
            }
            $addVoucher([
                'id' => (string)($inv['id'] ?? ''),
                'createdBy' => $inv['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Sales',
                'vchNo' => (string)($inv['no'] ?? 'INV'),
                'particulars' => (string)($inv['customer'] ?? 'Customer'),
                'account' => 'Sales A/c',
                'debit' => $total,
                'credit' => 0.0,
                'amount' => $total,
                'taxable' => $taxable, 'gst' => $gst, 'cgst' => $cgst, 'sgst' => $sgst, 'igst' => $igst,
                'roundOff' => (float)($inv['roundOff'] ?? 0), 'isInter' => !empty($inv['isInter']) || !empty($inv['isIgst']),
                'narration' => 'Sales Bill (Customer Dr) · Taxable ₹' . number_format($taxable, 2) . ' · GST ₹' . number_format($gst, 2),
                'status' => 'Regular'
            ]);
        }

        // 2. Purchases (F9) — Supplier A/c Credited (Cr); any upfront Payment (F5) Debited (Dr)
        $purchaseIds = [];
        foreach ($purchases as $p) {
            $purchaseIds[(string)($p['id'] ?? '')] = true;
            if (!empty($p['moveId'])) $purchaseIds[(string)$p['moveId']] = true;
            $d = (string)($p['date'] ?? '');
            $total = max(0.0, (float)($p['total'] ?? $p['grandTotal'] ?? 0));
            $taxable = (float)($p['taxable'] ?? 0);
            $cgst = (float)($p['cgst'] ?? 0); $sgst = (float)($p['sgst'] ?? 0); $igst = (float)($p['igst'] ?? 0);
            $gst = (float)($p['gstAmount'] ?? 0);
            if ($gst <= 0.005) $gst = (float)($p['inputGst'] ?? 0);
            if ($gst <= 0.005) $gst = $cgst + $sgst + $igst;
            if ($cgst + $sgst + $igst <= 0.005 && $gst > 0.005) {
                if (!empty($p['isInter']) || !empty($p['isIgst'])) $igst = $gst;
                else { $cgst = round($gst / 2, 2); $sgst = $cgst; }
            }
            $billNo = trim((string)($p['billNo'] ?? ($p['ref'] ?? ''))) ?: 'PUR';
            $supplierName = trim((string)($p['supplierName'] ?? ($p['supplier'] ?? ''))) ?: 'Supplier';
            $addVoucher([
                'id' => (string)($p['id'] ?? ''),
                'createdBy' => $p['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Purchase',
                'vchNo' => $billNo,
                'particulars' => $supplierName,
                'account' => 'Purchase A/c',
                'debit' => 0.0,
                'credit' => $total,
                'amount' => $total,
                'taxable' => $taxable, 'gst' => $gst, 'cgst' => $cgst, 'sgst' => $sgst, 'igst' => $igst,
                'roundOff' => (float)($p['roundOff'] ?? 0), 'isInter' => !empty($p['isInter']) || !empty($p['isIgst']),
                'narration' => 'Purchase Bill (Supplier Cr): ' . ((string)($p['productName'] ?? 'Goods')) . ' · Taxable ₹' . number_format($taxable, 2) . ' · GST ₹' . number_format($gst, 2),
                'status' => (string)($p['status'] ?? 'Recorded')
            ]);
            $payMethod = trim((string)($p['method'] ?? ($p['payMode'] ?? 'Credit')));
            $paid = array_key_exists('paidAmount', $p) && $p['paidAmount'] !== null
                ? max(0.0, (float)$p['paidAmount'])
                : (strcasecmp($payMethod, 'Credit') === 0 ? 0.0 : $total);
            $paid = min($total, round($paid, 2));
            if ($paid > 0.005) {
                $modeLabel = ($payMethod !== '' && strcasecmp($payMethod, 'Credit') !== 0) ? $payMethod : 'Cash';
                $addVoucher([
                    'id' => (string)($p['id'] ?? '') . '-pmt',
                    'createdBy' => $p['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Payment',
                    'vchNo' => 'PMT-' . $billNo,
                    'particulars' => $supplierName,
                    'account' => $modeLabel,
                    'debit' => $paid,
                    'credit' => 0.0,
                    'amount' => $paid,
                    'narration' => 'Purchase Payment (Dr) against Bill ' . $billNo . ' via ' . $modeLabel,
                    'status' => ($paid + 0.005 >= $total) ? 'Paid' : 'Partial Payment'
                ]);
            }
        }
        foreach ($moves as $m) {
            if (($m['type'] ?? '') !== 'Purchase' || isset($purchaseIds[(string)($m['id'] ?? '')])) continue;
            $d = (string)($m['date'] ?? '');
            $cost = max(0.0, (float)($m['cost'] ?? ((float)($m['qty'] ?? 0) * (float)($m['buy'] ?? 0))));
            $tax = max(0.0, (float)($m['gstAmount'] ?? ($m['taxAmount'] ?? $m['inputGst'] ?? 0)));
            if ($tax <= 0.005) $tax = max(0.0, (float)($m['inputGst'] ?? 0), $cost * (float)($m['gst'] ?? 0) / 100);
            $tot = round($cost + $tax, 2);
            $cgst = (float)($m['cgst'] ?? 0); $sgst = (float)($m['sgst'] ?? 0); $igst = (float)($m['igst'] ?? 0);
            if ($cgst + $sgst + $igst <= 0.005 && $tax > 0.005) {
                if (!empty($m['isInter']) || !empty($m['isIgst'])) $igst = $tax;
                else { $cgst = round($tax / 2, 2); $sgst = $cgst; }
            }
            $refNo = trim((string)($m['ref'] ?? '')) ?: 'PUR-MOVE';
            $supplierName = trim((string)($m['supplier'] ?? '')) ?: 'Supplier';
            $addVoucher([
                'id' => (string)($m['id'] ?? ''),
                'createdBy' => $m['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Purchase',
                'vchNo' => $refNo,
                'particulars' => $supplierName,
                'account' => 'Purchase A/c',
                'debit' => 0.0,
                'credit' => $tot,
                'amount' => $tot,
                'taxable' => $cost, 'gst' => $tax, 'cgst' => $cgst, 'sgst' => $sgst, 'igst' => $igst,
                'roundOff' => (float)($m['roundOff'] ?? 0), 'isInter' => !empty($m['isInter']) || !empty($m['isIgst']),
                'narration' => 'Stock Purchase (Supplier Cr): ' . ((string)($m['name'] ?? 'Product')) . ' · Qty ' . ((float)($m['qty'] ?? 0)),
                'status' => 'Stock In'
            ]);
            $payMethod = trim((string)($m['method'] ?? 'Cash'));
            $paid = array_key_exists('paidAmount', $m) && $m['paidAmount'] !== null
                ? max(0.0, (float)$m['paidAmount'])
                : (strcasecmp($payMethod, 'Credit') === 0 ? 0.0 : $tot);
            $paid = min($tot, round($paid, 2));
            if ($paid > 0.005) {
                $modeLabel = ($payMethod !== '' && strcasecmp($payMethod, 'Credit') !== 0) ? $payMethod : 'Cash';
                $addVoucher([
                    'id' => (string)($m['id'] ?? '') . '-pmt',
                    'createdBy' => $m['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Payment',
                    'vchNo' => 'PMT-' . $refNo,
                    'particulars' => $supplierName,
                    'account' => $modeLabel,
                    'debit' => $paid,
                    'credit' => 0.0,
                    'amount' => $paid,
                    'narration' => 'Stock Purchase Payment (Dr) against ' . $refNo . ' via ' . $modeLabel,
                    'status' => ($paid + 0.005 >= $tot) ? 'Paid' : 'Partial Payment'
                ]);
            }
        }

        // 2b. Fixed Asset Acquisitions (Supplier / Capital Purchase Cr + Immediate Payment Dr)
        foreach ($fixedAssets as $asset) {
            $assetId = (string)($asset['id'] ?? '');
            $assetName = trim((string)($asset['name'] ?? '')) ?: 'Fixed Asset';
            $assetCat = trim((string)($asset['category'] ?? '')) ?: 'Asset';
            foreach (bcFixedAssetAcquisitions($asset) as $acqIdx => $acq) {
                if (!is_array($acq)) continue;
                $acqDate = bcFixedAssetValidDate($acq, ['purchaseDate', 'date', 'acceptanceDate'])
                    ?: bcFixedAssetValidDate($asset, ['purchaseDate', 'date', 'acceptanceDate']);
                if ($acqDate === '') continue;
                $acqId = trim((string)($acq['id'] ?? '')) ?: ($assetId . '-acq' . $acqIdx);
                $cost = round(max(0.0, (float)($acq['cost'] ?? ($asset['cost'] ?? 0))), 2);
                if ($cost <= 0.005) continue;
                $tdsWithheld = round(max(0.0, (float)($acq['tdsWithheld'] ?? ($asset['tdsWithheld'] ?? 0))), 2);
                $netPayable = round(max(0.0, $cost - $tdsWithheld), 2);
                $supplierName = trim((string)($acq['supplierName'] ?? ($asset['supplierName'] ?? ''))) ?: 'Supplier';
                $payMode = trim((string)($acq['paymentMode'] ?? ($acq['method'] ?? ($asset['paymentMode'] ?? ($asset['method'] ?? 'Credit')))));
                $isCredit = $payMode === '' || stripos($payMode, 'credit') !== false;
                $cleanId = preg_replace('/[^a-zA-Z0-9]/', '', $acqId) ?: preg_replace('/[^a-zA-Z0-9]/', '', $assetId);
                $vchNo = 'AST-' . strtoupper(substr($cleanId, 0, 8));
                $taxable = round(max(0.0, (float)($acq['taxableAmount'] ?? ($cost - (float)($acq['gstAmount'] ?? ($asset['gstAmount'] ?? 0))))), 2);
                $gstAmt = round(max(0.0, (float)($acq['gstAmount'] ?? ($asset['gstAmount'] ?? 0))), 2);
                $itcEligible = !empty($acq['itcPaid']);

                $acqPayments = is_array($acq['payments'] ?? null) ? $acq['payments'] : [];
                $paidTotal = 0.0;
                if ($acqPayments) {
                    foreach ($acqPayments as $ap) {
                        if (is_array($ap)) $paidTotal += max(0.0, (float)($ap['amount'] ?? 0));
                    }
                } elseif (array_key_exists('paidAmount', $acq) && $acq['paidAmount'] !== null) {
                    $paidTotal = max(0.0, (float)$acq['paidAmount']);
                } elseif (!$isCredit) {
                    $paidTotal = $netPayable;
                }
                $paidTotal = round(min($netPayable, $paidTotal), 2);

                if ($netPayable > 0.005) {
                    $addVoucher([
                        'id' => 'fa-cr-' . $acqId,
                        'createdBy' => $asset['createdBy'] ?? null,
                        'date' => $acqDate,
                        'vchType' => 'Purchase',
                        'voucherGroup' => 'fixed asset',
                        'vchNo' => $vchNo,
                        'particulars' => $supplierName . ' (' . $assetName . ')',
                        'account' => 'Fixed Assets - ' . $assetCat,
                        'debitLedger' => 'Fixed Assets - ' . $assetCat,
                        'creditLedger' => $supplierName,
                        'debit' => 0.0,
                        'credit' => $netPayable,
                        'amount' => $netPayable,
                        'taxable' => $taxable,
                        'gst' => $gstAmt,
                        'cgst' => round((float)($acq['cgst'] ?? 0), 2),
                        'sgst' => round((float)($acq['sgst'] ?? 0), 2),
                        'igst' => round((float)($acq['igst'] ?? 0), 2),
                        'narration' => 'Fixed Asset Purchase (Supplier Cr): ' . $assetName . ' (' . $assetCat . ') · Cost ₹' . number_format($cost, 2) . ($tdsWithheld > 0.005 ? ' · TDS ₹' . number_format($tdsWithheld, 2) : '') . ($itcEligible ? ' · ITC Eligible' : ''),
                        'status' => ($paidTotal + 0.005 >= $netPayable) ? 'Paid' : ($paidTotal > 0.005 ? 'Partial Payment' : 'Supplier Credit')
                    ]);
                }

                if ($acqPayments) {
                    foreach ($acqPayments as $pIdx => $ap) {
                        if (!is_array($ap)) continue;
                        $pAmt = round(max(0.0, (float)($ap['amount'] ?? 0)), 2);
                        if ($pAmt <= 0.005) continue;
                        $pDate = bcFixedAssetValidDate($ap, ['date']) ?: $acqDate;
                        $pMode = trim((string)($ap['method'] ?? $payMode)) ?: 'Bank Transfer';
                        if (stripos($pMode, 'credit') !== false) $pMode = 'Bank Transfer';
                        $addVoucher([
                            'id' => 'fa-pmt-' . $acqId . '-' . $pIdx,
                            'createdBy' => $asset['createdBy'] ?? null,
                            'date' => $pDate,
                            'vchType' => 'Payment',
                            'voucherGroup' => 'fixed asset',
                            'vchNo' => 'PMT-' . $vchNo,
                            'particulars' => $supplierName . ' (' . $assetName . ')',
                            'account' => $pMode,
                            'debit' => $pAmt,
                            'credit' => 0.0,
                            'amount' => $pAmt,
                            'narration' => 'Fixed Asset Payment (Dr): ' . $assetName . ' via ' . $pMode,
                            'status' => ($paidTotal + 0.005 >= $netPayable) ? 'Paid' : 'Partial Payment'
                        ]);
                    }
                } elseif ($paidTotal > 0.005) {
                    $pMode = (!$isCredit && $payMode !== '') ? $payMode : 'Bank Transfer';
                    $addVoucher([
                        'id' => 'fa-pmt-' . $acqId,
                        'createdBy' => $asset['createdBy'] ?? null,
                        'date' => $acqDate,
                        'vchType' => 'Payment',
                        'voucherGroup' => 'fixed asset',
                        'vchNo' => 'PMT-' . $vchNo,
                        'particulars' => $supplierName . ' (' . $assetName . ')',
                        'account' => $pMode,
                        'debit' => $paidTotal,
                        'credit' => 0.0,
                        'amount' => $paidTotal,
                        'narration' => 'Fixed Asset Payment (Dr): ' . $assetName . ' via ' . $pMode,
                        'status' => ($paidTotal + 0.005 >= $netPayable) ? 'Paid' : 'Partial Payment'
                    ]);
                }
            }
        }

        // 3. Customer Receipts & Other Income (F6) — Party Credited (Cr)
        foreach ($payments as $pay) {
            $d = (string)($pay['date'] ?? '');
            $amt = max(0.0, (float)($pay['amount'] ?? 0));
            $addVoucher([
                'id' => (string)($pay['id'] ?? ''),
                'createdBy' => $pay['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Receipt',
                'vchNo' => (string)(($pay['ref'] ?? '') ?: ('REC-' . substr((string)($pay['id'] ?? ''), 0, 8))),
                'particulars' => (string)($pay['customerName'] ?? 'Customer'),
                'account' => (string)($pay['method'] ?? 'Bank Transfer'),
                'debit' => 0.0,
                'credit' => $amt,
                'amount' => $amt,
                'narration' => 'Receipt (Customer Cr) · Inv #' . ((string)($pay['invoiceNo'] ?? ($pay['inv'] ?? ''))) . ' via ' . ((string)($pay['method'] ?? 'Bank')),
                'status' => 'Received'
            ]);
        }
        foreach ($otherEarnings as $oe) {
            $d = (string)($oe['date'] ?? '');
            $amt = max(0.0, (float)($oe['amount'] ?? 0));
            $party = trim((string)($oe['party'] ?? '')) ?: trim((string)($oe['category'] ?? '')) ?: 'Other Income';
            $addVoucher([
                'id' => 'oe-' . (string)($oe['id'] ?? ''),
                'createdBy' => $oe['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Receipt',
                'vchNo' => 'INC-' . substr((string)($oe['id'] ?? ''), 0, 8),
                'particulars' => $party,
                'account' => (string)($oe['method'] ?? 'Cash'),
                'debit' => 0.0,
                'credit' => $amt,
                'amount' => $amt,
                'narration' => trim((string)($oe['note'] ?? '')) ?: (string)($oe['category'] ?? 'Other Income Received'),
                'status' => 'Received'
            ]);
        }

        // 4. Contra, Bank Transfers & Return Refunds (F4 / F6 / F5)
        foreach ($bankEntries as $b) {
            $cat = (string)($b['category'] ?? '');
            $d = (string)($b['date'] ?? '');
            $amt = max(0.0, (float)($b['amount'] ?? 0));
            $vchNo = (string)($b['reference'] ?: ('BNK-' . substr((string)($b['id'] ?? ''), 0, 8)));
            $method = (string)($b['method'] ?? 'Bank Transfer');
            if ($cat === 'other-deduction-government-remittance') {
                $addVoucher([
                    'id' => (string)($b['id'] ?? ''),
                    'createdBy' => $b['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Payment',
                    'voucherGroup' => 'payroll',
                    'vchNo' => $vchNo,
                    'particulars' => 'Employee Deduction Remittance',
                    'account' => $method,
                    'debit' => $amt,
                    'credit' => 0.0,
                    'amount' => $amt,
                    'narration' => (string)($b['notes'] ?: 'Employee deduction remitted to authority (Dr)'),
                    'status' => 'Paid'
                ]);
                continue;
            }
            if ($cat === 'employee-pf-epfo-deposit') {
                $addVoucher([
                    'id' => (string)($b['id'] ?? ''),
                    'createdBy' => $b['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Payment',
                    'voucherGroup' => 'payroll',
                    'vchNo' => $vchNo,
                    'particulars' => 'EPFO / PF Challan Remittance',
                    'account' => $method,
                    'debit' => $amt,
                    'credit' => 0.0,
                    'amount' => $amt,
                    'narration' => (string)($b['notes'] ?: 'Employee PF paid to EPFO (Dr)'),
                    'status' => 'Paid'
                ]);
                continue;
            }
            if (str_contains($cat, 'remittance')) continue;
            if ($cat === 'customer-return-refund') {
                $addVoucher([
                    'id' => (string)($b['id'] ?? ''),
                    'createdBy' => $b['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Payment',
                    'vchNo' => $vchNo,
                    'particulars' => 'Customer Return Refund',
                    'account' => $method,
                    'debit' => $amt,
                    'credit' => 0.0,
                    'amount' => $amt,
                    'narration' => (string)($b['notes'] ?: 'Customer credit note refund paid'),
                    'status' => 'Refund Paid'
                ]);
                continue;
            }
            if ($cat === 'supplier-stock-return-refund') {
                $addVoucher([
                    'id' => (string)($b['id'] ?? ''),
                    'createdBy' => $b['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Receipt',
                    'vchNo' => $vchNo,
                    'particulars' => 'Supplier Return Refund',
                    'account' => $method,
                    'debit' => 0.0,
                    'credit' => $amt,
                    'amount' => $amt,
                    'narration' => (string)($b['notes'] ?: 'Supplier return refund received'),
                    'status' => 'Refund Received'
                ]);
                continue;
            }
            $type = (string)($b['type'] ?? 'Deposit');
            $isDeposit = strcasecmp($type, 'Deposit') === 0;
            $isCash = stripos($method, 'cash') !== false || stripos((string)($b['notes'] ?? ''), 'cash') !== false;
            if ($isCash) {
                $bankLabel = trim((string)($b['account'] ?? 'Bank')) ?: 'Bank Account';
                $drSide = $isDeposit ? $bankLabel : 'Cash Account';
                $crSide = $isDeposit ? 'Cash Account' : $bankLabel;
                $addVoucher([
                    'id' => (string)($b['id'] ?? '') . '-cr',
                    'createdBy' => $b['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Contra',
                    'vchNo' => $vchNo,
                    'particulars' => $crSide . ' (Cr)',
                    'account' => $crSide,
                    'debit' => 0.0,
                    'credit' => $amt,
                    'amount' => $amt,
                    'narration' => (string)($b['notes'] ?: ('Contra Transfer · ' . $crSide . ' -> ' . $drSide)),
                    'status' => 'Cleared'
                ]);
                $addVoucher([
                    'id' => (string)($b['id'] ?? '') . '-dr',
                    'createdBy' => $b['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Contra',
                    'vchNo' => $vchNo,
                    'particulars' => $drSide . ' (Dr)',
                    'account' => $drSide,
                    'debit' => $amt,
                    'credit' => 0.0,
                    'amount' => $amt,
                    'narration' => (string)($b['notes'] ?: ('Contra Transfer · ' . $crSide . ' -> ' . $drSide)),
                    'status' => 'Cleared'
                ]);
            } else {
                $vchType = $isDeposit ? 'Receipt' : 'Payment';
                $addVoucher([
                    'id' => (string)($b['id'] ?? ''),
                    'createdBy' => $b['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => $vchType,
                    'vchNo' => $vchNo,
                    'particulars' => ((string)($b['account'] ?? 'Bank')) . ($isDeposit ? ' (Deposit)' : ' (Withdrawal)'),
                    'account' => 'Bank Account',
                    'debit' => $isDeposit ? 0.0 : $amt,
                    'credit' => $isDeposit ? $amt : 0.0,
                    'amount' => $amt,
                    'narration' => (string)($b['notes'] ?: ($vchType . ' entry')),
                    'status' => 'Cleared'
                ]);
            }
        }

        // 5. Expenses (Accrued Payable Cr + Settled Payment Dr)
        foreach ($expenses as $e) {
            if (!empty($e['payrollId'])) continue;
            $d = (string)($e['date'] ?? '');
            $expId = (string)($e['id'] ?? '');
            $catLabel = trim((string)($e['category'] ?? '')) ?: 'General Expense';
            $partyName = trim((string)($e['party'] ?? '')) ?: 'Vendor';
            $partyLabel = $partyName . ' (' . $catLabel . ')';
            $cycle = bcComputeExpenseCycleState($e, $financialYear);
            $billPayable = round(max((float)$cycle['totalDue'], (float)$cycle['paidAmount']), 2);
            $paymentStatus = strtolower(trim((string)$cycle['paymentStatus']));
            if ($billPayable > 0.005) {
                $addVoucher([
                    'id' => 'exp-cr-' . $expId,
                    'createdBy' => $e['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Journal',
                    'voucherGroup' => 'expense',
                    'vchNo' => 'EXP-CR-' . substr($expId, 0, 8),
                    'particulars' => $partyLabel,
                    'account' => $catLabel . ' Payable A/c',
                    'debitLedger' => $catLabel . ' A/c',
                    'creditLedger' => $partyLabel,
                    'debit' => 0.0,
                    'credit' => $billPayable,
                    'amount' => $billPayable,
                    'narration' => trim((string)(($e['note'] ?? '') ?: $catLabel)) . ' · Payable (Cr)' . ($cycle['advanceAmount'] > 0.005 ? ' (incl. Advance)' : ''),
                    'status' => $paymentStatus === 'paid' ? 'Booked' : 'Payable'
                ]);
            }
            $expensePayments = is_array($e['payments'] ?? null) ? $e['payments'] : [];
            if ($expensePayments) {
                foreach ($expensePayments as $idx => $ep) {
                    if (!is_array($ep)) continue;
                    $pAmt = max(0.0, (float)($ep['amount'] ?? 0));
                    if ($pAmt <= 0.005) continue;
                    $pDate = trim((string)($ep['date'] ?? '')) ?: $d;
                    $pMethod = (string)($ep['method'] ?? ($e['method'] ?? 'Cash'));
                    $pNote = trim((string)($ep['note'] ?? ''));
                    $addVoucher([
                        'id' => $expId . '-p' . $idx,
                        'createdBy' => $ep['createdBy'] ?? ($e['createdBy'] ?? null),
                        'date' => $pDate,
                        'vchType' => 'Payment',
                        'voucherGroup' => 'expense',
                        'vchNo' => 'EXP-' . substr($expId, 0, 8),
                        'particulars' => $partyLabel,
                        'account' => $pMethod,
                        'debit' => $pAmt,
                        'credit' => 0.0,
                        'amount' => $pAmt,
                        'narration' => trim((string)(($e['note'] ?? '') ?: $catLabel)) . ($pNote !== '' ? ' · ' . $pNote : '') . ' · Paid (Dr) via ' . $pMethod,
                        'status' => 'Paid'
                    ]);
                }
            } elseif ($paymentStatus !== 'unpaid') {
                $rawPaid = array_key_exists('paidAmount', $e) && $e['paidAmount'] !== null
                    ? max(0.0, (float)$e['paidAmount'])
                    : ($paymentStatus === 'partially paid' ? 0.0 : $billPayable);
                if ($rawPaid > 0.005) {
                    $addVoucher([
                        'id' => $expId,
                        'createdBy' => $e['createdBy'] ?? null,
                        'date' => $d,
                        'vchType' => 'Payment',
                        'voucherGroup' => 'expense',
                        'vchNo' => 'EXP-' . substr($expId, 0, 8),
                        'particulars' => $partyLabel,
                        'account' => (string)($e['method'] ?? ($e['payMode'] ?? $catLabel)),
                        'debit' => $rawPaid,
                        'credit' => 0.0,
                        'amount' => $rawPaid,
                        'narration' => trim((string)(($e['note'] ?? '') ?: $catLabel)) . ' · Paid (Dr)',
                        'status' => (string)($e['paymentStatus'] ?? 'Paid')
                    ]);
                }
            }
        }

        // 6. Payroll & Salaries (Event-Driven: Salary Payable Cr + Salary Paid Dr on Payroll Save)
        foreach ($payroll as $pr) {
            $d = (string)($pr['date'] ?? '');
            $prId = (string)($pr['id'] ?? '');
            $prMonth = (string)($pr['month'] ?? '');
            $empName = trim((string)($pr['employee'] ?? '')) ?: 'Employee';
            $gross = round(max(0.0, (float)($pr['gross'] ?? 0)), 2);
            $pfDed = round(max(0.0, (float)($pr['pfDeduction'] ?? $pr['pfEmployee'] ?? $pr['epf'] ?? 0)), 2);
            $salTds = round(max(0.0, (float)($pr['salaryTds'] ?? $pr['tds'] ?? 0)), 2);
            $otherDed = round(max(0.0, (float)($pr['otherDeductions'] ?? 0)), 2);
            $netPaid = round(max(0.0, (float)($pr['net'] ?? $pr['netPay'] ?? ($gross - $pfDed - $salTds - $otherDed))), 2);
            $payMethod = trim((string)($pr['method'] ?? 'Bank Transfer')) ?: 'Bank Transfer';

            if ($netPaid > 0.005) {
                $addVoucher([
                    'id' => 'sal-cr-' . $prId,
                    'createdBy' => $pr['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Journal',
                    'voucherGroup' => 'payroll',
                    'vchNo' => 'SAL-CR-' . substr($prId, 0, 8),
                    'particulars' => $empName,
                    'account' => 'Salary Payable A/c',
                    'debitLedger' => 'Salaries & Wages',
                    'creditLedger' => $empName . ' (Salary Payable)',
                    'debit' => 0.0,
                    'credit' => $netPaid,
                    'amount' => $netPaid,
                    'narration' => 'Salary Payable Booked (Cr) · Month ' . $prMonth . ' · Gross ₹' . number_format($gross, 2) . ' · Net ₹' . number_format($netPaid, 2),
                    'status' => 'Settled'
                ]);
                $addVoucher([
                    'id' => $prId,
                    'createdBy' => $pr['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Payroll',
                    'voucherGroup' => 'payroll',
                    'vchNo' => 'PAY-' . substr($prId, 0, 8),
                    'particulars' => $empName,
                    'account' => 'Salaries & Wages',
                    'debit' => $netPaid,
                    'credit' => 0.0,
                    'amount' => $netPaid,
                    'narration' => 'Salary Paid (Dr) via ' . $payMethod . ' · Month ' . $prMonth . ' · Gross ₹' . number_format($gross, 2) . ' · Net ₹' . number_format($netPaid, 2) . ' · TDS ₹' . number_format($salTds, 2) . ' · PF ₹' . number_format($pfDed, 2),
                    'status' => 'Paid'
                ]);
            }
            if ($pfDed > 0.005) {
                $addVoucher([
                    'id' => 'pf-cr-' . $prId,
                    'createdBy' => $pr['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Journal',
                    'voucherGroup' => 'payroll',
                    'vchNo' => 'PF-CR-' . substr($prId, 0, 8),
                    'particulars' => 'Employee PF Payable (' . $empName . ')',
                    'account' => 'Employee PF Payable A/c',
                    'debitLedger' => 'Salaries & Wages',
                    'creditLedger' => 'Employee PF Payable A/c',
                    'debit' => 0.0,
                    'credit' => $pfDed,
                    'amount' => $pfDed,
                    'narration' => 'EPF Deduction Payable (Cr) · Month ' . $prMonth,
                    'status' => 'Payable'
                ]);
            }
            if ($otherDed > 0.005) {
                $addVoucher([
                    'id' => 'oded-cr-' . $prId,
                    'createdBy' => $pr['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Journal',
                    'voucherGroup' => 'payroll',
                    'vchNo' => 'DED-CR-' . substr($prId, 0, 8),
                    'particulars' => 'Employee Other Deduction Payable (' . $empName . ')',
                    'account' => 'Employee Deductions Payable A/c',
                    'debitLedger' => 'Salaries & Wages',
                    'creditLedger' => 'Employee Deductions Payable A/c',
                    'debit' => 0.0,
                    'credit' => $otherDed,
                    'amount' => $otherDed,
                    'narration' => 'Salary Deduction Withheld (Cr) · Month ' . $prMonth,
                    'status' => 'Payable'
                ]);
            }
        }

        // 7. Credit Notes (Alt+F6 -> Cr Customer) & Debit Notes (Alt+F5 -> Dr Supplier)
        foreach ($creditNotes as $cn) {
            $d = (string)($cn['date'] ?? '');
            $tot = max(0.0, (float)($cn['total'] ?? 0));
            $type = (string)($cn['type'] ?? 'Credit Note');
            $isDebitNote = strcasecmp($type, 'Debit Note') === 0;
            $addVoucher([
                'id' => (string)($cn['id'] ?? ''),
                'createdBy' => $cn['createdBy'] ?? null,
                'date' => $d,
                'vchType' => $isDebitNote ? 'Debit Note' : 'Credit Note',
                'vchNo' => (string)($cn['no'] ?? ($isDebitNote ? 'DN' : 'CN')),
                'particulars' => (string)($isDebitNote ? ($cn['supplier'] ?? ($cn['customer'] ?? 'Supplier')) : ($cn['customer'] ?? ($cn['supplier'] ?? 'Customer'))),
                'account' => $isDebitNote ? 'Purchase Return' : 'Sales Return',
                'debit' => $isDebitNote ? $tot : 0.0,
                'credit' => $isDebitNote ? 0.0 : $tot,
                'amount' => $tot,
                'narration' => (string)($cn['reason'] ?? ($type . ' adjustment against ' . ($cn['origInv'] ?? 'bill'))),
                'status' => 'Approved'
            ]);
        }
        foreach ($moves as $m) {
            if (($m['type'] ?? '') !== 'Supplier Return') continue;
            $d = (string)($m['date'] ?? '');
            $base = max(0.0, (float)($m['cost'] ?? ((float)($m['qty'] ?? 0) * (float)($m['buy'] ?? 0))));
            $gstAmt = max(0.0, (float)($m['supplierReturnGstAmount'] ?? 0));
            $returnTot = round($base + $gstAmt, 2);
            if ($returnTot <= 0.005) continue;
            $addVoucher([
                'id' => 'dn-' . (string)($m['id'] ?? ''),
                'createdBy' => $m['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Debit Note',
                'vchNo' => trim((string)($m['ref'] ?? '')) ?: ('DN-' . substr((string)($m['id'] ?? ''), 0, 8)),
                'particulars' => trim((string)($m['supplier'] ?? '')) ?: 'Supplier',
                'account' => 'Purchase Return',
                'debit' => $returnTot,
                'credit' => 0.0,
                'amount' => $returnTot,
                'narration' => 'Supplier Stock Return (Debit Note Dr) · ' . ((string)($m['name'] ?? 'Product')) . ' · Qty ' . abs((float)($m['qty'] ?? 0)),
                'status' => 'Returned'
            ]);
        }

        // 7b. Damaged Stock / Loss Vouchers (Stock Journal F7 — Paired Dr/Cr Lines)
        foreach ($moves as $m) {
            $mType = (string)($m['type'] ?? '');
            if (!in_array($mType, ['Damaged', 'Replacement', 'Removed'], true)) continue;
            $d = (string)($m['date'] ?? '');
            $cost = max(0.0, (float)($m['cost'] ?? 0));
            $itcRev = max(0.0, (float)($m['damageItcReversal'] ?? 0));
            $tot = round($cost + $itcRev, 2);
            if ($tot <= 0.001) continue;
            $lossNarration = 'Damaged Stock: ' . ((string)($m['name'] ?? 'Product')) . ' (Qty ' . abs((float)($m['qty'] ?? 0)) . ') · Cost ₹' . number_format($cost, 2) . ($itcRev > 0 ? ' · Sec 17(5)(h) ITC Reversal ₹' . number_format($itcRev, 2) : '');
            $lossNo = 'LOSS-' . substr((string)($m['id'] ?? ''), 0, 8);
            $addVoucher([
                'id' => (string)($m['id'] ?? '') . '-cr',
                'createdBy' => $m['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Journal',
                'vchNo' => $lossNo,
                'particulars' => 'Stock Write-Off / Inventory (Cr)',
                'account' => 'Closing Stock A/c',
                'debit' => 0.0,
                'credit' => $tot,
                'amount' => $tot,
                'narration' => $lossNarration,
                'status' => 'Loss Recorded'
            ]);
            $addVoucher([
                'id' => (string)($m['id'] ?? '') . '-dr',
                'createdBy' => $m['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Journal',
                'vchNo' => $lossNo,
                'particulars' => 'Damaged Stock Loss (Dr): ' . ((string)($m['name'] ?? 'Product')),
                'account' => 'Loss on Damaged Goods A/c',
                'debit' => $tot,
                'credit' => 0.0,
                'amount' => $tot,
                'narration' => $lossNarration,
                'status' => 'Loss Recorded'
            ]);
        }

        // 7c. Standalone Loss Register Entries (Paired Dr/Cr; skips stockMoveId rows already in 7b)
        foreach ($losses as $l) {
            if (!empty($l['stockMoveId'])) continue;
            $d = (string)($l['date'] ?? '');
            $amt = round(max(0.0, (float)($l['amount'] ?? 0)), 2);
            if ($amt <= 0.005) continue;
            $lId = (string)($l['id'] ?? '');
            $cat = trim((string)($l['category'] ?? '')) ?: 'Business Loss';
            $method = trim((string)($l['method'] ?? 'Cash')) ?: 'Cash';
            $isNonCash = strcasecmp($method, 'Non-cash') === 0;
            $noteText = trim((string)($l['note'] ?? ''));
            $cleanLossId = preg_replace('/[^a-zA-Z0-9]/', '', $lId) ?: 'LOSS';
            $lossNo = 'LOSS-' . strtoupper(substr($cleanLossId, 0, 8));
            $narrDetail = $cat . ($noteText !== '' ? (' · ' . $noteText) : '');

            $addVoucher([
                'id' => 'loss-cr-' . $lId,
                'createdBy' => $l['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Journal',
                'voucherGroup' => 'loss',
                'vchNo' => $lossNo,
                'particulars' => $isNonCash ? ('Asset / Stock Write-Off (' . $cat . ')') : ($method . ' Outflow (' . $cat . ')'),
                'account' => $isNonCash ? 'Stock / Asset Write-Off A/c' : $method,
                'debitLedger' => 'Business Loss (' . $cat . ') A/c',
                'creditLedger' => $isNonCash ? 'Stock / Asset Write-Off A/c' : $method,
                'debit' => 0.0,
                'credit' => $amt,
                'amount' => $amt,
                'narration' => ($isNonCash ? 'Non-Cash Loss Write-Off (Cr) · ' : ('Loss Outflow via ' . $method . ' (Cr) · ')) . $narrDetail,
                'status' => 'Loss Recorded'
            ]);
            $addVoucher([
                'id' => 'loss-dr-' . $lId,
                'createdBy' => $l['createdBy'] ?? null,
                'date' => $d,
                'vchType' => $isNonCash ? 'Journal' : 'Payment',
                'voucherGroup' => 'loss',
                'vchNo' => $lossNo,
                'particulars' => 'Business Loss (' . $cat . ')',
                'account' => 'Loss / Write-Off (' . $cat . ') A/c',
                'debit' => $amt,
                'credit' => 0.0,
                'amount' => $amt,
                'narration' => 'Business Loss Debited to P&L (Dr) · ' . $narrDetail,
                'status' => 'Loss Recorded'
            ]);
        }

        // 8. Journal & Contra Entries (F7 / F4 — Separate Dr and Cr Ledger Lines)
        foreach ($journalEntries as $j) {
            $d = (string)($j['date'] ?? '');
            $amt = max(0.0, (float)($j['amount'] ?? 0));
            $isContra = strcasecmp((string)($j['voucherType'] ?? ''), 'Contra') === 0
                || (!empty($j['fromAccount']) && !empty($j['toAccount']));
            $drLedger = $isContra ? (string)($j['toAccount'] ?? 'Bank') : (string)($j['debitLedger'] ?? 'Dr Account');
            $crLedger = $isContra ? (string)($j['fromAccount'] ?? 'Cash') : (string)($j['creditLedger'] ?? 'Cr Account');
            $vchNo = (string)($j['no'] ?? (($isContra ? 'CTR-' : 'JRN-') . substr((string)($j['id'] ?? ''), 0, 8)));
            $vTypeLabel = $isContra ? 'Contra' : 'Journal';
            $baseNarration = (string)($j['narration'] ?: ($isContra ? ('Contra Transfer: ' . $crLedger . ' -> ' . $drLedger) : ('Journal: ' . $drLedger . ' Dr / ' . $crLedger . ' Cr')));
            $addVoucher([
                'id' => (string)($j['id'] ?? '') . '-cr',
                'createdBy' => $j['createdBy'] ?? null,
                'date' => $d,
                'vchType' => $vTypeLabel,
                'vchNo' => $vchNo,
                'particulars' => $crLedger . ' (Cr)',
                'account' => $crLedger,
                'debitLedger' => $drLedger,
                'creditLedger' => $crLedger,
                'debit' => 0.0,
                'credit' => $amt,
                'amount' => $amt,
                'narration' => $baseNarration,
                'status' => 'Posted'
            ]);
            $addVoucher([
                'id' => (string)($j['id'] ?? '') . '-dr',
                'createdBy' => $j['createdBy'] ?? null,
                'date' => $d,
                'vchType' => $vTypeLabel,
                'vchNo' => $vchNo,
                'particulars' => $drLedger . ' (Dr)',
                'account' => $drLedger,
                'debitLedger' => $drLedger,
                'creditLedger' => $crLedger,
                'debit' => $amt,
                'credit' => 0.0,
                'amount' => $amt,
                'narration' => $baseNarration,
                'status' => 'Posted'
            ]);
        }

        // 9. Taxes (Event-Driven: GST / Income Tax / TDS Liability Cr + Payment Dr on Record/Pay), Supplier Repayments & Loan Vouchers
        foreach ($gstPayments as $gp) {
            $d = (string)($gp['date'] ?? '');
            $amt = round(max(0.0, (float)($gp['amount'] ?? 0)), 2);
            if ($amt <= 0.005) continue;
            $gpId = (string)($gp['id'] ?? '');
            $vchRef = (string)($gp['ref'] ?: ('GST-' . substr($gpId, 0, 8)));
            $method = (string)($gp['method'] ?? 'Bank Transfer');
            $note = trim((string)($gp['note'] ?? ''));
            $addVoucher([
                'id' => 'gst-cr-' . $gpId,
                'createdBy' => $gp['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Journal',
                'voucherGroup' => 'tax payment',
                'vchNo' => 'GST-CR-' . substr($gpId, 0, 8),
                'particulars' => 'GST Liability Booked (' . $vchRef . ')',
                'account' => 'Duties & Taxes - GST Payable',
                'debitLedger' => 'GST Output / Adjustment A/c',
                'creditLedger' => 'Duties & Taxes - GST Payable',
                'debit' => 0.0,
                'credit' => $amt,
                'amount' => $amt,
                'narration' => 'GST Payable Booked on Challan (Cr) · ' . ($note !== '' ? $note : $vchRef),
                'status' => 'GST Settled'
            ]);
            $addVoucher([
                'id' => $gpId,
                'createdBy' => $gp['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Payment',
                'voucherGroup' => 'tax payment',
                'vchNo' => $vchRef,
                'particulars' => 'GST Government Challan (PMT-06)',
                'account' => 'Duties & Taxes - GST',
                'debit' => $amt,
                'credit' => 0.0,
                'amount' => $amt,
                'narration' => $note !== '' ? $note : ('GST Challan Payment (Dr) via ' . $method),
                'status' => 'Tax Paid'
            ]);
        }
        foreach ($incomeTaxPayments as $ip) {
            $d = (string)($ip['date'] ?? '');
            $amt = round(max(0.0, (float)($ip['amount'] ?? 0)), 2);
            if ($amt <= 0.005) continue;
            $ipId = (string)($ip['id'] ?? '');
            $vchRef = (string)($ip['ref'] ?: ('IT-' . substr($ipId, 0, 8)));
            $taxType = (string)($ip['type'] ?? 'Income Tax');
            $note = trim((string)($ip['note'] ?: ($taxType . ' Payment (Dr)')));
            $addVoucher([
                'id' => 'it-cr-' . $ipId,
                'createdBy' => $ip['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Journal',
                'voucherGroup' => 'tax payment',
                'vchNo' => 'IT-CR-' . substr($ipId, 0, 8),
                'particulars' => 'Income Tax Liability (' . $taxType . ')',
                'account' => 'Duties & Taxes - Income Tax Payable',
                'debitLedger' => 'Income Tax Expense A/c',
                'creditLedger' => 'Duties & Taxes - Income Tax Payable',
                'debit' => 0.0,
                'credit' => $amt,
                'amount' => $amt,
                'narration' => 'Income Tax Provision Booked on Payment (Cr) · ' . $note,
                'status' => 'Tax Settled'
            ]);
            $addVoucher([
                'id' => $ipId,
                'createdBy' => $ip['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Payment',
                'voucherGroup' => 'tax payment',
                'vchNo' => $vchRef,
                'particulars' => 'Income Tax Challan (ITNS 280)',
                'account' => 'Duties & Taxes - Income Tax',
                'debit' => $amt,
                'credit' => 0.0,
                'amount' => $amt,
                'narration' => $note,
                'status' => 'Tax Paid'
            ]);
        }
        foreach ($tdsEntries as $te) {
            $teKind = strtolower((string)($te['kind'] ?? ''));
            $d = (string)($te['date'] ?? '');
            $amt = max(0.0, (float)($te['amount'] ?? 0));
            $teId = (string)($te['id'] ?? '');
            if ($teKind === 'payable' && empty($te['cancelled']) && $amt > 0.005) {
                $addVoucher([
                    'id' => 'tds-cr-' . $teId,
                    'createdBy' => $te['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Journal',
                    'voucherGroup' => 'tax payment',
                    'vchNo' => (string)($te['ref'] ?: ('TDS-CR-' . substr($teId, 0, 8))),
                    'particulars' => 'TDS Payable · ' . ((string)($te['section'] ?? 'TDS')) . ' (' . ((string)($te['party'] ?? 'Deductee')) . ')',
                    'account' => 'Duties & Taxes - TDS Payable',
                    'debitLedger' => 'TDS Deducted A/c',
                    'creditLedger' => 'Duties & Taxes - TDS Payable',
                    'debit' => 0.0,
                    'credit' => $amt,
                    'amount' => $amt,
                    'narration' => ((string)($te['sourceType'] ?? 'TDS')) . ' Withheld (Cr) · ' . ((string)($te['ref'] ?? '')),
                    'status' => 'TDS Payable'
                ]);
                continue;
            }
            if ($teKind !== 'payment') continue;
            $addVoucher([
                'id' => 'tds-' . $teId,
                'createdBy' => $te['createdBy'] ?? null,
                'date' => $d,
                'vchType' => 'Payment',
                'voucherGroup' => 'tax payment',
                'vchNo' => (string)($te['ref'] ?: ('TDS-' . substr($teId, 0, 8))),
                'particulars' => (string)($te['party'] ?? 'Income Tax Department'),
                'account' => 'Duties & Taxes - TDS',
                'debit' => $amt,
                'credit' => 0.0,
                'amount' => $amt,
                'narration' => 'TDS Challan Payment (Dr) · ' . ((string)($te['section'] ?? 'ITNS-281')) . ' via ' . ((string)($te['method'] ?? 'Bank Transfer')),
                'status' => 'Tax Paid'
            ]);
        }
        foreach ($loans as $l) {
            $d = (string)($l['date'] ?? '');
            $amt = max(0.0, (float)($l['amount'] ?? 0));
            $loanType = strtolower(trim((string)($l['type'] ?? '')));
            if ($loanType === 'supplier-repayment') {
                $supplierParty = trim((string)($l['supplier'] ?? ($l['lender'] ?? ($l['party'] ?? '')))) ?: 'Supplier';
                $payMethod = trim((string)($l['method'] ?? 'Bank Transfer')) ?: 'Bank Transfer';
                $details = array_filter([$supplierParty, $payMethod, trim((string)($l['note'] ?? ''))], static fn($part) => $part !== '');
                $addVoucher([
                    'id' => (string)($l['id'] ?? ''),
                    'createdBy' => $l['createdBy'] ?? null,
                    'date' => $d,
                    'vchType' => 'Payment',
                    'vchNo' => 'SUP-' . substr((string)($l['id'] ?? ''), 0, 8),
                    'particulars' => $supplierParty,
                    'account' => $payMethod,
                    'debit' => $amt,
                    'credit' => 0.0,
                    'amount' => $amt,
                    'narration' => 'Supplier Payment (Dr) to ' . implode(' · ', $details),
                    'status' => 'Paid'
                ]);
                continue;
            }
            $isRec = in_array($loanType, ['received', 'taken', 'received_borrowed'], true);
            $party = (string)($l['lender'] ?? ($l['party'] ?? 'Lender'));
            $details = array_filter([$party, trim((string)($l['method'] ?? '')), trim((string)($l['note'] ?? ''))], static fn($part) => $part !== '');
            $addVoucher([
                'id' => (string)($l['id'] ?? ''),
                'createdBy' => $l['createdBy'] ?? null,
                'date' => $d,
                'vchType' => $isRec ? 'Receipt' : 'Payment',
                'voucherGroup' => 'loan',
                'vchNo' => 'LOAN-' . substr((string)($l['id'] ?? ''), 0, 8),
                'particulars' => $party,
                'account' => 'Loans & Borrowings',
                'debit' => $isRec ? 0.0 : $amt,
                'credit' => $isRec ? $amt : 0.0,
                'amount' => $amt,
                'narration' => ($isRec ? 'Loan Received (Cr) from ' : 'Loan Repayment (Dr) to ') . implode(' · ', $details),
                'status' => 'Loan'
            ]);
        }

        $flushVoucherBuffer();
        bcLedgerProjectionMarkReady($pdo, $projectionKey, $financialYear, 'daybook', $sourceRevision);
        $result = bcReadDayBookProjection($pdo, $projectionKey, $financialYear, $dateFrom, $dateTo, $voucherType, $page, $limit, $cursor);
        bcLedgerProjectionUnlock($pdo, $projectionLock);
        return $result;
    }

    public static function calculateTrialBalance(PDO $pdo, string $financialYear, ?string $asOfDate = null): array {
        bcBusinessStep(__FUNCTION__);
        $effectiveAsOf = ($asOfDate && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $asOfDate) && checkdate((int)substr($asOfDate,5,2),(int)substr($asOfDate,8,2),(int)substr($asOfDate,0,4))) ? $asOfDate : date('Y-m-d');
        $fyStart = substr($financialYear,3,4) . '-04-01';
        $fyEnd = ((int)substr($financialYear,3,4)+1) . '-03-31';
        $effectiveAsOf = min($effectiveAsOf,date('Y-m-d'),$fyEnd);
        if ($effectiveAsOf < $fyStart) throw new InvalidArgumentException('Trial Balance date precedes the selected financial year.');
        $tbRev = bcLedgerProjectionRevision($pdo, $financialYear, false);
        $tbCacheKey = 'trial_balance:v3:' . $effectiveAsOf;
        $tbCached = bcReportCacheGet($pdo, $financialYear, $tbCacheKey, $tbRev);
        if ($tbCached !== null) return $tbCached;
        $opening = loadRecordTable($pdo, BILLCRAFT_TABLES['openingBalances'], $financialYear)[0] ?? [];
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
        $outstandingExpensesPayable = bcOutstandingExpensePayable($pdo,$financialYear,$effectiveAsOf);
        $metrics = bcDeltaDashboard($pdo, $financialYear);
        $pnl = bcDeltaPnL($pdo, $financialYear, $fyStart, $effectiveAsOf);
        $stockValuation = self::stockValueForStatements($pdo, $financialYear, $effectiveAsOf);
        $agingAsOf = self::calculateAgingAnalysis($pdo, $financialYear, $effectiveAsOf);

        $accountBalances=bcDeltaAccountBalances($pdo,$financialYear,$effectiveAsOf);
        $cashBalance = round((float)($accountBalances['cash'] ?? ($metrics['accounts']['cash'] ?? 0)), 2);
        $bankBalance = round((float)($accountBalances['bank'] ?? ($metrics['accounts']['bank'] ?? 0)), 2);

        // Interconnect with Fixed Assets Register
        $assetRegister = self::calculateAssetRegister($pdo, $financialYear, $effectiveAsOf);
        $fixedAssetsNBV = round((float)($assetRegister['totalNetBook'] ?? $assetRegister['totalNetBookValue'] ?? ($metrics['fixedAssetsNetBookValue'] ?? 0)), 2);

        // Interconnect with Loans Register
        $loanSummary = self::calculateLoanSummary($pdo, $financialYear, $effectiveAsOf);
        $loanPayable = round((float)($loanSummary['netLoanPayable'] ?? $loanSummary['totalOutstanding'] ?? ($metrics['loanPayable'] ?? 0)), 2);
        $loanReceivable = round(max(0.0, (float)($loanSummary['netLoanReceivable'] ?? 0)), 2);

        // Interconnect with GST Summary
        $gstSummary = self::calculateGstSummary($pdo, $financialYear, null, $effectiveAsOf);
        $gstDue = round(max(0.0, (float)($gstSummary['netPayable'] ?? $gstSummary['netGstPayable'] ?? ($metrics['gstDue'] ?? 0))), 2);
        $itcAvailable = round(max(0.0, (float)($gstSummary['excessCredit'] ?? 0)), 2);

        // Interconnect with TDS Summary
        $tdsSummary = self::calculateTdsSummary($pdo, $financialYear, $effectiveAsOf);
        $tdsPayable = round((float)($tdsSummary['netTdsPayable'] ?? $tdsSummary['totalPayable'] ?? ($metrics['tdsPayable'] ?? 0)), 2);
        $tdsReceivable = round((float)($tdsSummary['netTdsReceivable'] ?? $tdsSummary['totalReceivable'] ?? ($metrics['tdsReceivable'] ?? 0)), 2);

        // Interconnect with Payroll
        $payrollSummary = self::calculatePayrollSummary($pdo, $financialYear, $effectiveAsOf);
        $pfPayable = round((float)($payrollSummary['pfPayable'] ?? $payrollSummary['totalPfPayable'] ?? ($metrics['pfPayable'] ?? 0)), 2);

        $inventoryValue = (float)($stockValuation['totalStockValue'] ?? 0);
        $supplierDue = (float)($agingAsOf['totalPayables'] ?? 0);
        $customerDue = (float)($agingAsOf['totalReceivables'] ?? $pnl['totalReceivables'] ?? 0);

        $grossTurnover = (float)($pnl['turnover'] ?? 0);
        $otherIncome = (float)($pnl['otherIncome'] ?? 0);
        $cogs = (float)($pnl['cogs'] ?? 0);
        $lossAmount = (float)($pnl['losses'] ?? 0);
        $annualTaxCalc = bcBookIncomeTaxCalculation($financialYear, $settings, bcDeltaPnL($pdo, $financialYear));
        $accruedTaxTb = bcCumulativeTaxProvision($financialYear, $annualTaxCalc, $effectiveAsOf);
        $taxCalculation = $annualTaxCalc;
        $grossTax = $accruedTaxTb['grossTax'];
        $openingTaxPayable = (float)($opening['incomeTaxPayable'] ?? 0);
        $incomeTaxProvision = $grossTax === null ? null : $openingTaxPayable + $grossTax;
        $incomeTaxPaid = max(0.0, bcDeltaTotal($pdo, $financialYear, 'income_tax_paid', null, $effectiveAsOf));
        $incomeTaxDue = max(0.0, round(($incomeTaxProvision ?? $openingTaxPayable) - $incomeTaxPaid, 2));
        $advanceIncomeTax = $taxCalculation['rateConfigured'] ? max(0.0, round($incomeTaxPaid - $incomeTaxProvision, 2)) : max(0.0, round($incomeTaxPaid - $openingTaxPayable, 2));

        $capital = bcOpeningCapital($opening);

        $rows = [];

        // 1. Capital Account
        $rows[] = [
            'ledger' => "Capital Account (Owner's Equity)",
            'group' => 'Capital Account',
            'category' => 'Equity',
            'openingDr' => 0.0,
            'openingCr' => $capital,
            'debit' => 0.0,
            'credit' => 0.0,
            'closingDr' => 0.0,
            'closingCr' => $capital
        ];

        [, $postedSalary] = self::currentBorrowingsAndSalary($pdo, $financialYear, $effectiveAsOf, 0.0, []);
        $salary = StatementChecks::salary($payrollSummary, $postedSalary, $pnl);
        $drawings = round((float)($opening['drawings'] ?? 0), 2);
        foreach ([
            ['Drawings / Withdrawals', 'Capital Account', 'Equity', $drawings],
            ['Customer Advances', 'Current Liabilities', 'Liability', -(float)($agingAsOf['unappliedCredit'] ?? 0)],
            ['Unpaid Salary', 'Current Liabilities', 'Liability', -$salary['payable']],
        ] as [$ledger, $group, $category, $balance]) {
            $debit = max(0.0, round($balance, 2));
            $credit = max(0.0, round(-$balance, 2));
            if (!$debit && !$credit) continue;
            $rows[] = compact('ledger','group','category','debit','credit') + [
                'openingDr'=>0.0, 'openingCr'=>0.0, 'closingDr'=>$debit, 'closingCr'=>$credit
            ];
        }

        // 2. Loans
        if ($loanPayable > 0 || (float)($opening['loanPayable'] ?? 0) > 0) {
            $rows[] = [
                'ledger' => 'Loans & Borrowings',
                'group' => 'Loans (Liability)',
                'category' => 'Liability',
                'openingDr' => 0.0,
                'openingCr' => (float)($opening['loanPayable'] ?? 0),
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => 0.0,
                'closingCr' => $loanPayable
            ];
        }

        // 3. Sundry Creditors
        $rows[] = [
            'ledger' => 'Sundry Creditors (Trade Payables)',
            'group' => 'Current Liabilities',
            'category' => 'Liability',
            'openingDr' => 0.0,
            'openingCr' => (float)($opening['supplierPayable'] ?? 0),
            'debit' => 0.0,
            'credit' => 0.0,
            'closingDr' => 0.0,
            'closingCr' => $supplierDue
        ];

        if ($outstandingExpensesPayable > 0.005) {
            $rows[] = [
                'ledger' => 'Outstanding Expenses Payable',
                'group' => 'Current Liabilities',
                'category' => 'Liability',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => 0.0,
                'closingCr' => $outstandingExpensesPayable
            ];
        }

        // 4. Duties & Taxes
        if ($gstDue > 0 || (float)($opening['gstPayable'] ?? 0) > 0) {
            $rows[] = [
                'ledger' => 'GST Output Tax Payable',
                'group' => 'Duties & Taxes',
                'category' => 'Liability',
                'openingDr' => 0.0,
                'openingCr' => (float)($opening['gstPayable'] ?? 0),
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => 0.0,
                'closingCr' => $gstDue
            ];
        }
        if ($incomeTaxDue > 0) {
            $rows[] = [
                'ledger' => 'Income Tax Payable',
                'group' => 'Duties & Taxes',
                'category' => 'Liability',
                'openingDr' => 0.0, 'openingCr' => 0.0, 'debit' => 0.0, 'credit' => 0.0,
                'closingDr' => 0.0, 'closingCr' => $incomeTaxDue
            ];
        }
        if ($tdsPayable > 0) {
            $rows[] = [
                'ledger' => 'TDS Payable A/c',
                'group' => 'Duties & Taxes',
                'category' => 'Liability',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => 0.0,
                'closingCr' => $tdsPayable
            ];
        }
        if ($pfPayable > 0) {
            $rows[] = [
                'ledger' => 'Employee PF Payable A/c',
                'group' => 'Current Liabilities',
                'category' => 'Liability',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => 0.0,
                'closingCr' => $pfPayable
            ];
        }

        // 5. Fixed Assets
        if ($fixedAssetsNBV > 0) {
            $rows[] = [
                'ledger' => 'Fixed Assets (Net Block)',
                'group' => 'Fixed Assets',
                'category' => 'Asset',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => $fixedAssetsNBV,
                'closingCr' => 0.0
            ];
        }

        // 6. Current Assets
        $rows[] = [
            'ledger' => 'Stock-in-Hand (Closing Stock)',
            'group' => 'Current Assets',
            'category' => 'Asset',
            'openingDr' => max(0.0, (float)($opening['inventory'] ?? $opening['stock'] ?? 0)),
            'openingCr' => 0.0,
            'debit' => 0.0,
            'credit' => 0.0,
            'closingDr' => $inventoryValue,
            'closingCr' => 0.0
        ];

        $rows[] = [
            'ledger' => 'Sundry Debtors (Trade Receivables)',
            'group' => 'Current Assets',
            'category' => 'Asset',
            'openingDr' => max(0.0, (float)($opening['receivables'] ?? $opening['debtors'] ?? 0)),
            'openingCr' => 0.0,
            'debit' => 0.0,
            'credit' => 0.0,
            'closingDr' => $customerDue,
            'closingCr' => 0.0
        ];

        if ($loanReceivable > 0) {
            $rows[] = [
                'ledger' => 'Loans & Advances Receivable',
                'group' => 'Current Assets', 'category' => 'Asset',
                'openingDr' => (float)($opening['loanReceivable'] ?? 0), 'openingCr' => 0.0,
                'debit' => 0.0, 'credit' => 0.0, 'closingDr' => $loanReceivable, 'closingCr' => 0.0
            ];
        }
        if ($advanceIncomeTax > 0) {
            $rows[] = [
                'ledger' => 'Advance Income Tax',
                'group' => 'Current Assets', 'category' => 'Asset',
                'openingDr' => 0.0, 'openingCr' => 0.0,
                'debit' => 0.0, 'credit' => 0.0, 'closingDr' => $advanceIncomeTax, 'closingCr' => 0.0
            ];
        }
        if ($cashBalance >= 0) {
            $rows[] = [
                'ledger' => 'Cash-in-Hand',
                'group' => 'Current Assets',
                'category' => 'Asset',
                'openingDr' => max(0.0, (float)($opening['cash'] ?? 0)),
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => $cashBalance,
                'closingCr' => 0.0
            ];
        } else {
            $rows[] = [
                'ledger' => 'Cash Shortfall A/c',
                'group' => 'Current Liabilities',
                'category' => 'Liability',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => 0.0,
                'closingCr' => abs($cashBalance)
            ];
        }

        if ($bankBalance >= 0) {
            $rows[] = [
                'ledger' => 'Bank Account(s)',
                'group' => 'Bank Accounts',
                'category' => 'Asset',
                'openingDr' => max(0.0, (float)($opening['bank'] ?? 0)),
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => $bankBalance,
                'closingCr' => 0.0
            ];
        } else {
            $rows[] = [
                'ledger' => 'Bank Overdraft (OD/CC A/c)',
                'group' => 'Loans (Liability)',
                'category' => 'Liability',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => 0.0,
                'closingCr' => abs($bankBalance)
            ];
        }

        if ($itcAvailable > 0) {
            $rows[] = [
                'ledger' => 'Input Tax Credit (ITC A/c)',
                'group' => 'Duties & Taxes',
                'category' => 'Asset',
                'openingDr' => max(0.0, (float)($opening['itc'] ?? 0)),
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => $itcAvailable,
                'closingCr' => 0.0
            ];
        }
        if ($tdsReceivable > 0) {
            $rows[] = [
                'ledger' => 'TDS / TCS Receivable A/c',
                'group' => 'Current Assets',
                'category' => 'Asset',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'closingDr' => $tdsReceivable,
                'closingCr' => 0.0
            ];
        }

        // 7. Nominal Accounts (Sales, Purchases, Expenses)
        $rows[] = [
            'ledger' => 'Sales Account',
            'group' => 'Sales Accounts',
            'category' => 'Income',
            'openingDr' => 0.0,
            'openingCr' => 0.0,
            'debit' => 0.0,
            'credit' => $grossTurnover,
            'closingDr' => 0.0,
            'closingCr' => $grossTurnover
        ];

        if (abs($otherIncome) > 0.005) {
            $rows[] = [
                'ledger' => 'Other / Indirect Income',
                'group' => 'Indirect Incomes',
                'category' => 'Income',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => 0.0,
                'credit' => $otherIncome,
                'closingDr' => 0.0,
                'closingCr' => $otherIncome
            ];
        }

        $rows[] = [
            'ledger' => 'Cost of Goods Sold (Purchase & Trading)',
            'group' => 'Purchase Accounts',
            'category' => 'Expense',
            'openingDr' => 0.0,
            'openingCr' => 0.0,
            'debit' => $cogs,
            'credit' => 0.0,
            'closingDr' => $cogs,
            'closingCr' => 0.0
        ];

        $expenseBreakdown = is_array($pnl['expenseBreakdown'] ?? null) ? $pnl['expenseBreakdown'] : [];
        foreach ($expenseBreakdown as $eb) {
            $name = (string)($eb['name'] ?? 'General Expense');
            $amt = (float)($eb['amount'] ?? 0);
            if (abs($amt) > 0.005) {
                $rows[] = [
                    'ledger' => $name . ' A/c',
                    'group' => 'Indirect Expenses',
                    'category' => 'Expense',
                    'openingDr' => 0.0,
                    'openingCr' => 0.0,
                    'debit' => $amt,
                    'credit' => 0.0,
                    'closingDr' => $amt,
                    'closingCr' => 0.0
                ];
            }
        }

        if ($grossTax > 0.005) {
            $rows[] = [
                'ledger' => 'Income Tax Expense A/c',
                'group' => 'Indirect Expenses',
                'category' => 'Expense',
                'openingDr' => 0.0, 'openingCr' => 0.0, 'debit' => $grossTax, 'credit' => 0.0,
                'closingDr' => $grossTax, 'closingCr' => 0.0
            ];
        }

        $depreciationExpense = round((float)($pnl['depreciation'] ?? 0), 2);
        if ($depreciationExpense > 0.005) {
            $rows[] = [
                'ledger' => 'Depreciation Expense A/c',
                'group' => 'Indirect Expenses',
                'category' => 'Expense',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => $depreciationExpense,
                'credit' => 0.0,
                'closingDr' => $depreciationExpense,
                'closingCr' => 0.0
            ];
        }

        if ($lossAmount > 0) {
            $rows[] = [
                'ledger' => 'Loss & Damage Expense A/c',
                'group' => 'Indirect Expenses',
                'category' => 'Expense',
                'openingDr' => 0.0,
                'openingCr' => 0.0,
                'debit' => $lossAmount,
                'credit' => 0.0,
                'closingDr' => $lossAmount,
                'closingCr' => 0.0
            ];
        }

        $totDr = 0.0;
        $totCr = 0.0;
        foreach ($rows as &$r) {
            $r['openingDr'] = round($r['openingDr'], 2);
            $r['openingCr'] = round($r['openingCr'], 2);
            $closing = round($r['closingDr'] - $r['closingCr'], 2);
            $r['closingDr'] = max(0.0, $closing);
            $r['closingCr'] = max(0.0, -$closing);
            $totDr += $r['closingDr'];
            $totCr += $r['closingCr'];
        }
        unset($r);

        $diff = round($totDr - $totCr, 2);

        $grouped = [];
        foreach ($rows as $r) {
            $g = $r['group'] ?? 'Other Accounts';
            if (!isset($grouped[$g])) {
                $grouped[$g] = [
                    'groupName' => $g,
                    'category' => $r['category'] ?? '',
                    'ledgers' => [],
                    'totalDebit' => 0.0,
                    'totalCredit' => 0.0
                ];
            }
            $dr = (float)($r['closingDr'] ?? 0);
            $cr = (float)($r['closingCr'] ?? 0);
            if ($dr > 0.001 || $cr > 0.001) {
                $grouped[$g]['ledgers'][] = [
                    'ledgerName' => $r['ledger'],
                    'debit' => $dr,
                    'credit' => $cr,
                    'category' => $r['category'] ?? ''
                ];
                $grouped[$g]['totalDebit'] += $dr;
                $grouped[$g]['totalCredit'] += $cr;
            }
        }
        $groups = [];
        foreach ($grouped as $g) {
            if (!empty($g['ledgers'])) {
                $g['totalDebit'] = round($g['totalDebit'], 2);
                $g['totalCredit'] = round($g['totalCredit'], 2);
                $groups[] = $g;
            }
        }

        $tbResult = [
            'rows' => $rows,
            'groups' => $groups,
            'totalDebit' => round($totDr, 2),
            'totalCredit' => round($totCr, 2),
            'difference' => round(abs($totDr - $totCr), 2),
            'isBalanced' => $diff == 0.0,
            'salaryCheck' => $salary,
            'fixedAssets' => [
                'netBlock' => $fixedAssetsNBV,
                'accumulatedDepreciation' => round((float)($assetRegister['totalDepreciation'] ?? 0), 2),
                'currentYearDepreciation' => round((float)($assetRegister['currentYearDepreciation'] ?? 0), 2),
            ],
            'asOfDate' => $effectiveAsOf,
            'formattedDate' => date('d M Y', strtotime($effectiveAsOf))
        ];
        bcReportCachePut($pdo, $financialYear, $tbCacheKey, $tbRev, $tbResult);
        return $tbResult;
    }

    private static function currentBorrowingsAndSalary(PDO $pdo, string $fy, string $asOf, float $loansDue, ?array $borrowings = null): array
    {
        $maturityLimit = (new DateTimeImmutable($asOf))->modify('+1 year')->format('Y-m-d');
        $currentLoans = 0.0;
        foreach (($borrowings ?? self::activeBorrowings($pdo,$fy,$asOf)) as $loan) {
            $maturity = bcDeltaDate($loan,['maturityDate','dueDate']);
            $balance = max(0.0,(float)$loan['balance']);
            if (($loan['isShortTerm'] ?? false) === true || ($maturity !== '' && $maturity <= $maturityLimit)) {
                $currentLoans += $balance;
            } elseif (is_numeric($loan['currentPortion'] ?? null)) {
                $currentLoans += min($balance,max(0.0,(float)$loan['currentPortion']));
            }
        }
        $salary = 0.0;
        foreach (loadRecordTableChunks($pdo,BILLCRAFT_TABLES['payroll'],$fy,BILLCRAFT_DB_BATCH_SIZE,
            ['date','salaryPayable','unpaidSalary'],null,$asOf) as $payroll) {
            $salary += max(0.0,bcDeltaNumber($payroll,['salaryPayable','unpaidSalary']));
        }
        return [min($loansDue,$currentLoans),$salary];
    }

    public static function calculateTallyBalanceSheet(PDO $pdo, string $financialYear, ?string $asOfDate = null, ?array $annualTax = null): array {
        bcBusinessStep(__FUNCTION__);
        $today = date('Y-m-d');
        if (!preg_match('/\AFY (\d{4})-(\d{2})\z/', $financialYear, $fyMatch)) {
            throw new InvalidArgumentException('Financial year is invalid.');
        }
        $fyEnd = sprintf('%04d-03-31', (int)$fyMatch[1] + 1);
        $requestedAsOf = ($asOfDate && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $asOfDate) && checkdate((int)substr($asOfDate,5,2),(int)substr($asOfDate,8,2),(int)substr($asOfDate,0,4)))
            ? $asOfDate
            : $today;
        $effectiveAsOf = min($requestedAsOf, $today, $fyEnd);
        $metrics = bcDeltaDashboard($pdo, $financialYear);
        $pnl = bcDeltaPnL($pdo, $financialYear, $fyMatch[1] . '-04-01', $effectiveAsOf);
        $stockValuation = self::stockValueForStatements($pdo, $financialYear, $effectiveAsOf);
        $agingAsOf = self::calculateAgingAnalysis($pdo, $financialYear, $effectiveAsOf);
        $outstandingExpensesPayable = bcOutstandingExpensePayable($pdo,$financialYear,$effectiveAsOf);
        $opening = loadRecordTable($pdo, BILLCRAFT_TABLES['openingBalances'], $financialYear)[0] ?? [];
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];

        // Indexed totals avoid materializing a full passbook for report balances.
        $accountBalances=bcDeltaAccountBalances($pdo,$financialYear,$effectiveAsOf);
        $closingCash = round((float)($accountBalances['cash'] ?? 0), 2);
        $closingBank = round((float)($accountBalances['bank'] ?? 0), 2);
        $cash = max(0.0, $closingCash);
        $bank = max(0.0, $closingBank);
        $overdraft = max(0.0, -$closingBank) + max(0.0, -$closingCash);

        // 2. Fixed Assets Register Connection (Gross block, depreciation, net block)
        $assetRegister = self::calculateAssetRegister($pdo, $financialYear, $effectiveAsOf);
        $fixedAssetsGross = round((float)($assetRegister['totalCost'] ?? $assetRegister['totalPurchaseCost'] ?? 0), 2);
        $fixedAssetsDep = round((float)($assetRegister['totalDepreciation'] ?? 0), 2);
        $fixedAssetsNBV = round((float)($assetRegister['totalNetBook'] ?? $assetRegister['totalNetBookValue'] ?? ($metrics['fixedAssetsNetBookValue'] ?? 0)), 2);

        // 3. Loans Register Connection (Secured and Unsecured loans)
        $loanSummary = self::calculateLoanSummary($pdo, $financialYear, $effectiveAsOf);
        $loansDue = round((float)($loanSummary['netLoanPayable'] ?? $loanSummary['totalOutstanding'] ?? ($metrics['loanPayable'] ?? 0)), 2);
        $loanReceivable = round(max(0.0, (float)($loanSummary['netLoanReceivable'] ?? 0)), 2);
        $loansSecured = 0.0;
        $loansUnsecured = 0.0;
        $accruedLoanInterestEst = 0.0;
        $borrowings = self::activeBorrowings($pdo,$financialYear,$effectiveAsOf);
        foreach ($borrowings as $loan) {
            $classification = strtolower(trim((string)($loan['securityType'] ?? $loan['loanSecurity'] ?? '')));
            if ($classification === 'secured' || ($classification === '' && ($loan['isSecured'] ?? null) === true)) {
                $loansSecured += (float)$loan['balance'];
            } elseif ($classification === 'unsecured' || ($classification === '' && ($loan['isSecured'] ?? null) === false)) {
                $loansUnsecured += (float)$loan['balance'];
            }
            if (is_numeric($loan['interestDueEstimate'] ?? null)) {
                $accruedLoanInterestEst += (float)$loan['interestDueEstimate'];
            }
        }
        $loansSecured = round($loansSecured,2);
        $loansUnsecured = round($loansUnsecured,2);
        $loansUnclassified = round($loansDue - $loansSecured - $loansUnsecured,2);
        $accruedLoanInterestEst = round($accruedLoanInterestEst, 2);

        // 4. GST & Taxes Connection (Output GST minus Input GST Credit)
        $gstSummary = self::calculateGstSummary($pdo, $financialYear, null, $effectiveAsOf);
        $gstDue = round(max(0.0, (float)($gstSummary['netPayable'] ?? $gstSummary['netGstPayable'] ?? ($metrics['gstDue'] ?? 0))), 2);
        $itc = round(max(0.0, (float)($gstSummary['excessCredit'] ?? 0)), 2);

        // 5. TDS Register Connection (TDS payable and TDS receivable)
        $tdsSummary = self::calculateTdsSummary($pdo, $financialYear, $effectiveAsOf);
        $tdsDue = round((float)($tdsSummary['netTdsPayable'] ?? $tdsSummary['totalPayable'] ?? ($metrics['tdsPayable'] ?? 0)), 2);
        $tdsRec = round((float)($tdsSummary['netTdsReceivable'] ?? $tdsSummary['totalReceivable'] ?? ($metrics['tdsReceivable'] ?? 0)), 2);

        // 6. Employees & Payroll Connection (PF and salary payable)
        $payrollSummary = self::calculatePayrollSummary($pdo, $financialYear, $effectiveAsOf);
        $pfDue = round((float)($payrollSummary['pfPayable'] ?? $payrollSummary['totalPfPayable'] ?? ($metrics['pfPayable'] ?? 0)), 2);

        // 7. Inventory & Trade Receivables / Payables Connection
        $inventory = max(0.0, (float)($stockValuation['totalStockValue'] ?? 0));
        $receivables = max(0.0, (float)($agingAsOf['totalReceivables'] ?? $pnl['totalReceivables'] ?? 0));
        $creditors = max(0.0, (float)($agingAsOf['totalPayables'] ?? 0));

        // Income tax
        $taxCalculation = $annualTax ?? bcBookIncomeTaxCalculation($financialYear,$settings,bcDeltaPnL($pdo,$financialYear));
        $accruedTax = bcCumulativeTaxProvision($financialYear,$taxCalculation,$effectiveAsOf);
        $grossTax = $accruedTax['grossTax'];
        $openingTaxPayable = (float)($opening['incomeTaxPayable'] ?? 0);
        $incomeTaxProvision = $grossTax === null ? null : $openingTaxPayable + $grossTax;
        $incomeTaxPaid = max(0.0, bcDeltaTotal($pdo, $financialYear, 'income_tax_paid', null, $effectiveAsOf));
        $incomeTaxDue = max(0.0, round(($incomeTaxProvision ?? $openingTaxPayable) - $incomeTaxPaid, 2));
        $advanceIncomeTax = $taxCalculation['rateConfigured'] ? max(0.0, round($incomeTaxPaid - $incomeTaxProvision, 2)) : max(0.0, round($incomeTaxPaid - $openingTaxPayable, 2));

        $netProfit = (float)($pnl['netProfit'] ?? 0);
        $netProfitAfterTax = $grossTax === null ? null : round($netProfit - $grossTax, 2);
        $drawings = is_numeric($opening['drawings'] ?? null) ? (float)$opening['drawings'] : 0.0;
        $openingCap = bcOpeningCapital($opening);
        $capital = $netProfitAfterTax === null ? null : round($openingCap + $netProfitAfterTax - $drawings, 2);

        $baseCurrentAssets = round($cash + $bank + $inventory + $receivables + $loanReceivable + $itc + $tdsRec + $advanceIncomeTax, 2);
        $baseTotalAssets = round($fixedAssetsNBV + $baseCurrentAssets, 2);
        $customerAdvances = (float)($agingAsOf['unappliedCredit'] ?? 0);
        [$currentLoanDue,$salaryPayable] = self::currentBorrowingsAndSalary($pdo,$financialYear,$effectiveAsOf,$loansDue,$borrowings);
        $salary = StatementChecks::salary($payrollSummary, $salaryPayable, $pnl);
        $salaryPayable = $salary['payable'];
        $nonCurrentLoans = round($loansDue - $currentLoanDue,2);
        $baseCurrentLiabilities = round($currentLoanDue + $salaryPayable + $customerAdvances + $creditors + $gstDue + $tdsDue + $pfDue + $incomeTaxDue + $overdraft + $outstandingExpensesPayable, 2);
        $baseLiabilitiesOutside = round($nonCurrentLoans + $baseCurrentLiabilities, 2);
        $bookDifference = $capital === null ? null : round($baseTotalAssets - round($capital + $baseLiabilitiesOutside, 2), 2);
        $totalCurrentAssets = $baseCurrentAssets;
        $totalAssets = $baseTotalAssets;
        $totalCurrentLiabilities = $baseCurrentLiabilities;
        $totalLiabilitiesOutside = $baseLiabilitiesOutside;

        $liabilities = [
            'capitalAccount' => [
                'name' => "Owner's Capital & Retained Earnings",
                'amount' => $capital,
                'breakdown' => [
                    ['name' => 'Opening Capital', 'amount' => $openingCap],
                    ['name' => 'Add: Net Profit After Tax (from P&L statement)', 'amount' => $netProfitAfterTax],
                    ['name' => 'Less: Drawings / Withdrawals', 'amount' => $drawings]
                ]
            ],
            'loans' => [
                'name' => 'Loans & Borrowings (Non-current)',
                'amount' => $nonCurrentLoans,
                'breakdown' => [
                    ['name' => 'Secured Loans (Bank/NBFC), all maturities', 'amount' => $loansSecured],
                    ['name' => 'Unsecured Loans, all maturities', 'amount' => $loansUnsecured],
                    ['name' => 'Unclassified loan balance, all maturities', 'amount' => $loansUnclassified],
                    ['name' => 'Less: Current portion', 'amount' => -$currentLoanDue],
                ]
            ],
            'currentLiabilities' => [
                'name' => 'Current Liabilities',
                'amount' => $totalCurrentLiabilities,
                'breakdown' => [
                    ['name' => 'Sundry Creditors (Trade Payables - Suppliers)', 'amount' => $creditors],
                    ['name' => 'GST Output Tax Payable (Net)', 'amount' => $gstDue],
                    ['name' => 'TDS Payable (ITNS-281)', 'amount' => $tdsDue],
                    ['name' => 'Employee PF & Payroll Payable', 'amount' => $pfDue],
                    ['name' => 'Unpaid Salary', 'amount' => $salaryPayable],
                    ['name' => 'Current Loan Liabilities', 'amount' => $currentLoanDue],
                    ['name' => 'Customer Advances', 'amount' => $customerAdvances],
                    ['name' => 'Outstanding Expenses Payable', 'amount' => $outstandingExpensesPayable],
                    ['name' => 'Income Tax Provision', 'amount' => $grossTax === null ? null : $incomeTaxDue],
                    ...($grossTax === null ? [['name'=>'Known opening income tax payable after payments','amount'=>$incomeTaxDue]] : []),
                    ['name' => 'Bank Overdraft / Shortfall', 'amount' => $overdraft],
                ]
            ],
            'total' => $capital === null ? null : round($capital + $totalLiabilitiesOutside, 2)
        ];

        $assets = [
            'fixedAssets' => [
                'name' => 'Fixed Assets (Net Block)',
                'amount' => $fixedAssetsNBV,
                'breakdown' => [
                    ['name' => 'Gross Block (At Cost)', 'amount' => $fixedAssetsGross],
                    ['name' => 'Less: Accumulated Depreciation', 'amount' => $fixedAssetsDep],
                    ['name' => 'Net Fixed Assets', 'amount' => $fixedAssetsNBV]
                ]
            ],
            'currentAssets' => [
                'name' => 'Current Assets',
                'amount' => $totalCurrentAssets,
                'breakdown' => [
                    ['name' => 'Closing Inventory (Stock-in-Hand FIFO)', 'amount' => $inventory],
                    ['name' => 'Sundry Debtors (Trade Receivables - Customers)', 'amount' => $receivables],
                    ['name' => 'Loans & Advances Receivable', 'amount' => $loanReceivable],
                    ['name' => 'Bank Balance(s) (Passbook Reconciled)', 'amount' => $bank],
                    ['name' => 'Cash-in-Hand (Passbook Reconciled)', 'amount' => $cash],
                    ['name' => 'Available Input Tax Credit (ITC - GST)', 'amount' => $itc],
                    ['name' => 'TDS / TCS Receivable', 'amount' => $tdsRec],
                    ['name' => 'Advance Income Tax', 'amount' => $advanceIncomeTax],
                ]
            ],
            'total' => $totalAssets
        ];

        $isBalanced = $bookDifference !== null && $bookDifference == 0.0;
        $balanceIssues = $grossTax === null ? ['Income tax is unavailable. The Balance Sheet reconciliation is incomplete.'] : ($isBalanced ? [] : [
            'Assets and liabilities/equity differ by ₹' . number_format(abs($bookDifference), 2, '.', ',') . '.',
            'Review opening balances, source transactions, and unreconciled account balances; no capital adjustment was applied.',
        ]);
        return [
            'liabilities' => $liabilities,
            'assets' => $assets,
            'capital' => [
                'openingCapital' => $openingCap,
                'netProfit' => $netProfit,
                'netProfitAfterTax' => $netProfitAfterTax,
                'drawings' => $drawings,
                'totalCapital' => $capital
            ],
            'loans' => [
                'securedLoans' => $loansSecured,
                'unsecuredLoans' => $loansUnsecured,
                'unclassifiedLoans' => $loansUnclassified,
                'currentLoans' => $currentLoanDue,
                'nonCurrentLoans' => $nonCurrentLoans,
                'totalLoans' => $loansDue,
                'accruedInterestEstimate' => $accruedLoanInterestEst
            ],
            'currentLiabilities' => [
                'sundryCreditors' => $creditors,
                'dutiesAndTaxes' => $gstDue,
                'tdsPayable' => $tdsDue,
                'payrollPayable' => $pfDue,
                'incomeTaxProvision' => $grossTax === null ? null : $incomeTaxDue,
                'annualIncomeTaxEstimate' => $taxCalculation['grossTax'],
                'cumulativeIncomeTaxProvision' => $grossTax,
                'incomeTaxRateConfigured' => $taxCalculation['rateConfigured'],
                'knownOpeningIncomeTaxPayable' => max(0.0, round($openingTaxPayable - $incomeTaxPaid, 2)),
                'outstandingExpensesPayable' => $outstandingExpensesPayable,
                'salaryPayable' => $salaryPayable,
                'currentLoans' => $currentLoanDue,
                'customerAdvances' => $customerAdvances,
                'provisions' => round($tdsDue + $pfDue + $incomeTaxDue + $outstandingExpensesPayable, 2),
                'overdraft' => $overdraft,
                'totalCurrentLiabilities' => $totalCurrentLiabilities
            ],
            'totalLiabilities' => $liabilities['total'],
            'totalLiabilitiesOutside' => $totalLiabilitiesOutside,
            'fixedAssets' => [
                'grossBlock' => $fixedAssetsGross,
                'depreciation' => $fixedAssetsDep,
                'accumulatedDepreciation' => $fixedAssetsDep,
                'priorAccumulatedDepreciation' => round((float)($assetRegister['historicalDepreciation'] ?? 0), 2),
                'currentYearDepreciation' => round((float)($assetRegister['currentYearDepreciation'] ?? 0), 2),
                'netBlock' => $fixedAssetsNBV
            ],
            'currentAssets' => [
                'closingStock' => $inventory,
                'sundryDebtors' => $receivables,
                'loanReceivable' => $loanReceivable,
                'bankBalances' => $bank,
                'cashInHand' => $cash,
                'gstItc' => $itc,
                'tdsReceivable' => $tdsRec,
                'advanceIncomeTax' => $advanceIncomeTax,
                'totalCurrentAssets' => $totalCurrentAssets
            ],
            'totalAssets' => $assets['total'],
            'workingCapital' => round($totalCurrentAssets - $totalCurrentLiabilities, 2),
            'netWorth' => $capital,
            'salaryCheck' => $salary,
            'difference' => $bookDifference,
            'isBalanced' => $isBalanced,
            'balanceIssues' => $balanceIssues,
            'asOfDate' => $effectiveAsOf,
            'formattedDate' => date('d M Y', strtotime($effectiveAsOf))
        ];
    }

    public static function calculateAgingAnalysis(PDO $pdo, string $financialYear, ?string $asOfDate = null, ?int $page = null, ?int $limit = null, ?Closure $onDebtorInvoice = null): array {
        bcBusinessStep(__FUNCTION__);
        $today = ($asOfDate && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', trim($asOfDate)))
            ? (DateTimeImmutable::createFromFormat('!Y-m-d', trim($asOfDate)) ?: new DateTimeImmutable('today'))
            : new DateTimeImmutable('today');
        $cutoffDate = $today->format('Y-m-d');
        $agingCacheKey = null; $agingRev = 0;
        if ($onDebtorInvoice === null) {
            $agingRev = bcLedgerProjectionRevision($pdo, $financialYear, false);
            $agingCacheKey = 'aging:' . $cutoffDate . ':' . ($page ?? 'all') . ':' . ($limit ?? 'all');
            $agingCached = bcReportCacheGet($pdo, $financialYear, $agingCacheKey, $agingRev);
            if ($agingCached !== null) return $agingCached;
        }
        // Filter dated source rows in MySQL before the bounded PHP aggregation.
        $invoices = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,
            ['openingBalance','invType','date','id','no','total','grandTotal','tds194qAmount','customer','phone','gstin','customerPan'],null,$cutoffDate);
        $payments = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['payments'],$financialYear,
            ['date','inv','invoiceId','amount'],null,$cutoffDate);
        $creditNotes = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,
            ['date','origInvId','type','total','amount','refundAmount','supplierId','supplierName','supplier'],null,$cutoffDate);
        $suppliers = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,
            ['name','msmeType','udyamNo','msmeAgreedDays','pan','gstin']);
        $purchases = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['purchases'],$financialYear,
            ['date','moveId','total','paidAmount','tdsWithheld','supplier','msmeType','msmeAgreedDays','supplierPan'],null,$cutoffDate);
        $moves = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['moves'],$financialYear,
            ['type','id','date','cost','qty','buy','inputGst','gst','paidAmount','tdsWithheld','method','supplier','ref'],null,$cutoffDate);
        $loans = new BillCraftRecordTableView($pdo,BILLCRAFT_TABLES['loans'],$financialYear,
            ['type','date','supplier','lender','amount'],null,$cutoffDate);

        $payByInv = [];
        foreach ($payments as $p) {
            if (!empty($p['date']) && (string)$p['date'] > $cutoffDate) continue;
            $invId = (string)($p['inv'] ?? $p['invoiceId'] ?? '');
            if ($invId !== '') $payByInv[$invId] = ($payByInv[$invId] ?? 0.0) + (float)($p['amount'] ?? 0);
        }
        $cnByInv = [];
        foreach ($creditNotes as $cn) {
            if (!empty($cn['supplierId']) || !empty($cn['supplierName']) || !empty($cn['supplier'])) continue;
            if (!empty($cn['date']) && (string)$cn['date'] > $cutoffDate) continue;
            $invId = (string)($cn['origInvId'] ?? '');
            if ($invId !== '') {
                $sign = (($cn['type'] ?? 'Credit Note') === 'Debit Note') ? -1.0 : 1.0;
                $cnByInv[$invId] = ($cnByInv[$invId] ?? 0.0) + $sign * (float)($cn['total'] ?? $cn['amount'] ?? 0) - max(0.0,(float)($cn['refundAmount'] ?? 0));
            }
        }

        $debtorsMap = [];
        $unappliedCredit = 0.0;
        foreach ($invoices as $inv) {
            if (!empty($inv['openingBalance']) || ($inv['invType'] ?? '') === 'Proforma Invoice') continue;
            $invDate = (string)($inv['date'] ?? $cutoffDate);
            if ($invDate > $cutoffDate) continue;
            $invId = (string)($inv['id'] ?? '');
            $total = (float)($inv['total'] ?? $inv['grandTotal'] ?? 0);
            $paid = ($payByInv[$invId] ?? 0.0) + (float)($inv['tds194qAmount'] ?? 0);
            $cn = $cnByInv[$invId] ?? 0.0;
            $due = round(max(0.0, $total - $paid - $cn), 2);
            $unappliedCredit += round(max(0.0,$paid + $cn - $total),2);
            if ($due <= 0.01) continue;

            $cName = trim((string)($inv['customer'] ?? 'Customer'));
            if ($onDebtorInvoice !== null) $onDebtorInvoice(['no'=>$inv['no']??'', 'customer'=>$cName, 'date'=>$invDate, 'total'=>$total, 'paid'=>$paid, 'bal'=>$due]);
            $dateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $invDate) ?: $today;
            $days = max(0, (int)$dateObj->diff($today)->days);

            if (!isset($debtorsMap[$cName])) {
                $debtorsMap[$cName] = [
                    'name' => $cName,
                    'phone' => (string)($inv['phone'] ?? ''),
                    'gstin' => (string)($inv['gstin'] ?? ''),
                    'pan' => (string)($inv['customerPan'] ?? ''),
                    'bucket0_30' => 0.0,
                    'bucket31_60' => 0.0,
                    'bucket61_90' => 0.0,
                    'bucket90Plus' => 0.0,
                    'totalDue' => 0.0,
                    'billCount' => 0
                ];
            }

            if ($days <= 30) $debtorsMap[$cName]['bucket0_30'] += $due;
            elseif ($days <= 60) $debtorsMap[$cName]['bucket31_60'] += $due;
            elseif ($days <= 90) $debtorsMap[$cName]['bucket61_90'] += $due;
            else $debtorsMap[$cName]['bucket90Plus'] += $due;

            $debtorsMap[$cName]['totalDue'] += $due;
            $debtorsMap[$cName]['billCount']++;
        }

        $suppliersMap = [];
        $supplierMeta = [];
        foreach ($suppliers as $s) {
            $name = trim((string)($s['name'] ?? ''));
            if ($name !== '') {
                $supplierMeta[strtolower($name)] = [
                    'msmeType' => (string)($s['msmeType'] ?? 'Not MSME / Not verified'),
                    'udyamNo' => (string)($s['udyamNo'] ?? ''),
                    'terms' => (int)($s['msmeAgreedDays'] ?? 15),
                    'pan' => (string)($s['pan'] ?? ''),
                    'gstin' => (string)($s['gstin'] ?? '')
                ];
            }
        }

        // Gather supplier repayments from loans (oldest-bill-first FIFO)
        $repayBySupplier = [];
        foreach ($loans as $ln) {
            if (($ln['type'] ?? '') !== 'supplier-repayment') continue;
            $lnDate = (string)($ln['date'] ?? '');
            if ($lnDate !== '' && $lnDate > $cutoffDate) continue;
            $sKey = strtolower(trim((string)($ln['supplier'] ?? $ln['lender'] ?? '')));
            if ($sKey !== '') {
                $repayBySupplier[$sKey] = ($repayBySupplier[$sKey] ?? 0.0) + max(0.0, (float)($ln['amount'] ?? 0));
            }
        }

        // Build unified list of unpaid purchase obligations (purchases + unlinked purchase moves)
        $purchaseBills = [];
        $linkedMoveIds = [];
        foreach ($purchases as $pur) {
            $purDate = (string)($pur['date'] ?? $cutoffDate);
            if ($purDate > $cutoffDate) continue;
            if (!empty($pur['moveId'])) $linkedMoveIds[(string)$pur['moveId']] = true;
            $total = (float)($pur['total'] ?? 0);
            $paid = (float)($pur['paidAmount'] ?? 0) + (float)($pur['tdsWithheld'] ?? 0);
            $due = round(max(0.0, $total - $paid), 2);
            if ($due <= 0.01) continue;
            $sName = trim((string)($pur['supplier'] ?? 'Supplier'));
            $purchaseBills[] = [
                'supplier' => $sName,
                'date' => $purDate,
                'due' => $due,
                'msmeType' => (string)($pur['msmeType'] ?? 'Not MSME / Not verified'),
                'terms' => (int)($pur['msmeAgreedDays'] ?? 15),
                'pan' => (string)($pur['supplierPan'] ?? ''),
            ];
        }
        foreach ($moves as $m) {
            if (($m['type'] ?? '') !== 'Purchase' || isset($linkedMoveIds[(string)($m['id'] ?? '')])) continue;
            $mDate = (string)($m['date'] ?? $cutoffDate);
            if ($mDate > $cutoffDate) continue;
            $base = max(0.0, (float)($m['cost'] ?? ((float)($m['qty'] ?? 0) * (float)($m['buy'] ?? 0))));
            $gstAmt = max(0.0, (float)($m['inputGst'] ?? ($base * (float)($m['gst'] ?? 0) / 100)));
            $total = $base + $gstAmt;
            $paid = array_key_exists('paidAmount', $m)
                ? max(0.0, (float)$m['paidAmount']) + max(0.0, (float)($m['tdsWithheld'] ?? 0))
                : (strtolower((string)($m['method'] ?? 'cash')) === 'credit' ? max(0.0, (float)($m['tdsWithheld'] ?? 0)) : $total);
            $due = round(max(0.0, $total - $paid), 2);
            if ($due <= 0.01) continue;
            $sName = trim((string)($m['supplier'] ?? ($m['ref'] ?? 'Supplier')));
            $purchaseBills[] = [
                'supplier' => $sName !== '' ? $sName : 'Supplier',
                'date' => $mDate,
                'due' => $due,
                'msmeType' => (string)($m['msmeType'] ?? 'Not MSME / Not verified'),
                'terms' => (int)($m['msmeAgreedDays'] ?? 15),
                'pan' => (string)($m['supplierPan'] ?? ''),
            ];
        }
        usort($purchaseBills, static fn($a, $b) => strcmp($a['date'], $b['date']));

        foreach ($purchaseBills as $bill) {
            $sName = $bill['supplier'];
            $sKey = strtolower($sName);
            $due = $bill['due'];
            if (!empty($repayBySupplier[$sKey])) {
                $apply = min($due, $repayBySupplier[$sKey]);
                $due = round($due - $apply, 2);
                $repayBySupplier[$sKey] -= $apply;
            }
            if ($due <= 0.01) continue;

            $dateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $bill['date']) ?: $today;
            $days = max(0, (int)$dateObj->diff($today)->days);

            $meta = $supplierMeta[$sKey] ?? [
                'msmeType' => $bill['msmeType'],
                'udyamNo' => '',
                'terms' => $bill['terms'],
                'pan' => $bill['pan'],
                'gstin' => ''
            ];

            if (!isset($suppliersMap[$sName])) {
                $suppliersMap[$sName] = [
                    'name' => $sName,
                    'msmeType' => $meta['msmeType'],
                    'udyamNo' => $meta['udyamNo'],
                    'terms' => $meta['terms'],
                    'pan' => $meta['pan'],
                    'gstin' => $meta['gstin'],
                    'bucket0_30' => 0.0,
                    'bucket31_60' => 0.0,
                    'bucket61_90' => 0.0,
                    'bucket90Plus' => 0.0,
                    'totalDue' => 0.0,
                    'msmeOverdue' => 0.0,
                    'billCount' => 0
                ];
            }

            if ($days <= 30) $suppliersMap[$sName]['bucket0_30'] += $due;
            elseif ($days <= 60) $suppliersMap[$sName]['bucket31_60'] += $due;
            elseif ($days <= 90) $suppliersMap[$sName]['bucket61_90'] += $due;
            else $suppliersMap[$sName]['bucket90Plus'] += $due;

            $suppliersMap[$sName]['totalDue'] += $due;
            $suppliersMap[$sName]['billCount']++;

            $isMsme = in_array($meta['msmeType'], ['Micro', 'Small'], true);
            if ($isMsme && $days > $meta['terms']) {
                $suppliersMap[$sName]['msmeOverdue'] += $due;
            }
        }

        $debtorList = array_values($debtorsMap);
        usort($debtorList, static fn($a, $b) => $b['totalDue'] <=> $a['totalDue']);
        $debtorPartiesUi = [];
        foreach ($debtorList as &$d) {
            foreach (['bucket0_30', 'bucket31_60', 'bucket61_90', 'bucket90Plus', 'totalDue'] as $k) {
                $d[$k] = round($d[$k], 2);
            }
            $debtorPartiesUi[] = [
                'name' => $d['name'],
                'phone' => $d['phone'],
                'gstin' => $d['gstin'],
                'pan' => $d['pan'],
                'total' => $d['totalDue'],
                'billCount' => $d['billCount'],
                'buckets' => [
                    '0-30' => $d['bucket0_30'],
                    '31-60' => $d['bucket31_60'],
                    '61-90' => $d['bucket61_90'],
                    '90+' => $d['bucket90Plus'],
                ],
            ];
        }
        unset($d);

        $creditorList = array_values($suppliersMap);
        usort($creditorList, static fn($a, $b) => $b['totalDue'] <=> $a['totalDue']);
        $creditorPartiesUi = [];
        foreach ($creditorList as &$c) {
            foreach (['bucket0_30', 'bucket31_60', 'bucket61_90', 'bucket90Plus', 'totalDue', 'msmeOverdue'] as $k) {
                $c[$k] = round($c[$k], 2);
            }
            $isMsmeFlag = in_array($c['msmeType'], ['Micro', 'Small'], true);
            $creditorPartiesUi[] = [
                'name' => $c['name'],
                'msmeType' => $c['msmeType'],
                'udyamNo' => $c['udyamNo'],
                'isMsme' => $isMsmeFlag,
                'msmeRegistered' => $isMsmeFlag,
                'total' => $c['totalDue'],
                'msmeOverdue' => $c['msmeOverdue'],
                'billCount' => $c['billCount'],
                'buckets' => [
                    '0-30' => $c['bucket0_30'],
                    '31-60' => $c['bucket31_60'],
                    '61-90' => $c['bucket61_90'],
                    '90+' => $c['bucket90Plus'],
                ],
            ];
        }
        unset($c);

        $debtorTotals = [
            'bucket0_30' => round(array_sum(array_column($debtorList, 'bucket0_30')), 2),
            'bucket31_60' => round(array_sum(array_column($debtorList, 'bucket31_60')), 2),
            'bucket61_90' => round(array_sum(array_column($debtorList, 'bucket61_90')), 2),
            'bucket90Plus' => round(array_sum(array_column($debtorList, 'bucket90Plus')), 2),
            'totalDue' => round(array_sum(array_column($debtorList, 'totalDue')), 2),
        ];

        $creditorTotals = [
            'bucket0_30' => round(array_sum(array_column($creditorList, 'bucket0_30')), 2),
            'bucket31_60' => round(array_sum(array_column($creditorList, 'bucket31_60')), 2),
            'bucket61_90' => round(array_sum(array_column($creditorList, 'bucket61_90')), 2),
            'bucket90Plus' => round(array_sum(array_column($creditorList, 'bucket90Plus')), 2),
            'totalDue' => round(array_sum(array_column($creditorList, 'totalDue')), 2),
            'msmeOverdue' => round(array_sum(array_column($creditorList, 'msmeOverdue')), 2),
        ];

        $isPaginated = $page !== null || $limit !== null;
        $partyLimit = max(1,min(100,$limit ?? 25));
        $partyPage = max(1,$page ?? 1);
        $debtorPage = $isPaginated ? bcPaginateReportRows($debtorPartiesUi,$partyPage,$partyLimit) : null;
        $creditorPage = $isPaginated ? bcPaginateReportRows($creditorPartiesUi,$partyPage,$partyLimit) : null;
        $debtorRawPage = $isPaginated ? bcPaginateReportRows($debtorList,$partyPage,$partyLimit) : null;
        $creditorRawPage = $isPaginated ? bcPaginateReportRows($creditorList,$partyPage,$partyLimit) : null;

        $agingResult = [
            'debtors' => [
                'totalOutstanding' => $debtorTotals['totalDue'],
                'total' => $debtorPage['total'] ?? count($debtorPartiesUi),
                'page' => $debtorPage['page'] ?? 1,
                'pageSize' => $debtorPage['pageSize'] ?? count($debtorPartiesUi),
                'totalPages' => $debtorPage['totalPages'] ?? 1,
                'buckets' => [
                    '0-30' => $debtorTotals['bucket0_30'],
                    '31-60' => $debtorTotals['bucket31_60'],
                    '61-90' => $debtorTotals['bucket61_90'],
                    '90+' => $debtorTotals['bucket90Plus'],
                ],
                'parties' => $debtorPage['rows'] ?? $debtorPartiesUi,
            ],
            'creditors' => [
                'totalOutstanding' => $creditorTotals['totalDue'],
                'total' => $creditorPage['total'] ?? count($creditorPartiesUi),
                'page' => $creditorPage['page'] ?? 1,
                'pageSize' => $creditorPage['pageSize'] ?? count($creditorPartiesUi),
                'totalPages' => $creditorPage['totalPages'] ?? 1,
                'buckets' => [
                    '0-30' => $creditorTotals['bucket0_30'],
                    '31-60' => $creditorTotals['bucket31_60'],
                    '61-90' => $creditorTotals['bucket61_90'],
                    '90+' => $creditorTotals['bucket90Plus'],
                ],
                'parties' => $creditorPage['rows'] ?? $creditorPartiesUi,
            ],
            'debtorList' => $debtorRawPage['rows'] ?? $debtorList,
            'debtorTotals' => $debtorTotals,
            'creditorList' => $creditorRawPage['rows'] ?? $creditorList,
            'creditorTotals' => $creditorTotals,
            'totalReceivables' => $debtorTotals['totalDue'],
            'unappliedCredit' => round($unappliedCredit,2),
            'totalPayables' => $creditorTotals['totalDue'],
            'totalMsmeOverdue' => $creditorTotals['msmeOverdue'],
            'asOfDate' => $cutoffDate
        ];
        if ($agingCacheKey !== null) bcReportCachePut($pdo, $financialYear, $agingCacheKey, $agingRev, $agingResult);
        return $agingResult;
    }

    private static function netCreditSalesForRatio(PDO $pdo, string $fy, string $start, string $end): ?float
    {
        $creditInvoices = $creditNumbers = [];
        $total = 0.0;
        foreach (loadRecordTableChunks($pdo,BILLCRAFT_TABLES['invoices'],$fy,BILLCRAFT_DB_BATCH_SIZE,
            ['id','no','date','invType','openingBalance','paymentMode','total','grandTotal'],$start,$end) as $invoice) {
            if (!empty($invoice['openingBalance']) || strcasecmp((string)($invoice['invType'] ?? ''),'Proforma Invoice') === 0) continue;
            $mode = strtolower(trim((string)($invoice['paymentMode'] ?? '')));
            if (!in_array($mode,['credit','credit sale','on credit'],true)) {
                if (bcCanonicalCashBankType($mode) !== null || in_array($mode,['imps','card','debit card','credit card'],true)) continue;
                return null;
            }
            if (!empty($invoice['id'])) $creditInvoices[(string)$invoice['id']] = true;
            if (!empty($invoice['no'])) $creditNumbers[strtolower(trim((string)$invoice['no']))] = true;
            $total += bcDeltaNumber($invoice,['total','grandTotal']);
        }
        if (!$creditInvoices && !$creditNumbers) return 0.0;
        foreach (loadRecordTableChunks($pdo,BILLCRAFT_TABLES['creditNotes'],$fy,BILLCRAFT_DB_BATCH_SIZE,
            ['date','type','total','origInvId','origInv','supplierId','supplierName','supplier'],$start,$end) as $note) {
            if (!empty($note['supplierId']) || !empty($note['supplierName']) || !empty($note['supplier'])) continue;
            $id = (string)($note['origInvId'] ?? '');
            if ($id !== '' ? !isset($creditInvoices[$id]) : !isset($creditNumbers[strtolower(trim((string)($note['origInv'] ?? '')))])) continue;
            $total += (strcasecmp((string)($note['type'] ?? ''),'Debit Note') === 0 ? 1 : -1) * bcDeltaNumber($note,['total']);
        }
        return round($total,2);
    }

    public static function calculateRatioAnalysis(PDO $pdo, string $financialYear, ?string $asOfDate = null): array {
        bcBusinessStep(__FUNCTION__);
        $year = (int)substr($financialYear,3,4);
        $start = sprintf('%04d-04-01',$year);
        $reportEnd = min(date('Y-m-d'),sprintf('%04d-03-31',$year+1));
        $effectiveAsOf = $asOfDate === null || $asOfDate === '' ? $reportEnd : min($asOfDate,$reportEnd);
        if (bcDeltaDate(['date'=>$effectiveAsOf]) === '') throw new InvalidArgumentException('Invalid ratio date.');
        if ($effectiveAsOf < $start) throw new InvalidArgumentException('Ratio date precedes the financial year.');
        $ratioRev = bcLedgerProjectionRevision($pdo, $financialYear, false);
        $ratioCacheKey = 'ratios:' . $effectiveAsOf;
        $ratioCached = bcReportCacheGet($pdo, $financialYear, $ratioCacheKey, $ratioRev);
        if ($ratioCached !== null) return $ratioCached;
        $periodDays = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($effectiveAsOf))->days + 1;
        $pnl = bcDeltaPnL($pdo, $financialYear, $start, $effectiveAsOf);
        $opening = loadRecordTable($pdo,BILLCRAFT_TABLES['openingBalances'],$financialYear)[0] ?? [];
        $accountBalances = bcDeltaAccountBalances($pdo, $financialYear, $effectiveAsOf);
        $aging = self::calculateAgingAnalysis($pdo, $financialYear, $effectiveAsOf);
        $stockValuation = self::stockValueForStatements($pdo, $financialYear, $effectiveAsOf);
        $assetRegister = self::calculateAssetRegister($pdo, $financialYear, $effectiveAsOf);
        $gst = self::calculateGstSummary($pdo, $financialYear, null, $effectiveAsOf);
        $tdsSummary = self::calculateTdsSummary($pdo, $financialYear, $effectiveAsOf);
        $payrollSummary = self::calculatePayrollSummary($pdo, $financialYear, $effectiveAsOf);
        $loanSummary = self::calculateLoanSummary($pdo, $financialYear, $effectiveAsOf);

        $cashBalance = (float)($accountBalances['cash'] ?? 0);
        $bankBalance = (float)($accountBalances['bank'] ?? 0);
        $cash = max(0.0, $cashBalance);
        $bank = max(0.0, $bankBalance);
        $debtors = max(0.0, (float)($aging['totalReceivables'] ?? 0));
        $inventory = max(0.0, (float)($stockValuation['totalStockValue'] ?? 0));
        $itc = max(0.0, (float)($gst['excessCredit'] ?? 0));
        $fixedAssets = max(0.0, (float)($assetRegister['totalNetBook'] ?? 0));
        $tdsRec = max(0.0, (float)($tdsSummary['netTdsReceivable'] ?? 0));

        $creditors = max(0.0, (float)($aging['totalPayables'] ?? 0));
        $gstDue = max(0.0, (float)($gst['netPayable'] ?? 0));
        $tdsDue = max(0.0, (float)($tdsSummary['netTdsPayable'] ?? 0));
        $pfDue = max(0.0, (float)($payrollSummary['pfPayable'] ?? 0));
        $loanDue = max(0.0, (float)($loanSummary['netLoanPayable'] ?? 0));
        $loanReceivable = max(0.0, (float)($loanSummary['netLoanReceivable'] ?? 0));
        $overdraft = max(0.0, -$cashBalance) + max(0.0, -$bankBalance);

        $settings = loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0] ?? [];
        $tax = bcBookIncomeTaxCalculation($financialYear,$settings,$pnl);
        $openingTaxPayable = (float)($opening['incomeTaxPayable'] ?? 0);
        $taxProvision = $tax['grossTax'] === null ? null : $openingTaxPayable + $tax['grossTax'];
        $paidTax = max(0.0,bcDeltaTotal($pdo,$financialYear,'income_tax_paid',null,$effectiveAsOf));
        $incomeTaxPayable = max(0.0,($taxProvision ?? $openingTaxPayable) - $paidTax);
        $advanceIncomeTax = $tax['rateConfigured'] ? max(0.0,$paidTax - $taxProvision) : max(0.0,$paidTax - $openingTaxPayable);
        $currentLoanReceivable = 0.0;
        $maturityLimit = (new DateTimeImmutable($effectiveAsOf))->modify('+1 year')->format('Y-m-d');
        $receivableLoans = $linkedPrincipal = [];
        $unlinkedRepayments = false;
        foreach (loadRecordTableChunks($pdo,BILLCRAFT_TABLES['loans'],$financialYear,BILLCRAFT_DB_BATCH_SIZE,
            ['id','loanId','date','type','amount','principalAmount','maturityDate','dueDate'],null,$effectiveAsOf) as $loan) {
            $kind = strtolower((string)($loan['type'] ?? ''));
            if (in_array($kind,['given','lent'],true) && !empty($loan['id'])) {
                $receivableLoans[$loan['id']] = $loan;
            } elseif ($kind === 'received_repayment') {
                $id = trim((string)($loan['loanId'] ?? ''));
                if ($id === '') $unlinkedRepayments = true;
                else $linkedPrincipal[$id] = ($linkedPrincipal[$id] ?? 0) + bcDeltaNumber($loan,['principalAmount','amount']);
            }
        }
        if (!$unlinkedRepayments) {
            foreach ($receivableLoans as $id => $loan) {
                $maturity = bcDeltaDate($loan,['maturityDate','dueDate']);
                if ($maturity !== '' && $maturity <= $maturityLimit) {
                    $currentLoanReceivable += max(0.0,bcDeltaNumber($loan,['principalAmount','amount']) - ($linkedPrincipal[$id] ?? 0));
                }
            }
        }
        $currentLoanReceivable = min($loanReceivable,$currentLoanReceivable);
        $currentAssets = round($cash + $bank + $debtors + $currentLoanReceivable + $inventory + $itc + $tdsRec + $advanceIncomeTax, 2);
        [$currentLoanDue,$salaryPayable] = self::currentBorrowingsAndSalary($pdo,$financialYear,$effectiveAsOf,$loanDue);
        // Unpaid interest booked as an expense is already in outstanding expense payables.
        $currentLiabilities = round($salaryPayable + (float)($aging['unappliedCredit'] ?? 0) + $currentLoanDue + $creditors + $gstDue + $tdsDue + $pfDue + $overdraft + $incomeTaxPayable + bcOutstandingExpensePayable($pdo,$financialYear,$effectiveAsOf), 2);
        $quickAssets = round($cash + $bank + $debtors, 2);
        $workingCapital = round($currentAssets - $currentLiabilities, 2);

        $totalAssets = round($currentAssets + $fixedAssets + ($loanReceivable - $currentLoanReceivable), 2);
        $totalLiabilities = round($currentLiabilities + ($loanDue - $currentLoanDue), 2);
        $netAssets = round($totalAssets - $totalLiabilities, 2);
        $equityJournalMovement = 0.0;
        $equityLedgers = ['capital account','owner capital',"owner's capital",'share capital','retained earnings','drawings','capital reserve'];
        foreach (loadRecordTableChunks($pdo,BILLCRAFT_TABLES['journalEntries'],$financialYear,BILLCRAFT_DB_BATCH_SIZE,
            ['date','voucherType','debitLedger','creditLedger','amount'],$start,$effectiveAsOf) as $journal) {
            if (($journal['voucherType'] ?? 'Journal') !== 'Journal') continue;
            $debit = in_array(strtolower(trim((string)($journal['debitLedger'] ?? ''))),$equityLedgers,true);
            $credit = in_array(strtolower(trim((string)($journal['creditLedger'] ?? ''))),$equityLedgers,true);
            $equityJournalMovement += ((int)$credit - (int)$debit) * bcDeltaNumber($journal,['amount']);
        }
        $equity = isset($opening['capital']) && is_numeric($opening['capital']) && $tax['grossTax'] !== null
            ? round((float)$opening['capital'] + (float)$pnl['netProfit'] - $tax['grossTax'] - (float)($opening['drawings'] ?? 0) + $equityJournalMovement,2) : null;

        $sales = max(0.0, (float)($pnl['turnover'] ?? 0));
        $cogs = max(0.0, (float)($pnl['cogs'] ?? 0));
        $grossProfit = (float)($pnl['grossProfit'] ?? 0);
        $netProfit = (float)($pnl['netProfit'] ?? 0);

        $currentRatio = $taxProvision !== null && $currentLiabilities > 0 ? round($currentAssets / $currentLiabilities, 2) : null;
        $quickRatio = $taxProvision !== null && $currentLiabilities > 0 ? round($quickAssets / $currentLiabilities, 2) : null;
        $debtEquityRatio = $equity > 0 ? round($loanDue / $equity, 2) : null;
        $grossMarginPct = $sales > 0 ? round(($grossProfit / $sales) * 100, 2) : null;
        $netMarginPct = $sales > 0 ? round(($netProfit / $sales) * 100, 2) : null;
        $workingCapitalTurnover = $taxProvision !== null && $workingCapital > 0 ? round($sales / $workingCapital, 2) : null;
        $openingTradeReceivables = $opening['receivables'] ?? $opening['debtors'] ?? null;
        $netCreditSales = is_numeric($openingTradeReceivables) ? self::netCreditSalesForRatio($pdo,$financialYear,$start,$effectiveAsOf) : null;
        $dso = is_numeric($openingTradeReceivables) && is_numeric($netCreditSales) && $netCreditSales > 0
            ? round(((float)$openingTradeReceivables + $debtors) / 2 / $netCreditSales * $periodDays, 1) : null;
        $openingInventory = $opening['inventory'] ?? $opening['stock'] ?? null;
        $averageInventory = is_numeric($openingInventory) ? ((float)$openingInventory + $inventory) / 2 : null;
        $inventoryTurnover = $averageInventory > 0 ? round($cogs / $averageInventory, 2) : null;
        $dsi = $averageInventory !== null && $cogs > 0 ? round($averageInventory / $cogs * $periodDays, 1) : null;
        $financeCosts = bcDeltaTotal($pdo, $financialYear, 'finance_cost', $start, $effectiveAsOf);
        $capitalEmployed = $totalAssets - $currentLiabilities;
        $rocePct = $taxProvision !== null && $capitalEmployed > 0 ? round(($netProfit + $financeCosts) / $capitalEmployed * 100, 2) : null;

        $ratioResult = [
            'currentRatio' => $currentRatio,
            'quickRatio' => $quickRatio,
            'workingCapital' => $workingCapital,
            'currentAssets' => $currentAssets,
            'currentLiabilities' => $currentLiabilities,
            'loanReceivable' => round($loanReceivable, 2),
            'debtEquityRatio' => $debtEquityRatio,
            'grossProfitMargin' => $grossMarginPct,
            'netProfitMargin' => $netMarginPct,
            'roce' => $rocePct,
            'daysSalesOutstanding' => $dso,
            'daysSalesInventory' => $dsi,
            'inventoryTurnover' => $inventoryTurnover,
            'workingCapitalTurnover' => $workingCapitalTurnover,
            'liquidity' => [
                'currentRatio' => $currentRatio,
                'currentRatioBenchmark' => 'Indicative: 1.33 - 2.00',
                'currentRatioStatus' => $currentRatio === null ? null : ($currentRatio >= 1.33 ? 'healthy' : ($currentRatio >= 1.0 ? 'warning' : 'danger')),
                'quickRatio' => $quickRatio,
                'quickRatioBenchmark' => 'Indicative: 1.00',
                'quickRatioStatus' => $quickRatio === null ? null : ($quickRatio >= 1.0 ? 'healthy' : 'warning'),
                'workingCapital' => $workingCapital,
                'currentAssets' => $currentAssets,
                'currentLiabilities' => $currentLiabilities,
            ],
            'profitability' => [
                'grossMarginPct' => $grossMarginPct,
                'netMarginPct' => $netMarginPct,
                'netProfit' => round($netProfit, 2),
                'grossProfit' => round($grossProfit, 2),
                'rocePct' => $rocePct,
                'roceBenchmark' => 'Indicative: > 15%',
                'roceStatus' => $rocePct === null ? null : ($rocePct >= 15 ? 'healthy' : 'warning')
            ],
            'leverage' => [
                'debtEquityRatio' => $debtEquityRatio,
                'debtEquityBenchmark' => 'Indicative: < 1.50',
                'debtEquityStatus' => $debtEquityRatio === null ? null : ($debtEquityRatio <= 1.50 ? 'healthy' : 'danger'),
                'totalDebt' => round($loanDue, 2),
                'netWorth' => $equity,
                'netAssets' => $netAssets,
                'equityDifference' => $equity === null ? null : round($netAssets - $equity,2)
            ],
            'asOfDate' => $effectiveAsOf,
            'efficiency' => [
                'dsoDays' => $dso,
                'dsoBenchmark' => 'Indicative: < 45 days',
                'dsoStatus' => $dso === null ? null : ($dso <= 45 ? 'healthy' : 'warning'),
                'inventoryTurnover' => $inventoryTurnover,
                'dsiDays' => $dsi,
                'workingCapitalTurnover' => $workingCapitalTurnover
            ]
        ];
        bcReportCachePut($pdo, $financialYear, $ratioCacheKey, $ratioRev, $ratioResult);
        return $ratioResult;
    }

    public static function generateTallyXml(PDO $pdo, string $financialYear, ?string $overrideCompanyName = null): string {
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
        $company = is_array($settings['company'] ?? null) ? $settings['company'] : [];
        $rawCompany = trim((string)($company['name'] ?? ''));
        if ($rawCompany === '' && $overrideCompanyName !== null && trim($overrideCompanyName) !== '') {
            $rawCompany = trim($overrideCompanyName);
        }
        $companyName = htmlspecialchars($rawCompany !== '' ? $rawCompany : 'BillCraft Enterprise', ENT_XML1);

        $dayBook = self::calculateDayBook($pdo, $financialYear);
        $vouchers = $dayBook['vouchers'];
        $customers = loadRecordTable($pdo, BILLCRAFT_TABLES['customers'], $financialYear);
        $suppliers = loadRecordTable($pdo, BILLCRAFT_TABLES['suppliers'], $financialYear);

        $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n";
        $xml .= "<ENVELOPE>\n";
        $xml .= "  <HEADER>\n";
        $xml .= "    <TALLYREQUEST>Import Data</TALLYREQUEST>\n";
        $xml .= "  </HEADER>\n";
        $xml .= "  <BODY>\n";
        $xml .= "    <IMPORTDATA>\n";
        $xml .= "      <REQUESTDESC>\n";
        $xml .= "        <REPORTNAME>All Masters</REPORTNAME>\n";
        $xml .= "        <STATICVARIABLES>\n";
        $xml .= "          <SVCURRENTCOMPANY>" . $companyName . "</SVCURRENTCOMPANY>\n";
        $xml .= "        </STATICVARIABLES>\n";
        $xml .= "      </REQUESTDESC>\n";
        $xml .= "      <REQUESTDATA>\n";
        $xml .= "        <TALLYMESSAGE xmlns:UDF=\"TallyUDF\">\n";

        $standardLedgers = [
            ['Sales Account', 'Sales Accounts'],
            ['Purchase Account', 'Purchase Accounts'],
            ['Cash', 'Cash-in-Hand'],
            ['Bank Account', 'Bank Accounts'],
            ['Output CGST', 'Duties & Taxes'],
            ['Output SGST', 'Duties & Taxes'],
            ['Output IGST', 'Duties & Taxes'],
            ['Input CGST', 'Duties & Taxes'],
            ['Input SGST', 'Duties & Taxes'],
            ['Input IGST', 'Duties & Taxes'],
            ['Salaries & Wages', 'Indirect Expenses'],
            ['Office Expenses', 'Indirect Expenses'],
            ['Rent Account', 'Indirect Expenses'],
            ['Capital Account', 'Capital Account'],
            ['Round Off', 'Indirect Expenses']
        ];
        foreach ($standardLedgers as [$name, $group]) {
            $xml .= "          <LEDGER NAME=\"" . htmlspecialchars($name, ENT_XML1) . "\" ACTION=\"Create\">\n";
            $xml .= "            <NAME>" . htmlspecialchars($name, ENT_XML1) . "</NAME>\n";
            $xml .= "            <PARENT>" . htmlspecialchars($group, ENT_XML1) . "</PARENT>\n";
            $xml .= "            <ISBILLWISEON>No</ISBILLWISEON>\n";
            $xml .= "          </LEDGER>\n";
        }

        foreach ($customers as $c) {
            $cName = htmlspecialchars(trim((string)($c['name'] ?? 'Customer')), ENT_XML1);
            $gstin = htmlspecialchars(trim((string)($c['gstin'] ?? '')), ENT_XML1);
            $pan = htmlspecialchars(trim((string)($c['pan'] ?? '')), ENT_XML1);
            $xml .= "          <LEDGER NAME=\"" . $cName . "\" ACTION=\"Create\">\n";
            $xml .= "            <NAME>" . $cName . "</NAME>\n";
            $xml .= "            <PARENT>Sundry Debtors</PARENT>\n";
            $xml .= "            <ISBILLWISEON>Yes</ISBILLWISEON>\n";
            if ($gstin !== '') $xml .= "            <PARTYGSTIN>" . $gstin . "</PARTYGSTIN>\n";
            if ($pan !== '') $xml .= "            <PANNUMBER>" . $pan . "</PANNUMBER>\n";
            $xml .= "          </LEDGER>\n";
        }

        foreach ($suppliers as $s) {
            $sName = htmlspecialchars(trim((string)($s['name'] ?? 'Supplier')), ENT_XML1);
            $gstin = htmlspecialchars(trim((string)($s['gstin'] ?? '')), ENT_XML1);
            $pan = htmlspecialchars(trim((string)($s['pan'] ?? '')), ENT_XML1);
            $xml .= "          <LEDGER NAME=\"" . $sName . "\" ACTION=\"Create\">\n";
            $xml .= "            <NAME>" . $sName . "</NAME>\n";
            $xml .= "            <PARENT>Sundry Creditors</PARENT>\n";
            $xml .= "            <ISBILLWISEON>Yes</ISBILLWISEON>\n";
            if ($gstin !== '') $xml .= "            <PARTYGSTIN>" . $gstin . "</PARTYGSTIN>\n";
            if ($pan !== '') $xml .= "            <PANNUMBER>" . $pan . "</PANNUMBER>\n";
            $xml .= "          </LEDGER>\n";
        }

        $xml .= "        </TALLYMESSAGE>\n";
        $xml .= "        <TALLYMESSAGE xmlns:UDF=\"TallyUDF\">\n";

        foreach ($vouchers as $v) {
            $dateClean = str_replace('-', '', (string)($v['date'] ?? date('Ymd')));
            $vchType = (string)($v['vchType'] ?? 'Journal');
            $vchNo = htmlspecialchars((string)($v['vchNo'] ?? ''), ENT_XML1);
            $party = htmlspecialchars((string)($v['particulars'] ?? 'Party'), ENT_XML1);
            $narration = htmlspecialchars((string)($v['narration'] ?? ''), ENT_XML1);
            $amt = (float)($v['amount'] ?? 0);
            if ($amt <= 0.001) continue;

            $xml .= "          <VOUCHER VCHTYPE=\"" . htmlspecialchars($vchType, ENT_XML1) . "\" ACTION=\"Create\">\n";
            $xml .= "            <DATE>" . $dateClean . "</DATE>\n";
            $xml .= "            <VOUCHERTYPENAME>" . htmlspecialchars($vchType, ENT_XML1) . "</VOUCHERTYPENAME>\n";
            $xml .= "            <VOUCHERNUMBER>" . $vchNo . "</VOUCHERNUMBER>\n";
            $xml .= "            <PARTYLEDGERNAME>" . $party . "</PARTYLEDGERNAME>\n";
            $xml .= "            <NARRATION>" . $narration . "</NARRATION>\n";

            if ($vchType === 'Sales' || $vchType === 'Purchase') {
                $isSales = $vchType === 'Sales';
                $taxable = max(0.0, (float)($v['taxable'] ?? $amt));
                $gst = max(0.0, (float)($v['gst'] ?? 0));
                $cgst = max(0.0, (float)($v['cgst'] ?? 0));
                $sgst = max(0.0, (float)($v['sgst'] ?? 0));
                $igst = max(0.0, (float)($v['igst'] ?? 0));
                if ($cgst + $sgst + $igst <= 0.005 && $gst > 0.005) {
                    if (!empty($v['isInter'])) $igst = $gst;
                    else { $cgst = round($gst / 2, 2); $sgst = $cgst; }
                }
                $computedRoundOff = round($amt - $taxable - $cgst - $sgst - $igst, 2);
                $storedRoundOff = (float)($v['roundOff'] ?? $computedRoundOff);
                $roundOff = abs($storedRoundOff - $computedRoundOff) <= 0.01 ? $storedRoundOff : $computedRoundOff;
                $appendLedger = static function(string $ledger, float $signedAmount) use ($party): string {
                    if (abs($signedAmount) <= 0.005) return '';
                    $name = $ledger === $party ? $party : htmlspecialchars($ledger, ENT_XML1);
                    return "            <ALLLEDGERENTRIES.LIST>\n" .
                        "              <LEDGERNAME>{$name}</LEDGERNAME>\n" .
                        "              <ISDEEMEDPOSITIVE>" . ($signedAmount < 0 ? 'Yes' : 'No') . "</ISDEEMEDPOSITIVE>\n" .
                        "              <AMOUNT>" . number_format($signedAmount, 2, '.', '') . "</AMOUNT>\n" .
                        "            </ALLLEDGERENTRIES.LIST>\n";
                };
                $xml .= $appendLedger($isSales ? $party : 'Purchase Account', $isSales ? -$amt : -$taxable);
                if ($isSales) $xml .= $appendLedger('Sales Account', $taxable);
                $xml .= $appendLedger($isSales ? 'Output CGST' : 'Input CGST', ($isSales ? 1.0 : -1.0) * $cgst);
                $xml .= $appendLedger($isSales ? 'Output SGST' : 'Input SGST', ($isSales ? 1.0 : -1.0) * $sgst);
                $xml .= $appendLedger($isSales ? 'Output IGST' : 'Input IGST', ($isSales ? 1.0 : -1.0) * $igst);
                if (abs($roundOff) > 0.005) $xml .= $appendLedger('Round Off', ($isSales ? 1.0 : -1.0) * $roundOff);
                if ($isSales) {
                    // The customer ledger is already the first entry; all credits balance to its invoice total.
                } else {
                    $xml .= $appendLedger($party, $amt);
                }
            } elseif ($vchType === 'Receipt') {
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>Bank Account</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>-" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $party . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
            } elseif ($vchType === 'Payment') {
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $party . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>-" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>Bank Account</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
            } elseif ($vchType === 'Contra') {
                $drName = htmlspecialchars((string)($v['debitLedger'] ?? 'Bank Account'), ENT_XML1);
                $crName = htmlspecialchars((string)($v['creditLedger'] ?? 'Cash'), ENT_XML1);
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $drName . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>-" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $crName . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
            } elseif ($vchType === 'Credit Note') {
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>Sales Return</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>-" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $party . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
            } elseif ($vchType === 'Debit Note') {
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $party . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>-" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>Purchase Return</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
            } else {
                $drName = htmlspecialchars((string)($v['debitLedger'] ?? $party), ENT_XML1);
                $crName = htmlspecialchars((string)($v['creditLedger'] ?? 'Office Expenses'), ENT_XML1);
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $drName . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>-" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
                $xml .= "            <ALLLEDGERENTRIES.LIST>\n";
                $xml .= "              <LEDGERNAME>" . $crName . "</LEDGERNAME>\n";
                $xml .= "              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>\n";
                $xml .= "              <AMOUNT>" . number_format($amt, 2, '.', '') . "</AMOUNT>\n";
                $xml .= "            </ALLLEDGERENTRIES.LIST>\n";
            }
            $xml .= "          </VOUCHER>\n";
        }
        $xml .= "        </TALLYMESSAGE>\n";
        $xml .= "      </REQUESTDATA>\n";
        $xml .= "    </BODY>\n";
        $xml .= "</ENVELOPE>\n";
        return $xml;
    }

    public static function getAuditTrail(PDO $pdo, string $financialYear, int $page = 1, int $limit = 100, ?string $afterId = null): array {
        $offset = ($page - 1) * $limit;
        if ($page === 1) {
            $fy = $pdo->quote($financialYear);
            $records = $pdo->query("SELECT a.*, (SELECT COUNT(*) FROM billcraft_audit_trail
                WHERE financial_year=$fy) AS bc_total FROM billcraft_audit_trail a
                WHERE a.financial_year=$fy ORDER BY a.id DESC LIMIT " . max(1,$limit))->fetchAll(PDO::FETCH_ASSOC);
            $total = (int)($records[0]['bc_total'] ?? 0);
            foreach (array_keys($records) as $index) unset($records[$index]['bc_total']);
            $totalPages = max(1, (int)ceil($total / $limit));
        } else {
            $countStmt = $pdo->prepare('SELECT COUNT(*) FROM billcraft_audit_trail WHERE financial_year = ?');
            $countStmt->execute([$financialYear]);
            $total = (int)$countStmt->fetchColumn();
            $totalPages = max(1, (int)ceil($total / $limit));

            $seek = $page > 1 && $afterId !== null && preg_match('/\A[1-9][0-9]{0,19}\z/', $afterId);
            if ($seek) {
                $stmt = $pdo->prepare('SELECT * FROM billcraft_audit_trail WHERE financial_year = ? AND id < ? ORDER BY id DESC LIMIT ?');
                $stmt->bindValue(2, $afterId, PDO::PARAM_STR);
                $stmt->bindValue(3, $limit, PDO::PARAM_INT);
            } else {
                $stmt = $pdo->prepare('SELECT audit.* FROM billcraft_audit_trail audit JOIN (SELECT id FROM billcraft_audit_trail WHERE financial_year = ? ORDER BY id DESC LIMIT ? OFFSET ?) page_ids ON page_ids.id = audit.id ORDER BY audit.id DESC');
                $stmt->bindValue(2, $limit, PDO::PARAM_INT);
                $stmt->bindValue(3, $offset, PDO::PARAM_INT);
            }
            $stmt->bindValue(1, $financialYear, PDO::PARAM_STR);
            $stmt->execute();
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        }
        $logs = [];
        foreach ($records as $row) {
            $logs[] = [
                'id' => (int)($row['id'] ?? 0),
                'timestamp' => (string)($row['created_at'] ?? ''),
                'user' => (string)($row['user_email'] ?? '') ?: 'system',
                'action' => (string)($row['action_type'] ?? ''),
                'entity' => (string)($row['collection_name'] ?? ''),
                'recordId' => (string)($row['record_id'] ?? ''),
                'voucherNo' => (string)($row['voucher_no'] ?? ''),
                'narration' => (string)($row['details'] ?? ''),
                'summary' => (string)($row['details'] ?? ''),
            ];
        }

        return [
            'logs' => $logs,
            'records' => $records,
            'nextCursor' => $records ? (string)$records[array_key_last($records)]['id'] : null,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'totalPages' => $totalPages
        ];
    }

    public static function auditRelationalLinks(PDO $pdo, string $financialYear): array {
        $invoices = loadRecordTableFields($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, ['id','no','customer']);
        $payments = loadRecordTableFields($pdo, BILLCRAFT_TABLES['payments'], $financialYear, ['id','inv','invoiceId','amount']);
        $creditNotes = loadRecordTableFields($pdo, BILLCRAFT_TABLES['creditNotes'], $financialYear, ['id','origInvId','origInv','total']);
        $purchases = loadRecordTableFields($pdo, BILLCRAFT_TABLES['purchases'], $financialYear, ['id','moveId','billNo']);
        $moves = loadRecordTableFields($pdo, BILLCRAFT_TABLES['moves'], $financialYear, ['id','pid','productId']);
        $products = loadRecordTableFields($pdo, BILLCRAFT_TABLES['products'], $financialYear, ['id','name']);

        $invIds = [];
        $invNos = [];
        foreach ($invoices as $inv) {
            $id = (string)($inv['id'] ?? '');
            if ($id !== '') $invIds[$id] = true;
            $no = strtolower(trim((string)($inv['no'] ?? '')));
            if ($no !== '') $invNos[$no] = true;
        }
        $moveIds = [];
        foreach ($moves as $m) {
            $id = (string)($m['id'] ?? '');
            if ($id !== '') $moveIds[$id] = true;
        }
        $productIds = [];
        foreach ($products as $p) {
            $id = (string)($p['id'] ?? '');
            if ($id !== '') $productIds[$id] = true;
        }

        $orphanPayments = 0;
        foreach ($payments as $p) {
            $ref = (string)($p['inv'] ?? $p['invoiceId'] ?? '');
            if ($ref !== '' && !isset($invIds[$ref])) $orphanPayments++;
        }
        $orphanCreditNotes = 0;
        foreach ($creditNotes as $cn) {
            $refId = (string)($cn['origInvId'] ?? '');
            $refNo = strtolower(trim((string)($cn['origInv'] ?? '')));
            if (($refId !== '' && !isset($invIds[$refId])) && ($refNo === '' || !isset($invNos[$refNo]))) {
                $orphanCreditNotes++;
            }
        }
        $orphanPurchases = 0;
        foreach ($purchases as $pur) {
            $mid = (string)($pur['moveId'] ?? '');
            if ($mid !== '' && !isset($moveIds[$mid])) $orphanPurchases++;
        }
        $orphanMoves = 0;
        foreach ($moves as $m) {
            $pid = (string)($m['pid'] ?? $m['productId'] ?? '');
            if ($pid !== '' && !isset($productIds[$pid])) $orphanMoves++;
        }

        $tb = self::calculateTrialBalance($pdo, $financialYear);
        $bs = self::calculateTallyBalanceSheet($pdo, $financialYear);

        return [
            'financialYear' => $financialYear,
            'counts' => [
                'invoices' => count($invoices),
                'payments' => count($payments),
                'creditNotes' => count($creditNotes),
                'purchases' => count($purchases),
                'moves' => count($moves),
                'products' => count($products),
            ],
            'issues' => [
                'orphanPayments' => $orphanPayments,
                'orphanCreditNotes' => $orphanCreditNotes,
                'orphanPurchases' => $orphanPurchases,
                'orphanMoves' => $orphanMoves,
            ],
            'totalIssues' => $orphanPayments + $orphanCreditNotes + $orphanPurchases + $orphanMoves,
            'trialBalanceBalanced' => (bool)($tb['isBalanced'] ?? false),
            'trialBalanceDiff' => (float)($tb['difference'] ?? 0),
            'balanceSheetBalanced' => (bool)($bs['isBalanced'] ?? false),
            'balanceSheetDiff' => (float)($bs['difference'] ?? 0),
        ];
    }

}
