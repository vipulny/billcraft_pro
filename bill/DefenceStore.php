<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL'))exit;

final class DefenceStorageUnavailable extends RuntimeException {}

final class DefenceStore
{
    private static function candidatePaths():array {
        $root=realpath(dirname(__DIR__));
        $env=getenv('BILLCRAFT_DEFENCE_DIR');
        if(is_string($env)&&trim($env)!==''){
            return [trim($env)];
        }
        $hash=$root?substr(hash('sha256',$root),0,12):'default';
        $paths=[];
        if($root)$paths[]=dirname($root).'/billcraft-defence-'.$hash;
        $tmp=rtrim(sys_get_temp_dir(),'/\\');
        if($tmp!=='')$paths[]=$tmp.'/billcraft-defence-'.$hash;
        return $paths;
    }

    private static function isPublicPath(string $path):bool {
        $root=realpath(dirname(__DIR__));
        $normTarget=strtolower(rtrim(str_replace('\\','/',$path),'/').'/');
        foreach([$root?:'' ,$_SERVER['DOCUMENT_ROOT']??''] as $public){
            if($public!=='' && ($real=realpath($public))){
                $normPublic=strtolower(rtrim(str_replace('\\','/',$real),'/').'/');
                if(str_starts_with($normTarget,$normPublic))return true;
            }
        }
        return false;
    }

    public static function dir():string {
        $fallback=null;
        foreach(self::candidatePaths() as $path){
            $dir=realpath($path);
            if(!$dir || !is_dir($dir) || is_link($path))continue;
            if(self::isPublicPath($dir))continue;
            if(!is_link($dir.'/runtime.key') && is_file($dir.'/runtime.key') && @filesize($dir.'/runtime.key')===32)return $dir;
            if (is_file($dir.'/runtime.recovery')) $fallback=$dir;
            $fallback??=$dir;
        }
        if($fallback!==null)return $fallback;
        // Audit logs and operator holds still use private storage.
        foreach (self::candidatePaths() as $path) {
            $parent=realpath(dirname($path));
            if (!$parent || self::isPublicPath($parent) || is_link($path)) continue;
            if (@mkdir($path,0700)) return realpath($path);
        }
        throw new DefenceStorageUnavailable('Defence storage unavailable');
    }

    public static function keyAvailable(): bool
    {
        try {
            self::mac('health', '');
            return true;
        } catch (DefenceStorageUnavailable) {
            return false;
        }
    }

    private static string $notice = '';
    public static function recoveryNotice(): string
    {
        return self::$notice;
    }

    private static function privateBytes(string $file): ?string
    {
        clearstatcache(true,$file);
        if (is_link($file) || !is_file($file) || !is_readable($file) || @filesize($file)!==32) return null;
        $value=@file_get_contents($file);
        return is_string($value) && strlen($value)===32 ? $value : null;
    }

    private static function recoveryFile(string $dir): ?string
    {
        $override=trim((string)getenv('BILLCRAFT_DEFENCE_RECOVERY_FILE'));
        $file=$override!=='' ? $override : $dir.'/runtime.recovery';
        $parent=realpath(dirname($file));
        if (!$parent || self::isPublicPath($parent) || is_link($file) || basename($file)==='runtime.key') return null;
        $mode=@fileperms(is_file($file)?$file:$parent);
        if ($mode===false || (DIRECTORY_SEPARATOR==='/' && ($mode & (is_file($file)?0077:0022)))) return null;
        return $parent.DIRECTORY_SEPARATOR.basename($file);
    }

    private static function matchesSecurityState(PDO $admin,string $key): bool
    {
        try {
            $state=$admin->query("SELECT status,payload,signature FROM ai_security_learning_state WHERE id='current'")->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if ($e->getCode()==='42S02') return true;
            throw $e;
        }
        if (!$state) return true;
        $mac=hash_hmac('sha256',"learning/learning_state/current/".$state['status']."\0".$state['payload'],$key);
        return hash_equals($mac,$state['signature']);
    }

    private static function backupRow(PDO $admin): ?array
    {
        try {
            return $admin->query("SELECT fingerprint,envelope FROM billcraft_defence_recovery WHERE id=1")->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $e) {
            if ($e->getCode()==='42S02') return null;
            throw $e;
        }
    }

    private static function unseal(string $dir,array $row): ?string
    {
        $path=self::recoveryFile($dir);
        $wrap=$path ? self::privateBytes($path) : null;
        $data=$row['envelope'];
        if (!$wrap || strlen($data)!==60 || !function_exists('openssl_decrypt')) return null;
        $key=openssl_decrypt(substr($data,28),'aes-256-gcm',$wrap,OPENSSL_RAW_DATA,
            substr($data,0,12),substr($data,12,16),'billcraft-runtime-v1');
        return is_string($key) && strlen($key)===32 && hash_equals($row['fingerprint'],hash('sha256',$key)) ? $key : null;
    }

    private static ?string $activeKey=null;
    private static ?PDO $activeDb=null;

    private static function storedKey(PDO $db): ?string
    {
        try {
            // A restore may renumber the singleton. Prefer the canonical row and never guess between alternatives.
            $rows=$db->query('SELECT id,secret_bytes,fingerprint FROM billcraft_defence_keys ORDER BY (id=1) DESC LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if ($e->getCode()==='42S02') return null;
            throw $e;
        }
        if (!$rows) return null;
        $row=$rows[0];
        $restored=(int)$row['id']!==1;
        if ($restored && count($rows)>1) {
            self::$notice='Multiple signing keys found. Restore the active row with id 1 in billcraft_defence_keys.';
            throw new DefenceStorageUnavailable(self::$notice);
        }
        $key=$row['secret_bytes'];
        if (strlen($key)!==32 || !hash_equals($row['fingerprint'],hash('sha256',$key))) {
            self::$notice='Signing key verification failed. Restore billcraft_defence_keys from the original admin backup.';
            throw new DefenceStorageUnavailable(self::$notice);
        }
        if ($restored) {
            $backup=self::backupRow($db);
            if (($backup && !hash_equals($backup['fingerprint'],$row['fingerprint'])) || !self::matchesSecurityState($db,$key)) {
                self::$notice='The restored database key does not match the original signed state.';
                throw new DefenceStorageUnavailable(self::$notice);
            }
        }
        return $key;
    }

    // Never mint a replacement for previously signed records.
    private static function migrationKey(PDO $db): ?string
    {
        $backup=self::backupRow($db);
        $evidence=false;
        foreach (self::candidatePaths() as $path) {
            if (!file_exists($path) && !is_link($path)) continue;
            $dir=realpath($path);
            if (!$dir || is_link($path) || self::isPublicPath($dir)) { $evidence=true; continue; }
            $files=@scandir($dir);
            if ($files===false) { $evidence=true; continue; }
            foreach ($files as $name) {
                // audit() opens the log before the first MAC. An empty log has no signature.
                $file=$dir.'/'.$name;
                if (str_starts_with($name,'audit-') && !is_link($file) && is_file($file) && @filesize($file)===0) continue;
                if (preg_match('/^(audit-|hold-|runtime\.(key|recovery)$|trusted\.json$)/',$name)) $evidence=true;
            }
            $key=self::privateBytes($dir.'/runtime.key');
            if ($backup && (!$key || !hash_equals($backup['fingerprint'],hash('sha256',$key)))) $key=self::unseal($dir,$backup);
            if (!$key) continue;
            if ($backup && !hash_equals($backup['fingerprint'],hash('sha256',$key))) continue;
            if (self::matchesSecurityState($db,$key)) return $key;
        }
        if ($backup) {
            $key=getenv('BILLCRAFT_DEFENCE_RECOVERY_FILE') ? self::unseal('',$backup) : null;
            if ($key && self::matchesSecurityState($db,$key)) return $key;
            self::$notice='Only an encrypted recovery backup was found. Restore the matching runtime.recovery or the original admin signing table.';
            return null;
        }
        if ($evidence) {
            self::$notice='No active database key found. Check private defence storage or restore billcraft_defence_keys.';
            return null;
        }
        foreach (['ai_security_learning_state','billcraft_admin_ai_profiles','ai_security_neural_weights'] as $table) {
            try {
                if ($db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
                    self::$notice='Existing learning found without its signing key. Check the selected admin database or restore billcraft_defence_keys.';
                    return null;
                }
            } catch (PDOException $e) {
                if ($e->getCode()!=='42S02') throw $e;
            }
        }
        return random_bytes(32);
    }

    public static function readyForLearning(PDO $admin): bool
    {
        if (self::$activeDb===$admin && self::$activeKey!==null) return true;
        self::$activeDb=$admin;
        self::$activeKey=null;
        self::$notice='';
        try {
            $key=self::storedKey($admin);
            if ($key===null) {
                if ($admin->inTransaction() || getenv('BILLCRAFT_AUTO_PROVISION')==='0') {
                    self::$notice='Initialize signing outside a transaction with automatic provisioning enabled.';
                    return false;
                }
                $candidate=self::migrationKey($admin);
                if (!$candidate) {
                    // Another worker may have completed provisioning during the legacy check.
                    self::$activeKey=self::storedKey($admin);
                    if (self::$activeKey===null) return false;
                    self::$notice='';
                    return true;
                }
                $admin->exec("CREATE TABLE IF NOT EXISTS billcraft_defence_keys (
                    id TINYINT UNSIGNED PRIMARY KEY, secret_bytes VARBINARY(32) NOT NULL,
                    fingerprint CHAR(64) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB");
                // Concurrent first requests must all use the same winning row.
                $insert=$admin->prepare('INSERT INTO billcraft_defence_keys(id,secret_bytes,fingerprint)
                    VALUES(1,?,?) ON DUPLICATE KEY UPDATE id=id');
                $insert->execute([$candidate,hash('sha256',$candidate)]);
                $key=self::storedKey($admin);
            }
            self::$activeKey=$key;
            return $key!==null;
        } catch (Throwable) {
            if (self::$notice==='') self::$notice='Check admin database permissions and restore the original signing row if damaged.';
            return false;
        }
    }

    public static function ensureForAuthenticatedRestore(PDO $admin): void
    {
        if (!self::readyForLearning($admin)) throw new DefenceStorageUnavailable(self::$notice);
    }

    public static function bootstrapFirstInstall(PDO $admin): bool
    {
        return self::readyForLearning($admin);
    }

    public static function mac(string $purpose,string $value):string {
        if (!self::$activeDb && function_exists('bcPortalStorageDb')) {
            try { self::readyForLearning(bcPortalStorageDb()); }
            catch (Throwable) { throw new DefenceStorageUnavailable('Admin signing storage unavailable'); }
        }
        $key=self::$activeKey;
        if (!self::$activeDb) $key=self::privateBytes(self::dir().'/runtime.key');
        if (!$key) throw new DefenceStorageUnavailable('Runtime key unavailable');
        return hash_hmac('sha256',$purpose."\0".$value,$key);
    }
    public static function scope(array $s):string {
        return substr(self::mac('tenant',json_encode([$s['bc_portal_account_id']??null,
            $s['billcraft_mysql_server_config']['host']??null,$s['billcraft_mysql_server_config']['port']??null,
            $s['billcraft_mysql_database']??null],JSON_THROW_ON_ERROR)),0,32);
    }
    public static function checkpoint(array $mind,string $fy,array $session):string{
        // The MySQL profile reader uses associative JSON decoding, including empty objects.
        $stored=json_decode(json_encode($mind,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
        return self::mac('mind:'.self::scope($session).':'.$fy,json_encode($stored,JSON_THROW_ON_ERROR));
    }
    public static function hold(string $scope,string $component):bool{
        $path=self::dir().'/hold-'.$scope.'-'.$component.'.json';
        if(!is_file($path))return false;
        $data=json_decode((string)file_get_contents($path),true);
        $expiry=(int)($data['expiry']??0);
        return hash_equals(self::mac('hold',"$scope|$component|$expiry"),(string)($data['mac']??'')) && $expiry>time();
    }
    private static function decode(string $line,string $previous=''):array {
        $entry=json_decode($line,true,16,JSON_THROW_ON_ERROR);
        $data=$entry['event']??null;
        if(!is_array($data)||($previous!=='' && ($data['previous']??null)!==$previous)||
            !hash_equals(self::mac('audit',json_encode($data,JSON_THROW_ON_ERROR)),(string)($entry['mac']??'')))
            throw new RuntimeException('Audit integrity mismatch');
        return $entry;
    }
    // One small locked append. No SQL, usernames, raw payloads, paths or credentials.
    public static function audit(array $s,string $action,string $resource,string $result,array $signals=[],int $bytes=0):bool {
        $f=null;
        try{
            $f=@fopen(self::dir().'/audit-'.gmdate('Y-m-d').'.jsonl','a+b');
            if(!$f||!flock($f,LOCK_EX))throw new RuntimeException();
            $size=fstat($f)['size'];
            $previous='start';
            if($size){
                fseek($f,max(0,$size-4096));
                $tail=stream_get_contents($f);
                if(!str_ends_with($tail,"\n"))throw new RuntimeException();
                $lines=explode("\n",rtrim($tail,"\n"));
                $previous=self::decode(end($lines))['mac'];
            }
            $tenant=self::scope($s);
            $actor=substr(self::mac('actor',$tenant.'|'.($s['billcraft_account_email']??(!empty($s['bc_admin_auth'])?'host-admin':'anonymous'))),0,24);
            $data=['at'=>gmdate('c'),'policy'=>'guardian-1','actor'=>$actor,'tenant'=>$tenant,
                'evidenceType'=>$signals?'policy observation':'operation result',
                'incidentConfirmed'=>false,'assessment'=>self::assessment($resource,$signals),
                'action'=>$action,'resource'=>$resource,'result'=>$result,'signals'=>$signals,
                'responseBytes'=>$bytes,'previous'=>$previous];
            $line=json_encode(['event'=>$data,'mac'=>self::mac('audit',json_encode($data,JSON_THROW_ON_ERROR))],JSON_THROW_ON_ERROR)."\n";
            if(strlen($line)>2048||fwrite($f,$line)!==strlen($line)||!fflush($f))throw new RuntimeException();
            return true;
        }catch(Throwable){error_log('BillCraft defence audit unavailable or invalid');return false;}
        finally{if(is_resource($f))fclose($f);}
    }
    public static function assessment(string $resource,array $signals):array {
        $sequence=array_intersect($signals,['privilege_then_export','settings_then_post','denial_then_sensitive']);
        return [
            'evidence'=>$sequence?'same session sequence':($signals?'policy condition':'operation only'),
            'confidence'=>$signals?'observed condition, intent unknown':'no incident conclusion',
            'impact'=>match($resource){
                'backup','data-export'=>'confidentiality of workspace records',
                'accounting','financial-records'=>'financial accuracy and reconciliation',
                'database'=>'workspace availability and recovery',
                'privileges'=>'access to linked workspace operations',
                'mcp','learning'=>'tool access and model reliability',
                default=>'review the affected component'
            },
            'scope'=>'current actor and resource only','affectedUsers'=>null,
            'falsePositiveRisk'=>'legitimate repeated work is possible'
        ];
    }
    public static function checkLog(string $date,?string $anchor=null):array {
        if(!preg_match('/^\d{4}-\d\d-\d\d$/D',$date))throw new InvalidArgumentException('Invalid day');
        $f=fopen(self::dir().'/audit-'.$date.'.jsonl','rb');
        if(!$f||!flock($f,LOCK_SH))throw new RuntimeException('Log unavailable');
        $prev='start';$count=0;
        try{
            while(($line=fgets($f,4096))!==false){
                if(!str_ends_with($line,"\n"))throw new RuntimeException('Incomplete record');
                $prev=self::decode($line,$prev)['mac'];++$count;
            }
            if($anchor!==null&&!hash_equals($anchor,$prev))throw new RuntimeException('Anchor mismatch');
            return ['events'=>$count,'anchor'=>$prev];
        }finally{fclose($f);}
    }
    public static function files():array {
        $root=dirname(__DIR__).'/';
        $out=[];
        foreach(['*.php','*.html','.htaccess','bill/*.php','bill/*.js','bill/*.css','bill/barcode/*.js','bill/*pretrained.json','bill/.agent-stop','composer.lock','package-lock.json'] as $pattern)
            foreach(glob($root.$pattern) as $file)if(is_file($file)&&!is_link($file))
                $out[str_replace('\\','/',substr($file,strlen($root)))]=hash_file('sha256',$file);
        ksort($out);
        return $out;
    }
    public static function integrity():array {
        try{
            $dir=self::dir();
            $pin=getenv('BILLCRAFT_RELEASE_SHA256');
            if($pin!==false&&$pin!==''){
                $actual=hash('sha256',json_encode(self::files(),JSON_THROW_ON_ERROR));
                return ['status'=>hash_equals($pin,$actual)?'Matches trusted release':'Release fingerprint mismatch','changed'=>[]];
            }
            if(!is_file($dir.'/trusted.json'))return ['status'=>'Awaiting owner approval','changed'=>[]];
            $trusted=json_decode(file_get_contents($dir.'/trusted.json'),true,16,JSON_THROW_ON_ERROR);
            $expected=$trusted['files'];
            if(!hash_equals(self::mac('baseline',json_encode($expected,JSON_THROW_ON_ERROR)),$trusted['signature']))
                throw new RuntimeException();
            $actual=self::files();
            $changed=array_keys(array_diff_assoc($actual,$expected)+array_diff_assoc($expected,$actual));
            return ['status'=>$changed?'Review changes':'Matches trusted release','changed'=>$changed];
        }catch(Throwable){return ['status'=>'Integrity verification unavailable','changed'=>[]];}
    }
    public static function lastCanary():?string{
        try{
            $marker=self::dir().'/canary-hour';
            $value=is_file($marker)?trim((string)file_get_contents($marker,false,null,0,32)):'';
            return preg_match('/^\d{4}-\d\d-\d\d \d\d$/D',$value)?$value.':00 UTC':null;
        }catch(Throwable){return null;}
    }
}
