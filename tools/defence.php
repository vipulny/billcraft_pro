<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../bill/DefenceStore.php';
require_once __DIR__.'/../bill/SecurityGuardian.php';
require_once __DIR__.'/../bill/micro_ai_api.php';
require_once __DIR__.'/../bill/AgentInventory.php';
umask(0077);
function insist($ok,$message){if(!$ok)throw new RuntimeException($message);}
function newFile(string $path,string $data):void{
    $h=fopen($path,'xb');insist($h,'Exclusive create failed');
    try{insist(fwrite($h,$data)===strlen($data)&&fflush($h),'Incomplete write');}
    finally{fclose($h);}
}
function privatePath(string $path):string{
    $dir=realpath(dirname($path));
    $web=realpath(__DIR__.'/..');
    insist($dir&&!is_link($path)&&!str_starts_with(strtolower($dir.DIRECTORY_SEPARATOR),strtolower($web.DIRECTORY_SEPARATOR)),'Use an external private path');
    return $dir.DIRECTORY_SEPARATOR.basename($path);
}
function backupKey():string{
    $file=getenv('BC_OFFLINE_KEY');
    insist($file&&is_file(privatePath($file)),'Set BC_OFFLINE_KEY to a private 32-byte key file');
    $file=realpath($file);
    insist(!str_starts_with(strtolower($file),strtolower(DefenceStore::dir().DIRECTORY_SEPARATOR)),'Keep backup key separate');
    $key=file_get_contents($file);insist(strlen($key)===32,'Invalid recovery key');return $key;
}
function packVault(string $source,string $dest,string $key):void{
    $in=fopen($source,'rb');$out=fopen($dest,'xb');
    insist($in&&$out,'Open failed');
    try{
        $salt=random_bytes(16);$sub=hash_hkdf('sha256',$key,32,'BCV1',$salt);
        insist(fwrite($out,'BCV1'.$salt)===20,'Header error');
        for($i=0;;$i++){
            $plain=fread($in,1048576);
            insist(is_string($plain)&&($plain!==''||feof($in)),'Read failed');
            $iv=pack('NNN',0,0,$i);$size=pack('N',strlen($plain));
            $cipher=openssl_encrypt($plain,'aes-256-gcm',$sub,OPENSSL_RAW_DATA,$iv,$tag,$size);
            insist(is_string($cipher),'Encryption failed');
            $chunk=$size.$tag.$cipher;
            insist(fwrite($out,$chunk)===strlen($chunk),'Short write');
            if($plain==='')break;
        }
    }finally{fclose($in);fclose($out);}
}
function unpackVault(string $path,string $key,?string $dest=null):string{
    $in=fopen($path,'rb');$out=$dest!==null?tmpfile():null;
    $hash=hash_init('sha256');
    try{
        $head=fread($in,20);insist(strlen($head)===20&&substr($head,0,4)==='BCV1','Bad header');
        $sub=hash_hkdf('sha256',$key,32,'BCV1',substr($head,4));
        for($i=0;;$i++){
            $size=fread($in,4);insist(strlen($size)===4,'Incomplete vault');
            $n=unpack('N',$size)[1];insist($n<=1048576,'Invalid chunk');
            $tag=fread($in,16);insist(strlen($tag)===16,'Invalid tag');
            $cipher=$n?fread($in,$n):'';
            insist(strlen($cipher)===$n,'Truncated chunk');
            $data=openssl_decrypt($cipher,'aes-256-gcm',$sub,OPENSSL_RAW_DATA,pack('NNN',0,0,$i),$tag,$size);
            insist(is_string($data),'Integrity failure');
            if(!$n){insist(fread($in,1)==='','Unexpected trailer');break;}
            hash_update($hash,$data);
            if($dest!==null)insist(fwrite($out,$data)===$n,'Staging write failed');
        }
        if($dest!==null){
            rewind($out);$target=fopen($dest,'xb');insist($target,'Use a fresh recovery path');
            try{insist(stream_copy_to_stream($out,$target)===fstat($out)['size'],'Recovery incomplete');}
            finally{fclose($target);}
        }
        return hash_final($hash);
    }finally{fclose($in);if(is_resource($out))fclose($out);}
}
if(realpath($_SERVER['SCRIPT_FILENAME'])!==__FILE__)return;
$cmd=$argv[1]??'status';
if($cmd==='init'){
    $root=realpath(__DIR__.'/..');
    $dir=getenv('BILLCRAFT_DEFENCE_DIR')?:dirname($root).'/billcraft-defence-'.substr(hash('sha256',$root),0,12);
    insist(!file_exists($dir)&&mkdir(privatePath($dir),0700),'Storage exists or not writable. Never replace a missing key automatically.');
    newFile(DefenceStore::dir().'/runtime.key',random_bytes(32));
    echo "Private runtime storage initialized\n";exit;
}
$dir=DefenceStore::dir();
if(in_array($cmd,['simulate','hold','release'],true)){
    $scope=$argv[2]??'';$component=$argv[3]??'';
    insist(preg_match('/^[a-f0-9]{32}$/D',$scope),'Use a tenant reference from a verified log');
    $effects=['backup'=>'imports and exports','mcp'=>'MCP discovery and all tool calls',
        'privileges'=>'client administration','assistant'=>'AI chat, previews and commits',
        'database'=>'database deletion','accounting'=>'guarded posting and deletion routes'];
    insist(isset($effects[$component]),'Unknown component');
    $minutes=(int)($argv[4]??15);
    insist($minutes>=1&&$minutes<=60,'Choose 1 to 60 minutes');
    $plan=substr(DefenceStore::mac('plan',"$scope|$component|$minutes"),0,20);
    if($cmd==='simulate'){
        echo json_encode(['tenant'=>$scope,'pause'=>$effects[$component],'minutes'=>$minutes,'existingData'=>'unchanged',
            'impact'=>'Legitimate work in this category also pauses. Other guard categories stay available.',
            'alternative'=>'Use the session verification challenge for uncertain evidence.','approval'=>$plan],JSON_PRETTY_PRINT).PHP_EOL;exit;
    }
    $file=$dir.'/hold-'.$scope.'-'.$component.'.json';
    if($cmd==='hold'){
        insist(hash_equals($plan,$argv[5]??''),'Review the simulation first');
        $expiry=time()+60*$minutes;
        $mac=DefenceStore::mac('hold',"$scope|$component|$expiry");
        $staged=$dir.'/control-'.bin2hex(random_bytes(10));
        newFile($staged,json_encode(compact('expiry','mac')));
        insist(rename($staged,$file),'Could not issue hold');
    }else{
        insist(is_file($file)&&!is_link($file)&&unlink($file),'No hold released');
    }
    insist(DefenceStore::audit([], $cmd,$scope.'-'.$component,'operator_action'),'Check audit service immediately');
    echo "Control updated\n";exit;
}
if($cmd==='inventory'){
    $files=DefenceStore::files();$digest=hash('sha256',json_encode($files,JSON_THROW_ON_ERROR));
    $routes=agentInventory()['actions'];
    foreach($routes as $name=>&$meta)$meta['extraGuard']=in_array($name,SecurityGuardian::OWNER,true)?'owner':
        (in_array($name,SecurityGuardian::SCOPED,true)?'workspace':'handler policy');
    unset($meta);
    $tools=array_column(bcMicroAiToolCatalog(true),'name');
    $client=array_column(bcMicroAiToolCatalog(false),'name');
    $deps=['@zxing/browser'=>['versionFromFilename'=>'0.1.5','path'=>'bill/barcode/zxing-browser-0.1.5.min.js'],
        'qrcode-terminal'=>['versionFromFilename'=>null,'path'=>'bill/qrcode-local.js']];
    foreach($deps as &$dep)$dep['sha256']=$files[$dep['path']]??null;
    unset($dep);
    $hosts=[];
    foreach($files as $path=>$sha)if(preg_match('/\.(html|js|php)$/',$path)){
        if(str_contains($path,'config.php'))continue;
        preg_match_all('~https://([a-z0-9.-]+)~i',file_get_contents(dirname(__DIR__).'/'.$path),$links);
        foreach(array_unique($links[1]) as $host)$hosts[$host][]=$path;
    }
    $deps['@zxing/browser']['matchesCheckedRelease']=$deps['@zxing/browser']['sha256']==='b5ad3df920738ca7adcb74508d7e6b6a5b9024993fb9a0c702da1ad8964eca07';
    $deps['@zxing/browser']['reference']='https://cdn.jsdelivr.net/npm/@zxing/browser@0.1.5/umd/zxing-browser.min.js';
    $report=['version'=>$digest,'created'=>gmdate('c'),'files'=>$files,'routeReferences'=>$routes,
        'ownerOnlyTools'=>array_values(array_diff($tools,$client)),'sharedTools'=>$client,'dependencies'=>$deps,
        'staticHostReferences'=>$hosts,'php'=>PHP_VERSION,'extensions'=>get_loaded_extensions(),
        'boundaries'=>['admin.php'=>'host administrator','bill/api.php'=>'portal and selected workspace','bill/mcp-data.php'=>'workspace read gate','bill/agent.php'=>is_file(dirname(__DIR__).'/bill/.agent-stop')?'disabled':'check configuration'],
        'notes'=>['Static references do not establish reachability or actual grants.','Unknown dependency versions require review. No advisory result means unknown.']];
    $path=$dir.'/inventory-'.$digest.'.json';
    if(!file_exists($path))newFile($path,json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    echo $path.PHP_EOL;exit;
}
if($cmd==='advisories'){
    $query=['package'=>['ecosystem'=>'npm','name'=>'@zxing/browser'],'version'=>'0.1.5'];
    $c=curl_init('https://api.osv.dev/v1/query');
    curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>json_encode($query),CURLOPT_TIMEOUT=>12,CURLOPT_RETURNTRANSFER=>true]);
    $response=curl_exec($c);
    insist(is_string($response)&&curl_getinfo($c,CURLINFO_RESPONSE_CODE)===200,'OSV unavailable. Advisory status unknown.');
    $body=json_decode($response,true,64,JSON_THROW_ON_ERROR);
    insist(is_array($body)&&!isset($body['error']),'OSV returned an error');
    $ids=array_column($body['vulns']??[],'id');
    $report=['checked'=>gmdate('c'),'query'=>$query,'ids'=>$ids,'more'=>isset($body['next_page_token']),
        'otherComponents'=>'Unverified versions excluded'];
    newFile($dir.'/advisories-'.gmdate('Ymd-His').'.json',json_encode($report,JSON_THROW_ON_ERROR));
    echo json_encode($report).PHP_EOL;exit;
}
if($cmd==='approve'){
    $files=DefenceStore::files();$hash=hash('sha256',json_encode($files,JSON_THROW_ON_ERROR));
    insist(is_file($dir.'/inventory-'.$hash.'.json')&&hash_equals($hash,$argv[2]??''),'Review matching inventory before approval');
    $signature=DefenceStore::mac('baseline',json_encode($files,JSON_THROW_ON_ERROR));
    $staged=$dir.'/release-'.bin2hex(random_bytes(8));
    newFile($staged,json_encode(compact('files','signature'),JSON_THROW_ON_ERROR));
    insist(rename($staged,$dir.'/trusted.json'),'Publish failed');
    echo "Release baseline approved\n";exit;
}
if($cmd==='audit'){
    echo json_encode(DefenceStore::checkLog($argv[2]??gmdate('Y-m-d'),$argv[3]??null)).PHP_EOL;exit;
}
if($cmd==='keygen'){
    $file=privatePath($argv[2]);
    insist(strcasecmp(dirname($file),$dir)!==0,'Use separate recovery directory');
    newFile($file,random_bytes(32));exit;
}
if($cmd==='vault'){
    $key=backupKey();$src=privatePath($argv[2]);
    $output=privatePath($argv[3].'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.bcv');
    insist(is_file($src)&&filesize($src)>0,'Select a non-empty backup');
    packVault($src,$output,$key);
    insist(hash_equals(hash_file('sha256',$src),unpackVault($output,$key)),'Recovery verification failed');
    echo $output.PHP_EOL;exit;
}
if(in_array($cmd,['verify','recover'],true)){
    $start=hrtime(true);
    unpackVault(privatePath($argv[2]),backupKey(),$cmd==='recover'?privatePath($argv[3]):null);
    echo 'Vault authenticated in '.round((hrtime(true)-$start)/1e6,2)." ms\n";exit;
}
insist($cmd==='status','Unknown command');
echo json_encode(DefenceStore::integrity(),JSON_PRETTY_PRINT).PHP_EOL;
