'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
/**
 * BillCraft Pro — Self-Learning Database-Aware Micro-AI & MCP Orchestrator
 * - Calibrated on synthetic books and multilingual accounting intents
 * - Performs continual online SGD training & autonomous improvement on the base MySQL DB
 * - Classifies Hinglish/English commands via trained Intent Brain and routes via MCP lanes
 */
(function (global) {
  const DEFAULT_CONCURRENCY = 5;
  const MAX_CONCURRENCY = 6;
  const BACKGROUND_DELAY_MS = 240;
  const BASE_DB_IMPROVE_INTERVAL_MS = 90000;
  const LOCAL_MEMORY_PREFIX = 'bc_micro_ai_mem_v3:';

  const BASE_PROFILE = {
    "pretrained": true,
    "modelVersion": "billcraft-micro-ai/4.0",
    "trainedOn": {
      "database": "bill/training/billcraft_training_10mb.db",
      "sizeBytes": 10485760,
      "sizeMB": 10,
      "text": "bill/training/chat_5mb.jsonl",
      "textBytes": 5242880,
      "totalRecords": 22917,
      "totalFieldRows": 216314
    },
    "textModel": {
      "train": 34609,
      "heldOut": 10173,
      "correct": 9883,
      "byLanguage": {
        "hi-Latn": {
          "correct": 2952,
          "total": 3182
        },
        "hi": {
          "correct": 3589,
          "total": 3589
        },
        "en": {
          "correct": 3342,
          "total": 3402
        }
      },
      "classes": 12
    },
    "calibration": {
      "base": "v3",
      "samples": 216,
      "backend": "SQLite read-only",
      "epochs": 8
    },
    "experienceCount": 216,
    "learningLevel": 3,
    "learningLabel": "Tuned",
    "capacityTier": 2,
    "capacityLabel": "Growth",
    "concurrencyLimit": 4,
    "chunkBudgetMs": 350,
    "prefetchDepth": 1,
    "maxBatchTasks": 12,
    "avgMs": 26.234,
    "brain": {
      "epochs": 172,
      "episodesTrained": 648,
      "learningRate": 0.08,
      "latencyWeights": [
        -0.02741,
        0.06816,
        0.01381,
        0.15641
      ],
      "pagePolicyWeights": [
        0.60259,
        -0.08596,
        -0.14468,
        0.13669
      ],
      "lastLoss": 0.00875,
      "intentAccuracyPct": 97.15
    },
    "topCollections": [
      "moves",
      "invoices",
      "bankEntries",
      "payments"
    ],
    "collections": {
      "bankEntries": {
        "rows": 3379,
        "emaMs": 18.305,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 25,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "customers": {
        "rows": 256,
        "emaMs": 2.809,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 35,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "expenses": {
        "rows": 1074,
        "emaMs": 4.82,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 35,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "invoices": {
        "rows": 4529,
        "emaMs": 117.924,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 35,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "moves": {
        "rows": 9572,
        "emaMs": 65.578,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 25,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "payments": {
        "rows": 3379,
        "emaMs": 17.109,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 25,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "products": {
        "rows": 144,
        "emaMs": 2.665,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 35,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "purchases": {
        "rows": 552,
        "emaMs": 6.118,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 35,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      },
      "suppliers": {
        "rows": 32,
        "emaMs": 0.776,
        "samples": 24,
        "accessCount": 0,
        "optimalPageSize": 35,
        "prefetchDepth": 1,
        "prefetchHitRate": 0,
        "optimalChunkSize": 250
      }
    },
    "learningLog": [
      {
        "at": "v4",
        "note": "216 SQLite page timings. Synthetic held-out intent accuracy 97.15%."
      }
    ]
  };

  const CACHEABLE_READ_ACTIONS = new Set([
    'load_page', 'load_record', 'load_counts', 'search_suggestions',
    'dashboard_metrics', 'dashboard_chart_data', 'get_pnl',
    'get_compliance_summary', 'get_gst_summary', 'get_bank_passbook',
    'get_supplier_ledger', 'get_tds_summary', 'get_payroll_summary',
    'get_loan_summary', 'get_expense_summary', 'get_asset_register',
    'get_party_ledger', 'get_stock_valuation', 'get_gstr3b_summary',
    'get_tally_day_book', 'get_tally_trial_balance', 'get_tally_balance_sheet',
    'get_tally_aging_analysis', 'get_tally_ratio_analysis',
    'get_audit_trail', 'owner_activity_view', 'client_list'
  ]);
  const MUTATING_ACTION_REGEX = /^(?:save_|delete_|restore_|recalculate_|create_|close_|switch_|import_|client_save|client_delete|ai_action_commit|ledger_post|ledger_reverse|ledger_lock|ledger_setup|tax_rate_add|pay_expense|toggle_expense_status|employee_other_deduction)/;

  const API_TO_MCP_BLUEPRINT = {
    load_counts: { mcpTool: 'calc.split_summary', category: 'read', batchable: true, directShift: true, minSamples: 2 },
    search_suggestions: { mcpTool: 'db.search', category: 'read', batchable: true, directShift: true, minSamples: 2 },
    load_record: { mcpTool: 'db.record', category: 'read', batchable: true, directShift: true, minSamples: 2 },
    load_page: { mcpTool: 'db.paginate', category: 'read', batchable: true, directShift: false, minSamples: 3 },
    dashboard_metrics: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
    get_pnl: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
    get_gst_summary: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
    get_stock_valuation: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
    get_tds_summary: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
    system_health: { mcpTool: 'optimize.diagnose', category: 'ops', batchable: true, directShift: false, minSamples: 2 },
    ai_chat: { mcpTool: 'chat.ask', category: 'ai', batchable: false, directShift: false, minSamples: 3 }
  };

  const state = {
    liveCounts: {},
    bootedScope: '',
    activeDb: '',
    activeFy: '',
    activeRole: 'read',
    booting: false,
    worker: null,
    workerReady: false,
    workerReqId: 1,
    workerPending: new Map(),
    tools: new Map(),
    diagnosis: null,
    aiProfile: JSON.parse(JSON.stringify(BASE_PROFILE)),
    workerAnalysis: null,
    apiRegistry: Object.create(null),
    apiTransitions: Object.create(null),
    lastApiAction: '',
    lastApiAt: 0,
    readCache: new Map(),
    inflightReads: new Map(),
    batchAssistQueue: [],
    batchAssistTimer: null,
    recentCommandTimes: [],
    presentationCache: new WeakMap(),
    autoHealedScopes: new Set(),
    warmedScopes: new Set(),
    prefetchedKeys: new Set(),
    prefetchTimers: new Map(),
    learningBuffer: [],
    learningFlushTimer: null,
    baseImproveTimer: null,
    baseImproveCycles: 0,
    learningSyncInFlight: false,
    recentLogs: [],
    flowLogs: [],
    managedInsights: [],
    dbEvents: [],
    autoManageAt: 0,
    securityMode: 'normal',
    decisionLog: [],
    isolatedComponents: Object.create(null),
    stats: {
      commandsRouted: 0,
      mcpOutbound: 0,
      mcpInbound: 0,
      parallelRuns: 0,
      workerOps: 0,
      prefetchIssued: 0,
      prefetchHits: 0,
      batchCalls: 0,
      healsRun: 0,
      learningSyncs: 0,
      cacheSaved: 0,
      coalescedSaved: 0,
      mcpAutoRouted: 0,
      apiFallbacks: 0,
      fastPresented: 0,
      sgdEpochs: BASE_PROFILE.brain.epochs,
      activeLanes: 0,
      queuedCritical: 0,
      queuedUi: 0,
      queuedBg: 0
    },
    lanes: { critical: [], ui: [], medium: [], bg: [] },
    activeCount: 0,
    maxConcurrency: DEFAULT_CONCURRENCY,
    maxBatchSize: 12,
    transport: null,
    contextProvider: null
  };

  function getRuntimeContext() {
    if (typeof state.contextProvider === 'function') {
      try {
        const ctx = state.contextProvider() || {};
        return {
          authenticated: Boolean(ctx.authenticated),
          connected: Boolean(ctx.connected),
          account: ctx.account || '',
          database: String(ctx.database || state.activeDb || ''),
          fy: String(ctx.fy || state.activeFy || (typeof global.getActiveFY === 'function' ? global.getActiveFY() : 'FY 2026-27')),
          role: String(ctx.role || global.currentAccountRole || 'admin'),
          loggingOut: Boolean(ctx.loggingOut),
          recalculating: Boolean(ctx.recalculating)
        };
      } catch (_) {}
    }
    return {
      authenticated: Boolean(state.activeDb),
      connected: Boolean(state.activeDb),
      database: String(state.activeDb || ''),
      fy: String(state.activeFy || (typeof global.getActiveFY === 'function' ? global.getActiveFY() : 'FY 2026-27')),
      role: String(global.currentAccountRole || 'admin'),
      loggingOut: false,
      recalculating: false
    };
  }

  function escHtml(v) {
    if (typeof global.esc === 'function') return global.esc(String(v ?? ''));
    return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  function pushLog(kind, label, ms) {
    state.recentLogs.unshift({
      at: new Date().toLocaleTimeString(),
      kind,
      label,
      ms: ms !== undefined ? Math.round(ms) : null
    });
    if (state.recentLogs.length > 22) state.recentLogs.length = 22;
  }

  function pushFlowLog(dir, action, lane, ms, note = '') {
    state.flowLogs.unshift({
      at: new Date().toLocaleTimeString(),
      dir,
      action,
      lane,
      ms: ms !== undefined && ms !== null ? Math.round(ms) : null,
      note
    });
    if (state.flowLogs.length > 24) state.flowLogs.length = 24;
  }

  function scopeKey() {
    const ctx = getRuntimeContext();
    return JSON.stringify([ctx.database,ctx.fy,ctx.role,ctx.account]);
  }

  let settingsQueue=Promise.resolve();
  function canManageAi(){
    const ctx=getRuntimeContext();
    return ctx.authenticated&&!ctx.loggingOut&&ctx.role==='admin';
  }
  function syncPreferences(patch=null){
    const scope=scopeKey(),ctx=getRuntimeContext();
    const valid=()=>scope===scopeKey()&&canManageAi();
    const task=settingsQueue.then(async()=>{
      if(!valid())throw Error('Only the owner can manage AI settings.');
      const reply=await invokeServer(patch?'ai_settings_save':'ai_settings_get',{
        financialYear:ctx.fy,...(patch?{preferences:patch}:{})
      });
      if(!valid()||reply?.financialYear!==ctx.fy)throw Error('Workspace changed. Reopen AI settings.');
      const saved=reply.preferences;
      if(!reply.ok||!saved||(patch&&!Object.hasOwn(saved,Object.keys(patch)[0])))
        throw Error('Database did not confirm AI settings.');
      if(saved.options)savePreferences(saved.options);
      if(saved.mode)setMcpConfig({mode:saved.mode});
    });
    settingsQueue=task.catch(()=>{});
    return task;
  }
  function preferences() {
    try {
      const saved = JSON.parse(localStorage.getItem('bc.micro.options.' + scopeKey()) || '{}');
      return { businessLearning: saved.businessLearning ?? (saved.learning !== false && saved.bookLearning !== false), learning: saved.learning !== false, chatLearning: saved.chatLearning ?? (saved.learning !== false), bookLearning: saved.bookLearning ?? (saved.learning !== false), adaptive: saved.adaptive !== false, prefetch: saved.prefetch === true };
    } catch { return { learning:false, adaptive:false, prefetch:false }; }
  }

  function getMcpConfig() {
    try {
      const saved = JSON.parse(global.localStorage?.getItem('bc.mcp.shift.' + scopeKey()) || '{}');
      const mode = ['observe', 'assist', 'gradual', 'mcp_first'].includes(saved.mode) ? saved.mode : 'assist';
      return {
        assist: saved.assist !== false && mode !== 'observe',
        autoShift: saved.autoShift !== false && (mode === 'gradual' || mode === 'mcp_first'),
        mode,
        readCacheTtlMs: Math.max(500, Math.min(8000, Number(saved.readCacheTtlMs || 2500))),
        batchBurstThreshold: Math.max(1, Math.min(6, Number(saved.batchBurstThreshold || 2)))
      };
    } catch (_) {
      return { assist: true, autoShift: false, mode: 'assist', readCacheTtlMs: 2500, batchBurstThreshold: 2 };
    }
  }

  function setMcpConfig(values = {}) {
    const previous=getMcpConfig();
    const next = { ...previous, ...values };
    if (next.mode === 'observe') {
      next.assist = false;
      next.autoShift = false;
    } else if (next.mode === 'assist') {
      next.assist = true;
      next.autoShift = false;
    } else if (next.mode === 'gradual' || next.mode === 'mcp_first') {
      next.assist = true;
      next.autoShift = true;
    }
    try { global.localStorage?.setItem('bc.mcp.shift.' + scopeKey(), JSON.stringify(next)); } catch (_) {}
    if (!next.assist || next.mode!==previous.mode) invalidateCache(scopeKey());
    return next;
  }

  function savePreferences(values) {
    localStorage.setItem('bc.micro.options.' + scopeKey(), JSON.stringify(values));
    if (!values.businessLearning) business?.stopStudy();
    if (!values.bookLearning) clearTimeout(state.bookTimer);
    if (!values.adaptive) {
      state.readLatency = 0;
      resetDecisions(scopeKey());
    } else if (!values.businessLearning) clearPfSource();
    if (!values.learning) {
      mind?.reset();
      clearTimeout(state.learningFlushTimer);
      state.learningBuffer = [];
    }
    if (!values.prefetch) {
      for (const timer of state.prefetchTimers.values()) clearTimeout(timer);
      state.prefetchTimers.clear();
    }
  }

  function localStorageKey(db, fy) {
    return LOCAL_MEMORY_PREFIX + scopeKey();
  }

  function readLocalMemory(db, fy) {
    try {
      const raw = global.localStorage?.getItem(localStorageKey(db, fy));
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === 'object' ? parsed : null;
    } catch (_) {
      return null;
    }
  }

  function writeLocalMemory(db, fy, snapshot) {
    if (!snapshot) return;
    try {
      global.localStorage?.setItem(localStorageKey(db, fy), JSON.stringify(snapshot));
    } catch (_) {}
  }

  // ─── 1. BACKGROUND WEB WORKER BRIDGE ─────────────────────────────────────
  function initWorker() {
    if (state.worker || typeof Worker !== 'function') return;
    try {
      const worker = new Worker('bill/billcraft-micro-worker.js?v=8');
      worker.onmessage = ev => {
        const msg = ev.data || {};
        const entry = state.workerPending.get(msg.id);
        if (!entry) return;
        state.workerPending.delete(msg.id);
        clearTimeout(entry.timer);
        if (msg.ok) entry.resolve(msg.result);
        else entry.reject(new Error(msg.error || 'Worker task failed'));
      };
      worker.onerror = () => {
        state.workerReady = false;
        for (const [, entry] of state.workerPending) {
          clearTimeout(entry.timer);
          entry.reject(new Error('Micro-AI worker unavailable'));
        }
        state.workerPending.clear();
        try { worker.terminate(); } catch (_) {}
        state.worker = null;
      };
      state.worker = worker;
      offload('ping', {}).then(res => {
        if (res?.ready) state.workerReady = true;
      }).catch(() => { state.workerReady = false; });
    } catch (_) {
      state.worker = null;
      state.workerReady = false;
    }
  }

  // Mirror the worker kernel for small inputs and offline fallback. See parity test.
  const round2 = v => Math.round((Number(v || 0) + Number.EPSILON) * 100) / 100;
  function computeLineItemsSlice(items, interState) {
    const list = Array.isArray(items) ? items : [];
    let taxable = 0, cgst = 0, sgst = 0, igst = 0, cess = 0, total = 0;
    const lines = new Array(list.length);
  
    for (let i = 0; i < list.length; i++) {
      const it = list[i] || {};
      const qty = Math.max(0, Number(it.qty ?? it.quantity ?? 1));
      const rate = Math.max(0, Number(it.rate ?? it.sale ?? it.price ?? 0));
      const discPct = Math.min(100, Math.max(0, Number(it.discount ?? it.disc ?? 0)));
      const gstRate = Math.max(0, Number(it.gst ?? it.gstRate ?? 0));
      const cessRate = Math.max(0, Number(it.cess ?? it.cessRate ?? 0));
  
      const gross = qty * rate;
      const discAmt = gross * (discPct / 100);
      const lineTaxable = round2(gross - discAmt);
      const lineGst = round2(lineTaxable * (gstRate / 100));
      const lineCess = round2(lineTaxable * (cessRate / 100));
      const lineCgst = interState ? 0 : round2(lineGst / 2);
      const lineSgst = interState ? 0 : round2(lineGst - lineCgst);
      const lineIgst = interState ? lineGst : 0;
      const lineTotal = round2(lineTaxable + lineGst + lineCess);
  
      taxable += lineTaxable;
      cgst += lineCgst;
      sgst += lineSgst;
      igst += lineIgst;
      cess += lineCess;
      total += lineTotal;
  
      lines[i] = { index: i, taxable: lineTaxable, gst: lineGst, cgst: lineCgst, sgst: lineSgst, igst: lineIgst, cess: lineCess, total: lineTotal };
    }
  
    return { lines, taxable: round2(taxable), cgst: round2(cgst), sgst: round2(sgst), igst: round2(igst), gst: round2(cgst + sgst + igst), cess: round2(cess), total: round2(total) };
  }

  function offload(op, payload = {}, timeoutMs = 4000) {
    if (op === 'calc_lines' && Array.isArray(payload.items)) {
      const n=payload.items.length;
      if(n<=16) return Promise.resolve(localWorkerFallback(op,payload));
      // Measure one real execution per request in the overlap region. Keep
      // very large jobs off the main thread, even when the worker is busy.
      if(n<=96 && state.workerReady && getRuntimeContext().authenticated && preferences().adaptive && preferences().learning){
        const scope=scopeKey(), band=n<=40?'small':'medium';
        const map=transferCosts(),prefix='preview.'+band+'.';
        const local=map[prefix+'local'],worker=map[prefix+'worker'];
        const useLocal=worker && (!local || (local.ms<4 && local.ms<worker.ms));
        const start=performance.now();
        const task=useLocal?Promise.resolve(localWorkerFallback(op,payload)):postWorker(op,payload,timeoutMs);
        return task.then(result=>{
          const duration=performance.now()-start;
          if(scope===scopeKey() && result?.lines?.length===n && Number.isFinite(result.total) && duration<timeoutMs)
            observe(prefix+(useLocal?'local':'worker'),duration,0);
          return result;
        });
      }
    }
    return postWorker(op,payload,timeoutMs);
  }

  function postWorker(op,payload,timeoutMs){
    if (!state.worker) initWorker();
    if (!state.worker) return Promise.resolve(localWorkerFallback(op, payload));
    const id = state.workerReqId++;
    state.stats.workerOps++;
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        state.workerPending.delete(id);
        resolve(localWorkerFallback(op, payload));
      }, timeoutMs);
      state.workerPending.set(id, { resolve, reject, timer });
      try {
        state.worker.postMessage({ id, op, payload });
      } catch (_) {
        clearTimeout(timer);
        state.workerPending.delete(id);
        resolve(localWorkerFallback(op, payload));
      }
    });
  }

  function localWorkerFallback(op, payload) {
    if (op === 'ping') return { ready: false, fallback: true };
    if (op === 'split_chunks') {
      const list = Array.isArray(payload.items) ? payload.items : [];
      const size = Math.max(1, Number(payload.chunkSize) || 10);
      const chunks = [];
      for (let i = 0; i < list.length; i += size) chunks.push(list.slice(i, i + size));
      return { chunks };
    }
    if (op === 'classify_intent') {
      const t = String(payload?.text || '').toLowerCase();
      if (/heal|optimize|improve|repair|fast/.test(t)) return { intent: 'heal', confidence: 0.9 };
      if (/train|learn|brain|capacity|xp|sikha/.test(t)) return { intent: 'learn', confidence: 0.9 };
      if (/simulate|worker|test|benchmark/.test(t)) return { intent: 'simulate', confidence: 0.9 };
      if (/pnl|profit|munafa|turnover/.test(t)) return { intent: 'pnl', confidence: 0.9 };
      if (/gst|itc|tax/.test(t)) return { intent: 'gst', confidence: 0.9 };
      if (/stock|inventory|maal/.test(t)) return { intent: 'stock', confidence: 0.9 };
      if (/search|find|dhundo/.test(t)) return { intent: 'search', confidence: 0.9 };
      return { intent: 'diagnose', confidence: 0.7 };
    }
    if (op === 'online_train_step') {
      return { updated: false, brain: state.aiProfile?.brain || BASE_PROFILE.brain };
    }
    if (op === 'calc_lines') return computeLineItemsSlice(payload.items, Boolean(payload.interState));
    if (op === 'present_result') {
      const rows = Array.isArray(payload?.records) ? payload.records : [];
      let amountSum = 0, dueSum = 0, settled = 0, unpaid = 0;
      for (let i = 0; i < rows.length; i++) {
        const r = rows[i] || {};
        amountSum += Number(r.total ?? r.grandTotal ?? r.amount ?? 0) || 0;
        dueSum += Number(r.amountDue ?? r.due ?? r.balanceDue ?? 0) || 0;
        const st = String(r.status || r.paymentStatus || '').toLowerCase();
        if (st === 'paid' || st === 'active') settled++;
        else if (st.includes('unpaid') || st.includes('overdue')) unpaid++;
      }
      return { domain: String(payload?.domain || 'general'), count: rows.length, amountSum: Math.round(amountSum * 100) / 100, dueSum: Math.round(dueSum * 100) / 100, settled, unpaid };
    }
    if (op === 'predict_next_actions') {
      return { fromAction: String(payload?.action || ''), predictions: [] };
    }
    if (op === 'record_api_action') {
      return null;
    }
    if (op === 'analyze_telemetry' || op === 'hydrate_memory') {
      return state.workerAnalysis || {
        avgLatencyMs: state.aiProfile?.avgMs || BASE_PROFILE.avgMs,
        cacheHitRatePct: 100,
        experienceCount: state.aiProfile?.experienceCount || BASE_PROFILE.experienceCount,
        learningLevel: state.aiProfile?.learningLevel || BASE_PROFILE.learningLevel,
        learningLabel: state.aiProfile?.learningLabel || BASE_PROFILE.learningLabel,
        capacityTier: state.aiProfile?.capacityTier || BASE_PROFILE.capacityTier,
        capacityLabel: state.aiProfile?.capacityLabel || BASE_PROFILE.capacityLabel,
        recommendedConcurrency: state.aiProfile?.concurrencyLimit || BASE_PROFILE.concurrencyLimit,
        recommendedPageSizes: Object.fromEntries(Object.entries(BASE_PROFILE.collections).map(([k, v]) => [k, v.optimalPageSize])),
        recommendedPrefetchDepths: Object.fromEntries(Object.entries(BASE_PROFILE.collections).map(([k, v]) => [k, v.prefetchDepth])),
        brain: state.aiProfile?.brain || BASE_PROFILE.brain,
        learningLog: BASE_PROFILE.learningLog,
        prefetchEnabled: true
      };
    }
    return null;
  }

  // ─── 2. MULTI-LANE CONCURRENT COMMAND SCHEDULER ──────────────────────────
  function classifyPriority(action, explicitPriority) {
    if (explicitPriority === 'high') return 'ui';
    if (explicitPriority === 'low') return 'bg';
    if (['critical','ui','medium','bg'].includes(explicitPriority)) return explicitPriority;
    const act = String(action || '');
    if (/^(?:save_|delete_|restore_|connect|account_|ai_|calculate_invoice|recalculate_totals_chunk|ledger_)/.test(act)) return 'critical';
    if (/^(?:mcp_discover|search_index_migrate|sync_heartbeat|system_health)/.test(act)) return 'bg';
    if (/^(get_pnl|get_gst_summary|get_stock_valuation|get_tds_summary|dashboard_metrics|report_)/.test(act)) return 'medium';
    return 'ui';
  }

  function updateQueueCounters() {
    state.stats.activeLanes = state.activeCount;
    state.stats.queuedCritical = state.lanes.critical.length;
    state.stats.queuedUi = state.lanes.ui.length;
    state.stats.queuedMedium = state.lanes.medium.length;
    state.stats.queuedBg = state.lanes.bg.length;
  }

  let wakeLanes;
  function pumpLanes() {
    const load=serverLoad();
    const capacity = Math.min(capacityLimit,state.maxConcurrency || DEFAULT_CONCURRENCY,
      load==='saturated'?1:load==='busy'?2:Infinity);
    const cap = state.readLatency > 1200 ? 2 : state.readLatency > 550 ? Math.min(3,capacity) : capacity;
    while (state.activeCount < cap) {
      const allowBg = state.activeCount < Math.max(1, cap - 1);
      const now=Date.now(), lanes=state.lanes;
      const blocked=now<cooldown && preferences().adaptive;
      if(blocked && (lanes.bg.length || lanes.medium.length)){
        clearTimeout(wakeLanes);
        wakeLanes=setTimeout(pumpLanes,cooldown-now);
      }
      const eligible=blocked ? ['critical','ui'] : ['critical','ui','medium',...(allowBg?['bg']:[])];
      const aged=eligible.filter(k=>lanes[k].length && now-lanes[k][0].at>=15000)
        .sort((a,b)=>lanes[a][0].at-lanes[b][0].at);
      const key=aged[0] || eligible.find(k=>lanes[k].length);
      const next=key && lanes[key].shift();
      if (!next) break;
      state.activeCount++;
      updateQueueCounters();
      Promise.resolve()
        .then(() => next.fn())
        .then(next.resolve, next.reject)
        .finally(() => {
          state.activeCount = Math.max(0, state.activeCount - 1);
          updateQueueCounters();
          pumpLanes();
        });
    }
    updateQueueCounters();
  }

  function scheduleLane(priority, fn) {
    const lane = classifyPriority('', priority);
    return new Promise((resolve, reject) => {
      state.lanes[lane].push({ fn, resolve, reject, at:Date.now() });
      updateQueueCounters();
      pumpLanes();
    });
  }

  async function runParallel(items, workerFn, options = {}) {
    const list = Array.isArray(items) ? items : [];
    if (!list.length) return [];
    const concurrency = Math.max(1, Math.min(MAX_CONCURRENCY, Number(options.concurrency) || state.maxConcurrency || 3));
    const priority = options.priority || 'ui';
    state.stats.parallelRuns++;
    const results = new Array(list.length);
    let cursor = 0;

    async function workerLoop() {
      while (cursor < list.length) {
        if (options.signal?.aborted) throw new Error('Parallel batch aborted');
        const idx = cursor++;
        results[idx] = await scheduleLane(priority, () => workerFn(list[idx], idx));
      }
    }

    const workers = Array.from({ length: Math.min(concurrency, list.length) }, () => workerLoop());
    await Promise.all(workers);
    return results;
  }

  // ─── 3. MCP SERVER / TOOL ROUTER ─────────────────────────────────────────
  function setTransport(fn) { state.transport = typeof fn === 'function' ? fn : null; }
  function setContextProvider(fn) { state.contextProvider = typeof fn === 'function' ? fn : null; }

  async function invokeServer(action, payload) {
    if (state.transport) return state.transport(action, payload);
    if (typeof global.mysqlRequest === 'function') return global.mysqlRequest(action, payload);
    throw new Error('BillCraft MCP transport is not initialized.');
  }

  function registerLocalTools() {
    state.tools.set('calc.lines', { local: true, description: 'Compute GST, discounts, and line totals in background Web Worker.', handler: args => offload('calc_lines', args || {}) });
    state.tools.set('calc.summarize_slice', { local: true, description: 'Aggregate loaded register slice totals in background Web Worker.', handler: args => offload('summarize_slice', args || {}) });
    state.tools.set('queue.split_chunks', { local: true, description: 'Split a large item array into adaptive chunks.', handler: args => offload('split_chunks', args || {}) });
  }

  async function callTool(toolName, args = {}, options = {}) {
    const ctx = getRuntimeContext();
    const fy = options.financialYear || ctx.fy;
    const scope = scopeKey();
    const started = performance.now();
    state.stats.commandsRouted++;

    const localTool = state.tools.get(toolName);
    if (localTool?.local) {
      const res = await localTool.handler(args);
      pushLog('worker', toolName, performance.now() - started);
      return res;
    }

    if (!ctx.authenticated) {
      throw new Error('Connect a MySQL database for live DB tools, or use local worker/pretrained tools.');
    }

    const verification = verifyDecision({ tool: toolName, args, purpose: ['optimize.auto_heal','learn.record','calc.recalc_micro_slice','data.manage'].includes(toolName) ? 'maintenance' : 'read' }, ctx);
    if (!verification.approved) {
      throw Object.assign(new Error(verification.failures.join(' ') || 'Decision verification blocked tool.'), {
        status: 403,
        verification,
        errorClassification: classifyError({ status: 403, message: verification.failures.join(' ') }, toolName)
      });
    }

    if (toolName === 'db.paginate_batch' && Array.isArray(args.requests) && args.requests.length) {
      const tasks = args.requests.map((item,index) => ({
        id: typeof item?.key === 'string' ? item.key : String(index),
        tool: 'db.paginate', args: item
      }));
      const rows = await batchCall(tasks, options);
      const failed = rows.find(row => !row.ok);
      if (failed) throw new Error(failed.error || 'Pagination failed.');
      return {pages: Object.fromEntries(rows.map(row => [row.id,row.result]))};
    }
    const priority = classifyPriority(toolName, options.priority ??
      (['optimize.auto_heal','learn.record'].includes(toolName) ? 'bg' : undefined));
    const response = await scheduleLane(priority, () => {
      if (scope !== scopeKey()) throw new Error('Workspace changed.');
      options.beforeSend?.();
      return invokeServer('mcp_call', { financialYear: fy, tool: toolName, args });
    });
    const elapsed = performance.now() - started;
    if (scope !== scopeKey()) throw new Error('Workspace changed.');
    pushLog('mcp', toolName, elapsed);

    if (toolName === 'optimize.diagnose' && response?.result) {
      state.diagnosis = response.result;
      if (response.result.aiProfile) {
        state.aiProfile = response.result.aiProfile;
        await syncWorkerMemory();
      } else {
        await refreshAnalysis();
      }
    } else if (toolName === 'optimize.auto_heal' && response?.result?.diagnosis) {
      state.stats.healsRun++;
      state.diagnosis = response.result.diagnosis;
      if (response.result.diagnosis.aiProfile) {
        state.aiProfile = response.result.diagnosis.aiProfile;
        await syncWorkerMemory();
      } else {
        await refreshAnalysis();
      }
    } else if ((toolName === 'learn.profile' || toolName === 'learn.record') && response?.result && !response.result.learningDeferred) {
      state.aiProfile = response.result;
      await syncWorkerMemory();
    }
    return response?.result ?? response;
  }

  // Persist bounded transport statistics only. No IDs, terms or result rows.
  // Per-book performance samples. Only fixed UI/command identifiers and
  // bounded numeric measurements are retained, never request or response bodies.
  const invoiceMind=global.BillCraftInvoiceLearning?.create();
  const amountMind=global.BillCraftAmountSeed&&global.BillCraftAmountLearning?.create();
  const business=global.BillCraftBusinessLearning?.create(key=>
    getRuntimeContext().authenticated && scopeKey()===key && preferences().businessLearning);
  function studyNotes(rows){
    const columns=rows.filter(r=>r.id.includes('.columns.') && r.rule).slice(0,3);
    return [...columns,...rows.filter(r=>r.id.includes('.study.'))].slice(0,5).map(r=>{
      if(r.id.includes('.columns.')) return r.id.split('.columns.')[1]+' = '+r.rule+' · '+(r.status==='supported'?'जाँच में मेल मिला':'जाँच जारी है')+' ('+r.passed+'/'+r.tests+')';
      const [source,target]=r.id.split('.study.');
      const answer=r.status==='supported'?'जाँच में मेल मिला':r.status==='learning'?'अभी जाँच जारी है':'सूत्र नहीं मिला';
      return source.replace('.relation','')+' में '+target+' कैसे निकलता है? '+(r.rule?r.rule+' · ':'')+answer+' ('+r.passed+'/'+r.tests+')';
    });
  }
  // Back off on explicit server pressure, then probe one extra slot after a
  // successful run. Never resubmit a write or bypass its normal executor.
  let capacityLimit=MAX_CONCURRENCY, successes=0, cooldown=0, policyScope='';
  let healthSamples=[], consecutiveFailures=0;
  const mind=global.BillCraftDigitalMind?.();
  const budget={delay:12000,target:12,spentMs:0,avoidedMs:0};
  function reviewBudget(started){
    budget.spentMs=Math.round(performance.now()-started);
    const expensive=budget.spentMs>budget.avoidedMs;
    budget.delay=expensive?Math.min(90000,budget.delay*2):Math.max(12000,budget.delay/2);
    budget.target=expensive?30:12;
    budget.avoidedMs=0;
  }
  let mindScope='';
  function resetKnowledge(){
    invalidateCache();
    mind?.reset();
    state.loadedProfile=null;
    state.aiProfile=JSON.parse(JSON.stringify(BASE_PROFILE));
    state.workerAnalysis=null;
    state.apiRegistry=Object.create(null);
    state.apiTransitions=Object.create(null);
    routeBackoff.clear();routes.clear();
    state.learningBuffer=[];
    business?.invalidate?.(scopeKey());
    invoiceMind?.invalidate(scopeKey());
    amountMind?.invalidate(scopeKey());
    try {
      global.localStorage.removeItem(localStorageKey());
      global.localStorage.removeItem('bc.transfer.v1.'+scopeKey());
      global.localStorage.removeItem('bc.agent.reports.v1.'+scopeKey());
    }catch{}
    costs={};transferScope='';
    reports?.forgetTimings?.();
    clearPfSource();
    resetDecisions(scopeKey());
  }
  function scopedMind(){
    const ctx=getRuntimeContext();
    if(!mind || !ctx.authenticated || ctx.loggingOut || ctx.role!=='admin' || !preferences().learning) return null;
    if(mindScope!==scopeKey()){mind.reset();mindScope=scopeKey();}
    return mind;
  }
  function collectReceipt(raw){
    try{
      const token=typeof raw==='string'?JSON.parse(raw)?.mind:raw?.mind;
      const engine=token && scopedMind();
      if(!engine) return;
      engine.collect(token);
      const target=Math.max(budget.target,state.readLatency>550?24:12);
      if(!state.learningFlushTimer || engine.pending()===target) scheduleLearningFlush(engine.pending()>=target?800:budget.delay);
    }catch{}
  }
  function agentHealth(){
    const count=healthSamples.length;
    return {until:cooldown,active:activeWork,queued:Object.values(state.lanes).reduce((n,q)=>n+q.length,0),
      learningIntervalMs:budget.delay,lastLearningMs:budget.spentMs,
      browserHeapBytes:performance.memory?.usedJSHeapSize??null,
      samples:count,avgMs:Math.round(healthSamples.reduce((s,x)=>s+x.ms,0)/(count||1)),
      errorRate:healthSamples.filter(x=>!x.ok).length/(count||1),
      timeouts:healthSamples.filter(x=>x.timeout).length,rateLimits:healthSamples.filter(x=>x.status===429).length,
      capacity:Math.min(capacityLimit,state.maxConcurrency),circuit:Date.now()<cooldown?'open':'closed'};
  }
  const reports=global.BillCraftReportAgent?.({
    scope:scopeKey,live:()=>getRuntimeContext().authenticated && !getRuntimeContext().loggingOut,
    health:agentHealth,learning:()=>preferences().learning,adaptive:()=>preferences().adaptive,
    read:async(slices,priority,beforeSend)=>{
      const fy=getRuntimeContext().fy;
      const data=await callTool('calc.split_summary',{slices},{financialYear:fy,priority,beforeSend});
      if(data?.financialYear!==fy || data?.ok===false) throw Error('Unverified report or year mismatch');
      return data;
    }
  });
  let pfSource=null, pfGeneration=0, latestPf=0;
  let decisions={localPf:0,checks:0,withdrawals:0,localLines:0,backoffs:0};
  function resetDecisions(key){
    policyScope=key;
    capacityLimit=MAX_CONCURRENCY;
    successes=cooldown=0;
    healthSamples=[]; consecutiveFailures=0;
    clearPfSource();
    decisions={localPf:0,checks:0,withdrawals:0,localLines:0,backoffs:0};
  }
  function clearPfSource(){
    pfSource=null;
    pfGeneration++;
  }
  let loadHint=null;
  function serverLoad(){
    return loadHint && loadHint.until>Date.now() && loadHint.scope===scopeKey() &&
      preferences().adaptive ? loadHint.level : 'unknown';
  }
  const pendingApi=new Set();
  let apiDelay=null;
  function overloaded(){
    if(serverLoad()==='saturated')return true;
    const scope=scopeKey(),now=Date.now();
    if(apiDelay?.scope===scope&&apiDelay.until>now)return true;
    for(const item of pendingApi)if(item.scope===scope&&now-item.start>=1500)return true;
    return false;
  }
  function serverBusy(){
    return serverLoad()==='busy'||overloaded();
  }
  function pressure(){
    return serverBusy() || Date.now()<cooldown || activeWork>=2 || state.activeCount>=2 ||
      state.recentCommandTimes.filter(t=>Date.now()-t<1000).length>=3 ||
      state.lanes.ui.length+state.lanes.critical.length>=2;
  }
  function enabledForEstimates(){
    const ctx=getRuntimeContext(),prefs=preferences();
    return business && ctx.authenticated && !ctx.loggingOut && !ctx.recalculating &&
      prefs.adaptive && prefs.businessLearning && getMcpConfig().autoShift;
  }
  function capacityFeedback(status,ok,ms,timeout,retryAfter){
    healthSamples.push({status,ok,ms,timeout});
    if(healthSamples.length>64) healthSamples.shift();
    if(!preferences().adaptive) return;
    consecutiveFailures=!ok && (timeout || [408,429,502,503,504].includes(status)) ? consecutiveFailures+1 : 0;
    if([429,503].includes(status) || consecutiveFailures>=3){
      capacityLimit=Math.max(2,Math.floor(Math.min(capacityLimit,state.maxConcurrency)/2));
      cooldown=Math.max(cooldown,Date.now()+Math.max(Math.min(300000,(Number(retryAfter)||0)*1000),Math.min(60000,10000*2**Math.min(3,consecutiveFailures-1))));
      successes=0;
      decisions.backoffs++;
    } else if(ok && Date.now()>=cooldown && capacityLimit<MAX_CONCURRENCY && ++successes>=12){
      capacityLimit++;
      successes=0;
    } else if(!ok) successes=0;
  }
  function pfEstimate(payload,scope){
    const p=payload.preview,source=pfSource;
    const first=getMcpConfig().mode==='mcp_first'&&amountMind;
    if(!source || !p || (!first&&(!pressure()||!business.pfReady(scope))) || !enabledForEstimates() ||
       source.scope!==scope || source.employee!==p.employeeId || payload.financialYear!==getRuntimeContext().fy ||
       source.expires<=Date.now() || !Number.isFinite(p.rate) || p.rate<0 || p.rate>100 ||
       !Number.isSafeInteger(Math.round(source.salary*p.rate))) return null;
    if(source.used>=(first?1:business.auditInterval(scope))) return null; // next normal request audits the decision
    const contribution=amountMind?amountMind.pf(scope,source.salary,p.rate):Math.round(source.salary*p.rate)/100;
    if(contribution===null)return null;
    source.used++;
    decisions.localPf++;
    return {ok:true,monthlySalary:source.salary,rate:p.rate,
      contribution,localEstimate:true};
  }
  function learnPf(scope,payload,result){
    const p=payload.preview;
    clearPfSource();
    if(!enabledForEstimates() || !p?.employeeId || payload.financialYear!==getRuntimeContext().fy ||
       !Number.isFinite(result.monthlySalary) || result.monthlySalary<0 || result.rate!==p.rate) return;
    decisions.checks++;
    if(Math.round(result.monthlySalary*p.rate)/100!==result.contribution){
      decisions.withdrawals++;
      return;
    }
    pfSource={scope,employee:p.employeeId,salary:result.monthlySalary,used:0,expires:Date.now()+30000};
  }
  function estimateChanges(items,place){
    return enabledForEstimates()?business.estimateChanges(scopeKey(),items,place):null;
  }
  function estimateLine(item){
    if(!enabledForEstimates())return null;
    const first=getMcpConfig().mode==='mcp_first';
    if(!first&&!pressure())return null;
    const amount=invoiceMind?invoiceMind.estimate(scopeKey(),item):business.lineEstimate(scopeKey(),item);
    if(amount!==null) decisions.localLines++;
    return amount;
  }
  function decisionReport(){
    if(policyScope!==scopeKey()) resetDecisions(scopeKey());
    return {...decisions,limit:Math.min(state.maxConcurrency,capacityLimit),
      auditInterval:enabledForEstimates()?business.auditInterval(policyScope):0,
      pfReady:Boolean(enabledForEstimates() && business.pfReady(policyScope))};
  }
  function businessReport(){
    return getRuntimeContext().authenticated && business ? business.report(scopeKey()) : [];
  }
  const responseMetrics=new WeakMap();
  let flowScope='', flowTimer, activeWork=0, samples=new Map();
  const tag=v=>typeof v==='string' && /^[a-z][a-zA-Z0-9_.-]{0,70}$/.test(v)?v:'other';
  function saveFlow() {
    clearTimeout(flowTimer);
    flowTimer=null;
    if (!flowScope) return;
    try {
      global.localStorage.setItem('bc.flow.v1.'+flowScope,JSON.stringify({at:Date.now(),data:[...samples]}));
    } catch {}
  }
  function flowBook() {
    const key=scopeKey();
    if (key!==flowScope) {
      if (flowTimer) saveFlow();
      flowScope=key;
      samples=new Map();
      try {
        const saved=JSON.parse(global.localStorage.getItem('bc.flow.v1.'+key));
        if (saved?.at>Date.now()-604800000 && Array.isArray(saved.data)) {
          samples=new Map(saved.data.slice(-160).filter(x=>Array.isArray(x) && typeof x[0]==='string' && x[1]));
        }
      } catch {}
    }
    return samples;
  }
  function noteFlow(view,operation,values) {
    if (!getRuntimeContext().authenticated || !preferences().learning) return;
    const book=flowBook(), id=tag(view)+'/'+operation;
    const prev=book.get(id), row={calls:Math.min(1000000,(Number(prev?.calls)||0)+1)};
    if (prev?.checks) Object.assign(row,{checks:prev.checks,mismatches:prev.mismatches});
    for (const [key,value] of Object.entries(values)) {
      const n=Math.max(0,Math.min(1e9,Number(value)||0));
      if (['checks','mismatches','failed'].includes(key)) {
        row[key]=Math.min(1e9,(Number(prev?.[key])||0)+n);
        continue;
      }
      row[key]=Math.round((prev?.[key]!=null ? prev[key]*0.7+n*0.3 : n)*10)/10;
    }
    book.delete(id);
    book.set(id,row);
    if (book.size>160) book.delete(book.keys().next().value);
    if (!flowTimer) flowTimer=setTimeout(saveFlow,1200);
  }
  function viewPlan(view) {
    const row=getRuntimeContext().authenticated && preferences().adaptive && flowBook().get(tag(view)+'/render');
    // Never reduce a manual selection or size pages based on a single slow frame.
    const busy=row?.calls>=3 && row.rows>=10;
    return {pageCap:busy && row.ms>48 ? 10 : busy && row.ms>24 ? 25 : 50};
  }
  function noteRender(view,ms,root) {
    try {
      if (!root || !getRuntimeContext().authenticated || !preferences().learning) return;
      noteFlow(view,'render',{ms,rows:root.querySelectorAll('tbody tr').length,
        cards:root.querySelectorAll('.stat-card-3d,.metric-card').length,
        charts:root.querySelectorAll('canvas,svg[role="img"],.chart-card').length});
    } catch {}
  }
  // Compare in paise for telemetry only. PHP remains authoritative.
  function checkInvoiceTotals(t) {
    if (!t || !['taxable','cgst','sgst','igst','gst','rawTotal','roundOff','total']
        .every(k=>Number.isFinite(t[k]) && Math.abs(t[k])<1e12)) return {};
    const cents=n=>Math.round(n*100);
    const tax=cents(t.cgst)+cents(t.sgst)+cents(t.igst);
    const raw=cents(t.taxable)+(t.rcm==='Yes'?0:tax);
    const match=tax===cents(t.gst) && raw===cents(t.rawTotal) &&
      raw+cents(t.roundOff)===cents(t.total);
    return {checks:1,mismatches:match?0:1};
  }
  // Only repeat idempotent reads on a transport outage. Remember successful
  // alternate routes briefly, then probe the main endpoint again.
  const routes=new Map();
  const directTools=new Set(['db.record','db.search','db.paginate','calc.split_summary']);
  const nativeReads=new Set(['load_page','dashboard_metrics','get_pnl','get_stock_valuation','get_gst_summary','get_tds_summary']);
  const readCosts=new Map();
  const directory=collection=>['products','customers','suppliers'].includes(collection);
  function eligibleTask(t){
    if(t.tool==='calc.split_summary')return Array.isArray(t.args.slices)&&t.args.slices.length===1&&t.args.slices[0]==='counts';
    return directTools.has(t.tool)&&directory(t.args.collection);
  }
  function basicSupplier(payload){
    const r=payload.record;
    if(payload.collection!=='suppliers'||typeof r?.name!=='string'||!r.name.trim())return false;
    return Object.entries(r).every(([field,value])=>
      field==='name'||(field==='state'&&typeof value==='string')||
      (['phone','email','gstin','pan','tdsSection','udyamNo','address','terms'].includes(field)&&value==='')||
      (field==='msmeAgreedDays'&&value===0)||(field==='msmeWrittenAgreement'&&value==='No')||
      (field==='msmeType'&&value==='Not MSME / Not verified'));
  }
  function accountingCommand(action,payload){
    const map=global.BillCraftAccounting;
    if(!map||!Object.hasOwn(map,action))return null;
    if(action==='load_record'&&['settings','openingBalances','customers','products','suppliers'].includes(payload?.collection))return null;
    return map[action];
  }
  async function learnedRead(key,send,scope,first){
    const health=readCosts.get(key)||{until:0,failures:0,probing:false};
    if(!readCosts.has(key)&&readCosts.size>=96)readCosts.delete(readCosts.keys().next().value);
    readCosts.set(key,health);
    // Keep peak-hour timings separate, but share failures across load changes.
    const busy=serverBusy()||state.readLatency>550;
    const bucket=busy?'peak':'normal';
    if(!health[bucket]||Date.now()-health[bucket].last>300000)
      health[bucket]={calls:0,api:0,mcp:0,last:Date.now()};
    const stats=health[bucket];
    const faster=stats.mcp>0&&stats.mcp<stats.api*.95;
    // Compare on real requests only. Sample the alternate route periodically.
    const prefer=busy&&!stats.api ? stats.calls<3 :
      !stats.mcp ? busy||stats.calls>=3 : stats.calls%12===0?!faster:faster;
    const direct=health.until<=Date.now()&&!health.probing&&(first||prefer);
    const probe=direct&&health.failures>0;
    if(probe)health.probing=true;
    const failed=()=>{
      health.failures=Math.min(4,health.failures+1);
      health.until=Date.now()+30000*2**(health.failures-1);
    };
    const observe=(viaMcp,start)=>{
      if(viaMcp)health.failures=health.until=0;
      const route=viaMcp?'mcp':'api';
      const ms=Math.max(1,performance.now()-start);
      stats[route]=stats[route]?stats[route]*.7+ms*.3:ms;
      stats.calls++;
      stats.last=Date.now();
    };
    const canRetry=()=>scope===scopeKey()&&getRuntimeContext().authenticated&&!getRuntimeContext().loggingOut&&
      getMcpConfig().autoShift&&Date.now()>=cooldown&&(direct||(!first&&preferences().adaptive&&!health.probing&&health.until<=Date.now()));
    const alternate=async()=>{
      if(direct){
        failed();
        state.stats.apiFallbacks++;
        const start=performance.now();
        const reply=await send(false);
        if(reply.ok)observe(false,start);
        return reply;
      }
      // Only idempotent reads and server previews reach this branch.
      health.probing=true;
      const start=performance.now();
      try{
        const reply=await send(true);
        if(reply.ok){
          observe(true,start);
          apiDelay={scope,until:Date.now()+10000};
        }else if([502,503,504].includes(reply.status))failed();
        return reply;
      }catch(error){
        if(['TypeError','TimeoutError'].includes(error.name))failed();
        throw error;
      }finally{health.probing=false;}
    };
    const start=performance.now();
    try{
      const result=await send(direct,direct||first?0:8000);
      if(result.ok){
        observe(direct,start);
      }else if(canRetry()&&[502,503,504].includes(result.status)&&!result.headers?.get('Retry-After')){
        result.body?.cancel().catch(()=>{});
        return alternate();
      }
      return result;
    }catch(error){
      if(canRetry()&&!error.status&&['TypeError','TimeoutError'].includes(error.name)){
        return alternate();
      }
      throw error;
    }finally{
      if(probe)health.probing=false;
    }
  }
  async function dataRequest(action,payload,transport){
    const scope=scopeKey();
    const cfg=getMcpConfig();
    const send=async(direct,...args)=>{
      if(direct||cfg.mode!=='gradual')return transport(direct,...args);
      const item={scope,start:Date.now()};
      pendingApi.add(item);
      try{
        const reply=await transport(false,...args);
        if(reply.ok&&Date.now()-item.start>=1500)apiDelay={scope,until:Date.now()+5000};
        return reply;
      }finally{pendingApi.delete(item);}
    };
    if(!cfg.autoShift||payload?._forceLegacyApi||payload?._csrfRetried)return send(false);
    const tool=payload?.tool;
    const report=action==='mcp_call' && (tool==='db.report' || (tool==='chat.ask' &&
      /^(?:top\s+\d+\s+(?:customers?|suppliers?)|(?:monthly|month wise|महीनेवार)\s+(?:sales|purchases|payments|expenses)|(?:count|kitne|कितने)\s+(?:products|customers|suppliers|invoices|purchases|payments|expenses))(?:\s+(?:by sales|by purchases|hai|hain|हैं))?[?]?$/iu.test(String(payload.args?.question||'').trim())));
    const record=action==='load_record' && ['customers','products','suppliers'].includes(payload.collection);
    const ctx=getRuntimeContext();
    if(!ctx.authenticated || ctx.loggingOut || payload?.financialYear!==ctx.fy) return send(false);
    const first=cfg.mode==='mcp_first';
    // A save has exactly one transport. Never repeat it via a different route.
    if(first&&accountingCommand(action,payload))return send(true,0,'accounting');
    if(!first){
      if(!preferences().adaptive||Date.now()<cooldown)return send(false);
      if(action==='save_company_module_record'&&serverBusy()&&accountingCommand(action,payload)&&basicSupplier(payload))
        return send(true,0,'accounting');
      if(action==='calculate_invoice'&&accountingCommand(action,payload))
        return learnedRead(JSON.stringify([scope,action,payload.invoice?.items?.length>20?'large':'small']),
          (direct,timeout)=>direct?send(true,0,'accounting'):send(false,timeout),scope,false);
      if(report||(nativeReads.has(action)&&(action!=='load_page'||!directory(payload.collection))))return send(false);
    }
    const safeTask=t=>directTools.has(t?.tool)&&t.args&&typeof t.args==='object'&&(first||eligibleTask(t));
    const mapped=(action==='mcp_call'&&safeTask(payload))||
      (action==='mcp_batch'&&Array.isArray(payload.tasks)&&payload.tasks.length>0&&payload.tasks.length<=8&&payload.tasks.every(safeTask));
    if(mapped)return send(true);
    if(nativeReads.has(action)){
      if(!first&&!preferences().adaptive)return send(false);
      return learnedRead(JSON.stringify([scope,action,tag(payload.collection)]),send,scope,first);
    }
    if(first&&(report||record))return send(true);
    // Mutations always use a single route, never a transport retry.
    if(action==='ai_action_preview'||action==='ai_action_commit'||(!first&&tool==='chat.ask')) return send(first);
    if(record&&serverBusy())return learnedRead(JSON.stringify([scope,action,payload.collection]),send,scope,false);
    if(action==='mcp_call' && tool==='chat.ask' && /^(?:please )?(?:add|craete|create|new|make)\s+(?:(?:a|new|ek)\s+)?(?:customer|product|bill|invoice)(?=[\s,:]|$)/i.test(String(payload.args?.question||'').trim())) return send(true);
    if(!(record||report) || !preferences().adaptive) return send(false);
    const family=tool==='db.report' ? ['report',tag(payload.args?.collection),tag(payload.args?.metric),
      tag(payload.args?.group),payload.args?.months?'compare':payload.args?.from?'range':'year'].join('.') : report?'report':payload.collection;
    const key=scope+'|'+family;
    const policy=routes.get(key)||{until:0,wins:0};
    if(policy.until>Date.now()){
      try {
        const response=await send(true);
        if(!response.ok) routes.delete(key);
        return response;
      } catch(error){ routes.delete(key);throw error; }
    }
    let primary;
    try {
      primary=await send(false,8000);
      if(![502,503,504].includes(primary.status) || primary.headers?.get('Retry-After')){
        routes.delete(key);
        return primary;
      }
    } catch(error){
      if(!['TypeError','TimeoutError'].includes(error.name)) throw error;
    }
    if(scope!==scopeKey() || !getRuntimeContext().authenticated) throw Error('Workspace changed.');
    if(primary?.body) primary.body.cancel().catch(()=>{});
    const alternative=await send(true);
    if(alternative.ok && scope===scopeKey()){
      policy.wins=Math.min(5,policy.wins+1);
      policy.until=Date.now()+policy.wins*10000;
      if(routes.size>=64) routes.delete(routes.keys().next().value);
      routes.set(key,policy);
    } else routes.delete(key);
    return alternative;
  }
  async function relay(view,action,payload,execute) {
    const start=performance.now(), scope=scopeKey(), parallel=++activeWork;
    if(policyScope!==scope) resetDecisions(scope);
    const pfRequest=action==='preview_employee_pf' ? ++latestPf : 0;
    const generation=pfGeneration;
    let result,failed=true,status=0,timeout=false,retryAfter=0;
    try {
      result=await execute();
      failed=result?.ok===false;
      status=result?.status;
      return result;
    } catch(error){
      status=error?.status;
      timeout=error?.isTimeout===true || ['AbortError','TimeoutError'].includes(error?.name) || status===408;
      retryAfter=error?.retryAfter;
      throw error;
    } finally {
      activeWork--;
      // Instrumentation must never turn a successful save into a failed request.
      try {
        if (scope===scopeKey() && getRuntimeContext().authenticated) {
          capacityFeedback(status,!failed,performance.now()-start,timeout,retryAfter);
          if(failed && (pfRequest || [401,403].includes(status))) clearPfSource();
          const detail=payload?.fifoIds ? 'fifo' : payload?.calculation?.operation ||
            payload?.collection || (action==='mcp_call' ? payload?.tool : '');
          const operation=tag(action)+(detail ? '.'+tag(detail) : '');
          const meta=responseMetrics.get(result);
          if (!failed && preferences().businessLearning && !/^(account_|portal_|support_|session_|sync_|connect|export_|import_)/.test(action)) {
            if(action==='calculate_invoice'&&payload?.financialYear===getRuntimeContext().fy)
              invoiceMind?.learn(scope,payload.invoice,result);
            if(payload?.financialYear===getRuntimeContext().fy&&meta)amountMind?.learn(scope,action,result);
            business?.learn(scope,action,payload||{},result,meta?.steps);
            if(pfRequest && pfRequest===latestPf && generation===pfGeneration) learnPf(scope,payload,result);
          }
          noteFlow(view,operation,{ms:performance.now()-start,parallel,failed:Number(failed),
            ...(action==='calculate_invoice' && !failed ? checkInvoiceTotals(result?.totals) : {}),
            sqlMs:meta?.sqlMs,serverMs:meta?.serverMs,bytes:meta?.bytes,
            inputs:payload?.invoice?.items?.length || payload?.fifoIds?.length || payload?.tasks?.length,
            rows:result?.records?.length || result?.totals?.lines?.length || result?.rates?.length || result?.results?.length});
        }
      } catch {}
    }
  }
  function flowReport() {
    if (!getRuntimeContext().authenticated) return [];
    return [...flowBook()].reverse().map(([id,stats])=>({id,...stats}));
  }

  const replySizes=new WeakMap();
  const byteBudget=384*1024;
  let transferScope='', costs={};
  function transferCosts() {
    const key=scopeKey();
    if (key!==transferScope) {
      transferScope=key;
      costs={};
      try {
        const saved=JSON.parse(global.localStorage.getItem('bc.transfer.v1.'+key));
        if (saved?.at>Date.now()-7*86400000 && saved.stats && typeof saved.stats==='object') costs=saved.stats;
      } catch {}
    }
    return costs;
  }
  function observe(key,ms,bytes,units=1) {
    if (!preferences().learning || !getRuntimeContext().authenticated || !/^[a-zA-Z_.]{1,60}$/.test(key)) return;
    const map=transferCosts(), old=map[key];
    const scale=key.startsWith('preview.')?1000:1;
    const mean=(prev,next)=>Math.round((prev>0 ? prev*0.65+next*0.35 : next)*scale)/scale;
    map[key]={ms:mean(old?.ms,Math.min(60000,ms/units)),bytes:mean(old?.bytes,bytes/units)};
    if (Object.keys(map).length>64) delete map[Object.keys(map)[0]];
    try { global.localStorage.setItem('bc.transfer.v1.'+transferScope,JSON.stringify({at:Date.now(),stats:map})); } catch {}
  }
  function sliceSize(key,upper,lower=1) {
    const avg=preferences().adaptive && transferCosts()[key];
    if (!avg) return upper;
    return Math.max(lower,Math.min(upper,Math.floor(byteBudget/(avg.bytes||1)),Math.floor(1200/(avg.ms||1))));
  }
  function suggestionDelay(collection,base) {
    if (!preferences().adaptive || !base) return base;
    const ms=transferCosts()['search.'+collection]?.ms;
    return ms ? Math.min(320,Math.max(50,Math.round(base*0.6+ms*0.09))) : base;
  }
  function workerDecode(blob,target) {
    return new Promise((resolve,reject)=>{
      const decoder=new Worker('bill/billcraft-response-worker.js?v=1');
      let root;
      const timer=setTimeout(()=>finish(false),30000);
      function finish(ok) {
        clearTimeout(timer);
        decoder.terminate();
        if (ok) resolve(root);
        else reject(new Error('Could not decode reply off-thread'));
      }
      decoder.onerror=()=>finish(false);
      decoder.onmessageerror=()=>finish(false);
      decoder.onmessage=({data})=>{
        try {
          if (data.failed) return finish(false);
          if (data.done) return finish(true);
          if (Object.hasOwn(data,'root')) root=data.root;
          else {
            let list=root;
            for (const key of data.path) {
              if (!Object.hasOwn(list,key)) return finish(false);
              list=list[key];
            }
            if (!Array.isArray(list)) return finish(false);
            list.push(...data.rows);
          }
          decoder.postMessage({next:true});
        } catch { finish(false); }
      };
      try { decoder.postMessage({blob,target}); } catch { finish(false); }
    });
  }
  // Learn decoding cost independently from network, SQL and authentication.
  // Names are operation/collection identifiers only, never queries or records.
  function deliveryPlan(action,payload={}) {
    const suffix=action==='load_page' ? (payload.fifoIds ? '.fifo' : '.'+payload.collection) : '';
    const key='delivery.'+action+suffix;
    const cost=preferences().adaptive && transferCosts()[key];
    const ms=Number(cost?.ms)||0; // milliseconds per 128 KiB
    return {key,ms,threshold:ms>=12 ? 128*1024 : 256*1024,
      target:ms>=24 ? 32768 : ms>=12 ? 65536 : 98304};
  }

  async function receive(response,action,payload,start) {
    const scope=scopeKey();
    let bytes=Number(response.headers.get('X-BillCraft-JSON-Bytes') || response.headers.get('Content-Length')) || 0;
    const adaptive=preferences().adaptive;
    let result;
    if (adaptive && bytes>=128*1024 && response.ok && typeof response.blob==='function') {
      const plan=deliveryPlan(action,payload);
      const blob=await response.blob();
      bytes=blob.size;
      const useWorker=bytes>=plan.threshold && typeof Worker==='function';
      const then=performance.now();
      if (useWorker) {
        try { result=await workerDecode(blob,plan.target); }
        catch {
          // Reuse the same body even if the worker is blocked. Never replay a write.
          result=JSON.parse(await blob.text());
        }
      } else result=JSON.parse(await blob.text());
      if (result?.ok && scope===scopeKey()) {
        observe(plan.key,performance.now()-then,bytes,Math.max(1,bytes/131072));
      }
    } else result=await response.json();
    if (result?.ok && scope===scopeKey()) {
      const ms=performance.now()-start;
      replySizes.set(result,bytes);
      if (action==='search_suggestions') observe('search.'+payload.collection,ms,bytes);
      if (action==='load_page' && !payload.fifoIds && result.records?.length) {
        observe('rows.'+payload.collection,ms,bytes,result.records.length);
      }
    }
    return result;
  }

  // IDs are independent reads. No record saves or invoice calculations are split.
  async function readRates(ids,fetchSlice,current) {
    const scope=scopeKey(),rates=[];
    for (let i=0;i<ids.length;) {
      if (!current() || scope!==scopeKey()) throw new Error('Product page changed.');
      const block=ids.slice(i,i+(preferences().adaptive ? sliceSize('fifo',64,16) : ids.length));
      const start=performance.now();
      const result=await fetchSlice(block);
      if (!current() || scope!==scopeKey()) throw new Error('Product page changed.');
      if (!Array.isArray(result?.rates)) throw new Error('Invalid product rates.');
      observe('fifo',performance.now()-start,replySizes.get(result)||0,block.length);
      rates.push(...result.rates);
      i+=block.length;
    }
    return {rates};
  }

  async function batchCall(tasks, options = {}, inLane = false) {
    const list = Array.isArray(tasks) ? tasks : [];
    if (!list.length) return [];
    const ctx = getRuntimeContext();
    if (!ctx.authenticated) {
      return runParallel(list, async t => {
        const local = state.tools.get(t.tool);
        if (local?.local) return { id: t.id, tool: t.tool, ok: true, result: await local.handler(t.args || {}) };
        return { id: t.id, tool: t.tool, ok: false, error: 'Offline pre-trained mode (no MySQL connection)' };
      }, { concurrency: state.maxConcurrency, priority: 'ui' });
    }

    const fy = options.financialYear || ctx.fy;
    const priority = options.priority || 'ui';
    state.stats.batchCalls++;
    state.stats.commandsRouted += list.length;

    const scope=scopeKey(),started=performance.now();
    const safe=list.every(t=>['db.paginate','db.search','db.record','calc.split_summary'].includes(t?.tool));
    if (!safe && list.length>8) throw new Error('Only independent read batches can be split.');
    const group=safe && list.every(t=>t.tool===list[0].tool) ? 'batch.'+list[0].tool : 'batch.mixed';
    const flat=[];
    // The previous implementation scheduled twice and could wait on its own lane.
    while (flat.length<list.length) {
      const offset=flat.length;
      const tasks=[];
      let size=0;
      const max=safe?sliceSize(group,8):8;
      for (const item of list.slice(offset,offset+max)) {
        const task={...item,id:item.id??String(offset+tasks.length)};
        const cost=JSON.stringify(task).length*3;
        if (safe && tasks.length && size+cost>65536) break;
        tasks.push(task);
        size+=cost;
      }
      const send=()=>{
        if (scope!==scopeKey() || options.signal?.aborted) throw new Error('Batch cancelled.');
        return invokeServer('mcp_batch',{financialYear:fy,tasks,...(safe && preferences().adaptive?{boundedReads:true}:{})});
      };
      // Coalesced reads already own their queue slots.
      const part=await (inLane ? send() : scheduleLane(priority,send));
      if (scope!==scopeKey() || options.signal?.aborted) throw new Error('Batch cancelled.');
      const rows=part?.results;
      if (!Array.isArray(rows) || !rows.length || rows.length>tasks.length ||
        (rows.length!==tasks.length && (!safe || part.more!==true))) throw new Error('Incomplete MCP response.');
      if (rows.some((row,i)=>String(row.id)!==String(tasks[i].id))) throw new Error('Mismatched MCP response.');
      if (safe) observe(group,Number(part.elapsedMs)||0,replySizes.get(part)||0,rows.length);
      flat.push(...rows);
      if (safe && options.onChunk) await options.onChunk(rows,flat.length,list.length);
    }
    pushLog('batch',list.length+' MCP tasks',performance.now()-started);
    return flat;
  }

  function stableKey(value) {
    if (value === null || typeof value !== 'object') return JSON.stringify(value);
    if (Array.isArray(value)) return '[' + value.map(stableKey).join(',') + ']';
    const keys = Object.keys(value).filter(k => !k.startsWith('_')).sort();
    return '{' + keys.map(k => JSON.stringify(k) + ':' + stableKey(value[k])).join(',') + '}';
  }

  function cloneSafe(value) {
    if (value === null || typeof value !== 'object') return value;
    try {
      if (typeof structuredClone === 'function') return structuredClone(value);
    } catch (_) {}
    try { return JSON.parse(JSON.stringify(value)); } catch (_) { return value; }
  }

  function invalidateCache(targetScope = null) {
    clearPfSource();
    if (!targetScope) {
      state.readCache.clear();
      state.inflightReads.clear();
      return;
    }
    const prefix = String(targetScope) + '|';
    for (const key of state.inflightReads.keys()) {
      if (key.startsWith(prefix)) state.inflightReads.delete(key);
    }
    for (const key of state.readCache.keys()) {
      if (key.startsWith(prefix)) state.readCache.delete(key);
    }
  }

  function trimReadCache() {
    const now = Date.now();
    for (const [k, entry] of state.readCache.entries()) {
      if (!entry || entry.expiresAt <= now) state.readCache.delete(k);
    }
    while (state.readCache.size > 60) {
      const oldest = state.readCache.keys().next().value;
      if (oldest === undefined) break;
      state.readCache.delete(oldest);
    }
  }

  function getApiActionStats(action) {
    const profAction = state.aiProfile?.apiActions?.[action];
    const localAction = state.apiRegistry[action];
    if (!localAction) return profAction || null;
    if (!profAction) return localAction;
    return Number(localAction.calls || 0) >= Number(profAction.calls || 0) ? localAction : profAction;
  }

  function observeApiAction(obs = {}) {
    const act = String(obs.action || '').replace(/[^A-Za-z0-9_.:-]/g, '').slice(0, 64);
    if (!act) return;
    const ctx = getRuntimeContext();
    const bp = API_TO_MCP_BLUEPRINT[act] || null;
    const now = Date.now();
    const prevAction = (state.lastApiAction && (now - state.lastApiAt) < 120000 && state.lastApiAction !== act)
      ? state.lastApiAction
      : '';
    state.lastApiAction = act;
    state.lastApiAt = now;

    if (!preferences().learning || !ctx.authenticated) return;

    const routedVia = String(obs.routedVia || 'api');
    const ms = Math.max(0, Number(obs.elapsedMs || 0));
    const cur = state.apiRegistry[act] || {
      action: act,
      category: bp?.category || (MUTATING_ACTION_REGEX.test(act) ? 'write' : 'read'),
      readOnly: bp ? bp.category !== 'write' : !MUTATING_ACTION_REGEX.test(act),
      mcpTool: bp?.mcpTool || null,
      calls: 0,
      emaMs: ms,
      emaServerMs: 0,
      emaSqlMs: 0,
      emaQueries: 0,
      emaBytes: 0,
      errorCount: 0,
      slowCount: 0,
      cacheHits: 0,
      coalescedHits: 0,
      mcpRoutedCalls: 0,
      assistedCalls: 0,
      readinessScore: 0
    };
    const blend = (p, n) => n > 0 ? Math.round((p > 0 ? p * 0.7 + n * 0.3 : n) * 100) / 100 : Math.round((p || 0) * 100) / 100;
    cur.calls++;
    if (ms > 0) cur.emaMs = blend(cur.emaMs, ms);
    if (obs.serverMs > 0) cur.emaServerMs = blend(cur.emaServerMs, Number(obs.serverMs));
    if (obs.sqlMs > 0) cur.emaSqlMs = blend(cur.emaSqlMs, Number(obs.sqlMs));
    if (obs.queries > 0) cur.emaQueries = blend(cur.emaQueries, Number(obs.queries));
    if (obs.bytes > 0) cur.emaBytes = blend(cur.emaBytes, Number(obs.bytes));
    if (obs.error) cur.errorCount++;
    if (ms > 450 || obs.serverMs > 450 || obs.slow > 0) cur.slowCount++;
    if (routedVia === 'mcp_cache' || obs.cacheHit) {
      cur.cacheHits++;
      cur.assistedCalls++;
    } else if (routedVia === 'mcp_batch' || routedVia === 'coalesced') {
      cur.coalescedHits++;
      cur.mcpRoutedCalls++;
      cur.assistedCalls++;
    } else if (routedVia === 'mcp_tool') {
      cur.mcpRoutedCalls++;
      cur.assistedCalls++;
    }
    const errRate = cur.calls > 0 ? cur.errorCount / cur.calls : 0;
    if (!cur.readOnly) {
      cur.readinessScore = Math.round(Math.min(45, cur.calls * 5) * Math.max(0.2, 1 - errRate));
    } else if (bp) {
      const minS = Math.max(1, (bp.minSamples || 2) + 2);
      const samplePts = Math.min(35, cur.calls * (35 / minS));
      const relPts = Math.max(0, (1 - errRate * 2) * 20);
      const speedPts = (cur.emaMs > 0 && cur.emaMs < 350) ? 5 : 0;
      cur.readinessScore = Math.max(0, Math.min(100, Math.round(40 + samplePts + relPts + speedPts)));
    } else {
      const shadowPts = Math.min(45, cur.calls * 6) + Math.max(0, (1 - errRate * 2) * 20);
      cur.readinessScore = Math.max(0, Math.min(68, Math.round(shadowPts)));
    }
    state.apiRegistry[act] = cur;

    if (prevAction) {
      const dest = state.apiTransitions[prevAction] || (state.apiTransitions[prevAction] = Object.create(null));
      dest[act] = Number(dest[act] || 0) + 1;
    }

    void offload('record_api_action', {
      action: act,
      elapsedMs: ms,
      serverMs: Number(obs.serverMs || 0),
      sqlMs: Number(obs.sqlMs || 0),
      queries: Number(obs.queries || 0),
      slow: Number(obs.slow || 0),
      bytes: Number(obs.bytes || 0),
      error: Boolean(obs.error),
      cacheHit: Boolean(obs.cacheHit),
      routedVia,
      prevAction,
      readOnly: cur.readOnly
    });

    if (obs.skipBuffer !== true && ctx.database && ctx.fy && ms > 0 && !act.startsWith('mcp_')) {
      enqueueLearningItem({
        action: act,
        collection: obs.collection || undefined,
        elapsedMs: ms,
        serverMs: Number(obs.serverMs || 0),
        sqlMs: Number(obs.sqlMs || 0),
        queries: Number(obs.queries || 0),
        slow: Number(obs.slow || 0),
        bytes: Number(obs.bytes || 0),
        cacheHit: Boolean(obs.cacheHit),
        error: Boolean(obs.error),
        prevAction,
        routedVia
      });
    }
  }

  function mapApiToMcp(action, payload = {}) {
    if (action === 'load_counts') {
      return {
        tool: 'calc.split_summary',
        args: { slices: ['counts'] },
        adapt: res => (res?.slices?.counts && typeof res.slices.counts === 'object' &&
          !Array.isArray(res.slices.counts) && Object.keys(res.slices.counts).length &&
          Object.values(res.slices.counts).every(n=>Number.isSafeInteger(n)&&n>=0))
          ? { ok: true, counts: res.slices.counts }
          : null
      };
    }
    if (action === 'search_suggestions') {
      const col = String(payload.collection || '');
      const query = String(payload.query ?? '');
      if (!['customers', 'products', 'suppliers', 'expenses'].includes(col)) return null;
      if (query.length > 128 || (query.trim() === '' && col !== 'products')) return null;
      return {
        tool: 'db.search',
        args: {
          collection: col,
          query,
          limit: Math.max(1, Math.min(15, Number(payload.limit || 8))),
          supplierType: payload.supplierType || 'regular',
          invoiceLookup: Boolean(payload.invoiceLookup)
        },
        adapt: res => Array.isArray(res?.records) && res.collection===col &&
          res.records.length<=15 && res.records.every(row=>row && typeof row==='object' && !Array.isArray(row))
          ? { ok: true, collection: res.collection || col, records: res.records }
          : null
      };
    }
    if (action === 'load_record') {
      const col = String(payload.collection || '');
      const recordId = String(payload.recordId || '').trim();
      if (!col || !recordId) return null;
      return {
        tool: 'db.record',
        args: { collection: col, recordId, registerOnly: Boolean(payload.registerOnly) },
        adapt: res => (res?.record && typeof res.record === 'object' && !Array.isArray(res.record) &&
          res.collection===col && res.recordId===recordId)
          ? { ok: true, collection: res.collection || col, recordId: res.recordId || recordId, record: res.record }
          : null
      };
    }
    return null;
  }

  // Temporarily bypass a failing optimization for this account and operation.
  const routeBackoff = new Map();
  function shouldAutoRouteToMcp(action, payload, cfg) {
    if(Date.now()<cooldown) return false;
    if (!cfg || !cfg.autoShift) return false;
    if (routeBackoff.get(scopeKey()+action)>Date.now()) return false;
    const ctx = getRuntimeContext();
    if (!ctx.authenticated || ctx.loggingOut) return false;
    if (!state.transport && typeof global.mysqlRequest !== 'function') return false;
    if (payload && (payload._forceLegacyApi || payload._csrfRetried)) return false;
    const mapped = mapApiToMcp(action, payload);
    if (!mapped) return false;
    if (cfg.mode === 'mcp_first') return true;
    if(!preferences().adaptive||!eligibleTask(mapped))return false;
    if(overloaded())return true;
    const stats = getApiActionStats(action);
    if(!serverBusy()&&Number(stats?.readinessScore || 0)<75) return false;
    if(preferences().adaptive){
      const decision=scopedMind()?.choose(action,payload,pressure());
      if(typeof decision==='boolean') return decision;
    }
    return true;
  }

  function coalesceMcpTask(task, scope, fy) {
    return new Promise((resolve, reject) => {
      state.batchAssistQueue.push({ task, scope, fy, resolve, reject });
      if (state.batchAssistQueue.length >= 6) {
        clearTimeout(state.batchAssistTimer);
        state.batchAssistTimer = null;
        void flushBatchAssistQueue();
        return;
      }
      if (!state.batchAssistTimer) {
        state.batchAssistTimer = setTimeout(() => {
          state.batchAssistTimer = null;
          void flushBatchAssistQueue();
        }, 16);
      }
    });
  }

  async function flushBatchAssistQueue() {
    if (!state.batchAssistQueue.length) return;
    const pending = state.batchAssistQueue.splice(0, 8);
    if (state.batchAssistQueue.length) {
      state.batchAssistTimer = setTimeout(() => {
        state.batchAssistTimer = null;
        void flushBatchAssistQueue();
      }, 4);
    }
    if (pending.length === 1) {
      const single = pending[0];
      if (single.scope !== scopeKey()) {
        single.reject(new Error('Workspace changed.'));
        return;
      }
      try {
        const res = await invokeServer('mcp_call', { financialYear: single.fy, tool: single.task.tool, args: single.task.args });
        if (single.scope !== scopeKey()) throw new Error('Workspace changed.');
        single.resolve({ via: 'mcp_tool', result: res?.result ?? res });
      } catch (err) {
        single.reject(err);
      }
      return;
    }

    // Group strictly by scope + fy to isolate workspaces and financial years.
    const groups = new Map();
    for (const item of pending) {
      if (item.scope !== scopeKey()) {
        item.reject(new Error('Workspace changed.'));
        continue;
      }
      const gKey = item.scope + '|' + item.fy;
      if (!groups.has(gKey)) groups.set(gKey, []);
      groups.get(gKey).push(item);
    }
    for (const group of groups.values()) {
      const scope = group[0].scope;
      const fy = group[0].fy;
      const tasks = group.map((g, idx) => ({ id: String(idx), tool: g.tool || g.task.tool, args: g.task.args }));
      try {
        const out = await batchCall(tasks, { financialYear: fy, priority: 'ui' }, true);
        if (scope !== scopeKey()) {
          group.forEach(g => g.reject(new Error('Workspace changed.')));
          continue;
        }
        group.forEach((g, idx) => {
          const itemRes = out[idx];
          if (itemRes?.ok) g.resolve({ via: 'mcp_batch', result: itemRes.result });
          else g.reject(new Error(itemRes?.error || 'MCP batch item failed'));
        });
      } catch (err) {
        group.forEach(g => g.reject(err));
      }
    }
  }

  async function assistBatch(tasks = [], options = {}) {
    return batchCall(tasks, options);
  }

  async function presentResult(domain, input, options = {}) {
    const records = Array.isArray(input) ? input : (Array.isArray(input?.records) ? input.records : null);
    if (!records) return null;
    if (typeof input === 'object' && input !== null && state.presentationCache.has(input) && !options.force) {
      return state.presentationCache.get(input);
    }
    const shaped = await offload('present_result', { domain: String(domain || 'general'), records });
    if (shaped) {
      state.stats.fastPresented++;
      if (typeof input === 'object' && input !== null) state.presentationCache.set(input, shaped);
    }
    return shaped;
  }

  async function predictNextActions(action) {
    const act = String(action || state.lastApiAction || '');
    if (!act) return { fromAction: '', predictions: [] };
    const workerPred = await offload('predict_next_actions', { action: act });
    if (workerPred?.predictions?.length) return workerPred;
    const map = state.apiTransitions[act] || state.aiProfile?.apiTransitions?.[act];
    if (!map) return { fromAction: act, predictions: [] };
    const entries = Object.entries(map);
    const total = entries.reduce((s, [, c]) => s + Number(c || 0), 0);
    if (total < 2) return { fromAction: act, predictions: [] };
    return {
      fromAction: act,
      totalTransitions: total,
      predictions: entries
        .map(([nextAction, count]) => ({
          action: nextAction,
          count: Number(count),
          prob: Math.round((Number(count) / total) * 100) / 100,
          mcpTool: API_TO_MCP_BLUEPRINT[nextAction]?.mcpTool || null
        }))
        .filter(p => p.prob >= 0.25)
        .sort((a, b) => b.prob - a.prob)
        .slice(0, 4)
    };
  }

  function getApiTelemetry() {
    const merged = { ...(state.aiProfile?.apiActions || {}), ...state.apiRegistry };
    const list = Object.values(merged).sort((a, b) => Number(b.calls || 0) - Number(a.calls || 0));
    const observed = list.length;
    const ready = list.filter(a => Number(a.readinessScore || 0) >= 75).length;
    const mapped = list.filter(a => Boolean(a.mcpTool)).length;
    const readinessPct = observed > 0
      ? Math.round((list.reduce((s, a) => s + Number(a.readinessScore || 0), 0) / observed) * 10) / 10
      : 0;
    return {
      observedActions: observed,
      mcpMappedActions: mapped,
      mcpReadyActions: ready,
      readinessPct,
      actions: list,
      transitions: state.apiTransitions,
      stats: {
        cacheSaved: state.stats.cacheSaved,
        coalescedSaved: state.stats.coalescedSaved,
        mcpAutoRouted: state.stats.mcpAutoRouted,
        apiFallbacks: state.stats.apiFallbacks,
        fastPresented: state.stats.fastPresented
      }
    };
  }

  async function dispatchCommand(action, payload = {}, executor, options = {}) {
    state.stats.commandsRouted++;
    const priority = classifyPriority(action, options.priority);
    const scope = scopeKey();
    const ctx = getRuntimeContext();
    const now = Date.now();
    state.recentCommandTimes = state.recentCommandTimes.filter(ts => now - ts < 1000);
    state.recentCommandTimes.push(now);

    const isMutation = MUTATING_ACTION_REGEX.test(action)
      || (action === 'calculate_tax_workbench' && Boolean(payload?.calculation?.operation));
    const cfg = getMcpConfig();
    const exact=cfg.mode==='mcp_first'&&accountingCommand(action,payload);
    const pfPreview=action==='preview_employee_pf';
    if(policyScope!==scope) resetDecisions(scope);
    if((!exact||amountMind) && pfPreview && !payload._csrfRetried && !payload._bypassMcpCache){
      const estimate=pfEstimate(payload,scope);
      if(estimate) return estimate;
    }
    const isRead = pfPreview || options.read === true || CACHEABLE_READ_ACTIONS.has(action);

    if (isMutation || (!isRead && !action.startsWith('mcp_') && action !== 'sync_heartbeat')) {
      invalidateCache(scope);
    }

    const reusable=action==='load_counts'||(['load_page','load_record','search_suggestions'].includes(action)&&directory(payload?.collection));
    const canCache = (reusable||cfg.mode==='mcp_first') && !exact && isRead && !pfPreview && !isMutation && cfg.assist && !payload?._bypassMcpCache && !payload?._csrfRetried;
    const cacheKey = canCache ? `${scope}|${action}|${stableKey(payload)}` : '';

    if (canCache) {
      const hit = state.readCache.get(cacheKey);
      if (hit && hit.expiresAt > now) {
        if (options.scoped && scopeKey() !== scope) throw new Error('Workspace changed.');
        state.stats.cacheSaved++;
        budget.avoidedMs+=Number(hit.measuredMs)||0;
        pushFlowLog('JS → MCP (Cache)', action, priority, 0, 'fast-cache');
        observeApiAction({
          action,
          collection: payload?.collection || null,
          elapsedMs: 0.5,
          cacheHit: true,
          routedVia: 'mcp_cache',
          skipBuffer: true
        });
        return cloneSafe(hit.value);
      }
      if (state.inflightReads.has(cacheKey)) {
        state.stats.coalescedSaved++;
        const shared = await state.inflightReads.get(cacheKey);
        if (options.scoped && scopeKey() !== scope) throw new Error('Workspace changed.');
        return cloneSafe(shared);
      }
    }

    // A write can detach this request while the server is still responding.
    let tracked;
    const ownsRead = () => canCache && scope === scopeKey() && state.inflightReads.get(cacheKey) === tracked;
    const runTask = async () => {
      if (options.scoped && scopeKey() !== scope) throw new Error('Workspace changed.');
      const start = performance.now();

      if (!exact && isRead && !isMutation && shouldAutoRouteToMcp(action, payload, cfg)) {
        const mapped = mapApiToMcp(action, payload);
        if (mapped) {
          const isBurst = serverBusy() || state.recentCommandTimes.length >= cfg.batchBurstThreshold || state.activeCount > 1;
          try {
            const mcpRes = isBurst
              ? await coalesceMcpTask(mapped, scope, payload?.financialYear || ctx.fy)
              : {
                  via: 'mcp_tool',
                  result: (await invokeServer('mcp_call', {
                    financialYear: payload?.financialYear || ctx.fy,
                    tool: mapped.tool,
                    args: mapped.args
                  }))?.result
                };
            if (options.scoped && scopeKey() !== scope) throw new Error('Workspace changed.');
            const adapted = mcpRes.result?.financialYear && mcpRes.result.financialYear!==(payload?.financialYear || ctx.fy)
              ? null : mapped.adapt(mcpRes.result);
            if(!adapted?.ok) throw Error('Unverified MCP response');
            if (adapted && adapted.ok === true) {
              const elapsed = performance.now() - start;
              state.stats.mcpAutoRouted++;
              if (mcpRes.via === 'mcp_batch') state.stats.coalescedSaved++;
              pushFlowLog('JS → MCP (' + mapped.tool + ')', action, priority, elapsed, mcpRes.via === 'mcp_batch' ? 'batched' : 'direct');
              observeApiAction({
                action,
                collection: payload?.collection || null,
                elapsedMs: elapsed,
                routedVia: mcpRes.via
              });
              if (ownsRead()) {
                trimReadCache();
                state.readCache.set(cacheKey, {
                  expiresAt: Date.now() + (action === 'search_suggestions' ? Math.min(1800, cfg.readCacheTtlMs) : cfg.readCacheTtlMs),
                  value: cloneSafe(adapted),
                  measuredMs:elapsed,
                  action
                });
              }
              return adapted;
            }
          } catch (mcpErr) {
            if (mcpErr?.message === 'Workspace changed.') throw mcpErr;
            if (scope!==scopeKey() || [401,403,409,428,429].includes(mcpErr?.status) || mcpErr?.unverified) throw mcpErr;
            if (routeBackoff.size>=64) routeBackoff.delete(routeBackoff.keys().next().value);
            routeBackoff.set(scope+action,Date.now()+30000);
            state.stats.apiFallbacks++;
          }
        }
      }

      const result = await executor();
      const ms = performance.now() - start;
      if (isRead && scope === scopeKey() && preferences().adaptive) {
        state.readLatency = state.readLatency ? state.readLatency * 0.7 + ms * 0.3 : ms;
      }
      // Avoid a second full object graph on the UI thread for large responses.
      if (ownsRead() && result?.ok === true
          && (replySizes.get(result)||0)<256*1024) {
        trimReadCache();
        state.readCache.set(cacheKey, {
          expiresAt: Date.now() + (action === 'search_suggestions' ? Math.min(1800, cfg.readCacheTtlMs) : cfg.readCacheTtlMs),
          value: cloneSafe(result),
          measuredMs:ms,
          action
        });
      }
      return result;
    };

    const scheduled = scheduleLane(priority, runTask);
    if (canCache) {
      tracked = scheduled.finally(() => {
        if (state.inflightReads.get(cacheKey) === tracked) state.inflightReads.delete(cacheKey);
      });
      state.inflightReads.set(cacheKey, tracked);
      // The cache owns a separate copy. Concurrent followers clone the result
      // before their caller receives it, so the original belongs to this caller.
      return tracked;
    }
    return scheduled;
  }

  /**
   * Outbound MCP interceptor: JS -> MCP -> API.
   * Attaches routing metadata, tunes unconfigured page sizes, and records outbound hop.
   */
  function outbound(action, payload = {}) {
    const ctx = getRuntimeContext();
    const lane = classifyPriority(action);
    const outPayload = payload && typeof payload === 'object' ? { ...payload } : {};
    if (action==='search_suggestions' && preferences().adaptive && ['products','customers'].includes(outPayload.collection)) {
      const col=outPayload.collection;
      const count=state.liveCounts[col] ?? state.aiProfile?.collectionCounts?.[col];
      if (!count || count>=5000 || outPayload.invoiceLookup || transferCosts()['search.'+col]?.ms>=300) outPayload.indexedFirst=true;
    }
    if (action === 'load_page' && outPayload.collection && !outPayload.limit) {
      outPayload.limit = getOptimalPageSize(outPayload.collection, 25);
    }
    state.stats.mcpOutbound++;
    const meta = {
      flow: 'JS->MCP',
      lane,
      db: ctx.database || '',
      fy: ctx.fy || '',
      tier: state.maxConcurrency,
      epoch: state.stats.sgdEpochs
    };
    pushFlowLog('JS → MCP', action, lane, null, getMcpConfig().mode);
    return {
      priority: lane,
      payload: outPayload,
      headers: {
        'X-BillCraft-MCP': '1',
        ...(scopedMind()?{'X-BillCraft-Mind':'1'}:{}),
        ...(ctx.authenticated && preferences().businessLearning
          ? {'X-BillCraft-Learn':'business'} : {}),
        'X-BillCraft-MCP-Meta': JSON.stringify(meta).replace(/[^\x20-\x7e]/g, c => '\\u' + c.charCodeAt(0).toString(16).padStart(4,'0'))
      }
    };
  }

  function absorbMicroAiEnvelope(microAi) {
    if (!microAi || typeof microAi !== 'object') return;
    if (microAi.diagnosis) state.diagnosis = microAi.diagnosis;
    if (microAi.profile) state.aiProfile = microAi.profile;
    else if (microAi.diagnosis?.aiProfile) state.aiProfile = microAi.diagnosis.aiProfile;
    if (Array.isArray(microAi.insights)) state.managedInsights = microAi.insights;
    if (Array.isArray(microAi.recentEvents)) state.dbEvents = microAi.recentEvents;
  }

  /**
   * Inbound MCP interceptor: API -> MCP -> JS.
   * Parses server MCP envelope, observes every API endpoint, and updates worker & DB memory.
   */
  async function inbound(action, payload = {}, result = null, mcpReplyRaw = null, elapsedMs = 0, extras = null) {
    state.stats.mcpInbound++;
    const ctx = getRuntimeContext();
    const lane = classifyPriority(action);
    let replyMeta = null;
    if (typeof mcpReplyRaw === 'string' && mcpReplyRaw.trim()) {
      try { replyMeta = JSON.parse(mcpReplyRaw); } catch (_) {}
    }
    if(ctx.authenticated&&result?.ok===true&&payload.financialYear===ctx.fy&&
       (!replyMeta?.db||replyMeta.db===ctx.database)&&['normal','busy','saturated'].includes(replyMeta?.load)){
      loadHint={scope:scopeKey(),level:replyMeta.load,until:Date.now()+5000};
    }

    const bytes = Number(extras?.bytes ?? replyMeta?.bytes ?? (result ? replySizes.get(result) : 0) ?? 0);
    if(result?.ok===true) collectReceipt(replyMeta);
    if (result && typeof result==='object') responseMetrics.set(result,{bytes,
      sqlMs:replyMeta?.sqlMs,serverMs:replyMeta?.serverMs,steps:replyMeta?.steps});
    const isLoadPage = action === 'load_page' && payload.collection && !payload.fifoIds && Array.isArray(result?.records);

    // Record successful register timings once, without copying customer records to a worker.
    if (isLoadPage) {
      const col = payload.collection;
      if (!payload.search && !payload.status && !payload.lowStock) state.liveCounts[col] = Number(result.total || 0);
      recordLearningEvent({
        action: 'load_page',
        collection: col,
        elapsedMs,
        pageSize: payload.limit || 10,
        cacheHit: replyMeta?.cache === 'hit',
        serverMs: replyMeta?.serverMs || 0,
        sqlMs: replyMeta?.sqlMs || 0,
        queries: replyMeta?.queries || 0,
        bytes,
        routedVia: extras?.routedVia || 'api'
      });
    }

    observeApiAction({
      action,
      collection: payload?.collection || null,
      elapsedMs,
      serverMs: replyMeta?.serverMs || 0,
      sqlMs: replyMeta?.sqlMs || 0,
      queries: replyMeta?.queries || 0,
      slow: replyMeta?.slow || 0,
      bytes,
      cacheHit: replyMeta?.cache === 'hit',
      error: Boolean(result && result.ok === false),
      routedVia: extras?.routedVia || 'api',
      skipBuffer: Boolean(isLoadPage)
    });

    const noteParts = [];
    if (replyMeta?.db) noteParts.push(`db:${replyMeta.db}`);
    if (replyMeta?.sqlMs !== undefined) noteParts.push(`sql:${replyMeta.sqlMs}ms`);
    if (replyMeta?.needsOptimize) noteParts.push('auto-manage');
    pushFlowLog(extras?.direct?'MySQL → MCP → JS':'API → MCP → JS', action, lane, elapsedMs || replyMeta?.serverMs, noteParts.join(' · '));

    return result;
  }

  // ─── 4. CONTINUAL BRAIN TRAINING & BASE-DATABASE IMPROVEMENT LOOP ────────
  function applyCapacityFromProfile() {
    const workerCap = Number(state.workerAnalysis?.recommendedConcurrency || 0);
    const dbCap = Number(state.aiProfile?.concurrencyLimit || 0);
    const chosen = Math.max(dbCap, workerCap) || DEFAULT_CONCURRENCY;
    const effective = (workerCap > 0 && state.workerAnalysis?.avgLatencyMs > 350) ? workerCap : chosen;
    state.maxConcurrency = Math.max(2, Math.min(MAX_CONCURRENCY, effective));
    state.maxBatchSize = Math.max(8, Number(state.aiProfile?.maxBatchTasks || 12));
    const brainEpochs = Number(state.workerAnalysis?.brain?.epochs || state.aiProfile?.brain?.epochs || BASE_PROFILE.brain.epochs);
    state.stats.sgdEpochs = brainEpochs;
  }

  async function syncWorkerMemory() {
    const ctx = getRuntimeContext();
    if(state.aiProfile?.digitalMind && state.aiProfile.financialYear===ctx.fy) scopedMind()?.load(state.aiProfile.digitalMind);
    const localMem = readLocalMemory(ctx.database, ctx.fy);
    const current = state.aiProfile?.pretrained ? {} : state.aiProfile?.collections;
    const baseCollections = { ...BASE_PROFILE.collections, ...localMem?.collections, ...current };
    const mergedBrain = {
      ...BASE_PROFILE.brain,
      ...(Number(state.aiProfile?.brain?.epochs) >= BASE_PROFILE.brain.epochs ? state.aiProfile.brain : {}),
      ...(Number(localMem?.brain?.epochs || 0) > Math.max(BASE_PROFILE.brain.epochs, Number(state.aiProfile?.brain?.epochs || 0)) ? localMem.brain : {}),
      epochs: Math.max(BASE_PROFILE.brain.epochs, Number(localMem?.brain?.epochs || 0), Number(state.aiProfile?.brain?.epochs || 0)),
      episodesTrained: Math.max(BASE_PROFILE.brain.episodesTrained, Number(localMem?.brain?.episodesTrained || 0), Number(state.aiProfile?.brain?.episodesTrained || 0))
    };
    const baseApiActions = { ...localMem?.apiActions, ...state.aiProfile?.apiActions };
    for (const [act, st] of Object.entries(baseApiActions)) {
      if (st && typeof st === 'object' && !state.apiRegistry[act]) state.apiRegistry[act] = st;
    }
    const baseTransitions = { ...localMem?.apiTransitions, ...state.aiProfile?.apiTransitions };
    for (const [fromAct, targets] of Object.entries(baseTransitions)) {
      if (targets && typeof targets === 'object' && !state.apiTransitions[fromAct]) state.apiTransitions[fromAct] = { ...targets };
    }
    const mergedProfile = {
      ...BASE_PROFILE,
      ...(localMem || {}),
      ...(state.aiProfile || {}),
      brain: mergedBrain,
      experienceCount: Math.max(BASE_PROFILE.experienceCount, Number(localMem?.experienceCount || 0), Number(state.aiProfile?.experienceCount || 0)),
      collections: baseCollections,
      apiActions: baseApiActions,
      apiTransitions: baseTransitions
    };
    const counts = getRuntimeContext().authenticated ? { ...state.aiProfile?.collectionCounts, ...state.liveCounts } : Object.fromEntries(
      Object.entries(BASE_PROFILE.collections).map(([k, v]) => [k, v.rows])
    );
    const analysis = await offload('hydrate_memory', { aiProfile: mergedProfile, collectionCounts: counts });
    if (analysis) state.workerAnalysis = analysis;
    applyCapacityFromProfile();
    return analysis;
  }

  async function refreshAnalysis() {
    const counts = getRuntimeContext().authenticated ? { ...state.aiProfile?.collectionCounts, ...state.liveCounts } : Object.fromEntries(
      Object.entries(BASE_PROFILE.collections).map(([k, v]) => [k, v.rows])
    );
    const analysis = await offload('analyze_telemetry', { collectionCounts: counts });
    if (analysis) state.workerAnalysis = analysis;
    applyCapacityFromProfile();
    return analysis;
  }

  function enqueueLearningItem(obs) {
    const ctx = getRuntimeContext();
    if (!ctx.authenticated || !ctx.database || !ctx.fy || !preferences().learning) return;
    if (state.bufferScope !== scopeKey()) {
      state.learningBuffer = [];
      state.bufferScope = scopeKey();
    }
    state.learningBuffer.push(obs);
    if (state.learningBuffer.length > 40) state.learningBuffer.shift();
    if (!state.learningFlushTimer || state.learningBuffer.length === budget.target) {
      scheduleLearningFlush(state.learningBuffer.length >= budget.target ? 400 : budget.delay);
    }
  }

  function recordLearningEvent(obs) {
    if (!obs || !obs.collection || !preferences().learning || !getRuntimeContext().authenticated) return;
    void offload('note_metric', {
      key: obs.collection,
      elapsedMs: obs.elapsedMs || 0,
      cacheHit: obs.cacheHit,
      prefetchHit: obs.prefetchHit,
      prefetchIssued: obs.prefetchIssued,
      background: obs.background,
      error: obs.error
    });

    if (obs.elapsedMs > 0) {
      enqueueLearningItem(obs);
    }
  }

  // Coalesce accounting edits. A normal register sync can carry the refresh.
  function scheduleBookRefresh(fy) {
    const ctx=getRuntimeContext(), scope=scopeKey();
    if (!ctx.authenticated || ctx.role!=='admin' || ctx.fy!==fy || !preferences().bookLearning) return;
    clearTimeout(state.bookTimer);
    state.bookTimer=setTimeout(async () => {
      const now=getRuntimeContext();
      if (scope!==scopeKey() || !now.authenticated || !preferences().bookLearning || now.loggingOut) return;
      if (document.hidden || now.recalculating || state.learningSyncInFlight || state.training) {
        if (!document.hidden) scheduleBookRefresh(fy);
        else state.pendingBooks=scope;
        return;
      }
      try {
        const result=await callTool('learn.record',{observations:[],learnBooks:true},{priority:'bg',financialYear:fy});
        if(scope===scopeKey() && (result?.learningDeferred || result?.moreEvents))scheduleBookRefresh(fy);
      } catch { pushLog('learning','Weekly model refresh deferred until the next sync.'); }
    },30000);
  }

  function scheduleLearningFlush(delayMs = 12000) {
    clearTimeout(state.learningFlushTimer);
    const ctx = getRuntimeContext();
    if (!ctx.authenticated || ctx.loggingOut) return;
    state.learningFlushTimer = setTimeout(() => {
      void flushLearningBuffer();
    }, delayMs);
  }

  async function flushLearningBuffer() {
    clearTimeout(state.learningFlushTimer);
    state.learningFlushTimer = null;
    const ctx = getRuntimeContext();
    if (!ctx.authenticated || ctx.loggingOut || state.learningSyncInFlight || !preferences().learning) return;
    if (document.hidden) return;
    if (ctx.recalculating || Date.now()<cooldown || activeWork>=2 || state.activeCount>=2 ||
        state.lanes.critical.length || state.lanes.ui.length) return scheduleLearningFlush();
    const scope = scopeKey();
    const engine=scopedMind();
    if (state.bufferScope !== scope) {state.learningBuffer=[];state.bufferScope=scope;}
    if (!state.learningBuffer.length && !engine?.pending()) return;
    if (state.training) return scheduleLearningFlush();

    const batch = state.learningBuffer.splice(0, 30);
    let signedBatch=[];
    const learningStarted=performance.now();
    let attemptedSave = false;
    state.learningSyncInFlight = true;
    try {
      if (ctx.role === 'admin' && !document.hidden && state.loadedProfile !== scope) {
        await callTool('learn.profile', {}, {financialYear:ctx.fy, priority:'bg'});
        if (scope !== scopeKey() || !preferences().learning) return;
        state.loadedProfile = scope;
      }
      if (scope !== scopeKey() || !preferences().learning) return;
      const sgdObs = batch.filter(o => o && o.collection);
      const sgdResult = sgdObs.length ? await offload('online_train_step', { observations: sgdObs }) : null;
      const analysis = await refreshAnalysis();
      const snapshot = await offload('get_memory_snapshot', {});
      if (scope !== scopeKey() || !preferences().learning) return;
      if (snapshot) {
        writeLocalMemory(ctx.database, ctx.fy, {
          experienceCount: snapshot.experienceCount,
          collections: snapshot.collections,
          apiActions: snapshot.apiActions || state.apiRegistry,
          apiTransitions: snapshot.apiTransitions || state.apiTransitions,
          brain: snapshot.brain,
          learningLog: snapshot.learningLog,
          updatedAt: Date.now()
        });
      }

      if (ctx.role === 'admin') {
        const res = await scheduleLane('bg', () => {
          if (scope !== scopeKey() || !preferences().learning || document.hidden || Date.now()<cooldown || activeWork>=2 || !adaptiveBudget().mcpTraining.allowed) return null;
          if (preferences().bookLearning) clearTimeout(state.bookTimer);
          attemptedSave = true;
          return invokeServer('mcp_call', {
            financialYear: ctx.fy,
            tool: 'learn.record',
            args: { observations: batch, receipts:(signedBatch=engine?.drain()||[]), learnBooks:preferences().bookLearning, brain: sgdResult?.brain || snapshot?.brain || null }
          });
        });
        if (scope !== scopeKey() || !preferences().learning) return;
        if(res?.result?.learningDeferred){
          signedBatch.forEach(token=>engine?.collect(token));
          state.learningBuffer=batch.concat(state.learningBuffer).slice(-40);
          return;
        }
        if (!attemptedSave) {
          state.learningBuffer = batch.concat(state.learningBuffer).slice(-40);
          return;
        }
        if (res?.result) {
          state.aiProfile = res.result;
          if(res.result.moreEvents)scheduleBookRefresh(ctx.fy);
          state.stats.learningSyncs++;
          await syncWorkerMemory();
          reviewBudget(learningStarted);
          pushLog('sgd-train', 'Epoch ' + state.stats.sgdEpochs + ' · ' + batch.length + ' page timings');
        }
      } else if (analysis) {
        pushLog('sgd-local', `Epoch #${state.stats.sgdEpochs} · Lv.${analysis.learningLevel}`);
      }
    } catch (_) {
      // A lost response might already have committed. Do not replay a write.
      if (scope === scopeKey() && preferences().learning) {
        state.loadedProfile = null;
        if (!attemptedSave) state.learningBuffer = batch.concat(state.learningBuffer).slice(-40);
        pushLog('learning', 'Sync unavailable. Local page preferences retained.');
      }
    } finally {
      state.learningSyncInFlight = false;
      if (!document.hidden && (state.learningBuffer.length || scopedMind()?.pending()) && preferences().learning) scheduleLearningFlush(30000);
    }
  }

  /**
   * Explicitly probe the connected base MySQL database, train the SGD brain on live timings,
   * and run bounded auto-optimization so the app adapts specifically to the user's base DB.
   */
  async function trainOnBaseDatabase() {
    const ctx = getRuntimeContext(), scope = scopeKey();
    if (!ctx.authenticated || ctx.role !== 'admin') throw new Error('Sign in as owner to train on this database.');
    if (state.training || state.learningSyncInFlight) throw new Error('Training in progress. Retry shortly.');
    state.training = true;
    try {
      const sample = await callTool('learn.sample', {}, {financialYear:ctx.fy});
      if (scope !== scopeKey()) throw new Error('Workspace changed.');
      if (!sample.observations.length) throw new Error('Add business records before training.');
      state.liveCounts = sample.counts;
      state.aiProfile = sample.profile;
      await syncWorkerMemory();
      if (scope !== scopeKey()) throw new Error("Workspace changed.");
      const trained = await offload('online_train_step', { observations:sample.observations });
      if (!trained?.updated) throw new Error('Training worker unavailable. Reload the workspace.');
      if (scope !== scopeKey()) throw new Error('Workspace changed.');
      const saved = await callTool('learn.record', {observations:sample.observations,brain:trained.brain,learnBooks:preferences().bookLearning}, {financialYear:ctx.fy});
      if(saved?.learningDeferred)throw new Error('Training deferred by server load limits.');
      if (scope !== scopeKey()) throw new Error('Workspace changed.');
      state.loadedProfile = scope;
      writeLocalMemory(ctx.database,ctx.fy,saved);
      return {title:'Training saved · ' + ctx.fy,
        summary:trained.trainedNow + ' table timings · Local epoch ' + trained.brain.epochs + ' · ' + ctx.database,
        metrics:sample.observations.map(row=>[row.collection, row.elapsedMs.toFixed(1)+' ms'])};
    } finally { state.training = false; }
  }

  function getOptimalPageSize(domain, fallback = 25) {
    if (!preferences().adaptive) return fallback;
    const workerRec = state.workerAnalysis?.recommendedPageSizes?.[domain];
    if (Number.isFinite(workerRec) && workerRec > 0) return workerRec;
    const learnedRec = state.aiProfile?.collections?.[domain]?.optimalPageSize;
    if (Number.isFinite(learnedRec) && learnedRec > 0) return learnedRec;
    const dbRec = state.diagnosis?.recommendedPageSizes?.[domain];
    if (Number.isFinite(dbRec) && dbRec > 0) return dbRec;
    return BASE_PROFILE.collections[domain]?.optimalPageSize || fallback;
  }

  function getOptimalSearchDebounce(domain, fallback = 220) {
    if (!preferences().adaptive) return fallback;
    const rec = state.workerAnalysis?.recommendedDebounces?.[domain];
    return Number.isFinite(rec) && rec > 0 ? rec : fallback;
  }

  function getPrefetchDepthFor(domain) {
    const learnedDepth = state.workerAnalysis?.recommendedPrefetchDepths?.[domain];
    if (Number.isFinite(learnedDepth)) return Math.max(0, Math.min(2, learnedDepth));
    const dbDepth = state.aiProfile?.collections?.[domain]?.prefetchDepth;
    if (Number.isFinite(dbDepth)) return Math.max(0, Math.min(2, dbDepth));
    return Math.max(1, Math.min(2, Number(state.aiProfile?.prefetchDepth || BASE_PROFILE.prefetchDepth)));
  }

  function notePageLoaded(domain, page, elapsedMs, fromCache = false) {
    const key = `${domain}:${page}`;
    if (fromCache && state.prefetchedKeys.has(key)) {
      state.stats.prefetchHits++;
      state.prefetchedKeys.delete(key);
      recordLearningEvent({ collection: domain, elapsedMs: 0, cacheHit: true, prefetchHit: true });
      pushLog('prefetch-hit', `${domain} p${page}`, 0);
    } else {
      if (fromCache) recordLearningEvent({ collection: domain, elapsedMs:0, cacheHit:true });
    }
    void refreshAnalysis();
  }

  function schedulePrefetchPage(domain, page, totalPages, limit, search = '', sort = 'record_id', dir = 'DESC', lowStock = false, filters = {}) {
    if(Date.now()<cooldown) return;
    const ctx = getRuntimeContext();
    if (!preferences().prefetch || !ctx.authenticated || ctx.loggingOut || ctx.recalculating || document.hidden) return;
    if (state.workerAnalysis && state.workerAnalysis.prefetchEnabled === false) return;

    const depth = getPrefetchDepthFor(domain);
    if (depth <= 0 || Number(limit || 25) > 50) return;

    const scope = scopeKey();
    const timerKey = `${domain}`;
    clearTimeout(state.prefetchTimers.get(timerKey));
    const timer = setTimeout(() => {
      const liveCtx = getRuntimeContext();
      if(Date.now()<cooldown) return;
      if (scope !== scopeKey() || !preferences().prefetch || !liveCtx.authenticated || liveCtx.loggingOut || document.hidden) return;
      if (typeof global.fetchServerDomainPage !== 'function') return;

      for (let offset = 1; offset <= depth; offset++) {
        const targetPage = Number(page || 1) + offset;
        if (!Number.isFinite(targetPage) || targetPage > Number(totalPages || 1)) break;
        const key = `${domain}:${targetPage}`;
        if (state.prefetchedKeys.has(key)) continue;
        state.prefetchedKeys.add(key);
        state.stats.prefetchIssued++;
        recordLearningEvent({ collection: domain, elapsedMs: 0, prefetchIssued: true, background: true });
        global.fetchServerDomainPage(domain, targetPage, limit, search, sort, dir, lowStock, filters, true, true).then(() => {
          pushLog('prefetch', `${domain} p${targetPage}`);
        }).catch(() => {
          state.prefetchedKeys.delete(key);
        });
      }
    }, BACKGROUND_DELAY_MS);
    state.prefetchTimers.set(timerKey, timer);
  }

  async function boot(database, fy, role = 'read') {
    const scope = scopeKey();
    if (!database || !fy || state.bootedScope === scope) return;
    if (state.bootedScope) resetSession();
    state.activeDb = database;
    state.activeFy = fy;
    state.activeRole = role;
    state.loadedProfile = null;
    state.bootedScope = scope;
    reports?.start();
    initWorker();
    // Start locally. Learn only from pages opened by this user.
    await syncWorkerMemory();
  }

  function resetSession() {
    readCosts.clear();
    Object.assign(budget,{delay:12000,target:12,spentMs:0,avoidedMs:0});
    mind?.reset();mindScope='';
    reports?.stop();
    recentReport=null;
    business?.stopStudy();
    routes.clear();
    resetDecisions('');
    clearTimeout(state.bookTimer);
    state.pendingBooks=null;
    clearTimeout(state.learningFlushTimer);
    clearInterval(state.baseImproveTimer);
    state.learningFlushTimer = null;
    state.baseImproveTimer = null;
    state.learningBuffer = [];
    state.readLatency = 0;
    state.liveCounts = {};
    state.workerAnalysis = null;
    state.apiRegistry = Object.create(null);
    state.apiTransitions = Object.create(null);
    state.lastApiAction = '';
    state.lastApiAt = 0;
    state.readCache.clear();
    if (flowTimer) saveFlow();
    flowScope='';
    samples.clear();
    state.inflightReads.clear();
    routeBackoff.clear();
    for(const pending of state.batchAssistQueue.splice(0)) pending.reject(Error('Workspace changed.'));
    clearTimeout(state.batchAssistTimer);
    state.batchAssistTimer = null;
    state.recentCommandTimes = [];
    state.worker?.terminate();
    state.worker = null;
    state.workerReady = false;
    for (const pending of state.workerPending.values()) { clearTimeout(pending.timer); pending.resolve(null); }
    state.workerPending.clear();
    state.bootedScope = '';
    state.recentLogs = [];
    state.flowLogs = [];
    state.activeDb = '';
    state.activeFy = '';
    state.diagnosis = null;
    state.managedInsights = [];
    state.dbEvents = [];
    state.aiProfile = JSON.parse(JSON.stringify(BASE_PROFILE));
    state.prefetchedKeys.clear();
    for (const timer of state.prefetchTimers.values()) clearTimeout(timer);
    state.prefetchTimers.clear();
  }

  // ─── 4B. AUTONOMOUS INTELLIGENCE HELPERS (GOALS, VERIFICATION, CONFLICT, RECOVERY) ───
  function recordDecisionExplanation(entry) {
    if (!entry || typeof entry !== 'object') return entry;
    state.decisionLog.push({ ...entry, recordedAt: Date.now() });
    if (state.decisionLog.length > 32) state.decisionLog.shift();
    return entry;
  }

  function classifyError(err, action = '') {
    const status = Number(err?.status || 0);
    const msg = String(err?.message || err?.error || '');
    let category = 'permanent';
    if ([401, 403, 428].includes(status) || /unauthorized|permission|read-only|owner|guardian/i.test(msg)) category = 'permission';
    else if (status === 409 || err?.unverified || /mismatch|reconcil|corrupt|digest|year mismatch/i.test(msg)) category = 'data';
    else if ([408, 429, 502, 503, 504].includes(status) || err?.isNetworkError || err?.isTimeout || err?.name === 'TimeoutError' || /timeout|network/i.test(msg)) category = 'transient';
    else if (/queue full|memory|budget|deferred|capacity|quota/i.test(msg)) category = 'resource';
    const isFinancialWrite = MUTATING_ACTION_REGEX.test(String(action || ''));
    return {
      category,
      retryAllowed: category === 'transient' && !isFinancialWrite,
      requiresIdempotencyCheck: isFinancialWrite,
      strategy: isFinancialWrite ? 'verify_transaction_status_first' : category === 'transient' ? 'retry_with_backoff' : category === 'resource' ? 'safe_queue_defer' : category === 'permission' ? 'require_auth_or_admin' : category === 'data' ? 'rollback_and_admin_review' : 'fail_fast'
    };
  }

  function adaptiveBudget() {
    const secMode = state.securityMode || 'normal';
    const incident = secMode === 'elevated' || secMode === 'containment';
    const avgMs = Number(state.readLatency || state.aiProfile?.avgMs || 0);
    const highLoad = avgMs > 450 || state.activeCount >= state.maxConcurrency;
    const trainingAllowed = !incident && !highLoad && Date.now() >= cooldown;
    return {
      securityMode: secMode,
      incidentPriorityActive: incident,
      mcpInference: { allowed: true, maxConcurrency: secMode === 'containment' ? 1 : (highLoad ? 2 : state.maxConcurrency) },
      mcpReasoning: { allowed: true, maxSteps: highLoad ? 4 : 8 },
      mcpTraining: {
        allowed: trainingAllowed,
        deferReason: incident ? 'security_incident_priority' : (highLoad ? 'high_application_workload' : (Date.now() < cooldown ? 'cooldown_active' : null))
      },
      securityInference: { allowed: true, priority: incident ? 'critical' : 'normal' }
    };
  }

  function resolveConflict(mcpDecision = {}, securityState = {}, guardianState = {}) {
    const guardian = String(guardianState.decision || 'continue');
    const secMode = String(securityState.mode || state.securityMode || 'normal');
    const risk = Number(securityState.riskScore || 0);
    const integrityIssue = Boolean(securityState.financialIntegrityMismatch);
    const action = String(mcpDecision.action || mcpDecision.tool || 'optimize');
    let winner = 'mcp_ai', allowedOutcome = 'proceed', reason = 'No Guardian block, integrity anomaly, or high risk.';
    if (guardian === 'deny' || guardian === 'challenge') {
      winner = 'guardian'; allowedOutcome = guardian; reason = 'Mandatory SecurityGuardian verdict cannot be overridden.';
    } else if (integrityIssue) {
      winner = 'financial_integrity'; allowedOutcome = 'halt_and_review'; reason = 'Financial integrity supersedes performance optimization.';
    } else if (secMode === 'containment' || risk >= 70 || securityState.block) {
      winner = 'security_policy'; allowedOutcome = 'defer_optimization'; reason = 'Active security risk overrides MCP optimization.';
    } else if (secMode === 'elevated' && mcpDecision.heavy) {
      winner = 'security_throttle'; allowedOutcome = 'defer_heavy_optimization'; reason = 'Elevated security posture throttles heavy background work.';
    }
    const explanation = recordDecisionExplanation({
      actor: 'conflict_resolver',
      purpose: 'Resolve MCP AI vs Security AI vs Guardian priority',
      supportingEvidence: ['guardian=' + guardian, 'securityMode=' + secMode, 'risk=' + risk, 'integrityIssue=' + integrityIssue, 'mcp=' + action],
      selectedStrategy: winner + ':' + allowedOutcome,
      rejectedAlternatives: winner === 'mcp_ai' ? [] : [{ strategy: action, reason }],
      confidence: 1,
      policyVersion: 'conflict-v1',
      actualOutcome: allowedOutcome
    });
    return { winner, allowedOutcome, guardianOverridable: false, reason, explanation };
  }

  function verifyDecision(decision = {}, ctx = getRuntimeContext()) {
    const tool = String(decision.tool || decision.action || '');
    const purpose = String(decision.purpose || 'read');
    const ownerTools = new Set(['learn.record', 'learn.sample', 'optimize.auto_heal', 'calc.recalc_micro_slice']);
    const args = decision.args && typeof decision.args === 'object' ? decision.args : {};
    const protectedHit = ['sql', 'password', 'credentials', 'sourceCode', 'weights', 'databasePermissions', 'financialFormulas', 'securityPolicies'].filter(k => Object.hasOwn(args, k));
    const mutates = Boolean(decision.mutates) || ownerTools.has(tool) || MUTATING_ACTION_REGEX.test(tool) || ['maintenance', 'training', 'transaction', 'financial_correction'].includes(purpose);
    const highRisk = mutates || protectedHit.length > 0 || Boolean(decision.highRisk) || Boolean(decision.bulk);
    const role = String(ctx.role || 'read');
    const isAdmin = role === 'admin';
    const failures = [];
    if (decision.requiresDb !== false && !ctx.authenticated && !state.tools.get(tool)?.local) failures.push('Authentication required.');
    if (ownerTools.has(tool) && !isAdmin) failures.push('Owner/admin authorization required.');
    else if (mutates && !['admin', 'read_write'].includes(role)) failures.push('Write permission required.');
    if (protectedHit.length) failures.push('Protected fields cannot be passed by AI: ' + protectedHit.join(', '));
    const path = (!highRisk && !failures.length) ? 'fast_path' : 'deep_verification';
    const approved = failures.length === 0;
    const explanation = recordDecisionExplanation({
      actor: 'decision_verifier',
      purpose: 'Pre-execution check for ' + (tool || purpose),
      supportingEvidence: ['path=' + path, 'role=' + role, 'mutates=' + mutates, ...(failures.length ? failures : ['checks_passed'])],
      selectedStrategy: approved ? ('approve_' + path) : 'block_execution',
      rejectedAlternatives: approved ? [] : [{ strategy: 'execute', reason: failures.join(' ') }],
      confidence: 1,
      policyVersion: state.aiProfile?.digitalMind?.sourceRevision || 'verifier-v1',
      actualOutcome: approved ? 'approved' : 'blocked'
    });
    return { approved, path, risk: highRisk ? 'high' : 'low', failures, explanation };
  }

  async function isolateFailure(plane, fn, fallback = null) {
    try {
      const value = await fn();
      delete state.isolatedComponents[plane];
      return { ok: true, plane, isolated: false, value };
    } catch (err) {
      const classified = classifyError(err, plane);
      state.isolatedComponents[plane] = { at: Date.now(), error: classified };
      return { ok: false, plane, isolated: true, error: classified, value: fallback };
    }
  }

  function getCapabilities() {
    const ctx = getRuntimeContext();
    const isAdmin = ctx.role === 'admin';
    return {
      systemType: 'deterministic-and-statistical-software-subsystem',
      humanLikeConsciousness: false,
      note: 'Capabilities reflect verified JS/PHP routines and session permissions only.',
      runtime: { authenticated: ctx.authenticated, role: ctx.role, workerReady: state.workerReady, mindLoaded: Boolean(scopedMind()) },
      independent: ['intent_classification', 'offline_gst_margin_math', 'goal_decomposition', 'checkpoint_planning', 'pre_execution_verification', 'error_classification', 'conflict_resolution', 'adaptive_budgeting', 'local_self_diagnosis'],
      requiresPhpApi: { available: ctx.authenticated, operations: ['db.report', 'db.search', 'db.paginate', 'db.record', 'calc.split_summary', 'reason.ask', 'ai.reconcile', 'ai.diagnose_minds', 'ai.plan'] },
      requiresAdminAuth: { authorized: isAdmin, operations: ['learn.record', 'learn.sample', 'optimize.auto_heal', 'calc.recalc_micro_slice', 'financial_corrections'] }
    };
  }

  function planGoal(rawText, ctx = getRuntimeContext()) {
    const text = String(rawText || '').trim();
    const lower = text.toLowerCase();
    const steps = [];
    const goals = [];
    if (/\b(diagnos\w*|self[- ]?check|mind check)\b/iu.test(lower)) {
      goals.push('autonomous_self_diagnosis');
      steps.push({ id: 'step_local_diag', title: 'Run local MCP AI self-diagnosis', tool: 'local.diagnose', input: {}, dependencies: [], validationCondition: 'status_present', permission: 'read' });
      if (ctx.authenticated) {
        steps.push({ id: 'step_server_diag', title: 'Run server MCP & Security AI self-diagnosis', tool: 'ai.diagnose_minds', input: {}, dependencies: ['step_local_diag'], validationCondition: 'status_present', permission: 'read' });
      }
    }
    if (/\b(reconcil\w*|audit|consistency|mismatch|tally check)\b|मिलान/iu.test(lower)) {
      goals.push('financial_reconciliation');
      steps.push({ id: 'step_reconcile', title: 'Run read-only cross-module financial reconciliation', tool: 'ai.reconcile', input: {}, dependencies: [], validationCondition: 'status_present', permission: 'read' });
    }
    const slices = [];
    if (/\bpnl|profit\b/i.test(lower)) slices.push('pnl');
    if (/\bgst\b/i.test(lower)) slices.push('gst');
    if (/\bstock\b/i.test(lower)) slices.push('stock');
    if (/\breceivable\b/i.test(lower)) slices.push('receivables');
    if (/\bpayable\b/i.test(lower)) slices.push('payables');
    if (/\btds\b/i.test(lower)) slices.push('tds');
    if (slices.length && !/^\s*calc\s+/i.test(lower)) {
      goals.push('financial_summary');
      steps.push({ id: 'step_calc_slices', title: 'Compute verified slices: ' + slices.join(', '), tool: 'calc.split_summary', input: { slices }, dependencies: [], validationCondition: 'slices_present', permission: 'read' });
    }
    if (!steps.length) {
      goals.push('reasoned_query');
      steps.push({ id: 'step_reason', title: 'Database-grounded reasoning query', tool: 'reason.ask', input: { question: text }, dependencies: [], validationCondition: 'answer_present', permission: 'read' });
    }
    const feasible = steps.every(s => s.tool === 'local.diagnose' || ctx.authenticated) && steps.every(s => s.permission !== 'owner' || ctx.role === 'admin');
    return { goal: text, detectedGoals: goals, subtaskCount: steps.length, steps, feasible, budget: adaptiveBudget() };
  }

  async function executePlanWithCheckpoints(plan, checkpoint = {}) {
    const ctx = getRuntimeContext();
    const completed = { ...(checkpoint.completed || {}) };
    const outputs = { ...(checkpoint.outputs || {}) };
    const trace = [];
    for (const step of (plan.steps || [])) {
      if (completed[step.id] === true) {
        trace.push({ id: step.id, status: 'resumed_from_checkpoint' });
        continue;
      }
      const unmet = (step.dependencies || []).find(dep => !completed[dep]);
      if (unmet) return { ok: false, failedStep: step.id, reason: 'Unmet dependency ' + unmet, checkpoint: { completed, outputs }, trace };
      try {
        let res;
        if (step.tool === 'local.diagnose') res = await selfDiagnoseLocal();
        else res = await callTool(step.tool, step.input || {}, { financialYear: ctx.fy });
        outputs[step.id] = res;
        completed[step.id] = true;
        trace.push({ id: step.id, status: 'verified', condition: step.validationCondition });
      } catch (err) {
        return { ok: false, failedStep: step.id, error: classifyError(err, step.tool), checkpoint: { completed, outputs }, trace };
      }
    }
    return { ok: true, checkpoint: { completed, outputs }, outputs, trace };
  }

  async function selfDiagnoseLocal() {
    const mindDiag = scopedMind()?.diagnose?.() || { status: 'healthy', issues: [] };
    const workerDiag = state.worker ? await isolateFailure('worker', () => offload('diagnose_worker', {}, 1200), { status: 'degraded', weightsValid: false }) : { ok: true, value: { status: 'not_loaded' } };
    const issues = [...(mindDiag.issues || [])];
    if (!workerDiag.ok || workerDiag.value?.status === 'critical') {
      issues.push({ domain: 'dependency_failures', component: 'web_worker', severity: 'medium', probableCause: 'Micro-AI Web Worker unavailable or invalid weights.', recoveryOptions: ['use_main_thread_fallback', 'rehydrate_worker'] });
    }
    if (state.stats.apiFallbacks > 5 && state.stats.mcpAutoRouted > 0 && (state.stats.apiFallbacks / state.stats.mcpAutoRouted) > 0.4) {
      issues.push({ domain: 'inefficient_plans', component: 'mcp_router', severity: 'medium', probableCause: 'High MCP fallback rate.', recoveryOptions: ['prefer_verified_api_route'] });
    }
    const status = issues.some(i => i.severity === 'high') ? 'critical' : (issues.length ? 'degraded' : 'healthy');
    return { status, issues, budget: adaptiveBudget(), isolatedComponents: { ...state.isolatedComponents } };
  }

  async function selfDiagnose() {
    const local = await selfDiagnoseLocal();
    const ctx = getRuntimeContext();
    if (!ctx.authenticated) return local;
    const server = await isolateFailure('mcp_server_diag', () => callTool('ai.diagnose_minds', {}, { financialYear: ctx.fy }), null);
    if (!server.ok || !server.value) return { ...local, serverIsolated: true };
    const mergedIssues = [...local.issues, ...(server.value.issues || [])];
    const status = mergedIssues.some(i => i.severity === 'high') ? 'critical' : (mergedIssues.length ? 'degraded' : 'healthy');
    return { status, issues: mergedIssues, local, server: server.value, budget: server.value.budget || local.budget };
  }

  // ─── 5. REASONING ENGINE + TRAINED INTENT ROUTER ─────────────────────────
  async function tryOfflineMathReasoning(text) {
    const raw = String(text || '').trim();
    const gstMatch = raw.match(/(?:₹|rs\.?)?\s*(\d+(?:\.\d+)?)\s*(?:par|pe|on|ka|ke|of|for|\+)?\s*(?:(\d+(?:\.\d+)?)\s*%\s*(?:disc|discount)\s*(?:\+|and|aur)?\s*)?(?:(\d+(?:\.\d+)?)\s*%\s*gst|gst\s*(\d+(?:\.\d+)?)\s*%?)/i);
    if (gstMatch) {
      const base = Number(gstMatch[1]);
      const disc = Number(gstMatch[2] || 0);
      const gst = Number(gstMatch[3] || gstMatch[4] || 18);
      const inter = /\b(igst|interstate|inter-state|inter)\b/i.test(raw);
      const calc = await offload('calc_lines', { items: [{ qty: 1, rate: base, discount: disc, gst }], interState: inter });
      const steps = [
        `1. Base amount ₹${base.toLocaleString('en-IN')}` + (disc > 0 ? ` minus ${disc}% discount = Taxable ₹${Number(calc.taxable).toLocaleString('en-IN')}.` : ` -> Taxable ₹${Number(calc.taxable).toLocaleString('en-IN')}.`),
        `2. Applied ${gst}% GST (${inter ? 'Inter-state IGST' : 'Intra-state CGST + SGST'}) = ₹${Number(calc.gst).toLocaleString('en-IN')}.`,
        `3. Final Invoice Total = ₹${Number(calc.total).toLocaleString('en-IN')}.`
      ];
      return {
        title: `GST Calculation (${gst}% ${inter ? 'IGST' : 'CGST+SGST'})`,
        summary: `Taxable ₹${Number(calc.taxable).toLocaleString('en-IN')} + GST ₹${Number(calc.gst).toLocaleString('en-IN')} = Total ₹${Number(calc.total).toLocaleString('en-IN')}`,
        reasoning: steps,
        metrics: [
          ['Taxable', `₹${Number(calc.taxable).toLocaleString('en-IN')}`],
          ...(inter
            ? [['IGST', `₹${Number(calc.igst ?? calc.gst).toLocaleString('en-IN')}`]]
            : [['CGST', `₹${Number(calc.cgst ?? (calc.gst / 2)).toLocaleString('en-IN')}`], ['SGST', `₹${Number(calc.sgst ?? (calc.gst / 2)).toLocaleString('en-IN')}`]]),
          ['Grand Total', `₹${Number(calc.total).toLocaleString('en-IN')}`]
        ],
        data: calc
      };
    }
    const marginMatch = raw.match(/\bbuy\s*(?:price|cost)?\s*[:=]?\s*(\d+(?:\.\d+)?)\b.*?\bsale\s*(?:price)?\s*[:=]?\s*(\d+(?:\.\d+)?)\b/i);
    if (marginMatch) {
      const buy = Number(marginMatch[1]);
      const sale = Number(marginMatch[2]);
      const profit = Math.round((sale - buy) * 100) / 100;
      const marginPct = sale > 0 ? Math.round((profit / sale) * 1000) / 10 : 0;
      const markupPct = buy > 0 ? Math.round((profit / buy) * 1000) / 10 : 0;
      return {
        title: 'Profit Margin & Markup Analysis',
        summary: `Profit ₹${profit.toLocaleString('en-IN')} (${marginPct}% margin on sale, ${markupPct}% markup on cost).`,
        reasoning: [
          `1. Subtracted Buy Cost (₹${buy}) from Sale Price (₹${sale}) = Profit ₹${profit}.`,
          `2. Margin % = Profit / Sale = ${marginPct}%; Markup % = Profit / Cost = ${markupPct}%.`
        ],
        metrics: [
          ['Buy Cost', `₹${buy.toLocaleString('en-IN')}`],
          ['Sale Price', `₹${sale.toLocaleString('en-IN')}`],
          ['Net Profit', `₹${profit.toLocaleString('en-IN')}`],
          ['Margin / Markup', `${marginPct}% / ${markupPct}%`]
        ],
        data: { buy, sale, profit, marginPct, markupPct }
      };
    }
    return null;
  }

  // Restrict automatic rewrites to unqualified FY totals. Keep dates, amounts,
  // named parties, combined topics and all mutations on the original parser.
  async function summaryQuestion(question) {
    const bare=question.normalize('NFC').toLowerCase().trim().replace(/[?!.।]+$/u,'')
      .replace(/^(?:please |can you show |show me |tell me |what is |मुझे |कृपया |mujhe |zara |मेरी कंपनी का )/u,'')
      .replace(/ (?:batao|dikhao|batyo|kitna hai|kitni hai|बताओ|दिखाओ|कितना है|कितनी है|बताइए|दिखाइए|for this year|in detail)$/u,'');
    const aliases={
      sales:['turnover','trurover','sales revenue','sales amount','sales turnover','kul sale','total bikri','कुल कारोबार','कारोबार','बिक्री की रकम'],
      expenses:['business spending','expenditure','total expenditure','expense summary','kharch','kharchon ka total','kitna kharch hua','व्यय','कारोबारी खर्च','खर्च का हिसाब'],
      stock:['inventory','stock valuation','stock ki value','stock ka hisab','स्टॉक की कीमत','माल की कीमत'],
      receivables:['customer dues','accounts receivable','outstanding sales','customer udhar','kitna paisa aana hai','बाकी रकम','ग्राहक का उधार'],
      gst:['total gst','gst ka hisab','जीएसटी का हिसाब','कुल जीएसटी']
    };
    const match=Object.keys(aliases).find(key=>aliases[key].includes(bare));
    if (!match) return question;
    const result=await offload('classify_intent',{text:bare},80).catch(()=>null);
    return result?.intent===match && result.confidence>=0.75 ? match : question;
  }

  // Online, account-local bag-of-words classifier. Only a verified FY report is
  // a label. Neither the user's text nor the returned numbers go into memory.
  const reportRoutes = Object.freeze({
    sales:'turnover', profit:'profit', due:'receivables', payables:'payables',
    expenses:'expenses', stock:'stock', gst:'gst', combined:'gst turnover',
    overview:'business summary', print_invoice:'print', view_invoice:'view'
  });
  const TEACH_TARGETS = Object.freeze({
    sales:{topic:'sales',route:'turnover'}, turnover:{topic:'sales',route:'turnover'},
    bikri:{topic:'sales',route:'turnover'}, 'बिक्री':{topic:'sales',route:'turnover'}, 'कारोबार':{topic:'sales',route:'turnover'},
    profit:{topic:'profit',route:'profit'}, 'net profit':{topic:'profit',route:'profit'},
    pnl:{topic:'profit',route:'profit'}, 'p&l':{topic:'profit',route:'profit'},
    munafa:{topic:'profit',route:'profit'}, fayda:{topic:'profit',route:'profit'},
    loss:{topic:'profit',route:'profit'}, 'मुनाफा':{topic:'profit',route:'profit'},
    'लाभ':{topic:'profit',route:'profit'}, 'प्रॉफिट':{topic:'profit',route:'profit'}, 'नुकसान':{topic:'profit',route:'profit'},
    gst:{topic:'gst',route:'gst'}, 'जीएसटी':{topic:'gst',route:'gst'}, tax:{topic:'gst',route:'gst'},
    stock:{topic:'stock',route:'stock'}, inventory:{topic:'stock',route:'stock'},
    'स्टॉक':{topic:'stock',route:'stock'}, 'माल':{topic:'stock',route:'stock'},
    expenses:{topic:'expenses',route:'expenses'}, expense:{topic:'expenses',route:'expenses'},
    kharcha:{topic:'expenses',route:'expenses'}, kharch:{topic:'expenses',route:'expenses'},
    'खर्च':{topic:'expenses',route:'expenses'}, 'व्यय':{topic:'expenses',route:'expenses'},
    receivables:{topic:'due',route:'receivables'}, due:{topic:'due',route:'receivables'},
    dues:{topic:'due',route:'receivables'}, udhar:{topic:'due',route:'receivables'},
    baki:{topic:'due',route:'receivables'}, bakaya:{topic:'due',route:'receivables'},
    'बकाया':{topic:'due',route:'receivables'}, 'बाकी':{topic:'due',route:'receivables'}, 'उधार':{topic:'due',route:'receivables'},
    payables:{topic:'payables',route:'payables'}, suppliers:{topic:'payables',route:'payables'},
    'supplier due':{topic:'payables',route:'payables'}, 'dena':{topic:'payables',route:'payables'},
    'business summary':{topic:'overview',route:'business summary'},
    summary:{topic:'overview',route:'business summary'}, overview:{topic:'overview',route:'business summary'},
    'सारांश':{topic:'overview',route:'business summary'},
    'gst turnover':{topic:'combined',route:'gst turnover'}, 'turnover gst':{topic:'combined',route:'gst turnover'},
    print:{topic:'print_invoice',route:'print'}, 'प्रिंट':{topic:'print_invoice',route:'print'},
    view:{topic:'view_invoice',route:'view'}, 'देखो':{topic:'view_invoice',route:'view'}
  });
  const phraseKey = () => 'bc.chat.v1.' + scopeKey();
  const aliasKey = () => 'bc.alias.v1.' + scopeKey();
  function aliasMemory() {
    try {
      const map = JSON.parse(global.localStorage.getItem(aliasKey()) || '{}');
      return map && typeof map === 'object' && !Array.isArray(map) ? map : {};
    } catch { return {}; }
  }
  function saveAlias(phrase, route) {
    const clean = String(phrase || '').normalize('NFC').toLowerCase().trim().replace(/[?!.।]+$/u, '');
    if (!clean || clean.length > 60 || typeof route !== 'string' || !route || !preferences().chatLearning) return false;
    try {
      const map = aliasMemory();
      map[clean] = route;
      const entries = Object.entries(map).slice(-256);
      global.localStorage.setItem(aliasKey(), JSON.stringify(Object.fromEntries(entries)));
      return true;
    } catch { return false; }
  }
  function applyLearnedAliases(text) {
    if (!preferences().chatLearning) return text;
    const map = aliasMemory();
    const keys = Object.keys(map).sort((a, b) => b.length - a.length);
    if (!keys.length) return text;
    let out = String(text || '');
    for (const k of keys) {
      const escaped = k.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/\s+/g, '\\s+');
      const re = new RegExp(`(?<![\\p{L}\\p{M}\\p{N}_])${escaped}(?![\\p{L}\\p{M}\\p{N}_])`, 'giu');
      out = out.replace(re, map[k]);
    }
    return out;
  }
  function parseChatTeachCommand(question, unmatched) {
    const q = String(question || '').trim();
    const explicit = q.match(/^(?:remember|yaad rakho|याद रखो)\s*:?\s*(.+?)\s*=\s*(.+)$/iu);
    if (explicit) return { phrase: explicit[1], target: explicit[2] };
    const correction = q.match(/^(?:i meant|mera matlab|मेरा मतलब)\s*:?\s+(.+?)(?:\s+(?:hai|h|tha|था|है))?[.।!]?$/iu);
    if (correction && unmatched) return { phrase: unmatched, target: correction[1] };
    const natural = q.match(/^(.+?)\s+(?:ka\s+matlab|का\s+मतलब|matlab|मतलब|means)\s+(.+?)(?:\s+(?:hai|h|hota hai|होता है|था|है))?[.।!]?$/iu);
    if (natural && !/\b(?:kya|what|does|why|kyun|kaise|how)\b/iu.test(natural[2])) {
      return { phrase: natural[1], target: natural[2] };
    }
    const equals = q.match(/^([\p{L}\p{M}][\p{L}\p{M}\s]{0,40}?)\s*=\s*([\p{L}\p{M}][\p{L}\p{M}\s&]{0,40}?)[.।!]?$/iu);
    if (equals && !/\b(?:qty|quantity|rate|price|gst|discount|date)\b/iu.test(equals[1])) {
      return { phrase: equals[1], target: equals[2] };
    }
    return null;
  }
  function phraseMemory() {
    try {
      const list=JSON.parse(global.localStorage.getItem(phraseKey()) || '[]');
      return Array.isArray(list) ? list.filter(row=>row && Object.hasOwn(reportRoutes,row.topic)
        && typeof row.key==='string' && Number.isInteger(row.count) && row.count>0).slice(-512) : [];
    } catch { return []; }
  }
  function clearPhrases() {
    global.localStorage.removeItem(phraseKey());
    global.localStorage.removeItem(aliasKey());
  }
  function learningStats() {
    const list=phraseMemory();
    return {phrases:Math.max(list.length, Object.keys(aliasMemory()).length), examples:list.reduce((sum,row)=>sum+row.count,0),
      days:state.aiProfile?.accountingDays || {}};
  }
  async function phraseFeatures(text) {
    if (!preferences().chatLearning || !getRuntimeContext().account) return null;
    const clean=text.normalize('NFC').toLowerCase().trim().replace(/[?!.।]+$/u,'');
    if (clean.length>120 || !/^[\p{L}\p{M}\s]+$/u.test(clean)) return null;
    if (/\b(?:today|yesterday|tomorrow|daily|weekly|year|month|week|aaj|kal|mahine|saal|trend|forecast|add|create|save|delete|edit|train|bill|invoice|customer|phone|email|supplier|product|find|search)\b|आज|कल|महीन|साल|हफ्त|रुझान|अनुमान|बिल|जोड़|बना|ग्राहक|हटा|फोन/u.test(clean)) return null;
    const filler=new Set('please show me tell what is how much my total mujhe zara batao batana bata dikhao dikha bataiye batayein dikhaiye kitna kitni hua hui hai hain mera meri ka ki ke ko do de ab abhi kya ham hum hame hume कृपया मुझे कुल ज़रा बताओ बताइए दिखाओ दिखाइए कितना कितनी क्या हुआ है हैं मेरा मेरी'.split(' '));
    const tokens=[...new Set(clean.split(/\s+/u).filter(t=>t && !filler.has(t)))].sort();
    if (!tokens.length || tokens.length>6) return null;
    const raw=JSON.stringify([scopeKey(),tokens]);
    if (global.crypto?.subtle) {
      const bytes=new TextEncoder().encode(raw);
      const hash=await global.crypto.subtle.digest('SHA-256',bytes);
      return Array.from(new Uint8Array(hash),n=>n.toString(16).padStart(2,'0')).join('');
    }
    let h1=0x811c9dc5, h2=0x811c9dc5;
    for (let i=0;i<raw.length;i++) {
      const c=raw.charCodeAt(i);
      h1=Math.imul(h1^c,0x01000193);
      h2=Math.imul(h2^(c+i),0x01000193);
    }
    return 'fnv:'+(h1>>>0).toString(16).padStart(8,'0')+(h2>>>0).toString(16).padStart(8,'0');
  }
  function trainPhrase(key,topic,explicit) {
    if (!key || !Object.hasOwn(reportRoutes,topic) || !preferences().chatLearning) return false;
    const memory=phraseMemory();
    const same=memory.find(r=>r.key===key && r.topic===topic);
    const next=memory.filter(r=>r.key!==key || (!explicit && r.topic!==topic));
    next.push({key,topic,count:Math.min(65535,(same?.count || 0)+1)});
    try {
      global.localStorage.setItem(phraseKey(),JSON.stringify(next.slice(-512)));
      return true;
    } catch { return false; }
  }

  // Only the last, uncommitted invoice can be revised. Send a fresh chat
  // question so all validation, matching and preview tokens are renewed.
  function reviseInvoice(question, draft) {
    if (!draft || draft.scope!==scopeKey() || Date.now()-draft.at>900000) return null;
    const record={...draft.record}, items=(record.items || []).map(item=>({...item}));
    const field=question.match(/^(mobile|phone|state|satat|address|date|gstin|मोबाइल|राज्य|पता)\s*[:=]?\s+([^,;\n]+)$/iu);
    const quantity=question.match(/^(.+?)\s+(?:ki\s+|की\s+)?(?:qty|quantity|मात्रा)\s+(\d+(?:\.\d+)?)(?:\s+(?:karo|kar do|करो))?$/iu);
    const remove=question.match(/^(?:remove|hatao|हटाओ)\s+(.+)$/iu);
    let extra='';
    const retry=text=>({text,draft,discard:true});
    if (field) {
      const key=field[1].toLowerCase();
      record[({mobile:'phone',मोबाइल:'phone',satat:'state',राज्य:'state',पता:'address'})[key] || key]=field[2];
    } else if (draft.needPhone && /^\+?[\d ()-]+$/.test(question)) {
      record.phone=question;
    } else if (quantity || remove) {
      const name=(quantity || remove)[1].trim().toLowerCase();
      const matches=items.filter(item=>item.name.toLowerCase()===name);
      if (matches.length!==1) return retry('इस नाम की एक ही लाइन होनी चाहिए। बिल में लिखा पूरा प्रोडक्ट नाम भेजें।');
      if (remove) items.splice(items.indexOf(matches[0]),1);
      else {
        if (!(Number(quantity[2])>0)) return retry('मात्रा शून्य से अधिक रखें।');
        matches[0].qty=quantity[2];
      }
    } else if (!/^(?:please|create|craete|make|new|बनाओ|bill|invoice|add\s+(?:customer|product|bill|invoice))\s|(?:ka|का)\s+(?:bill|invoice|बिल)\s|[?？]$/iu.test(question) &&
      /(?:[*×]|\s+x|\s+qty)\s*\d/i.test(question)) {
      extra=question.replace(/^(?:add|aur|और|जोड़ो)\s+/iu,'');
    } else return null;
    if (draft.needPhone && !record.phone) return retry('पहले सही मोबाइल नंबर भेजें।');
    const parts=[record.customer,...items.map(i=>i.name+' *'+i.qty+(i.rate!=null?' @'+i.rate:''))];
    for (const key of ['state','phone','address','date','gstin']) {
      if (record[key]) parts.push(key+' '+record[key]);
    }
    if (extra) parts.push(extra);
    return {question:'create bill '+parts.join(', ')};
  }

  // Conversation uses accounting tools only. Administrative commands stay in Settings.
  // Compose a typed report from independent question slots. Never forward SQL.
  function planReport(raw){
    let q=raw.trim().replace(/[?।]+$/u,'').replace(/^(?:show me|show|please|mujhe|मुझे)\s+/iu,'')
      .replace(/\s+(?:dikhao|batao|बताओ|दिखाओ|hai|hain|हैं)$/iu,'').trim();
    if(q.length>300 || /[;\x00-\x1f]/.test(q)) return null;
    const plan={};
    function take(re){
      const match=q.match(re);
      if(match) q=q.replace(re,' ').trim().replace(/\s+/g,' ');
      return match;
    }
    const compare=take(/\s+(\d{4}-\d\d)\s+(?:vs\.?|versus|और|aur|and)\s+(\d{4}-\d\d)$/iu);
    if(compare){
      plan.months=compare.slice(1);
      plan.group='month';
      q=q.replace(/^(?:compare|तुलना)\s+/iu,'');
    }
    const dates=take(/(?:^|\s)(?:from\s+)?(\d{4}-\d\d-\d\d)\s+(?:to|se|से)\s+(\d{4}-\d\d-\d\d)(?:\s+(?:tak|तक))?(?=\s|$)/iu);
    if(dates) [plan.from,plan.to]=dates.slice(1);
    const threshold=take(/\s+(above|below|over|under|more than|less than)\s+₹?(\d+(?:\.\d{1,2})?)$/iu);
    if(threshold) plan[/below|under|less/i.test(threshold[1])?'below':'above']=threshold[2];
    const rank=take(/^(top|bottom)\s+(\d{1,2})\s+/i);
    if(rank){
      plan.limit=Number(rank[2]);
      plan.order=rank[1].toLowerCase()==='top'?'desc':'asc';
    }
    const monthly=take(/(?:^|\s)(monthly|month wise|महीनेवार)(?=\s|$)/iu);
    const metric=take(/(?:^|\s)(average|avg|sum|total|count|max|min|kitne|कितने|औसत|कुल)(?=\s|$)/iu);
    const m=metric?.[1].toLowerCase();
    plan.metric=({average:'avg',kitne:'count','कितने':'count','औसत':'avg','कुल':'sum',total:'sum'})[m]||m||'sum';
    const groups=take(/\s+by\s+(customer|supplier|month|category|method|state|date)$/i);
    const ranked=q.match(/^(customers?|suppliers?)(?:\s+by\s+(sales|purchases))?$/i);
    if(rank && ranked){
      const buyer=/^customer/i.test(ranked[1]);
      q=buyer?'sales':'purchases';
      if(groups || (ranked[2] && ranked[2].toLowerCase()!==q)) return null;
      plan.group=buyer?'customer':'supplier';
    }
    if(groups && plan.months) return null;
    if(groups) plan.group=groups[1].toLowerCase();
    if(monthly){
      if(plan.group) return null;
      plan.group='month';
    }
    const named=q.match(/^(.+?)\s+(?:ki|ka|ke|की|का|के)\s+(sales|bikri|बिक्री|purchases|खरीद)$/iu);
    const english=q.match(/^(sales|purchases)\s+(?:for|of)\s+(.+)$/iu);
    if(named || english){
      const value=named?named[1]:english[2];
      q=named?named[2]:english[1];
      if(value.length>120 || /[<>=?]|\d{4}-\d{1,2}/.test(value)) return null;
      plan.where={[/purchases|खरीद/iu.test(q)?'supplier':'customer']:value};
    }
    const source=new Map([['sales','invoices'],['bikri','invoices'],['बिक्री','invoices'],['invoices','invoices'],['purchases','purchases'],['खरीद','purchases'],['payments','payments'],['expenses','expenses'],['खर्च','expenses'],['customers','customers'],['suppliers','suppliers'],['products','products']]);
    plan.collection=source.get(q.toLowerCase());
    if(!plan.collection || (rank && !plan.group)) return null;
    if(!plan.group && !dates && !english && !named && !threshold && (!metric || plan.metric==='sum')) return null;
    if(plan.metric!=='count'){
      if(['products','customers','suppliers'].includes(plan.collection)) return null;
      plan.field=['invoices','purchases'].includes(plan.collection)?'total':'amount';
    }
    return plan;
  }
  let recentReport=null;
  function firstTotal(question){
    const q=question.toLowerCase().replace(/[०-९]/g,d=>'०१२३४५६७८९'.indexOf(d)).replace(/[?।!]+$/u,'');
    const match=q.match(/(?:^|\s)(?:first|pah[ae]le|pehle|pahle|पहले|पहली|प्रथम)\s*(\d+)(?=\s|$)/u);
    if(!match || !/(?:total|sum|टोटल|कुल|जोड़)/u.test(q)) return null;
    const first=Number(match[1]);
    if(first<1 || first>10000) return {text:'1 से 10,000 तक रिकॉर्ड चुनें।'};
    const source=q.replace(match[0],' ').split(/\s+/).filter(w=>w && !/^(?:total|sum|टोटल|कुल|जोड़|का|के|की|को|ka|ke|ki|ko|of|the|records?|rows?|रिकॉर्ड|निकालो|बताओ|batao|nikalo|nikal|kar|de|dijiye|निकाल|कर|दे|दीजिए|dikhao|show|me|करो|karo|do|दो|uske|उसके|इनमें|से|se|में|in|please)$/u.test(w)).join(' ');
    const names={sales:'invoices',bikri:'invoices',बिक्री:'invoices',बिल:'invoices',इनवॉइस:'invoices',invoice:'invoices',invoices:'invoices',bill:'invoices',bills:'invoices',खरीद:'purchases',purchase:'purchases',purchases:'purchases',payment:'payments',payments:'payments',भुगतान:'payments',expense:'expenses',expenses:'expenses',खर्च:'expenses'};
    if(!source && recentReport?.scope===scopeKey()) return {plan:{...recentReport.base,first}};
    const collection=Object.hasOwn(names,source)?names[source]:null;
    if(!collection) return {text:'किसका टोटल चाहिए? जैसे पहले 100 बिल का टोटल या first 50 payments total।'};
    return {plan:{collection,metric:'sum',field:['payments','expenses'].includes(collection)?'amount':'total',first}};
  }
  async function chat(raw, context = {}) {
    const ctx = getRuntimeContext();
    let question = String(raw || '').trim();
    if (/^(?:hi+|hello|hey|namaste|नमस्ते)[.! ]*$/iu.test(question)) return {text:'नमस्ते! क्या जानना चाहते हैं?'};
    if (!ctx.authenticated) return {text:'अपने खाते के रिकॉर्ड देखने के लिए पहले साइन इन करें।'};
    if(/^(?:(?:तुमने |आज |अब तक )?क्या सीखा|(?:tumne |aaj )?kya s(?:ee|i)kha|self study|what did you learn)[?।! ]*$/iu.test(question)){
      const notes=studyNotes(businessReport());
      return {text:notes.join('\n') || (preferences().businessLearning?'अभी अभ्यास के लिए पर्याप्त हिसाब नहीं मिला।':'अकाउंटिंग अभ्यास बंद है।')};
    }
    const subset=firstTotal(question);
    recentReport=null;
    if(subset?.text) return subset;
    const plan=subset?.plan || planReport(question);
    if(!plan && /(?:sales|purchases|bikri|payments|expenses|बिक्री|खरीद)/iu.test(question)
        && /\d{4}-\d{1,2}/.test(question) && !/^(?:add|create|craete|make|new)\s/i.test(question)){
      return {text:'तारीख और रिपोर्ट जाँचें। जैसे monthly sales from 2026-04-01 to 2026-06-30 या compare sales 2026-04 vs 2026-05'};
    }
    if(plan){
      let report=await callTool('db.report',plan,{priority:'critical'});
      recentReport=null;
      if(['invoices','purchases','expenses','payments'].includes(plan.collection) && !plan.months){
        const {collection,where,from,to,above,below}=plan;
        const field=['payments','expenses'].includes(collection)?'amount':'total';
        recentReport={scope:scopeKey(),base:{collection,field,metric:'sum',where,from,to,above,below}};
      }
      if(plan.first && preferences().businessLearning && business?.learnParts(scopeKey(),plan,report)){
        report={...report,answer:report.answer+' · MCP ने हिस्सों का जोड़ भी जाँचा'};
      }
      return {text:[report.answer,...(report.rows||[]).map(row=>row.join(' — '))].join('\n')};
    }
    const prefixes = {customers:'add customer ',products:'add product ',invoices:'create bill ',lookup:'invoice '};
    if (/^(cancel|stop|रद्द|रहने दो)$/iu.test(question)) return {text:'ठीक है।',discard:true};
    const edit=reviseInvoice(question,context.draft);
    if (edit?.text) return edit;
    if (edit) question=edit.question;
    const follow = edit ? null : context.follow;
    if (Object.hasOwn(prefixes,follow) && !/^(?:add|create|new|make|craete|show|total|कुल|kitna|what|how|दिखाओ|बनाओ)\s|[?？]$/iu.test(question)) {
      if (follow==='lookup') {
        if (/^[\p{L}\d._/-]+$/u.test(question) && /\d/.test(question)) question=prefixes.lookup+question;
      } else if (!/^(?:gst|turnover|sales|stock|profit|बिक्री|खर्च|बकाया)$/iu.test(question)) {
        question=prefixes[follow]+question;
      }
    }
    const creating=/(?:ka|का)\s+(?:invoice|bill|बिल)\s+(?:banao|बनाओ|बनाएं)/iu.test(question) || /^(?:(?:please )?(?:add|create|new|make|craete|banao|banaye|जोड़ो|जोड़ें|नया|बनाओ|बनाएं)\s|(?:bill|invoice|customer|product|बिल|ग्राहक|प्रोडक्ट)\s+(?:banao|add|बनाओ|जोड़ो))/iu.test(question);
    const aboutInvoice=/(?:\b(?:invoice|invioce|nivoice|bill)\b|बिल|इनवॉइस|इनवाइस|^(?:details?|डिटेल|इसका बकाया|iska due|iska total|iska gst))/iu.test(question);
    const namedOrList=/\b(?:total|all|list|last|latest|customer|for|of)\b|सभी|(?:का|के|की|ka|ke|ki) (?:invoice|bill|बिल)/iu.test(question);
    if (!creating && aboutInvoice && !namedOrList && !/\d/.test(question)) {
      const ref=context.openInvoice || context.lastInvoice;
      if (!ref) return {text:'किस बिल की जानकारी चाहिए? उसका नंबर लिखें।',follow:'lookup'};
      question='invoice '+ref+' details';
    }
    // Use the worker to route named lookups, with an explicit collection boundary.
    // Neither a classifier score nor chat text can authorize a write.
    const lookup = question.match(/^(search|find|lookup|dhundo)\s+(customer|product|supplier)\s+(.+)$/iu)
      || question.match(/^()(ग्राहक|प्रोडक्ट|सप्लायर|customer|product|supplier)\s+(.+?)\s+(?:खोजें|ढूँढो|dhundo|khojo)$/iu);
    if (!creating && lookup) {
      const scope=scopeKey();
      const prediction=await offload('classify_intent',{text:question},80).catch(()=>null);
      if (scope!==scopeKey()) throw new Error('Workspace changed.');
      const collection=({'ग्राहक':'customers','प्रोडक्ट':'products','सप्लायर':'suppliers'})[lookup[2]] || lookup[2].toLowerCase()+'s';
      const slow=preferences().adaptive && (state.workerAnalysis?.recommendedPageSizes?.[collection]===10 || state.readLatency>800);
      const limit=!slow && prediction?.intent==='search' && prediction.confidence>=0.75 ? 6 : 3;
      const result=await callTool('db.search',{collection,query:lookup[3].trim(),limit});
      const rows=(result.records || []).map(r=>collection==='products'
        ? [r.name,r.sku,r.sale!=null?'Sale '+r.sale:'',r.stock!=null?'Stock '+r.stock:''].filter(Boolean)
        : [r.name,r.phone,r.email,r.address].filter(Boolean));
      return {text:rows.map(row=>row.join(' · ')).join('\n') || 'इस नाम से कोई रिकॉर्ड नहीं मिला।'};
    }
    if (!creating && /^(?:₹|rs\.?\s*)?\d/i.test(question) && /%/.test(question)) {
      const math=await tryOfflineMathReasoning(question);
      if (math) return {text:math.summary};
    }
    const language = /[\u0900-\u097f]|\b(?:kita|kitna|kitni|batao|batyo|banao|dikhao|mai|ka|ki|labh|munafa|matlab)\b/iu.test(raw)
      ? 'hi' : global.BillCraftLanguage?.appLanguage?.() || 'en';
    const scope=scopeKey();
    const teach=parseChatTeachCommand(question, context.unmatched);
    const phrase=teach ? teach.phrase.trim() : question;
    const key=creating || aboutInvoice ? null : await phraseFeatures(phrase).catch(()=>null);
    if (scope!==scopeKey()) throw new Error('Workspace changed.');
    let taughtTarget = null;
    if (teach) {
      if (!preferences().chatLearning) return {text:'पहले AI Settings में Chat Learning चालू करें।'};
      if (!phrase || phrase.length > 60) return {text:'छोटा नाम लिखें (60 अक्षरों तक), जैसे "labh matlab profit"।'};
      if (/\b(?:sales|gst|stock|turnover|expenses|receivables|profit|pnl|bikri|kharcha|bakaya|summary|due)\b|बिक्री|खर्च|बकाया|जीएसटी|स्टॉक/iu.test(phrase))
        return {text:'इस शब्द का पहले से अर्थ है। कोई अलग नाम चुनें।'};
      const targetKey=teach.target.normalize('NFC').toLowerCase().trim().replace(/[?!.।]+$/u,'');
      taughtTarget=Object.hasOwn(TEACH_TARGETS, targetKey) ? TEACH_TARGETS[targetKey] : null;
      if (!taughtTarget) return {text:'रिपोर्ट या एक्शन का नाम लिखें — profit, turnover/sales, GST, stock, expenses, receivables, payables, business summary, print या view।'};
      question=taughtTarget.route;
    } else if (!creating) {
      const aliased = applyLearnedAliases(question);
      question = aliased !== question ? aliased : await summaryQuestion(question);
      if (scope!==scopeKey()) throw new Error('Workspace changed.');
      if (key && question===phrase && preferences().chatLearning) {
        const matches=phraseMemory().filter(row=>row.key===key);
        // Ambiguous labels go back to the normal parser, never to a guessed report.
        if (matches.length===1) {
          question=reportRoutes[matches[0].topic];
        }
      }
    }
    const history=Array.isArray(context.history)?context.history.slice(-10).map(entry=>({
      role:entry?.role==='assistant'?'assistant':'user',
      ...(entry?.role==='assistant'&&entry?.context&&typeof entry.context==='object'?{context:entry.context}:{})
    })):[];
    const chatContext=context.context&&typeof context.context==='object'?{...context.context}:{};
    if(!chatContext.invoiceId && !chatContext.invoiceNo && (context.openInvoice || context.lastInvoice)
        && /^(?:print|view|प्रिंट|देखो)\b/iu.test(question)) {
      chatContext.invoiceNo=context.openInvoice || context.lastInvoice;
    }
    const askArgs = {question,language,learnPattern:!!preferences().chatLearning,history,context:chatContext};
    if (taughtTarget && phrase) {
      askArgs.teach = { phrase: phrase.normalize('NFC').toLowerCase(), target: taughtTarget.route, topic: taughtTarget.topic };
    }
    const reply = await callTool('chat.ask', askArgs, {priority:'critical'});
    if (scope!==scopeKey()) throw new Error('Workspace changed.');
    const parts = [reply.answer || 'थोड़ा और विवरण लिखें।'];
    if(reply.verifiedTopic==='sales' || reply.verifiedTopic==='expenses'){
      const sales=reply.verifiedTopic==='sales';
      recentReport={scope,base:{collection:sales?'invoices':'expenses',field:sales?'total':'amount',metric:'sum'}};
    }
    const savedTopic = taughtTarget ? taughtTarget.topic : (reply.autoAction || reply.verifiedTopic);
    const savedAlias = taughtTarget ? saveAlias(phrase, taughtTarget.route) : false;
    const savedPhrase = trainPhrase(key, savedTopic, Boolean(teach));
    const saved = Boolean(savedAlias || savedPhrase);
    if (teach) parts.unshift(saved ? `यह नाम याद रख लिया है: "${phrase}" = ${taughtTarget.route}।` : 'यह नाम सेव नहीं हो सका।');
    for (const row of (reply.rows || [])) {
      if (Array.isArray(row)) parts.push(row.join(' — '));
    }
    const unmatched=reply.understood===false && key && !teach ? phrase : undefined;
    if (unmatched) parts.push(`अर्थ सिखाने के लिए लिखें — "${unmatched} matlab profit" या "मेरा मतलब खर्च है"।`);
    const record=reply.partial || (reply.proposal?.collection==='invoices' ? reply.proposal.record : null);
    const draft=record ? {record,scope,at:Date.now(),needPhone:reply.needPhone} : undefined;
    if (reply.proposal?.collection==='invoices' && record?.items?.length) {
      const name=record.items[0].name;
      parts.push('सुधार के लिए लिखें “'+name+' qty 5” या “remove '+name+'”।');
    }
    return {draft,discard:Boolean(edit || reply.partial),text:parts.join('\n'),proposal:reply.proposal,follow:reply.continue,
      invoiceNo:reply.invoiceNo,invoiceId:reply.invoiceId,amountDue:reply.amountDue,intent:reply.intent,
      verifiedTopic:reply.verifiedTopic,actions:reply.actions,autoAction:reply.autoAction,unmatched};
  }

  async function executeNaturalCommand(rawText) {
    const text = String(rawText || '').trim();
    const lower = text.toLowerCase();
    const ctx = getRuntimeContext();
    const fy = ctx.fy;
    const appLang = typeof global.BillCraftLanguage?.appLanguage === 'function' ? global.BillCraftLanguage.appLanguage() : 'en';

    // 1. Offline/Instant GST or Margin Math Reasoning
    const mathAnswer = await tryOfflineMathReasoning(text);
    if (mathAnswer) return mathAnswer;

    // 2. Explicit Brain Training / Worker Simulation / Queue System Commands
    if (/^\s*(train|retrain|sgd|epoch)\b/i.test(lower)) {
      return await trainOnBaseDatabase();
    }

    if (/^\s*(simulate|benchmark|test worker|worker test)\b/i.test(lower)) {
      const sampleItems = Array.from({ length: 24 }, (_, idx) => ({
        qty: (idx % 4) + 1,
        rate: 250 + idx * 15,
        discount: idx % 5,
        gst: [5, 12, 18, 28][idx % 4]
      }));
      const t0 = performance.now();
      const { chunks } = await callTool('queue.split_chunks', { items: sampleItems, chunkSize: 6 });
      const chunkResults = await runParallel(chunks, slice => offload('calc_lines', { items: slice, interState: false }), { concurrency: state.maxConcurrency });
      const total = chunkResults.reduce((acc, r) => acc + Number(r?.total || 0), 0);
      const elapsed = Math.round((performance.now() - t0) * 100) / 100;
      return {
        title: `Parallel Worker Simulation (${chunks.length} chunks across ${state.maxConcurrency} lanes)`,
        summary: `24 GST lines split into ${chunks.length} chunks & computed off-thread in ${elapsed} ms · Grand Total: ₹${total.toLocaleString('en-IN')}`,
        reasoning: [
          `1. Split 24 invoice lines into ${chunks.length} bounded chunks via Web Worker.`,
          `2. Dispatched chunks concurrently across ${state.maxConcurrency} parallel lanes in ${elapsed} ms.`
        ],
        data: { elapsedMs: elapsed, lanesUsed: state.maxConcurrency, chunks: chunks.length, grandTotal: Math.round(total * 100) / 100 }
      };
    }

    // 2B. Technical Self-Awareness / Self-Diagnosis / Reconciliation / Compound Goal Commands
    if (/^\s*(capabilities|limitations|what can you do|self[- ]?awareness)\b/i.test(lower)) {
      const caps = getCapabilities();
      return {
        title: 'Technical Capabilities & Boundaries',
        summary: `Independent: ${caps.independent.length} · PHP API: ${caps.requiresPhpApi.operations.length} · Admin-gated: ${caps.requiresAdminAuth.operations.length} (non-conscious software subsystem).`,
        reasoning: ['1. Inspected verified local and server tool contracts.', '2. Separated independent, PHP-API, and owner-authorized boundaries.'],
        data: caps
      };
    }

    if (/^\s*(diagnose ai|self[- ]?diagnose|mind check)\b/i.test(lower)) {
      const diag = await selfDiagnose();
      return {
        title: `Autonomous Self-Diagnosis (${diag.status})`,
        summary: diag.issues.length ? diag.issues.map(i => `${i.domain}: ${i.probableCause}`).join(' · ') : 'MCP AI & Security AI internals, memory digests, and dependencies are healthy.',
        reasoning: diag.issues.length ? diag.issues.flatMap(i => i.recoveryOptions || []) : ['All model digests, knowledge versions, and budgets verified.'],
        data: diag
      };
    }

    // 3. Standalone (No MySQL Connected) Honest Mode
    if (!ctx.authenticated) {
      await syncWorkerMemory();
      if (/\b(learn|learning|brain|capacity|tier|profile|trained|status)\b/i.test(lower)) {
        return {
          title: 'Pre-Trained 10 MiB + 5 MiB AI Brain (Standalone Mode)',
          summary: `SGD Epoch #${state.stats.sgdEpochs} · Capacity: Tier ${BASE_PROFILE.capacityTier} (${state.maxConcurrency} lanes) · Lv.${BASE_PROFILE.learningLevel} (${BASE_PROFILE.experienceCount} XP).`,
          reasoning: [
            '1. Loaded weights trained on synthetic transactions and Hindi, Hinglish and English examples.',
            '2. Live MySQL database is not connected yet, so live record queries are paused.'
          ],
          metrics: [
            ['Capacity', `Tier ${BASE_PROFILE.capacityTier} (${BASE_PROFILE.capacityLabel})`],
            ['SGD Epochs', `#${state.stats.sgdEpochs}`],
            ['Experience', `${BASE_PROFILE.experienceCount} XP`]
          ],
          data: BASE_PROFILE
        };
      }
      return {
        title: 'Live MySQL Database Not Connected',
        summary: `Abhi koi live MySQL database connected nahi hai, isliye main "${text}" ke liye aapke live bills/customers/accounts nahi padh sakta. Pehle MySQL database connect karein — ya offline GST/margin math (jaise "10000 par 18% gst") aur "simulate" test karein.`,
        reasoning: [
          '1. Checked runtime connection context: authenticated = false.',
          '2. Refused to guess or return fake numbers without a live database.'
        ],
        followUps: ['10000 par 18% gst', 'buy 1200 sale 1500', 'simulate']
      };
    }

    // 4. Connected Base MySQL Database Commands
    if (/^\s*(learn|learning|brain|capacity|memory|profile)\b/i.test(lower)) {
      await flushLearningBuffer();
      const prof = await callTool('learn.profile', {}, { financialYear: fy });
      return {
        title: `Self-Learning AI Brain (${fy})`,
        summary: `Capacity: Tier ${prof.capacityTier} (${prof.capacityLabel}, ${prof.concurrencyLimit} lanes) · SGD Epoch #${prof.brain?.epochs || state.stats.sgdEpochs} · Lv.${prof.learningLevel} (${prof.experienceCount} XP)`,
        reasoning: [
          `1. Read persisted AI memory from billcraft_micro_ai_memory for ${fy}.`,
          `2. Active policy uses ${prof.concurrencyLimit} parallel lanes and ${prof.chunkBudgetMs}ms chunk budget.`
        ],
        data: prof
      };
    }

    if (/^\s*(manage|manage\s+data|data\s+manage|db\s+enter|enter\s+db|flow|pipeline)\b/i.test(lower)) {
      const res = await callTool('data.manage', {}, { financialYear: fy });
      absorbMicroAiEnvelope(res);
      return {
        title: `MCP Data Management (${ctx.database} · ${fy})`,
        summary: (res.managedActions?.length ? res.managedActions.join(' · ') + ' | ' : '') + (res.insights || []).map(i => i.message).join(' · '),
        reasoning: [
          `1. Embedded inside connected MySQL DB '${ctx.database}' (billcraft_micro_ai_memory & billcraft_micro_ai_events).`,
          `2. Processed MCP traffic (${state.stats.mcpOutbound} out / ${state.stats.mcpInbound} in).`,
          `3. Inspected deltas, search queues, stale cache, low stock, and receivables using Micro-AI reasoning.`
        ],
        metrics: [
          ['DB Score', `${res.diagnosis?.score ?? 100}/100`],
          ['Outbound Hops', `${state.stats.mcpOutbound}`],
          ['Inbound Hops', `${state.stats.mcpInbound}`],
          ['Events Logged', `${(res.recentEvents || []).length}`]
        ],
        rows: (res.recentEvents || []).slice(0, 6).map(ev => [`[${ev.stage}] ${ev.action}`, ev.note]),
        data: res
      };
    }

    if (/^\s*(heal|auto\s*optimize|repair)\b/i.test(lower)) {
      if (ctx.role !== 'admin') {
        const diag = await callTool('optimize.diagnose', {}, { financialYear: fy });
        return { title: 'Read-Only Diagnosis', summary: `Score ${diag.score}/100 (Auto-heal is owner-only).`, data: diag };
      }
      await flushLearningBuffer();
      const res = await callTool('optimize.auto_heal', {}, { financialYear: fy });
      return {
        title: `Auto-Optimize Complete (${res.elapsedMs} ms)`,
        summary: res.applied?.length ? res.applied.join(' · ') : 'Everything on your base database is already optimal.',
        reasoning: [
          '1. Verified delta projections & master rollup consistency.',
          '2. Pruned expired report cache & advanced bounded search-index batch.'
        ],
        data: res
      };
    }

    if (/^\s*(queue|lanes|mcp stats)\b/i.test(lower)) {
      const q = await callTool('queue.status', {}, { financialYear: fy });
      return {
        title: 'MCP Queue & Capacity Telemetry',
        summary: `Lanes: ${state.activeCount}/${state.maxConcurrency} · Epoch #${state.stats.sgdEpochs} · Routed: ${state.stats.commandsRouted} · Prefetch Hits: ${state.stats.prefetchHits}`,
        data: { clientStats: state.stats, workerAnalysis: state.workerAnalysis, serverQueue: q }
      };
    }

    if (/^\s*(search|find|lookup|dhundo)\s+/i.test(lower)) {
      const q = text.replace(/^\s*(search|find|lookup|dhundo)\s+/i, '').trim();
      const batch = await batchCall([
        { id: 'products', tool: 'db.search', args: { collection: 'products', query: q, limit: 5 } },
        { id: 'customers', tool: 'db.search', args: { collection: 'customers', query: q, limit: 5 } },
        { id: 'suppliers', tool: 'db.search', args: { collection: 'suppliers', query: q, limit: 5 } }
      ], { financialYear: fy });
      const rows = [];
      for (const r of batch) {
        for (const rec of (r.result?.records || [])) {
          rows.push([`${r.id}: ${rec.name || rec.id}`, rec.phone || (rec.sale ? `₹${rec.sale}` : 'Matched')]);
        }
      }
      return {
        title: `Parallel Multi-Table Search: "${q}"`,
        summary: batch.map(r => `${r.id}: ${(r.result?.records || []).length} matches (${r.elapsedMs} ms)`).join(' · '),
        reasoning: [`1. Split search "${q}" into 3 parallel MCP queries (products, customers, suppliers).`],
        rows: rows.slice(0, 8),
        data: batch
      };
    }

    if (/^\s*(reconcile|audit books|consistency check)\b/i.test(lower)) {
      const rec = await callTool('ai.reconcile', {}, { financialYear: fy });
      return {
        title: `Financial Reconciliation (${fy}) — ${rec.status}`,
        summary: rec.anomalies?.length ? `${rec.anomalies.length} discrepancy area(s) flagged for review (read-only; 0 records modified).` : 'Invoices, GST, stock, P&L, trial balance, and balance sheet checks reconciled cleanly.',
        reasoning: Object.entries(rec.checks || {}).map(([k, v]) => `${k}: ${v.ok ? 'OK' : 'Mismatch'}`),
        data: rec
      };
    }

    if (/^\s*plan\s+/i.test(lower) || (/\b(and|aur)\b/i.test(lower) && /\b(reconcile|diagnose|pnl|gst|stock)\b/i.test(lower) && !/^\s*calc\s+/i.test(lower))) {
      const goalText = text.replace(/^\s*plan\s+/i, '');
      const plan = planGoal(goalText, ctx);
      const exec = plan.feasible ? await executePlanWithCheckpoints(plan) : { ok: false, skipped: true };
      return {
        title: `Goal Plan (${plan.subtaskCount} step${plan.subtaskCount === 1 ? '' : 's'})`,
        summary: exec.ok ? `Executed ${plan.subtaskCount} verified step(s) with checkpointing.` : `Planned ${plan.subtaskCount} step(s); feasible=${plan.feasible}.`,
        reasoning: plan.steps.map((s, idx) => `${idx + 1}. ${s.title} [${s.permission}]`),
        data: { plan, execution: exec }
      };
    }

    if (/^\s*calc\s+/i.test(lower)) {
      const slices = [];
      if (/pnl|profit/.test(lower)) slices.push('pnl');
      if (/gst/.test(lower)) slices.push('gst');
      if (/stock/.test(lower)) slices.push('stock');
      if (/receivable/.test(lower)) slices.push('receivables');
      if (/payable/.test(lower)) slices.push('payables');
      if (/tds/.test(lower)) slices.push('tds');
      if (!slices.length) slices.push('cards', 'pnl', 'gst', 'stock');
      const steps=mind?.plan(slices).steps||[slices];
      const res = reports ? (await reports.submit(steps,'high'))[0] :
        await callTool('calc.split_summary', { slices }, { financialYear: fy });
      return {
        title: `Split Calculation (${slices.join(', ')})`,
        summary: `Executed ${slices.length} calculation slices in ${fy}.`,
        data: res
      };
    }

    // 5. Full Multi-Step Database-Grounded Reasoning Engine (reason.ask)
    const reasoned = await callTool('reason.ask', { question: text, language: appLang }, { financialYear: fy });
    return {
      title: reasoned.title || `Micro-AI Reasoning (${fy})`,
      summary: reasoned.answer || 'Analysis complete.',
      reasoning: Array.isArray(reasoned.reasoning) ? reasoned.reasoning : [],
      metrics: Array.isArray(reasoned.metrics) ? reasoned.metrics : [],
      rows: Array.isArray(reasoned.rows) ? reasoned.rows : [],
      followUps: Array.isArray(reasoned.followUps) ? reasoned.followUps : [],
      data: reasoned
    };
  }

  // ─── 6. OPTIMIZER UI MODAL & LIVE BADGE ──────────────────────────────────
  async function openOptimizerModal() {
    if(!canManageAi())return;
    const host = document.getElementById('sharedModalHost');
    if (!host) return;
    host.innerHTML = `<div class="form-popup"><div class="popup-card" style="max-width:800px;max-height:90vh;overflow:auto">
      <button class="popup-close" onclick="closePopup('sharedModalHost')">&times;</button>
      <h2 style="margin:0 0 4px">⚡ Self-Learning Micro-AI Brain &amp; MCP Optimizer</h2>
      <p class="muted" style="margin:0 0 12px">10 MiB synthetic books · 5 MiB language examples · Learns from open pages when enabled.</p>
      <div id="bcMicroAiModalBody">Loading AI Brain &amp; Worker Telemetry…</div>
    </div></div>`;
    await renderOptimizerModalBody();
  }

  async function renderOptimizerModalBody() {
    if(!canManageAi())return;
    const body = document.getElementById('bcMicroAiModalBody');
    if (!body) return;
    const ctx = getRuntimeContext();
    try {
      initWorker();
      let diag = null;
      let analysis = null;

      if (ctx.authenticated) {
        [diag, analysis] = await Promise.all([
          callTool('optimize.diagnose', {}, { financialYear: ctx.fy }).catch(() => null),
          refreshAnalysis()
        ]);
      } else {
        analysis = await syncWorkerMemory();
      }

      if (!body.isConnected) return;

      const prof = diag?.aiProfile || state.aiProfile || BASE_PROFILE;
      const brain = analysis?.brain || prof.brain || BASE_PROFILE.brain;
      const capTier = prof.capacityTier || analysis?.capacityTier || BASE_PROFILE.capacityTier;
      const capLabel = prof.capacityLabel || analysis?.capacityLabel || BASE_PROFILE.capacityLabel;
      const learnLv = Math.max(Number(prof.learningLevel || 1), Number(analysis?.learningLevel || 1));
      const learnLabel = Number(analysis?.experienceCount || 0) > Number(prof.experienceCount || 0)
        ? (analysis?.learningLabel || 'Self-Optimizing')
        : (prof.learningLabel || 'Self-Optimizing');
      const expCount = Math.max(Number(prof.experienceCount || 0), Number(analysis?.experienceCount || 0));

      const isAdmin = ctx.role === 'admin';
      const collectionsSource = diag?.collectionCounts
        ? Object.entries(diag.collectionCounts).filter(([, cnt]) => cnt > 0).sort((a, b) => b[1] - a[1]).slice(0, 9)
        : Object.entries(BASE_PROFILE.collections).map(([k, v]) => [k, v.rows]);

      const findingsHtml = diag?.findings
        ? diag.findings.map(f => {
            const cls = f.severity === 'warn' ? 'status-overdue' : (f.severity === 'ok' ? 'status-paid' : 'status-pending');
            return `<div style="display:flex;align-items:center;gap:8px;margin:4px 0;font-size:12.5px">
              <span class="badge ${cls}">${escHtml(f.code)}</span><span>${escHtml(f.message)}</span></div>`;
          }).join('')
        : `<div class="info-callout" style="margin:0"><b>Standalone Pre-Trained Mode:</b> Abhi koi MySQL workspace connected nahi hai, isliye AI apne <b>10 MiB + 5 MiB trained dataset</b> (local page timing model) ke saath chal raha hai. MySQL se judte hi ye aapke base database par lagatar online train aur auto-improve karega.</div>`;

      const learnNotes = (prof.learningLog && prof.learningLog.length ? prof.learningLog : (analysis?.learningLog || BASE_PROFILE.learningLog)).slice(0, 9);
      const scoreDisplay = diag ? `${diag.score}/100` : 'Pre-Trained';
      const totalRowsDisplay = diag ? Number(diag.totalRecords || 0).toLocaleString('en-IN') : `${BASE_PROFILE.trainedOn.totalRecords.toLocaleString('en-IN')} (10 MiB + 5 MiB)`;

      const mcpCfg = getMcpConfig();
      const policy=decisionReport();
      const invoiceStats=invoiceMind&&getRuntimeContext().authenticated?invoiceMind.report(scopeKey()):null;
      const amountStats=amountMind&&getRuntimeContext().authenticated?amountMind.report(scopeKey()):null;
      const rules=businessReport();
      const ruleRows=rules.filter(r=>r.rule).map(r=>'<tr><td>'+escHtml(r.id)+'</td><td>'+escHtml(r.rule)+'</td><td>'+escHtml(r.status)+'</td><td>'+Number(r.passed)+' / '+Number(r.tests)+'</td></tr>').join('');
      const flowRows=flowReport().map(r=>'<tr><td>'+escHtml(r.id)+'</td><td>'+Number(r.calls)+'</td><td>'+Number(r.ms)+'</td><td>'+
        (r.id.endsWith('/render') ? '—' : Number(r.serverMs)+' / '+Number(r.sqlMs))+'</td><td>'+Number(r.rows)+'</td><td>'+
        (r.id.endsWith('/render') ? Number(r.cards)+' cards · '+Number(r.charts)+' charts · '+viewPlan(r.id.split('/')[0]).pageCap+' row cap'
          : Number(r.inputs)+' inputs · '+Number(r.parallel)+' concurrent · '+Math.round(r.bytes/1024)+' KiB · '+Number(r.failed)+' failures'+(r.checks?' · '+Number(r.checks)+' checks / '+Number(r.mismatches)+' mismatches':''))+'</td></tr>').join('');
      const deliveryRows = Object.entries(transferCosts())
        .filter(([key])=>key.startsWith('delivery.')).slice(-8)
        .map(([key,cost])=>{
          const name=key.slice('delivery.'.length);
          const plan=deliveryPlan(name);
          return '<tr><td>'+escHtml(name)+'</td><td>'+Number(cost?.ms||0)+' ms</td><td>'+
            plan.threshold/1024+' KiB</td><td>'+plan.target/1024+' KiB</td></tr>';
        }).join('');
      const apiTel = getApiTelemetry();
      const health=agentHealth(), queue=reports?.status();
      const neural=scopedMind()?.status(), measured=neural?.metrics?.candidate;
      const routeEstimate=neural?.lastPlan?.counterfactual?.kind==='historical-model-estimate'
        && Number.isFinite(neural.lastPlan.counterfactual.estimatedLatencyDeltaMs)
        ? neural.lastPlan.counterfactual : null;
      const apiRowsHtml = apiTel.actions.slice(0, 10).map(a => {
        const badgeCls = a.mcpTool
          ? (a.mcpRoutedCalls > 0 ? 'status-paid' : (a.readinessScore >= 75 ? 'status-paid' : 'status-pending'))
          : 'status-partial';
        const statusTxt = a.mcpRoutedCalls > 0
          ? `MCP Active (${a.mcpRoutedCalls})`
          : (a.mcpTool ? (a.readinessScore >= 75 ? 'MCP Ready' : 'Training') : (a.readOnly ? 'Shadow Learn' : 'Guarded API'));
        return `<tr><td><code>${escHtml(a.action)}</code></td><td style="text-align:right">${Number(a.calls || 0)}</td><td style="text-align:right">${Number(a.emaMs || 0).toFixed(1)} ms</td><td><code>${escHtml(a.mcpTool || '—')}</code></td><td style="text-align:right"><b>${Number(a.readinessScore || 0)}%</b></td><td><span class="badge ${badgeCls}" style="font-size:10.5px">${escHtml(statusTxt)}</span></td></tr>`;
      }).join('');

      const history=ctx.authenticated && global.BillCraftRecovery
        ? await global.BillCraftRecovery.history().catch(()=>null) : [];
      const recoveryRows=history?.filter(j=>!j.closed).map(j=>
        '<tr><td>'+escHtml(j.action)+'</td><td>'+escHtml(new Date(j.at).toLocaleString())+'</td><td>'+escHtml(j.state)+'</td><td>'+
        (j.inspect?'<button type="button" class="btn sm" data-id="'+escHtml(j.id)+'" onclick="BillCraftMicroAI.inspectRecovery(this)">View submission</button> ':'')+
        '<button type="button" class="btn sm" data-id="'+escHtml(j.id)+'" onclick="BillCraftMicroAI.reviewRecovery(this)">'+(j.state==='review'?'Mark reviewed':'Stop automatic retry')+'</button></td></tr>').join('');
      body.innerHTML = `
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;margin-bottom:12px">
          <div class="card" style="padding:10px;margin:0"><div class="muted" style="font-size:11px">${diag ? 'Base DB Score' : 'Training Status'}</div><div style="font-size:19px;font-weight:800;color:#13544d">${escHtml(scoreDisplay)}</div><div class="muted" style="font-size:10.5px">${ctx.authenticated ? escHtml(ctx.database) : '10 MiB + 5 MiB Trained'}</div></div>
          <div class="card" style="padding:10px;margin:0"><div class="muted" style="font-size:11px">Auto Capacity Tier</div><div style="font-size:16px;font-weight:800;color:#0f766e">Tier ${escHtml(capTier)} · ${escHtml(capLabel)}</div><div class="muted" style="font-size:10.5px">${state.maxConcurrency} lanes · ${totalRowsDisplay}</div></div>
          <div class="card" style="padding:10px;margin:0"><div class="muted" style="font-size:11px">Page timing model</div><div style="font-size:16px;font-weight:800;color:#1d4ed8">Epoch #${escHtml(brain.epochs || 160)}</div><div class="muted" style="font-size:10.5px">Lv.${escHtml(learnLv)} ${escHtml(learnLabel)} · ${expCount} XP</div></div>
          <div class="card" style="padding:10px;margin:0"><div class="muted" style="font-size:11px">API → MCP Shift</div><div style="font-size:16px;font-weight:800;color:#7c3aed">${apiTel.readinessPct}% Ready</div><div class="muted" style="font-size:10.5px">${apiTel.mcpReadyActions}/${apiTel.observedActions} actions · ${state.stats.mcpAutoRouted + state.stats.cacheSaved} assisted</div></div>
        </div>

        <section class="card" style="padding:12px;margin-bottom:10px">
          <strong>Micro AI · Accounting rules and workflows</strong>
          ${studyNotes(rules).map(note=>'<div>'+escHtml(note)+'</div>').join('')}
          <p>${rules.filter(r=>r.status==='supported').length} supported rules · ${rules.filter(r=>r.status==='workflow').length} workflows · ${rules.filter(r=>!r.rule).length} unresolved or ambiguous</p>
          <div class="muted">Local estimates · PF ${policy.localPf} · Invoice lines ${policy.localLines} · PF checks ${policy.checks} · Current local PF allowance ${policy.auditInterval} · Mismatches ${policy.withdrawals} · Queue limit ${policy.limit} · Backoffs ${policy.backoffs}</div>
          <div class="muted">Only verified preview rules run locally. Input rules use submitted fields. Relations use returned fields. Checks compare earlier predictions with later examples. PHP decides all amounts.</div>
          <div class="tablewrap" style="max-height:260px;overflow:auto"><table><thead><tr><th>Work / field</th><th>Candidate rule or most common path</th><th>Status</th><th>Matches / checks</th></tr></thead>
          <tbody>${ruleRows || '<tr><td colspan="4">Awaiting examples from this book</td></tr>'}</tbody></table></div>
        </section>
        <div class="card" style="padding:10px;margin:0 0 10px">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
            <strong style="font-size:13px">API performance learning (Mode: <code>${escHtml(mcpCfg.mode)}</code>)</strong>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
              <button type="button" class="btn sm ${mcpCfg.mode === 'assist' ? 'primary' : ''}" onclick="BillCraftMicroAI.setMcpShiftModeUi('assist')">Assist Only (API)</button>
              <button type="button" class="btn sm ${mcpCfg.mode === 'gradual' ? 'primary' : ''}" onclick="BillCraftMicroAI.setMcpShiftModeUi('gradual')">Gradual Auto-Shift</button>
              <button type="button" class="btn sm ${mcpCfg.mode === 'mcp_first' ? 'primary' : ''}" onclick="BillCraftMicroAI.setMcpShiftModeUi('mcp_first')">MCP-First</button>
            </div>
          </div>
          ${invoiceStats?`<p class="muted"><b>Invoice line learning</b> · ${invoiceStats.seed} synthetic training rows · ${Math.max(0,invoiceStats.samples-invoiceStats.seed)} verified live observations · ${invoiceStats.errors} mismatches in ${invoiceStats.checks} checks including training · ${!enabledForEstimates()||(mcpCfg.mode==='gradual'&&!pressure())?'Preview off':invoiceStats.ready?'Preview ready':'Preview paused'}</p>`:''}
          ${amountStats?`<p class="muted"><b>Calculation learning</b> · ${amountStats.ready}/${amountStats.heads} learned relationships ready · ${amountStats.live} live observations · ${amountStats.misses} prediction mismatches. Payroll, PF, TDS, returns and loan totals use server results for verification.</p>`:''}
          <p role="status" style="font-size:12px;margin:8px 0;color:#315450">${mcpCfg.mode==='mcp_first'
            ? 'JS → MCP → MySQL → MCP → JS. Shared server formulas for accounting, reports and saves. Sign-in and unsupported commands use the API.'
            : mcpCfg.mode==='gradual'
              ? 'Server load: '+serverLoad()+'. MCP compares API and MCP timings separately at peak and normal load. Basic new suppliers can use MCP under load. Financial saves and reports use the API.'
              : 'API handles requests. MCP assists with caching, duplicate reads and response processing.'}</p>
          <div style="font-size:11.5px;margin-top:6px;color:#334155">
            <b>Fast Assist Saves:</b> ${state.stats.cacheSaved} cache hits · ${state.stats.coalescedSaved} burst-coalesced · ${state.stats.mcpAutoRouted} MCP-routed · ${state.stats.fastPresented} worker-shaped
          </div>
          <div style="margin:10px 0">
            ${neural?`<p><b>Digital Mind</b> · ${neural.revision?'Model v'+Number(neural.revision):'Collecting evidence'} ·
              ${Number(neural.commandCount||0)} command types · ${Number(neural.metrics.samples||0)} signed observations · ${Number(neural.metrics.verified||0)} held out ·
              ${Number(neural.metrics.promotions||0)} promotions · ${Number(neural.metrics.rollbacks||0)} rollbacks</p>
              ${neural.metrics.samples?`<p>Signed tasks · ${(100*(1-neural.metrics.errors/neural.metrics.samples)).toFixed(1)}% succeeded ·
              ${(neural.metrics.bytes/1024/neural.metrics.samples).toFixed(1)} KiB per response ·
              ${(neural.metrics.queries/neural.metrics.samples).toFixed(1)} SQL queries per request
              ${neural.metrics.calculations?' · '+(neural.metrics.calculationMs/neural.metrics.calculations).toFixed(1)+' ms per calculation request':''}
              ${neural.metrics.batches?' · '+(neural.metrics.trainingMs/neural.metrics.batches).toFixed(2)+' ms per gradient batch':''}
              ${neural.metrics.recentSuccess!=null?' · Success rate, previous 32 vs latest 32 · '+(100*neural.metrics.priorSuccess).toFixed(1)+'% → '+(100*neural.metrics.recentSuccess).toFixed(1)+'%':''}</p>`:''}
              ${measured?`<p>Last challenger · ${Number(measured.n)} validation examples · mean time error ${Number(neural.metrics.baseline.maeMs).toFixed(1)} → ${Number(measured.maeMs).toFixed(1)} ms ·
              response size error ${(measured.bytesMae/1024).toFixed(2)} KiB ·
              slow task accuracy ${(100*Number(measured.classAccuracy)).toFixed(1)}% · ${escHtml(neural.metrics.decision)}</p>`:''}`:''}
              ${routeEstimate?`<p>Alternative route estimate · ${escHtml(routeEstimate.selectedRoute)} → ${escHtml(routeEstimate.alternativeRoute)} · latency Δ ${Number(routeEstimate.estimatedLatencyDeltaMs).toFixed(1)} ms ·
              response Δ ${(Number(routeEstimate.estimatedResponseBytesDelta)/1024).toFixed(2)} KiB · query Δ ${Number(routeEstimate.observedQueryDelta).toFixed(1)} ·
              success Δ ${(100*Number(routeEstimate.observedSuccessDelta)).toFixed(1)}% · samples ${Number(routeEstimate.samples.selected)} / ${Number(routeEstimate.samples.alternative)}.
              Historical/model estimate, not a measured paired alternative.</p>`:''}
            ${history===null?'<p>Local recovery storage unavailable</p>':recoveryRows?
              '<details open><summary>Recovery · unconfirmed operations</summary><p>Check the server before saving again. Stopping retry cannot undo a transaction.</p>'+
              '<table><thead><tr><th>Command</th><th>Time</th><th>Status</th><th>Control</th></tr></thead><tbody>'+recoveryRows+'</tbody></table></details>':''}
            <b>API health</b> · ${health.avgMs} ms · ${health.active} active · ${health.queued} waiting ·
            ${(health.errorRate*100).toFixed(1)}% errors · ${health.timeouts} timeouts · ${health.rateLimits} rate limits ·
            Background circuit ${health.circuit} (last ${health.samples} calls)
            ${queue && ctx.authenticated ? `<p>Report queue · ${queue.pending} pending · ${queue.learned} timing profiles
              <button class="btn sm" type="button" onclick="BillCraftMCP.reports.pause(!BillCraftMCP.reports.status().paused);this.textContent=BillCraftMCP.reports.status().paused?'Resume reports':'Pause reports'">${queue.paused?'Resume':'Pause'} reports</button></p>` : ''}
          </div>
          <details><summary>Tab performance · API and rendering</summary>
            <div class="muted">Rolling averages by tab. Render time covers JS and DOM updates before paint.</div>
            <div class="tablewrap" style="max-height:240px;overflow:auto"><table><thead><tr><th>Tab / operation</th><th>Samples</th><th>ms</th><th>Server / SQL ms</th><th>Rows</th><th>Workload</th></tr></thead>
            <tbody>${flowRows || '<tr><td colspan="6">No samples yet</td></tr>'}</tbody></table></div>
          </details>
          ${deliveryRows && preferences().adaptive ? '<details><summary>Large replies · browser processing</summary><div class="tablewrap"><table><thead><tr><th>Operation</th><th>Time per 128 KiB</th><th>Worker threshold</th><th>Chunk target</th></tr></thead><tbody>'+deliveryRows+'</tbody></table></div></details>' : ''}
          <div class="tablewrap" style="margin-top:6px;max-height:150px;overflow:auto">
            <table style="width:100%;font-size:11.5px">
              <thead><tr><th style="text-align:left">API Action</th><th style="text-align:right">Calls</th><th style="text-align:right">Avg ms</th><th style="text-align:left">MCP Tool</th><th style="text-align:right">Readiness</th><th style="text-align:left">Status</th></tr></thead>
              <tbody>${apiRowsHtml || '<tr><td colspan="6" class="muted">Use any module to automatically train MCP on API behavior…</td></tr>'}</tbody>
            </table>
          </div>
        </div>

        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
          ${ctx.authenticated && ctx.role === 'admin' ? `<button type="button" class="btn primary sm" onclick="withButtonLoading(this, () => BillCraftMicroAI.runTrainBaseDbUi())">🧠 Train Brain on Base DB</button>` : ''}
          ${ctx.authenticated ? `<button type="button" class="btn sm" onclick="withButtonLoading(this, () => BillCraftMicroAI.manageDataNowUi())">🛡️ Manage DB Data (MCP)</button>` : ''}
          ${(ctx.authenticated && isAdmin) ? `<button type="button" class="btn sm" onclick="withButtonLoading(this, () => BillCraftMicroAI.runAutoHealUi())">⚡ Auto-Optimize Now</button>` : ''}
          <button type="button" class="btn sm" onclick="withButtonLoading(this, () => BillCraftMicroAI.runCommandUi('simulate'))">🚀 Test Parallel Worker</button>
          <button type="button" class="btn sm" onclick="withButtonLoading(this, () => BillCraftMicroAI.runCommandUi('learn'))">📊 Brain Weights</button>
          <button type="button" class="btn sm" onclick="withButtonLoading(this, () => BillCraftMicroAI.renderOptimizerModalBody())">🔄 Refresh</button>
        </div>

        <div class="card" style="padding:10px;margin:0 0 10px">
          <strong style="font-size:13px">Live request routes</strong>
          <div style="font-size:11.5px;margin-top:6px;color:#334155">
            <div><b>Embedded Database:</b> <code>${ctx.authenticated ? escHtml(ctx.database) : 'Not connected'}</code> · <b>Outbound Hops:</b> ${state.stats.mcpOutbound} · <b>Inbound Hops:</b> ${state.stats.mcpInbound}</div>
            ${state.managedInsights.length ? `<div style="margin-top:4px"><b>Active DB Reasoning:</b> ${state.managedInsights.map(i => `<span class="badge status-pending" style="margin-right:4px">${escHtml(i.message)}</span>`).join('')}</div>` : ''}
          </div>
          <div style="font-size:11px;margin-top:6px;max-height:110px;overflow:auto">
            ${state.flowLogs.slice(0, 12).map(f => `<div><code>${escHtml(f.at)}</code> <b>${escHtml(f.dir)}</b> [${escHtml(f.lane)}] <code>${escHtml(f.action)}</code> ${f.note ? `— ${escHtml(f.note)}` : ''} ${f.ms !== null ? `(<b>${f.ms}ms</b>)` : ''}</div>`).join('') || '<span class="muted">Waiting for first JS ↔ MCP ↔ API packet…</span>'}
          </div>
          ${state.dbEvents.length ? `<div style="font-size:11px;margin-top:8px;border-top:1px solid #e2e8f0;padding-top:6px"><strong>DB Embedded AI Events (<code>billcraft_micro_ai_events</code>):</strong>${state.dbEvents.slice(0, 6).map(ev => `<div><code>${escHtml(ev.at || '')}</code> [${escHtml(ev.stage)}] <code>${escHtml(ev.action)}</code> — ${escHtml(ev.note)}</div>`).join('')}</div>` : ''}
        </div>

        <div class="card" style="padding:10px;margin:0 0 10px">
          <strong style="font-size:13px">Page timing and chat intent models</strong>
          <div style="font-size:11.5px;margin-top:6px;color:#334155">
            <div><b>Latency Weights:</b> <code>[${(brain.latencyWeights || []).join(', ')}]</code></div>
            <div><b>Page Policy Weights:</b> <code>[${(brain.pagePolicyWeights || []).join(', ')}]</code></div>
            <div>Hindi, Hinglish and English · ${BASE_PROFILE.textModel.classes} intents · ${BASE_PROFILE.textModel.train} training examples</div>
            <div><b>Episodes Trained:</b> ${Number(brain.episodesTrained || BASE_PROFILE.brain.episodesTrained).toLocaleString('en-IN')}</div>
          </div>
        </div>

        <div class="card" style="padding:10px;margin:0 0 10px">
          <strong style="font-size:13px">MCP Quick Command (Hinglish / English)</strong>
          <div style="display:flex;gap:6px;margin-top:6px">
            <input id="bcMicroAiCmdInput" type="text" placeholder="Try: train | munafa kitna hua | gst baki | app improve karo | search <name>" style="flex:1" onkeydown="if(event.key==='Enter'){event.preventDefault();BillCraftMicroAI.runCommandUi()}">
            <button type="button" class="btn primary sm" onclick="BillCraftMicroAI.runCommandUi()">Run MCP</button>
          </div>
          <div id="bcMicroAiCmdOut" style="margin-top:8px;font-size:12px"></div>
        </div>

        <div class="card" style="padding:10px;margin:0 0 10px">
          <strong style="font-size:13px">Trained &amp; Learned Per-Collection Policies</strong>
          <table style="width:100%;font-size:12px;margin-top:6px">
            <thead><tr><th style="text-align:left">Collection</th><th style="text-align:right">Rows</th><th style="text-align:right">EMA ms</th><th style="text-align:right">Page Size</th><th style="text-align:right">Prefetch</th></tr></thead>
            <tbody>${collectionsSource.map(([col, cnt]) => {
              const colProf = prof.collections?.[col] || BASE_PROFILE.collections[col] || {};
              const ema = colProf.emaMs ? `${Number(colProf.emaMs).toFixed(2)} ms` : '—';
              return `<tr><td>${escHtml(col)}</td><td style="text-align:right">${Number(cnt).toLocaleString('en-IN')}</td><td style="text-align:right">${escHtml(ema)}</td><td style="text-align:right"><b>${escHtml(getOptimalPageSize(col, 25))}</b> / pg</td><td style="text-align:right">${escHtml(getPrefetchDepthFor(col))}x</td></tr>`;
            }).join('')}</tbody>
          </table>
        </div>

        <div class="card" style="padding:10px;margin:0 0 10px">
          <strong style="font-size:13px">AI Brain Training &amp; Continuous Improvement Log</strong>
          <div style="font-size:11.5px;margin-top:6px;max-height:115px;overflow:auto">
            ${learnNotes.map(l => `<div><code>${escHtml(l.at || '')}</code> — ${escHtml(l.note || '')}</div>`).join('')}
          </div>
        </div>

        <div class="card" style="padding:10px;margin:0 0 10px">
          <strong style="font-size:13px">Base Database Findings</strong>
          <div style="margin-top:6px">${findingsHtml}</div>
        </div>

        <div class="card" style="padding:10px;margin:0">
          <strong style="font-size:13px">Recent Background &amp; MCP Activity</strong>
          <div style="font-size:11.5px;margin-top:6px;max-height:110px;overflow:auto">
            ${state.recentLogs.map(l => `<div><code>${escHtml(l.at)}</code> [${escHtml(l.kind)}] ${escHtml(l.label)}${l.ms !== null ? ` — <b>${l.ms} ms</b>` : ''}</div>`).join('') || '<span class="muted">Pre-trained &amp; ready.</span>'}
          </div>
        </div>
      `;
    } catch (err) {
      if (body.isConnected) body.innerHTML = `<div class="info-callout">Optimizer error: ${escHtml(err?.message || 'Unavailable')}</div>`;
    }
  }

  async function setMcpShiftModeUi(mode) {
    if(!canManageAi())return;
    try{
      await syncPreferences({mode});
    }catch(error){
      global.msg?.(error.message,true);
      return;
    }
    if (typeof global.msg === 'function') global.msg(`MCP mode set to ${mode}.`);
    await renderOptimizerModalBody();
  }

  async function runTrainBaseDbUi() {
    const out = document.getElementById('bcMicroAiCmdOut');
    if (out) out.innerHTML = '<span class="muted">Probing base database &amp; running SGD training epoch…</span>';
    const res = await trainOnBaseDatabase();
    if (typeof global.msg === 'function') global.msg(res.summary);
    await renderOptimizerModalBody();
    const freshOut = document.getElementById('bcMicroAiCmdOut');
    if (freshOut) freshOut.innerHTML = `<div class="info-callout"><b>${escHtml(res.title)}</b><br>${escHtml(res.summary)}</div>`;
  }

  async function manageDataNowUi() {
    const out = document.getElementById('bcMicroAiCmdOut');
    if (out) out.innerHTML = '<span class="muted">Entering connected DB &amp; managing data via MCP reasoning…</span>';
    const res = await executeNaturalCommand('manage data');
    if (typeof global.msg === 'function') global.msg(res.summary);
    await renderOptimizerModalBody();
    const freshOut = document.getElementById('bcMicroAiCmdOut');
    if (freshOut) freshOut.innerHTML = `<div class="info-callout"><b>${escHtml(res.title)}</b><br>${escHtml(res.summary)}</div>`;
  }

  async function runAutoHealUi() {
    const out = document.getElementById('bcMicroAiCmdOut');
    if (out) out.innerHTML = '<span class="muted">Running bounded optimization &amp; saving AI memory…</span>';
    const res = await executeNaturalCommand('heal');
    if (typeof global.msg === 'function') global.msg(res.summary);
    await renderOptimizerModalBody();
    const freshOut = document.getElementById('bcMicroAiCmdOut');
    if (freshOut) freshOut.innerHTML = `<div class="info-callout"><b>${escHtml(res.title)}</b><br>${escHtml(res.summary)}</div>`;
  }

  async function runCommandUi(preset) {
    const input = document.getElementById('bcMicroAiCmdInput');
    const out = document.getElementById('bcMicroAiCmdOut');
    const cmd = preset || input?.value || 'status';
    if (out) out.innerHTML = '<span class="muted">Splitting &amp; executing via MCP…</span>';
    try {
      const res = await executeNaturalCommand(cmd);
      if (out) {
        out.innerHTML = `<div class="info-callout"><b>${escHtml(res.title)}</b><br>${escHtml(res.summary)}<pre style="max-height:150px;overflow:auto;font-size:11px;margin:6px 0 0;white-space:pre-wrap">${escHtml(JSON.stringify(res.data, null, 2).slice(0, 1800))}</pre></div>`;
      }
    } catch (err) {
      if (out) out.innerHTML = `<div style="color:#a82e36">${escHtml(err?.message || 'Command failed')}</div>`;
    }
  }

  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden && state.pendingBooks===scopeKey()) {
        state.pendingBooks=null;
        scheduleBookRefresh(getRuntimeContext().fy);
      }
      if (!document.hidden && (state.learningBuffer.length || scopedMind()?.pending()) && preferences().learning) scheduleLearningFlush(1500);
    });
  }

  registerLocalTools();

  global.BillCraftMCP = Object.freeze({
    reports, agentHealth,resetKnowledge,
    collectReceipt,
    mindStatus:()=>scopedMind()?.status()??null,
    planReports:(targets,changed)=>scopedMind()?.plan(targets,changed),
    planGoal,
    executePlanWithCheckpoints,
    verifyDecision,
    resolveConflict,
    classifyError,
    adaptiveBudget,
    selfDiagnose,
    getCapabilities,
    isolateFailure,
    getDecisionLog: () => state.decisionLog.slice(),
    setTransport,
    setContextProvider,
    call: callTool,
    batch: batchCall,
    assistBatch,
    runParallel,
    dispatchCommand,
    receive, readRates, suggestionDelay, deliveryPlan,
    dataRequest, relay, noteRender, viewPlan, flowReport, businessReport, estimateLine, estimateChanges, decisionReport, clearPfSource,
    pageCap: domain => sliceSize('rows.'+domain,50,10),
    outbound,
    inbound,
    offload,
    invalidateCache,
    presentResult,
    predictNextActions,
    getApiTelemetry,
    getMcpConfig,
    setMcpConfig,
    getFlowLogs: () => state.flowLogs.slice(),
    getTools: () => Array.from(state.tools.keys()),
    getStats: () => ({ ...state.stats, workerReady: state.workerReady, maxConcurrency: state.maxConcurrency, maxBatchSize: state.maxBatchSize })
  });

  global.BillCraftMicroAI = Object.freeze({
    syncPreferences,
    boot,
    resetSession,
    flushLearningBuffer,
    trainOnBaseDatabase,
    getOptimalPageSize,
    getOptimalSearchDebounce,
    getPrefetchDepthFor,
    notePageLoaded,
    schedulePrefetchPage,
    chat,
    executeCommand: executeNaturalCommand,
    openOptimizerModal,
    renderOptimizerModalBody,
    setMcpShiftModeUi,
    async inspectRecovery(button){
      try{
        const submitted=await global.BillCraftRecovery.inspect(button.dataset.id);
        global.alert('Unconfirmed submission. Verify against server records.\n'+JSON.stringify(submitted,null,2));
      }catch{button.textContent='Submission unavailable';}
    },
    async reviewRecovery(button){
      if(!global.confirm('Stop retry and remove the local submission? This does not undo any server entry.'))return;
      try{
        await global.BillCraftRecovery.stopRetry(button.dataset.id);
        button.disabled=true; button.textContent='Review manually';
      }catch{button.textContent='Unable to stop. Check server.';}
    },
    runTrainBaseDbUi,
    manageDataNowUi,
    runAutoHealUi,
    runCommandUi,
    preferences, savePreferences, getMcpConfig, setMcpConfig, learningStats, clearPhrases, scheduleBookRefresh,
    getApiTelemetry, presentResult, predictNextActions,
    getDiagnosis: () => state.diagnosis,
    getProfile: () => state.aiProfile || state.workerAnalysis || BASE_PROFILE
  });
})(window);
