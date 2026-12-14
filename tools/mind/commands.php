<?php
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../training_data.php';
$topics=bcTrainTopics();
ensure(count($topics)===12,'Original template dictionary changed');
$phrases=[];
foreach($topics as $intent=>$r){
    foreach(['en','hi-Latn','hi'] as $i=>$lang){
        $words=explode('|',mb_strtolower($r[$i]));
        usort($words,fn($a,$b)=>strlen($b)<=>strlen($a));
        $phrases[$intent][$lang]=$words;
    }
}
$lookup=[];
foreach(['customers'=>'customer','products'=>'product','suppliers'=>'supplier']as $domain=>$label)
    foreach($books[$domain] as $entity)$lookup[$entity['name']]=$label;
$nameRegex='~(?<![\pL\d])(?:'.implode('|',array_map(fn($v)=>preg_quote($v,'~'),array_keys($lookup))).')(?![\pL\d])~u';
$periods=['previous_month'=>'last month|pichle mahine|पिछले महीने','current_month'=>'this month|is mahine|इस महीने','quarter'=>'this quarter|is quarter|इस तिमाही','today'=>'today|aaj ke|आज के','april'=>'april|अप्रैल','march'=>'march|मार्च','FY 2026-27'=>'2026-27','current_fy'=>'this year|current fy|current financial year|is saal|is fy|इस साल|चालू वित्त वर्ष'];
$groups=$catalog=$seen=$orig=$langs=$intents=$distribution=$near=[];
$rowsFile=ROOT.CHAT;
function labelCommand(array $r):array{
    global $periods,$lookup,$nameRegex,$phrases,$books;
    $text=$r['text'];$intent=$r['intent'];$lang=$r['lang'];$low=mb_strtolower($text);$e=[];$p=[];
    $report=in_array($intent,['sales','gst','pnl','expenses','stock','receivables','payables'],true);
    $draft=str_ends_with($intent,'Draft');
    if($report||$intent==='invoice')foreach($periods as $period=>$regex)if(preg_match('~'.$regex.'~u',$low)){$p['period']=$period;break;}
    if($report){
        $template=null;
        foreach($phrases[$intent][$lang] as $word)if(str_contains($low,$word)){$template=$word;break;}
        ensure($template!==null,"Unmatched topic $text");
    }else{
        $template=preg_replace_callback($nameRegex,function($m)use(&$e,$lookup){
            $kind=$lookup[$m[0]];$e[$kind]=$m[0];return '{'.$kind.'}';
        },$text);
        $template=preg_replace_callback('~INV-\d+~',function($m)use(&$e,$books){
            ensure(isset($books['invoices'][$m[0]]),'Dangling invoice');$e['invoice']=$m[0];return '{invoice}';
        },$template);
        $template=preg_replace_callback('~demo\d+@example\.invalid~',function($m)use(&$p){$p['email']=$m[0];return '{email}';},$template);
        $template=preg_replace_callback('~\d+~',function($m)use(&$p,$low,$intent){
            $field=$intent==='billDraft'?'qty':(str_contains($low,'gst ')?'gst':'sale');
            $p[$field]=(int)$m[0];return '{'.$field.'}';
        },$template);
        $template=preg_replace('~^(?:please|kindly|zara|ek baar|कृपया|ज़रा|एक बार) ~u','',mb_strtolower($template));
        if(str_contains($template,' on invoice '))$template='field on invoice {invoice}';
        ensure($e!==[],"Missing entity $text");
        if($intent==='billDraft')ensure(isset($p['qty'],$e['customer'],$e['product']),"Bill labels $text");
    }
    $sub=match($intent){
        'sales'=>'turnover',
        'gst'=>preg_match('/input|itc|इनपुट/u',$template)?'input_credit':(preg_match('/paid|jama|भरा/u',$template)?'payments':(str_contains($template,'output')?'output':(preg_match('/liability|baki/',$template)?'due':'summary'))),
        'pnl'=>preg_match('/gross|सकल/u',$template)?'gross_profit':(preg_match('/loss$|nuksan|नुकसान/u',$template)&&!str_contains($template,'and')?'loss':(str_contains($template,'margin')?'margin':(preg_match('/net profit|शुद्ध/u',$template)?'net_profit':'statement'))),
        'stock'=>preg_match('/low|कम /u',$template)?'low_stock':(preg_match('/value|valuation|कीमत/u',$template)?'valuation':'availability'),
        'receivables','payables'=>'outstanding','expenses'=>'expense_total',
        'search'=>array_key_first($e).(preg_match('/phone|फोन/u',$low)?'_phone':(preg_match('/rate|price|कीमत|भाव/u',$low)?'_price':'_lookup')),
        'invoice'=>preg_match('/balance|baki|बकाया/u',$low)?'balance':(preg_match('/payment|भुगतान/u',$low)?'payments':(preg_match('/items|सामान/u',$low)?'items':(str_contains($low,'gst')?'tax':(str_contains($low,'total')?'total':'details')))),
        default=>'prepare_draft'
    };
    $cap=$draft?'chat.ask':($intent==='search'?'db.search':($intent==='invoice'?'chat.ask':'reason.ask'));
    $missing=match($intent){
        'billDraft'=>['confirm_customer','verify_rate','supply_state','review_before_posting'],
        'productDraft'=>isset($p['sale'])?['verify_gst']:['sale_price'],
        'customerDraft'=>['confirm_identity'],default=>[]
    };
    $deps=$report?['active_book','resolve_period','verified_report']:($draft?['resolve_identity','backend_validation','explicit_approval']:['active_book','unique_match']);
    return ['template'=>$template,'sub_intent'=>$sub,'entities'=>(object)$e,'parameters'=>(object)$p,'complexity'=>$draft?'multi_step':($report?'aggregate':'lookup'),
        'capabilities'=>[$cap],'expected_output_schema'=>$draft?'draft_or_clarification':($cap==='db.search'?'search_results':'answer_or_clarification'),
        'permissions'=>$draft?['authenticated','write_for_commit']:['authenticated','read'],
        'dependencies'=>$deps,'missing_information'=>$missing,
        'ambiguity_policy'=>$draft?'stage_only':($report?'clarify_unsupported_period':'clarify_nonunique_reference'),
        'typo'=>preg_match('/invioce|craete|costome|trurover|batyo/',$low)===1];
}
function family(string $s):string{
    $s=strtr($s,['invioce'=>'invoice','craete'=>'create','costome'=>'customer','trurover'=>'turnover','turn over'=>'turnover','lookup'=>'find','search '=>'find ','display '=>'show ','new '=>'add ','create '=>'add ','item '=>'product ','price '=>'sale ','kul '=>'','total '=>'','कुल '=>'']);
    return trim(preg_replace('~[^\pL\pM\d]+~u',' ',$s));
}
function commandsSource(){
    $f=fopen(ROOT.CHAT,'rb');$i=0;
    while(($line=fgets($f))!==false)yield ++$i=>json_decode($line,true,16,JSON_THROW_ON_ERROR);
    fclose($f);
}
foreach(commandsSource() as $i=>$r){
    $l=labelCommand($r);$key=$r['intent'].'|'.family($l['template']);
    $fold=mb_strtolower(trim($r['text']));ensure(!isset($seen[$fold]),"Duplicate $i");$seen[$fold]=1;
    $groups[$key]=($groups[$key]??0)+1;$orig[$key][$r['split']]=true;
    $langs[$r['lang']]=($langs[$r['lang']]??0)+1;$intents[$r['intent']]=($intents[$r['intent']]??0)+1;
}
ensure(count($seen)===44753,'Original line count');unset($seen);
function grams(string $s):array{
    $chars=mb_str_split(' '.$s.' ');$set=[];
    for($i=2;$i<count($chars);$i++)$set[$chars[$i-2].$chars[$i-1].$chars[$i]]=true;
    return $set;
}
$parents=[];
foreach($groups as $key=>$n)$parents[$key]=$key;
function rootFamily($key){global $parents;while($key!==$parents[$key])$key=$parents[$key];return $key;}
foreach($groups as $key=>$n){
    [$intent,$phrase]=explode('|',$key,2);
    $a=grams($phrase);
    foreach($catalog[$intent]??[] as $other=>$b){
        $j=count(array_intersect_key($a,$b))/max(1,count($a+$b));
        if($j>=.72){$parents[rootFamily($key)]=rootFamily($other);$near[]=[$key,$other,$j];}
    }
    $catalog[$intent][$key]=$a;
}
$byIntent=[];
foreach($groups as $k=>$n){$parent=rootFamily($k);$in=explode('|',$k)[0];$byIntent[$in][$parent]=($byIntent[$in][$parent]??0)+$n;}
$splitMap=[];
foreach($byIntent as $in=>$freq){
    arsort($freq);$sum=array_sum($freq);$used=['train'=>0,'validation'=>0,'test'=>0];
    $order=['train','validation','test'];
    foreach($freq as $key=>$n){
        $score=['train'=>.70*$sum-$used['train'],'validation'=>.15*$sum-$used['validation'],'test'=>.15*$sum-$used['test']];
        arsort($score);$s=array_shift($order)??array_key_first($score);
        $splitMap[$key]=$s;$used[$s]+=$n;
    }
    ensure(min($used)>0,"Missing split $in");$distribution[$in]=$used;
}
$groupStmt=$db->prepare('INSERT INTO command_groups VALUES(?,?,?,?,?,?,?,?,?)');
$index=0;$typos=0;
foreach(commandsSource() as $i=>$r){
    $l=labelCommand($r);$key=rootFamily($r['intent'].'|'.family($l['template']));
    $s=$splitMap[$key];$g=substr(hash('sha256',$key),0,16);
    $id='orig-'.$i;$p=(array)$l['parameters'];$e=(array)$l['entities'];
    $row=['id'=>$id,'origin'=>'original_synthetic','source_line'=>$i,'legacy_split'=>$r['split'],'split'=>$s,'lang'=>$r['lang'],'text'=>$r['text'],'intent'=>$r['intent'],'group'=>$g]+$l;
    $typos+=(int)$l['typo'];
    put('command_knowledge',$id,$row['origin'],$s,$row);emit('commands_'.$s,$row);
    $groupStmt->execute([$id,$g,$e['customer']??null,$e['product']??null,$p['qty']??$p['sale']??$p['gst']??null,$e['invoice']??null,$p['period']??null,$r['lang'],$r['intent']]);
}
$axisCounts=[];
foreach(['customer','product','numeric_group','invoice','period'] as $axis){
    $values=$db->query("SELECT DISTINCT $axis FROM command_groups WHERE $axis IS NOT NULL ORDER BY $axis")->fetchAll(PDO::FETCH_COLUMN);
    usort($values,fn($a,$b)=>strcmp(hash('sha256',$axis.$a),hash('sha256',$axis.$b)));
    foreach($values as $i=>$v){
        $s=match($i%10){0,1=>'test',2=>'validation',default=>'train'};
        $axisCounts[$axis][$s]=($axisCounts[$axis][$s]??0)+1;
        example('holdouts',$axis.':'.$v,'derived_group',$s,['axis'=>$axis,'value'=>$v]);
    }
}
foreach(array_keys($dayFlow) as $day){
    $s=$day<'2026-12-01'?'train':($day<'2027-02-01'?'validation':'test');
    example('holdouts','date:'.$day,'original_synthetic',$s,['axis'=>'date','value'=>$day]);
}
$qa=['sourceCommands'=>$i??null,'uniqueTexts'=>array_sum($intents),'language'=>$langs,'intent'=>$intents,'primaryDistribution'=>$distribution,'normalizedFamilies'=>count($groups),'mergedGroups'=>count($splitMap),'nearPairs'=>$near,'typoMatches'=>$typos,'legacyCrossSplitFamilies'=>count(array_filter($orig,fn($v)=>count($v)>1)),'axisGroups'=>$axisCounts];
$qa['sourceCommands']=array_sum($intents);
echo count($splitMap)." template groups, $typos typo matches\n";
