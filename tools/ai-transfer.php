<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('BILLCRAFT_INTERNAL',true);
require_once __DIR__.'/../bill/portal_storage.php';
require_once __DIR__.'/../bill/SecurityMind.php';
require_once __DIR__.'/../bill/micro_ai_api.php';
require_once __DIR__.'/../bill/AiPreferences.php';
require_once __DIR__.'/../bill/TrainingBundle.php';
// Standalone CLI does not use the web schema cache.
function billcraftSchemaCacheKey(PDO $db):?string{return null;}
function ensureAI(bool $ok,string $error):void{if(!$ok)throw new RuntimeException($error);}
function aiScope(string $name,int $account):array{
    return ['bc_portal_account_id'=>$account?:null,'billcraft_mysql_database'=>$name,
        'billcraft_mysql_server_config'=>['host'=>getenv('BC_SCOPE_HOST')?:getenv('BILLCRAFT_MYSQL_HOST')?:'127.0.0.1',
            'port'=>(int)(getenv('BILLCRAFT_MYSQL_PORT')?:3306)]];
}
function aiDb(string $name):PDO{
    ensureAI((bool)preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$name),'Invalid database');
    $host=getenv('BILLCRAFT_MYSQL_HOST')?:'127.0.0.1';
    $port=(int)(getenv('BILLCRAFT_MYSQL_PORT')?:3306);
    return new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",getenv('BILLCRAFT_MYSQL_USER')?:'root',
        (string)getenv('BILLCRAFT_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}
function aiTables():array{
    return ['billcraft_micro_ai_memory','billcraft_micro_ai_events','billcraft_ai_preferences',...LiveMind::TABLES];
}
function aiCapture(PDO $db,array $scope):array{
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->beginTransaction();
    try{
        $tables=[];
        foreach(aiTables() as $name){
            try{$tables[$name]=$db->query("SELECT * FROM `$name`")->fetchAll();}
            catch(PDOException $e){if(($e->errorInfo[1]??0)!==1146)throw $e;}
        }
        ensureAI(!empty($tables['billcraft_micro_ai_memory']),'Missing workspace memory');
        foreach($tables['billcraft_micro_ai_memory'] as $row){
            $m=json_decode($row['memory_json'],true,512,JSON_THROW_ON_ERROR);
            if(isset($m['mind']))ensureAI(hash_equals(DefenceStore::checkpoint($m['mind'],$row['financial_year'],$scope),
                $m['mindMac']??''),'Source checkpoint signature mismatch. Check portal ID, scope host and port.');
        }
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
    $portal=bcPortalStorageDb();
    $portal->beginTransaction();
    try{$security=SecurityLearning::portableMind($portal);$portal->commit();}
    catch(Throwable $e){$portal->rollBack();throw $e;}
    $snapshot=TrainingBundle::snapshot();
    ensureAI(DigitalMind::valid($snapshot['mind']['active']??null),'Invalid snapshot model');
    return ['format'=>1,'created'=>gmdate('c'),'tables'=>$tables,'security'=>$security,'snapshot'=>$snapshot];
}
function aiRestoreBook(PDO $db,array $archive,array $scope):void{
    $tables=$archive['tables'];
    $seed=$archive['snapshot'];
    foreach($tables['billcraft_micro_ai_memory'] as &$row){
        $fy=$row['financial_year'];
        $m=json_decode($row['memory_json'],true,512,JSON_THROW_ON_ERROR);
        $mind=$m['mind']??[];
        ensureAI(($mind['version']??DigitalMind::VERSION)===DigitalMind::VERSION,'Digital model version mismatch');
        if(!isset($mind['active'])&&$row['scope_key']==='global'){
            ensureAI($seed['mind']['version']===DigitalMind::VERSION,'Incompatible snapshot');
            $mind+=$seed['mind'];
            foreach(['cases','graph'] as $k)$mind[$k]=($mind[$k]??[])+($seed['mind'][$k]??[]);
            if(empty($mind['metrics']['samples']))$mind['metrics']=$seed['mind']['metrics'];
            $mind['serial']=max($mind['serial']??0,$seed['mind']['serial']??0);
        }
        if(isset($mind['active']))ensureAI(DigitalMind::valid($mind['active']),'Invalid Digital AI weights');
        if($row['scope_key']==='global'){
            $m['brain']??=$seed['brain'];
            foreach(['collections','apiActions','apiTransitions'] as $k)$m[$k]=($m[$k]??[])+($seed[$k]??[]);
        }
        unset($m['countCache']);
        if($mind){
            $mind['sourceRevision']=MindKnowledge::revision();
            $m['mind']=$mind;
            $m['mindMac']=DefenceStore::checkpoint($mind,$fy,$scope);
        }
        $row['memory_json']=json_encode($m,JSON_THROW_ON_ERROR);
    }
    unset($row);
    foreach(aiTables() as $table){
        if(empty($tables[$table]))continue;
        ensureAI(!$db->query("SELECT 1 FROM `$table` LIMIT 1 FOR UPDATE")->fetchColumn(),"Target $table already contains data");
        $columns=array_keys($tables[$table][0]);
        $allowed=$db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        ensureAI(!array_diff($columns,$allowed),'Incompatible schema');
        $sql="INSERT INTO `$table` (`".implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')';
        $insert=$db->prepare($sql);
        foreach($tables[$table] as $row){
            ensureAI(array_keys($row)===$columns,'Inconsistent columns');
            $insert->execute(array_values($row));
        }
        ensureAI((int)$db->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()===count($tables[$table]),'Restore count mismatch');
    }
    foreach($db->query('SELECT financial_year,memory_json FROM billcraft_micro_ai_memory') as $row){
        $mem=json_decode($row['memory_json'],true,512,JSON_THROW_ON_ERROR);
        if(isset($mem['mind']))ensureAI(hash_equals(DefenceStore::checkpoint($mem['mind'],$row['financial_year'],$scope),$mem['mindMac']),'Restored checkpoint mismatch');
    }
}

// Each frame authenticates its position. A mandatory end marker prevents truncation.
function aiWrite($fp,string $key,int $index,string $plain):void{
    $iv=random_bytes(12);
    $data=openssl_encrypt(gzdeflate($plain,5),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,"BC-AI-1/$index");
    ensureAI($data!==false,'Encryption failed');
    $frame=pack('N',strlen($data)).$iv.$tag.$data;
    ensureAI(fwrite($fp,$frame)===strlen($frame),'Incomplete write');
}
function aiRead($fp,string $key,int $index):string{
    $header=fread($fp,32);
    ensureAI(strlen($header)===32,'Truncated archive');
    $n=unpack('N',$header)[1];
    ensureAI($n>0&&$n<67108864,'Invalid frame size');
    $plain=openssl_decrypt(fread($fp,$n),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($header,4,12),substr($header,16,16),"BC-AI-1/$index");
    ensureAI($plain!==false,'Wrong key or damaged archive');
    return gzinflate($plain,134217728);
}
function aiBundle(string $path,string $key,array $archive):void{
    $out=fopen($path,'xb');ensureAI((bool)$out,'Choose a new backup path');
    $i=0;
    aiWrite($out,$key,$i++,json_encode($archive,JSON_THROW_ON_ERROR));
    $root=TrainingBundle::workspace('bill/','tools/security-data/');
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $entry){
        $path=$entry->getPathname();
        $asset=str_replace('\\','/',substr($path,strlen($root)));
        $file=fopen($path,'rb');
        aiWrite($out,$key,$i++,json_encode([$asset,filesize($path),hash_file('sha256',$path)],JSON_THROW_ON_ERROR));
        while(!feof($file)){
            $part=fread($file,1048576);
            if($part!=='')aiWrite($out,$key,$i++,$part);
        }
        fclose($file);
    }
    aiWrite($out,$key,$i,'END');
    fclose($out);
}
function aiOpen(string $path,string $key,?string $output=null):array{
    $file=fopen($path,'rb');$i=$count=0;
    $archive=json_decode(aiRead($file,$key,$i++),true,512,JSON_THROW_ON_ERROR);
    ensureAI($archive['format']===1,'Unsupported archive');
    while(($header=aiRead($file,$key,$i++))!=='END'){
        [$name,$size,$digest]=json_decode($header,true,8,JSON_THROW_ON_ERROR);
        ensureAI((bool)preg_match('~^(bill|tools)/[a-zA-Z0-9_./-]+$~D',$name)&&!str_contains($name,'..'),'Invalid asset name');
        $hash=hash_init('sha256');
        if($output){
            $dest=$output.'/'.$name;
            if(!is_dir(dirname($dest)))mkdir(dirname($dest),0700,true);
            $out=fopen($dest,'xb');
        }
        while($size>0){
            $part=aiRead($file,$key,$i++);
            $size-=strlen($part);
            hash_update($hash,$part);
            if($output)ensureAI(fwrite($out,$part)===strlen($part),'Extraction failed');
        }
        if($output)fclose($out);
        ensureAI($size===0&&hash_equals($digest,hash_final($hash)),'Invalid asset');
        ++$count;
    }
    ensureAI(fread($file,1)==='','Trailing data');
    fclose($file);
    echo "Verified $count assets, ".array_sum(array_map('count',$archive['tables']))." workspace rows and encrypted model state.\n";
    return $archive;
}

function privateAiPath(string $path):void{
    $base=realpath(dirname($path));
    $web=realpath(dirname(__DIR__));
    ensureAI($base!==false&&!str_starts_with(strtolower($base.DIRECTORY_SEPARATOR),strtolower($web.DIRECTORY_SEPARATOR)),
        'Use an existing private directory outside the website');
}
try{
    umask(0077);
    [,$command,$path,$keyPath,$name,$id]=array_pad($argv,6,'');
    ensureAI(in_array($command,['backup','verify','extract','test','book','security'],true)&&$path&&$keyPath,
        'Usage: php tools/ai-transfer.php backup|verify|extract|test|book|security archive key [database portalID | outputDir]');
    privateAiPath($path);privateAiPath($keyPath);
    if($command==='backup'){
        ensureAI(ctype_digit($id)&&!file_exists($path)&&!file_exists($keyPath),'Supply portal ID and new paths');
        $archive=aiCapture(aiDb($name),aiScope($name,(int)$id));
        $key=random_bytes(32);
        $out=fopen($keyPath,'xb');
        ensureAI(fwrite($out,$key)===32,'Key write failed');
        fclose($out);
        aiBundle($path,$key,$archive);
    }
    $key=file_get_contents($keyPath);
    ensureAI(strlen($key)===32,'Invalid recovery key');
    if($command==='extract'){
        privateAiPath($name);
        ensureAI(!file_exists($name)&&mkdir($name,0700),'Use a new extraction directory');
    }
    $archive=aiOpen($path,$key,$command==='extract'?$name:null);
    if(in_array($command,['book','test','security'],true)){
        $test=$command==='test';
        if($test){
            $scratch=sys_get_temp_dir().'/ai-restore-'.bin2hex(random_bytes(12));
            ensureAI(mkdir($scratch,0700),'Cannot create test directory');
            file_put_contents($scratch.'/runtime.key',random_bytes(32));
            putenv('BILLCRAFT_DEFENCE_DIR='.$scratch);
            register_shutdown_function(static function()use($scratch){
                unlink($scratch.'/runtime.key');rmdir($scratch);
            });
            $db=aiDb('test');
            ensureAI((bool)preg_match('/^[a-zA-Z0-9_-]+$/D',$name),'Provide source book for temporary schema');
            foreach(['billcraft_micro_ai_memory','billcraft_micro_ai_events'] as $table)
                $db->exec("CREATE TEMPORARY TABLE $table LIKE `$name`.$table");
            $db->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',AiPreferences::SCHEMA));
            LiveMind::schema($db,true);
            SecurityLearning::schema($db,true);
        }elseif($command==='book'){
            ensureAI(ctype_digit($id),'Specify the new portal account ID');
            $db=aiDb($name);
            bcMicroAiEnsureSchema($db);
            LiveMind::schema($db);
            $db->exec(AiPreferences::SCHEMA);
        }else{
            $db=bcPortalStorageDb();
            SecurityLearning::schema($db);
        }
        $db->beginTransaction();
        try{
            if($command!=='security'){
                $scope=aiScope($test?'new_workspace':$name,$test?999:(int)$id);
                aiRestoreBook($db,$archive,$scope);
                $_SESSION=$scope;
                foreach($db->query('SELECT financial_year,scope_key,memory_json,experience_count FROM billcraft_micro_ai_memory') as $row){
                    if($row['scope_key']!=='global')continue;
                    $profile=bcMindCurrentPolicy(json_decode($row['memory_json'],true,512,JSON_THROW_ON_ERROR),$row['financial_year']);
                    ensureAI(DigitalMind::valid($profile['mind']['active']??null),'Runtime rejected restored weights');
                    if($test){
                        $_SESSION['bc_mind_key']=bin2hex(random_bytes(32));
                        $fy=$row['financial_year'];
                        $token=DigitalMind::receipt(['action'=>'load_counts','financialYear'=>$fy],$fy,200,true,40,256,2);
                        $next=DigitalMind::learn($profile['mind'],[$token],$fy);
                        ensureAI($next['metrics']['samples']>$profile['mind']['metrics']['samples'],'Training did not resume');
                        echo "Verified next signed training sample with a new runtime key.\n";
                    }
                    echo 'Digital AI validated, experience count '.(int)$row['experience_count']."\n";
                }
            }
            if($command!=='book'){
                $saved=SecurityLearning::portableMind($db,$archive['security']);
                ensureAI($saved===SecurityLearning::portableMind($db),'Security readback failed');
                echo "Security champion, shadow and learning state verified.\n";
            }
            if($test)$db->rollBack();else $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        echo $test?"Isolated restore passed.\n":"Restore committed.\n";
    }
}catch(Throwable $e){
    fwrite(STDERR,'AI transfer failed: '.($e instanceof PDOException?'Database error '.$e->getCode():$e->getMessage())." (line ".$e->getLine().")\n");
    exit(1);
}
