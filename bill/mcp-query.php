<?php
declare(strict_types=1);
if (!defined('BILLCRAFT_INTERNAL') && PHP_SAPI!=='cli') { http_response_code(403); exit; }

// Parse business questions into a bounded plan. No SQL fragments from the client.
function bcReportQuestion(string $question): ?array
{
    $q=mb_strtolower(rtrim(trim($question),"?"),'UTF-8');
    if (preg_match('/^top\s+(\d{1,2})\s+(customers?|suppliers?)(?:\s+(?:by|ke hisab se)\s+(sales|purchases))?$/D',$q,$m)) {
        $sales=str_starts_with($m[2],'customer');
        if (isset($m[3]) && $m[3]!==($sales?'sales':'purchases')) return null;
        return ['collection'=>$sales?'invoices':'purchases','metric'=>'sum','field'=>'total',
            'group'=>$sales?'customer':'supplier','limit'=>(int)$m[1]];
    }
    if (preg_match('/^(?:count|kitne|कितने)\s+(customers|products|suppliers|invoices|purchases|expenses|payments)(?:\s+(?:hai|hain|हैं))?$/uD',$q,$m)) {
        return ['collection'=>$m[1],'metric'=>'count'];
    }
    if (preg_match('/^(monthly|month wise|महीनेवार)\s+(sales|purchases|expenses|payments)$/uD',$q,$m)) {
        return ['collection'=>$m[2]==='sales'?'invoices':$m[2],'metric'=>'sum',
            'field'=>in_array($m[2],['sales','purchases'],true)?'total':'amount','group'=>'month'];
    }
    return null;
}

function bcReportRead(PDO $pdo,string $fy,array $plan): array
{
    $schema=[
        'invoices'=>[['total','taxable','gst'],['customer','date','invType']],
        'purchases'=>[['total'],['supplier','date']],
        'payments'=>[['amount'],['date','method']],
        'expenses'=>[['amount'],['date','category','party']],
        'customers'=>[[],['name','state']], 'suppliers'=>[[],['name','state']],
        'products'=>[['sale','buy'],['name','unit']]
    ];
    if (array_diff(array_keys($plan),['collection','metric','field','group','limit','where','from','to','above','below','order','months','first'])) throw new InvalidArgumentException('Unsupported report argument.');
    $collection=$plan['collection']??'';
    $metric=$plan['metric']??'count';
    $group=$plan['group']??'';
    $limit=$plan['limit']??20;
    $filters=$plan['where']??[];
    if (!is_string($collection)||!isset($schema[$collection])||!is_string($group)||
        !in_array($metric,['count','sum','avg','min','max'],true)||!is_int($limit)||$limit<1||$limit>50||
        !is_array($filters)||count($filters)>4) throw new InvalidArgumentException('Invalid report plan.');
    [$measures,$dimensions]=$schema[$collection];
    $table=BILLCRAFT_TABLES[$collection];
    $columns=bcTableColumns($pdo,$table);
    $col=static function($key,array $allowed) use ($columns):string {
        if (!in_array($key,$allowed,true)) throw new InvalidArgumentException('Unsupported report field.');
        $column=fieldColumnName($key);
        if (!isset($columns[$column])) throw new InvalidArgumentException('Field unavailable in this book.');
        return quoteColumn($column);
    };
    $value='COUNT(*)';
    if ($metric!=='count') {
        $field=$col($plan['field']??'',$measures);
        $value=strtoupper($metric)."(CAST(NULLIF($field,'') AS DECIMAL(30,4)))";
    } elseif (isset($plan['field'])) throw new InvalidArgumentException('Count does not take a field.');
    $params=[$fy];
    $where=['financial_year = ?'];
    foreach ($filters as $key=>$filter) {
        if (!is_string($filter)||strlen($filter)>200) throw new InvalidArgumentException('Invalid filter.');
        $where[]=$col($key,$dimensions).' = ?';
        $params[]=$filter;
    }
    $description=[];
    if (array_key_exists('months',$plan)) {
        $months=$plan['months'];
        if ($group!=='month'||!is_array($months)||!array_is_list($months)||count($months)!==2
            ||$months[0]===$months[1]||$limit<2||array_intersect(['order','from','to'],array_keys($plan))) {
            throw new InvalidArgumentException('Choose two different months.');
        }
        $year=(int)substr($fy,3,4);
        $dateColumn=$col('date',$dimensions);
        $ranges=[];
        foreach ($months as $month) {
            if (!is_string($month)||!preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D',$month)
                ||$month<"$year-04"||$month>(($year+1).'-03')) throw new InvalidArgumentException('Choose two months within the active FY.');
            $ranges[]="($dateColumn >= ? AND $dateColumn < ?)";
            array_push($params,$month.'-01',(new DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m-d'));
        }
        $where[]='('.implode(' OR ',$ranges).')';
    }
    if (array_key_exists('from',$plan) || array_key_exists('to',$plan)) {
        foreach (['from','to'] as $key) {
            $d=$plan[$key]??null;
            if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$d,$parts)
                || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])) {
                throw new InvalidArgumentException('Use two valid dates in YYYY-MM-DD format.');
            }
        }
        $year=(int)substr($fy,3,4);
        if ($plan['from']>$plan['to'] || $plan['from']<"$year-04-01" || $plan['to']>(($year+1).'-03-31')) {
            throw new InvalidArgumentException('Choose a date range inside the active financial year.');
        }
        $where[]=$col('date',$dimensions).' BETWEEN ? AND ?';
        array_push($params,$plan['from'],$plan['to']);
        $description[]=$plan['from'].' – '.$plan['to'];
    }
    foreach (['above'=>'>','below'=>'<'] as $key=>$operator) {
        if (!array_key_exists($key,$plan)) continue;
        $threshold=$plan[$key];
        if ((!is_string($threshold) && !is_int($threshold)) || !preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,2})?$/D',(string)$threshold)) {
            throw new InvalidArgumentException('Invalid amount filter.');
        }
        $amount=$col($plan['field']??($measures[0]??''),$measures);
        $where[]="CAST(NULLIF($amount,'') AS DECIMAL(30,4)) $operator ?";
        $params[]=$threshold;
        $description[]='per record '.$operator.' '.$threshold;
    }
    $order=$plan['order']??null;
    if ($order!==null && (!in_array($order,['asc','desc'],true) || $group==='')) throw new InvalidArgumentException('Invalid sort order.');
    $label=$group==='month'?'LEFT('.$col('date',$dimensions).',7)':($group!==''?$col($group,$dimensions):'NULL');
    $sql="SELECT /*+ MAX_EXECUTION_TIME(3000) */ $label AS bucket, $value AS measure FROM ".quoteColumn($table).' WHERE '.implode(' AND ',$where);
    if ($group!=='') $sql.=' GROUP BY bucket ORDER BY '.($group==='month' && $order===null?'bucket ASC':($order==='asc'?'measure ASC,bucket ASC':'measure DESC,bucket ASC'));
    $sql.=' LIMIT '.$limit;
    if (array_key_exists('first',$plan)) {
        $first=$plan['first'];
        if (!is_int($first) || $first<1 || $first>10000 || $metric!=='sum' || $group!=='' || isset($plan['limit'])) {
            throw new InvalidArgumentException('Choose 1–10000 records for a single sum.');
        }
        $date=$col('date',$dimensions);
        // Apply filters and stable chronological LIMIT before aggregation. Return only
        // eight disjoint subtotals and the independent SQL rollup for verification.
        $subset="SELECT record_id,$field AS amount FROM ".quoteColumn($table).' WHERE '.implode(' AND ',$where)
            ." ORDER BY $date ASC,record_id ASC LIMIT $first";
        $sql="SELECT /*+ MAX_EXECUTION_TIME(3000) */ MOD(CRC32(record_id),8) AS part,
            COUNT(*) AS records,SUM(CAST(NULLIF(amount,'') AS DECIMAL(30,4))) AS measure
            FROM ($subset) selected_rows GROUP BY part WITH ROLLUP";
    }
    if ($pdo->inTransaction()) throw new RuntimeException('Report requires its own read transaction.');
    if (stripos((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false) $sql='SET STATEMENT max_statement_time=3 FOR '.$sql;
    $pdo->exec('START TRANSACTION READ ONLY');
    try {
        $stmt=$pdo->prepare($sql);
        $stmt->execute($params);
        $rows=[];
        $parts=[];
        $matched=0;
        while($row=$stmt->fetch(PDO::FETCH_ASSOC)) {
            if (isset($first)) {
                if ($row['part']!==null) {
                    $parts[]=(string)($row['measure']??'0');
                    continue;
                }
                $matched=(int)$row['records'];
            }
            $rows[]=[mb_substr((string)($row['bucket']??$collection),0,160),$row['measure']??'—'];
        }
    } finally { $pdo->exec('ROLLBACK'); }
    if (isset($months)) {
        $found=array_column($rows,1,0);
        $rows=array_map(static fn($month)=>[$month,$found[$month]??'No records'],$months);
    }
    foreach ($filters as $fieldName=>$filter) $description[]=$fieldName.' = '.$filter;
    if ($order) $description[]=($order==='asc'?'bottom ':'top ').$limit;
    if (isset($first)) $description[]="पहले $first में मिले $matched रिकॉर्ड · पुरानी तारीख से, फिर ID";
    if (!$rows) $description[]='No matching records';
    return (isset($first)?['parts'=>$parts,'matched'=>$matched]:[])+['answer'=>$fy.' · '.$collection.' · '.$metric.' '.($plan['field']??'').($group!==''?' by '.$group:'').($description?' · '.implode(' · ',$description):'').' (recorded rows, before adjustments)','rows'=>$rows];
}

// Match exact operations before action authorization. A direct request cannot
// change its operation by supplying an action inside a nested argument.
function bcMcpDataGate(array $request): bool
{
    $action=$request['action']??null;
    if(in_array($action,['load_counts','search_suggestions','load_page','dashboard_metrics','get_pnl','get_stock_valuation','get_gst_summary','get_tds_summary'],true))return true;
    $reads=['db.record','db.search','db.paginate','calc.split_summary'];
    if($action==='mcp_batch'){
        $tasks=$request['tasks']??null;
        if(!is_array($tasks)||!array_is_list($tasks)||!$tasks||count($tasks)>8)return false;
        foreach($tasks as $task){
            if(!is_array($task)||!in_array($task['tool']??null,$reads,true)||!is_array($task['args']??null))return false;
        }
        return true;
    }
    if ($action==='load_record') return in_array($request['collection']??null,['customers','products','suppliers'],true);
    if ($action==='mcp_call') {
        if(in_array($request['tool']??null,$reads,true))return is_array($request['args']??null);
        if (($request['tool']??null)==='db.report') return true;
        if (($request['tool']??null)==='chat.ask') {
            $args=is_array($request['args']??null)?$request['args']:[];
            $q=$args['question']??null;
            $context=$args['context']??null;
            $isContextualPayment=is_string($q)
                && preg_match('/\A(?:pay|pay it|pay this|pay now|pay karo|pay kar do|pay the bill|pay this invoice|payment karo|भुगतान|भुगतान करो|भुगतान कर दें|इसका भुगतान करो|पेमेंट करो|पेमेंट कर दो)\z/iu',trim($q))===1
                && is_array($context)
                && (!empty($context['invoiceId']) || !empty($context['invoiceNo'])
                    || in_array($context['verifiedTopic']??null,['gst','tds','due','expenses','stock','payroll','assets','products','suppliers','purchases','loans'],true));
            return is_string($q) && mb_strlen($q)<=2000 && (bcReportQuestion($q)!==null ||
                $isContextualPayment ||
                preg_match('/^(?:please )?(?:add|craete|create|new|make)\s+(?:(?:a|new|ek)\s+)?(?:customer|product|bill|invoice)(?=[\s,:]|$)/i',trim($q))===1);
        }
    }
    if (in_array($action,['ai_action_preview','ai_action_commit'],true)) {
        return is_string($request['token']??null) && preg_match('/^[a-f0-9]{48}$/D',$request['token'])===1;
    }
    return false;
}
