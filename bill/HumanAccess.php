<?php
declare(strict_types=1);
require_once __DIR__.'/DefenceStore.php';

final class HumanAccess
{
    private const TRUST_SECONDS=30*86400;

    // A signed CAPTCHA receipt is never a login credential. Preserve the actual
    // verification time so restoring a tab cannot satisfy Guardian freshness.
    public static function receipt(string $tokenHash,string $agent,int $at):string
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$tokenHash)||$agent==='')return '';
        try{return $at.'.'.DefenceStore::mac('browser-verification-v1',"$at|$tokenHash|$agent");}
        catch(Throwable){return '';}
    }

    public static function remember(array $s,string $tokenHash,bool $secure):void
    {
        $stamp=$s['bc_human_stamp']??[];
        $agent=$_SERVER['HTTP_USER_AGENT']??'';
        $at=(int)($stamp['time']??0);
        if($at<=time()-self::TRUST_SECONDS||$at>time()||($stamp['browser']??'')!==hash('sha256',$agent)
            ||($s['bc_portal_remember_hash']??'')!==$tokenHash||empty($s['bc_portal_account_id']))return;
        $proof=self::receipt($tokenHash,$agent,$at);
        if($proof!=='')setcookie('bc_verified_browser',$proof,['expires'=>$at+self::TRUST_SECONDS,
            'path'=>'/','httponly'=>true,'secure'=>$secure,'samesite'=>'Lax']);
    }

    public static function restore(array &$s,array $cookies,string $agent,int $now):bool
    {
        if(isset($s['bc_human_stamp'])||!empty($s['bc_human_required'])||($s['bc_defence']['pending']['until']??0)>=$now)return false;
        $token=$cookies['billcraft_portal_remember']??null;
        $proof=$cookies['bc_verified_browser']??null;
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)||!is_string($proof)
            ||!preg_match('/^([0-9]{10})\.[a-f0-9]{64}$/D',$proof,$match))return false;
        $at=(int)$match[1];
        $hash=hash('sha256',$token);
        if($now<$at||$now-$at>=self::TRUST_SECONDS||($s['bc_portal_remember_hash']??$hash)!==$hash
            ||!hash_equals(self::receipt($hash,$agent,$at),$proof))return false;
        $s['bc_human_stamp']=['time'=>$at,'browser'=>hash('sha256',$agent),'bound'=>$hash,'nonce'=>bin2hex(random_bytes(12))];
        return true;
    }

    private static function activityRisk(array &$s,string $action,int $now):bool
    {
        if(self::limited($s,'traffic',180,10,$now))return true;
        if(!preg_match('/^(save_|delete_|import_|export_|ai_action_commit)/',$action))return false;
        if(self::limited($s,'edits',30,10,$now))return true;
        // Learn normal active ten-second windows. Only a correlated recent
        // denial can lower the fixed burst limit. Cap each window's influence.
        $profile=$s['bc_activity']??['start'=>$now,'count'=>0,'mean'=>2.0,'windows'=>0];
        if($now-$profile['start']>=10){
            $profile['mean']=.8*$profile['mean']+.2*min(15,$profile['count']);
            $profile['windows']++;
            $profile['start']=$now;
            $profile['count']=0;
        }
        $profile['count']++;
        $s['bc_activity']=$profile;
        return ($s['bc_defence']['deniedAt']??0)>$now-300 && $profile['windows']>=4
            && count($s['bc_human_limits']['edits'])>max(10,4*$profile['mean']);
    }
    public static function automated(array $server):bool
    {
        $agent=(string)($server['HTTP_USER_AGENT']??'');
        return ($server['HTTP_X_BILLCRAFT_AUTOMATION']??'')==='1'
            || preg_match('~(?:headlesschrome|phantomjs|selenium|playwright|puppeteer|webdriver|gptbot|chatgpt-user|claudebot|claude-user|perplexitybot|perplexity-user|googlebot|bingbot|crawler|spider|^curl/|^wget/|python-requests|python-httpx|^go-http-client|^node-fetch)~i',$agent)===1;
    }

    public static function limited(array &$session,string $bucket,int $limit,int $seconds,int $now):bool
    {
        $recent=array_values(array_filter($session['bc_human_limits'][$bucket]??[],
            static fn($t)=>$t>$now-$seconds && $t<=$now));
        if(count($recent)>=$limit)return true;
        $recent[]=$now;
        $session['bc_human_limits'][$bucket]=$recent;
        return false;
    }

    public static function recent(array $session,string $agent,int $now):bool
    {
        $stamp=$session['bc_human_stamp']??[];
        $age=$now-($stamp['time']??0);
        return isset($stamp['browser']) && !isset($stamp['bound']) && $age>=0 && $age<900
            && hash_equals($stamp['browser'],hash('sha256',$agent));
    }

    public static function failed(array &$session,string $reason,int $now):void
    {
        // A typo or one stale tab token is common. Repeated failures require a new proof.
        if(self::limited($session,'failed_'.$reason,1,300,$now))$session['bc_human_required']=true;
    }

    public static function verified(array &$session,string $agent,int $now):void
    {
        $session['bc_human_stamp']=['time'=>$now,'browser'=>hash('sha256',$agent),'nonce'=>bin2hex(random_bytes(12))];
        unset($session['bc_human_limits']['edits'],$session['bc_human_limits']['traffic'],
            $session['bc_human_required'],$session['bc_human_limits']['signins'],
            $session['bc_human_limits']['failed_login'],$session['bc_human_limits']['failed_csrf']);
    }

    public static function required(array &$session,array $cookies,string $action,string $agent,int $now,bool $automation=false):bool
    {
        if(in_array($action,['session_init','captcha_challenge','human_verify','account_logout','portal_logout','portal_cancel_registration'],true))return false;
        self::restore($session,$cookies,$agent,$now);
        $stamp=$session['bc_human_stamp']??[];
        $age=$now-($stamp['time']??0);
        $same=isset($stamp['browser'])&&hash_equals($stamp['browser'],hash('sha256',$agent));
        $recent=self::recent($session,$agent,$now);
        $token=$cookies['billcraft_portal_remember']??null;
        $proof=$cookies['bc_verified_browser']??null;
        $mismatch=isset($stamp['browser'])&&(!$same||$age<0||
            (isset($stamp['bound'])&&is_string($token)&&!hash_equals($stamp['bound'],hash('sha256',$token))));
        // Expired or absent receipts alone are normal on a return visit.
        if(!$stamp&&is_string($token)&&is_string($proof)&&strlen($token)===64){
            $mismatch=!preg_match('/^([0-9]{10})[.][a-f0-9]{64}$/D',$proof,$m)
                ||(int)$m[1]>$now||($now-(int)$m[1]<self::TRUST_SECONDS
                &&!hash_equals(self::receipt(hash('sha256',$token),$agent,(int)$m[1]),$proof));
        }
        $burst=self::activityRisk($session,$action,$now);
        if(in_array($action,['portal_login','account_login','account_create','portal_register','portal_reset_password'],true))
            $burst=self::limited($session,'signins',3,60,$now)||$burst;
        $bot=$automation||self::automated(['HTTP_USER_AGENT'=>$agent]);
        $verify=!empty($session['bc_human_required'])||$burst||$mismatch||($bot&&!$recent)
            ||(!$stamp&&($session['bc_defence']['pending']['until']??0)>=$now);
        if($verify){
            if(!self::limited($session,'notify',1,300,$now))$GLOBALS['bc_pending_security_signals'][]='automation_challenge';
            $session['bc_human_required']=true;
            unset($session['bc_human_stamp']);
        }
        return $verify;
    }
}
