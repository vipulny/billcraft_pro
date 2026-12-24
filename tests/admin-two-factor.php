<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../bill/AdminTwoFactor.php';
$source = file_get_contents(__DIR__.'/../admin.php');
foreach (['bcAdminVerifyCredentials','bcAdminRateKey','bcAdminRateCheck','bcAdminRateFail','bcAdminRateClear'] as $name) {
    if (!preg_match('/^function '.$name.'\(.*?^}/ms',$source,$match)) throw new Exception($name);
    eval($match[0]);
}
function bcAdminEnv(string $key): string { return 'admin-test-key'; }
function assertAdmin($ok, $msg) { if (!$ok) throw new Exception($msg); }
class AdminFactorFixture extends PDO {
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        if (str_contains($query,'ON DUPLICATE KEY')) {
            $query = str_replace('INSERT INTO','INSERT OR REPLACE INTO',explode('ON DUPLICATE KEY',$query)[0]);
        }
        return parent::prepare($query,$options);
    }
    public function query(string $query,?int $fetchMode=null,mixed ...$args): PDOStatement|false {
        return parent::query(str_replace(' FOR UPDATE','',$query));
    }
    public function exec(string $query): int|false {
        return parent::exec(str_replace([' ENGINE=InnoDB','INSERT IGNORE'],['','INSERT OR IGNORE'],$query));
    }
}
$db = new AdminFactorFixture('sqlite::memory:');
$db->exec('CREATE TABLE billcraft_admin_account(id INTEGER PRIMARY KEY,password_hash);
CREATE TABLE billcraft_portal_rate_limits(scope_key,target_key,failed_attempts,lock_stage,locked_until,PRIMARY KEY(scope_key,target_key))');
AdminTwoFactor::install($db);
$account = ['email'=>'admin@example.test','password_hash'=>password_hash('demo',PASSWORD_BCRYPT,['cost'=>4])];
$db->prepare('INSERT INTO billcraft_admin_account VALUES(1,?)')->execute([$account['password_hash']]);
$run = fn($op,$factorCode='',$password='demo') => AdminTwoFactor::handle($db,$account,$op,compact('factorCode','password'));
assertAdmin(!$run('status')['enabled'] && $run('login')['ok'],'Default off');
assertAdmin(!$run('start','','bad')['ok'],'Require admin password');
$setup=$run('start');
$bits='';
foreach(str_split($setup['secret']) as $letter) $bits.=sprintf('%05b',strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',$letter));
$key=implode('',array_map(fn($part)=>chr(bindec($part)),str_split($bits,8)));
$mac=hash_hmac('sha1',pack('J',intdiv(time(),30)),$key,true);
$otp=sprintf('%06d',(unpack('N',substr($mac,ord($mac[19])&15,4))[1]&0x7fffffff)%1000000);
$result=$run('enable',$otp);
assertAdmin($result['enabled'] && count($result['codes'])===10,'Enable with TOTP');
AdminTwoFactor::install($db);
assertAdmin(!$run('disable',$result['codes'][0])['ok'],'Old session');
$_SESSION['admin_factor_revision']=$result['revision'];
assertAdmin(!$run('login')['ok'] && !$run('login',$otp)['ok'],'Require fresh code');
$mac=hash_hmac('sha1',pack('J',intdiv(time(),30)+1),$key,true);
$fresh=sprintf('%06d',(unpack('N',substr($mac,ord($mac[19])&15,4))[1]&0x7fffffff)%1000000);
assertAdmin($run('login',$fresh)['ok'] && !$run('login',$fresh)['ok'],'Authenticator login and replay');
[$a,$b]=$result['codes'];
assertAdmin($run('login',$a)['ok'] && !$run('login',$a)['ok'],'One-time recovery');
assertAdmin(!$run('disable',$b,'incorrect')['ok'],'No disable without password');
assertAdmin($run('disable',$b)['revision']===2 && !$run('status')['enabled'],'Disable with password and recovery');
assertAdmin($run('login')['ok'],'Login after disable');
echo "Admin 2FA checks passed\n";
