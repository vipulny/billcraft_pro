<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/**
 * Build synthetic, linked FY books and multilingual intent examples.
 * No production input. PHP replacement for training_data.py.
 */
const BC_TRAIN_MIB = 1024 * 1024;
const BC_TRAIN_NAMES = ['Ravi', 'Meera', 'Nisha', 'Kavya', 'Mohan', 'Raj', 'Aman', 'Priya', 'Neha', 'Ajay', 'Arjun', 'Deepak', 'Farah', 'Rahul', 'Riya', 'Jaya'];
const BC_TRAIN_SURNAMES = ['Shah', 'Das', 'Gupta', 'Roy', 'Rao', 'Sharma', 'Khan', 'Singh', 'Patel', 'Joshi', 'Verma', 'Jain', 'Dev', 'Sen', 'Kumar', 'Kapur'];
const BC_TRAIN_GOODS = ['Pen', 'Notebook', 'Folder', 'Pencil', 'Stapler', 'Marker', 'Paper', 'Eraser', 'Register', 'Brush', 'Clip', 'Tape'];
const BC_TRAIN_COLORS = ['Blue', 'Red', 'Black', 'Yellow', 'Green', 'White', 'Orange', 'Pink', 'Grey', 'Purple', 'Silver', 'Gold'];

function bcTrainRoot(): string
{
    require_once __DIR__.'/../bill/TrainingBundle.php';
    $root = rtrim(TrainingBundle::output(),'/');
    if (!is_dir($root) && !mkdir($root, 0775, true) && !is_dir($root)) {
        throw new RuntimeException("Could not create training directory: {$root}");
    }
    return $root;
}

function bcTrainTopics(): array
{
    return [
        'sales' => [
            'turnover|sales revenue|total sales|sales amount|sales turnover',
            'bikri|kul sale|trurover|total bikri|turn over ki report|turn over',
            'टर्नओवर|बिक्री|कुल बिक्री|बिक्री की रकम|कुल कारोबार|कारोबार',
        ],
        'gst' => [
            'output GST|GST paid|input tax credit|GST summary|GST liability',
            'GST ka total amount|kul GST amount|GST ka hisab|kitna GST jama hua|input ITC|GST baki|total GST',
            'जीएसटी|कुल GST|इनपुट टैक्स क्रेडिट|भरा गया जीएसटी|जीएसटी का हिसाब',
        ],
        'pnl' => [
            'net profit|gross profit|profit and loss|net loss|profit margin',
            'munafa|nuksan|net profit|kitna fayda hua|profit ka hisab',
            'मुनाफा|शुद्ध लाभ|नुकसान|लाभ और हानि|सकल लाभ',
        ],
        'expenses' => [
            'operating expenses|expenses|total expenditure|expense summary|spending on operations|business spending',
            'kharcha|kharch|kharchon ka total|expenses ka hisab|kitna kharch hua',
            'खर्च|कुल खर्च|व्यय|कारोबारी खर्च|खर्च का हिसाब',
        ],
        'stock' => [
            'FIFO stock for {item}|available units for {item}|inventory value|stock levels|low stock|stock valuation|inventory summary',
            '{item} ka FIFO stock|{item} kitne unit bache|stock ki value|kitna maal bacha|stock ka hisab|low stock|inventory',
            '{item} का FIFO स्टॉक|{item} की उपलब्ध मात्रा|स्टॉक|स्टॉक की कीमत|कम स्टॉक|बचा माल|माल की कीमत',
        ],
        'receivables' => [
            'outstanding after partial payments|customer balance after TDS|customer dues|unpaid invoices|accounts receivable|outstanding sales|customer receivables|receivables',
            'partial payment ke baad baki|TDS ke baad bakaya|grahak ka baki|bakaya|customer udhar|kitna paisa aana hai|unpaid bills',
            'किस्त के बाद बकाया|टीडीएस के बाद बकाया|बकाया|ग्राहकों से मिलने वाली रकम|ग्राहक का उधार|बाकी रकम|अवैतनिक चालान|लंबित बिल|अवैतनिक बिल',
        ],
        'payables' => [
            'supplier dues|vendor balances|purchase payables|accounts payable|pending suppliers balance|dues to suppliers|unpaid suppliers',
            'supplier baki|vendor ko dena hai|purchase udhar|supplier ka payment|kitna dena hai',
            'सप्लायर का बकाया|देय राशि|खरीद का उधार|विक्रेता का भुगतान|सप्लायर को देय रकम',
        ],
        'invoice' => [
            'payment by invoice ID {ref}|cash receipts for invoice {ref}|invoice {ref} balance after credit note|invoice {ref} details|bill {ref} balance|items in {ref}|invoice number {ref}|payment on {ref}',
            'invoice ID {ref} ka payment|{ref} ka UPI payment|bill {ref} me kitna baki hai|invoice {ref} ka detail|bill {ref} ki baki|invioce {ref} mai kya hai|{ref} ka hisab|{ref} ka bill',
            'बिल आईडी {ref} का भुगतान|बिल {ref} में नकद जमा|बिल {ref} की जानकारी|इनवॉइस {ref} का विवरण|{ref} का बकाया|बिल {ref} का भुगतान|{ref} का सामान',
        ],
        'search' => [
            'barcode lookup {item}|search SKU {item}|find by product code {item}|product lookup by name {item}|find customer {name}|search product {item}|lookup supplier {vendor}|customer {name} phone|find item {item}|lookup product {item}|find product {item}',
            'barcode se {item} dhundo|SKU se {item} khojo|customer {name} dhundo|product {item} khojo|supplier {vendor} dhundo|{name} ka phone|{item} ka rate dikhao|item {item} ka price|{item} ka rate',
            'बारकोड से {item} खोजें|SKU से {item} खोजें|ग्राहक {name} खोजें|प्रोडक्ट {item} ढूँढो|सप्लायर {vendor} खोजें|{name} का फोन|{item} का भाव दिखाओ|{item} की कीमत खोजें|{item} का भाव',
        ],
        'customerDraft' => [
            'add customer {name}|create customer {name}|new customer {name}',
            'customer banao {name}|add costome {name}|grahak add karo {name}',
            'ग्राहक जोड़ें {name}|नया ग्राहक {name}|ग्राहक बनाओ {name}',
        ],
        'productDraft' => [
            'add product {item}, sale {sale}|create item {item}, price {sale}|new product {item}, gst {tax}',
            'product banao {item}, sale {sale}|add product {item}, gst {tax}|item add karo {item}, price {sale}',
            'नया प्रोडक्ट {item}, sale {sale}|उत्पाद जोड़ें {item}, gst {tax}|प्रोडक्ट बनाओ {item}, sale {sale}',
        ],
        'billDraft' => [
            'create bill for {name}, {item} x {qty}|make invoice for {name}, {qty} {item}|new bill {name}, {item} qty {qty}',
            '{name} ka bill banao, {qty} {item}|craete bill {name}, {item} x {qty}|invoice banao {name}, {item} qty {qty}',
            '{name} का बिल बनाओ, {qty} {item}|बिल बनाएं {name}, {item} मात्रा {qty}|नया बिल {name}, {item} x {qty}',
        ],
    ];
}

function bcTrainLangs(): array
{
    return [
        [
            'en',
            'show me|please show|can you show|tell me|give me|I need|check|display|summarize|please check|look up',
            '|for this year|for this month|today|for the current FY|for April|for last month|for this quarter|for FY 2026-27|for March',
            '|please|in detail|from the books|in brief|as a summary|in rupees|with amounts',
        ],
        [
            'hi-Latn',
            '|mujhe|please|zara|bhai|ek baar|abhi|please mujhe',
            '|is saal ke liye|aaj ke liye|is mahine ke liye|pichle mahine ke liye|is FY ke liye|April ke liye|is quarter ke liye|March ke liye|FY 2026-27 ke liye',
            'batao|dikhao|check karo|batana|samjhao|batyo|dikha do|detail mein batao|rupees mein batao|bata sakte ho',
        ],
        [
            'hi',
            '|कृपया|मुझे|ज़रा|एक बार|अभी|कृपया मुझे|मेरे खाते में',
            '|इस साल के लिए|आज के लिए|इस महीने के लिए|पिछले महीने के लिए|चालू वित्त वर्ष के लिए|अप्रैल के लिए|इस तिमाही के लिए|मार्च के लिए|वर्ष 2026-27 के लिए',
            'बताओ|दिखाओ|समझाओ|बताइए|दिखाइए|समझाइए|बताएं|विस्तार से बताइए|संक्षेप में दिखाएं|दिखा सकते हैं',
        ],
    ];
}

function bcBuildBooks(string $root): array
{
    $path = $root . '/billcraft_training_10mb.db';
    $tmp = $root . '/billcraft_training_10mb.new';
    if (is_file($tmp)) {
        unlink($tmp);
    }

    mt_srand(43);
    $start = new DateTimeImmutable('2026-04-01');

    $db = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('
        PRAGMA page_size=4096;
        PRAGMA foreign_keys=ON;
        CREATE TABLE billcraft_records(domain TEXT,record_id TEXT,record_order INTEGER NOT NULL,
            PRIMARY KEY(domain,record_id)) WITHOUT ROWID;
        CREATE TABLE billcraft_fields(domain TEXT,record_id TEXT,field_path TEXT,value TEXT,value_type TEXT,
            PRIMARY KEY(domain,record_id,field_path),
            FOREIGN KEY(domain,record_id) REFERENCES billcraft_records(domain,record_id)) WITHOUT ROWID;
        CREATE TABLE billcraft_summary(domain TEXT,metric TEXT,metric_value REAL,PRIMARY KEY(domain,metric));
    ');

    $counts = [];
    $totals = [
        'turnover' => 0,
        'output_gst' => 0,
        'input_itc' => 0,
        'received' => 0,
        'receivables' => 0,
        'expenses' => 0,
    ];

    $db->beginTransaction();

    $insRec = $db->prepare('INSERT INTO billcraft_records VALUES (?,?,?)');
    $insField = $db->prepare('INSERT INTO billcraft_fields VALUES (?,?,?,?,?)');

    $add = static function (string $domain, string $rid, array $data) use (&$counts, $insRec, $insField): void {
        $counts[$domain] = ($counts[$domain] ?? 0) + 1;
        $insRec->execute([$domain, $rid, $counts[$domain]]);
        $data['id'] = $rid;
        foreach ($data as $k => $v) {
            $type = (is_int($v) || is_float($v)) ? 'number' : 'string';
            $insField->execute([$domain, $rid, (string)$k, (string)$v, $type]);
        }
    };

    $add('settings', 'state', ['fy' => 'FY 2026-27', 'currency' => 'INR', 'state' => '07']);
    $add('openingBalances', 'state', ['cash' => 0, 'bank' => 0]);

    $customers = [];
    foreach (BC_TRAIN_NAMES as $a) {
        foreach (BC_TRAIN_SURNAMES as $b) {
            $customers[] = $a . ' ' . $b;
        }
    }
    $products = [];
    foreach (BC_TRAIN_COLORS as $c) {
        foreach (BC_TRAIN_GOODS as $g) {
            $products[] = $c . ' ' . $g;
        }
    }

    $statePool = ['07', '27', '09', '07'];
    foreach ($customers as $i => $name) {
        $add('customers', 'C' . $i, [
            'name' => $name,
            'state' => $statePool[$i % 4],
            'email' => 'c' . $i . '@example.invalid',
        ]);
    }
    for ($i = 0; $i < 32; $i++) {
        $add('suppliers', 'S' . $i, ['name' => 'Demo Wholesale ' . $i, 'state' => '07']);
    }

    $stock = [];
    $prices = [];
    $gstRates = [0, 5, 12, 18];
    foreach ($products as $i => $name) {
        $pid = 'P' . $i;
        $buy = mt_rand(2, 125) * 2;
        $rate = $gstRates[mt_rand(0, 3)];
        $prices[$pid] = [$buy, $rate];
        $stock[$pid] = 0;
        $add('products', $pid, [
            'name' => $name,
            'sku' => 'DEMO-' . $i,
            'unit' => 'PCS',
            'opening' => 0,
            'buy' => $buy,
            'sale' => $buy + 6,
            'gst' => $rate,
        ]);
    }

    $purchase = static function (int $i, string $day, int $n) use ($prices, &$stock, $add, &$totals): void {
        $pid = 'P' . $i;
        [$buy, $rate] = $prices[$pid];
        $qty = mt_rand(36, 96);
        $cost = $buy + ($n % 3);
        $taxable = $qty * $cost;
        $tax = $taxable * $rate / 100;
        $stock[$pid] += $qty;
        $bid = 'B' . $n;
        $add('purchases', $bid, [
            'date' => $day,
            'supplierId' => 'S' . ($i % 32),
            'pid' => $pid,
            'qty' => $qty,
            'buy' => $cost,
            'taxable' => $taxable,
            'gst' => $tax,
            'total' => round($taxable + $tax, 2),
        ]);
        $add('moves', 'IN' . $n, [
            'date' => $day,
            'type' => 'Purchase',
            'purchaseId' => $bid,
            'pid' => $pid,
            'qty' => $qty,
            'buy' => $cost,
        ]);
        $totals['input_itc'] += (int)round($tax * 100);
    };

    $startDay = $start->format('Y-m-d');
    $productCount = count($products);
    for ($i = 0; $i < $productCount; $i++) {
        $purchase($i, $startDay, $i);
    }
    $n = $productCount;

    $pages = static fn(): int => (int)$db->query('PRAGMA page_count')->fetchColumn();
    $target = intdiv(10 * BC_TRAIN_MIB, 4096);

    $insSummary = $db->prepare('INSERT INTO billcraft_summary VALUES (?,?,?)');
    foreach (['turnover', 'output_gst', 'input_itc', 'received', 'receivables', 'expenses'] as $key) {
        $insSummary->execute(['FY 2026-27', $key, 0.01]);
    }

    $customerCount = count($customers);
    $expenseCats = ['Freight', 'Rent', 'Maintenance'];
    $j = 0;
    while ($pages() < $target - 20) {
        $j++;
        $dayOffset = min(364, intdiv($j, 12));
        $day = $start->modify('+' . $dayOffset . ' days')->format('Y-m-d');
        $customer = mt_rand(0, $customerCount - 1);
        $inv = sprintf('INV-%05d', $j);
        $items = [];
        $taxable = 0;
        $gst = 0;

        $pickCount = mt_rand(1, 3);
        $indices = range(0, $productCount - 1);
        for ($s = 0; $s < $pickCount; $s++) {
            $rIdx = mt_rand($s, $productCount - 1);
            $tmpIdx = $indices[$s];
            $indices[$s] = $indices[$rIdx];
            $indices[$rIdx] = $tmpIdx;
        }
        $picked = array_slice($indices, 0, $pickCount);

        foreach ($picked as $k => $i) {
            $pid = 'P' . $i;
            $qty = mt_rand(1, 6);
            if ($stock[$pid] < $qty) {
                $purchase($i, $day, $n);
                $n++;
            }
            $stock[$pid] -= $qty;
            [$buy, $rate] = $prices[$pid];
            $sale = $buy + 6;
            $taxable += $qty * $sale * 100;
            $gst += $qty * $sale * $rate;
            foreach (['pid' => $pid, 'name' => $products[$i], 'qty' => $qty, 'rate' => $sale, 'gst' => $rate] as $fieldKey => $val) {
                $items["items[{$k}].{$fieldKey}"] = $val;
            }
            $add('moves', "OUT{$j}-{$k}", [
                'date' => $day,
                'type' => 'Sale',
                'inv' => $inv,
                'pid' => $pid,
                'qty' => -$qty,
                'rate' => $sale,
            ]);
        }

        $total = $taxable + $gst;
        $local = ($customer % 4 === 0 || $customer % 4 === 3);
        $cgst = $local ? intdiv($gst, 2) : 0;
        $due = $start->modify('+' . ($dayOffset + 15) . ' days')->format('Y-m-d');
        $invData = [
            'no' => $inv,
            'date' => $day,
            'due' => $due,
            'customerId' => 'C' . $customer,
            'customer' => $customers[$customer],
            'invType' => 'Tax Invoice',
            'taxable' => $taxable / 100,
            'gst' => $gst / 100,
            'cgst' => $cgst / 100,
            'sgst' => $local ? ($gst - $cgst) / 100 : 0,
            'igst' => $local ? 0 : $gst / 100,
            'total' => $total / 100,
        ] + $items;
        $add('invoices', $inv, $invData);

        $paidChoices = [0, intdiv($total, 2), $total, $total];
        $paid = $paidChoices[mt_rand(0, 3)];
        if ($paid > 0) {
            $add('payments', 'R' . $j, ['inv' => $inv, 'date' => $day, 'amount' => $paid / 100, 'method' => 'UPI']);
            $add('bankEntries', 'T' . $j, ['paymentId' => 'R' . $j, 'date' => $day, 'amount' => $paid / 100, 'type' => 'Credit']);
        }
        $totals['turnover'] += $taxable;
        $totals['output_gst'] += $gst;
        $totals['received'] += $paid;
        $totals['receivables'] += ($total - $paid);

        if ($j % 7 === 0) {
            $cost = mt_rand(30, 799);
            $add('expenses', 'E' . $j, ['date' => $day, 'amount' => $cost, 'category' => $expenseCats[mt_rand(0, 2)]]);
            $totals['expenses'] += $cost * 100;
        }
    }

    $updSummary = $db->prepare('UPDATE billcraft_summary SET metric_value=? WHERE metric=?');
    foreach ($totals as $k => $v) {
        $updSummary->execute([$v / 100, $k]);
    }

    $tailCats = ['Packing', 'Delivery', 'Printing', 'Repairs'];
    while ($pages() < $target) {
        $j++;
        $cost = mt_rand(10, 300);
        $day = $start->modify('+' . mt_rand(0, 364) . ' days')->format('Y-m-d');
        $add('expenses', 'X' . $j, ['date' => $day, 'amount' => $cost, 'category' => $tailCats[mt_rand(0, 3)]]);
        $totals['expenses'] += $cost * 100;
    }

    $db->prepare("UPDATE billcraft_summary SET metric_value=? WHERE metric='expenses'")->execute([$totals['expenses'] / 100]);
    $db->commit();

    if ($totals['turnover'] + $totals['output_gst'] !== $totals['received'] + $totals['receivables']) {
        throw new RuntimeException('Invoice totals failed reconciliation check.');
    }
    $integrity = (string)$db->query('PRAGMA integrity_check')->fetchColumn();
    $fkErrors = $db->query('PRAGMA foreign_key_check')->fetchAll();
    if ($integrity !== 'ok' || $fkErrors !== []) {
        throw new RuntimeException('SQLite integrity or foreign key check failed.');
    }
    $actualPages = $pages();
    if ($actualPages !== $target || min($stock) < 0) {
        throw new RuntimeException("Unexpected database page count ({$actualPages} vs {$target}) or negative stock.");
    }

    unset($insRec, $insField, $insSummary, $updSummary, $add, $purchase, $pages, $db);
    if (is_file($path)) {
        unlink($path);
    }
    if (!rename($tmp, $path)) {
        throw new RuntimeException("Could not move {$tmp} to {$path}");
    }

    return $counts;
}

function bcFindTailCombo(array $lengths, int $targetSum, int $maxItems = 5): ?array
{
    $n = count($lengths);
    $dfs = null;
    $dfs = static function (int $start, int $remaining, int $need, array $chosen) use (&$dfs, $lengths, $n): ?array {
        if ($need === 0) {
            return $remaining === 0 ? $chosen : null;
        }
        for ($i = $start; $i <= $n - $need; $i++) {
            $len = $lengths[$i];
            if ($len > $remaining) {
                continue;
            }
            $res = $dfs($i + 1, $remaining - $len, $need - 1, array_merge($chosen, [$len]));
            if ($res !== null) {
                return $res;
            }
        }
        return null;
    };

    for ($count = 1; $count <= $maxItems; $count++) {
        $match = $dfs(0, $targetSum, $count, []);
        if ($match !== null) {
            return $match;
        }
    }
    return null;
}

function bcBuildText(string $root): int
{
    mt_srand(77);
    $pick = static function (string $s): string {
        $parts = explode('|', $s);
        return $parts[mt_rand(0, count($parts) - 1)];
    };

    $db = new PDO('sqlite:' . $root . '/billcraft_training_10mb.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $refs = $db->query("SELECT record_id FROM billcraft_records WHERE domain='invoices' ORDER BY record_id")->fetchAll(PDO::FETCH_COLUMN);
    $db = null;

    $topics = bcTrainTopics();
    $langs = bcTrainLangs();
    $topicKeys = array_keys($topics);
    $pairs = [];
    for ($i = 0; $i < 3; $i++) {
        foreach ($topicKeys as $k) {
            $pairs[] = [$i, $k];
        }
    }

    $rows = [];
    $size = 0;
    $targetBytes = 5 * BC_TRAIN_MIB;
    $nameCount = count(BC_TRAIN_NAMES);
    $surnameCount = count(BC_TRAIN_SURNAMES);
    $colorCount = count(BC_TRAIN_COLORS);
    $goodsCount = count(BC_TRAIN_GOODS);
    $refCount = count($refs);
    $gstChoices = [0, 5, 12, 18];
    $openings = ['|please|kindly', '|please|zara|ek baar', '|कृपया|ज़रा|एक बार'];

    while ($targetBytes - $size > 400) {
        // Fisher-Yates shuffle
        for ($s = count($pairs) - 1; $s > 0; $s--) {
            $r = mt_rand(0, $s);
            $tmpPair = $pairs[$s];
            $pairs[$s] = $pairs[$r];
            $pairs[$r] = $tmpPair;
        }

        foreach ($pairs as [$i, $key]) {
            if ($targetBytes - $size <= 400) {
                break;
            }
            [$lang, $prefix, $period, $suffix] = $langs[$i];
            $phrases = explode('|', $topics[$key][$i]);
            $phrase = $phrases[mt_rand(0, count($phrases) - 1)];
            $split = ($phrase === $phrases[count($phrases) - 1]) ? 'test' : 'train';

            $repl = [
                '{ref}' => (string)$refs[mt_rand(0, $refCount - 1)],
                '{name}' => BC_TRAIN_NAMES[mt_rand(0, $nameCount - 1)] . ' ' . BC_TRAIN_SURNAMES[mt_rand(0, $surnameCount - 1)],
                '{vendor}' => 'Demo Wholesale ' . mt_rand(0, 31),
                '{item}' => BC_TRAIN_COLORS[mt_rand(0, $colorCount - 1)] . ' ' . BC_TRAIN_GOODS[mt_rand(0, $goodsCount - 1)],
                '{qty}' => (string)mt_rand(1, 12),
                '{tax}' => (string)$gstChoices[mt_rand(0, 3)],
                '{sale}' => (string)mt_rand(10, 300),
            ];
            $topic = strtr($phrase, $repl);

            if (str_ends_with($key, 'Draft')) {
                if ($key === 'customerDraft') {
                    $topic .= ', email demo' . mt_rand(0, 999) . '@example.invalid';
                }
                $text = $topic;
            } elseif (str_contains($phrase, '{')) {
                $opening = $pick($openings[$i]);
                $text = implode(' ', array_filter([$opening, $topic], static fn(string $v): bool => $v !== ''));
            } elseif ($i === 1 && (str_contains($topic, 'kitna') || str_ends_with($topic, 'hai'))) {
                $text = implode(' ', array_filter([$pick('|please|batao|zara'), $topic], static fn(string $v): bool => $v !== ''));
            } else {
                $parts = [$topic, $pick($period)];
                if ($i > 0) {
                    $parts = array_reverse($parts);
                }
                $startWord = $pick($prefix);
                $endWord = $pick($suffix);
                if ($i === 0 && str_contains($startWord, 'please') && $endWord === 'please') {
                    $endWord = '';
                }
                if ($i === 2 && str_contains($startWord, 'कृपया')) {
                    $endWord = $pick('बताइए|दिखाइए|समझाइए|विस्तार से बताइए|संक्षेप में दिखाएं');
                }
                $text = implode(' ', array_filter([$startWord, $parts[0], $parts[1], $endWord], static fn(string $v): bool => $v !== ''));
            }

            $fold = mb_strtolower($text, 'UTF-8');
            if (isset($rows[$fold]) || strlen($text) > 190) {
                continue;
            }
            $line = json_encode(['lang' => $lang, 'intent' => $key, 'text' => $text, 'split' => $split], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            $rows[$fold] = $line;
            $size += strlen($line);
        }
    }

    $endings = [];
    foreach (array_slice($refs, 0, 3) as $ref) {
        foreach (['', 'Please ', 'Could you ', 'Can you ', 'Kindly ', 'Please help me check and ', 'For the current financial year please '] as $startStr) {
            foreach (['show', 'find', 'list', 'display', 'check', 'review', 'help me verify'] as $act) {
                foreach (['items', 'payments', 'taxes', 'line items', 'total', 'balance due', 'GST', 'tax breakdown', 'customer name', 'date', 'payment status'] as $field) {
                    $text = "{$startStr}{$act} {$field} on invoice {$ref}";
                    $fold = mb_strtolower($text, 'UTF-8');
                    if (isset($rows[$fold])) {
                        continue;
                    }
                    $line = json_encode(['lang' => 'en', 'intent' => 'invoice', 'text' => $text, 'split' => 'test'], JSON_THROW_ON_ERROR) . "\n";
                    $endings[strlen($line)] = $line;
                }
            }
        }
    }

    $lengths = array_keys($endings);
    sort($lengths);
    $needed = $targetBytes - $size;
    $tailLengths = bcFindTailCombo($lengths, $needed, 5);
    if ($tailLengths === null) {
        throw new RuntimeException("Could not find exact ending lines summing to {$needed} bytes.");
    }

    $path = $root . '/chat_5mb.jsonl';
    $tmp = $root . '/chat_5mb.jsonl.new';
    $fh = fopen($tmp, 'wb');
    if ($fh === false) {
        throw new RuntimeException("Could not open {$tmp} for writing.");
    }
    foreach ($rows as $line) {
        fwrite($fh, $line);
    }
    foreach ($tailLengths as $len) {
        fwrite($fh, $endings[$len]);
    }
    fclose($fh);

    clearstatcache(true, $tmp);
    if (filesize($tmp) !== $targetBytes) {
        unlink($tmp);
        throw new RuntimeException('Generated chat corpus is not exact 5 MiB.');
    }
    if (is_file($path)) {
        unlink($path);
    }
    if (!rename($tmp, $path)) {
        throw new RuntimeException("Could not move {$tmp} to {$path}");
    }

    return count($rows) + count($tailLengths);
}

if(realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__)return;
$root = bcTrainRoot();
$counts = bcBuildBooks($root);
echo json_encode($counts, JSON_UNESCAPED_SLASHES) . PHP_EOL;
$examples = bcBuildText($root);
echo "{$examples} examples\n";
