<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/../bill/HumanAccess.php';
function ensureHuman($ok){if(!$ok)throw new RuntimeException('Failed line '.debug_backtrace()[0]['line']);}
$agent='Mozilla/5.0 Chrome/129.0';
ensureHuman(!HumanAccess::automated(['HTTP_USER_AGENT'=>$agent]));
foreach(['GPTBot','HeadlessChrome','Python-requests/2','Claude-User'] as $name)
    ensureHuman(HumanAccess::automated(['HTTP_USER_AGENT'=>$name]));
$s=[];$t=1700000000;
ensureHuman(!HumanAccess::required($s,[],'portal_status',$agent,$t));
ensureHuman(!HumanAccess::required($s,['billcraft_portal_remember'=>'fixture'],'portal_status',$agent,$t));
$s['billcraft_account_authenticated']=true;
ensureHuman(!HumanAccess::required($s,[],'mcp_call',$agent,$t));
foreach(['captcha_challenge','human_verify','account_logout','session_init'] as $action)
    ensureHuman(!HumanAccess::required($s,[],$action,$agent,$t));
HumanAccess::verified($s,$agent,$t);
for($i=0;$i<30;$i++)ensureHuman(!HumanAccess::required($s,[],'save_invoice',$agent,$t));
ensureHuman(HumanAccess::required($s,[],'save_invoice',$agent,$t));
ensureHuman(HumanAccess::required($s,[],'load_page',$agent,$t+20));
ensureHuman($GLOBALS['bc_pending_security_signals']===['automation_challenge']);
HumanAccess::verified($s,$agent,$t);
ensureHuman(!HumanAccess::required($s,[],'mcp_call',$agent,$t+3599));
ensureHuman(!HumanAccess::required($s,[],'mcp_call',$agent,$t+3600));
ensureHuman(!HumanAccess::required($s,[],'mcp_call',$agent,$t+7200));
HumanAccess::verified($s,$agent,$t);
ensureHuman(HumanAccess::required($s,[],'save_payment','changed',$t+1));
$token=bin2hex(random_bytes(32));
$proof=HumanAccess::receipt(hash('sha256',$token),$agent,$t);
ensureHuman($proof!=='');
$cookies=['billcraft_portal_remember'=>$token,'bc_verified_browser'=>$proof];
$s=[];
foreach(['portal_status','resume_remembered_account','connect_database','mcp_call','save_invoice'] as $action)
    ensureHuman(!HumanAccess::required($s,$cookies,$action,$agent,$t+86400));
ensureHuman($s['bc_human_stamp']['time']===$t);
$s['bc_portal_account_id']=5;
$s['bc_portal_remember_hash']=hash('sha256',$token);


ensureHuman(!HumanAccess::required($s,$cookies,'human_check',$agent,$t+86400));
foreach([['bc_verified_browser'=>$proof.'0'],['billcraft_portal_remember'=>bin2hex(random_bytes(32))]] as $bad){
    $s=[];
    ensureHuman(HumanAccess::required($s,$bad+$cookies,'portal_status',$agent,$t+60));
}
foreach([['changed',$t+60],[$agent,$t-1]] as [$browser,$time]){
    $s=[];
    ensureHuman(HumanAccess::required($s,$cookies,'portal_status',$browser,$time));
}
$s=['bc_defence'=>['pending'=>['until'=>$t+120]]];
ensureHuman(HumanAccess::required($s,$cookies,'export_backup',$agent,$t+10));
$s=[];
HumanAccess::verified($s,$agent,$t);




for($i=0;$i<5;$i++)ensureHuman(!HumanAccess::required($s,$cookies,'save_payment',$agent,$t+$i*12));
$s['bc_defence']['deniedAt']=$t+59;
for($i=0;$i<10;$i++)ensureHuman(!HumanAccess::required($s,$cookies,'save_payment',$agent,$t+60));
ensureHuman(HumanAccess::required($s,$cookies,'save_payment',$agent,$t+60));
ensureHuman(HumanAccess::required($s,$cookies,'portal_status',$agent,$t+80));
$s=[];
foreach (['login','csrf'] as $kind) {
    $s=[];
    HumanAccess::failed($s,$kind,$t);
    ensureHuman(!HumanAccess::required($s,[],'portal_login',$agent,$t+1));
    HumanAccess::failed($s,$kind,$t+2);
    ensureHuman(HumanAccess::required($s,[],'portal_login',$agent,$t+3));
    HumanAccess::verified($s,$agent,$t+4);
    ensureHuman(!HumanAccess::required($s,[],'portal_login',$agent,$t+5));
    ensureHuman(HumanAccess::recent($s,$agent,$t+6));
    ensureHuman(!HumanAccess::recent($s,'different',$t+6));
}
foreach(['portal_login','account_login'] as $action){
    $s=[];
    ensureHuman(!HumanAccess::required($s,[],$action,$agent,$t));
    ensureHuman(empty($s['bc_human_required']));
    HumanAccess::verified($s,$agent,$t);
    ensureHuman(!HumanAccess::required($s,[],$action,$agent,$t+1));
    ensureHuman(!HumanAccess::required($s,[],'account_login',$agent,$t+2));
    ensureHuman(!HumanAccess::required($s,[],'save_invoice',$agent,$t+86400));
    $s=[];
    ensureHuman(!HumanAccess::required($s,$cookies,$action,$agent,$t+86400));
}
$s=[];
HumanAccess::verified($s,$agent,$t);
foreach(['portal_login','portal_reset_password','account_login','human_check','save_invoice'] as $action)
    ensureHuman(!HumanAccess::required($s,[],$action,$agent,$t));
ensureHuman(HumanAccess::required($s,[],'portal_login',$agent,$t));
$s=[];
ensureHuman(!HumanAccess::required($s,$cookies,'portal_status',$agent,$t+30*86400));
foreach(['portal_status','admin_visit','portal_register','account_create','portal_login','account_login','save_invoice'] as $action){
    $s=[];
    ensureHuman(HumanAccess::required($s,[],$action,$agent,$t,true));
    ensureHuman(!HumanAccess::required($s,[],'human_verify',$agent,$t,true));
    HumanAccess::verified($s,$agent,$t);
    ensureHuman(!HumanAccess::required($s,[],$action,$agent,$t+1,true));
    ensureHuman(HumanAccess::required($s,[],$action,$agent,$t+901,true));
}
ensureHuman(is_file(__DIR__.'/../bill/.agent-stop'));
echo "PASS human verification policy, browser binding, limits, expiry and external agent stop\n";
