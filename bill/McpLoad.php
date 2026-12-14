<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL'))exit;

final class McpLoad
{
    // One non-blocking slot per active request. PHP releases it even on abort.
    private static $slot=null;
    public static function enter(string $dir):string
    {
        for($i=0;$i<5;$i++){
            $handle=@fopen($dir.'/mcp-active-'.$i.'.lock','c+');
            if(!$handle)return 'unknown';
            if(@flock($handle,LOCK_EX|LOCK_NB,$blocked)){
                self::$slot=$handle;
                return $i>=2?'busy':'normal';
            }
            fclose($handle);
            if(!$blocked)return 'unknown';
        }
        return 'saturated';
    }
}
