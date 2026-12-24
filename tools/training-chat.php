<?php
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../bill/TrainingBundle.php';
if (in_array('--workspace',$argv,true)) {
    require_once __DIR__.'/training_data.php';
    $root=bcTrainRoot();
    $name='billcraft_training_10mb.db';
    if (!copy(TrainingBundle::training($name).$name,$root.'/'.$name)) throw new RuntimeException('Training DB unavailable');
    bcBuildText($root);
    readfile($root.'/chat_5mb.jsonl');
    exit;
}
readfile(TrainingBundle::training('chat_5mb.jsonl').'chat_5mb.jsonl');
