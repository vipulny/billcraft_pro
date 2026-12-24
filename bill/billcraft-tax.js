'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
/* BillCraft Pro — Advanced GST, TDS & Income-tax workbench.
   This module stores working papers separately from the accounting ledgers.
   Government-portal reconciliation and final statutory filing remain external steps. */
(function () {
  const WB = () => {
    const config = db.settings?.advancedTaxCompliance;
    const defaults = { entries: [], advanceTaxPayments: [], depreciationBlocks: [], lossCarryForward: [], gstr2bRows: [], gstr2bMatches: [], profile: {}, gstInterestRate: 18, gstLateFeePerDay: 50, tdsInterestBeforeDeduction: 1, tdsInterestAfterDeduction: 1.5, tds234EPerDay: 200 };
    if (!config || typeof config !== 'object') return defaults;
    return { ...defaults, ...config, entries: Array.isArray(config.entries) ? config.entries : [], advanceTaxPayments: Array.isArray(config.advanceTaxPayments) ? config.advanceTaxPayments : [], depreciationBlocks: Array.isArray(config.depreciationBlocks) ? config.depreciationBlocks : [], lossCarryForward: Array.isArray(config.lossCarryForward) ? config.lossCarryForward : [], gstr2bRows: Array.isArray(config.gstr2bRows) ? config.gstr2bRows : [], gstr2bMatches: Array.isArray(config.gstr2bMatches) ? config.gstr2bMatches : [], profile: config.profile && typeof config.profile === 'object' ? config.profile : {} };
  };
  const n = v => (v === null || v === undefined || typeof v === 'boolean' || String(v).trim() === '') ? null : (Number.isFinite(Number(v)) ? Number(v) : null);
  const r2 = v => { const num = n(v); if (num === null) return null; return typeof round2 === 'function' ? round2(num) : (() => { const [coefficient, exponent = '0'] = Math.abs(num).toString().split('e'); const shifted = Number(coefficient + 'e' + (Number(exponent) + 2)); return Number.isFinite(shifted) ? Math.sign(num) * Math.round(shifted) / 100 || 0 : num; })(); };
  const d0 = () => typeof today === 'function' ? today() : (() => { const date = new Date(); return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`; })();
  const money0 = v => { const num = n(v); if (num === null) return 'N/A'; return typeof money === 'function' ? money(num) : '₹' + r2(num).toLocaleString('en-IN'); };
  const esc0 = v => (typeof esc === 'function' ? esc(String(v ?? '')) : String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])));
  const fyStart = () => {
    try { return getFyDates().start; } catch (_) { return '2026-04-01'; }
  };
  const fyEnd = () => {
    try { return getFyDates().end; } catch (_) { return '2027-03-31'; }
  };
  const currentTaxYearIsNewAct = date => String(date || d0()) >= '2026-04-01';
  const msmeDeductionRef = () => currentTaxYearIsNewAct(fyStart()) ? 'Section 37(2)(g), Income-tax Act, 2025' : 'Section 43B(h), Income-tax Act, 1961';
  const depreciationRef = () => currentTaxYearIsNewAct(fyStart()) ? 'Section 33, Income-tax Act, 2025' : 'Section 32, Income-tax Act, 1961';
  const lossRef = () => currentTaxYearIsNewAct(fyStart()) ? 'Section 112, Income-tax Act, 2025' : 'Section 72, Income-tax Act, 1961';
  const badge = (label, cls = '') => `<span class="badge ${cls}" style="margin-right:5px">${esc0(label)}</span>`;
  const field = (label, id, type = 'number', value = '', more = '') => `<div class="field"><label>${label}</label><input id="${id}" type="${type}" value="${esc0(value)}" ${more}></div>`;
  const card = (title, body, note = '') => `<div class="card" style="margin:12px 0"><h3 style="margin:0 0 10px">${title}</h3>${body}${note ? `<div class="info-callout" style="margin-top:10px">${note}</div>` : ''}</div>`;
  const btn = (label, action, cls = 'primary') => `<button type="button" class="btn ${cls}" onclick="${action}">${label}</button>`;
  const taxTableRows = () => WB().entries.slice(-30).reverse().map(x => `<tr><td>${esc0(x.date)}</td><td>${esc0(x.type)}</td><td>${esc0(x.ref || x.note || '—')}</td><td class="num">${money0(x.amount)}</td></tr>`).join('') || '<tr><td colspan="4" class="empty">No working-paper entries yet.</td></tr>';
  window.workbenchDepreciationResults = [];
  window.workbenchPnl = { netProfit: 0, depreciation: 0 };
  window.workbenchServerSummary = { taxDepreciationTotal: 0, msmeAddbackTotal: 0, complianceTotals: {} };
  window.workbenchAdvanceTaxTotals = { june: 0, september: 0, december: 0, march: 0 };
  const workbenchDepreciationCalc = index => window.workbenchDepreciationResults[index] || { dep: 0, closing: 0, usedDays: 0, halfRate: false, blockBase: 0 };

  const tabs = [['linked', 'Linked Books'], ['gst', 'GST Advanced'], ['tds', 'TDS & Salary'], ['income', 'Income Tax'], ['register', 'Register / Reports']];
  window.openAdvancedTaxComplianceModal = function (tab = 'linked') { window.renderBillCraftTaxWorkbench(tab); };
  window.renderBillCraftTaxWorkbench = async function (tab = 'linked') {
    const host = document.getElementById('sharedModalHost');
    if (!host) return;
    if (tab === 'income' || tab === 'register') {
      try {
        const response = await databaseRequest('calculate_tax_workbench', activeFY, { calculation: { operation: 'depreciation_preview' } });
        const result = response.result || {};
        window.workbenchDepreciationResults = [];
        (result.blocks || []).forEach(row => window.workbenchDepreciationResults[row.index] = row);
        window.workbenchPnl = result.pnl || window.workbenchPnl;
        window.workbenchAdvanceTaxTotals = result.advanceTotals || window.workbenchAdvanceTaxTotals;
        window.workbenchServerSummary = { taxDepreciationTotal: Number(result.taxDepreciationTotal || 0), msmeAddbackTotal: Number(result.msmeAddbackTotal || 0), complianceTotals: result.complianceTotals || {} };
      } catch (error) { msg(error.message || 'Could not load tax workbench summary from PHP.', true); return; }
    }
    const nav = tabs.map(([id, label]) => `<button type="button" class="btn ${tab === id ? 'primary' : ''}" onclick="withButtonLoading(this, () => renderBillCraftTaxWorkbench('${id}'))">${label}</button>`).join(' ');
    const body = tab === 'linked' ? '<div id="wb_linked_summary" aria-live="polite">Loading linked records…</div>'
      : tab === 'gst' ? gstTab() : tab === 'tds' ? tdsTab() : tab === 'income' ? incomeTab() : registerTab();
    host.innerHTML = `<div class="form-popup"><div class="popup-card" style="max-width:1120px;width:min(96vw,1120px);max-height:94vh;overflow:auto">
      <button class="popup-close" onclick="closePopup('sharedModalHost')">&times;</button>
      <h2 style="margin:0 0 6px">Advanced Tax Compliance Workbench</h2>
      <p class="muted" style="margin:0 0 12px">${esc0(getActiveFY())} · Check GST, TDS and income tax against your accounting records</p>
      <div style="display:flex;gap:7px;flex-wrap:wrap;margin:10px 0 14px">${nav}</div>
      ${body}
      <div class="info-callout" style="margin-top:14px"><b>Compliance status:</b> ये calculations और registers आपके accounting data/आपके inputs पर आधारित working papers हैं। GSTR-2B CSV matching portal का प्रमाणित API verification नहीं है। RCM / cess / LUT / SEZ / composition entries अभी मूल invoice/stock GST engine या GSTR-1/3B को स्वतः पोस्ट नहीं करतीं। Return file करने से पहले GST portal, challan, AIS/26AS और लागू Act/Rules से मिलान करें।</div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">${btn('Close', "closePopup('sharedModalHost')", '')}</div>
    </div></div>`;
    if (tab === 'linked') await loadLinkedBooks(host.querySelector('#wb_linked_summary'));
    if (tab === 'gst') await window.scanRule37();
  };

  async function loadLinkedBooks(target) {
    if (!target) return;
    const fy = getActiveFY();
    try {
      const response = await databaseRequest('calculate_tax_workbench', fy, { calculation: { operation: 'linked_overview' } });
      if (!target.isConnected || fy !== getActiveFY()) return;
      const data = response.result;
      if (data.futureYear) {
        target.textContent = 'This financial year has not started.';
        return;
      }
      const metrics = [
        ['Sales invoices', 'invoice', [['Taxable turnover', data.turnover]]],
        ['Purchases and suppliers', 'purchases', [['Purchases before GST', data.purchases], ['180-day purchase bills to review', data.rule37.count, 'count']]],
        ['Expenses', 'expenses', [['Operating expenses', data.expenses]]],
        ['GST ledgers', 'gst', [['GST due', data.gstDue], ['Unused ITC', data.itc], ['GST challans recorded', data.gstPaid]]],
        ['Payroll', 'employees', [['Payroll PF due', data.payrollPf]]],
        ['Fixed assets', 'assets', [['Book depreciation', data.bookDepreciation]]],
        ['Cash and bank', 'banking', [['Net account balance', data.cashAndBank]]],
        ['Profit &amp; Loss', 'profit', [['Profit before tax', data.profit]]],
        ['TDS and advance tax', 'gst', [['TDS payable', data.tdsDue], ['TDS receivable', data.tdsReceivable], ['Advance-tax challans recorded', data.advanceTax]]],
      ];
      const cards = metrics.map(([title, tab, items]) => {
        const rows = items.map(([label, value, kind]) => `<div class="report-summary-row"><span>${esc0(label)}</span>
          <b>${kind === 'count' ? n(value) : money0(value)}</b></div>`).join('');
        return card(title, rows + btn('Open source tab', `closePopup('sharedModalHost');go('${tab}')`, 'sm'));
      }).join('');
      target.innerHTML = `<p class="muted">Books through ${esc0(data.asOf)}. Purchase payment review runs as of ${esc0(data.rule37.asOf)}.</p>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(230px,100%),1fr));gap:10px">${cards}</div>
        <div>${btn('Review purchase ITC', "renderBillCraftTaxWorkbench('gst')", 'sm')}
          ${btn('Open supplier register', "closePopup('sharedModalHost');go('suppliers')", 'sm')}
          ${btn('Open reports', "closePopup('sharedModalHost');go('reports')", 'sm')}</div>`;
    } catch (error) {
      if (target.isConnected) target.innerHTML = `<div class="info-callout">${esc0(error.message || 'Could not load the linked books.')}
        ${btn('Retry', "renderBillCraftTaxWorkbench('linked')", 'sm')}</div>`;
    }
  }

  function gstTab() {
    const c = WB();
    const recent = c.gstr2bMatches || [];
    const matchCounts = c.gstr2bStatusCounts || { Matched: 0, Mismatch: 0, 'Only in 2B': 0, 'Only in Books': 0 };
    return `
      <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px">
        ${card('1. Inward RCM + GST Cess', `
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">
            ${field('Taxable value (₹)', 'wb_rcm_value')}${field('GST rate (%)', 'wb_rcm_rate', 'number', 18, 'step="0.01" min="0"')}
            ${field('Cess rate (%)', 'wb_rcm_cess', 'number', 0, 'step="0.01" min="0"')}${field('Invoice / supplier reference', 'wb_rcm_ref', 'text', '', 'maxlength="100"')}
            ${field('Invoice date', 'wb_rcm_date', 'date', d0())}<div class="field"><label>Place of supply tax type</label><select id="wb_rcm_tax_type"><option value="intra">Intra-state (CGST + SGST)</option><option value="inter">Inter-state (IGST)</option></select></div>
            <label style="display:flex;align-items:center;gap:8px;margin:6px 0"><input id="wb_rcm_itc_eligible" type="checkbox"> Potential ITC eligible after RCM tax is paid and conditions are met</label>
          </div>
          <div style="margin-top:8px">${btn('Calculate & Save RCM', 'saveWbRcm()')}</div>
          <small class="muted">RCM GST is split into CGST/SGST or IGST. Cess calculator is percentage-only; per-unit cess is not modelled. Optional ITC is stored only as a potential credit; do not claim until RCM tax is paid and ITC conditions are verified.</small>
        `, 'Select RCM applicability and tax rate from the relevant notification/HSN/SAC. This calculator does not decide whether a supply is legally under RCM.')}
        ${card('2. Export / LUT / SEZ / Composition', `
          <div class="field"><label>Supply category</label><select id="wb_supply_type"><option value="domestic">Domestic taxable supply</option><option value="export-lut">Export under LUT / Bond (without IGST)</option><option value="export-igst">Export with IGST payment</option><option value="sez-lut">Supply to SEZ under LUT / Bond</option><option value="sez-igst">Supply to SEZ with IGST payment</option><option value="composition">Composition scheme turnover</option></select></div>
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">
            ${field('Taxable value / turnover (₹)', 'wb_supply_value')}${field('Applicable GST rate (%)', 'wb_supply_rate', 'number', 18, 'step="0.01" min="0"')}
            ${field('Comp. rate (%) — enter applicable rate', 'wb_comp_rate', 'number', n(c.profile.compositionRate) || 1, 'step="0.01" min="0"')}${field('Cess rate (%)', 'wb_supply_cess', 'number', 0, 'step="0.01" min="0"')}
          </div>
          <label style="display:flex;align-items:center;gap:8px;margin:8px 0"><input id="wb_composition_active" type="checkbox" ${c.profile.compositionActive ? 'checked' : ''} onchange="saveWbCompositionFlag()"> Business has opted for composition scheme</label>
          <div>${btn('Calculate & Save Supply', 'saveWbSupply()')}</div>
          <small class="muted">LUT / SEZ are zero-rated only when conditions are met. Composition rate varies by category and scheme; enter the rate applicable to the taxpayer. Composition cannot be treated as a normal ITC-chain supply.</small>
        `)}
      </div>
      ${card('3. GSTR-2B Reconciliation (CSV import)', `
        <p class="muted">GST portal से GSTR-2B का CSV export चुनें। ऐप supplier GSTIN + invoice number और उपलब्ध tax amounts से आपके purchase register से मिलान करेगा।</p>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px;align-items:end">
          <div class="field"><label>GSTR-2B CSV file</label><input id="wb_2b_file" type="file" accept=".csv,text/csv"></div>
          ${btn('Import & Match', 'importGstr2bCsv()')}
          ${btn('Export Match Report CSV', 'exportGstr2bReport()', '')}
        </div>
        <div class="grid stats" style="margin-top:10px">
          <div class="stat-card-3d"><div class="stat-label">Matched</div><div class="stat-val green">${Number(matchCounts.Matched || 0)}</div></div>
          <div class="stat-card-3d"><div class="stat-label">Mismatch</div><div class="stat-val red">${Number(matchCounts.Mismatch || 0)}</div></div>
          <div class="stat-card-3d"><div class="stat-label">Only in 2B</div><div class="stat-val">${Number(matchCounts['Only in 2B'] || 0)}</div></div>
          <div class="stat-card-3d"><div class="stat-label">Only in Books</div><div class="stat-val">${Number(matchCounts['Only in Books'] || 0)}</div></div>
        </div>
        <div class="tablewrap" style="margin-top:10px;max-height:250px;overflow:auto"><table><thead><tr><th>Status</th><th>Supplier GSTIN</th><th>Invoice</th><th>Books taxable</th><th>2B taxable</th><th>Variance GST incl. cess</th></tr></thead><tbody>${recent.slice(0, 100).map(x => `<tr><td>${badge(x.status, x.status === 'Matched' ? 'green' : x.status === 'Mismatch' ? 'red' : '')}</td><td>${esc0(x.gstin || '—')}</td><td>${esc0(x.invoice || '—')}</td><td class="num">${money0(x.booksTaxable)}</td><td class="num">${money0(x.twoBTaxable)}</td><td class="num">${money0(x.taxVariance)}</td></tr>`).join('') || '<tr><td colspan="6" class="empty">No GSTR-2B reconciliation imported.</td></tr>'}</tbody></table></div>
      `, 'CSV formats can vary by portal export/version. If columns are not recognised, the import will stop without replacing the previous reconciliation.')}
      <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px">
        ${card('4. Rule 37 — 180-day payment test', `
          <p class="muted">Purchase register में 180 दिन से पुराने invoices जिनमें payment बाकी है, उन्हें candidate ITC reversal के रूप में दिखाएँ।</p>
          ${btn('Scan purchase register', 'scanRule37()', '')}
          <div id="wb_rule37_results" aria-live="polite" style="margin-top:10px">पर्चेज़ रिकॉर्ड जाँचे जा रहे हैं…</div>
          
        `, 'यह scan purchase.paidAmount/status पर आधारित है और RCM purchases को छोड़ता है। ITC availment date, supplier-ledger settlement तथा interest period को अलग से verify करें; केवल candidate मिलने से reversal स्वतः पोस्ट नहीं होता. Reversal can be re-availed after payment, subject to rules.')}
        ${card('5. Rule 42 / 43 ITC reversal working', `
          <p class="muted">Common ITC और exempt/total turnover के आधार पर indicative ratio calculation.</p>
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">
            ${field('Common ITC (₹)', 'wb_r42_common')}${field('Exempt turnover (₹)', 'wb_r42_exempt')}
            ${field('Total turnover (₹)', 'wb_r42_total')}${field('Non-business use ITC base (₹)', 'wb_r42_nonbusiness', 'number', 0)}
          </div>
          <div class="grid" style="grid-template-columns:repeat(3,minmax(0,1fr));gap:8px">${field('Calculated reversal — CGST (₹)', 'wb_r42_cgst', 'number', 0)}${field('SGST / UTGST (₹)', 'wb_r42_sgst', 'number', 0)}${field('IGST (₹)', 'wb_r42_igst', 'number', 0)}</div>
          <div>${btn('Calculate & Save Rule 42', 'calculateRule42()')}</div>
          <hr><p class="muted">Rule 43 (capital goods): enter the monthly common-credit base and exempt/total turnover ratio.</p>
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">${field('Monthly common capital ITC (₹)', 'wb_r43_common')}${field('Exempt turnover (₹)', 'wb_r43_exempt')}${field('Total turnover (₹)', 'wb_r43_total')}</div>
          <div class="grid" style="grid-template-columns:repeat(3,minmax(0,1fr));gap:8px">${field('Calculated reversal — CGST (₹)', 'wb_r43_cgst', 'number', 0)}${field('SGST / UTGST (₹)', 'wb_r43_sgst', 'number', 0)}${field('IGST (₹)', 'wb_r43_igst', 'number', 0)}</div>
          <div>${btn('Calculate & Save Rule 43', 'calculateRule43()', '')}</div>
        `, 'Rule 42/43 has exclusive, common, non-business, exempt and capital-goods adjustments. This calculator uses the ratio/base supplied here and is only a working estimate; it does not replace the full prescribed Rule 42/43 computation.')}
      </div>
      <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px">
        ${card('6. Section 16(4) — ITC last date', `
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">${field('Invoice date', 'wb_164_invoice', 'date', d0())}${field('Annual return filing date (optional)', 'wb_164_annual', 'date', '')}</div>
          ${btn('Check ITC time limit', 'checkSection164()', '')}
          <div id="wb_164_result" class="muted" style="margin-top:8px"></div>
        `, 'Current general rule: the earlier of 30 November following the relevant financial year or furnishing of the annual return, subject to invoice/debit-note-specific exceptions and any later statutory change.')}
        ${card('7. GST Section 50 interest + late fee', `
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">
            ${field('Unpaid tax payable through cash ledger (₹)', 'wb_gst_unpaid')}${field('Interest rate (% p.a.)', 'wb_gst_int_rate', 'number', c.gstInterestRate, 'step="0.01" min="0"')}
            ${field('Due date', 'wb_gst_due', 'date', d0())}${field('Actual tax payment date (interest)', 'wb_gst_paid', 'date', d0())}${field('Actual return filing date (late fee)', 'wb_gst_filed', 'date', d0())}
            ${field('Late fee per day (₹)', 'wb_gst_fee_day', 'number', c.gstLateFeePerDay, 'step="0.01" min="0"')}${field('Maximum late fee (₹; blank = no cap)', 'wb_gst_fee_cap', 'number', '', 'step="0.01" min="0"')}
          </div>
          ${btn('Calculate & Save GST charges', 'calculateGstDelayCharges()')}
        `, 'Section 50 interest is generally 18% p.a.; Rule 88B determines the base and manner. Late-fee caps depend on form, taxpayer category and notifications, so enter the applicable cap.')}
      </div>`;
  }

  function tdsTab() {
    const c = WB();
    return `
      ${card('1. Built-in TDS rate & threshold calculator', `
        <p class="muted">Common domestic payments. For payment/credit up to 31-03-2026, old Act section applies; from 01-04-2026, new Act table reference applies. Rent thresholds are applied month-wise.</p>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:8px">
          <div class="field"><label>TDS category</label><select id="wb_tds_type" onchange="updateWbTdsSubtypes()"><option value="194C">194C — Contractor</option><option value="194J">194J — Professional / technical</option><option value="194H">194H — Commission / brokerage</option><option value="194I">194I — Rent</option></select></div>
          <div class="field"><label>Sub-category</label><select id="wb_tds_sub"><option value="individual">Individual / HUF</option><option value="other">Other deductee</option></select></div>
          <label class="field full"><span><input id="wb_tds_payer_eligible" type="checkbox"> Payer meets the legal TDS applicability conditions</span></label>
          <label class="field full"><span><input id="wb_tds_payee_resident" type="checkbox"> Payee is resident in India</span></label>
          ${field('Payee / vendor', 'wb_tds_party', 'text', '', 'maxlength="100"')}${field('PAN', 'wb_tds_pan', 'text', '', 'maxlength="10"')}
          ${field('Earlier of credit or payment', 'wb_tds_date', 'date', d0())}${field('Current payment amount (₹)', 'wb_tds_base')}
          ${field('Monthly rent (₹) if Sec 194-I', 'wb_tds_monthly')}
        </div>
        ${btn('Calculate & Save TDS entry', 'calculateBuiltinTds()')}
        <div id="wb_tds_result" style="margin-top:10px"></div>
        <div class="tablewrap" style="margin-top:10px"><table><thead><tr><th>Old section</th><th>Common rate</th><th>Threshold</th><th>New Act reference for 01-04-2026 onward</th></tr></thead><tbody>
          <tr><td>194C</td><td>1% Individual/HUF; 2% others</td><td>₹30,000 single / ₹1,00,000 annual</td><td>Sec. 393(1), Table 6(i)</td></tr>
          <tr><td>194J</td><td>10% professional; 2% technical</td><td>₹50,000 annual</td><td>Sec. 393(1), Table 6(iii)</td></tr>
          <tr><td>194H</td><td>2%</td><td>₹20,000 annual</td><td>Sec. 393(1), Table 1(ii)</td></tr>
          <tr><td>194I</td><td>10% land/building/furniture; 2% plant/machinery</td><td>₹50,000 per month</td><td>Sec. 393(1), Table 2(ii)</td></tr><tr><td>New Act rent — other payer</td><td>2%</td><td>₹50,000 per month</td><td>Sec. 393(1), Table 2(i)</td></tr>
        </tbody></table></div>
      `, 'यह built-in quick list है; specified payer/payee conditions, PAN/non-PAN, lower/nil deduction certificate, GST component, contract aggregation and exceptional cases की पुष्टि करें। The calculator records a working amount and does not file TDS returns.')}
      <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px">
        ${card('2. Section 201(1A) — late deduction / deposit interest', `
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">${field('TDS amount (₹)', 'wb_201_amt')}${field('Tax deductible date', 'wb_201_due', 'date', d0())}${field('Actual deduction date', 'wb_201_deduct', 'date', d0())}${field('Statutory deposit due date', 'wb_201_deposit_due', 'date', '')}${field('Actual deposit date', 'wb_201_deposit', 'date', d0())}</div>
          ${btn('Calculate & Save 201(1A) interest', 'calculateTdsInterest()', '')}
          <div id="wb_201_result" style="margin-top:8px"></div>
        `, '1% per month/part for delay in deduction; 1.5% per month/part for delay in remitting tax after deduction. For events on/after 01-04-2026, see Income-tax Act, 2025 Section 398(3)(a).')}
        ${card('3. Section 234E / Section 427 — late TDS statement fee', `
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">${field('TDS/TCS amount (₹)', 'wb_234e_tax')}${field('TDS period end (reference)', 'wb_234e_event', 'date', d0())}${field('Statement due date', 'wb_234e_due', 'date', d0())}${field('Statement filing date', 'wb_234e_filed', 'date', d0())}</div>
          ${btn('Calculate & Save late fee', 'calculateTdsLateFee()', '')}
          <div id="wb_234e_result" style="margin-top:8px"></div>
        `, '₹200 per day, capped at the TDS/TCS amount. For periods up to 31-03-2026: section 234E (1961 Act); from 01-04-2026: section 427 (2025 Act).')}
      </div>
      ${card('4. Salary TDS — annual slab calculation (Tax Year 2026-27)', `
        <p class="muted">Income-tax Act, 2025 Section 392 salary withholding. Individual/HUF new-regime slab model for Tax Year 2026-27.</p>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:8px">
          ${field('Estimated annual salary (₹)', 'wb_salary_gross')}${field('Standard deduction (₹)', 'wb_salary_std', 'number', 75000)}
          ${field('Other taxable income (₹)', 'wb_salary_other', 'number', 0)}${field('Eligible deductions (₹)', 'wb_salary_ded', 'number', 0)}
          ${field('TDS already deducted (₹)', 'wb_salary_paid', 'number', 0)}${field('Salary months remaining', 'wb_salary_months', 'number', 12, 'min="1" max="12"')}
        </div>
        ${btn('Calculate salary TDS', 'calculateSalaryTds()')}
        <div id="wb_salary_result" style="margin-top:10px"></div>
        <small class="muted">For FY/TY before 2026-27, choose the applicable old-year regime and use the salary computation for that year. This current slab tool does not model every exemption/perquisite or non-resident case.</small>
      `, 'TY 2026-27 new regime slabs: ₹0–4L Nil; ₹4–8L 5%; ₹8–12L 10%; ₹12–16L 15%; ₹16–20L 20%; ₹20–24L 25%; above ₹24L 30%. Rebate/marginal relief and 4% cess are applied for resident individuals, subject to eligibility.')}
    `;
  }

  function incomeTab() {
    const c = WB();
    const pnl = window.workbenchPnl || { netProfit: 0, depreciation: 0 };
    const blocks = c.depreciationBlocks || [];
    const lossRows = c.lossCarryForward || [];
    const bookProfit = n(pnl.netProfit);
    const bookDep = n(pnl.depreciation);
    return `
      ${card(`1. Tax depreciation — block-wise WDV register (${depreciationRef()})`, `
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px">
          ${field('Block / asset class', 'wb_dep_name', 'text', '', 'maxlength="70"')}${field('Opening WDV (₹)', 'wb_dep_open')}${field('Current-year additions (₹)', 'wb_dep_add')}${field('Sale value / disposal (₹)', 'wb_dep_sale', 'number', 0)}${field('Depreciation rate (%)', 'wb_dep_rate', 'number', '', 'step="0.01" min="0" max="100" placeholder="Enter statutory rate %"')}${field('Put-to-use date of additions', 'wb_dep_date', 'date', d0())}
        </div>
        ${btn('Add / save depreciation block', 'addDepreciationBlock()')}
        <div class="tablewrap" style="margin-top:10px"><table><thead><tr><th>Block</th><th>Opening WDV</th><th>Additions</th><th>Sale</th><th>Rate</th><th>Claim</th><th>Closing WDV</th><th></th></tr></thead><tbody>${blocks.map((b, i) => { const calc = workbenchDepreciationCalc(i); return `<tr><td>${esc0(b.name)}</td><td class="num">${money0(b.opening)}</td><td class="num">${money0(b.additions)}</td><td class="num">${money0(b.sale)}</td><td class="num">${n(b.rate)}%</td><td class="num">${money0(calc.dep)}</td><td class="num">${money0(calc.closing)}</td><td><button class="btn danger sm" onclick="withButtonLoading(this, () => deleteDepreciationBlock(${i}))">Delete</button></td></tr>` }).join('') || '<tr><td colspan="8" class="empty">No depreciation blocks entered.</td></tr>'}</tbody></table></div>
        <p class="muted">Additions put to use for fewer than 180 days in the FY are modelled at half the normal WDV rate. Choose the correct block rate. Sale proceeds that extinguish a whole block, additional depreciation and special asset classes need separate review.</p>
      `)}
      <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px">
        ${card(`2. MSME payment / ${msmeDeductionRef()} add-back`, `
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">${field('MSME supplier / invoice', 'wb_msme_ref', 'text', '', 'maxlength="100"')}${field('Expense amount unpaid at year end (₹)', 'wb_msme_amount')}${field('Invoice date', 'wb_msme_invoice', 'date', d0())}${field('Acceptance / deemed acceptance date', 'wb_msme_accept', 'date', d0())}${field('Actual payment date (optional)', 'wb_msme_paid', 'date', '')}<div class="field"><label>Supplier classification</label><select id="wb_msme_class"><option value="micro">Micro enterprise</option><option value="small">Small enterprise</option><option value="medium">Medium enterprise (not covered)</option></select></div><div class="field"><label for="wb_msme_term">Written payment term in days (leave blank for 15-day statutory term)</label><input id="wb_msme_term" type="number" min="1" max="45" step="1"></div></div>
          ${btn(`Calculate & Save ${currentTaxYearIsNewAct(fyStart()) ? 'Section 37(2)(g)' : 'Section 43B(h)'} add-back`, 'calculateMsme43Bh()', '')}
        `, `${msmeDeductionRef()} covers sums payable to micro/small enterprises beyond the MSMED Act Section 15 timeline; medium enterprises are not covered. Written agreement cannot exceed 45 days; without agreement the default is 15 days. Enter actual payment date to test delay after year end.`)}
        ${card(`3. Loss carry-forward register (${lossRef()} reference)`, `
          <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">${field('Loss type', 'wb_loss_type', 'text', 'Business loss', 'maxlength="70"')}${field('Origin tax year', 'wb_loss_year', 'text', typeof getActiveFY === 'function' ? getActiveFY() : '2026-27')}${field('Unabsorbed loss available (₹)', 'wb_loss_amount')}${field('Set-off proposed this year (₹)', 'wb_loss_setoff')}${field('Matching eligible income (₹; optional / req. for speculative or 35AD)', 'wb_loss_eligible_income')}</div>
          <div style="display:flex;gap:14px;flex-wrap:wrap;margin:6px 0"><label><input id="wb_loss_verified" type="checkbox"> Loss eligibility verified</label><label><input id="wb_loss_timely" type="checkbox"> Origin ITR filed within due date (u/s 139(1))</label></div>
          ${btn('Add loss carry-forward record', 'addLossCarryForward()', '')}
          <div class="tablewrap" style="margin-top:8px"><table><thead><tr><th>Loss type</th><th>Year</th><th>Available</th><th>Set-off proposed</th><th>Status</th><th></th></tr></thead><tbody>${lossRows.map((x, i) => `<tr><td>${esc0(x.type)}</td><td>${esc0(x.year)}</td><td class="num">${money0(x.amount)}</td><td class="num">${money0(x.setoff)}</td><td>${x.verified && x.returnFiledOnTime ? 'Verified' : 'Unverified'}</td><td><button class="btn danger sm" onclick="withButtonLoading(this, () => deleteLossCarryForward(${i}))">Delete</button></td></tr>`).join('') || '<tr><td colspan="6" class="empty">No loss carry-forward records.</td></tr>'}</tbody></table></div>
        `, 'Verify the permitted carry-forward period, return-filing conditions, source of loss and set-off restrictions for the relevant tax year. Unverified schedules are never assumed eligible.')}
      </div>
      ${card('4. Business taxable income, surcharge, advance tax & interest', `
        <div class="grid stats">
          <div class="stat-card-3d"><div class="stat-label">Book net profit</div><div class="stat-val">${money0(bookProfit)}</div></div>
          <div class="stat-card-3d"><div class="stat-label">Book depreciation add-back</div><div class="stat-val">${money0(bookDep)}</div></div>
          <div class="stat-card-3d"><div class="stat-label">Tax depreciation (blocks)</div><div class="stat-val">${money0(window.workbenchServerSummary.taxDepreciationTotal)}</div></div>
          <div class="stat-card-3d"><div class="stat-label">${esc0(msmeDeductionRef())} add-back</div><div class="stat-val">${money0(window.workbenchServerSummary.msmeAddbackTotal)}</div></div>
        </div>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:8px">
          <div class="field"><label>Taxpayer type</label><select id="wb_it_entity" onchange="updateWbTaxEntity()"><option value="individual" ${c.profile.entity==='individual'?'selected':''}>Resident individual (new regime)</option><option value="nonresident" ${c.profile.entity==='nonresident'?'selected':''}>Non-resident individual (new regime)</option><option value="huf" ${c.profile.entity==='huf'?'selected':''}>HUF (new regime)</option><option value="manual" ${c.profile.entity==='manual'?'selected':''}>Company / Firm / Other (manual rate)</option></select></div>
          <div class="field"><label>Personal regime</label><select id="wb_it_personal_regime"><option value="new" ${(c.profile.personalTaxRegime||'new')==='new'?'selected':''}>New regime</option><option value="old" ${c.profile.personalTaxRegime==='old'?'selected':''}>Old regime</option></select></div>
          ${field('Taxpayer age (years)','wb_it_personal_age','number',c.profile.personalAge??0,'min="0" max="125" step="1"')}
          <div class="field"><label>Advance-tax schedule</label><select id="wb_it_advance_scheme"><option value="regular" ${(c.profile.advanceTaxScheme||'regular')==='regular'?'selected':''}>Regular: 15%, 45%, 75%, 100%</option><option value="44AD" ${c.profile.advanceTaxScheme==='44AD'?'selected':''}>Eligible 44AD: 100% by 15 March</option><option value="44ADA" ${c.profile.advanceTaxScheme==='44ADA'?'selected':''}>Eligible 44ADA: 100% by 15 March</option></select></div>
          ${field('Tax rate for manual entity (%)','wb_it_rate','number',(c.profile.manualRate !== undefined && c.profile.manualRate !== null && c.profile.manualRate !== '') ? c.profile.manualRate : ((db.settings?.incomeTaxRate !== undefined && db.settings?.incomeTaxRate !== null && db.settings?.incomeTaxRate !== '') ? db.settings.incomeTaxRate : ''),'step="0.01" min="0" max="100" placeholder="Enter % (0 if exempt)"')}${field('Manual surcharge rate (%)','wb_it_surcharge','number',c.profile.manualSurchargeRate ?? '','step="0.01" min="0" max="100"')}
          ${field('Other tax add-backs (₹)','wb_it_addbacks','number',c.profile.addbacks||0)}${field('Tax deductions (₹)','wb_it_deductions','number',c.profile.deductions||0)}
          ${field('Non-business income (₹)','wb_it_non_biz_income','number',c.profile.nonBusinessIncome??'','placeholder="Leave blank if unset"')}${field('B/F business loss set-off (₹)','wb_it_loss_biz','number',c.profile.businessLossSetoff??'','placeholder="Blank uses verified schedule"')}${field('Speculative loss set-off (₹)','wb_it_loss_spec','number',c.profile.speculativeLossSetoff??'','placeholder="Blank uses verified schedule"')}${field('Speculative profit (₹)','wb_it_spec_profit','number',c.profile.speculativeProfit??'','placeholder="Leave blank if unset"')}${field('35AD loss set-off (₹)','wb_it_loss_35ad','number',c.profile.specifiedBusinessLossSetoff??'','placeholder="Blank uses verified schedule"')}${field('35AD profit (₹)','wb_it_35ad_profit','number',c.profile.specifiedBusinessProfit??'','placeholder="Leave blank if unset"')}${field('Unabsorbed dep. set-off (₹)','wb_it_loss_unabs','number',c.profile.unabsorbedDepreciationSetoff??'','placeholder="Blank uses verified schedule"')}${field('TDS/TCS credit (₹)','wb_it_tds','number',c.profile.tdsCredit||0)}
          ${field('MSME already in manual add-backs (₹)','wb_it_msme_overlap','number',c.profile.msmeIncludedInAddbacks||0)}${field('MSME late interest in manual add-backs (₹)','wb_it_msme_int_manual','number',c.profile.msmeLateInterestIncludedInAddbacks||0)}${field('MSME late interest in itemized MSME (₹)','wb_it_msme_int_itemized','number',c.profile.msmeLateInterestIncludedInItemized||0)}
          ${field('Special-rate income (₹)','wb_it_special_income','number',c.profile.specialRateIncome||0)}${field('Special-rate tax (₹)','wb_it_special_tax','number',c.profile.specialRateTax||0)}
          <div class="field"><label>Special-rate category</label><select id="wb_it_special_cat">${(currentTaxYearIsNewAct(fyStart())?[['','None / Not applicable'],['196','Sec 196 (STCG equity)'],['197','Sec 197 (LTCG other)'],['198','Sec 198 (LTCG equity)'],['dividend','Dividend'],['ordinary_surcharge','Other special rate']]:[['','None / Not applicable'],['111a','Sec 111A (STCG equity)'],['112','Sec 112 (LTCG other)'],['112a','Sec 112A (LTCG equity)'],['dividend','Dividend'],['ordinary_surcharge','Other special rate']]).map(([v,l])=>`<option value="${v}" ${(c.profile.specialRateCategory||'')===v?'selected':''}>${l}</option>`).join('')}</select></div>
          ${field('Assessment / computation date','wb_it_assess_date','date',c.profile.assessmentDate||`${getFyDates().endYear}-09-30`)}
        </div>
        <label style="display:flex;align-items:center;gap:8px;margin:8px 0"><input id="wb_it_apply_dashboard" type="checkbox" ${c.profile.useAdvancedForDashboard ? 'checked' : ''}> Use this advanced computation in Dashboard / P&amp;L tax totals</label>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">${btn('Calculate taxable income & tax', 'calculateAdvancedIncomeTax()')}${btn('Add advance-tax payment', 'addAdvanceTaxPayment()', '')}${btn('Export tax computation CSV', 'exportAdvancedIncomeTaxCsv()', '')}</div>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:8px;margin-top:10px">
          ${field('Cumulative advance tax by 15 June (₹)', 'wb_adv_june', 'number', window.workbenchAdvanceTaxTotals.june)}${field('Cumulative advance tax by 15 September (₹)', 'wb_adv_sep', 'number', window.workbenchAdvanceTaxTotals.september)}${field('Cumulative advance tax by 15 December (₹)', 'wb_adv_dec', 'number', window.workbenchAdvanceTaxTotals.december)}${field('Cumulative advance tax by 15 March (₹)', 'wb_adv_mar', 'number', window.workbenchAdvanceTaxTotals.march)}
        </div>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:8px;margin-top:8px"><div class="field"><label>Verified 234C relief: June shortfall tax (₹)</label><input id="wb_234c_june" type="number" min="0" step="any" value="0"></div><div class="field"><label>Verified 234C relief: September (₹)</label><input id="wb_234c_september" type="number" min="0" step="any" value="0"></div><div class="field"><label>Verified 234C relief: December (₹)</label><input id="wb_234c_december" type="number" min="0" step="any" value="0"></div><div class="field"><label>Verified 234C relief: March (₹)</label><input id="wb_234c_march" type="number" min="0" step="any" value="0"></div></div>
        <div class="muted">Regular: cumulative 15%, 45%, 75%, 100%. Eligible section 44AD / 44ADA: the schedule applies the 100% 15 March instalment and estimates 234C shortfall interest for that instalment. The optional 234C relief fields are user-entered tax amounts for qualifying late-arising income; enter only after confirming the statutory conditions and subsequent payment dates. Confirm scheme eligibility and tax estimate; this choice changes payment timing, not the taxable-income method. Depreciation reference: ${depreciationRef()}; loss carry-forward reference: ${lossRef()}.</div>
        <div id="wb_income_result" style="margin-top:12px"></div>
      `, `Taxable income is not assumed to equal book profit: book depreciation is added back, tax block depreciation is deducted, ${msmeDeductionRef()} adjustments, other additions, deductions and declared loss set-off are separately considered. Individual/HUF slab engine is only for TY 2026-27 new regime; for earlier/later years use accountant-verified manual rates.`)}
    `;
  }

  function registerTab() {
    const c = WB();
    const totals = window.workbenchServerSummary.complianceTotals || {};
    const grouped = [
      ['RCM payable', Number(totals.rcm || 0)], ['RCM potential ITC', Number(totals.rcmItc || 0)], ['GST Cess', Number(totals.cess || 0)], ['Rule 37 ITC reversal', Number(totals.itc37 || 0)], ['Rule 42 ITC reversal', Number(totals.itc42 || 0)], ['Rule 43 ITC reversal', Number(totals.itc43 || 0)], ['Historical combined Rule 42/43 reversal', Number(totals.itc4243Combined || 0)], ['Section 16(4) ineligible ITC', Number(totals.sec164 || 0)], ['GST late fee', Number(totals.gstLate || 0)], ['GST Section 50 interest', Number(totals.gstInterest || 0)], ['TDS Section 201(1A) interest', Number(totals.tdsInterest || 0)], ['TDS late statement fee', Number(totals.tdsLate || 0)], [`${msmeDeductionRef()} MSME add-back`, Number(totals.msme || 0)], ['Income tax 234B/234C interest', Number(totals.it234bc || 0)]
    ];
    return `${card('Compliance totals', `<div class="grid stats">${grouped.map(([k, v]) => `<div class="stat-card-3d"><div class="stat-label">${esc0(k)}</div><div class="stat-val">${money0(v)}</div></div>`).join('')}</div>`)}
      ${card('Working-paper entry register', `<div style="display:flex;gap:8px;flex-wrap:wrap">${btn('Export all entries CSV', 'exportComplianceEntries()', '')}${btn('Clear compliance entries', 'clearComplianceEntries()', 'danger')}</div><div class="tablewrap" style="max-height:450px;overflow:auto;margin-top:10px"><table><thead><tr><th>Date</th><th>Type</th><th>Reference / Notes</th><th class="num">Amount</th></tr></thead><tbody>${taxTableRows()}</tbody></table></div>`)}
      ${card('Act / section change tracker', `<table><thead><tr><th>Transaction date</th><th>Applicable income-tax law</th><th>Salary TDS</th><th>Other TDS</th><th>Late statement fee</th><th>Advance tax interest</th></tr></thead><tbody><tr><td>Up to 31-03-2026</td><td>Income-tax Act, 1961</td><td>192</td><td>194C / 194J / 194H / 194I</td><td>234E</td><td>234B / 234C</td></tr><tr><td>From 01-04-2026</td><td>Income-tax Act, 2025</td><td>392</td><td>393 tables</td><td>427</td><td>424 / 425</td></tr></tbody></table>`, 'TDS obligations are determined by the earlier of credit or payment. Do not quote the repealed section numbers for post-01-04-2026 transactions.')}`;
  }


  window.importGstr2bCsv = function () {
    const file = document.getElementById('wb_2b_file')?.files?.[0];
    if (!file) return msg('Choose GSTR-2B CSV file first.', true);
    if (file.size > 10 * 1024 * 1024) return msg('GSTR-2B CSV must be 10 MB or smaller.', true);
    const reader = new FileReader();
    reader.onload = async () => {
      try {
        const response = await databaseRequest('calculate_tax_workbench', activeFY, { calculation: { operation: 'import_gstr2b', csv: String(reader.result || '') } });
        if (response.settings) db.settings = response.settings;
        window.renderBillCraftTaxWorkbench('gst');
        msg(`GSTR-2B imported by PHP: ${response.result.count} reconciliation rows.`);
      } catch (error) { msg(error.message || 'Unable to process the CSV in PHP.', true); }
    };
    reader.onerror = () => msg('Could not read the selected CSV file.', true);
    reader.readAsText(file);
  }; window.exportGstr2bReport = function () { const rows = WB().gstr2bMatches || []; if (!rows.length) return msg('Import GSTR-2B first.', true); const head = ['Status', 'Supplier GSTIN', 'Supplier', 'Invoice', 'Books taxable', '2B taxable', 'Books tax', '2B tax', 'Tax variance']; const lines = [head, ...rows.map(x => [x.status, x.gstin, x.supplier, x.invoice, x.booksTaxable, x.twoBTaxable, x.booksTax, x.twoBTax, x.taxVariance])]; downloadBlob('\uFEFF' + lines.map(r => r.map(v => '"' + String(v ?? '').replace(/"/g, '""') + '"').join(',')).join('\r\n'), `GSTR2B_Reconciliation_${d0()}.csv`, 'text/csv;charset=utf-8;'); };

  function rule37Table(result) {
    const rows = result.rows || [];
    return `<p class="muted">As of ${esc0(result.asOf)} · ${n(result.count)} bills to review${result.count > rows.length ? ' · first 100 shown' : ''}</p>
      <div class="tablewrap"><table><thead><tr><th>Invoice</th><th>Supplier</th><th>Days</th><th>Unpaid in purchase record</th><th>ITC to review</th></tr></thead>
      <tbody>${rows.map(row => `<tr><td>${esc0(row.billNo)}</td><td>${esc0(row.supplier)}
        ${row.hasUnallocatedPayments ? '<div class="muted">Supplier repayment needs invoice allocation</div>' : ''}</td>
        <td>${n(row.days)}</td><td class="num">${money0(row.unpaid)}</td><td class="num">${money0(row.reversal)}</td></tr>`).join('')
      || '<tr><td colspan="5">No bills matched the purchase payment check.</td></tr>'}</tbody></table></div>`;
  }
  window.updateWbTdsSubtypes = function () { const type = document.getElementById('wb_tds_type')?.value, sel = document.getElementById('wb_tds_sub'); if (!sel) return; let opts = type === '194C' ? [['individual', 'Individual / HUF'], ['other', 'Other deductee']] : type === '194J' ? [['professional', 'Professional fees (10%)'], ['technical', 'Technical services (2%)']] : type === '194I' ? [['building', 'Specified payer — land / building / furniture (10%)'], ['machinery', 'Specified payer — plant / machinery (2%)'], ['otherpayer', 'Other payer — rent 2% (new Act only)']] : [['standard', 'Standard rate (2%)']]; sel.innerHTML = opts.map(([v, l]) => `<option value="${v}">${l}</option>`).join(''); };


  async function backendTaxCalculation(operation, values) {
    try {
      const response = await databaseRequest('calculate_tax_workbench', activeFY, { calculation: { operation, ...values } });
      if (response.settings) db.settings = response.settings;
      return response.result;
    } catch (error) { msg(error.message || 'PHP tax calculation failed.', true); return null; }
  }
  async function updateWorkbench(operation, values = {}) { try { const response = await databaseRequest('calculate_tax_workbench', activeFY, { calculation: { operation, ...values } }); if (response.settings) db.settings = response.settings; return response; } catch (error) { msg(error.message || 'Tax workbench update failed.', true); return null; } }
  window.saveWbCompositionFlag = async function () { const response = await updateWorkbench('composition_flag', { active: !!document.getElementById('wb_composition_active')?.checked }); if (response) window.renderBillCraftTaxWorkbench('gst'); };
  window.saveWbRcm = async function () { const response = await updateWorkbench('rcm', { taxable: document.getElementById('wb_rcm_value')?.value, rate: document.getElementById('wb_rcm_rate')?.value, cessRate: document.getElementById('wb_rcm_cess')?.value, date: document.getElementById('wb_rcm_date')?.value || d0(), ref: document.getElementById('wb_rcm_ref')?.value || '', interState: document.getElementById('wb_rcm_tax_type')?.value === 'inter', itcEligible: !!document.getElementById('wb_rcm_itc_eligible')?.checked }); if (!response) return; window.renderBillCraftTaxWorkbench('gst'); msg(`RCM GST ${money0(response.result.gst)}${response.result.cess ? ' + cess ' + money0(response.result.cess) : ''} saved by PHP.`); };
  window.saveWbSupply = async function () { const response = await updateWorkbench('supply', { type: document.getElementById('wb_supply_type')?.value || 'domestic', taxable: document.getElementById('wb_supply_value')?.value, rate: document.getElementById('wb_supply_rate')?.value, cessRate: document.getElementById('wb_supply_cess')?.value, compositionRate: document.getElementById('wb_comp_rate')?.value, compositionActive: !!document.getElementById('wb_composition_active')?.checked, date: d0() }); if (!response) return; window.renderBillCraftTaxWorkbench('gst'); msg(`${response.result.label}: tax ${money0(response.result.gst)}${response.result.cess ? ' · cess ' + money0(response.result.cess) : ''} saved by PHP.`); };
  window.addDepreciationBlock = async function () { const response = await updateWorkbench('add_depreciation', { name: document.getElementById('wb_dep_name')?.value.trim() || '', opening: document.getElementById('wb_dep_open')?.value, additions: document.getElementById('wb_dep_add')?.value, sale: document.getElementById('wb_dep_sale')?.value, rate: document.getElementById('wb_dep_rate')?.value, putDate: document.getElementById('wb_dep_date')?.value || fyStart() }); if (!response) return; window.renderBillCraftTaxWorkbench('income'); msg('Tax depreciation block saved by PHP.'); };
  window.deleteDepreciationBlock = async function (index) { const response = await updateWorkbench('delete_depreciation', { index }); if (response) window.renderBillCraftTaxWorkbench('income'); };
  window.addLossCarryForward = async function () { const eligInc = document.getElementById('wb_loss_eligible_income')?.value; const isVerified = !!document.getElementById('wb_loss_verified')?.checked; const hasMatching = eligInc !== undefined && eligInc !== '' && Number(eligInc) >= 0; const response = await updateWorkbench('add_loss', { type: document.getElementById('wb_loss_type')?.value.trim() || 'Business loss', year: document.getElementById('wb_loss_year')?.value.trim() || '', amount: document.getElementById('wb_loss_amount')?.value, setoff: document.getElementById('wb_loss_setoff')?.value, eligibleIncome: hasMatching ? eligInc : null, eligibleIncomeVerified: hasMatching && isVerified, verified: isVerified, returnFiledOnTime: !!document.getElementById('wb_loss_timely')?.checked }); if (!response) return; window.renderBillCraftTaxWorkbench('income'); msg('Loss carry-forward record saved by PHP.'); };
  window.deleteLossCarryForward = async function (index) { const response = await updateWorkbench('delete_loss', { index }); if (response) window.renderBillCraftTaxWorkbench('income'); };
  window.addAdvanceTaxPayment = async function () { const date = prompt('Advance-tax payment date (YYYY-MM-DD):', d0()); if (!date) return; const amount = prompt('Advance-tax payment amount (₹):', '0'); if (amount === null) return; const response = await updateWorkbench('add_advance_tax', { date, amount }); if (!response) return; window.renderBillCraftTaxWorkbench('income'); msg('Advance-tax payment added by PHP.'); };
  window.calculateMsme43Bh = async function () { const response = await updateWorkbench('msme_43bh', { ref: document.getElementById('wb_msme_ref')?.value.trim() || '', amount: document.getElementById('wb_msme_amount')?.value, invoiceDate: document.getElementById('wb_msme_invoice')?.value || '', acceptanceDate: document.getElementById('wb_msme_accept')?.value || '', paymentDate: document.getElementById('wb_msme_paid')?.value || '', classification: document.getElementById('wb_msme_class')?.value || 'micro', writtenAgreement: !!document.getElementById('wb_msme_term')?.value, term: document.getElementById('wb_msme_term')?.value }); if (!response) return; const result = response.result; if (!result.added) return msg(result.message || `MSME due date: ${result.dueDate}.`); window.renderBillCraftTaxWorkbench('income'); msg(`${result.message} Due date: ${result.dueDate}.`); };
  window.updateWbTaxEntity = async function () { const response = await updateWorkbench('save_profile', { profile: { entity: document.getElementById('wb_it_entity')?.value || 'individual' } }); if (response) window.renderBillCraftTaxWorkbench('income'); };
  window.clearComplianceEntries = async function () { if (!confirm('Delete all advanced compliance working-paper entries? This does not delete invoices, purchases, or ledgers.')) return; const response = await updateWorkbench('clear_entries'); if (response) { window.renderBillCraftTaxWorkbench('register'); msg('Compliance register cleared by PHP.'); } };
  window.scanRule37 = async function () {
    const target = document.getElementById('wb_rule37_results');
    if (!target) return;
    const fy = getActiveFY();
    target.textContent = 'Checking purchase payments…';
    try {
      const response = await databaseRequest('calculate_tax_workbench', fy, { calculation: { operation: 'rule37_scan' } });
      if (target.isConnected && fy === getActiveFY()) target.innerHTML = rule37Table(response.result);
    } catch (error) {
      if (target.isConnected) target.textContent = error.message || 'Purchase payment review could not load.';
    }
  };
  window.createRule37Entries = async function () {try {const response=await databaseRequest('calculate_tax_workbench',activeFY,{calculation:{operation:'rule37_create'}});if(response.settings)db.settings=response.settings;window.renderBillCraftTaxWorkbench('gst');msg(`${response.result.count||0} Rule 37 candidate reversal entries saved by PHP.`);}catch(error){msg(error.message||'Rule 37 entries could not be saved.',true);}};
  window.calculateBuiltinTds = async function () {try {const response=await databaseRequest('calculate_tax_workbench',activeFY,{calculation:{operation:'builtin_tds',type:document.getElementById('wb_tds_type')?.value,subtype:document.getElementById('wb_tds_sub')?.value,payerEligible:!!document.getElementById('wb_tds_payer_eligible')?.checked,payeeResident:!!document.getElementById('wb_tds_payee_resident')?.checked,date:document.getElementById('wb_tds_date')?.value||d0(),party:document.getElementById('wb_tds_party')?.value.trim()||'',pan:document.getElementById('wb_tds_pan')?.value.trim().toUpperCase()||'',base:document.getElementById('wb_tds_base')?.value,monthlyRent:document.getElementById('wb_tds_monthly')?.value}});const r=response.result;db.tdsEntries=db.tdsEntries||[];db.tdsEntries.push(response.record);const out=document.getElementById('wb_tds_result');if(out)out.innerHTML=`<div class="info-callout"><b>Applicable rate:</b> ${r.rate}% ${r.panInvalid?'(PAN invalid/not provided · higher rate)':''}<br><b>TDS base:</b> ${money0(r.taxableBase)} · <b>TDS:</b> ${money0(r.amount)}<br><b>Applicable reference:</b> Income-tax Act, ${r.newAct?'2025':'1961'} · ${esc0(r.statutorySection)}<br><small>Threshold total before this payment: ${money0(r.priorBase)}. Confirm payer eligibility and threshold aggregation.</small></div>`;msg(response.message||'TDS entry saved by PHP.');}catch(error){msg(error.message||'TDS calculation failed.',true);}};
  window.calculateRule42 = async function () {const r=await backendTaxCalculation('rule42',{common:document.getElementById('wb_r42_common')?.value,exempt:document.getElementById('wb_r42_exempt')?.value,total:document.getElementById('wb_r42_total')?.value,nonBusiness:document.getElementById('wb_r42_nonbusiness')?.value,cgst:document.getElementById('wb_r42_cgst')?.value,sgst:document.getElementById('wb_r42_sgst')?.value,igst:document.getElementById('wb_r42_igst')?.value});if(!r)return;window.renderBillCraftTaxWorkbench('gst');msg(`Indicative Rule 42 reversal ${money0(r.amount)} saved by PHP.`);};
  window.calculateRule43 = async function () {const r=await backendTaxCalculation('rule43',{common:document.getElementById('wb_r43_common')?.value,exempt:document.getElementById('wb_r43_exempt')?.value,total:document.getElementById('wb_r43_total')?.value,cgst:document.getElementById('wb_r43_cgst')?.value,sgst:document.getElementById('wb_r43_sgst')?.value,igst:document.getElementById('wb_r43_igst')?.value});if(!r)return;window.renderBillCraftTaxWorkbench('gst');msg(`Indicative Rule 43 reversal ${money0(r.amount)} saved by PHP.`);};
  window.checkSection164 = async function () {const invoiceDate=document.getElementById('wb_164_invoice')?.value||'',annualReturnDate=document.getElementById('wb_164_annual')?.value||'';const r=await backendTaxCalculation('section164',{invoiceDate,annualReturnDate});if(!r)return;const div=document.getElementById('wb_164_result');if(div)div.innerHTML=`<b>${r.eligible?'Potentially within time':'Potentially time-barred'}</b><br>${esc0(r.message)}`;};
  window.calculateGstDelayCharges = async function () {const r=await backendTaxCalculation('gst_charges',{unpaid:document.getElementById('wb_gst_unpaid')?.value,interestRate:document.getElementById('wb_gst_int_rate')?.value,dueDate:document.getElementById('wb_gst_due')?.value,paidDate:document.getElementById('wb_gst_paid')?.value,filedDate:document.getElementById('wb_gst_filed')?.value,feePerDay:document.getElementById('wb_gst_fee_day')?.value,feeCap:document.getElementById('wb_gst_fee_cap')?.value});if(!r)return;window.renderBillCraftTaxWorkbench('gst');msg(`GST interest ${money0(r.interest)} and late fee ${money0(r.lateFee)} saved by PHP.`);};
  window.calculateTdsInterest = async function () {const r=await backendTaxCalculation('tds_interest',{amount:document.getElementById('wb_201_amt')?.value,dueDate:document.getElementById('wb_201_due')?.value,deductionDate:document.getElementById('wb_201_deduct')?.value,depositDueDate:document.getElementById('wb_201_deposit_due')?.value,depositDate:document.getElementById('wb_201_deposit')?.value});if(!r)return;const out=document.getElementById('wb_201_result');if(out)out.innerHTML=`<div class="info-callout">Late deduction: ${r.monthsBeforeDeduction} × 1% = ${money0(r.deductionInterest)}<br>Late deposit: ${r.monthsAfterDeduction} × 1.5% = ${money0(r.depositInterest)}<br><b>Total interest: ${money0(r.total)}</b><br>${esc0(r.legalReference)}</div>`;};
  window.calculateTdsLateFee = async function () {const r=await backendTaxCalculation('tds_late_fee',{taxAmount:document.getElementById('wb_234e_tax')?.value,eventDate:document.getElementById('wb_234e_event')?.value||'',dueDate:document.getElementById('wb_234e_due')?.value,filedDate:document.getElementById('wb_234e_filed')?.value});if(!r)return;const out=document.getElementById('wb_234e_result');if(out)out.innerHTML=`<div class="info-callout">Delay: ${r.days} days · Fee: ${money0(r.fee)}<br>Applicable provision: ${esc0(r.legalReference)}</div>`;};
  window.calculateSalaryTds = async function () {const r=await backendTaxCalculation('salary_tds',{gross:document.getElementById('wb_salary_gross')?.value,standardDeduction:document.getElementById('wb_salary_std')?.value,otherIncome:document.getElementById('wb_salary_other')?.value,deductions:document.getElementById('wb_salary_ded')?.value,tdsPaid:document.getElementById('wb_salary_paid')?.value,months:document.getElementById('wb_salary_months')?.value});if(!r)return;const out=document.getElementById('wb_salary_result');if(out)out.innerHTML=`<div class="grid stats"><div class="stat-card-3d"><div class="stat-label">Estimated taxable income</div><div class="stat-val">${money0(r.taxableIncome)}</div></div><div class="stat-card-3d"><div class="stat-label">Annual tax incl. cess</div><div class="stat-val">${money0(r.annualTax)}</div></div><div class="stat-card-3d"><div class="stat-label">Balance TDS</div><div class="stat-val">${money0(r.balanceTds)}</div></div><div class="stat-card-3d"><div class="stat-label">Monthly TDS estimate</div><div class="stat-val green">${money0(r.monthlyTds)}</div></div></div><small class="muted">Slab tax: ${money0(r.slabTax)}; rebate: ${money0(r.slabTax-r.taxAfterRebate)}; surcharge: ${money0(r.surcharge)}; 4% cess included.</small>`;};
  window.calculateAdvancedIncomeTax = async function () {const optVal=id=>{const raw=String(document.getElementById(id)?.value??'').trim();return raw!==''?raw:null;};const nonBusinessIncome=optVal('wb_it_non_biz_income');const lossMap={businessLossSetoff:'wb_it_loss_biz',speculativeLossSetoff:'wb_it_loss_spec',specifiedBusinessLossSetoff:'wb_it_loss_35ad',unabsorbedDepreciationSetoff:'wb_it_loss_unabs'};const manualLossOverrides={};const lossVals={};for(const [k,id] of Object.entries(lossMap)){const v=optVal(id);lossVals[k]=v;if(v!==null)manualLossOverrides[k]=true;}const profile={entity:document.getElementById('wb_it_entity')?.value||'',personalTaxRegime:document.getElementById('wb_it_personal_regime')?.value||'new',personalAge:document.getElementById('wb_it_personal_age')?.value||0,advanceTaxScheme:document.getElementById('wb_it_advance_scheme')?.value||'regular',manualRate:optVal('wb_it_rate'),manualSurchargeRate:document.getElementById('wb_it_surcharge')?.value??'',addbacks:document.getElementById('wb_it_addbacks')?.value,deductions:document.getElementById('wb_it_deductions')?.value,lossSetoff:'',nonBusinessIncome,businessLossSetoff:lossVals.businessLossSetoff,speculativeLossSetoff:lossVals.speculativeLossSetoff,speculativeProfit:optVal('wb_it_spec_profit'),specifiedBusinessLossSetoff:lossVals.specifiedBusinessLossSetoff,specifiedBusinessProfit:optVal('wb_it_35ad_profit'),unabsorbedDepreciationSetoff:lossVals.unabsorbedDepreciationSetoff,manualLossOverrides,tdsCredit:document.getElementById('wb_it_tds')?.value,msmeIncludedInAddbacks:document.getElementById('wb_it_msme_overlap')?.value||0,msmeLateInterestIncludedInAddbacks:document.getElementById('wb_it_msme_int_manual')?.value||0,msmeLateInterestIncludedInItemized:document.getElementById('wb_it_msme_int_itemized')?.value||0,specialRateIncome:document.getElementById('wb_it_special_income')?.value||0,specialRateTax:document.getElementById('wb_it_special_tax')?.value||0,specialRateCategory:document.getElementById('wb_it_special_cat')?.value||'',assessmentDate:document.getElementById('wb_it_assess_date')?.value||`${getFyDates().endYear}-09-30`,useAdvancedForDashboard:!!document.getElementById('wb_it_apply_dashboard')?.checked};const quarterPayments={june:document.getElementById('wb_adv_june')?.value||0,september:document.getElementById('wb_adv_sep')?.value||0,december:document.getElementById('wb_adv_dec')?.value||0,march:document.getElementById('wb_adv_mar')?.value||'',reliefJune:document.getElementById('wb_234c_june')?.value||0,reliefSeptember:document.getElementById('wb_234c_september')?.value||0,reliefDecember:document.getElementById('wb_234c_december')?.value||0,reliefMarch:document.getElementById('wb_234c_march')?.value||0};const r=await backendTaxCalculation('advanced_income_tax',{profile,quarterPayments});if(!r)return;const isUnavailable=r.rateConfigured===false||r.taxUnavailable===true;const taxVal=v=>(isUnavailable||n(v)===null)?null:n(v);const lessMoney=v=>{const num=n(v);return num===null?'N/A':'-'+money0(num);};const cessVal=(!isUnavailable&&n(r.cess)!==null)?n(r.cess):((!isUnavailable&&n(r.grossTax)!==null&&n(r.baseTax)!==null&&n(r.surcharge)!==null)?r2(n(r.grossTax)-n(r.baseTax)-n(r.surcharge)):null);const out=document.getElementById('wb_income_result');if(out)out.innerHTML=`${(isUnavailable||r.unavailableReason)?`<div class="info-callout" style="margin-bottom:10px"><b>Tax calculation unavailable:</b> ${esc0(r.unavailableReason||'Income tax calculation is unavailable for the selected year or classification.')}</div>`:''}<div class="grid stats"><div class="stat-card-3d"><div class="stat-label">Taxable income (adjusted)</div><div class="stat-val">${money0(taxVal(r.taxableIncome))}</div></div><div class="stat-card-3d"><div class="stat-label">Income tax + surcharge + cess</div><div class="stat-val">${money0(taxVal(r.grossTax))}</div></div><div class="stat-card-3d"><div class="stat-label">Advance tax paid</div><div class="stat-val">${money0(r.advanceTaxPaid)}</div></div><div class="stat-card-3d"><div class="stat-label">Indicative balance</div><div class="stat-val red">${money0(taxVal(r.totalDue))}</div></div></div><table><tbody><tr><td>Book profit</td><td class="num">${money0(r.bookProfit)}</td></tr><tr><td>Add: book depreciation</td><td class="num">${money0(r.bookDepreciation)}</td></tr><tr><td>Add: MSME adjustment</td><td class="num">${money0(r.msmeAddback)}</td></tr><tr><td>Add: other tax adjustments</td><td class="num">${money0(r.otherAddbacks)}</td></tr><tr><td>Less: tax block depreciation</td><td class="num">${lessMoney(r.taxDepreciation)}</td></tr><tr><td>Less: deductions</td><td class="num">${lessMoney(r.deductions)}</td></tr><tr><td>Less: loss set-off</td><td class="num">${lessMoney(r.lossSetoff)}</td></tr><tr><td><b>Taxable income</b></td><td class="num"><b>${money0(taxVal(r.taxableIncome))}</b></td></tr><tr><td>Tax after rebate, before surcharge/cess</td><td class="num">${money0(taxVal(r.baseTax))}</td></tr><tr><td>Marginal surcharge relief</td><td class="num">${money0(taxVal(r.surchargeRelief))}</td></tr><tr><td>Surcharge</td><td class="num">${money0(taxVal(r.surcharge))}</td></tr><tr><td>4% cess</td><td class="num">${money0(cessVal)}</td></tr><tr><td>Less: TDS/TCS credit</td><td class="num">${lessMoney(r.tdsCredit)}</td></tr><tr><td>Advance tax shortfall</td><td class="num">${money0(taxVal(r.balance))}</td></tr><tr><td>Section 234B / 424 interest</td><td class="num">${money0(taxVal(r.interest234B))}</td></tr><tr><td>Section 234C / 425 interest</td><td class="num">${money0(taxVal(r.interest234C))}</td></tr><tr><td><b>Estimated balance incl. interest</b></td><td class="num"><b>${money0(taxVal(r.totalDue))}</b></td></tr></tbody></table><div class="info-callout">${r.legalReference?esc0(r.legalReference)+'. ':''}Simplified working estimate; verify special-rate income, MAT/AMT, entity-specific rates and statutory eligibility.</div>`;};

  window.exportAdvancedIncomeTaxCsv = async function () { const response = await updateWorkbench('export_income_csv'); if (!response) return; const rows = response.result.rows || []; downloadBlob('\uFEFF' + rows.map(row => row.map(value => '"' + String(value ?? '').replace(/"/g, '""') + '"').join(',')).join('\r\n'), `IncomeTax_Working_${d0()}.csv`, 'text/csv;charset=utf-8;'); };
  window.exportComplianceEntries = function () { const rows = WB().entries || []; const data = [['Date', 'Type', 'Amount', 'Reference', 'Notes'], ...rows.map(x => [x.date, x.type, x.amount, x.ref, x.note])]; downloadBlob('\uFEFF' + data.map(r => r.map(v => '"' + String(v ?? '').replace(/"/g, '""') + '"').join(',')).join('\r\n'), `BillCraft_Compliance_Register_${d0()}.csv`, 'text/csv;charset=utf-8;'); };
  window.addAdvanceTaxPayment = window.addAdvanceTaxPayment || function () { };

  // TDS withholding and statutory thresholds are calculated by PHP API commands.
  window.tdsRuleOptionsHtml = function (category, selected = '') {
    const fy = cleanFyString(getActiveFY()), payerTurnover = Number(db.settings?.tdsPayerTurnover);
    const rules = (db.settings?.tdsRules || []).filter(rule => String(rule.fy || rule.financialYear || '').replace(/^FY\s*/i, '') === fy && (category === 'any' || rule.category === category));
    const noneLabel = category === 'goods'
      ? payerTurnover > 100000000 ? 'Not applicable / below supplier threshold' : 'Not applicable (payer turnover must exceed ₹10 crore for 194Q)'
      : 'Not applicable';
    const noneOption = category === 'salary'
      ? `<option value="" ${!selected ? 'selected' : ''}>Select section</option>`
      : `<option value="NONE" ${!selected || selected === 'NONE' ? 'selected' : ''}>${noneLabel}</option>`;
    return `${noneOption}${rules.map(rule => {
      const section = String(rule.section || '');
      const product194QIneligible = category === 'goods' && section.toUpperCase() === '194Q' && (!Number.isFinite(payerTurnover) || payerTurnover <= 100000000);
      const disabled = rule.verified !== true || product194QIneligible;
      const status = rule.verified === true ? '' : ' · Unverified — verify in TDS Rules';
      const turnover = product194QIneligible ? ' · Disabled: payer turnover must exceed ₹10 crore' : '';
      return `<option value="${esc0(section)}" ${selected === section ? 'selected' : ''} ${disabled ? 'disabled' : ''}>${esc0(rule.displaySection || section)} · ${esc0(rule.label)} (${n(rule.rate)}%)${status}${turnover}</option>`;
    }).join('')}`;
  };
  // Income-tax dashboard values, including advanced mode, are returned by PHP get_pnl.
  // Preserve the existing GST page and expose a clear entry point to the advanced workbench.
  // Built-in rates and working papers are versioned by the active FY / date; no old records are rewritten.
})();

// =========================================================================
// ACCOUNTING SUITE (TALLY COMPATIBLE) + MCA AUDIT TRAIL + GOVT COMPLIANCE
// =========================================================================
(function () {
  window.accountingActiveTab = window.accountingActiveTab || window.tallyActiveTab || 'passbook';
  window.tallyActiveTab = window.accountingActiveTab;
  window.accountingDayBookPage = window.accountingDayBookPage || 1;
  window.accountingDayBookSize = window.accountingDayBookSize || 25;
  window.accountingAgingPage = window.accountingAgingPage || 1;
  window.accountingAgingSize = window.accountingAgingSize || 25;
  window.accountingAuditPage = window.accountingAuditPage || 1;
  window.accountingAuditSize = window.accountingAuditSize || 25;
  window.accountingDayBookStart = window.accountingDayBookStart || window.tallyDayBookStart || '';
  window.accountingDayBookEnd = window.accountingDayBookEnd || window.tallyDayBookEnd || '';
  window.accountingDayBookType = window.accountingDayBookType || window.tallyDayBookType || 'ALL';
  window.accountingAgingType = window.accountingAgingType || window.tallyAgingType || 'debtors';

  const accountingReports = {
    passbook: { key: 'serverPassbook', action: 'get_bank_passbook', params: () => {
      const state = recordListPagination.get('bank-passbook') || { page: 1, pageSize: TABLE_PAGE_SIZE_DEFAULT };
      return bankPassbookQueryParams(state.page, state.pageSize);
    } },
    daybook: { key: 'serverTallyDayBook', action: 'get_tally_day_book', params: () => ({
      startDate: window.accountingDayBookStart || null,
      endDate: window.accountingDayBookEnd || null,
      voucherType: window.accountingDayBookType !== 'ALL' ? window.accountingDayBookType : null,
      page: window.accountingDayBookPage || 1,
      limit: window.accountingDayBookSize || 25
    }) },
    trialbalance: { key: 'serverTallyTrialBalance', action: 'get_tally_trial_balance', params: () => ({
      asOfDate: window.accountingTbDate || null
    }) },
    balancesheet: { key: 'serverTallyBalanceSheet', action: 'get_tally_balance_sheet', params: () => ({
      asOfDate: window.accountingBsDate || null
    }) },
    ratios: { key: 'serverTallyRatios', action: 'get_tally_ratio_analysis', params: () => ({}) },
    aging: { key: 'serverTallyAging', action: 'get_tally_aging_analysis', params: () => ({
      page: window.accountingAgingPage || 1,
      limit: window.accountingAgingSize || 25
    }) },
    export_audit: { key: 'serverTallyAuditTrail', action: 'get_audit_trail', params: () => ({
      page: window.accountingAuditPage || 1,
      limit: window.accountingAuditSize || 25
    }) },
  };

  function requestReport(tab, target) {
    const { key, action, params } = accountingReports[tab];
    if (databaseAuthenticated && !window[key] && !window[key + 'Error']) {
      return fetchServerData(action, key, target, params(), !target);
    }
  }

  window.refreshAccountingReport = function () {
    const host = document.getElementById('accountingReport');
    if (!host || !['accounting', 'tally'].includes(page)) return false;
    const tab = window.accountingActiveTab;
    try {
      host.innerHTML = accountingReport(tab, getActiveFY()).replaceAll('₹', currencySymbol());
      decorateMetricCards(host);
      return true;
    } catch (error) {
      console.warn('Accounting panel refresh failed', error);
      return false;
    }
  };

  window.setAccountingTab = window.setTallyTab = function (tab) {
    if (!Object.hasOwn(accountingReports, tab)) return;
    window.accountingActiveTab = window.tallyActiveTab = tab;
    if (!window.refreshAccountingReport()) render();
  };

  window.retryAccountingReport = function (globalKey) {
    if (!['serverTallyTrialBalance', 'serverTallyBalanceSheet', 'serverTallyRatios'].includes(globalKey)) return;
    if (typeof serverDataGenerations !== 'undefined') {
      serverDataGenerations.set(globalKey, serverDataGeneration(globalKey) + 1);
    }
    delete window[globalKey];
    delete window[globalKey + 'Error'];
    delete window['_fetching_' + globalKey];
    if (!window.refreshAccountingReport()) render();
  };

  window.setAccountingAgingType = window.setTallyAgingType = function (type) {
    window.accountingAgingType = type;
    window.tallyAgingType = type;
    // The server returns both lists for the requested page.
    if (window.accountingAgingPage !== 1) {
      window.accountingAgingPage = 1;
      invalidateAccountingAging();
    }
    if (!window.refreshAccountingReport()) render();
  };

  window.setDayBookPage = function (page) {
    window.accountingDayBookPage = Math.max(1, parseInt(page, 10) || 1);
    invalidateAccountingDayBook();
    if (!window.refreshAccountingReport()) render();
  };

  window.setDayBookPageSize = function (size) {
    window.accountingDayBookSize = parseInt(size, 10) || 25;
    window.accountingDayBookPage = 1;
    invalidateAccountingDayBook();
    if (!window.refreshAccountingReport()) render();
  };

  function invalidateAccountingDayBook() {
    if (typeof serverDataGenerations !== 'undefined') serverDataGenerations.set('serverTallyDayBook', serverDataGeneration('serverTallyDayBook') + 1);
    delete window.serverTallyDayBook;
    delete window.serverTallyDayBookError;
    delete window._fetching_serverTallyDayBook;
  }

  function invalidateAccountingAging() {
    if (typeof serverDataGenerations !== 'undefined') serverDataGenerations.set('serverTallyAging', serverDataGeneration('serverTallyAging') + 1);
    delete window.serverTallyAging;
    delete window.serverTallyAgingError;
    delete window._fetching_serverTallyAging;
  }

  window.setAgingPage = function (page) {
    window.accountingAgingPage = Math.max(1, parseInt(page, 10) || 1);
    invalidateAccountingAging();
    if (!window.refreshAccountingReport()) render();
  };

  window.setAgingPageSize = function (size) {
    window.accountingAgingSize = parseInt(size, 10) || 25;
    window.accountingAgingPage = 1;
    invalidateAccountingAging();
    if (!window.refreshAccountingReport()) render();
  };

  function invalidateAccountingAudit() {
    if (typeof serverDataGenerations !== 'undefined') serverDataGenerations.set('serverTallyAuditTrail', serverDataGeneration('serverTallyAuditTrail') + 1);
    delete window.serverTallyAuditTrail;
    delete window.serverTallyAuditTrailError;
    delete window._fetching_serverTallyAuditTrail;
  }

  window.setAuditPage = function (page) {
    window.accountingAuditPage = Math.max(1, parseInt(page, 10) || 1);
    invalidateAccountingAudit();
    if (!window.refreshAccountingReport()) render();
  };

  window.setAuditPageSize = function (size) {
    window.accountingAuditSize = parseInt(size, 10) || 25;
    window.accountingAuditPage = 1;
    invalidateAccountingAudit();
    if (!window.refreshAccountingReport()) render();
  };

  window.refreshAccountingAudit = function () {
    invalidateAccountingAudit();
    if (!window.refreshAccountingReport()) render();
  };

  function renderAccountingPagination(totalCount, currentPage, pageSize, setPageFnName, setSizeFnName, serverTotalPages = null) {
    if (!totalCount || totalCount <= 0) return '';
    const calculatedPages = Math.max(1, Math.ceil(totalCount / pageSize));
    const totalPages = Number.isFinite(Number(serverTotalPages)) && Number(serverTotalPages) > 0
      ? Math.max(1, Math.floor(Number(serverTotalPages)))
      : calculatedPages;
    currentPage = Math.min(totalPages, Math.max(1, currentPage));
    const start = (currentPage - 1) * pageSize + 1;
    const end = Math.min(currentPage * pageSize, totalCount);

    const pagesToShow = [];
    if (totalPages <= 7) {
      for (let i = 1; i <= totalPages; i++) pagesToShow.push(i);
    } else {
      pagesToShow.push(1);
      if (currentPage > 3) pagesToShow.push('...');
      const s = Math.max(2, currentPage - 1);
      const e = Math.min(totalPages - 1, currentPage + 1);
      for (let i = s; i <= e; i++) pagesToShow.push(i);
      if (currentPage < totalPages - 2) pagesToShow.push('...');
      pagesToShow.push(totalPages);
    }

    return `
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-top:6px;padding:8px 12px;background:#fffaf1;border:1px solid #ede0cd;border-radius:6px;font-size:12px;">
        <div>
          Showing <b>${start}</b> to <b>${end}</b> of <b>${totalCount}</b> entries
        </div>
        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:4px;">
          <label style="margin-right:8px;font-size:12px;color:#614631;">Rows:
            <select onchange="${setSizeFnName}(this.value)" class="input sm" style="padding:2px 6px;min-width:65px;">
              <option value="10" ${pageSize == 10 ? 'selected' : ''}>10</option>
              <option value="25" ${pageSize == 25 ? 'selected' : ''}>25</option>
              <option value="50" ${pageSize == 50 ? 'selected' : ''}>50</option>
              <option value="100" ${pageSize == 100 ? 'selected' : ''}>100</option>
            </select>
          </label>
          <button class="btn sm" onclick="${setPageFnName}(${currentPage - 1})" ${currentPage <= 1 ? 'disabled' : ''}>◀ Prev</button>
          ${pagesToShow.map(p => {
      if (p === '...') return '<span style="padding:0 4px;color:#b99f85;">...</span>';
      return `<button class="btn sm ${p === currentPage ? 'primary' : ''}" style="min-width:28px;padding:2px 6px;" onclick="${setPageFnName}(${p})">${p}</button>`;
    }).join('')}
          <button class="btn sm" onclick="${setPageFnName}(${currentPage + 1})" ${currentPage >= totalPages ? 'disabled' : ''}>Next ▶</button>
        </div>
      </div>
    `;
  }

  window.fetchTallyDayBook = function () {
    const start = document.getElementById('tally_db_start')?.value || '';
    const end = document.getElementById('tally_db_end')?.value || '';
    const type = document.getElementById('tally_db_type')?.value || 'ALL';
    window.accountingDayBookStart = window.tallyDayBookStart = start;
    window.accountingDayBookEnd = window.tallyDayBookEnd = end;
    window.accountingDayBookType = window.tallyDayBookType = type;
    window.accountingDayBookPage = 1;
    if (typeof serverDataGenerations !== 'undefined') {
      serverDataGenerations.set('serverTallyDayBook', serverDataGeneration('serverTallyDayBook') + 1);
    }
    delete window.serverTallyDayBook;
    delete window.serverTallyDayBookError;
    delete window._fetching_serverTallyDayBook;
    if (!window.refreshAccountingReport()) render();
  };

  window.resetTallyDayBookFilter = function () {
    window.accountingDayBookStart = window.tallyDayBookStart = '';
    window.accountingDayBookEnd = window.tallyDayBookEnd = '';
    window.accountingDayBookType = window.tallyDayBookType = 'ALL';
    window.accountingDayBookPage = 1;
    if (typeof serverDataGenerations !== 'undefined') {
      serverDataGenerations.set('serverTallyDayBook', serverDataGeneration('serverTallyDayBook') + 1);
    }
    delete window.serverTallyDayBook;
    delete window.serverTallyDayBookError;
    delete window._fetching_serverTallyDayBook;
    if (!window.refreshAccountingReport()) render();
  };

  window.filterTrialBalanceToday = function () {
    window.accountingTbDate = today();
    if (typeof serverDataGenerations !== 'undefined') {
      serverDataGenerations.set('serverTallyTrialBalance', serverDataGeneration('serverTallyTrialBalance') + 1);
    }
    delete window.serverTallyTrialBalance;
    delete window.serverTallyTrialBalanceError;
    delete window._fetching_serverTallyTrialBalance;
    if (!window.refreshAccountingReport()) render();
  };

  window.filterTrialBalance = function () {
    const d = document.getElementById('tally_tb_date')?.value || '';
    window.accountingTbDate = d;
    if (typeof serverDataGenerations !== 'undefined') {
      serverDataGenerations.set('serverTallyTrialBalance', serverDataGeneration('serverTallyTrialBalance') + 1);
    }
    delete window.serverTallyTrialBalance;
    delete window.serverTallyTrialBalanceError;
    delete window._fetching_serverTallyTrialBalance;
    if (!window.refreshAccountingReport()) render();
  };

  window.filterBalanceSheetToday = function () {
    window.accountingBsDate = today();
    if (typeof serverDataGenerations !== 'undefined') {
      serverDataGenerations.set('serverTallyBalanceSheet', serverDataGeneration('serverTallyBalanceSheet') + 1);
    }
    delete window.serverTallyBalanceSheet;
    delete window.serverTallyBalanceSheetError;
    delete window._fetching_serverTallyBalanceSheet;
    if (!window.refreshAccountingReport()) render();
  };

  window.filterBalanceSheet = function () {
    const d = document.getElementById('tally_bs_date')?.value || '';
    window.accountingBsDate = d;
    if (typeof serverDataGenerations !== 'undefined') {
      serverDataGenerations.set('serverTallyBalanceSheet', serverDataGeneration('serverTallyBalanceSheet') + 1);
    }
    delete window.serverTallyBalanceSheet;
    delete window.serverTallyBalanceSheetError;
    delete window._fetching_serverTallyBalanceSheet;
    if (!window.refreshAccountingReport()) render();
  };

  window.exportTallyDayBookCsv = async function () {
    try {
      const fy = getActiveFY();
      const { csv: csvContent, count } = await ledgerCsvPages('get_tally_day_book', fy, {
        startDate: window.accountingDayBookStart || null, endDate: window.accountingDayBookEnd || null,
        voucherType: window.accountingDayBookType || 'ALL'
      }, 'dayBook', 'vouchers', ['Date', 'Voucher No', 'Voucher Type', 'Particulars', 'Narration', 'Debit (Rs)', 'Credit (Rs)'], v => [v.date || '', v.voucherNo || '', v.voucherType || '', v.particulars || '', v.narration || '', Number(v.debit || 0).toFixed(2), Number(v.credit || 0).toFixed(2)]);
      if (!count) { msg('No vouchers to export.', true); return; }
      downloadBlob(csvContent, `DayBook_${fy.replace(/[^a-zA-Z0-9]/g, '_')}_${new Date().toISOString().slice(0, 10)}.csv`, 'text/csv;charset=utf-8;');
    } catch (error) { msg(error?.message || 'Day Book export failed.', true); }
  };

  function renderAuditNarration(log) {
    const raw = String(log.narration || log.summary || '').trim();
    if (!raw) return '—';
    let decoded = raw;
    for (let layer = 0; layer < 2 && typeof decoded === 'string'; layer++) {
      try { decoded = JSON.parse(decoded); }
      catch { break; }
    }
    const clean = value => BillCraftLanguage.repairNotice(value);
    if (!decoded || typeof decoded !== 'object' || Array.isArray(decoded)) {
      return esc(clean(typeof decoded === 'string' ? decoded : raw));
    }
    const message = [decoded.message, decoded.narration, decoded.description, decoded.summary]
      .find(value => typeof value === 'string' && value.trim());
    const label = key => clean(key.replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/[_-]+/g, ' ').replace(/^./, c => c.toUpperCase()));
    const format = value => value == null ? '—' : typeof value === 'object' ? JSON.stringify(value, null, 2) : clean(String(value));
    const changes = Object.entries(decoded.changes || {}).filter(([, change]) =>
      change && typeof change === 'object' && ('before' in change || 'after' in change));
    const details = changes.length
      ? changes.map(([key, change]) => `<div><b>${esc(label(key))}</b><div>Before <span>${esc(format(change.before))}</span></div><div>After <span>${esc(format(change.after))}</span></div></div>`)
      : Object.entries(decoded.after || decoded.before || decoded).filter(([key, value]) =>
        !['message', 'description', 'narration', 'summary', 'before', 'after', 'changes'].includes(key) && value != null)
        .map(([key, value]) => `<div><b>${esc(label(key))}</b> <span>${esc(format(value))}</span></div>`);
    const summary = message ? clean(message) : [log.action, log.entity, log.voucherNo || log.recordId].filter(Boolean).join(' · ');
    return `${esc(summary || 'Audit entry')}${details.length ? `<details style="margin-top:4px">
    <summary>${changes.length ? `${changes.length} changed fields` : 'Record details'}</summary>
    <div style="display:grid;gap:8px;white-space:pre-wrap;overflow-wrap:anywhere">${details.join('')}</div>
  </details>` : ''}`;
  }

  window.exportTallyXml = async function () {
    showBcLoading('Generating Tally XML…');
    try {
      const response = await databaseRequest('export_tally_xml', getActiveFY(), {
        companyName: db.settings?.company?.name || 'BillCraft Enterprise'
      });
      hideBcLoading();
      if (!response || !response.ok || !response.xml) {
        throw new Error(response?.error || 'Failed to export Tally XML.');
      }
      downloadBlob(response.xml, response.filename || `Tally_Import_${getActiveFY()}.xml`, 'application/xml;charset=utf-8;');
      msg('Tally XML exported successfully! You can import this directly into Tally Prime / ERP 9.');
    } catch (err) {
      hideBcLoading();
      msg(err.message || 'Tally XML export failed.', true);
    }
  };

  // Keyboard shortcut listener for F4 (Contra) and F7 (Journal)
  window.addEventListener('keydown', function (e) {
    if ((window.currentPage === 'accounting' || window.currentPage === 'tally' || page === 'accounting' || page === 'tally') && !e.ctrlKey && !e.altKey && !e.metaKey) {
      if (e.key === 'F4') {
        e.preventDefault();
        openContraModal();
      } else if (e.key === 'F7') {
        e.preventDefault();
        openJournalModal();
      }
    }
  });

  window.openContraModal = function () {
    if (window.currentAccountRole === 'read') {
      msg('You have Read-Only access. You cannot create contra entries.', true);
      return;
    }
    const host = document.getElementById('sharedModalHost');
    if (!host) return;
    const todayStr = today();
    host.innerHTML = `
      <div class="form-popup">
        <div class="popup-card" style="max-width:540px">
          <button class="popup-close" onclick="closePopup('sharedModalHost')">&times;</button>
          <h2>🏦 Contra Voucher (F4)</h2>
          <p class="muted" style="margin-top:-6px;font-size:12px;">Fund transfer between Cash and Bank accounts (नकद व बैंक खाता अंतरण)</p>
          <div style="display:flex;flex-direction:column;gap:12px;margin-top:14px;">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
              <div>
                <label style="font-weight:600;font-size:12px;">Voucher Date</label>
                <input type="date" id="contra_date" class="input" value="${todayStr}" style="width:100%;margin-top:4px;">
              </div>
              <div>
                <label style="font-weight:600;font-size:12px;">Amount (₹)</label>
                <input type="number" step="0.01" min="0.01" id="contra_amount" class="input" placeholder="0.00" style="width:100%;margin-top:4px;font-weight:bold;">
              </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
              <div>
                <label style="font-weight:600;font-size:12px;">From Account (Credit - देने वाला)</label>
                <select id="contra_from" class="input" style="width:100%;margin-top:4px;">
                  <option value="Cash">Cash in Hand</option>
                  <option value="Bank">Primary Bank Account</option>
                  <option value="Bank Account 2">Secondary Bank Account</option>
                </select>
              </div>
              <div>
                <label style="font-weight:600;font-size:12px;">To Account (Debit - पाने वाला)</label>
                <select id="contra_to" class="input" style="width:100%;margin-top:4px;">
                  <option value="Bank">Primary Bank Account</option>
                  <option value="Cash">Cash in Hand</option>
                  <option value="Bank Account 2">Secondary Bank Account</option>
                </select>
              </div>
            </div>
            <div>
              <label style="font-weight:600;font-size:12px;">Narration / विवरण</label>
              <input type="text" id="contra_narration" class="input" placeholder="e.g. Cash deposited in Bank / Cash withdrawn for office" style="width:100%;margin-top:4px;">
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px;">
              <button class="btn" onclick="closePopup('sharedModalHost')">Cancel</button>
              <button class="btn primary" onclick="withButtonLoading(this, () => saveContraEntry())">💾 Save Contra (F4)</button>
            </div>
          </div>
        </div>
      </div>
    `;
  };

  window.saveContraEntry = async function () {
    const date = document.getElementById('contra_date')?.value || '';
    const amount = parseFloat(document.getElementById('contra_amount')?.value || 0);
    const fromAccount = document.getElementById('contra_from')?.value || 'Cash';
    const toAccount = document.getElementById('contra_to')?.value || 'Bank';
    const narration = document.getElementById('contra_narration')?.value || '';

    if (!amount || amount <= 0) {
      msg('Valid amount is required for Contra voucher.', true);
      return;
    }
    if (fromAccount === toAccount) {
      msg('From and To accounts cannot be identical in Contra voucher.', true);
      return;
    }

    try {
      showBcLoading('Saving Contra voucher…');
      const res = await databaseRequest('save_contra_entry', getActiveFY(), {
        entry: { date, amount, fromAccount, toAccount, narration }
      });
      hideBcLoading();
      closePopup('sharedModalHost');
      msg(res?.message || 'Contra entry saved.');
      invalidateServerCache(...Object.values(accountingReports).map(report => report.key));
      render();
    } catch (err) {
      hideBcLoading();
      msg(err.message || 'Failed to save Contra voucher.', true);
    }
  };

  window.openJournalModal = function () {
    if (window.currentAccountRole === 'read') {
      msg('You have Read-Only access. You cannot create journal entries.', true);
      return;
    }
    const host = document.getElementById('sharedModalHost');
    if (!host) return;
    const todayStr = today();
    host.innerHTML = `
      <div class="form-popup">
        <div class="popup-card" style="max-width:540px">
          <button class="popup-close" onclick="closePopup('sharedModalHost')">&times;</button>
          <h2>📑 Journal Voucher (F7)</h2>
          <p class="muted" style="margin-top:-6px;font-size:12px;">General adjustment, depreciation, or non-cash double-entry (समायोजन वाउचर)</p>
          <div style="display:flex;flex-direction:column;gap:12px;margin-top:14px;">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
              <div>
                <label style="font-weight:600;font-size:12px;">Voucher Date</label>
                <input type="date" id="journal_date" class="input" value="${todayStr}" style="width:100%;margin-top:4px;">
              </div>
              <div>
                <label style="font-weight:600;font-size:12px;">Amount (₹)</label>
                <input type="number" step="0.01" min="0.01" id="journal_amount" class="input" placeholder="0.00" style="width:100%;margin-top:4px;font-weight:bold;">
              </div>
            </div>
            <div>
              <label style="font-weight:600;font-size:12px;">Debit Ledger (नामे खाता - By / Dr)</label>
              <input type="text" id="journal_debit" class="input" placeholder="e.g. Depreciation A/c, Loss by Fire, Office Rent" style="width:100%;margin-top:4px;">
            </div>
            <div>
              <label style="font-weight:600;font-size:12px;">Credit Ledger (जमा खाता - To / Cr)</label>
              <input type="text" id="journal_credit" class="input" placeholder="e.g. Accumulated Depreciation, Machinery, Outstanding Expense" style="width:100%;margin-top:4px;">
            </div>
            <div>
              <label style="font-weight:600;font-size:12px;">Narration / विवरण</label>
              <input type="text" id="journal_narration" class="input" placeholder="e.g. Being depreciation provided for the period" style="width:100%;margin-top:4px;">
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px;">
              <button class="btn" onclick="closePopup('sharedModalHost')">Cancel</button>
              <button class="btn primary" onclick="withButtonLoading(this, () => saveJournalEntry())">💾 Save Journal (F7)</button>
            </div>
          </div>
        </div>
      </div>
    `;
  };

  window.saveJournalEntry = async function () {
    const date = document.getElementById('journal_date')?.value || '';
    const amount = parseFloat(document.getElementById('journal_amount')?.value || 0);
    const debitLedger = document.getElementById('journal_debit')?.value || '';
    const creditLedger = document.getElementById('journal_credit')?.value || '';
    const narration = document.getElementById('journal_narration')?.value || '';

    if (!amount || amount <= 0) {
      msg('Valid amount is required for Journal voucher.', true);
      return;
    }
    if (!debitLedger.trim() || !creditLedger.trim()) {
      msg('Both Debit and Credit ledgers are required.', true);
      return;
    }

    try {
      showBcLoading('Saving Journal voucher…');
      const res = await databaseRequest('save_journal_entry', getActiveFY(), {
        entry: { date, amount, debitLedger, creditLedger, narration, voucherType: 'Journal' }
      });
      hideBcLoading();
      closePopup('sharedModalHost');
      msg(res?.message || 'Journal entry saved.');
      invalidateServerCache(...Object.values(accountingReports).map(report => report.key));
      render();
    } catch (err) {
      hideBcLoading();
      msg(err.message || 'Failed to save Journal voucher.', true);
    }
  };

  window.accountingPage = window.tallyPage = function () {
    const tab = window.accountingActiveTab || 'passbook';
    return `<section id="accountingReport">${accountingReport(tab, getActiveFY())}</section>`;
  };

  // Invoice history can be slow. Render the statement first and isolate audit failures.
  const statementAudits = new WeakMap();
  function startStatementAudit(report, tab) {
    if (report.invoiceCheck || statementAudits.has(report) || !report.asOfDate) return;
    const { key, action } = accountingReports[tab];
    const fy = getActiveFY();
    statementAudits.set(report, { pending: true });
    Promise.resolve().then(() => databaseRequest(action, fy, {
      asOfDate: report.asOfDate, invoiceCheckOnly: true
    })).then(result => {
      const check = result?.invoiceCheck;
      if (!result?.ok || !Array.isArray(check?.rows)) throw new Error('No invoice check returned');
      statementAudits.set(report, { check });
    }).catch(error => {
      console.warn('Invoice check unavailable', error);
      statementAudits.set(report, { failed: true });
    }).finally(() => {
      const current = window[key]?.[tab === 'trialbalance' ? 'trialBalance' : 'balanceSheet'];
      if (current !== report || window.accountingActiveTab !== tab || getActiveFY() !== fy) return;
      const slot = document.getElementById('statementAudit');
      if (slot) slot.innerHTML = statementWarnings(report);
    });
  }

  window.retryStatementAudit = function () {
    const tab = window.accountingActiveTab;
    const report = tab === 'trialbalance' ? window.serverTallyTrialBalance?.trialBalance
      : window.serverTallyBalanceSheet?.balanceSheet;
    if (!report) return;
    statementAudits.delete(report);
    window.refreshAccountingReport();
  };

  function statementWarnings(report) {
    const state = statementAudits.get(report);
    const check = report.invoiceCheck || state?.check;
    const salary = report.salaryCheck;
    let html = '';
    if (salary?.scheduled > 0 && salary.scheduled !== salary.payable) {
      html += `<div class="info-callout">Payroll schedule shows ${money(salary.scheduled)} due. Recorded salary payable is ${money(salary.payable)}. Review unpaid months before booking any difference.</div>`;
    }
    if (state?.pending) return html + '<small role="status">Checking invoice stock and costs…</small>';
    if (state?.failed) return html + '<div class="info-callout" role="alert">Invoice check incomplete. <button class="btn sm" onclick="retryStatementAudit()">Retry check</button></div>';
    if (!check?.count || !Array.isArray(check.rows)) return html;
    return html + `<details open style="margin:8px 0;color:#8b2229;background:#fff0ed;padding:10px;border-radius:8px">
      <summary style="cursor:pointer;font-weight:700">Accounting Error Check · ${Number(check.count)} entries to review</summary>
      <p>Equal totals can still hide missing stock or cost. Check these invoices before relying on profit.
      ${check.count > check.rows.length ? `Showing the first ${check.rows.length}.` : ''}</p>
      <div style="overflow:auto;max-height:320px"><table><thead><tr><th>Date</th><th>Invoice</th><th>Product</th><th>Bill / item amount</th><th>Check</th></tr></thead>
      <tbody>${check.rows.map(r => `<tr><td>${esc(r.date)}</td><td>${esc(r.no || r.id)}</td><td>${esc(r.name)}</td>
        <td class="num">${money(r.amount)}</td><td>${esc(r.reason)}</td></tr>`).join('')}</tbody></table></div>
    </details>`;
  }

  function accountingReport(tab, fy) {
    if (tab === 'passbook') return bankingPage();
    let html = '';
    requestReport(tab, page);
    if (tab === 'daybook') {
      const dbData = window.serverTallyDayBook?.dayBook;
      if (!dbData) {
        return html + (window.serverTallyDayBookError
          ? `<div class="info-callout">Day Book API Error: ${esc(window.serverTallyDayBookError)}<br><button class="btn sm primary" onclick="window.serverTallyDayBookError=null;fetchTallyDayBook()">Retry</button></div>`
          : loadingPlaceholder('Loading…', 'table'));
      }

      const pageVouchers = Array.isArray(dbData.vouchers) ? dbData.vouchers : [];
      const totalVouchersCount = Number(dbData.count || 0);
      const pageSize = Number(dbData.pageSize || window.accountingDayBookSize || 25);
      const totalPages = Number(dbData.totalPages || 1);
      const curPage = Number(dbData.page || 1);
      const totalDebitFiltered = Number(dbData.totalDebit || 0);
      const totalCreditFiltered = Number(dbData.totalCredit || 0);
      const netDiffFiltered = Number((totalDebitFiltered - totalCreditFiltered).toFixed(2));
      const absDiffFiltered = Math.abs(netDiffFiltered);
      const isBalancedDayBook = absDiffFiltered === 0;

      html += `
        <div style="background:#fff;border:1px solid #ede0cd;border-radius:8px;padding:9px;margin-bottom:8px;">
          <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
            <div>
              <label style="font-size:11px;font-weight:600;display:block;margin-bottom:2px;">From Date</label>
              <input type="date" id="tally_db_start" value="${window.accountingDayBookStart || ''}" class="input sm" style="min-width:130px;">
            </div>
            <div>
              <label style="font-size:11px;font-weight:600;display:block;margin-bottom:2px;">To Date</label>
              <input type="date" id="tally_db_end" value="${window.accountingDayBookEnd || ''}" class="input sm" style="min-width:130px;">
            </div>
            <div>
              <label style="font-size:11px;font-weight:600;display:block;margin-bottom:2px;">Voucher Type</label>
              <select id="tally_db_type" class="input sm" style="min-width:140px;">
                <option value="ALL" ${window.accountingDayBookType === 'ALL' ? 'selected' : ''}>All Vouchers (सभी)</option>
                <option value="Sales" ${window.accountingDayBookType === 'Sales' ? 'selected' : ''}>Sales (F8)</option>
                <option value="Purchase" ${window.accountingDayBookType === 'Purchase' ? 'selected' : ''}>Purchase (F9)</option>
                <option value="Receipt" ${window.accountingDayBookType === 'Receipt' ? 'selected' : ''}>Receipt (F6)</option>
                <option value="Payment" ${window.accountingDayBookType === 'Payment' ? 'selected' : ''}>Payment (F5)</option>
                <option value="Contra" ${window.accountingDayBookType === 'Contra' ? 'selected' : ''}>Contra (F4)</option>
                <option value="Journal" ${window.accountingDayBookType === 'Journal' ? 'selected' : ''}>Journal (F7)</option>
                <option value="Credit Note" ${window.accountingDayBookType === 'Credit Note' ? 'selected' : ''}>Credit Note (Alt+F6)</option>
                <option value="Debit Note" ${window.accountingDayBookType === 'Debit Note' ? 'selected' : ''}>Debit Note (Alt+F5)</option>
                <option value="Tax Payment" ${window.accountingDayBookType === 'Tax Payment' ? 'selected' : ''}>Tax &amp; GST (Payable &amp; Paid)</option>
                <option value="Expense" ${window.accountingDayBookType === 'Expense' ? 'selected' : ''}>Expenses (Payable &amp; Paid)</option>
                <option value="Payroll" ${window.accountingDayBookType === 'Payroll' ? 'selected' : ''}>Payroll / Salaries (Due &amp; Paid)</option>
                <option value="Fixed Asset" ${window.accountingDayBookType === 'Fixed Asset' ? 'selected' : ''}>Fixed Assets (Purchase &amp; Paid)</option>
                <option value="Loss" ${window.accountingDayBookType === 'Loss' ? 'selected' : ''}>Losses &amp; Write-Offs</option>
                <option value="Loan" ${window.accountingDayBookType === 'Loan' ? 'selected' : ''}>Loan Transactions</option>
              </select>
            </div>
            <button class="btn sm primary" onclick="fetchTallyDayBook()">Filter</button>
            <button class="btn sm" onclick="resetTallyDayBookFilter()">Reset</button>
            <div style="flex:1;"></div>
            <button class="btn sm" onclick="openContraModal()" style="background:#0f766e;color:#fff;border-color:#0f766e;">+ Contra (F4)</button>
            <button class="btn sm" onclick="openJournalModal()" style="background:#614631;color:#fff;border-color:#614631;">+ Journal (F7)</button>
            <button class="btn sm" onclick="withButtonLoading(this, () => exportTallyDayBookCsv())">📥 Export CSV</button>
            <button class="btn sm" onclick="window.print()">🖨️ Print</button>
          </div>
        </div>

        <div class="grid stats" style="margin-bottom:8px;">
          <div class="stat-card-3d">
            <div class="stat-label">Total Debit (Dr)</div>
            <div class="stat-val red">${money(totalDebitFiltered)}</div>
            <div style="font-size:11px;color:#755e4c;margin-top:2px;">Sales · Payments · Payroll · Taxes</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">Total Credit (Cr)</div>
            <div class="stat-val green">${money(totalCreditFiltered)}</div>
            <div style="font-size:11px;color:#755e4c;margin-top:2px;">Purchase · Receipts · Exp/Sal/Tax Payable</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">Day Book Balance (Dr - Cr)</div>
            <div class="stat-val ${isBalancedDayBook ? 'green' : 'red'}">${isBalancedDayBook ? money(0) : money(absDiffFiltered)}</div>
            <div style="font-size:11px;color:${isBalancedDayBook ? '#0d6b62' : '#755e4c'};margin-top:2px;">${isBalancedDayBook ? 'Debit = Credit (Balanced ✓)' : (netDiffFiltered > 0 ? 'Net Dr (Receivable / Outflow)' : 'Net Cr (Payable / Inflow)')}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">Total Vouchers</div>
            <div class="stat-val">${totalVouchersCount}</div>
          </div>
        </div>

        <div class="tablewrap">
          <table data-record="daybook" data-skip-auto-pager="true" class="report-compact-table">
            <thead>
              <tr>
                <th>Date</th>
                <th>Vch No</th>
                <th>Voucher Type</th>
                <th>Particulars (Account / Party)</th>
                <th>Narration</th>
                <th class="num">Debit (Dr) ₹</th>
                <th class="num">Credit (Cr) ₹</th>
                <th scope="col">Created By</th>
              </tr>
            </thead>
            <tbody>
              ${pageVouchers.map(v => {
        const vt = v.voucherType || v.vchType || '';
        let badgeClass = 'status-draft';
        if (vt === 'Sales' || vt === 'Receipt' || vt === 'Credit Note') badgeClass = 'status-paid';
        else if (vt === 'Purchase') badgeClass = 'status-pending';
        else if (vt === 'Payment' || vt === 'Debit Note' || vt === 'Payroll') badgeClass = 'status-overdue';
        else if (vt === 'Contra' || vt === 'Journal') badgeClass = 'status-partial';
        return `
                  <tr>
                    <td style="white-space:nowrap;font-size:12px;">${esc(v.date || '')}</td>
                    <td style="white-space:nowrap;font-family:monospace;font-size:12px;"><b>${esc(v.voucherNo || v.vchNo || '')}</b></td>
                    <td><span class="badge ${badgeClass}">${esc(vt)}</span></td>
                    <td><b>${esc(v.particulars || '')}</b></td>
                    <td style="color:#755e4c;font-size:12px;">${esc(v.narration || '—')}</td>
                    <td class="num" style="font-weight:${v.debit > 0 ? 'bold' : 'normal'};color:${v.debit > 0 ? '#8b2229' : 'inherit'};">${v.debit > 0 ? money(v.debit) : '—'}</td>
                    <td class="num" style="font-weight:${v.credit > 0 ? 'bold' : 'normal'};color:${v.credit > 0 ? '#0d6b62' : 'inherit'};">${v.credit > 0 ? money(v.credit) : '—'}</td>
                    ${createdByCell(v)}
                  </tr>
                `;
      }).join('') || '<tr><td colspan="8" class="empty">No vouchers matching this filter.</td></tr>'}
            </tbody>
            <tfoot>
              <tr style="background:#fffaf1;font-weight:bold;border-top:2px solid #614631;">
                <td colspan="5" style="text-align:right;">Grand Total (${totalVouchersCount} Vouchers):</td>
                <td class="num" style="color:#8b2229;">${money(totalDebitFiltered)}</td>
                <td class="num" style="color:#0d6b62;">${money(totalCreditFiltered)}</td>
                <td style="white-space:nowrap;">${isBalancedDayBook ? '<span class="badge status-paid">Dr = Cr ✓</span>' : `<span class="badge status-pending">${netDiffFiltered > 0 ? 'Dr' : 'Cr'} ${money(absDiffFiltered)}</span>`}</td>
              </tr>
            </tfoot>
          </table>
        </div>
        ${renderAccountingPagination(totalVouchersCount, curPage, pageSize, 'setDayBookPage', 'setDayBookPageSize', totalPages)}
      `;
    } else if (tab === 'trialbalance') {
      const tb = window.serverTallyTrialBalance?.trialBalance;
      if (!tb) {
        return html + (window.serverTallyTrialBalanceError
          ? `<div class="info-callout">Trial Balance Error: ${esc(window.serverTallyTrialBalanceError)}<br><button class="btn sm primary" onclick="retryAccountingReport('serverTallyTrialBalance')">Retry</button></div>`
          : loadingPlaceholder('Loading…', 'table'));
      }

      startStatementAudit(tb, 'trialbalance');
      const todayStr = today();
      const isTbToday = !window.accountingTbDate || window.accountingTbDate === todayStr;
      const tbDisplayDate = tb.formattedDate || tb.asOfDate || todayStr;

      const tbGroups = Array.isArray(tb.groups) ? tb.groups : [];

      html += `
        <div style="background:#fff;border:1px solid #ede0cd;border-radius:8px;padding:7px 9px;margin-bottom:8px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
          <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
            <div>
              <label style="font-size:11px;font-weight:600;display:block;margin-bottom:2px;">Trial Balance As of Date (तलपट तिथि)</label>
              <input type="date" id="tally_tb_date" value="${window.accountingTbDate || todayStr}" class="input sm" style="min-width:130px;">
            </div>
            <button class="btn sm ${isTbToday ? 'primary' : ''}" onclick="filterTrialBalanceToday()">Today (आज का तलपट)</button>
            <button class="btn sm" onclick="filterTrialBalance()">Filter Date</button>
          </div>
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <span class="badge status-paid">✓ As of ${esc(tbDisplayDate)}</span>
            <button class="btn sm" onclick="filterTrialBalance()">🔄 Refresh</button>
            <button class="btn sm" onclick="window.print()">🖨️ Print Trial Balance</button>
          </div>
        </div>

        <div id="statementAudit">${statementWarnings(tb)}</div>
        ${tb.isBalanced
          ? `<div class="info-callout" style="border-left:4px solid #0d6b62;background:#dceee7;color:#13544d;margin-bottom:8px;">
              <b>Trial Balance totals match.</b> Total Debits (${money(tb.totalDebit)}) = Total Credits (${money(tb.totalCredit)}).
            </div>`
          : `<div class="info-callout" style="border-left:4px solid #a82e36;background:#fff0ed;color:#8b2229;margin-bottom:8px;">
              <b>⚠️ Imbalance Warning:</b> Debits (${money(tb.totalDebit)}) differ from Credits (${money(tb.totalCredit)}). Unreconciled difference: <b>${money(tb.difference)}</b>. No automatic suspense entry was posted.
            </div>`
        }

        <div class="tablewrap">
          <table data-skip-auto-pager="true" class="report-compact-table">
            <thead>
              <tr>
                <th style="width:55%;">Particulars / Ledger Account (खाता विवरण)</th>
                <th class="num" style="width:22%;">Debit Balance (Dr) ₹</th>
                <th class="num" style="width:23%;">Credit Balance (Cr) ₹</th>
              </tr>
            </thead>
            <tbody>
              ${(tbGroups || []).map(g => {
          return `
                  <tr style="background:#f7efe1;font-weight:bold;">
                    <td colspan="3" style="font-size:13px;color:#35251c;padding:8px 10px;">📁 ${esc(g.groupName || '')}</td>
                  </tr>
                  ${(g.ledgers || []).map(l => {
            let shortcut = '';
            const ln = l.ledgerName || '';
            if (ln.includes('Bank Account') || ln.includes('Cash')) shortcut = ` <a href="javascript:void(0)" onclick="go('banking')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View Passbook]</a>`;
            else if (ln.includes('Fixed Assets')) shortcut = ` <a href="javascript:void(0)" onclick="go('assets')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View Assets]</a>`;
            else if (ln.includes('Loans')) shortcut = ` <a href="javascript:void(0)" onclick="go('loans')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View Loans]</a>`;
            else if (ln.includes('Debtors')) shortcut = ` <a href="javascript:void(0)" onclick="go('customers')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View Debtors]</a>`;
            else if (ln.includes('Creditors')) shortcut = ` <a href="javascript:void(0)" onclick="go('suppliers')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View Creditors]</a>`;
            else if (ln.includes('Stock')) shortcut = ` <a href="javascript:void(0)" onclick="go('products')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View Stock]</a>`;
            else if (ln.includes('GST')) shortcut = ` <a href="javascript:void(0)" onclick="go('gst')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View GST]</a>`;
            else if (ln.includes('Sales') || ln.includes('Cost of Goods') || ln.includes('Expense')) shortcut = ` <a href="javascript:void(0)" onclick="go('profit')" style="font-size:11px;color:#0d6b62;text-decoration:underline;">[View P&L]</a>`;
            return `
                      <tr>
                        <td style="padding-left:24px;">${esc(ln)}${shortcut}</td>
                        <td class="num">${l.debit > 0 ? money(l.debit) : '—'}</td>
                        <td class="num">${l.credit > 0 ? money(l.credit) : '—'}</td>
                      </tr>
                    `;
          }).join('')}
                  <tr style="font-weight:600;background:#fafafa;color:#614631;font-size:12px;">
                    <td style="padding-left:24px;text-align:right;">Subtotal ${esc(g.groupName)}:</td>
                    <td class="num">${g.totalDebit > 0 ? money(g.totalDebit) : '—'}</td>
                    <td class="num">${g.totalCredit > 0 ? money(g.totalCredit) : '—'}</td>
                  </tr>
                `;
        }).join('') || '<tr><td colspan="3" class="empty">No ledger balances found as of this date.</td></tr>'}
            </tbody>
            <tfoot>
              <tr style="background:#35251c;color:#fff;font-weight:bold;font-size:13px;">
                <td>Grand Total:</td>
                <td class="num" style="color:#eab7b3;">${money(tb.totalDebit || 0)}</td>
                <td class="num" style="color:#9ac9bd;">${money(tb.totalCredit || 0)}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      `;
    } else if (tab === 'balancesheet') {
      const bs = window.serverTallyBalanceSheet?.balanceSheet;
      if (!bs) {
        return html + (window.serverTallyBalanceSheetError
          ? `<div class="info-callout">Balance Sheet Error: ${esc(window.serverTallyBalanceSheetError)}<br><button class="btn sm primary" onclick="retryAccountingReport('serverTallyBalanceSheet')">Retry</button></div>`
          : loadingPlaceholder('Loading…', 'table'));
      }

      startStatementAudit(bs, 'balancesheet');
      const todayStr = today();
      const isBsToday = !window.accountingBsDate || window.accountingBsDate === todayStr;
      const bsDisplayDate = bs.formattedDate || bs.asOfDate || todayStr;

      // Extract all figures safely
      const capOpen = bs.capital?.openingCapital ?? bs.liabilities?.capitalAccount?.breakdown?.[0]?.amount ?? 0;
      const capProfit = bs.capital?.netProfitAfterTax ?? bs.liabilities?.capitalAccount?.breakdown?.[1]?.amount ?? null;
      const capDraw = bs.capital?.drawings ?? bs.liabilities?.capitalAccount?.breakdown?.[2]?.amount ?? 0;
      const capTotal = bs.capital?.totalCapital ?? bs.liabilities?.capitalAccount?.amount ?? null;

      const loansSec = bs.loans?.securedLoans ?? bs.liabilities?.loans?.breakdown?.[0]?.amount ?? 0;
      const loansUnsec = bs.loans?.unsecuredLoans ?? bs.liabilities?.loans?.breakdown?.[1]?.amount ?? 0;
      const loansTot = bs.loans?.totalLoans ?? bs.liabilities?.loans?.amount ?? 0;

      const creditors = bs.currentLiabilities?.sundryCreditors ?? 0;
      const gstPayable = bs.currentLiabilities?.dutiesAndTaxes ?? 0;
      const tdsPayable = bs.currentLiabilities?.tdsPayable ?? 0;
      const pfPayable = bs.currentLiabilities?.payrollPayable ?? 0;
      const itProvision = bs.currentLiabilities?.incomeTaxProvision ?? null;
      const overdraft = bs.currentLiabilities?.overdraft ?? 0;
      const currLiabTot = bs.currentLiabilities?.totalCurrentLiabilities ?? bs.liabilities?.currentLiabilities?.amount ?? 0;
      const totalLiab = bs.totalLiabilities ?? bs.liabilities?.total ?? null;

      const faGross = bs.fixedAssets?.grossBlock ?? bs.assets?.fixedAssets?.breakdown?.[0]?.amount ?? 0;
      const faDep = bs.fixedAssets?.depreciation ?? bs.assets?.fixedAssets?.breakdown?.[1]?.amount ?? 0;
      const faNet = bs.fixedAssets?.netBlock ?? bs.assets?.fixedAssets?.amount ?? 0;

      const stock = bs.currentAssets?.closingStock ?? 0;
      const debtors = bs.currentAssets?.sundryDebtors ?? 0;
      const bankBal = bs.currentAssets?.bankBalances ?? 0;
      const cashBal = bs.currentAssets?.cashInHand ?? 0;
      const itcBal = bs.currentAssets?.gstItc ?? 0;
      const tdsRec = bs.currentAssets?.tdsReceivable ?? 0;
      const currAssetsTot = bs.currentAssets?.totalCurrentAssets ?? bs.assets?.currentAssets?.amount ?? 0;
      const totalAssets = bs.totalAssets ?? bs.assets?.total ?? 0;

      html += `
        <div style="background:#fff;border:1px solid #ede0cd;border-radius:8px;padding:7px 9px;margin-bottom:8px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
          <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
            <div>
              <label style="font-size:11px;font-weight:600;display:block;margin-bottom:2px;">Balance Sheet As of Date (तुलन पत्र तिथि)</label>
              <input type="date" id="tally_bs_date" value="${window.accountingBsDate || todayStr}" class="input sm" style="min-width:130px;">
            </div>
            <button class="btn sm ${isBsToday ? 'primary' : ''}" onclick="filterBalanceSheetToday()">Today (आज की बैलेंस शीट)</button>
            <button class="btn sm" onclick="filterBalanceSheet()">Filter Date</button>
          </div>
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <span class="badge status-paid">✓ As of ${esc(bsDisplayDate)}</span>
            <small class="muted">FIFO inventory valuation · balances through selected date</small>
            <button class="btn sm" onclick="filterBalanceSheet()">🔄 Refresh</button>
            <button class="btn sm" onclick="window.print()">🖨️ Print Balance Sheet</button>
          </div>
        </div>

        <div class="grid stats" style="margin-bottom:8px;">
          <div class="stat-card-3d">
            <div class="stat-label">Total Assets (कुल संपत्तियां)</div>
            <div class="stat-val blue">${money(totalAssets)}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">Total Liabilities & Equity (कुल दायित्व)</div>
            <div class="stat-val green">${money(totalLiab)}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">Net Working Capital (कार्यशील पूँजी)</div>
            <div class="stat-val ${Number(bs.workingCapital || (currAssetsTot - currLiabTot)) >= 0 ? 'green' : 'red'}">${money(bs.workingCapital ?? (currAssetsTot - currLiabTot))}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">Net Worth / Owner's Equity</div>
            <div class="stat-val purple">${money(bs.netWorth ?? capTotal)}</div>
          </div>
        </div>

        <div id="statementAudit">${statementWarnings(bs)}</div>
        ${bs.isBalanced ? '' : `<div role="alert" style="background:#fff0ed;border:1px solid #ef4444;border-left:5px solid #8b2229;color:#8b2229;border-radius:8px;padding:12px 16px;margin-bottom:8px;">
          <strong>${bs.difference == null ? 'Balance Sheet reconciliation incomplete' : 'Balance Sheet is not balanced'}</strong>
          <ul style="margin:6px 0 0;padding-left:22px;">${(Array.isArray(bs.balanceIssues) ? bs.balanceIssues : ['Assets and liabilities/equity do not agree.']).map(issue => `<li>${esc(issue)}</li>`).join('')}</ul>
        </div>`}

        <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;" class="bs-grid">
          <!-- Left Column: Liabilities -->
          <div style="background:#fff;border:1px solid #d9c6ae;border-radius:8px;overflow:hidden;">
            <div style="background:#35251c;color:#fff;padding:6px 9px;font-weight:bold;font-size:14px;display:flex;justify-content:space-between;">
              <span>Liabilities & Capital (दायित्व व पूँजी)</span>
              <span>Amount (₹)</span>
            </div>
            <table data-skip-auto-pager="true" style="width:100%;min-width:0;table-layout:fixed;">
              <tbody>
                <tr style="background:#f7efe1;font-weight:bold;"><td colspan="2" style="padding:6px 10px;">1. Capital & Reserves (पूँजी खाता)</td></tr>
                <tr><td style="padding-left:18px;">Opening Capital (प्रारंभिक पूँजी)</td><td class="num">${money(capOpen)}</td></tr>
                <tr><td style="padding-left:18px;">Add: Net Profit After Tax (<a href="javascript:void(0)" onclick="go('profit')" style="color:#0d6b62;text-decoration:underline;">P&L Tab</a>)</td><td class="num ${capProfit < 0 ? 'red' : 'green'}">${money(capProfit)}</td></tr>
                <tr><td style="padding-left:18px;">Less: Drawings / Withdrawals (आहरण)</td><td class="num red">-${money(capDraw)}</td></tr>
                <tr style="font-weight:600;background:#fffaf1;"><td style="padding-left:18px;">Total Capital & Reserves</td><td class="num"><b>${money(capTotal)}</b></td></tr>

                <tr style="background:#f7efe1;font-weight:bold;"><td colspan="2" style="padding:6px 10px;">2. Loans & Borrowings (ऋण व देनदारियां)</td></tr>
                <tr><td style="padding-left:18px;">Secured Loans (<a href="javascript:void(0)" onclick="go('loans')" style="color:#0d6b62;text-decoration:underline;">Loans Tab</a>)</td><td class="num">${money(loansSec)}</td></tr>
                <tr><td style="padding-left:18px;">Unsecured Loans (प्रमोटर/अन्य ऋण)</td><td class="num">${money(loansUnsec)}</td></tr>
                <tr><td style="padding-left:18px;">Unclassified / unreconciled loans</td><td class="num">${money(bs.loans?.unclassifiedLoans ?? 0)}</td></tr>
                <tr><td style="padding-left:18px;">Non-current Loans</td><td class="num">${money(bs.loans?.nonCurrentLoans ?? loansTot)}</td></tr>
                <tr style="font-weight:600;background:#fffaf1;"><td style="padding-left:18px;">Total Borrowings (all maturities)</td><td class="num"><b>${money(loansTot)}</b></td></tr>

                <tr style="background:#f7efe1;font-weight:bold;"><td colspan="2" style="padding:6px 10px;">3. Current Liabilities (चालू दायित्व व प्रावधान)</td></tr>
                <tr><td style="padding-left:18px;">Sundry Creditors (<a href="javascript:void(0)" onclick="go('suppliers')" style="color:#0d6b62;text-decoration:underline;">Suppliers Tab</a>)</td><td class="num">${money(creditors)}</td></tr>
                <tr><td style="padding-left:18px;">GST Tax Payable (<a href="javascript:void(0)" onclick="go('gst')" style="color:#0d6b62;text-decoration:underline;">GST Tab</a>)</td><td class="num">${money(gstPayable)}</td></tr>
                <tr><td style="padding-left:18px;">TDS Payable (ITNS-281)</td><td class="num">${money(tdsPayable)}</td></tr>
                <tr><td style="padding-left:18px;">PF Payable (<a href="javascript:void(0)" onclick="go('employees')" style="color:#0d6b62;text-decoration:underline;">Payroll Tab</a>)</td><td class="num">${money(pfPayable)}</td></tr>
                <tr><td style="padding-left:18px;">Unpaid Salary</td><td class="num">${money(bs.currentLiabilities?.salaryPayable ?? 0)}</td></tr>
                <tr><td style="padding-left:18px;">Current Portion of Loans</td><td class="num">${money(bs.currentLiabilities?.currentLoans ?? 0)}</td></tr>
                <tr><td style="padding-left:18px;">Customer Advances</td><td class="num">${money(bs.currentLiabilities?.customerAdvances ?? 0)}</td></tr>
                <tr><td style="padding-left:18px;">Outstanding Expenses Payable</td><td class="num">${money(bs.currentLiabilities?.outstandingExpensesPayable ?? 0)}</td></tr>
                <tr><td style="padding-left:18px;">Income Tax Provision</td><td class="num">${money(itProvision)}</td></tr>
                ${overdraft > 0 ? `<tr><td style="padding-left:18px;">Bank Overdraft / Shortfall</td><td class="num red">${money(overdraft)}</td></tr>` : ''}
                <tr style="font-weight:600;background:#fffaf1;"><td style="padding-left:18px;">Total Current Liabilities</td><td class="num"><b>${money(currLiabTot)}</b></td></tr>
              </tbody>
              <tfoot>
                <tr style="background:#35251c;color:#fff;font-weight:bold;font-size:14px;">
                  <td style="padding:6px 9px;">Total Liabilities & Equity:</td>
                  <td class="num" style="padding:6px 9px;color:#9ac9bd;">${money(totalLiab)}</td>
                </tr>
              </tfoot>
            </table>
          </div>

          <!-- Right Column: Assets -->
          <div style="background:#fff;border:1px solid #d9c6ae;border-radius:8px;overflow:hidden;">
            <div style="background:#13544d;color:#fff;padding:6px 9px;font-weight:bold;font-size:14px;display:flex;justify-content:space-between;">
              <span>Assets (सम्पत्तियां)</span>
              <span>Amount (₹)</span>
            </div>
            <table data-skip-auto-pager="true" style="width:100%;min-width:0;table-layout:fixed;">
              <tbody>
                <tr style="background:#dceee7;font-weight:bold;"><td colspan="2" style="padding:6px 10px;">1. Fixed Assets (स्थाई संपत्तियां)</td></tr>
                <tr><td style="padding-left:18px;">Gross Block (<a href="javascript:void(0)" onclick="go('assets')" style="color:#0d6b62;text-decoration:underline;">Assets Tab</a>)</td><td class="num">${money(faGross)}</td></tr>
                <tr><td style="padding-left:18px;">Less: Accumulated Depreciation</td><td class="num red">-${money(faDep)}</td></tr>
                <tr style="font-weight:600;background:#fffaf1;"><td style="padding-left:18px;">Net Fixed Assets (NBV)</td><td class="num"><b>${money(faNet)}</b></td></tr>

                <tr style="background:#dceee7;font-weight:bold;"><td colspan="2" style="padding:6px 10px;">2. Current Assets (चालू संपत्तियां)</td></tr>
                <tr><td style="padding-left:18px;">Closing Stock FIFO (<a href="javascript:void(0)" onclick="go('products')" style="color:#0d6b62;text-decoration:underline;">Products Tab</a>)</td><td class="num">${money(stock)}</td></tr>
                <tr><td style="padding-left:18px;">Sundry Debtors (<a href="javascript:void(0)" onclick="go('customers')" style="color:#0d6b62;text-decoration:underline;">Customers Tab</a>)</td><td class="num">${money(debtors)}</td></tr>
                <tr><td style="padding-left:18px;">Bank Accounts (<a href="javascript:void(0)" onclick="go('banking')" style="color:#0d6b62;text-decoration:underline;">Bank Passbook</a>)</td><td class="num">${money(bankBal)}</td></tr>
                <tr><td style="padding-left:18px;">Cash-in-Hand (<a href="javascript:void(0)" onclick="go('banking')" style="color:#0d6b62;text-decoration:underline;">Cash Passbook</a>)</td><td class="num">${money(cashBal)}</td></tr>
                <tr><td style="padding-left:18px;">Loans &amp; Advances Receivable</td><td class="num">${money(bs.currentAssets?.loanReceivable ?? 0)}</td></tr>
                <tr><td style="padding-left:18px;">Advance Income Tax</td><td class="num">${money(bs.currentAssets?.advanceIncomeTax ?? 0)}</td></tr>
                <tr><td style="padding-left:18px;">GST ITC / Overpayment</td><td class="num">${money(itcBal)}</td></tr>
                <tr><td style="padding-left:18px;">TDS / TCS Receivable</td><td class="num">${money(tdsRec)}</td></tr>
                <tr style="font-weight:600;background:#fffaf1;"><td style="padding-left:18px;">Total Current Assets</td><td class="num"><b>${money(currAssetsTot)}</b></td></tr>
              </tbody>
              <tfoot>
                <tr style="background:#13544d;color:#fff;font-weight:bold;font-size:14px;">
                  <td style="padding:6px 9px;">Total Assets:</td>
                  <td class="num" style="padding:6px 9px;color:#9ac9bd;">${money(totalAssets)}</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      `;
    } else if (tab === 'ratios') {
      const r = window.serverTallyRatios?.ratios;
      if (!r) {
        return html + (window.serverTallyRatiosError
          ? `<div class="info-callout">Ratio Analysis Error: ${esc(window.serverTallyRatiosError)}<br><button class="btn sm primary" onclick="retryAccountingReport('serverTallyRatios')">Retry</button></div>`
          : loadingPlaceholder('Loading…'));
      }

      html += `
        <div style="margin-bottom:8px;">
          <p style="color:#614631;font-size:13px;margin-top:0;">Key Financial Ratios evaluated per RBI, MCA & Indian Banking credit assessment guidelines.</p>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(min(100%, 260px), 1fr));gap:8px;margin-bottom:10px;">
          <div class="stat-card-3d">
            <div class="stat-label">Current Ratio (तरलता अनुपात)</div>
            <div class="stat-val ${r.currentRatio >= 1.5 ? 'green' : (r.currentRatio >= 1.0 ? 'orange' : 'red')}">${r.currentRatio == null ? 'N/A' : Number(r.currentRatio).toFixed(2) + ' : 1'}</div>
            <small style="color:#755e4c;">Indicative benchmark: 2.0 : 1 · Status: <b>${r.currentRatio == null ? 'N/A' : r.currentRatio >= 1.33 ? 'Above benchmark' : 'Low Liquidity'}</b></small>
          </div>

          <div class="stat-card-3d">
            <div class="stat-label">Quick Ratio (त्वरित अनुपात)</div>
            <div class="stat-val ${r.quickRatio >= 1.0 ? 'green' : 'orange'}">${r.quickRatio == null ? 'N/A' : Number(r.quickRatio).toFixed(2) + ' : 1'}</div>
            <small style="color:#755e4c;">Indicative benchmark: 1.0 : 1 (Excludes inventory)</small>
          </div>

          <div class="stat-card-3d">
            <div class="stat-label">Debt-Equity Ratio (ऋण-समता)</div>
            <div class="stat-val ${r.debtEquityRatio <= 1.5 ? 'green' : 'red'}">${r.debtEquityRatio == null ? 'N/A' : Number(r.debtEquityRatio).toFixed(2) + ''}</div>
            <small style="color:#755e4c;">Indicative benchmark: &lt; 1.5 · Solvency: <b>${r.debtEquityRatio == null ? 'N/A' : r.debtEquityRatio <= 1.5 ? 'Healthy' : 'High Leverage'}</b></small>
          </div>

          <div class="stat-card-3d">
            <div class="stat-label">Gross Profit Margin (%)</div>
            <div class="stat-val blue">${r.grossProfitMargin == null ? 'N/A' : Number(r.grossProfitMargin).toFixed(2) + '%'}</div>
            <small style="color:#755e4c;">Revenue to Direct Margin</small>
          </div>

          <div class="stat-card-3d">
            <div class="stat-label">Net Profit Margin (%)</div>
            <div class="stat-val green">${r.netProfitMargin == null ? 'N/A' : Number(r.netProfitMargin).toFixed(2) + '%'}</div>
            <small style="color:#755e4c;">Bottom-line profitability</small>
          </div>

          <div class="stat-card-3d">
            <div class="stat-label">ROCE (%)</div>
            <div class="stat-val purple">${r.roce == null ? 'N/A' : Number(r.roce).toFixed(2) + '%'}</div>
            <small style="color:#755e4c;">Return on Capital Employed</small>
          </div>

          <div class="stat-card-3d">
            <div class="stat-label">Debtors Collection (DSO)</div>
            <div class="stat-val">${r.daysSalesOutstanding == null ? 'N/A' : Number(r.daysSalesOutstanding).toFixed(2) + ' Days'}</div>
            <small style="color:#755e4c;">Average collection cycle</small>
          </div>

          <div class="stat-card-3d">
            <div class="stat-label">Inventory Holding (DSI)</div>
            <div class="stat-val">${r.daysSalesInventory == null ? 'N/A' : Number(r.daysSalesInventory).toFixed(2) + ' Days'}</div>
            <small style="color:#755e4c;">Average days to sell stock</small>
          </div>
        </div>

        <div class="info-callout">
          <b>ℹ️ Statutory Ratio Standards:</b> Under RBI commercial lending norms (Tandon & Chore committee recommendations), banks require a minimum <b>Current Ratio of 1.33:1</b> for working capital limits (Cash Credit / Overdraft). Maintain prompt collections to keep DSO within 45 days.
        </div>
      `;
    } else if (tab === 'aging') {
      const aging = window.serverTallyAging?.aging;
      if (!aging) {
        return html + (window.serverTallyAgingError
          ? `<div class="info-callout">Aging Analysis Error: ${esc(window.serverTallyAgingError)}<br><button class="btn sm primary" onclick="window.serverTallyAgingError=null;window.serverTallyAging=null;render()">Retry</button></div>`
          : loadingPlaceholder('Loading…', 'table'));
      }

      const isCreditors = window.accountingAgingType === 'creditors';
      const partyData = isCreditors ? aging.creditors : aging.debtors;
      const pageParties = Array.isArray(partyData?.parties) ? partyData.parties : [];
      const totalPartiesCount = Number(partyData?.total ?? pageParties.length);
      const pageSize = Number(partyData?.pageSize || window.accountingAgingSize || 25);
      const totalPages = Number(partyData?.totalPages || 1);
      const curPage = Number(partyData?.page || window.accountingAgingPage || 1);

      html += `
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:10px;">
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button class="btn sm ${!isCreditors ? 'primary' : ''}" onclick="setAccountingAgingType('debtors')">👥 Sundry Debtors (Receivables - ग्राहक)</button>
            <button class="btn sm ${isCreditors ? 'primary' : ''}" onclick="setAccountingAgingType('creditors')">🏭 Sundry Creditors (Payables - आपूर्तिकर्ता)</button>
          </div>
          <button class="btn sm" onclick="window.print()">🖨️ Print Aging</button>
        </div>

        <!-- Statutory Alert Box for MSME & GST Rule 37 -->
        ${isCreditors ? `
          <div class="info-callout" style="border-left:4px solid #8a492b;background:#f7efe1;color:#92400e;margin-bottom:8px;">
            <b>🏛️ Statutory Alert: MSME Sec 43B(h) & GST Rule 37:</b>
            <ul style="margin:4px 0 0 16px;padding:0;font-size:12px;">
              <li><b>Income Tax Sec 43B(h):</b> Any overdue invoice to a registered Micro or Small Enterprise beyond <b>45 days</b> (or 15 days without agreement) will be disallowed as an expense in FY P&L, attracting penal interest at 3x RBI bank rate!</li>
              <li><b>GST Rule 37:</b> Any input tax credit on purchases unpaid beyond <b>180 days</b> must be reversed in GSTR-3B along with 18% annual interest.</li>
            </ul>
          </div>
        ` : `
          <div class="info-callout" style="border-left:4px solid #267d71;background:#dceee7;color:#13544d;margin-bottom:8px;">
            <b>💼 Debtors Collection Monitor:</b> Monitor invoices older than 60 and 90 days to avoid bad debts and optimize operational working capital.
          </div>
        `}

        <div class="grid stats" style="margin-bottom:8px;">
          <div class="stat-card-3d">
            <div class="stat-label">Total Outstanding</div>
            <div class="stat-val">${money(partyData?.totalOutstanding || 0)}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">0 - 30 Days</div>
            <div class="stat-val green">${money(partyData?.buckets?.['0-30'] || 0)}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">31 - 60 Days</div>
            <div class="stat-val orange">${money(partyData?.buckets?.['31-60'] || 0)}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">61 - 90 Days</div>
            <div class="stat-val red">${money(partyData?.buckets?.['61-90'] || 0)}</div>
          </div>
          <div class="stat-card-3d">
            <div class="stat-label">> 90 Days (Overdue)</div>
            <div class="stat-val red">${money(partyData?.buckets?.['90+'] || 0)}</div>
          </div>
        </div>

        <div class="tablewrap">
          <table data-skip-auto-pager="true" class="report-compact-table">
            <thead>
              <tr>
                <th>Party Name</th>
                ${isCreditors ? '<th>MSME Status</th>' : ''}
                <th class="num">0-30 Days ₹</th>
                <th class="num">31-60 Days ₹</th>
                <th class="num">61-90 Days ₹</th>
                <th class="num">> 90 Days ₹</th>
                <th class="num">Total Balance ₹</th>
                ${isCreditors ? '<th>Risk Flag</th>' : ''}
              </tr>
            </thead>
            <tbody>
              ${pageParties.map(p => {
        const isMsmeRisk = isCreditors && (p.isMsme || p.msmeRegistered) && ((p.buckets?.['31-60'] > 0) || (p.buckets?.['61-90'] > 0) || (p.buckets?.['90+'] > 0));
        const isRule37Risk = isCreditors && (p.buckets?.['90+'] > 0);
        return `
                  <tr style="${isMsmeRisk ? 'background:#f4e3c8;' : ''}">
                    <td><b>${esc(p.name || '')}</b></td>
                    ${isCreditors ? `<td><span class="badge ${p.isMsme || p.msmeRegistered ? 'status-paid' : 'status-draft'}">${p.isMsme || p.msmeRegistered ? 'MSME Reg.' : 'Regular'}</span></td>` : ''}
                    <td class="num">${p.buckets?.['0-30'] > 0 ? money(p.buckets['0-30']) : '—'}</td>
                    <td class="num">${p.buckets?.['31-60'] > 0 ? money(p.buckets['31-60']) : '—'}</td>
                    <td class="num">${p.buckets?.['61-90'] > 0 ? money(p.buckets['61-90']) : '—'}</td>
                    <td class="num" style="color:#8b2229;font-weight:bold;">${p.buckets?.['90+'] > 0 ? money(p.buckets['90+']) : '—'}</td>
                    <td class="num"><b>${money(p.total || 0)}</b></td>
                    ${isCreditors ? `<td>
                      ${isMsmeRisk ? '<span class="badge status-overdue" title="Disallowance risk under IT Act Sec 43B(h)">Sec 43B(h) Risk</span> ' : ''}
                      ${isRule37Risk ? '<span class="badge status-pending" title="Rule 37 180-day ITC Reversal">Rule 37</span>' : ''}
                      ${!isMsmeRisk && !isRule37Risk ? '<span style="color:#0d6b62;font-size:12px;">Safe</span>' : ''}
                    </td>` : ''}
                  </tr>
                `;
      }).join('') || `<tr><td colspan="${isCreditors ? 8 : 6}" class="empty">No party balances recorded.</td></tr>`}
            </tbody>
          </table>
        </div>
        ${renderAccountingPagination(totalPartiesCount, curPage, pageSize, 'setAgingPage', 'setAgingPageSize', totalPages)}
      `;
    } else if (tab === 'export_audit') {
      const auditData = window.serverTallyAuditTrail?.auditTrail;
      if (!auditData && window.serverTallyAuditTrailError) {
        return html + `<div class="info-callout">Audit Trail Error: ${esc(window.serverTallyAuditTrailError)}<br><button class="btn sm primary" onclick="window.serverTallyAuditTrailError=null;window.refreshAccountingAudit()">Retry</button></div>`;
      }
      const pageLogs = Array.isArray(auditData?.logs) ? auditData.logs : [];
      const totalLogsCount = Number(auditData?.total || 0);
      const pageSize = Number(auditData?.limit || window.accountingAuditSize || 25);
      const totalPages = Number(auditData?.totalPages || 1);
      const curPage = Number(auditData?.page || window.accountingAuditPage || 1);

      html += `
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:10px;" class="bs-grid">
          <!-- Tally Prime / ERP 9 XML Export Card -->
          <div style="background:#fff;border:1px solid #d9c6ae;border-radius:8px;padding:10px;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:10px;">
              <span style="font-size:22px;">📦</span>
              <h3 style="margin:0;font-size:16px;">Tally Prime / ERP 9 XML 1-Click Exporter</h3>
            </div>
            <p style="color:#614631;font-size:12px;line-height:1.4;">
              Export complete business books (Ledger Masters, Sales, Purchases, Receipts, Payments, Contra & Journal Vouchers) into a standard Tally XML envelope for direct import.
            </p>
            <div style="background:#fffaf1;border-radius:6px;padding:10px;font-size:12px;margin:12px 0;">
              <b>How to import into Tally Prime:</b>
              <ol style="margin:4px 0 0 16px;padding:0;">
                <li>Click the button below to download <code>Tally_Import_${fy.replace(/[^a-zA-Z0-9]/g, '_')}.xml</code></li>
                <li>Open Tally Prime & select your Company.</li>
                <li>Press <b>Alt + O (Import)</b> &gt; select <b>Transactions</b>.</li>
                <li>Select the downloaded XML file and press Enter. Done!</li>
              </ol>
            </div>
            <button class="btn primary" onclick="withButtonLoading(this, () => exportTallyXml())" style="width:100%;font-size:14px;padding:10px;">
              📥 1-Click Download Tally XML File
            </button>
          </div>

          <!-- MCA Audit Trail Rule 3(1) Compliance Card -->
          <div style="background:#fff;border:1px solid #d9c6ae;border-radius:8px;padding:10px;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:10px;">
              <span style="font-size:22px;">🛡️</span>
              <h3 style="margin:0;font-size:16px;">Audit Log (Edit History)</h3>
            </div>
            <p style="color:#614631;font-size:12px;line-height:1.4;">
              BillCraft records edit events for supported workflows. Confirm event coverage, retention and statutory requirements with your accountant before relying on this log for compliance.
            </p>
            <div class="info-callout" style="border-left:4px solid #0d6b62;background:#dceee7;color:#13544d;margin:12px 0;">
              <b>Audit log enabled:</b> This log is stored in the application database and is not a tamper-proof archive. Use separately protected retention if tamper evidence is required.
            </div>
            <button class="btn sm" onclick="window.refreshAccountingAudit()">
              🔄 Refresh Audit Log
            </button>
          </div>
        </div>

        <h3 style="margin:16px 0 10px;font-size:15px;">📜 MCA Audit Trail Log Register (${totalLogsCount} Logged Operations)</h3>
        <div class="tablewrap">
          <table data-skip-auto-pager="true" class="report-compact-table">
            <thead>
              <tr>
                <th>Timestamp (IST)</th>
                <th>User / Operator</th>
                <th>Action</th>
                <th>Module / Table</th>
                <th>Record ID</th>
                <th>Description / Narration</th>
              </tr>
            </thead>
            <tbody>
              ${pageLogs.map(log => {
        let badgeClass = 'status-paid';
        if (log.action === 'DELETE') badgeClass = 'status-overdue';
        else if (log.action === 'UPDATE' || log.action === 'UPSERT') badgeClass = 'status-pending';
        return `
                  <tr>
                    <td style="font-family:monospace;font-size:11px;white-space:nowrap;">${esc(log.timestamp || '')}</td>
                    <td><b>${esc(log.user || 'system')}</b></td>
                    <td><span class="badge ${badgeClass}">${esc(log.action || '')}</span></td>
                    <td><code>${esc(log.entity || '')}</code></td>
                    <td style="font-family:monospace;font-size:11px;">${esc(String(log.recordId || '').slice(0, 16))}…</td>
                    <td style="font-size:12px;color:#614631;">${renderAuditNarration(log)}</td>
                  </tr>
                `;
      }).join('') || '<tr><td colspan="6" class="empty">No audit records logged yet. Operations will appear here automatically.</td></tr>'}
            </tbody>
          </table>
        </div>
        ${renderAccountingPagination(totalLogsCount, curPage, pageSize, 'setAuditPage', 'setAuditPageSize', totalPages)}
      `;
    }

    return html;
  }
})();
