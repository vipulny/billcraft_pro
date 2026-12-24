<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
umask(0077);
const MAGIC_DB_BACKUP = "VNGP-SQL-1\n";
function dbPrivateFile(string $path): void {
    if (!is_file($path) || is_link($path) || (fileperms($path)&0077) || !is_readable($path))
        throw new RuntimeException('Use a private readable file with mode 0600.');
}
function dbWrite($out,string $bytes): void {
    for ($offset=0; $offset<strlen($bytes); $offset+=$n) {
        $n=fwrite($out,substr($bytes,$offset));
        if (!$n) throw new RuntimeException('Incomplete backup write.');
    }
}
function dbRead($input,int $size): string {
    $bytes='';
    while (strlen($bytes)<$size) {
        $piece=fread($input,$size-strlen($bytes));
        if ($piece===false || $piece==='') throw new RuntimeException('Truncated backup.');
        $bytes.=$piece;
    }
    return $bytes;
}
function dbVerify($input,string $key,bool $emit): void {
    rewind($input);
    if (dbRead($input,strlen(MAGIC_DB_BACKUP))!==MAGIC_DB_BACKUP) throw new RuntimeException('Unknown backup format.');
    $state=sodium_crypto_secretstream_xchacha20poly1305_init_pull(
        dbRead($input,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES),$key);
    do {
        $size=unpack('N',dbRead($input,4))[1];
        if ($size<17 || $size>65536+17) throw new RuntimeException('Invalid frame.');
        $result=sodium_crypto_secretstream_xchacha20poly1305_pull($state,dbRead($input,$size));
        if ($result===false) throw new RuntimeException('Invalid backup or key.');
        [$plain,$tag]=$result;
        if ($emit) dbWrite(STDOUT,$plain);
    } while ($tag!==SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
    if (fread($input,1)!=='') throw new RuntimeException('Unexpected trailing bytes.');
}
function dbBackup(string $name,string $config,string $path,string $key): void {
    if ($name==='' || $name[0]==='-' || str_contains($name,"\0")) throw new InvalidArgumentException('Invalid database.');
    dbPrivateFile($config);
    $tmp=$path.'.'.bin2hex(random_bytes(12)).'.part';
    $out=fopen($tmp,'x+b');
    if (!$out) throw new RuntimeException('Cannot open output.');
    try {
        $tool=getenv('BILLCRAFT_DUMP_BIN') ?: 'mysqldump';
        $process=proc_open([$tool,'--defaults-file='.realpath($config),'--single-transaction','--quick','--hex-blob',
            '--no-tablespaces','--skip-lock-tables',$name],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
        if (!is_resource($process)) throw new RuntimeException('Dump tool unavailable.');
        try {
            [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            dbWrite($out,MAGIC_DB_BACKUP.$header);
            $total=0;
            while (!feof($pipes[1])) {
                $data=fread($pipes[1],65536);
                if ($data===false) throw new RuntimeException('Dump read failed.');
                if ($data==='') continue;
                $total+=strlen($data);
                $frame=sodium_crypto_secretstream_xchacha20poly1305_push($state,$data);
                dbWrite($out,pack('N',strlen($frame)).$frame);
            }
        } finally {
            fclose($pipes[1]);
            $exit=proc_close($process);
        }
        if ($exit!==0 || !$total) throw new RuntimeException('Dump failed. No backup was published.');
        $end=sodium_crypto_secretstream_xchacha20poly1305_push($state,'','',SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        dbWrite($out,pack('N',strlen($end)).$end);
        if (!fflush($out) || !fsync($out)) throw new RuntimeException('Could not flush backup.');
        dbVerify($out,$key,false);
        if (!link($tmp,$path)) throw new RuntimeException('Cannot publish backup. Use a new filename.');
    } finally {
        fclose($out);
        unlink($tmp);
    }
}
try {
    $command=$argv[1]??'';
    if (!extension_loaded('sodium')) throw new RuntimeException('PHP sodium is required.');
    if ($command==='keygen' && $argc===3) {
        $file=fopen($argv[2],'xb');
        if (!$file) throw new RuntimeException('Use a new path for the key.');
        dbWrite($file,sodium_crypto_secretstream_xchacha20poly1305_keygen());
        fclose($file);
        exit;
    }
    if ($argc<4) throw new RuntimeException('Expected keygen KEY, create KEY FILE DATABASE CONFIG, verify KEY FILE or read KEY FILE');
    dbPrivateFile($argv[2]);
    $key=file_get_contents($argv[2]);
    if (strlen($key)!==32) throw new RuntimeException('Invalid key length.');
    if ($command==='create' && $argc===6) dbBackup($argv[4],$argv[5],$argv[3],$key);
    elseif (in_array($command,['verify','read'],true) && $argc===4) {
        $file=fopen($argv[3],'rb');
        if (!$file || !flock($file,LOCK_SH)) throw new RuntimeException('Backup unavailable.');
        dbVerify($file,$key,false);
        if ($command==='read') dbVerify($file,$key,true);
        fclose($file);
    } else throw new RuntimeException('Unknown command or incorrect argument count.');
    sodium_memzero($key);
    fwrite(STDERR,"Verified backup\n");
} catch(Throwable $error) {
    fwrite(STDERR,$error->getMessage()."\n");
    exit(1);
}
