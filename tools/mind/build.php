<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
ini_set('memory_limit','512M');
error_reporting(E_ALL);
set_error_handler(static function($n,$s,$f,$l){throw new ErrorException($s,0,$n,$f,$l);});
chdir(dirname(__DIR__,2));
require 'bill/micro_ai_api.php';
require 'bill/FifoCosting.php';
require 'bill/FinancialYear.php';
require 'bill/JournalValidator.php';
require_once 'bill/TrainingBundle.php';
const VERSION='advanced-v1';
const BOOK='billcraft_training_10mb.db', CHAT='chat_5mb.jsonl';
define('ROOT',TrainingBundle::training(BOOK,CHAT));
const HASHES=[BOOK=>'aa925c69f8fd600f655e2db1ca90028087d22b9804a6733171db298c46450b9a',CHAT=>'633badbc7ffb1ed40895bd4843e8049eee5ca8b92880f9b4935b053cce93c9e8'];
function ensure($ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function checkFiles(){foreach(HASHES as $name=>$sha)ensure(hash_file('sha256',ROOT.$name)===$sha,"Source digest mismatch $name");}
function js($a):string{return json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
function pretty($a):string{return json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n";}
function emit(string $file,array $row){
    global $streams,$counts,$schema;
    $streams[$file]??=fopen(OUT.$file.'.jsonl','wb');
    $line=js($row)."\n";ensure(fwrite($streams[$file],$line)===strlen($line),'Short write');
    $counts[$file]=($counts[$file]??0)+1;
    foreach($row as $field=>$v){
        $type=is_array($v)?(array_is_list($v)?'array':'object'):match(gettype($v)){'double'=>'number','NULL'=>'null',default=>gettype($v)};
        $schema[$file][$field][$type]=true;
    }
}
function put(string $table,string $key,string $source,string $split,array $row){
    global $db,$stm;
    ensure(in_array($table,TABLES,true),'Unknown table');
    $stm[$table]??=$db->prepare("INSERT INTO $table VALUES (?,?,?,?)");
    $stm[$table]->execute([$key,$source,$split,js($row)]);
}
function example(string $table,string $key,string $source,string $split,array $row){
    $row=['id'=>$key,'origin'=>$source,'split'=>$split]+$row;
    put($table,$key,$source,$split,$row);emit($table,$row);
}
function partition(string $id):string{$v=hexdec(substr(hash('sha256',$id),0,6))%10;return $v<7?'train':($v<9?'validation':'test');}
const TABLES=['command_knowledge','api_knowledge','calculation_knowledge','workflows','reasoning_plans','decision_history','experience_memory','performance_observations','training_feedback','neural_weights','model_checkpoints','knowledge_versions','functions','rules','holdouts','optimization','book_audit'];
checkFiles();
$version=$argv[1]??VERSION;
$target=TrainingBundle::output().$version;
ensure(preg_match('/^advanced-[a-z0-9_-]+$/D',$version)&&!file_exists($target),'Use a fresh advanced-* folder');
define('OUT',TrainingBundle::output().'work-'.bin2hex(random_bytes(5)).'/');
if(!is_dir(OUT))mkdir(OUT);
$streams=$counts=$schema=$stm=[];
$db=new PDO('sqlite:'.OUT.'ai_mind.db');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec("PRAGMA journal_mode=MEMORY; PRAGMA user_version=1; PRAGMA foreign_keys=ON;");
$db->beginTransaction();
foreach(TABLES as $t)$db->exec("CREATE TABLE $t(id TEXT PRIMARY KEY, origin TEXT NOT NULL, split TEXT NOT NULL, payload TEXT NOT NULL CHECK(json_valid(payload))) WITHOUT ROWID; CREATE INDEX {$t}_partition ON $t(split)");
$db->exec("CREATE TABLE command_groups(id TEXT PRIMARY KEY REFERENCES command_knowledge(id),template TEXT NOT NULL,customer TEXT,product TEXT,numeric_group TEXT,invoice TEXT,period TEXT,language TEXT NOT NULL,intent TEXT NOT NULL) WITHOUT ROWID");
require __DIR__.'/books.php';
require __DIR__.'/source.php';
require __DIR__.'/cases.php';
require __DIR__.'/commands.php';
require __DIR__.'/lessons.php';
require __DIR__.'/finish.php';
