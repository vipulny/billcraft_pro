<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../bill/PortalTwoFactor.php';
function checkFactor($condition, $msg) {
    if (!$condition) throw new RuntimeException($msg);
}
$key = '12345678901234567890';
checkFactor(PortalTwoFactor::base32($key)==='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ','Base32');
checkFactor(PortalTwoFactor::step($key,'287082',-1,59)===1,'RFC 6238');
checkFactor(PortalTwoFactor::step($key,'287082',1,60)===null,'Replay');
checkFactor(PortalTwoFactor::step($key,'287082',-1,121)===null,'Expired');
checkFactor(PortalTwoFactor::step($key,'28708',-1,59)===null,'Malformed');
if (!extension_loaded('pdo_sqlite')) {
    echo "TOTP checks passed. Install pdo_sqlite for lifecycle tests.\n";
    exit;
}
$source = file_get_contents(__DIR__.'/../bill/api.php');
foreach (['bcPqDigestAlgo','bcPqDeriveKeys','bcPqSeal','bcPqOpen','bcPortalCheckLock','bcPortalResetLock','bcPortalRecordFailure'] as $name) {
    $start = strpos($source,'function '.$name.'(');
    eval(substr($source,$start,strpos($source,"\n}",$start)+2-$start));
}
function bcPortalDbConfig(){return [];}
function bcPortalPqMasterSecret($config){return 'fixture';}
class FactorFixture extends PDO {
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        $query = str_replace(' FOR UPDATE','',$query);
        if (str_contains($query,'ON DUPLICATE KEY')) {
            $query = str_replace('INSERT INTO','INSERT OR REPLACE INTO',explode('ON DUPLICATE KEY',$query)[0]);
        }
        return parent::prepare($query,$options);
    }
}
$db = new FactorFixture('sqlite::memory:');
$db->exec('CREATE TABLE billcraft_portal_accounts(id,password_hash,is_blocked,email);
CREATE TABLE billcraft_portal_sessions(account_id,token_hash);
CREATE TABLE billcraft_portal_2fa(account_id INTEGER PRIMARY KEY,secret_enc,last_step,recovery);
CREATE TABLE billcraft_portal_rate_limits(scope_key,target_key,failed_attempts,lock_stage,locked_until,PRIMARY KEY(scope_key,target_key))');
$account = ['id'=>1,'password_hash'=>password_hash('example',PASSWORD_DEFAULT)];
$db->prepare("INSERT INTO billcraft_portal_accounts VALUES ('1',?,0,'test@example.test')")->execute([$account['password_hash']]);
$run = fn($op,$code='',$password='example') => PortalTwoFactor::handle($db,$account,$op,
    ['password'=>$password,'factorCode'=>$code,'factorChallenge'=>$code ? 'fixture' : '']);
checkFactor(!$run('status')['enabled'],'Initially disabled');
checkFactor(!$run('start','','bad')['ok'],'Wrong password');
$setup = $run('start');
$raw = bcPqOpen($_SESSION['portal_factor_setup'][2],'fixture','portal-totp-1','pq2.');
checkFactor($setup['secret']===PortalTwoFactor::base32($raw),'Setup');
checkFactor(!$run('enable','bad')['ok'],'Invalid setup');
$mac = hash_hmac('sha1',pack('J',intdiv(time(),30)),$raw,true);
$otp = sprintf('%06d',(unpack('N',substr($mac,ord($mac[19])&15,4))[1]&0x7fffffff)%1000000);
$result = $run('enable',$otp);
checkFactor($result['enabled'] && count($result['codes'])===10,'Enable');
$challenge = $run('login')['factorChallenge'];
checkFactor(PortalTwoFactor::takeChallenge($challenge)===1,'Login challenge');
checkFactor(PortalTwoFactor::takeChallenge($challenge)===null,'Consumed challenge');
$expired = $run('login')['factorChallenge'];
$_SESSION['portal_factor_login'][2] = time()-1;
checkFactor(PortalTwoFactor::takeChallenge($expired)===null,'Expired challenge');
checkFactor(!$run('login',$otp)['ok'],'Enrollment code replay');
[$a,$b] = $result['codes'];
checkFactor($run('login',$a)['ok'] && !$run('login',$a)['ok'],'One-time recovery');
checkFactor(!$run('disable',$b,'bad')['ok'] && $run('status')['enabled'],'Disable reauthentication');
checkFactor(!$run('disable','bad')['ok'],'Disable needs factor');
checkFactor(!$run('disable',$b)['enabled'] && !$run('login')['enabled'],'Disable');
echo "Portal 2FA lifecycle passed\n";
