'use strict';
/**
 * Youpi Pay — Offline-First Payment Gateway (bill/youpi-pay.js)
 * Works 100% locally without external CDNs, remote QR servers, or third-party PG endpoints.
 * Supports declarative [data-youpi-pay] triggers and programmatic window.Youpi.pay(options).
 */
(function (global) {
  if (!global || !global.document) return;

  const STORAGE_KEY = 'youpi_pay_offline_receipts_v1';
  const STYLE_ID = 'youpi-pay-offline-styles';
  const MODAL_ID = 'youpi-pay-modal-backdrop';
  const DEFAULT_MODES = ['UPI', 'Bank Transfer', 'Cash', 'Cheque'];

  let activeSession = null;
  let globalConfig = {
    onConfirm: null,
    onOfflineQueued: null,
    defaultCurrency: 'INR',
    defaultPayeeName: 'Merchant'
  };

  function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, ch => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    }[ch]));
  }

  function round2(value) {
    const num = Number(value);
    if (!Number.isFinite(num)) return 0;
    return Math.round((num + Number.EPSILON) * 100) / 100;
  }

  function formatCurrency(amount, currency = 'INR') {
    const val = round2(amount);
    if (String(currency).toUpperCase() === 'INR') {
      try {
        return '₹' + val.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      } catch (_) {
        return '₹' + val.toFixed(2);
      }
    }
    return `${esc(currency)} ${val.toFixed(2)}`;
  }

  function todayIso() {
    try {
      const fmt = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' });
      const parts = fmt.format(new Date());
      if (/^\d{4}-\d{2}-\d{2}$/.test(parts)) return parts;
    } catch (_) {}
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  }

  function generateOfflineRef() {
    const rand = Math.random().toString(36).slice(2, 6).toUpperCase();
    return `YPI-${Date.now().toString(36).toUpperCase()}-${rand}`;
  }

  function safeImageSrc(value) {
    const src = String(value ?? '').trim();
    if (!src) return '';
    if (/^data:image\/(?:png|jpe?g|gif|webp|svg\+xml);base64,[a-z0-9+/=]+$/i.test(src)) return src;
    if (/^data:image\/svg\+xml;utf8,/i.test(src)) return src;
    try {
      const parsed = new URL(src, global.location ? global.location.href : 'http://localhost/');
      if (parsed.origin === global.location?.origin) return parsed.href;
    } catch (_) {}
    return '';
  }

  function isOffline() {
    return typeof global.navigator !== 'undefined' && global.navigator.onLine === false;
  }

  function buildUpiUri(opts = {}) {
    const vpa = String(opts.vpa || '').trim();
    if (!vpa) return '';
    const payeeName = String(opts.payeeName || globalConfig.defaultPayeeName || 'Merchant').trim();
    const amount = round2(opts.amount || 0);
    const currency = String(opts.currency || globalConfig.defaultCurrency || 'INR').trim().toUpperCase();
    const note = String(opts.note || (opts.orderId ? `Payment_${opts.orderId}` : 'Payment')).trim();
    const params = [
      `pa=${encodeURIComponent(vpa)}`,
      `pn=${encodeURIComponent(payeeName)}`
    ];
    if (amount > 0) params.push(`am=${encodeURIComponent(amount.toFixed(2))}`);
    params.push(`cu=${encodeURIComponent(currency)}`);
    if (note) params.push(`tn=${encodeURIComponent(note)}`);
    if (opts.orderId) params.push(`tr=${encodeURIComponent(String(opts.orderId).replace(/[^A-Za-z0-9._-]/g, ''))}`);
    return `upi://pay?${params.join('&')}`;
  }

  function generateLocalQrDataUrl(payload, size = 190) {
    if (!payload) return '';
    try {
      if (typeof global.billCraftQrDataUrl === 'function') {
        const url = global.billCraftQrDataUrl(payload, size);
        if (url) return url;
      }
      if (global.BillCraftQRCode && typeof global.BillCraftQRCode.toDataURL === 'function') {
        return global.BillCraftQRCode.toDataURL(String(payload), Number(size) || 190);
      }
    } catch (err) {
      console.warn('Youpi Pay local QR generation failed:', err);
    }
    return '';
  }

  function readPendingReceipts() {
    try {
      const raw = global.localStorage?.getItem(STORAGE_KEY);
      if (!raw) return [];
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed : [];
    } catch (_) {
      return [];
    }
  }

  function writePendingReceipts(list) {
    try {
      global.localStorage?.setItem(STORAGE_KEY, JSON.stringify(Array.isArray(list) ? list : []));
      return true;
    } catch (err) {
      console.warn('Youpi Pay could not persist offline receipt:', err);
      return false;
    }
  }

  function queuePendingReceipt(receipt) {
    const list = readPendingReceipts();
    const entry = {
      id: receipt.id || generateOfflineRef(),
      status: 'pending_sync',
      offline: true,
      queuedAt: new Date().toISOString(),
      ...receipt
    };
    list.unshift(entry);
    writePendingReceipts(list);
    try {
      global.dispatchEvent(new CustomEvent('youpi:offline-queued', { detail: entry }));
    } catch (_) {}
    if (typeof globalConfig.onOfflineQueued === 'function') {
      try { globalConfig.onOfflineQueued(entry); } catch (_) {}
    }
    return entry;
  }

  function removePendingReceipt(id) {
    const list = readPendingReceipts().filter(item => String(item.id) !== String(id));
    writePendingReceipts(list);
    return list;
  }

  function clearPendingReceipts() {
    writePendingReceipts([]);
  }

  async function syncPendingReceipts(syncHandler) {
    const fn = typeof syncHandler === 'function' ? syncHandler : globalConfig.onConfirm;
    if (typeof fn !== 'function') {
      return { synced: 0, failed: 0, remaining: readPendingReceipts().length, error: 'No sync handler configured.' };
    }
    const pending = readPendingReceipts();
    if (!pending.length) return { synced: 0, failed: 0, remaining: 0 };
    const remaining = [];
    let synced = 0;
    let failed = 0;
    let lastError = '';
    for (const item of pending) {
      try {
        const res = await fn({ ...item, isSyncRetry: true });
        if (res && res.offlineQueued) {
          remaining.push(item);
          failed++;
        } else {
          synced++;
        }
      } catch (err) {
        remaining.push(item);
        failed++;
        lastError = err?.message || 'Sync failed';
      }
    }
    writePendingReceipts(remaining);
    return { synced, failed, remaining: remaining.length, error: lastError };
  }

  function injectStyles() {
    if (global.document.getElementById(STYLE_ID)) return;
    const style = global.document.createElement('style');
    style.id = STYLE_ID;
    style.textContent = `
      #${MODAL_ID} {
        position: fixed; inset: 0; z-index: 100020;
        background: rgba(15, 23, 42, 0.58);
        backdrop-filter: blur(3px);
        display: flex; align-items: center; justify-content: center;
        padding: 14px; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
      }
      .youpi-card {
        width: min(470px, 100%); max-height: 92vh; overflow-y: auto;
        background: #ffffff; color: #0f172a;
        border-radius: 16px; border: 1px solid #cbd5e1;
        box-shadow: 0 24px 60px rgba(15, 23, 42, 0.32);
        padding: 18px 18px 16px; position: relative;
      }
      .youpi-head {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        border-bottom: 1px solid #e2e8f0; padding-bottom: 11px; margin-bottom: 12px;
      }
      .youpi-brand { display: flex; align-items: center; gap: 9px; }
      .youpi-logo {
        width: 34px; height: 34px; border-radius: 10px;
        background: linear-gradient(135deg, #0f766e, #0d9488);
        color: #fff; font-weight: 900; font-size: 16px;
        display: flex; align-items: center; justify-content: center;
        box-shadow: 0 3px 8px rgba(15, 118, 110, 0.25);
      }
      .youpi-title { font-size: 15.5px; font-weight: 800; line-height: 1.15; color: #0f172a; }
      .youpi-sub { font-size: 11px; color: #475569; font-weight: 600; margin-top: 2px; }
      .youpi-badges { display: flex; align-items: center; gap: 6px; }
      .youpi-pill {
        font-size: 10px; font-weight: 800; padding: 3px 8px; border-radius: 999px;
        letter-spacing: 0.3px; text-transform: uppercase;
      }
      .youpi-pill.offline { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
      .youpi-pill.online { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
      .youpi-close {
        border: 1px solid #cbd5e1; background: #f8fafc; color: #334155;
        width: 28px; height: 28px; border-radius: 8px; font-size: 18px; line-height: 1;
        cursor: pointer; display: inline-flex; align-items: center; justify-content: center;
      }
      .youpi-close:hover { background: #e2e8f0; }
      .youpi-summary {
        background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px;
        padding: 10px 12px; margin-bottom: 12px; display: flex;
        justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;
      }
      .youpi-summary-meta { font-size: 12px; color: #334155; }
      .youpi-summary-meta strong { display: block; font-size: 13.5px; color: #0f172a; }
      .youpi-summary-amt { text-align: right; }
      .youpi-summary-amt .lbl { font-size: 10.5px; color: #64748b; font-weight: 700; text-transform: uppercase; }
      .youpi-summary-amt .val { font-size: 20px; font-weight: 900; color: #0f766e; }
      .youpi-modes {
        display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; margin-bottom: 12px;
      }
      .youpi-mode-btn {
        border: 1px solid #cbd5e1; background: #fff; color: #334155;
        border-radius: 9px; padding: 7px 6px; font-size: 11.5px; font-weight: 700;
        cursor: pointer; text-align: center; transition: all 0.12s ease;
      }
      .youpi-mode-btn.active {
        background: #0f766e; color: #fff; border-color: #0f766e;
        box-shadow: 0 2px 6px rgba(15, 118, 110, 0.25);
      }
      .youpi-qr-box {
        border: 1.5px dashed #99f6e4; background: #f0fdfa; border-radius: 12px;
        padding: 12px; text-align: center; margin-bottom: 12px;
      }
      .youpi-qr-frame {
        width: 176px; height: 176px; margin: 6px auto 8px;
        background: #fff; border: 1px solid #ccfbf1; border-radius: 10px;
        display: flex; align-items: center; justify-content: center; padding: 6px;
      }
      .youpi-qr-frame img { width: 100%; height: 100%; object-fit: contain; display: block; }
      .youpi-vpa-chip {
        display: inline-block; font-size: 11.5px; font-weight: 700; color: #115e59;
        background: #ccfbf1; padding: 3px 9px; border-radius: 999px; word-break: break-all;
      }
      .youpi-qr-actions {
        display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; margin-top: 9px;
      }
      .youpi-field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 9px; margin-bottom: 10px; }
      .youpi-field { display: flex; flex-direction: column; gap: 4px; }
      .youpi-field.full { grid-column: 1 / -1; }
      .youpi-field label { font-size: 11px; font-weight: 700; color: #334155; }
      .youpi-field input, .youpi-field select {
        width: 100%; box-sizing: border-box; padding: 8px 10px; font-size: 13px;
        border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; color: #0f172a;
      }
      .youpi-field input:focus { outline: 2px solid #99f6e4; border-color: #0f766e; }
      .youpi-inline-row { display: flex; gap: 6px; align-items: center; }
      .youpi-btn {
        border: 1px solid #cbd5e1; background: #fff; color: #0f172a;
        border-radius: 9px; padding: 8px 12px; font-size: 12.5px; font-weight: 700;
        cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 5px;
      }
      .youpi-btn.sm { padding: 5px 9px; font-size: 11px; }
      .youpi-btn.primary { background: #0f766e; border-color: #0f766e; color: #fff; }
      .youpi-btn.primary:hover { background: #0d625b; }
      .youpi-btn:disabled { opacity: 0.6; cursor: not-allowed; }
      .youpi-notice {
        font-size: 11.5px; line-height: 1.4; padding: 8px 10px; border-radius: 9px; margin-bottom: 10px;
      }
      .youpi-notice.warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
      .youpi-notice.err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
      .youpi-notice.ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
      .youpi-footer {
        display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap;
        border-top: 1px solid #e2e8f0; padding-top: 11px; margin-top: 6px;
      }
      @media (max-width: 480px) {
        .youpi-modes { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .youpi-field-grid { grid-template-columns: 1fr; }
      }
    `;
    global.document.head.appendChild(style);
  }

  function close(reason = 'closed') {
    const existing = global.document.getElementById(MODAL_ID);
    if (existing) existing.remove();
    if (activeSession) {
      const session = activeSession;
      activeSession = null;
      if (typeof session.onEscapeCleanup === 'function') session.onEscapeCleanup();
      if (!session.settled) {
        session.settled = true;
        if (typeof session.onCancel === 'function') {
          try { session.onCancel({ reason }); } catch (_) {}
        }
        session.resolve({ status: 'cancelled', reason });
      }
    }
  }

  function pay(rawOptions = {}) {
    injectStyles();
    if (activeSession) close('replaced');

    const modes = Array.isArray(rawOptions.modes) && rawOptions.modes.length
      ? rawOptions.modes.map(m => String(m))
      : DEFAULT_MODES;
    const requestedMode = String(rawOptions.initialMethod || '').trim();
    let selectedMode = modes.includes(requestedMode)
      ? requestedMode
      : (modes.includes('UPI') ? 'UPI' : modes[0]);

    const opts = {
      kind: String(rawOptions.kind || 'invoice'),
      flowTitle: String(rawOptions.flowTitle || 'Youpi Pay Gateway'),
      flowSubtitle: String(rawOptions.flowSubtitle || 'Offline-Ready Local UPI & Receipt Checkout'),
      confirmLabel: String(rawOptions.confirmLabel || '✓ Confirm Payment'),
      orderId: String(rawOptions.orderId || rawOptions.invoiceNo || rawOptions.id || 'PAY-TXN'),
      invoiceId: String(rawOptions.invoiceId || ''),
      amount: Math.max(0, round2(rawOptions.amount ?? 0)),
      msmeInterest: Math.max(0, round2(rawOptions.msmeInterest ?? 0)),
      currency: String(rawOptions.currency || globalConfig.defaultCurrency || 'INR').toUpperCase(),
      vpa: String(rawOptions.vpa || '').trim(),
      vpaPlaceholder: String(rawOptions.vpaPlaceholder || 'Enter UPI VPA ID (e.g. name@upi)'),
      payeeName: String(rawOptions.payeeName || globalConfig.defaultPayeeName || 'Merchant').trim(),
      customer: String(rawOptions.customer || '').trim(),
      note: String(rawOptions.note || '').trim(),
      initialRef: String(rawOptions.initialRef || '').trim(),
      customQrSrc: safeImageSrc(rawOptions.customQrSrc || ''),
      modes,
      allowPartial: rawOptions.allowPartial !== false,
      allowOfflineQueue: rawOptions.allowOfflineQueue !== false,
      date: String(rawOptions.date || todayIso()),
      financialYear: String(rawOptions.financialYear || ''),
      recordPayload: rawOptions.recordPayload ?? null,
      onConfirm: typeof rawOptions.onConfirm === 'function' ? rawOptions.onConfirm : globalConfig.onConfirm,
      onSuccess: typeof rawOptions.onSuccess === 'function' ? rawOptions.onSuccess : null,
      onCancel: typeof rawOptions.onCancel === 'function' ? rawOptions.onCancel : null,
      onError: typeof rawOptions.onError === 'function' ? rawOptions.onError : null
    };

    let currentVpa = opts.vpa;

    return new Promise(resolve => {
      const backdrop = global.document.createElement('div');
      backdrop.id = MODAL_ID;
      backdrop.setAttribute('role', 'dialog');
      backdrop.setAttribute('aria-modal', 'true');
      backdrop.setAttribute('aria-label', opts.flowTitle);

      const offlineNow = isOffline();
      const maxPrincipal = opts.amount;

      backdrop.innerHTML = `
        <div class="youpi-card">
          <div class="youpi-head">
            <div class="youpi-brand">
              <div class="youpi-logo" aria-hidden="true">₹</div>
              <div>
                <div class="youpi-title">${esc(opts.flowTitle)}</div>
                <div class="youpi-sub">${esc(opts.flowSubtitle)}</div>
              </div>
            </div>
            <div class="youpi-badges">
              <span id="youpiNetBadge" class="youpi-pill ${offlineNow ? 'offline' : 'online'}">${offlineNow ? 'Offline Mode' : 'Local Ready'}</span>
              <button type="button" class="youpi-close" id="youpiCloseBtn" aria-label="Close payment gateway">&times;</button>
            </div>
          </div>

          <div class="youpi-summary">
            <div class="youpi-summary-meta">
              <strong>${esc(opts.orderId)}</strong>
              <span>${esc(opts.customer || opts.payeeName)}</span>
              ${opts.msmeInterest > 0 ? `<div style="font-size:10.5px;color:#9f1239;font-weight:700;margin-top:2px">+ MSME Interest: ${esc(formatCurrency(opts.msmeInterest, opts.currency))}</div>` : ''}
            </div>
            <div class="youpi-summary-amt">
              <div class="lbl">Payable</div>
              <div class="val" id="youpiPayablePreview">${esc(formatCurrency(opts.amount + opts.msmeInterest, opts.currency))}</div>
            </div>
          </div>

          <div class="youpi-modes" id="youpiModesBar" style="grid-template-columns:repeat(${Math.min(4, Math.max(1, opts.modes.length))}, minmax(0, 1fr))">
            ${opts.modes.map(mode => `<button type="button" class="youpi-mode-btn ${mode === selectedMode ? 'active' : ''}" data-youpi-mode="${esc(mode)}">${esc(mode)}</button>`).join('')}
          </div>

          <div id="youpiUpiPanel" class="youpi-qr-box" style="display:${selectedMode === 'UPI' ? 'block' : 'none'}">
            <div style="font-size:11px;font-weight:800;color:#0f766e;letter-spacing:0.4px">SCAN &amp; PAY VIA ANY UPI APP (LOCAL OFFLINE QR)</div>
            <div class="youpi-qr-frame" id="youpiQrFrame"></div>
            <div id="youpiVpaDisplay"></div>
            <div class="youpi-inline-row" style="margin-top:8px">
              <input id="youpiVpaInput" type="text" value="${esc(currentVpa)}" placeholder="${esc(opts.vpaPlaceholder)}" style="flex:1;padding:6px 9px;font-size:12px;border:1px solid #99f6e4;border-radius:8px;background:#fff">
            </div>
            <div class="youpi-qr-actions" id="youpiQrActions"></div>
          </div>

          <div class="youpi-field-grid">
            <div class="youpi-field">
              <label for="youpiAmountInput">${opts.msmeInterest > 0 ? 'Principal Amount' : 'Payment Amount'} (${esc(opts.currency)})</label>
              <div class="youpi-inline-row">
                <input id="youpiAmountInput" type="number" min="0.01" step="0.01" value="${maxPrincipal > 0 ? maxPrincipal.toFixed(2) : ''}" ${opts.allowPartial ? '' : 'readonly'}>
                ${opts.allowPartial && maxPrincipal > 0 ? `<button type="button" class="youpi-btn sm" id="youpiFullAmtBtn" title="Reset to full balance">Full</button>` : ''}
              </div>
            </div>
            <div class="youpi-field">
              <label for="youpiDateInput">Payment Date</label>
              <input id="youpiDateInput" type="date" value="${esc(opts.date)}">
            </div>
            <div class="youpi-field full">
              <label for="youpiRefInput">Transaction / UTR / Receipt Reference</label>
              <div class="youpi-inline-row">
                <input id="youpiRefInput" type="text" value="${esc(opts.initialRef)}" placeholder="Enter UPI UTR, bank ref, or generate offline ref" autocomplete="off" style="flex:1">
                <button type="button" class="youpi-btn sm" id="youpiGenRefBtn">Auto Ref</button>
              </div>
            </div>
          </div>

          <div id="youpiStatusBanner" class="youpi-notice ${offlineNow ? 'warn' : ''}" style="display:${offlineNow ? 'block' : 'none'}">
            ${offlineNow ? 'Offline mode active: QR code generation and payment capture work offline. Receipt will be queued locally until server/MySQL is online.' : ''}
          </div>

          <div class="youpi-footer">
            <button type="button" class="youpi-btn" id="youpiCancelBtn">Cancel</button>
            <button type="button" class="youpi-btn primary" id="youpiConfirmBtn">${esc(opts.confirmLabel)}</button>
          </div>
        </div>
      `;

      global.document.body.appendChild(backdrop);

      const session = {
        settled: false,
        resolve,
        onCancel: opts.onCancel,
        onEscapeCleanup: null
      };
      activeSession = session;

      const byId = id => backdrop.querySelector('#' + id);
      const vpaInput = byId('youpiVpaInput');
      const amountInput = byId('youpiAmountInput');
      const dateInput = byId('youpiDateInput');
      const refInput = byId('youpiRefInput');
      const qrFrame = byId('youpiQrFrame');
      const vpaDisplay = byId('youpiVpaDisplay');
      const qrActions = byId('youpiQrActions');
      const upiPanel = byId('youpiUpiPanel');
      const statusBanner = byId('youpiStatusBanner');
      const confirmBtn = byId('youpiConfirmBtn');
      const netBadge = byId('youpiNetBadge');
      const payablePreview = byId('youpiPayablePreview');

      function showBanner(type, text) {
        if (!text) {
          statusBanner.style.display = 'none';
          statusBanner.textContent = '';
          return;
        }
        statusBanner.className = `youpi-notice ${type}`;
        statusBanner.textContent = text;
        statusBanner.style.display = 'block';
      }

      function refreshQrAndPreview() {
        const enteredAmt = Math.max(0, round2(amountInput.value || 0));
        const totalPay = round2(enteredAmt + opts.msmeInterest);
        payablePreview.textContent = formatCurrency(totalPay, opts.currency);

        currentVpa = String(vpaInput.value || '').trim();
        const upiUri = currentVpa ? buildUpiUri({
          vpa: currentVpa,
          payeeName: opts.payeeName,
          amount: totalPay,
          currency: opts.currency,
          note: opts.note || `Payment_${opts.orderId}`,
          orderId: opts.orderId
        }) : '';

        const qrDataUrl = upiUri ? generateLocalQrDataUrl(upiUri, 170) : (opts.customQrSrc || '');
        if (qrDataUrl) {
          qrFrame.innerHTML = `<img src="${esc(qrDataUrl)}" alt="Youpi Offline UPI QR">`;
        } else {
          qrFrame.innerHTML = `<span style="font-size:11px;color:#64748b;padding:10px">${currentVpa ? 'QR encoder unavailable' : 'Enter UPI VPA ID below to generate offline QR'}</span>`;
        }

        vpaDisplay.innerHTML = currentVpa
          ? `<span class="youpi-vpa-chip">${esc(currentVpa)}</span>`
          : '';

        qrActions.innerHTML = upiUri
          ? `<a class="youpi-btn sm primary" href="${esc(upiUri)}">⚡ Open UPI App</a>
             <button type="button" class="youpi-btn sm" id="youpiCopyUriBtn">Copy UPI Link</button>`
          : '';

        const copyBtn = byId('youpiCopyUriBtn');
        if (copyBtn && upiUri) {
          copyBtn.addEventListener('click', async () => {
            try {
              await global.navigator.clipboard?.writeText(upiUri);
              copyBtn.textContent = 'Copied!';
              setTimeout(() => { if (copyBtn.isConnected) copyBtn.textContent = 'Copy UPI Link'; }, 1500);
            } catch (_) {
              showBanner('warn', upiUri);
            }
          });
        }
      }

      function updateNetworkState() {
        const offline = isOffline();
        netBadge.className = `youpi-pill ${offline ? 'offline' : 'online'}`;
        netBadge.textContent = offline ? 'Offline Mode' : 'Local Ready';
      }

      const onKeyDown = e => {
        if (e.key === 'Escape') close('escape');
      };
      global.document.addEventListener('keydown', onKeyDown);
      global.addEventListener('online', updateNetworkState);
      global.addEventListener('offline', updateNetworkState);
      session.onEscapeCleanup = () => {
        global.document.removeEventListener('keydown', onKeyDown);
        global.removeEventListener('online', updateNetworkState);
        global.removeEventListener('offline', updateNetworkState);
      };

      backdrop.addEventListener('click', e => {
        if (e.target === backdrop) close('backdrop');
      });
      byId('youpiCloseBtn').addEventListener('click', () => close('close_button'));
      byId('youpiCancelBtn').addEventListener('click', () => close('cancel_button'));

      byId('youpiModesBar').addEventListener('click', e => {
        const btn = e.target.closest('[data-youpi-mode]');
        if (!btn) return;
        selectedMode = btn.getAttribute('data-youpi-mode') || 'UPI';
        backdrop.querySelectorAll('.youpi-mode-btn').forEach(el => {
          el.classList.toggle('active', el === btn);
        });
        upiPanel.style.display = selectedMode === 'UPI' ? 'block' : 'none';
      });

      vpaInput.addEventListener('input', refreshQrAndPreview);
      amountInput.addEventListener('input', refreshQrAndPreview);
      byId('youpiFullAmtBtn')?.addEventListener('click', () => {
        amountInput.value = maxPrincipal > 0 ? maxPrincipal.toFixed(2) : '';
        refreshQrAndPreview();
      });
      byId('youpiGenRefBtn').addEventListener('click', () => {
        refInput.value = generateOfflineRef();
      });

      confirmBtn.addEventListener('click', async () => {
        if (session.settled) return;
        const paidPrincipal = round2(amountInput.value || 0);
        if (!Number.isFinite(paidPrincipal) || paidPrincipal <= 0) {
          showBanner('err', 'Please enter a valid payment amount greater than zero.');
          amountInput.focus();
          return;
        }
        const refVal = String(refInput.value || '').trim() || generateOfflineRef();
        refInput.value = refVal;

        const payload = {
          gateway: 'youpi-pay',
          kind: opts.kind,
          offlineMode: isOffline(),
          orderId: opts.orderId,
          invoiceId: opts.invoiceId,
          amount: paidPrincipal,
          msmeInterest: opts.msmeInterest,
          totalPaid: round2(paidPrincipal + opts.msmeInterest),
          currency: opts.currency,
          method: selectedMode,
          vpa: currentVpa,
          ref: refVal,
          date: dateInput.value || todayIso(),
          customer: opts.customer,
          payeeName: opts.payeeName,
          financialYear: opts.financialYear,
          recordPayload: opts.recordPayload
        };

        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Processing…';
        showBanner('', '');

        try {
          let result = null;
          if (typeof opts.onConfirm === 'function') {
            result = await opts.onConfirm(payload);
          } else if (isOffline() && opts.allowOfflineQueue) {
            result = { offlineQueued: true };
          }

          if (result && result.offlineQueued) {
            const queued = queuePendingReceipt(payload);
            showBanner('ok', `Offline receipt ${queued.id} saved on this browser (Pending MySQL Sync).`);
            confirmBtn.textContent = 'Saved Offline ✓';
            session.settled = true;
            const out = { status: 'queued_offline', receipt: queued, payload };
            if (typeof opts.onSuccess === 'function') {
              try { opts.onSuccess(out); } catch (_) {}
            }
            setTimeout(() => {
              if (backdrop.isConnected) backdrop.remove();
              if (activeSession === session) activeSession = null;
              session.onEscapeCleanup?.();
              resolve(out);
            }, 900);
            return;
          }

          session.settled = true;
          const out = { status: 'paid', payload, result };
          if (typeof opts.onSuccess === 'function') {
            try { opts.onSuccess(out); } catch (_) {}
          }
          if (backdrop.isConnected) backdrop.remove();
          if (activeSession === session) activeSession = null;
          session.onEscapeCleanup?.();
          resolve(out);
        } catch (err) {
          if (opts.allowOfflineQueue && (isOffline() || /network|failed to fetch|offline/i.test(String(err?.message || '')))) {
            const queued = queuePendingReceipt(payload);
            showBanner('warn', `Server unreachable — saved offline receipt ${queued.id} locally (Pending Sync).`);
            confirmBtn.textContent = 'Queued Offline ✓';
            session.settled = true;
            const out = { status: 'queued_offline', receipt: queued, payload };
            if (typeof opts.onSuccess === 'function') {
              try { opts.onSuccess(out); } catch (_) {}
            }
            setTimeout(() => {
              if (backdrop.isConnected) backdrop.remove();
              if (activeSession === session) activeSession = null;
              session.onEscapeCleanup?.();
              resolve(out);
            }, 1000);
            return;
          }
          confirmBtn.disabled = false;
          confirmBtn.textContent = opts.confirmLabel;
          showBanner('err', err?.message || 'Payment could not be completed.');
          if (typeof opts.onError === 'function') {
            try { opts.onError(err); } catch (_) {}
          }
        }
      });

      refreshQrAndPreview();
    });
  }

  function handleDeclarativeClick(event) {
    const trigger = event.target?.closest?.('[data-youpi-pay]');
    if (!trigger) return;
    event.preventDefault();
    const ds = trigger.dataset || {};
    pay({
      kind: ds.kind || 'invoice',
      orderId: ds.orderId || ds.invoiceNo || 'PAY-TXN',
      invoiceId: ds.invoiceId || '',
      amount: Number(ds.amount || 0),
      msmeInterest: Number(ds.msmeInterest || 0),
      currency: ds.currency || 'INR',
      vpa: ds.vpa || '',
      payeeName: ds.payeeName || '',
      customer: ds.customer || '',
      note: ds.note || '',
      customQrSrc: ds.customQr || ''
    });
  }

  global.document.addEventListener('click', handleDeclarativeClick);

  const api = {
    version: '1.1.0-offline',
    mode: 'offline',
    configure(config = {}) {
      if (config && typeof config === 'object') {
        globalConfig = { ...globalConfig, ...config };
      }
      return api;
    },
    pay,
    close,
    isOffline,
    buildUpiUri,
    generateQrDataUrl: generateLocalQrDataUrl,
    getPendingReceipts: readPendingReceipts,
    removePendingReceipt,
    clearPendingReceipts,
    syncPendingReceipts
  };

  global.Youpi = api;
  global.YoupiPay = api;
})(typeof window !== 'undefined' ? window : globalThis);
