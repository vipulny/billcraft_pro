<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../../bill/micro_ai_api.php';

function snapshotMind(PDO $mysql,string $version,string $fy,string $file):void{
    if(!preg_match('/^advanced-[a-z0-9_-]+$/D',$version)||!preg_match('/^\d{4}-\d{2}$/D',$fy))throw new InvalidArgumentException('Expected advanced-* and YYYY-YY');
    $root=realpath(__DIR__.'/../..');
    $dir=realpath(dirname($file));
    if(!$dir||!preg_match('/^[A-Za-z0-9_-]+\.db$/D',basename($file))||str_starts_with(strtolower($dir.DIRECTORY_SEPARATOR),strtolower($root.DIRECTORY_SEPARATOR))||is_link($file))
        throw new RuntimeException('Use a private directory outside htdocs');
    $file=$dir.DIRECTORY_SEPARATOR.basename($file);
    require_once $root.'/bill/TrainingBundle.php';
    $base=TrainingBundle::training($version.'/manifest.json',$version.'/ai_mind.db').$version.'/';
    $manifest=json_decode(file_get_contents($base.'manifest.json'),true,32,JSON_THROW_ON_ERROR);
    $q=$mysql->prepare("SELECT DATABASE() AS book,memory_json FROM billcraft_micro_ai_memory WHERE financial_year=? AND scope_key='global'");
    $q->execute(['FY '.$fy]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('No memory for selected FY');
    $state=json_decode($row['memory_json'],true,128,JSON_THROW_ON_ERROR)['mind']??[];
    $scope=hash('sha256',$mysql->getAttribute(PDO::ATTR_CONNECTION_STATUS).'|'.$row['book'].'|'.$fy);
    if(($state['sourceRevision']??null)!==MindKnowledge::revision()||($state['version']??null)!==DigitalMind::VERSION||empty($state['metrics']['samples']))throw new RuntimeException('No compatible verified learning');
    foreach(['active','previous'] as $slot)if(isset($state[$slot])&&!DigitalMind::valid($state[$slot]))throw new RuntimeException('Invalid model');
    if(!file_exists($file)){
        $source=$base.'ai_mind.db';
        if(hash_file('sha256',$source)!==$manifest['sha256']['ai_mind.db'])throw new RuntimeException('Package hash mismatch');
        $out=fopen($file,'xb');
        if(!$out||stream_copy_to_stream(fopen($source,'rb'),$out)!==filesize($source))throw new RuntimeException('Copy failed');
        fclose($out);
    }
    $dest=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $dest->exec('PRAGMA trusted_schema=OFF; BEGIN IMMEDIATE');
    try{
        $v=$dest->query("SELECT id,json_extract(payload,'$.controller') ctrl FROM knowledge_versions WHERE split='reference'")->fetch(PDO::FETCH_ASSOC);
        if(!$v||$v['id']!==$manifest['revision']||$v['ctrl']!==MindKnowledge::revision())throw new RuntimeException('Rebuild for this controller');
        $old=$dest->query("SELECT payload FROM knowledge_versions WHERE id='live'")->fetchColumn();
        $samples=$state['metrics']['samples'];
        if($old){
            $last=json_decode($old,true,16,JSON_THROW_ON_ERROR);
            if($last['scope']!==$scope||$samples<$last['samples'])throw new RuntimeException('Scope mismatch or older snapshot');
        }
        $record=static function($table,$key,$payload)use($dest){
            $st=$dest->prepare("INSERT OR REPLACE INTO $table VALUES(?,'verified_controller','production',?)");
            $st->execute([$key,json_encode($payload,JSON_THROW_ON_ERROR)]);
        };
        $record('knowledge_versions','live',compact('scope','samples'));
        $record('experience_memory','current',['cases'=>$state['cases'],'graph'=>$state['graph']]);
        $record('performance_observations','live',$state['cases']);
        $record('training_feedback','current',$state['metrics']);
        $record('decision_history','live',['samples'=>$samples,'decision'=>$state['metrics']['decision']??'pending']);
        $dest->exec("DELETE FROM neural_weights WHERE split='production'; DELETE FROM model_checkpoints WHERE split='production'");
        foreach(['active','previous'] as $slot)if(isset($state[$slot]))$record('model_checkpoints',$slot,$state[$slot]);
        if(isset($state['active']))$record('neural_weights','active',array_intersect_key($state['active'],array_flip(['w','v','width','revision'])));
        $dest->exec('COMMIT');
    }catch(Throwable $e){$dest->exec('ROLLBACK');throw $e;}
}
if(realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__){
    $dsn=getenv('BILLCRAFT_MIND_DSN')?:'';
    if($argc!==4||!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Set MySQL DSN and pass version FY private-file.db');
    snapshotMind(new PDO($dsn,getenv('BILLCRAFT_MIND_USER'),getenv('BILLCRAFT_MIND_PASSWORD')),...array_slice($argv,1));
    echo "Snapshot committed\n";
}
