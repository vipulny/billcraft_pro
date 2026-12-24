<?php
declare(strict_types=1);
ini_set('display_errors','0');
define('BC_AGENT',true);
require_once __DIR__.'/AgentProtocol.php';

function agentRead(string $name,array $args): object {
    $session=getenv('BC_AGENT_SESSION');
    $csrf=getenv('BC_AGENT_CSRF');
    $fy=getenv('BC_AGENT_FY');
    if(!preg_match('/^[A-Za-z0-9,-]{16,128}$/D',(string)$session)||
       !preg_match('/^[a-zA-Z0-9_-]{16,256}$/D',(string)$csrf)||
       !preg_match('/^FY \d{4}-\d{2}$/D',(string)$fy)) throw new RuntimeException();
    $port=(int)(getenv('BC_AGENT_API_PORT')?:80);
    if($port<1||$port>65535) throw new RuntimeException();
    $curl=curl_init("http://127.0.0.1:$port/bill/api.php");
    $body='';
    curl_setopt_array($curl,[CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>15,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json',"X-BillCraft-Session-Key: $session","X-BillCraft-CSRF-Token: $csrf"],
        CURLOPT_POSTFIELDS=>json_encode(['action'=>'mcp_call','financialYear'=>$fy,'tool'=>$name,'args'=>$args],JSON_THROW_ON_ERROR),
        CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){
            if(strlen($body)+strlen($chunk)>1048576) return 0;
            $body.=$chunk;
            return strlen($chunk);
        }]);
    if(!curl_exec($curl)||curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200) throw new RuntimeException();
    $reply=json_decode($body,false,64,JSON_THROW_ON_ERROR);
    if(($reply->ok??false)!==true||($reply->tool??null)!==$name||
       ($reply->result->financialYear??$fy)!==$fy) throw new RuntimeException();
    return $reply->result;
}

$cli=PHP_SAPI==='cli';
if(!$cli){
    header('Cache-Control: no-store');
    $token=getenv('BC_AGENT_TOKEN');
    if(getenv('BC_AGENT_HTTP')!=='1'||($_SERVER['HTTPS']??'')!=='on'||strlen((string)$token)<32){
        http_response_code(404);exit;
    }
    if(isset($_SERVER['HTTP_ORIGIN'])&&(!getenv('BC_AGENT_ORIGIN')||$_SERVER['HTTP_ORIGIN']!==getenv('BC_AGENT_ORIGIN'))){
        http_response_code(403);exit;
    }
    if(!hash_equals('Bearer '.$token,$_SERVER['HTTP_AUTHORIZATION']??'')){
        header('WWW-Authenticate: Bearer');http_response_code(401);exit;
    }
    if($_SERVER['REQUEST_METHOD']!=='POST'){header('Allow: POST');http_response_code(405);exit;}
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json'){http_response_code(415);exit;}
    header('Content-Type: application/json');
}
$server=new AgentProtocol('agentRead'(...),!$cli);
$input=$cli?STDIN:fopen('php://input','rb');
while(true){
    $line=$cli?fgets($input,65538):stream_get_contents($input,65537);
    if($line===false) break;
    if(strlen($line)>65536){if(!$cli) http_response_code(413);break;}
    if(getenv('BC_AGENT_STOP')==='1'||is_file(__DIR__.'/.agent-stop')){if(!$cli) http_response_code(503);break;}
    try{
        $reply=$server->handle(json_decode($line,false,32,JSON_THROW_ON_ERROR),$cli?null:$_SERVER);
    }catch(JsonException){
        $reply=['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32700,'message'=>'Parse error']];
    }
    if(!$cli && isset($reply['error'])) http_response_code($reply['error']['code']===-32601?404:400);
    if($reply!==null) echo json_encode($reply,JSON_UNESCAPED_SLASHES)."\n";
    elseif(!$cli) http_response_code(202);
    if(!$cli) break;
}
