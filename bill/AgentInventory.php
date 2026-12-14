<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL')){http_response_code(403);exit;}

// Metadata only. A new branch cannot grant a tool or change the execution policy.
function agentInventory(): array {
    $source=file_get_contents(__DIR__.'/api.php');
    $routes=[];
    $blueprint=bcMicroAiApiBlueprint();
    $patterns=[
        '~\$action\s*===\s*[\'"]([a-z][a-z0-9_]+)[\'"]~',
        '~in_array\s*\(\s*\$action\s*,\s*\[([^]]+)\]~'
    ];
    foreach($patterns as $index=>$pattern){
        preg_match_all($pattern,$source,$matches,PREG_OFFSET_CAPTURE);
        foreach($matches[1] as [$text,$offset]){
            if($index===1){
                preg_match_all('~[\'"]([a-z][a-z0-9_]+)[\'"]~',$text,$list);
                $names=$list[1];
            }else $names=[$text];
            foreach($names as $name){
                $routes[$name]??=['category'=>$blueprint[$name]['category']??'unclassified',
                    'candidateTool'=>$blueprint[$name]['mcpTool']??null,'firstByte'=>$offset];
                $routes[$name]['firstByte']=min($routes[$name]['firstByte'],$offset);
            }
        }
    }
    ksort($routes);
    $functions=[];
    preg_match_all('~\bfunction\s+([A-Za-z_]\w*)\s*\(([^)]*)\)~',$source,$defs,PREG_SET_ORDER);
    foreach($defs as $def){
        preg_match_all('~\$([A-Za-z_]\w*)~',$def[2],$parameters);
        $functions[$def[1]]=$parameters[1];
    }
    return ['source'=>'bill/api.php','sha256'=>hash('sha256',$source),'generatedAt'=>gmdate('c'),
        'description'=>'Static candidates only. References include guard lists. No execution privileges.',
        'actions'=>$routes,'functionParameters'=>$functions];
}
