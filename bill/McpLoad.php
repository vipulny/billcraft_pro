<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL'))exit;

final class McpLoad
{
    // One non-blocking slot per active request. PHP releases it even on abort.
    private static $slot=null;
    public static function enter(string $dir):string
    {
        for($i=0;$i<8;$i++){
            $handle=@fopen($dir.'/mcp-active-'.$i.'.lock','c+');
            if(!$handle)return 'unknown';
            if(@flock($handle,LOCK_EX|LOCK_NB,$blocked)){
                self::$slot=$handle;
                return $i>=4?'busy':'normal';
            }
            fclose($handle);
            if(!$blocked)return 'unknown';
        }
        return 'saturated';
    }
    // Shared across PHP workers using this private directory. Never wait for a
    // permit inside PHP. The browser can queue a read without occupying a worker.
    private static $permit=null;
    public static function admit(string $dir,string $action,array $request):bool
    {
        $background=in_array($action,['sync_heartbeat','support_bell_tickets'],true);
        $read=$background || str_starts_with($action,'get_') || in_array($action,[
            'load_page','load_counts','load_record','search_suggestions','dashboard_metrics',
            'dashboard_chart_data','client_list','owner_activity_view','support_client_list',
            'support_owner_list','support_get_ticket','account_profile_photo_get'
        ],true);
        if($action==='mcp_call'||$action==='mcp_batch'){
            $tasks=$action==='mcp_call'?[$request]:($request['tasks']??[]);
            if(!is_array($tasks)||!$tasks)return true;
            foreach($tasks as $task){
                if(!in_array($task['tool']??'',['db.record','db.search','db.paginate','db.report','calc.split_summary','learn.profile'],true))return true;
            }
            $read=true;
        }
        if(!$read)return true;
        $limit=max(4,min(512,(int)(getenv('BILLCRAFT_READ_SLOTS')?:32)));
        $bgLimit=max(1,intdiv($limit,8));
        // Adaptive PI controller integration with deterministic fallback.
        if (class_exists('McpAdaptiveController') || is_file(__DIR__.'/McpAdaptiveController.php')) {
            try {
                require_once __DIR__.'/McpAdaptiveController.php';
                $decision=McpAdaptiveController::decide($dir,$action,$request);
                $limit=max(4,min(512,(int)($decision['readLimit']??$limit)));
                $bgLimit=max(1,min($limit,(int)($decision['bgLimit']??$bgLimit)));
                if ($background && ($decision['decision']??'')==='backpressure') {
                    return false;
                }
            } catch (Throwable) {
                // Deterministic fallback keeps fixed safe limits.
            }
        }
        // Background reads use the bounded adaptive bgLimit pool. Interactive
        // reads may borrow from the full adaptive readLimit pool.
        $pool=$background?$bgLimit:$limit;
        $start=random_int(0,$pool-1);
        for($i=0;$i<min(12,$pool);$i++){
            $index=($start+$i)%$pool;
            $handle=@fopen($dir.'/workspace-read-'.$index.'.lock','c+');
            if(!$handle)return true; // Keep working on hosts without writable locks.
            if(@flock($handle,LOCK_EX|LOCK_NB,$blocked)){
                self::$permit=$handle;
                return true;
            }
            fclose($handle);
            if(!$blocked)return true;
        }
        return false;
    }
}
