<?php
// Exercise the parser before validation and database matching.
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../bill/micro_ai_api.php';
function bcAiCleanProposal(array $proposal): array { return $proposal; }

foreach ([
    'craete bill rohit, bisute *10, oil\*20, satat uttar pradesh',
    'create bill rohit, bisute*10, oil * 20, state uttar pradesh',
    'create bill rohit, bisute x 10, oil × 20, state uttar pradesh',
    'create bill rohit, 10 bisute, 20 oil, state uttar pradesh'
] as $command) {
    $draft = bcChatDraft($command)['proposal'] ?? [];
    $record = $draft['record'] ?? [];
    if (($draft['collection'] ?? '') !== 'invoices' || $record['customer'] !== 'rohit'
        || $record['state'] !== 'uttar pradesh'
        || array_column($record['items'],'name') !== ['bisute','oil']
        || array_column($record['items'],'qty') !== ['10','20']) throw new Exception($command);
}
foreach (['oil*0','oil*-2','oil*'] as $item) {
    if (isset(bcChatDraft('create bill rohit, '.$item)['proposal'])) throw new Exception($item);
}
$cmd='craete bill rohit, bisute *10, oil*20, satat uttar pradesh, mobile ';
foreach (['9876543210','+91 98765-43210','09876543210'] as $mobile) {
    $rec=bcChatDraft($cmd.$mobile)['proposal']['record'] ?? [];
    if (($rec['phone']??'')!=='+919876543210' || $rec['state']!=='uttar pradesh') throw new Exception('Mobile or state lost');
}
foreach (['+9198765432100','123','+91xyz9876543210'] as $invalid) {
    if (isset(bcChatDraft($cmd.$invalid)['proposal'])) throw new Exception('Invalid phone accepted');
}
$retry=bcChatDraft('create bill Rohit, Oil *2 @45, mobile 123, state UP');
if (empty($retry['needPhone']) || $retry['partial']['state']!=='UP'
    || $retry['partial']['items'][0]['rate']!=='45' || isset($retry['partial']['phone'])) throw new Exception('Retry lost draft fields');
$partial=bcChatDraft('create bill Rohit');
if (($partial['partial']['customer']??'')!=='Rohit'||isset($partial['proposal'])) throw new Exception('Incomplete invoice');
foreach (['pay','Pay it','pay karo','भुगतान करो'] as $followUp) {
    if (!bcAiIsPayFollowUp($followUp)) throw new Exception('Payment follow-up not recognized');
}
foreach (['delete it','pay invoice INV-1001','invoice status'] as $unrelated) {
    if (bcAiIsPayFollowUp($unrelated)) throw new Exception('Unrelated command treated as payment');
}
foreach ([
    'expenses'=>'open_expenses','suppliers'=>'open_suppliers','payroll'=>'open_payroll',
    'assets'=>'open_assets','products'=>'open_products','purchases'=>'open_purchases',
    'loans'=>'open_loans','tds'=>'open_tds'
] as $topic=>$action) {
    if (bcAiPaymentModule($topic)!==$action) throw new Exception('Payment module route missing: '.$topic);
}
if (bcAiPaymentTopicFromQuestion('pay salary')!=='payroll'
    ||bcAiPaymentTopicFromQuestion('supplier payable')!=='suppliers'
    ||bcAiPaymentTopicFromQuestion('fixed asset payment')!=='assets') throw new Exception('Module intent was not recognized');
$conversationContext=bcChatConversationContext(['history'=>[
    ['role'=>'assistant','content'=>'Old invoice','context'=>['invoiceId'=>'old-id','invoiceNo'=>'INV-001']],
    ['role'=>'assistant','content'=>'GST result','context'=>['verifiedTopic'=>'gst']]
]]);
if (($conversationContext['verifiedTopic']??'')!=='gst'||isset($conversationContext['invoiceId'])) {
    throw new Exception('Latest conversation context was not selected');
}
$emptyContext=bcChatConversationContext(['history'=>[
    ['role'=>'assistant','content'=>'Old invoice','context'=>['invoiceId'=>'old-id']],
    ['role'=>'assistant','content'=>'Unrelated answer']
]]);
if ($emptyContext) throw new Exception('Stale invoice context was reused');

// Chat vocabulary teaching helpers
$parsedTeach = bcChatParseInlineTeach('labh matlab profit');
if (!$parsedTeach || $parsedTeach['phrase'] !== 'labh' || bcChatCanonicalTarget($parsedTeach['target']) !== 'profit') {
    throw new Exception('Inline "labh matlab profit" parser failed');
}
$parsedHindi = bcChatParseInlineTeach('कमाई का मतलब मुनाफा है');
if (!$parsedHindi || bcChatCanonicalTarget($parsedHindi['target']) !== 'profit') {
    throw new Exception('Hindi inline teach parser failed');
}
echo "Invoice chat parser and contextual follow-ups OK\n";
