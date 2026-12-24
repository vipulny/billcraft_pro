'use strict';
/**
 * VNGP Pay — Offline-First Payment Gateway (bill/vngp-pay.js)
 * Works 100% locally without external CDNs, remote QR servers, or third-party PG endpoints.
 * Supports declarative [data-vngp-pay] triggers and programmatic window.VngpPay.pay(options).
 */
(function (global) {
  if (!global || !global.document) return;

  // Preserve unsynced receipts from earlier versions.
  const STORAGE_KEY = 'youpi_pay_offline_receipts_v1';
  const STYLE_ID = 'vngp-pay-offline-styles';
  const MODAL_ID = 'vngp-pay-modal-backdrop';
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

  // Merchant reference for the payment link and receipt. Only a bank can issue a UTR.
  function generatePaymentRef() {
    const bytes = global.crypto.getRandomValues(new Uint8Array(10));
    return 'VNGP' + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('').toUpperCase();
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
      console.warn('VNGP Pay local QR generation failed:', err);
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
      console.warn('VNGP Pay could not persist offline receipt:', err);
      return false;
    }
  }

  function queuePendingReceipt(receipt) {
    const list = readPendingReceipts();
    const entry = {
      id: receipt.id || generatePaymentRef(),
      status: 'pending_sync',
      offline: true,
      queuedAt: new Date().toISOString(),
      ...receipt
    };
    list.unshift(entry);
    writePendingReceipts(list);
    try {
      global.dispatchEvent(new CustomEvent('vngp:offline-queued', { detail: entry }));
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
      .vngp-card {
        width: min(470px, 100%); max-height: 92vh; overflow-y: auto;
        background: #ffffff; color: #0f172a;
        border-radius: 16px; border: 1px solid #cbd5e1;
        box-shadow: 0 24px 60px rgba(15, 23, 42, 0.32);
        padding: 18px 18px 16px; position: relative;
      }
      .vngp-head {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        border-bottom: 1px solid #e2e8f0; padding-bottom: 11px; margin-bottom: 12px;
      }
      .vngp-brand { display: flex; align-items: center; gap: 9px; }
      .vngp-logo {
        width: 34px; height: 34px; border-radius: 10px;
        background: linear-gradient(135deg, #0f766e, #0d9488);
        color: #fff; font-weight: 900; font-size: 16px;
        display: flex; align-items: center; justify-content: center;
        box-shadow: 0 3px 8px rgba(15, 118, 110, 0.25);
      }
      .vngp-title { font-size: 15.5px; font-weight: 800; line-height: 1.15; color: #0f172a; }
      .vngp-sub { font-size: 11px; color: #475569; font-weight: 600; margin-top: 2px; }
      .vngp-badges { display: flex; align-items: center; gap: 6px; }
      .vngp-pill {
        font-size: 10px; font-weight: 800; padding: 3px 8px; border-radius: 999px;
        letter-spacing: 0.3px; text-transform: uppercase;
      }
      .vngp-pill.offline { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
      .vngp-pill.online { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
      .vngp-close {
        border: 1px solid #cbd5e1; background: #f8fafc; color: #334155;
        width: 28px; height: 28px; border-radius: 8px; font-size: 18px; line-height: 1;
        cursor: pointer; display: inline-flex; align-items: center; justify-content: center;
      }
      .vngp-close:hover { background: #e2e8f0; }
      .vngp-summary {
        background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px;
        padding: 10px 12px; margin-bottom: 12px; display: flex;
        justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;
      }
      .vngp-summary-meta { font-size: 12px; color: #334155; }
      .vngp-summary-meta strong { display: block; font-size: 13.5px; color: #0f172a; }
      .vngp-summary-amt { text-align: right; }
      .vngp-summary-amt .lbl { font-size: 10.5px; color: #64748b; font-weight: 700; text-transform: uppercase; }
      .vngp-summary-amt .val { font-size: 20px; font-weight: 900; color: #0f766e; }
      .vngp-modes {
        display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; margin-bottom: 12px;
      }
      .vngp-mode-btn {
        border: 1px solid #cbd5e1; background: #fff; color: #334155;
        border-radius: 9px; padding: 7px 6px; font-size: 11.5px; font-weight: 700;
        cursor: pointer; text-align: center; transition: all 0.12s ease;
      }
      .vngp-mode-btn.active {
        background: #0f766e; color: #fff; border-color: #0f766e;
        box-shadow: 0 2px 6px rgba(15, 118, 110, 0.25);
      }
      .vngp-qr-box {
        border: 1.5px dashed #99f6e4; background: #f0fdfa; border-radius: 12px;
        padding: 12px; text-align: center; margin-bottom: 12px;
      }
      .vngp-qr-frame {
        width: 176px; height: 176px; margin: 6px auto 8px;
        background: #fff; border: 1px solid #ccfbf1; border-radius: 10px;
        display: flex; align-items: center; justify-content: center; padding: 6px;
      }
      .vngp-qr-frame img { width: 100%; height: 100%; object-fit: contain; display: block; }
      .vngp-vpa-chip {
        display: inline-block; font-size: 11.5px; font-weight: 700; color: #115e59;
        background: #ccfbf1; padding: 3px 9px; border-radius: 999px; word-break: break-all;
      }
      .vngp-qr-actions {
        display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; margin-top: 9px;
      }
      .vngp-field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 9px; margin-bottom: 10px; }
      .vngp-field { display: flex; flex-direction: column; gap: 4px; }
      .vngp-field.full { grid-column: 1 / -1; }
      .vngp-field label { font-size: 11px; font-weight: 700; color: #334155; }
      .vngp-field input, .vngp-field select {
        width: 100%; box-sizing: border-box; padding: 8px 10px; font-size: 13px;
        border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; color: #0f172a;
      }
      .vngp-field input:focus { outline: 2px solid #99f6e4; border-color: #0f766e; }
      .vngp-inline-row { display: flex; gap: 6px; align-items: center; }
      .vngp-btn {
        border: 1px solid #cbd5e1; background: #fff; color: #0f172a;
        border-radius: 9px; padding: 8px 12px; font-size: 12.5px; font-weight: 700;
        cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 5px;
      }
      .vngp-btn.sm { padding: 5px 9px; font-size: 11px; }
      .vngp-btn.primary { background: #0f766e; border-color: #0f766e; color: #fff; }
      .vngp-btn.primary:hover { background: #0d625b; }
      .vngp-btn:disabled { opacity: 0.6; cursor: not-allowed; }
      .vngp-notice {
        font-size: 11.5px; line-height: 1.4; padding: 8px 10px; border-radius: 9px; margin-bottom: 10px;
      }
      .vngp-notice.warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
      .vngp-notice.err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
      .vngp-notice.ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
      .vngp-footer {
        display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap;
        border-top: 1px solid #e2e8f0; padding-top: 11px; margin-top: 6px;
      }
      @media (max-width: 480px) {
        .vngp-modes { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .vngp-field-grid { grid-template-columns: 1fr; }
      }
    `;
    global.document.head.appendChild(style);
  }

  function close(reason = 'closed') {
    if (activeSession?.processing) return;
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
    if (activeSession?.processing) return Promise.resolve({status:'cancelled', reason:'busy'});
    if (activeSession) close('replaced');

    const modes = Array.isArray(rawOptions.modes) && rawOptions.modes.length
      ? rawOptions.modes.map(m => String(m))
      : DEFAULT_MODES;
    const requestedMode = String(rawOptions.initialMethod || '').trim();
    let selectedMode = modes.includes(requestedMode)
      ? requestedMode
      : (modes.includes('UPI') ? 'UPI' : modes[0]);

    const merchantRef = generatePaymentRef();
    const opts = {
      kind: String(rawOptions.kind || 'invoice'),
      flowTitle: String(rawOptions.flowTitle || 'VNGP Pay Gateway'),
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
      initialRef: String(rawOptions.initialRef || '').trim() || merchantRef,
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
        <div class="vngp-card">
          <div class="vngp-head">
            <div class="vngp-brand">
              <div class="vngp-logo" aria-hidden="true">₹</div>
              <div>
                <div class="vngp-title">${esc(opts.flowTitle)}</div>
                <div class="vngp-sub">${esc(opts.flowSubtitle)}</div>
              </div>
            </div>
            <div class="vngp-badges">
              <span id="vngpNetBadge" class="vngp-pill ${offlineNow ? 'offline' : 'online'}">${offlineNow ? 'Offline Mode' : 'Local Ready'}</span>
              <button type="button" class="vngp-close" id="vngpCloseBtn" aria-label="Close payment gateway">&times;</button>
            </div>
          </div>

          <div class="vngp-summary">
            <div class="vngp-summary-meta">
              <strong>${esc(opts.orderId)}</strong>
              <span>${esc(opts.customer || opts.payeeName)}</span>
              ${opts.msmeInterest > 0 ? `<div style="font-size:10.5px;color:#9f1239;font-weight:700;margin-top:2px">+ MSME Interest: ${esc(formatCurrency(opts.msmeInterest, opts.currency))}</div>` : ''}
            </div>
            <div class="vngp-summary-amt">
              <div class="lbl">Payable</div>
              <div class="val" id="vngpPayablePreview">${esc(formatCurrency(opts.amount + opts.msmeInterest, opts.currency))}</div>
            </div>
          </div>

          <div class="vngp-modes" id="vngpModesBar" style="grid-template-columns:repeat(${Math.min(4, Math.max(1, opts.modes.length))}, minmax(0, 1fr))">
            ${opts.modes.map(mode => `<button type="button" class="vngp-mode-btn ${mode === selectedMode ? 'active' : ''}" data-vngp-mode="${esc(mode)}">${esc(mode)}</button>`).join('')}
          </div>

          <div id="vngpUpiPanel" class="vngp-qr-box" style="display:${selectedMode === 'UPI' ? 'block' : 'none'}">
            <div style="font-size:11px;font-weight:800;color:#0f766e;letter-spacing:0.4px">SCAN &amp; PAY VIA ANY UPI APP (LOCAL OFFLINE QR)</div>
            <div class="vngp-qr-frame" id="vngpQrFrame"></div>
            <div id="vngpVpaDisplay"></div>
            <div class="vngp-inline-row" style="margin-top:8px">
              <input id="vngpVpaInput" type="text" value="${esc(currentVpa)}" placeholder="${esc(opts.vpaPlaceholder)}" style="flex:1;padding:6px 9px;font-size:12px;border:1px solid #99f6e4;border-radius:8px;background:#fff">
            </div>
            <div class="vngp-qr-actions" id="vngpQrActions"></div>
          </div>

          <div class="vngp-field-grid">
            <div class="vngp-field">
              <label for="vngpAmountInput">${opts.msmeInterest > 0 ? 'Principal Amount' : 'Payment Amount'} (${esc(opts.currency)})</label>
              <div class="vngp-inline-row">
                <input id="vngpAmountInput" type="number" min="0.01" step="0.01" value="${maxPrincipal > 0 ? maxPrincipal.toFixed(2) : ''}" ${opts.allowPartial ? '' : 'readonly'}>
                ${opts.allowPartial && maxPrincipal > 0 ? `<button type="button" class="vngp-btn sm" id="vngpFullAmtBtn" title="Reset to full balance">Full</button>` : ''}
              </div>
            </div>
            <div class="vngp-field">
              <label for="vngpDateInput">Payment Date</label>
              <input id="vngpDateInput" type="date" value="${esc(opts.date)}">
            </div>
            <div class="vngp-field full">
              <label for="vngpRefInput">Payment reference (auto-filled)</label>
              <div class="vngp-inline-row">
                <input id="vngpRefInput" type="text" value="${esc(opts.initialRef)}" placeholder="Optional bank reference" autocomplete="off" style="flex:1">
              </div>
            </div>
          </div>

          <div id="vngpStatusBanner" class="vngp-notice ${offlineNow ? 'warn' : ''}" style="display:${offlineNow ? 'block' : 'none'}">
            ${offlineNow ? 'Offline mode active: QR code generation and payment capture work offline. Receipt will be queued locally until server/MySQL is online.' : ''}
          </div>

          <div class="vngp-footer">
            <button type="button" class="vngp-btn" id="vngpCancelBtn">Cancel</button>
            <button type="button" class="vngp-btn primary" id="vngpConfirmBtn">${esc(opts.confirmLabel)}</button>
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
      const vpaInput = byId('vngpVpaInput');
      const amountInput = byId('vngpAmountInput');
      const dateInput = byId('vngpDateInput');
      const refInput = byId('vngpRefInput');
      const qrFrame = byId('vngpQrFrame');
      const vpaDisplay = byId('vngpVpaDisplay');
      const qrActions = byId('vngpQrActions');
      const upiPanel = byId('vngpUpiPanel');
      const statusBanner = byId('vngpStatusBanner');
      const confirmBtn = byId('vngpConfirmBtn');
      const netBadge = byId('vngpNetBadge');
      const payablePreview = byId('vngpPayablePreview');

      function showBanner(type, text) {
        if (!text) {
          statusBanner.style.display = 'none';
          statusBanner.textContent = '';
          return;
        }
        statusBanner.className = `vngp-notice ${type}`;
        statusBanner.textContent = text;
        statusBanner.style.display = 'block';
      }

      let qrTimer;
      let lastUri = null;
      function refreshQrAndPreview(event) {
        clearTimeout(qrTimer);
        const enteredAmt = Math.max(0, round2(amountInput.value || 0));
        const totalPay = round2(enteredAmt + opts.msmeInterest);
        payablePreview.textContent = formatCurrency(totalPay, opts.currency);

        currentVpa = String(vpaInput.value || '').trim();
        if (selectedMode !== 'UPI') return;
        if (event?.type === 'input') {
          // Remove the old payment target immediately while the amount is changing.
          lastUri = null;
          qrFrame.textContent = '';
          qrActions.replaceChildren();
          vpaDisplay.textContent = '';
          qrTimer = setTimeout(refreshQrAndPreview, 120);
          return;
        }
        const upiUri = currentVpa ? buildUpiUri({
          vpa: currentVpa,
          payeeName: opts.payeeName,
          amount: totalPay,
          currency: opts.currency,
          note: opts.note || `Payment_${opts.orderId}`,
          orderId: merchantRef
        }) : '';

        if (upiUri === lastUri) return;
        lastUri = upiUri;
        const qrDataUrl = upiUri ? generateLocalQrDataUrl(upiUri, 170) : (opts.customQrSrc || '');
        if (qrDataUrl) {
          qrFrame.innerHTML = `<img src="${esc(qrDataUrl)}" alt="VNGP Pay Offline UPI QR">`;
        } else {
          qrFrame.innerHTML = `<span style="font-size:11px;color:#64748b;padding:10px">${currentVpa ? 'QR encoder unavailable' : 'Enter UPI VPA ID below to generate offline QR'}</span>`;
        }

        vpaDisplay.innerHTML = currentVpa
          ? `<span class="vngp-vpa-chip">${esc(currentVpa)}</span>`
          : '';

        qrActions.innerHTML = upiUri
          ? `<a class="vngp-btn sm primary" href="${esc(upiUri)}">⚡ Open UPI App</a>
             <button type="button" class="vngp-btn sm" id="vngpCopyUriBtn">Copy UPI Link</button>`
          : '';

        const copyBtn = byId('vngpCopyUriBtn');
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
        netBadge.className = `vngp-pill ${offline ? 'offline' : 'online'}`;
        netBadge.textContent = offline ? 'Offline Mode' : 'Local Ready';
      }

      const onKeyDown = e => {
        if (e.key === 'Escape') close('escape');
      };
      global.document.addEventListener('keydown', onKeyDown);
      global.addEventListener('online', updateNetworkState);
      global.addEventListener('offline', updateNetworkState);
      session.onEscapeCleanup = () => {
        clearTimeout(qrTimer);
        global.document.removeEventListener('keydown', onKeyDown);
        global.removeEventListener('online', updateNetworkState);
        global.removeEventListener('offline', updateNetworkState);
      };

      backdrop.addEventListener('click', e => {
        if (e.target === backdrop) close('backdrop');
      });
      byId('vngpCloseBtn').addEventListener('click', () => close('close_button'));
      byId('vngpCancelBtn').addEventListener('click', () => close('cancel_button'));

      byId('vngpModesBar').addEventListener('click', e => {
        const btn = e.target.closest('[data-vngp-mode]');
        if (!btn) return;
        selectedMode = btn.getAttribute('data-vngp-mode') || 'UPI';
        backdrop.querySelectorAll('.vngp-mode-btn').forEach(el => {
          el.classList.toggle('active', el === btn);
        });
        upiPanel.style.display = selectedMode === 'UPI' ? 'block' : 'none';
        refreshQrAndPreview();
      });

      vpaInput.addEventListener('input', refreshQrAndPreview);
      amountInput.addEventListener('input', refreshQrAndPreview);
      byId('vngpFullAmtBtn')?.addEventListener('click', () => {
        amountInput.value = maxPrincipal > 0 ? maxPrincipal.toFixed(2) : '';
        refreshQrAndPreview();
      });
      refInput.addEventListener('blur', () => {
        if (!refInput.value.trim()) refInput.value = opts.initialRef;
      });

      confirmBtn.addEventListener('click', async () => {
        if (session.settled || session.processing) return;
        const paidPrincipal = round2(amountInput.value || 0);
        if (!Number.isFinite(paidPrincipal) || paidPrincipal <= 0) {
          showBanner('err', 'Please enter a valid payment amount greater than zero.');
          amountInput.focus();
          return;
        }
        const refVal = String(refInput.value || '').trim() || opts.initialRef;
        refInput.value = refVal;

        const payload = {
          gateway: 'vngp-pay',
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

        session.processing = true;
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
            if (backdrop.isConnected) backdrop.remove();
            if (activeSession === session) activeSession = null;
            session.onEscapeCleanup?.();
            resolve(out);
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
            if (backdrop.isConnected) backdrop.remove();
            if (activeSession === session) activeSession = null;
            session.onEscapeCleanup?.();
            resolve(out);
            return;
          }
          session.processing = false;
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
    const trigger = event.target?.closest?.('[data-vngp-pay]');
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
    generatePaymentRef,
    close,
    isOffline,
    buildUpiUri,
    generateQrDataUrl: generateLocalQrDataUrl,
    getPendingReceipts: readPendingReceipts,
    removePendingReceipt,
    clearPendingReceipts,
    syncPendingReceipts
  };

  global.VngpPay = api;
})(typeof window !== 'undefined' ? window : globalThis);
