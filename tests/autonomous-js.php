<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
?><!doctype html><meta charset="utf-8"><body>RUNNING
<?php
foreach (['billcraft-agent', 'billcraft-mind', 'billcraft-controller', 'billcraft-micro-ai'] as $name) {
    echo '<script>' . file_get_contents(__DIR__ . '/../bill/' . $name . '.js') . "</script>\n";
}
?>
<script>
(async () => {
  const check = (ok, msg) => { if (!ok) throw new Error('FAIL: ' + msg); };

  // 0. Worker onlineTrainStep quality filter & diagnose_worker
  const workerCtx = new Function('self', <?php echo json_encode(file_get_contents(__DIR__ . '/../bill/billcraft-micro-worker.js')); ?> + '\nreturn {self, onlineTrainStep};')({});
  const wRes = workerCtx.onlineTrainStep({ observations: [{ collection: 'products', elapsedMs: 120, pageSize: 25 }, { collection: 'products', elapsedMs: 120, pageSize: 25 }, { collection: 'products', elapsedMs: 120, pageSize: 25 }, { collection: 'products', elapsedMs: 120, pageSize: 25 }, { collection: 'invoices', elapsedMs: 200, pageSize: 15 }] });
  check(wRes.updated === true && wRes.brain.episodesTrained >= 650, 'Worker quality-filtered training failed');
  let workerDiagOut = null;
  workerCtx.self.postMessage = msg => { workerDiagOut = msg; };
  workerCtx.self.onmessage({ data: { id: 9, op: 'diagnose_worker', payload: {} } });
  check(workerDiagOut?.ok === true && workerDiagOut.result?.status === 'healthy', 'Worker diagnose_worker failed');

  // 1. Controller error classification + financial idempotency flag
  const ctrl = BillCraftController({
    context: () => ({ authenticated: true, database: 'demo', account: 'owner', fy: 'FY 2026-27', role: 'admin', revision: 1, currency: 'INR' }),
    send: async () => ({ ok: true }),
    notice: () => {},
    changed: () => {}
  });
  const finErr = ctrl.classifyError({ status: 504, message: 'Timeout' }, 'save_invoice');
  check(finErr.category === 'transient' && finErr.requiresIdempotencyCheck === true && finErr.retryAllowed === false, 'Controller financial idempotency guard failed');
  const permErr = ctrl.classifyError({ status: 403, message: 'Forbidden' }, 'load_counts');
  check(permErr.category === 'permission' && permErr.retryAllowed === false, 'Controller permission classification failed');

  // 2. DigitalMind diagnosis + FY bounds + explanation
  const mind = BillCraftDigitalMind();
  check(mind.fyBounds('FY 2026-27')?.start === '2026-04-01' && mind.fyBounds('FY 2026-27')?.end === '2027-03-31', 'FY bounds mismatch');
  mind.load({
    version: 1,
    sourceRevision: 'rev1',
    rate: 0.2,
    model: { width: 4, revision: 1, w: [[99, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]], v: [[0, 0, 0, 0, 0]] },
    cases: {},
    graph: {},
    metrics: { samples: 10, errors: 0 }
  });
  const mDiag = mind.diagnose();
  check(mDiag.status === 'critical' && mDiag.issues.some(i => i.domain === 'corrupted_memory'), 'Mind self-diagnosis missed corrupted weight');

  // 3. BillCraftMCP Autonomous Intelligence APIs
  const mcp = BillCraftMCP;
  const ai = BillCraftMicroAI;
  const ctx = { authenticated: true, database: 'demo', account: 'owner', fy: 'FY 2026-27', role: 'admin' };
  mcp.setContextProvider(() => ctx);

  let stepCalls = [];
  let failOnce = true;
  mcp.setTransport(async (action, payload) => {
    stepCalls.push(payload.tool);
    if (payload.tool === 'ai.reconcile' && failOnce) {
      failOnce = false;
      throw Object.assign(new Error('Service temporarily unavailable'), { status: 503 });
    }
    if (payload.tool === 'ai.reconcile') {
      return { result: { financialYear: ctx.fy, status: 'reconciled', readOnlyEnforced: true, checks: { pnl_identity: { ok: true } }, anomalies: [] } };
    }
    if (payload.tool === 'ai.diagnose_minds') {
      return { result: { status: 'healthy', issues: [], budget: { securityMode: 'normal' } } };
    }
    if (payload.tool === 'calc.split_summary') {
      return { result: { financialYear: ctx.fy, slices: { gst: { outputGst: 18 } } } };
    }
    return { result: { ok: true } };
  });

  // Goal planning & multi-step checkpoint resume
  const plan = mcp.planGoal('diagnose ai and reconcile books and show gst');
  check(plan.feasible === true && plan.subtaskCount === 4, 'JS goal decomposition failed: ' + plan.subtaskCount);
  const firstExec = await mcp.executePlanWithCheckpoints(plan);
  check(firstExec.ok === false && firstExec.failedStep === 'step_reconcile' && firstExec.error.category === 'transient', 'Expected transient failure at step_reconcile');
  check(firstExec.checkpoint.completed.step_local_diag === true, 'Checkpoint missing completed step_local_diag');
  const resumedExec = await mcp.executePlanWithCheckpoints(plan, firstExec.checkpoint);
  check(resumedExec.ok === true && resumedExec.trace[0].status === 'resumed_from_checkpoint', 'Checkpoint resume failed');

  // Pre-execution decision verification
  const vRead = mcp.verifyDecision({ tool: 'db.search', purpose: 'read' }, ctx);
  check(vRead.approved === true && vRead.path === 'fast_path', 'JS fast_path verification failed');
  const vProtected = mcp.verifyDecision({ tool: 'learn.record', args: { financialFormulas: 'x' } }, ctx);
  check(vProtected.approved === false, 'JS protected field check failed');
  const vNonOwner = mcp.verifyDecision({ tool: 'optimize.auto_heal' }, { ...ctx, role: 'read_write' });
  check(vNonOwner.approved === false, 'JS owner verification failed');

  // Conflict resolution (Guardian non-overridable)
  const conflict = mcp.resolveConflict({ action: 'optimize.auto_heal', heavy: true }, { mode: 'normal', riskScore: 10 }, { decision: 'deny' });
  check(conflict.winner === 'guardian' && conflict.guardianOverridable === false, 'JS Guardian priority failed');

  // Technical self-awareness & adaptive budget & failure isolation
  const caps = mcp.getCapabilities();
  check(caps.humanLikeConsciousness === false && caps.requiresAdminAuth.authorized === true, 'JS capabilities check failed');
  const budget = mcp.adaptiveBudget();
  check(budget.mcpInference.allowed === true, 'JS budget check failed');
  const iso = await mcp.isolateFailure('worker', async () => { throw new Error('Worker crashed'); }, { fallback: true });
  check(iso.ok === false && iso.isolated === true && iso.value.fallback === true, 'JS failure isolation failed');
  check(mcp.getDecisionLog().length >= 3, 'Decision explanation log missing entries');

  // Natural commands: capabilities, reconcile, diagnose ai
  const cmdCap = await ai.executeCommand('capabilities');
  check(cmdCap.data.humanLikeConsciousness === false, 'capabilities command failed');
  const cmdRec = await ai.executeCommand('reconcile');
  check(cmdRec.data.status === 'reconciled', 'reconcile command failed');
  const cmdDiag = await ai.executeCommand('diagnose ai');
  check(cmdDiag.data.status === 'healthy', 'diagnose ai command failed');

  // 4. Chat Print/View Invoice actions and alias learning
  const seenChat = [];
  mcp.setTransport(async (action, payload) => {
    seenChat.push(payload);
    return { result: { answer: 'बिल INV-0012 प्रिंट के लिए खोला जा रहा है।', intent: 'invoice_lookup', invoiceId: 'inv-12', invoiceNo: 'INV-0012', autoAction: 'print_invoice', actions: [{ type: 'print_invoice' }, { type: 'view_invoice' }] } };
  });
  const printReply = await ai.chat('inv-0012 print karo');
  check(printReply.autoAction === 'print_invoice' && printReply.invoiceId === 'inv-12' && printReply.actions.some(a => a.type === 'print_invoice'), 'Direct print_invoice chat reply failed');
  const followPrint = await ai.chat('print karo', { openInvoice: 'INV-0012' });
  check(seenChat.at(-1).args.context.invoiceNo === 'INV-0012' && followPrint.autoAction === 'print_invoice', 'Contextual print follow-up failed');
  const taughtPrint = await ai.chat('yaad rakho chaapna = print');
  check(taughtPrint.text.includes('यह नाम याद रख लिया है') || seenChat.at(-1).args.question === 'print', 'Print alias learning failed');

  // 5. Chat natural "matlab" alias learning (e.g. "labh matlab profit" -> "labh" -> "aaj ka labh batao")
  localStorage.clear();
  mcp.setTransport(async (action, payload) => {
    seenChat.push(payload);
    const q = String(payload?.args?.question || '').toLowerCase();
    if (q.includes('profit')) {
      return { result: { understood: true, intent: 'reasoned_analysis', verifiedTopic: 'profit', answer: 'FY Net Profit: ₹1,250.00.' } };
    }
    return { result: { understood: false, intent: 'clarify', answer: 'Samajh nahi aaya.' } };
  });
  const unmatchedLabh = await ai.chat('labh');
  check(unmatchedLabh.unmatched === 'labh', 'Expected unmatched labh before teaching');
  const taughtLabh = await ai.chat('labh matlab profit');
  check(taughtLabh.text.includes('यह नाम याद रख लिया है') && seenChat.at(-1).args.question === 'profit' && taughtLabh.text.includes('FY Net Profit'), 'Natural "labh matlab profit" learning failed');
  const askLabhAfter = await ai.chat('labh');
  check(seenChat.at(-1).args.question === 'profit' && askLabhAfter.text.includes('FY Net Profit'), 'Learned alias "labh" did not resolve to profit');
  const askDatedLabh = await ai.chat('aaj ka labh batao');
  check(seenChat.at(-1).args.question === 'aaj ka profit batao' && askDatedLabh.text.includes('FY Net Profit'), 'Learned alias in dated query failed');
  const taughtCorrection = await ai.chat('kamaai');
  check(taughtCorrection.unmatched === 'kamaai', 'Expected unmatched kamaai before correction');
  const corrected = await ai.chat('mera matlab munafa hai', { unmatched: taughtCorrection.unmatched });
  check(corrected.text.includes('यह नाम याद रख लिया है') && seenChat.at(-1).args.question === 'profit', 'Follow-up "mera matlab munafa hai" failed');

  // 6. runParallel + dispatchCommand non-deadlock check (75% rebuildTabSummaries regression)
  // Simulate slow/busy server capacity (cap = 2 via X-BillCraft-Load: busy) with concurrency 3.
  const parallelSeen = [];
  const reportItems = Array.from({ length: 22 }, (_, i) => ['Report ' + i, 'dashboard_metrics', { idx: i }]);
  const busyHeaders = new Headers({ 'X-BillCraft-Load': 'busy' });
  await Promise.race([
    mcp.runParallel(reportItems, async ([label, action, options]) => {
      return await mcp.dispatchCommand(action, { financialYear: ctx.fy, ...options }, async () => {
        await mcp.receive(new Response('{"ok":true}', { status: 200, headers: busyHeaders }), action, options, performance.now());
        parallelSeen.push(label);
        return { ok: true };
      }, { read: true, scoped: true });
    }, { concurrency: 3, priority: 'ui' }),
    new Promise((_, reject) => setTimeout(() => reject(new Error('runParallel + dispatchCommand deadlocked (75% stall regression)')), 3000))
  ]);
  check(parallelSeen.length === 22, 'Expected all 22 rebuildTabSummaries items to complete, got ' + parallelSeen.length);

  document.body.textContent = 'PASS autonomous JS intelligence (planning, checkpoints, verification, conflict, diagnosis, recovery, budget, capabilities, isolation)';
})().catch(err => {
  document.body.textContent = 'FAIL ' + (err && err.stack ? err.stack : err);
});
</script>
