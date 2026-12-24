<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&!defined('BILLCRAFT_INTERNAL'))exit;
require_once __DIR__.'/AiTransferVault.php';
require_once __DIR__.'/DigitalMind.php';

final class TrainingBundle
{
    private static function open(string $path)
    {
        $fp=@fopen($path,'rb');
        if(!$fp||fread($fp,strlen(AiTransferVault::PLAIN_MAGIC))!==AiTransferVault::PLAIN_MAGIC)
            throw new RuntimeException('Missing or invalid pretrained-all-ai.bcai at '.$path);
        return $fp;
    }

    private static function header():array
    {
        $fp=self::open(AiTransferVault::seedPath());
        try{
            $archive=json_decode(AiTransferVault::readPlainFrame($fp),true,512,JSON_THROW_ON_ERROR);
            if(($archive['format']??null)!==2)throw new RuntimeException('Unsupported training release');
            return $archive;
        }finally{fclose($fp);}
    }

    public static function workload():array
    {
        return self::header()['browserLearning']['workload'] ?? [];
    }

    public static function security():array
    {
        return self::header()['security'];
    }

    public static function snapshot():array
    {
        $snapshot=self::header()['snapshot']??null;
        if(!is_array($snapshot)||!DigitalMind::valid($snapshot['mind']['active']??null))
            throw new RuntimeException('Invalid pretrained Digital Mind');
        return $snapshot;
    }

    // Asset frames may be re-chunked by the portal, independently of DEFLATE boundaries.
    private static function scan(array $wanted,?string $root,$copy=null,?string $archive=null):array
    {
        $fp=self::open($archive??AiTransferVault::seedPath());
        $found=[];$total=null;
        try{
            AiTransferVault::readPlainFrame($fp);
            while(($header=AiTransferVault::readPlainFrame($fp))!=='END'){
                $meta=json_decode($header,true,8,JSON_THROW_ON_ERROR);
                if(!is_array($meta)||count($meta)!==6)throw new RuntimeException('Expected BCAI v2 asset metadata');
                [$name,$size,$sha,$length,$digest,$count]=$meta;
                $total??=$count;
                if(!is_string($name)||!preg_match('~^(bill|tools)/[A-Za-z0-9_./-]+$~D',$name)
                    ||str_contains($name,'..')||isset($found[$name])||!is_int($size)||$size<0||$size>268435456
                    ||!is_int($length)||$length<0||$total!==$count)
                    throw new RuntimeException('Invalid training asset');
                $found[$name]=$sha;
                $extract=false;
                foreach($wanted as $prefix)if($name===$prefix||(str_ends_with($prefix,'/')&&str_starts_with($name,$prefix)))$extract=true;
                if($copy)AiTransferVault::writePlainFrame($copy,$header);
                $out=null;
                if($extract&&$root!==null){
                    $path=$root.'/'.$name;
                    if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);
                    $out=fopen($path,'xb');
                    if(!$out)throw new RuntimeException('Training scratch file unavailable');
                    self::$files[]=$path;
                }
                try{
                    $hash=hash_init('sha256');$raw=hash_init('sha256');$stream=null;$written=0;
                    while($length>0){
                        $chunk=AiTransferVault::readRawFrame($fp);
                        $length-=strlen($chunk);
                        hash_update($hash,$chunk);
                        if($copy)AiTransferVault::writeRawFrame($copy,$chunk);
                        if(!$extract)continue;
                        for($pos=0;$pos<strlen($chunk);){
                            $stream??=inflate_init(ZLIB_ENCODING_RAW);
                            $before=inflate_get_read_len($stream);
                            $data=inflate_add($stream,substr($chunk,$pos,8192),ZLIB_SYNC_FLUSH);
                            $used=inflate_get_read_len($stream)-$before;
                            if(!$used||$data===false||($written+=strlen($data))>$size||($out&&fwrite($out,$data)!==strlen($data)))
                                throw new RuntimeException('Damaged training data: '.$name);
                            hash_update($raw,$data);
                            $pos+=$used;
                            if(inflate_get_status($stream)===ZLIB_STREAM_END)$stream=null;
                        }
                    }
                    if($length!==0||!hash_equals($digest,hash_final($hash)))throw new RuntimeException('Asset checksum mismatch: '.$name);
                }finally{if($out)fclose($out);}
                if($extract&&($stream!==null||$written!==$size||!hash_equals($sha,hash_final($raw))))
                    throw new RuntimeException('Invalid extracted training file: '.$name);
            }
            if(count($found)!==$total||fread($fp,1)!=='')throw new RuntimeException('Incomplete AI training archive');
            return $found;
        }finally{fclose($fp);}
    }

    public static function copyAssets($output):int
    {
        return count(self::scan([],null,$output));
    }

    public static function verifyRelease(string $archive):array
    {
        $files=self::scan(['bill/','tools/'],null,null,$archive);
        foreach(['advanced-v1/ai_mind.db','advanced-v2/ai_mind.db','billcraft_training_10mb.db','chat_5mb.jsonl'] as $name)
            if(!isset($files['bill/training/'.$name]))throw new RuntimeException('Incomplete training release: '.$name);
        return $files;
    }

    private static array $files=[];
    private static ?string $root=null;
    public static function workspace(string ...$names):string
    {
        if(PHP_SAPI!=='cli'||!$names)throw new LogicException('CLI training only');
        foreach($names as $name)if(!preg_match('~^(bill|tools)/[a-zA-Z0-9._/-]*$~D',$name)||str_contains($name,'..'))
            throw new InvalidArgumentException('Invalid training selection');
        if(self::$root===null){
            $dir=sys_get_temp_dir().'/bc-training-'.bin2hex(random_bytes(12));
            if(!mkdir($dir,0700))throw new RuntimeException('No private training directory');
            self::$root=$dir;
            register_shutdown_function(static function()use($dir){
                $dirs=[];
                foreach(self::$files as $file){
                    if(is_file($file))unlink($file);
                    for($d=dirname($file);strlen($d)>strlen($dir);$d=dirname($d))$dirs[$d]=true;
                }
                $dirs=array_keys($dirs);
                usort($dirs,static fn($a,$b)=>strlen($b)<=>strlen($a));
                foreach($dirs as $d)rmdir($d);
                rmdir($dir);
            });
        }
        $missing=array_filter($names,static fn($n)=>!file_exists(self::$root.'/'.$n));
        if($missing)self::scan($missing,self::$root);
        foreach($names as $n)if(!file_exists(self::$root.'/'.$n))throw new RuntimeException('Missing archive entry: '.$n);
        return self::$root.'/';
    }

    public static function training(string ...$names):string
    {
        return self::workspace(...array_map(static fn($n)=>'bill/training/'.$n,$names)).'bill/training/';
    }

    // Candidate builds must never silently replace the active release.
    public static function output():string
    {
        if(PHP_SAPI!=='cli')throw new LogicException();
        $dir=dirname(__DIR__,2).'/billcraft-training-build';
        if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('Training output directory unavailable');
        return $dir.'/';
    }
}
