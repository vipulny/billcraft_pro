<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL'))exit;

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
            if(!$dir || !is_dir($dir))continue;
            if(self::isPublicPath($dir))throw new RuntimeException('Defence storage must be private');
            if(is_file($dir.'/runtime.key') && filesize($dir.'/runtime.key')===32)return $dir;
            $fallback??=$dir;
        }
        if($fallback!==null)return $fallback;
        throw new RuntimeException('Defence storage unavailable');
    }

    /**
     * Ensure private defence directory & runtime key exist for an explicit authenticated Owner action
     * (e.g. migrating/restoring AI onto a fresh server or read-only parent host such as Wasmer).
     */
    public static function ensureForAuthenticatedRestore():string {
        foreach(self::candidatePaths() as $path){
            if(self::isPublicPath($path))continue;
            if(!is_dir($path) && !@mkdir($path,0700,true) && !is_dir($path))continue;
            $realDir=realpath($path);
            if(!$realDir || !is_dir($realDir) || self::isPublicPath($realDir))continue;
            $keyFile=$realDir.'/runtime.key';
            if(is_file($keyFile) && filesize($keyFile)===32)return $realDir;
            $handle=@fopen($keyFile,'xb');
            if($handle){
                try{
                    $bytes=random_bytes(32);
                    if(fwrite($handle,$bytes)===32 && fflush($handle))return $realDir;
                }finally{fclose($handle);}
            }elseif(is_file($keyFile) && filesize($keyFile)===32){
                return $realDir;
            }
        }
        throw new RuntimeException('Defence storage unavailable');
    }

    /**
     * Initialize private defence storage and runtime.key only on a genuine brand-new install.
     * Refuses to replace a missing key if existing defence files or portal security state exist.
     */
    public static function bootstrapFirstInstall(?PDO $portalDb = null): bool {
        if (getenv('BILLCRAFT_AUTO_PROVISION') === '0') {
            return false;
        }
        foreach (self::candidatePaths() as $path) {
            if (self::isPublicPath($path)) {
                continue;
            }
            $keyFile = $path . '/runtime.key';
            if (is_file($keyFile) && filesize($keyFile) === 32) {
                return true;
            }
            if (is_dir($path)) {
                $priorArtifacts = array_merge(
                    glob($path . '/audit-*.jsonl') ?: [],
                    glob($path . '/hold-*.json') ?: [],
                    is_file($path . '/trusted.json') ? [$path . '/trusted.json'] : []
                );
                if ($priorArtifacts !== []) {
                    return false;
                }
            }
            if ($portalDb instanceof PDO) {
                try {
                    $exists = (int)$portalDb->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'ai_security_learning_state'")->fetchColumn();
                    if ($exists > 0 && $portalDb->query("SELECT 1 FROM ai_security_learning_state WHERE id = 'current' LIMIT 1")->fetchColumn()) {
                        return false;
                    }
                } catch (Throwable) {}
            }
            if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
                continue;
            }
            $realDir = realpath($path);
            if (!$realDir || self::isPublicPath($realDir)) {
                continue;
            }
            $handle = @fopen($realDir . '/runtime.key', 'xb');
            if (!$handle) {
                if (is_file($realDir . '/runtime.key') && filesize($realDir . '/runtime.key') === 32) {
                    return true;
                }
                continue;
            }
            try {
                $bytes = random_bytes(32);
                if (fwrite($handle, $bytes) === 32 && fflush($handle)) {
                    return true;
                }
            } finally {
                fclose($handle);
            }
        }
        return false;
    }
    public static function mac(string $purpose,string $value):string {
        $key=@file_get_contents(self::dir().'/runtime.key');
        if(!is_string($key)||strlen($key)!==32)throw new RuntimeException('Runtime key unavailable');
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
