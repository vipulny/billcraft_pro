<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../bill/AgentProtocol.php';
putenv('BC_AGENT_ROLE=summary');
function verify(bool $ok):void{if(!$ok) throw new RuntimeException('Agent check failed at '.debug_backtrace()[0]['line']);}
$count=0;
$agent=new AgentProtocol(function($name,$args)use(&$count){
    $count++;
    return (object)['financialYear'=>'FY 2026-27','slices'=>(object)['counts'=>['products'=>12]]];
});
$rpc=fn($method,$params=[])=>json_decode(json_encode(['jsonrpc'=>'2.0','method'=>$method,'id'=>0,'params'=>(object)$params]));
verify(isset($agent->handle($rpc('tools/list'))['error']));
$meta=[AgentProtocol::VERSION_KEY=>AgentProtocol::CURRENT,'io.modelcontextprotocol/clientInfo'=>['name'=>'tests','version'=>'1'],'io.modelcontextprotocol/clientCapabilities'=>(object)[]];
$headers=['HTTP_MCP_PROTOCOL_VERSION'=>AgentProtocol::CURRENT,'HTTP_MCP_METHOD'=>'server/discover'];
$discover=$rpc('server/discover',['_meta'=>$meta]);
verify($agent->handle($discover,$headers)['result']['supportedVersions'][0]===AgentProtocol::CURRENT);
verify($agent->handle($discover,[])['error']['code']===-32020);
verify($agent->handle($rpc('server/discover',['_meta'=>[AgentProtocol::VERSION_KEY=>'unknown']]))['error']['code']===-32022);
$init=$agent->handle($rpc('initialize',['protocolVersion'=>'2025-11-25','clientInfo'=>['name'=>'test','version'=>'1'],'capabilities'=>(object)[]]));
verify($init['result']['protocolVersion']==='2025-11-25');
verify(count($agent->handle($rpc('tools/list'))['result']['tools'])===2);
verify(isset($agent->handle($rpc('resources/read',['uri'=>AgentProtocol::URI]))['result']['contents']));
foreach([['learn.record',[]],['db.search',['query'=>'x']],['calc.split_summary',['slices'=>['bad']]],['calc.split_summary',['slices'=>['counts'],'financialYear'=>'other']]] as [$name,$arguments]){
    verify(isset($agent->handle($rpc('tools/call',compact('name','arguments')))['error']));
}
verify($count===0);
$args=['_meta'=>$meta,'name'=>'calc.split_summary','arguments'=>['slices'=>['counts']]];
$headers['HTTP_MCP_METHOD']='tools/call';
verify($agent->handle($rpc('tools/call',$args),$headers)['error']['code']===-32020);
$headers['HTTP_MCP_NAME']='calc.split_summary';
verify($agent->handle($rpc('tools/call',$args),$headers)['result']['structuredContent']->slices->counts['products']===12);
$args['arguments']['slices']=['gst'];
verify($agent->handle($rpc('tools/call',$args))['result']['isError']===true);
verify($count===2);
putenv('BC_AGENT_INVENTORY=1');
$registry=json_decode($agent->handle($rpc('resources/read',['uri'=>AgentProtocol::INVENTORY]))['result']['contents'][0]['text'],true);
verify(isset($registry['actions']['save_invoice'],$registry['functionParameters']['bcHealthCheck']));
echo count($registry['actions']).' action references, '.count($registry['functionParameters'])." function names\n";
echo "Agent protocol checks passed\n";
