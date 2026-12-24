<?php
require_once __DIR__.'/../bill/McpLoad.php';
$dir=sys_get_temp_dir().'/bc-load-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
    $slots=[];
    for($i=0;$i<8;$i++){
        $f=fopen($dir.'/mcp-active-'.$i.'.lock','c+');
        if(!flock($f,LOCK_EX|LOCK_NB))throw new Exception('Fixture lock failed');
        $slots[]=$f;
    }
    if(McpLoad::enter($dir)!=='saturated')throw new Exception('Missing saturation');
    fclose(array_pop($slots));
    if(McpLoad::enter($dir)!=='busy')throw new Exception('Missing busy signal');
    $held=new ReflectionProperty(McpLoad::class,'slot');
    $held->setValue(null,null);
    while(count($slots)>4)fclose(array_pop($slots));
    if(McpLoad::enter($dir)!=='busy')throw new Exception('Expected busy at four occupied slots');
    $held->setValue(null,null);
    fclose(array_pop($slots));
    if(McpLoad::enter($dir)!=='normal')throw new Exception('Expected normal at three occupied slots');
    $held->setValue(null,null);
    foreach($slots as $slot)fclose($slot);
    if(McpLoad::enter($dir)!=='normal')throw new Exception('Missing recovery');
    echo "Load thresholds OK\n";
}finally{
    (new ReflectionProperty(McpLoad::class,'slot'))->setValue(null,null);
    foreach(glob($dir.'/*.lock') as $file)unlink($file);
    rmdir($dir);
}
