<?php
if(PHP_SAPI!=='cli')exit;
function matches(string $pattern,string $s,int $n=1):array{
    preg_match_all($pattern,$s,$m);
    return array_values(array_unique($m[$n]));
}
function identifierList($s){
    return matches('~\b([A-Za-z_]\w{1,70})\s*\(~',$s);
}
function spans(string $text):array{
    $tokens=PhpToken::tokenize($text);
    $scopes=[];$end=[];$map=[];
    foreach($tokens as $i=>$token){
        if(in_array($token->id,[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES],true)||$token->text==='{')$scopes[]=$i;
        elseif($token->text==='}'&&$scopes)$end[array_pop($scopes)]=$i;
    }
    $type='';$until=-1;
    foreach($tokens as $i=>$t){
        if($i>$until)$type='';
        if($t->id===T_CLASS||$t->id===T_FUNCTION){
            $j=$i+1;while(isset($tokens[$j])&&($tokens[$j]->isIgnorable()||$tokens[$j]->text==='&'))$j++;
            if(($tokens[$j]->id??0)!==T_STRING)continue;
            $name=$tokens[$j]->text;
            while(isset($tokens[$j])&&!in_array($tokens[$j]->text,['{',';'],true))$j++;
            if(!isset($end[$j]))continue;
            $finish=$tokens[$end[$j]];
            if($t->id===T_CLASS){$type=$name.'::';$until=$end[$j];continue;}
            $code=substr($text,$t->pos,$finish->pos+1-$t->pos);
            $map[$type.$name]=[$code,$t->line,$finish->line,substr($code,0,$tokens[$j]->pos-$t->pos)];
        }
        if($t->text==='{'&&isset($end[$i])){
            $head=substr($text,max(0,$t->pos-130),min(130,$t->pos));
            if(preg_match('~\bif\s*\(\s*\$action\s*===\s*[\x27"]([a-z_0-9]+)[\x27"]\s*\)\s*$~',$head,$m)){
                $finish=$tokens[$end[$i]];
                $map['@'.$m[1].':'.$t->line]=[substr($text,$t->pos,$finish->pos+1-$t->pos),$t->line,$finish->line,''];
            }
        }
    }
    return $map;
}
// Literal top-level response keys by HTTP status. Nested objects and dynamic
// spreads stay unresolved so they cannot be mistaken for required fields.
function routeEvidence(string $body):array{
    $tokens=array_values(array_filter(PhpToken::tokenize('<?php '.$body),fn($t)=>!$t->isIgnorable()));
    $responses=[];$request=[];
    foreach($tokens as $i=>$tok){
        if($tok->text==='$request'){
            $path=[];$j=$i+1;
            while(($tokens[$j]->text??null)==='['&&($tokens[$j+1]->id??null)===T_CONSTANT_ENCAPSED_STRING){
                $path[]=trim($tokens[$j+1]->text,"'\"");$j+=3;
            }
            if($path){
                $cast=strtolower($tokens[$i-1]->text??'');
                $request[implode('.',$path)][]=in_array($cast,['(int)','(string)','(bool)','(float)','(array)'])?trim($cast,'()'):'unknown';
            }
        }
        if($tok->text!=='respond'||($tokens[$i+1]->text??null)!=='('||($tokens[$i+2]->id??null)!==T_LNUMBER)continue;
        $status=$tokens[$i+2]->text;$keys=null;
        if(($tokens[$i+4]->text??null)==='['){
            $depth=1;$keys=[];
            for($j=$i+5;$depth&&isset($tokens[$j]);$j++){
                $t=$tokens[$j];
                if(in_array($t->text,['[','('],true))$depth++;
                if(in_array($t->text,[']',')'],true))$depth--;
                if($depth===1&&$t->id===T_CONSTANT_ENCAPSED_STRING&&($tokens[$j+1]->text??null)==='=>'){
                    $key=trim($t->text,"'\"");
                    if(preg_match('/^\w+$/D',$key))$keys[$key]=match(strtolower($tokens[$j+2]->text??'')){
                        'true','false','(bool)'=>'boolean','(float)'=>'number','(string)'=>'string','(int)'=>'integer',default=>'unknown'};
                }
            }
        }
        $item=['http'=>(int)$status,'literalFields'=>$keys];
        $responses[js($item)]=$item;
    }
    foreach($request as &$casts)$casts=array_values(array_unique($casts));
    return ['requestPathsAndCasts'=>(object)$request,'responseVariants'=>array_values($responses),'complete'=>false];
}
function facts(string $code):array{
    $read=matches('~\$(?:request|input|args|payload|params|data)\s*\[\s*[\x27"]([a-zA-Z_0-9]+)[\x27"]\s*\]~',$code);
    $out=matches('~[\x27"]([a-zA-Z_][a-zA-Z_0-9]{0,50})[\x27"]\s*=>~',$code);
    $perms=matches('~\$(currentUserRole|isAdmin|isClientUser|currentUserType|role|userType)\b|\b(accountAuthenticatedFor|bcActionRequiresCsrf)\(~',$code);
    $calls=array_values(array_diff(identifierList($code),['if','for','while','foreach','array','function','catch','switch','return','isset','empty','unset','match','echo','in_array','is_array','is_string','strlen','trim','count','strtolower','throw','and','or','list','static','elseif']));
    return ['inputKeys'=>$read,'outputKeyCandidates'=>$out,'calls'=>array_slice($calls,0,90),
        'guards'=>array_values(array_filter([...$perms,...matches('~\b(accountAuthenticatedFor|bcActionRequiresCsrf)\(~',$code)])),
        'statusCodes'=>matches('~respond\(\s*(\d{3})~',$code),'exceptions'=>matches('~throw new (\w+)~',$code),
        'effectsObserved'=>matches('~\b(beginTransaction|commit|rollBack|upsertRecord|deleteRecord|recordAuditTrail|INSERT|UPDATE|DELETE|CREATE|ALTER|DROP|REPLACE)\b~',$code),
        'roundingCalls'=>matches('~\b(round|ceil|floor|number_format|money|round2|cents|toFixed)\s*\(~',$code)];
}
$hashes=[];$functions=[];$routes=[];$jsRoutes=[];$apiBodies=[];$funcRefs=[];
foreach([...glob('bill/*.php'),...glob('bill/*.js'),'admin.php'] as $file){
    if(str_ends_with($file,'Test.php')||str_ends_with($file,'qrcode-local.js'))continue;
    $src=file_get_contents($file);$hashes[$file]=hash('sha256',$src);
    $php=str_ends_with($file,'.php');
    if($file==='bill/api.php')$dispatcherStart=substr_count(substr($src,0,strpos($src,'    configureCors();')),"\n");
    if($php)$defs=spans($src);
    else{
        $defs=[];
        preg_match_all('~(?:\bfunction\s+([A-Za-z_$][\w$]*)\s*\(([^)]*)\)|\b(?:const|let)\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?(\([^;\n]{0,180}\)|\w+)\s*=>)~',$src,$hits,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        $line=1;$prev=0;
        foreach($hits as $i=>$hit){
            $pos=$hit[0][1];$line+=substr_count($src,"\n",$prev,$pos-$prev);$prev=$pos;
            $name=$hit[1][0]?:$hit[3][0];
            $code=substr($src,$pos,min(12000,($hits[$i+1][0][1]??strlen($src))-$pos));
            $defs[$name.'@'.$line]=[$code,$line,null,$hit[0][0]];
        }
        foreach(matches('~\b(?:mysqlRequest|databaseRequest|sendMysqlRequest|invokeServer)\(\s*[\x27"]([a-z_0-9]+)[\x27"]~',$src) as $act)$jsRoutes[$act][]=$file;
    }
    foreach($defs as $name=>[$body,$start,$end,$signature]){
        if(str_starts_with($name,'@')){
            if($file==='bill/api.php'&&$start>$dispatcherStart)$routes[explode(':',substr($name,1))[0]][]=[$start,$end,$body];
            continue;
        }
        $simple=explode('@',$name)[0];$id=$file.'#'.$name;
        if($file==='bill/api.php')$apiBodies[$simple]=$body;
        $functionFacts=facts($body);
        $entry=['file'=>$file,'symbol'=>$simple,'lines'=>[$start,$end],'version'=>$hashes[$file],'bodyDigest'=>hash('sha256',$body),
            'parameters'=>$php?matches('~\$(\w+)~',$signature):matches('~\b([a-zA-Z_$][\w$]*)\b~',substr($signature,strpos($signature,'(')?:0)),
            'returnType'=>preg_match('~\)\s*:\s*([^\s{]+)~',$signature,$m)?$m[1]:null,
            'evidence'=>$php?'tokenized PHP definition':'JS declaration and bounded lexical hints',
            'calculationCandidate'=>!!$functionFacts['roundingCalls']||preg_match('/calc|gst|tax|ledger|interest|depreciat|fifo|stock|settlement|balance|valuation|total/i',$simple)===1,
            'callableByAgent'=>false]+$functionFacts;
        example('functions',$id,'source_static','reference',$entry);
        $funcRefs[$simple]=$id;
    }
    unset($defs);
}
require_once 'bill/AgentInventory.php';
$inventory=agentInventory();
$dispatcher=file_get_contents('bill/api.php');
eval($apiBodies['bcActionRequiresCsrf']);
foreach(['readBlockedActions','clientDeleteBlocked','clientAdminBlocked'] as $flag){
    ensure(preg_match('~\$'.$flag.'\s*=\s*\[(.*?)\];~s',$dispatcher,$list),"Missing guard $flag");
    $denials[$flag]=matches("~'([a-z_0-9]+)'~",$list[1]);
}
foreach(array_unique([...array_keys($routes),...array_keys($inventory['actions']),...array_keys($jsRoutes)]) as $name){
    $blocks=$routes[$name]??[];
    $routeCode=implode("\n",array_column($blocks,2));
    $evidence=facts($routeCode);
    $contract=MindKnowledge::contract($name);
    $verified=isset(MindKnowledge::CONTRACTS[$name]);
    $purpose=$verified?$contract['purpose']:(str_replace('_',' ',$name));
    example('api_knowledge','api:'.$name,'source_static','reference',[
        'source'=>'bill/api.php','version'=>$hashes['bill/api.php'],'action'=>$name,'purpose'=>$purpose,
        'lines'=>array_map(fn($b)=>[$b[0],$b[1]],$blocks),'javascriptCallers'=>$jsRoutes[$name]??[],
        'evidence'=>$blocks?'literal branch':'reference only; dispatch unconfirmed','facts'=>$evidence,
        'observedSchema'=>$blocks?routeEvidence($routeCode):null,
        'csrf'=>$name==='calculate_tax_workbench'?'operation dependent':bcActionRequiresCsrf($name,[]),
        'contract'=>$verified?$contract:null,'permission'=>'existing PHP guards and session controls',
        'blockedBySharedGuard'=>['read'=>in_array($name,$denials['readBlockedActions'],true),
            'client'=>str_starts_with($name,'delete_')||in_array($name,[...$denials['clientDeleteBlocked'],...$denials['clientAdminBlocked']],true)],
        'schemaEvidence'=>$verified?'MindKnowledge contract':'partial static hints only; require review before use',
        'retrySafe'=>$verified&&$contract['retrySafe'],'executable'=>false]);
}
foreach(bcMicroAiToolCatalog(true) as $row){
    example('api_knowledge','tool:'.$row['name'],'source_contract','reference',['source'=>'bill/micro_ai_api.php',
        'version'=>$hashes['bill/micro_ai_api.php'],'executable'=>false,'ownerOnly'=>!in_array($row['name'],array_column(bcMicroAiToolCatalog(false),'name'),true)]+$row);
}
$revision=hash('sha256',js($hashes));
example('knowledge_versions',$revision,'source_static','reference',['sources'=>$hashes,'originals'=>HASHES,'controller'=>MindKnowledge::revision()]);
echo count($funcRefs).' named symbols, '.count($routes)." PHP branch names\n";
