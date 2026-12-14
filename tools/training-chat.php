<?php
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../bill/TrainingBundle.php';
readfile(TrainingBundle::training('chat_5mb.jsonl').'chat_5mb.jsonl');
