<?php
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../bill/mcp-query.php';
function check(bool $ok):void { if (!$ok) throw new Exception('MCP data gate failed'); }
check(bcReportQuestion('top 5 customers by sales')['group']==='customer');
check(bcReportQuestion('monthly sales')['group']==='month');
check(bcReportQuestion('kitne products hai')['metric']==='count');
check(bcReportQuestion('delete customers')===null);
foreach (['save_record','delete_record','save_invoice','delete_invoice','restore_delta_state','mcp_batch','ai_settings_save'] as $action) {
    check(!bcMcpDataGate(['action'=>$action]));
}
check(!bcMcpDataGate(['action'=>'mcp_call','tool'=>'db.execute']));
$task=['tool'=>'db.search','args'=>['collection'=>'products']];
check(bcMcpDataGate(['action'=>'mcp_call']+$task));
check(bcMcpDataGate(['action'=>'mcp_batch','tasks'=>[$task]]));
check(!bcMcpDataGate(['action'=>'mcp_batch','tasks'=>[$task,['tool'=>'learn.record','args'=>[]]]]));
check(!bcMcpDataGate(['action'=>'mcp_batch','tasks'=>array_fill(0,9,$task)]));
check(bcMcpDataGate(['action'=>'get_pnl']));
check(bcMcpDataGate(['action'=>'load_counts']));
check(bcMcpDataGate(['action'=>'search_suggestions']));
check(!bcMcpDataGate(['action'=>'load_record','collection'=>'settings']));
check(!bcMcpDataGate(['action'=>'ai_action_commit','token'=>'invalid']));
check(bcMcpDataGate(['action'=>'ai_action_commit','token'=>str_repeat('a',48)]));
check(bcMcpDataGate(['action'=>'mcp_call','tool'=>'chat.ask','args'=>['question'=>'create bill Rohit']]));
check(!bcMcpDataGate(['action'=>'mcp_call','tool'=>'chat.ask','args'=>['question'=>'pay']]));
check(bcMcpDataGate(['action'=>'mcp_call','tool'=>'chat.ask','args'=>[
    'question'=>'pay',
    'context'=>['invoiceId'=>'invoice-1']
]]));
check(bcMcpDataGate(['action'=>'mcp_call','tool'=>'chat.ask','args'=>[
    'question'=>'pay',
    'context'=>['verifiedTopic'=>'gst']
]]));
check(bcMcpDataGate(['action'=>'mcp_call','tool'=>'chat.ask','args'=>[
    'question'=>'pay',
    'context'=>['verifiedTopic'=>'payroll']
]]));
check(!bcMcpDataGate(['action'=>'mcp_call','tool'=>'chat.ask','args'=>[
    'question'=>'delete it',
    'context'=>['invoiceId'=>'invoice-1']
]]));
echo "Read and append gate OK\n";
