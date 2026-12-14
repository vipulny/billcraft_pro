'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
(function () {

  /* =========================================================================
     1. UNIFIED 3D PAGINATION ENGINE (ALL TABLES + INVOICES + MODALS)
     ========================================================================= */
  const tablePageSizes = new Map();

  function buildPageNumbers(currentPage, totalPages) {
    const pages = [];
    if (totalPages <= 7) {
      for (let i = 1; i <= totalPages; i++) pages.push(i);
    } else {
      pages.push(1);
      if (currentPage > 3) pages.push('...');
      const start = Math.max(2, currentPage - 1);
      const end = Math.min(totalPages - 1, currentPage + 1);
      for (let i = start; i <= end; i++) pages.push(i);
      if (currentPage < totalPages - 2) pages.push('...');
      pages.push(totalPages);
    }
    return pages;
  }

  window.setTablePageNumber = function (key, targetPage) {
    const root = document.querySelector(`table[data-pagination-key="${key}"]`)?.closest('#sharedModalHost, #main') || $('main');
    const table = root?.querySelector(`table[data-pagination-key="${key}"]`);
    const rows = table ? tablePaginationRows.get(table) || [] : [];
    const pageSize = tablePageSizes.get(key) || (typeof getScreenPageSize === "function" ? getScreenPageSize(key) : TABLE_PAGE_SIZE_DEFAULT);
    const totalPages = Math.max(1, Math.ceil(rows.length / pageSize));
    const next = Math.min(totalPages, Math.max(1, +targetPage || 1));
    tablePaginationState.set(key, next);
    if (table) applyTablePaginationToTable(table, rows, key);
  };

  window.setTablePageSize = function (key, newSize) {
    const requested = +newSize || 10;
    const size = TABLE_PAGE_SIZE_OPTIONS.includes(requested) ? requested : TABLE_PAGE_SIZE_DEFAULT;
    tablePageSizes.set(key, size);
    tablePaginationState.set(key, 1);
    const root = document.querySelector(`table[data-pagination-key="${key}"]`)?.closest('#sharedModalHost, #main') || $('main');
    const table = root?.querySelector(`table[data-pagination-key="${key}"]`);
    const rows = table ? tablePaginationRows.get(table) || [] : [];
    if (table) applyTablePaginationToTable(table, rows, key);
  };

  window.changeTablePage = function (key, delta) {
    const current = tablePaginationState.get(key) || 1;
    window.setTablePageNumber(key, current + delta);
  };

  window.applyTablePagination = function (container = null) {
    const roots = container ? [container] : [$('main'), $('sharedModalHost')].filter(Boolean);
    roots.forEach(root => {
      const prefix = root.id === 'sharedModalHost' ? 'modal' : String(page || 'view').replace(/[^a-z0-9_-]/gi, '');
      const tables = Array.from(root.querySelectorAll('table')).filter(t =>
        t.dataset.autoPager === 'true' &&
        !t.closest('#invoicePaperView') &&
        !t.querySelector('#invoiceItemRows') &&
        t.dataset.skipAutoPager !== 'true'
      );
      tables.forEach((table, index) => {
        const key = `tbl_${prefix}_${index}`;
        const body = table.tBodies?.[0];
        if (!body) return;
        const rows = tablePaginationRows.get(table) || newestTableRows(table, body);
        tablePaginationRows.set(table, rows);
        applyTablePaginationToTable(table, rows, key);
      });
    });
  };

  window.applyTablePaginationToTable = function (table, rows, key) {
    const body = table.tBodies?.[0];
    if (!body) return;
    const hostRoot = table.closest('#sharedModalHost, #main') || $('main');
    const wrapper = table.closest('.tablewrap') || table;
    const existingPager = hostRoot?.querySelector(`.table-pagination-controls[data-table-key="${key}"]`);

    const isEmptyRow = rows.length === 1 && rows[0].querySelector('.empty');
    if (isEmptyRow || rows.length === 0) {
      body.replaceChildren(...rows);
      if (existingPager) existingPager.remove();
      return;
    }

    const pageSize = tablePageSizes.get(key) || (typeof getScreenPageSize === "function" ? getScreenPageSize(key) : TABLE_PAGE_SIZE_DEFAULT);
    table.dataset.paginationKey = key;
    const totalPages = Math.max(1, Math.ceil(rows.length / pageSize));
    let currentPage = tablePaginationState.get(key) || 1;
    currentPage = Math.min(totalPages, Math.max(1, currentPage));
    tablePaginationState.set(key, currentPage);

    const start = (currentPage - 1) * pageSize;
    const end = Math.min(start + pageSize, rows.length);
    body.replaceChildren(...rows.slice(start, end));

    let pager = existingPager;
    if (!pager) {
      pager = document.createElement('div');
      pager.className = 'table-pagination-controls';
      pager.dataset.tableKey = key;
      wrapper.insertAdjacentElement('afterend', pager);
    } else if (pager.previousElementSibling !== wrapper) {
      wrapper.insertAdjacentElement('afterend', pager);
    }

    const pageList = buildPageNumbers(currentPage, totalPages);
    pager.innerHTML = `
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <span>Showing <b>${start + 1}–${end}</b> of <b>${rows.length.toLocaleString('en-IN')}</b> records</span>
        <select class="pager-size-select" onchange="setTablePageSize('${key}', this.value)" title="Rows per page">
          ${TABLE_PAGE_SIZE_OPTIONS.map(sz => `<option value="${sz}" ${sz === pageSize ? 'selected' : ''}>${sz} / page</option>`).join('')}
        </select>
      </div>
      <div class="table-pager-actions">
        <button type="button" class="btn sm pager-num-btn" onclick="setTablePageNumber('${key}', 1)" ${currentPage <= 1 ? 'disabled' : ''} title="First Page">«</button>
        <button type="button" class="btn sm" onclick="changeTablePage('${key}', -1)" ${currentPage <= 1 ? 'disabled' : ''}>◀ Prev</button>
        ${pageList.map(p => p === '...'
      ? `<span style="padding:0 4px;font-weight:800;color:#8a795d">…</span>`
      : `<button type="button" class="btn sm pager-num-btn ${p === currentPage ? 'active-page' : ''}" onclick="setTablePageNumber('${key}', ${p})">${p}</button>`
    ).join('')}
        <button type="button" class="btn sm" onclick="changeTablePage('${key}', 1)" ${currentPage >= totalPages ? 'disabled' : ''}>Next ▶</button>
        <button type="button" class="btn sm pager-num-btn" onclick="setTablePageNumber('${key}', ${totalPages})" ${currentPage >= totalPages ? 'disabled' : ''} title="Last Page">»</button>
      </div>`;
  };

  /* Upgrade Invoice Table Pagination so it sits cleanly outside .tablewrap */
  window.setInvoicePage = function (p) {
    invCurrentPage = Math.max(1, +p || 1);
    filterInvoices();
  };

  window.setInvoicePageSize = function (sz) {
    invPageSize = TABLE_PAGE_SIZE_OPTIONS.includes(+sz) ? +sz : TABLE_PAGE_SIZE_DEFAULT;
    invCurrentPage = 1;
    filterInvoices();
  };

  window.invoiceTable = function (a, isPaginated = false, serverSummary = null, isLoading = false, error = '') {
    if (!Array.isArray(a) || !a.length) {
      if (error) return `<div class="empty">${esc(error)}</div>`;
      return isLoading ? loadingPlaceholder('Loading invoices…', 'table') : '<div class="empty">No invoice records found. Click "New Tax Invoice" to create one.</div>';
    }

    let displayList = a;
    let paginationControls = '';

    if (isPaginated) {
      const effectiveInvPageSize = invPageSize || INV_PAGE_SIZE;
      const totalPages = Math.max(1, Math.ceil(a.length / effectiveInvPageSize));
      if (invCurrentPage > totalPages) invCurrentPage = totalPages;
      if (invCurrentPage < 1) invCurrentPage = 1;
      const startIdx = (invCurrentPage - 1) * effectiveInvPageSize;
      const endIdx = Math.min(startIdx + effectiveInvPageSize, a.length);
      displayList = [...a].sort(newestRecordFirst).slice(startIdx, endIdx);
      const pageList = buildPageNumbers(invCurrentPage, totalPages);

      paginationControls = `
        <div class="table-pagination-controls">
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <span>Showing <b>${startIdx + 1}–${endIdx}</b> of <b>${a.length.toLocaleString('en-IN')}</b> Invoices</span>
            <select class="pager-size-select" onchange="setInvoicePageSize(this.value)">
              ${TABLE_PAGE_SIZE_OPTIONS.map(sz => `<option value="${sz}" ${sz === effectiveInvPageSize ? 'selected' : ''}>${sz} / page</option>`).join('')}
            </select>
          </div>
          <div class="table-pager-actions">
            <button type="button" class="btn sm pager-num-btn" onclick="setInvoicePage(1)" ${invCurrentPage <= 1 ? 'disabled' : ''}>«</button>
            <button type="button" class="btn sm" onclick="setInvoicePage(${invCurrentPage - 1})" ${invCurrentPage <= 1 ? 'disabled' : ''}>◀ Previous ${effectiveInvPageSize}</button>
            ${pageList.map(p => p === '...'
        ? `<span style="padding:0 4px;font-weight:800;color:#8a795d">…</span>`
        : `<button type="button" class="btn sm pager-num-btn ${p === invCurrentPage ? 'active-page' : ''}" onclick="setInvoicePage(${p})">${p}</button>`
      ).join('')}
            <button type="button" class="btn sm" onclick="setInvoicePage(${invCurrentPage + 1})" ${invCurrentPage >= totalPages ? 'disabled' : ''}>Next ${effectiveInvPageSize} ▶</button>
            <button type="button" class="btn sm pager-num-btn" onclick="setInvoicePage(${totalPages})" ${invCurrentPage >= totalPages ? 'disabled' : ''}>»</button>
          </div>
        </div>`;
    }

    return `
      <div class="tablewrap">
        <table data-skip-auto-pager="${isPaginated ? 'true' : 'false'}">
          <thead>
            <tr>
              <th>Invoice #</th><th>Date</th><th>Customer</th><th>Type</th><th>Status</th>
              <th class="num">Total</th><th class="num">Balance Due</th><th class="num">Margin</th><th style="min-width:240px">Actions</th>
              <th scope="col">Created By</th>
            </tr>
          </thead>
          <tbody>
            ${displayList.map(i => {
      const netTotal = Number(i.netTotal ?? i.amountAfterTds ?? i.total ?? 0);
      const bal = typeof invoiceCustomerOutstanding === 'function' ? invoiceCustomerOutstanding(i) : Number(i.due || 0);
      const msmeInt = (i.msmeInterest?.verified && i.msmeInterest?.applicable && Number(i.msmeInterest?.interestAmount) > 0)
        ? Number(i.msmeInterest.interestAmount)
        : 0;
      const totalPayableWithMsme = msmeInt > 0 ? round2(bal + msmeInt) : bal;
      const waText = encodeURIComponent(`Namaste ${i.customer}, invoice ${i.no} dated ${esc(i.date)} for ${money(netTotal)} is ready. Balance: ${money(totalPayableWithMsme)}.`);
      const waLink = i.phone ? `https://wa.me/${i.phone.replace(/\D/g, '')}?text=${waText}` : null;
      return `
                <tr>
                  <td><b>${esc(i.no)}</b></td><td>${esc(i.date)}</td><td><b>${esc(i.customer)}</b></td>
                  <td><span class="badge">${i.isInter ? 'IGST' : 'CGST+SGST'}</span></td><td>${badge(i)}</td>
                  <td class="num"><b>${money(netTotal)}</b></td>
                  <td class="num" style="color:${bal > 0 ? 'var(--red)' : 'inherit'};font-weight:${bal > 0 ? '800' : 'normal'}"><span>${money(bal)}</span>${msmeInt > 0 ? `<div style="font-size:10.5px;color:#9f1239;font-weight:700;margin-top:2px">+ MSME Int: ${money(msmeInt)}<br>Total: ${money(totalPayableWithMsme)}</div>` : ''}</td>
                  <td class="num" style="color:#0d6b62;font-weight:800">${money(Number(i.margin || 0))}</td>
                  <td>
                    <div class="invoice-row-actions" style="display:flex;gap:4px;flex-wrap:nowrap;align-items:center;white-space:nowrap">
                      <button class="btn sm" data-id="${esc(i.id)}" onclick="withButtonLoading(this, () => viewInvoice(this.dataset.id))">👁 View</button>
                      <button class="btn sm" data-id="${esc(i.id)}" onclick="withButtonLoading(this, () => openInvoiceEditor(this.dataset.id))">✏ Edit</button>
                      
                      ${waLink ? `<a class="btn sm" href="${waLink}" target="_blank" rel="noopener noreferrer">💬 WA</a>` : ''}
                      ${bal > 0.01 && window.currentAccountRole !== 'read' ? `<button class="btn sm primary" data-id="${esc(i.id)}" onclick="withButtonLoading(this, () => openInvoiceYoupiGateway(this.dataset.id))">💳 Pay</button>` : ''}
                      ${canDeleteInvoice(i) ? `<button class="btn sm danger" data-id="${esc(i.id)}" onclick="withButtonLoading(this, () => deleteInvoice(this.dataset.id))">Delete</button>` : `<button class="btn sm" data-no="${esc(i.no || '')}" onclick="openCreditNoteModal(this.dataset.no)">GST Correction</button>`}
                    </div>
                  </td>
                  ${createdByCell(i)}
                </tr>`;
    }).join('')}
          </tbody>
        </table>
      </div>
      ${paginationControls}`;
  };

  /* Hook stockHistoryModal so modal tables also get 3D pagination */
  const origStockHistoryModal = window.stockHistoryModal;
  if (typeof origStockHistoryModal === 'function') {
    window.stockHistoryModal = function (id) {
      origStockHistoryModal(id);
      const modalHost = $('sharedModalHost');
      if (modalHost) {
        modalHost.querySelectorAll('.tablewrap').forEach(w => {
          w.style.maxHeight = 'none';
          w.style.overflowY = 'visible';
          w.querySelectorAll('table').forEach(table => { table.dataset.autoPager = 'true'; });
        });
        applyTablePagination(modalHost);
      }
    };
  }

  /* =========================================================================
     2. INTERACTIVE VISUAL CHARTS GENERATOR FOR REPORTS & P&L
     ========================================================================= */
  const chartColors = { teal: '#08776e', clay: '#bd842f', red: '#af485c', ink: '#505ca1' };
  const compactChartMoney = new Intl.NumberFormat('en-IN', { notation: 'compact', maximumFractionDigits: 1 });
  const amount = value => Number.isFinite(Number(value)) ? Number(value) : 0;
  const axisMoney = value => currencySymbol() + compactChartMoney.format(value);
  const noChart = '<div class="empty">No recorded amounts for this period.</div>';

  function chartCard(title, body, note = '', wide = false, period = getActiveFY()) {
    return `<section class="finance-chart-card ${wide ? 'report-chart-wide' : ''}">
      ${financeChartHeading(title, period)}${note ? `<p class="report-chart-caption">${esc(note)}</p>` : ''}${body}
    </section>`;
  }

  function signedChart(values, labels, draw, description, format = axisMoney) {
    const left = 89, right = 890, top = 24, bottom = 179;
    if (!values.length) return noChart;
    const { min, max, ticks } = financeChartAxis(values);
    const y = value => bottom - (value - min) * (bottom - top) / (max - min);
    const slot = (right - left) / labels.length;
    const x = index => left + slot * (index + 0.5);
    const grid = ticks.map(value => `<line x1="${left}" x2="${right}" y1="${y(value)}" y2="${y(value)}" class="${value === 0 ? 'finance-zero' : 'finance-grid'}"/>
      <text x="${left - 8}" y="${y(value) + 4}" text-anchor="end">${esc(value === 0 ? '0' : format(value))}</text>`).join('');
    const captions = labels.map((label, i) => `<text x="${x(i)}" y="202" text-anchor="middle">${esc(label)}</text>`).join('');
    return `<div class="finance-chart-plot"><svg viewBox="0 0 910 216" role="img" aria-label="${esc(description)}">
      ${grid}${draw(x, y, slot)}${captions}
    </svg></div>`;
  }

  function financeBar(x, y, width, from, to, color, label) {
    if (from === to) return '';
    return `<rect x="${x}" y="${Math.min(y(from), y(to))}" width="${width}" height="${Math.abs(y(to) - y(from))}"
      fill="${color}"><title>${esc(label)}</title></rect>`;
  }

  function profitBridge(pnl, tax, period = getActiveFY()) {
    if (!pnl) return '';
    let balance = 0;
    const otherOtherIncome = Math.round((amount(pnl.otherBusinessIncome) + amount(pnl.otherRecognizedIncome)) * 100) / 100;
    const otherAndGstExp = Math.round((amount(pnl.otherRecognizedExpenses) + amount(pnl.applicableGstExpenses)) * 100) / 100;
    const hasSplit = pnl.normalOperatingExpenses != null;
    const rows = [
      ['Sales', 'Taxable turnover', amount(pnl.turnover), true],
      ['COGS', 'Cost of goods sold (FIFO)', -amount(pnl.cogs), false],
      ['Gross profit', 'Gross profit', amount(pnl.grossProfit), true],
      ...(pnl.customerMsmeInterestIncome != null || pnl.otherInterestIncome != null
        ? [
          ['MSME Int+', 'Customer MSME interest income', amount(pnl.customerMsmeInterestIncome), false],
          ['Int Income', 'Other interest income', amount(pnl.otherInterestIncome), false],
          ['Other inc', 'Other business & misc income', otherOtherIncome, false]
        ]
        : [['Other income', 'Other business income', amount(pnl.otherIncome), false]]),
      ...(hasSplit
        ? [
          ['OpEx', 'Normal operating expenses', -amount(pnl.normalOperatingExpenses), false],
          ['Payroll', 'Employee salary & payroll', -amount(pnl.payrollExpenses), false],
          ['Depreciation', 'Period book depreciation', -amount(pnl.depreciation), false],
          ['Loan Int', 'Loan interest / finance costs', -amount(pnl.loanInterestExpense), false],
          ['MSME Int-', 'Supplier MSME interest', -amount(pnl.supplierMsmeInterestExpense), false],
          ['Stock loss', 'Stock damage & write-offs', -amount(pnl.stockDamageLosses), false],
          ['Other loss', 'Other business losses', -amount(pnl.otherBusinessLosses), false],
          ['Other exp', 'GST & other business expenses', -otherAndGstExp, false]
        ]
        : [
          ['OpEx', 'Operating expenses', -amount(pnl.operatingExpenses), false],
          ['Depreciation', 'Period book depreciation', -amount(pnl.depreciation), false],
          ['Losses', 'Losses and write-offs', -amount(pnl.losses), false]
        ]),
      ['Before tax', 'Profit before tax', amount(pnl.netProfit), true],
      ['Tax provision', 'Period Income Tax Provision', -amount(tax?.grossTax), false],
      ['After tax', 'Profit after tax', amount(pnl.profitAfterTax), true],
    ].filter(([, , value, total]) => total || Math.abs(value) > 0.005).map(([short, label, value, total]) => {
      const from = total ? 0 : balance;
      balance = total ? value : Math.round((balance + value) * 100) / 100;
      return { short, label, value, total, from, to: balance };
    });
    const values = rows.flatMap(row => [row.from, row.to]);
    if (!values.some(Boolean)) return '';
    const body = signedChart(values, rows.map(row => row.short), (x, y, slot) =>
      rows.map((row, i) => {
        const width = slot * 0.57;
        const color = row.total ? (row.to < 0 ? chartColors.red : chartColors.ink) : row.value < 0 ? chartColors.red : chartColors.teal;
        const connector = i < rows.length - 1 && !rows[i + 1].total
          ? `<line x1="${x(i) + width / 2}" x2="${x(i + 1) - width / 2}" y1="${y(row.to)}" y2="${y(row.to)}" class="finance-connector"/>` : '';
        return connector + financeBar(x(i) - width / 2, y, width, row.from, row.to, color, `${row.label}: ${money(row.value)}`);
      }).join(''), 'Signed profit waterfall from taxable turnover to estimated profit after tax');
    return chartCard('From sales to profit', body + financeDataTable(['Component', 'Amount', 'Running result'],
      rows.map(row => [row.label, money(row.value), money(row.to)])),
      'Each step shows what added to or reduced profit. The tax provision and after-tax result are estimates.', true, period);
  }

  function monthlyPerformance(rows, period) {
    if (rows.filter(r => ['sales', 'costs', 'profit'].some(key => amount(r[key]) !== 0)).length < 2) return '';
    const series = [['sales', 'Taxable sales', chartColors.teal], ['costs', 'Total costs', chartColors.clay], ['profit', 'Profit before tax', chartColors.ink]];
    const body = signedChart(rows.flatMap(row => series.map(([key]) => amount(row[key]))), rows.map(row => row.label), (x, y, slot) => {
      const w = Math.min(19, slot / 3);
      const bars = rows.map((row, i) => series.slice(0, 2).map(([key, label, color], j) =>
        financeBar(x(i) + (j - 1) * w, y, w - 2, 0, amount(row[key]), color, `${row.label} · ${label}: ${money(row[key])}`)).join('')).join('');
      const line = rows.map((row, i) => `${i ? 'L' : 'M'}${x(i)},${y(amount(row.profit))}`).join(' ');
      const marks = rows.map((row, i) => `<circle cx="${x(i)}" cy="${y(amount(row.profit))}" r="4" fill="${chartColors.ink}" stroke="white" stroke-width="1.5"><title>${esc(row.label)} · ${esc(money(row.profit))}</title></circle>`).join('');
      return bars + `<path d="${line}" fill="none" stroke="${chartColors.ink}" stroke-width="2.8"/>` + marks;
    }, 'Monthly taxable sales and cost bars with a before-tax profit line');
    const legend = `<div class="report-chart-legend">${series.map(([, label, color]) => `<span><i style="background:${color}"></i>${esc(label)}</span>`).join('')}</div>`;
    return chartCard('Monthly sales, costs and profit', body + legend + financeDataTable(
      ['Month', ...series.map(s => s[1]), 'Gross margin', 'Before-tax margin'], rows.map(row => [row.label, ...series.map(([key]) => money(row[key])), ...['grossMarginPct', 'netMarginPct'].map(key => amount(row.sales) > 0 ? amount(row[key]).toFixed(1) + '%' : '—')])),
      'Bars show sales and costs. The line shows profit before tax.', true, period);
  }

  function expenseChart(expenses, period) {
    const rows = expenses.filter(row => amount(row.amount) !== 0).sort((a, b) => Math.abs(amount(b.amount)) - Math.abs(amount(a.amount))).slice(0, 6);
    if (rows.length < 2) return '';
    const max = Math.max(0, ...rows.map(r => amount(r.amount)));
    const min = Math.min(0, ...rows.map(r => amount(r.amount)));
    const x = value => 16 + 580 * (value - min) / (max - min);
    const body = rows.map((row, i) => {
      const v = amount(row.amount), y = i * 56 + 22;
      const title = `${row.name} · ${money(v)}`;
      const name = String(row.name || '');
      return `<g><title>${esc(title)}</title><text x="16" y="${y}">${esc(name.length > 33 ? name.slice(0, 32) + '…' : name)}</text>
        <text x="596" y="${y}" text-anchor="end">${esc(money(v))}</text>
        <rect x="16" y="${y + 8}" width="580" height="9" rx="4" fill="#e8f0f1"/>
        <rect x="${Math.min(x(0), x(v))}" y="${y + 8}" width="${Math.abs(x(v) - x(0))}" height="9" rx="4" fill="${v < 0 ? chartColors.red : chartColors.teal}"/></g>`;
    }).join('');
    const svg = `<div class="finance-chart-plot finance-rank-plot"><svg viewBox="0 0 612 ${rows.length * 56}" role="img" aria-label="Largest expense categories by amount">${body}</svg></div>`;
    return chartCard('Largest expense categories', svg + financeDataTable(['Category', 'Amount'], rows.map(row => [row.name, money(row.amount)])), 'Up to six categories, ordered by the size of the recorded amount.', false, period);
  }

  function monthlyMarginTrend(rows, period) {
    const active = rows.filter(r => amount(r.sales) > 0);
    if (active.length < 2) return '';
    const series = [['grossMarginPct', 'Gross margin %', chartColors.teal], ['netMarginPct', 'Net margin (PBT) %', chartColors.ink]];
    const pct = value => `${Number(value).toFixed(1)}%`;
    const body = signedChart(active.flatMap(r => series.map(([key]) => amount(r[key]))), rows.map(r => r.label), (x, y) =>
      series.map(([key, label, color]) => {
        let connect = false;
        const path = [];
        const marks = [];
        rows.forEach((row, i) => {
          if (amount(row.sales) <= 0) { connect = false; return; }
          const v = amount(row[key]);
          path.push(`${connect ? 'L' : 'M'}${x(i).toFixed(1)},${y(v).toFixed(1)}`);
          marks.push(`<circle cx="${x(i).toFixed(1)}" cy="${y(v).toFixed(1)}" r="3.4" fill="${color}" stroke="#ffffff" stroke-width="1.3"><title>${esc(`${row.label} · ${label}: ${pct(v)}`)}</title></circle>`);
          connect = true;
        });
        return `<path d="${path.join(' ')}" fill="none" stroke="${color}" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>${marks.join('')}`;
      }).join(''), 'Monthly gross and net profit margin percentages', pct);
    const legend = `<div class="report-chart-legend">${series.map(([, label, color]) => `<span><i style="background:${color}"></i>${esc(label)}</span>`).join('')}</div>`;
    return chartCard('Profit margin trends (%)', body + legend + financeDataTable(
      ['Month', 'Gross margin %', 'Net margin (PBT) %'],
      rows.map(r => [r.label, amount(r.sales) > 0 ? pct(r.grossMarginPct) : '—', amount(r.sales) > 0 ? pct(r.netMarginPct) : '—'])),
      'Tracks gross profitability vs before-tax net margin across months with positive sales.', true, period);
  }

  const donutPalette = ['#08776e', '#254a61', '#bd842f', '#505ca1', '#af485c', '#138443', '#64748b'];

  function donutChartCard(title, rawItems, caption, centerLabel, period) {
    const exactRows = (rawItems || []).map(row => ({ label: String(row.label || 'Other'), value: amount(row.value) })).filter(row => Math.abs(row.value) > 0.005);
    if (exactRows.some(row => row.value < 0)) {
      return horizontalMetricCard(title, exactRows, caption, period);
    }
    const ranked = exactRows.filter(row => row.value > 0).sort((a, b) => b.value - a.value);
    const slices = ranked.length <= 7 ? ranked : [...ranked.slice(0, 6), { label: 'Remaining categories', value: ranked.slice(6).reduce((sum, row) => sum + row.value, 0) }];
    const items = slices.map((row, idx) => ({
      label: String(row.label || 'Other'),
      value: Math.max(0, amount(row.value)),
      color: donutPalette[idx % donutPalette.length]
    })).filter(row => row.value > 0.005);
    const total = items.reduce((s, r) => s + r.value, 0);
    if (!items.length || total <= 0) return '';

    const cx = 90, cy = 90, radius = 64, strokeWidth = 26;
    const circumference = 2 * Math.PI * radius;
    let offset = 0;
    const arcs = items.map(row => {
      const share = row.value / total;
      const dash = share * circumference;
      const circle = `<circle cx="${cx}" cy="${cy}" r="${radius}" fill="none" stroke="${row.color}" stroke-width="${strokeWidth}" stroke-dasharray="${dash.toFixed(2)} ${circumference.toFixed(2)}" stroke-dashoffset="${(-offset).toFixed(2)}" transform="rotate(-90 ${cx} ${cy})"><title>${esc(`${row.label}: ${money(row.value)} (${(share * 100).toFixed(1)}%)`)}</title></circle>`;
      offset += dash;
      return circle;
    }).join('');

    const svg = `<svg viewBox="0 0 180 180" class="bc-donut-svg" role="img" aria-label="${esc(title)}">
      <circle cx="${cx}" cy="${cy}" r="${radius}" fill="none" stroke="#e2e8f0" stroke-width="${strokeWidth}"/>
      ${arcs}
      <text x="${cx}" y="${cy - 4}" text-anchor="middle" fill="#526a77" font-size="10.5" font-weight="700">${esc(centerLabel)}</text>
      <text x="${cx}" y="${cy + 14}" text-anchor="middle" fill="#254a61" font-size="13" font-weight="800">${esc(axisMoney(total))}</text>
    </svg>`;

    const legend = `<div class="report-chart-legend bc-donut-legend">${items.map(row => {
      const pct = (row.value * 100 / total).toFixed(1);
      return `<span><i style="background:${row.color}"></i>${esc(row.label)} <b>${money(row.value)} (${pct}%)</b></span>`;
    }).join('')}</div>`;

    return chartCard(title, `<div class="bc-donut-wrap">${svg}${legend}</div>` + financeDataTable(
      ['Component', 'Amount', 'Share'],
      exactRows.map(row => [row.label, money(row.value), row.value > 0 ? `${(row.value * 100 / total).toFixed(1)}%` : '—'])),
      caption, false, period);
  }

  function horizontalMetricCard(title, rawItems, caption, period, extraBadgeHtml = '') {
    const rows = (rawItems || []).map(row => ({ label: String(row.label || ''), value: amount(row.value) }))
      .filter(row => Math.abs(row.value) >= 0.005);
    if (!rows.length) return '';
    const max = rows.reduce((largest, row) => Math.max(largest, Math.abs(row.value)), 0);
    const rowHeight = 46;
    const plotted = rows.length <= 10 ? rows : [...rows].sort((a, b) => Math.abs(b.value) - Math.abs(a.value)).slice(0, 10);
    const svgHeight = plotted.length * rowHeight + 8;
    const body = plotted.map((row, idx) => {
      const y = idx * rowHeight + 18;
      const barW = (Math.abs(row.value) / max) * 520;
      const color = row.value < 0 ? chartColors.red : chartColors.teal;
      return `<g><title>${esc(`${row.label}: ${money(row.value)}`)}</title>
        <text x="12" y="${y}">${esc(row.label)}</text>
        <text x="532" y="${y}" text-anchor="end" font-weight="700">${esc(money(row.value))}</text>
        <rect x="12" y="${y + 7}" width="520" height="9" rx="4.5" fill="#e8f0f1"/>
        <rect x="12" y="${y + 7}" width="${barW.toFixed(1)}" height="9" rx="4.5" fill="${color}"/></g>`;
    }).join('');
    const svg = `<div class="finance-chart-plot finance-rank-plot"><svg viewBox="0 0 544 ${svgHeight}" role="img" aria-label="${esc(title)}">${body}</svg></div>`;
    const legend = `<div class="report-chart-legend"><span><i style="background:${chartColors.teal}"></i>Positive balance</span>${rows.some(r => r.value < 0) ? `<span><i style="background:${chartColors.red}"></i>Negative / shortfall</span>` : ''}</div>`;
    return chartCard(title, svg + extraBadgeHtml + legend + financeDataTable(['Metric', 'Amount'], rows.map(r => [r.label, money(r.value)])), rows.length > plotted.length ? caption + ' The chart shows the 10 largest amounts. The table lists every entry.' : caption, false, period);
  }

  function gstOverviewChartCard(gstBars, gstByHead, period) {
    const rows = (gstBars || []).map(r => ({ label: String(r.label || ''), value: amount(r.value), tone: r.tone || 'info' }))
      .filter(r => Math.abs(r.value) >= 0.005);
    const heads = (gstByHead || []).filter(h => Math.abs(amount(h.value)) >= 0.005);
    if (!rows.length && !heads.length) return '';
    const headStrip = heads.length ? `<div class="bc-cashflow-summary">${heads.map(h =>
      `<span class="bc-cf-chip ${amount(h.value) > 0 ? 'out' : 'bal'}">${esc(h.label)} Payable <b>${money(amount(h.value))}</b></span>`).join('')}</div>` : '';
    return horizontalMetricCard('GST output, ITC & tax payable', rows, 'Output GST liability compared with input tax credit, paid challans, and remaining balance.', period, headStrip);
  }


  function expenseMix(pnl) {
    const categories = new Map();
    for (const row of pnl.expenseBreakdown || []) {
      const label = String(row.name || 'Other operating expenses');
      if (label.trim().toLowerCase() !== 'round off') categories.set(label, (categories.get(label) || 0) + amount(row.amount));
    }
    const categorized = [...categories.values()].reduce((total, value) => total + value, 0);
    const uncategorized = amount(pnl.operatingExpenses) - categorized;
    return [
      { label: 'Cost of goods sold', value: pnl.cogs },
      ...Array.from(categories, ([label, value]) => ({ label, value })),
      { label: 'Unallocated operating expenses', value: uncategorized },
      { label: 'Depreciation', value: pnl.depreciation },
      { label: 'Business losses and ITC reversals', value: pnl.losses },
      { label: 'Estimated income tax', value: window.serverIncomeTax?.grossTax }
    ];
  }

  function earningsSources(pnl) {
    if (pnl.customerMsmeInterestIncome != null || pnl.otherInterestIncome != null) {
      return [
        { label: 'Taxable sales', value: pnl.turnover },
        { label: 'Customer MSME interest income', value: pnl.customerMsmeInterestIncome },
        { label: 'Other interest income', value: pnl.otherInterestIncome },
        { label: 'Other business & misc income', value: amount(pnl.otherBusinessIncome) + amount(pnl.otherRecognizedIncome) }
      ];
    }
    return [
      { label: 'Taxable sales', value: pnl.turnover },
      { label: 'Other business income', value: pnl.otherIncome }
    ];
  }

  let lastPnlBarSignature = '';
  let lastVisualSectionKey = '';
  let lastVisualSectionHtml = '';

  function renderVisualAnalyticsSection(range, profitOnly = false) {
    const pnl = window.serverPnl;
    if (!pnl) return '';
    const period = range.label;
    const rev = String(window.serverPnlRevision || pnl.startDate || '') + '|' + String(pnl.endDate || '');
    const taxKey = `${window.serverIncomeTax?.grossTax ?? ''}|${window.serverIncomeTax?.netPayable ?? ''}`;
    const themeKey = document.documentElement.dataset.theme || '';
    const langKey = (typeof BillCraftLanguage?.getLanguage === 'function' ? BillCraftLanguage.getLanguage() : '') || '';
    const sig = [getActiveFY(), period, profitOnly ? '1' : '0', pnl.turnover, pnl.cogs, pnl.totalExpenses, pnl.netProfit, taxKey, rev, themeKey, langKey].join('::');
    if (sig === lastVisualSectionKey && lastVisualSectionHtml) return lastVisualSectionHtml;
    const chart = pnl.chartData || {};
    const charts = [
      monthlyPerformance(pnl.monthlyTrend || [], period),
      monthlyMarginTrend(pnl.monthlyTrend || [], period),
      profitBridge(pnl, window.serverIncomeTax, period),
      donutChartCard('Total expenses by category', expenseMix(pnl), 'Includes cost of goods sold, operating expenses, depreciation, losses and estimated tax. Negative adjustments are shown with signed amounts.', 'Expense total', period),
      donutChartCard('Earnings by source', earningsSources(pnl), 'Shows where revenue came from. Profit margins appear in the margin trend chart.', 'Revenue', period),
      amount(pnl.turnover) > 0 && amount(pnl.grossProfit) >= 0 && amount(pnl.grossProfit) <= amount(pnl.turnover)
        ? donutChartCard('Gross profit margin', [{ label: 'Gross profit', value: pnl.grossProfit }, { label: 'Cost of goods sold', value: amount(pnl.turnover) - amount(pnl.grossProfit) }], 'Gross profit and cost of goods sold as shares of taxable sales.', 'Taxable sales', period)
        : horizontalMetricCard('Gross profit margin', [
          { label: 'Taxable sales', value: pnl.turnover },
          { label: 'Cost of goods sold', value: pnl.cogs },
          { label: 'Gross profit / loss', value: pnl.grossProfit }
        ], 'Shows the signed amounts when the gross margin cannot be represented as shares of sales.', period),
      profitOnly ? '' : donutChartCard('Fixed assets by category', chart.fixedAssetMix, 'Current net book value after accumulated depreciation, grouped by asset category.', 'Net book value', chart.fixedAssetsAsOf ? getActiveFY() + ' · As of ' + chart.fixedAssetsAsOf : getActiveFY()),
      profitOnly ? '' : donutChartCard('Asset & liquidity composition', chart.assetMix || [], 'Current mix of cash, bank/UPI, receivables, inventory, ITC, and fixed assets.', 'Total Assets', period),
      profitOnly ? '' : horizontalMetricCard('Working capital position', chart.workingCapital || [], 'Cash & bank liquidity compared against trade receivables, payables, and inventory.', period),
      profitOnly ? '' : gstOverviewChartCard(chart.gstBars || [], chart.gstByHead || [], period),
      expenseChart(pnl.expenseBreakdown || [], period)
    ].filter(Boolean);
    lastVisualSectionKey = sig;
    lastVisualSectionHtml = `<section class="report-visual-section"><div class="report-section-heading"><h2>${profitOnly ? 'Profit drivers' : 'Performance charts'}</h2></div>
      ${charts.length ? `<div class="report-charts-grid">${charts.join('')}</div>` : '<div class="empty">There is too little activity to compare for this period. See the statement for exact amounts.</div>'}</section>`;
    return lastVisualSectionHtml;
  }

  const pnlBarPrevScales = new Map();
  let pnlBarAnimRaf = 0;
  let pnlBarUiBound = false;

  const pnlTr = text => (typeof BillCraftLanguage?.text === 'function' ? BillCraftLanguage.text(text) : text);

  function roundedPnlBarPath(x, yZero, yVal, width, radius = 9) {
    if (yVal <= yZero) {
      const h = yZero - yVal;
      if (h < 1.2) return `M ${x.toFixed(2)} ${(yZero - 3).toFixed(2)} a 1.5 1.5 0 0 1 1.5 -1.5 h ${(width - 3).toFixed(2)} a 1.5 1.5 0 0 1 1.5 1.5 v 3 h ${(-width).toFixed(2)} Z`;
      const r = Math.min(radius, width / 2, h);
      return `M ${x.toFixed(2)} ${yZero.toFixed(2)} L ${x.toFixed(2)} ${(yVal + r).toFixed(2)} Q ${x.toFixed(2)} ${yVal.toFixed(2)} ${(x + r).toFixed(2)} ${yVal.toFixed(2)} L ${(x + width - r).toFixed(2)} ${yVal.toFixed(2)} Q ${(x + width).toFixed(2)} ${yVal.toFixed(2)} ${(x + width).toFixed(2)} ${(yVal + r).toFixed(2)} L ${(x + width).toFixed(2)} ${yZero.toFixed(2)} Z`;
    }
    const h = yVal - yZero;
    const r = Math.min(radius, width / 2, h);
    return `M ${x.toFixed(2)} ${yZero.toFixed(2)} L ${(x + width).toFixed(2)} ${yZero.toFixed(2)} L ${(x + width).toFixed(2)} ${(yVal - r).toFixed(2)} Q ${(x + width).toFixed(2)} ${yVal.toFixed(2)} ${(x + width - r).toFixed(2)} ${yVal.toFixed(2)} L ${(x + r).toFixed(2)} ${yVal.toFixed(2)} Q ${x.toFixed(2)} ${yVal.toFixed(2)} ${x.toFixed(2)} ${(yVal - r).toFixed(2)} Z`;
  }

  function buildPnlOverviewBarsData(pnl) {
    const serverBars = Array.isArray(pnl?.chartData?.pnlOverviewBars) ? pnl.chartData.pnlOverviewBars : [];
    const byKey = new Map(serverBars.map(row => [String(row?.key || ''), row]));
    const fallbackRaw = {
      sales: pnl?.turnover,
      cogs: pnl?.cogs,
      grossProfit: pnl?.grossProfit,
      totalExpenses: pnl?.totalExpenses ?? pnl?.expenses,
      pbt: pnl?.netProfit,
      totalMargin: pnl?.itemSalesMargin,
      totalTax: pnl?.chartData?.totalTaxCombined
    };
    const specs = [
      { key: 'sales', shortLabel: 'Sales', fullLabel: 'Sales', top: '#b8e0c9', mid: '#84c1a3', bottom: '#589d81', accent: '#b8e0c9' },
      { key: 'cogs', shortLabel: 'COGS', fullLabel: 'Cost of Goods Sold', top: '#ffd09b', mid: '#fb923c', bottom: '#ea580c', accent: '#ffbe80' },
      { key: 'grossProfit', shortLabel: 'Gross Profit', fullLabel: 'Gross Profit', top: '#7dd3fc', mid: '#38bdf8', bottom: '#0284c7', accent: '#7dd3fc' },
      { key: 'totalExpenses', shortLabel: 'Expenses', fullLabel: 'Total Expenses', top: '#fda4af', mid: '#fb7185', bottom: '#e11d48', accent: '#fda4af' },
      { key: 'pbt', shortLabel: 'PBT', fullLabel: 'Profit Before Tax (PBT)', top: '#a5b4fc', mid: '#818cf8', bottom: '#4f46e5', accent: '#a5b4fc' },
      { key: 'totalMargin', shortLabel: 'Item Margin', fullLabel: 'Total Margin (Item Sales)', top: '#fde68a', mid: '#fbbf24', bottom: '#d97706', accent: '#fde68a' },
      { key: 'totalTax', shortLabel: 'Tax Payable', fullLabel: 'Total Tax Payable (GST + Income Tax)', top: '#d8b4fe', mid: '#a855f7', bottom: '#7e22ce', accent: '#d8b4fe' }
    ];
    return specs.map(spec => {
      const entry = byKey.get(spec.key);
      const raw = entry && Object.hasOwn(entry, 'value') ? entry.value : fallbackRaw[spec.key];
      const available = raw !== null && raw !== undefined && raw !== '' && Number.isFinite(Number(raw));
      return {
        ...spec,
        shortLabel: pnlTr(spec.shortLabel),
        fullLabel: pnlTr(spec.fullLabel),
        value: available ? Number(raw) : null
      };
    });
  }

  function hidePnlBarTooltip(card) {
    if (!card) return;
    const tip = card.querySelector('.bc-pnl-tooltip');
    if (tip) {
      tip.hidden = true;
      delete tip.dataset.pinned;
    }
    card.querySelectorAll('.bc-pnl-bar-group.is-active').forEach(g => g.classList.remove('is-active'));
  }

  function showPnlBarTooltip(hitEl, pinTouch = false) {
    const plot = hitEl.closest('.bc-pnl-bar-plot');
    const card = hitEl.closest('.bc-pnl-bar-card');
    const tip = plot?.querySelector('.bc-pnl-tooltip');
    if (!plot || !card || !tip) return;

    card.querySelectorAll('.bc-pnl-bar-group.is-active').forEach(g => g.classList.remove('is-active'));
    hitEl.closest('.bc-pnl-bar-group')?.classList.add('is-active');

    const label = hitEl.dataset.label || '';
    const amountText = hitEl.dataset.amount || 'N/A';
    const noteText = hitEl.dataset.note || '';
    const accent = hitEl.dataset.accent || '#ffbe80';
    tip.innerHTML = `<div class="bc-pnl-tip-label"><i class="bc-pnl-tip-dot" style="background:${esc(accent)}"></i>${esc(label)}</div><div class="bc-pnl-tip-val" style="color:${esc(accent)}">${esc(amountText)}</div>${noteText ? `<div class="bc-pnl-tip-note">${esc(noteText)}</div>` : ''}`;
    tip.hidden = false;
    if (pinTouch) tip.dataset.pinned = 'true';
    else delete tip.dataset.pinned;

    const plotRect = plot.getBoundingClientRect();
    const hitRect = hitEl.getBoundingClientRect();
    const tipRect = tip.getBoundingClientRect();
    const centerX = hitRect.left - plotRect.left + hitRect.width / 2 + plot.scrollLeft;
    const rawTop = hitRect.top - plotRect.top;
    const clampedX = Math.max(8, Math.min(plot.scrollWidth - tipRect.width - 8, centerX - tipRect.width / 2));
    const preferredTop = Math.max(6, Math.min(plotRect.height - tipRect.height - 6, rawTop + 8));
    tip.style.left = `${clampedX.toFixed(1)}px`;
    tip.style.top = `${preferredTop.toFixed(1)}px`;
  }

  function bindPnlBarInteractionsOnce() {
    if (pnlBarUiBound) return;
    pnlBarUiBound = true;
    document.addEventListener('pointerover', e => {
      if (e.pointerType === 'touch') return;
      const hit = e.target.closest?.('.bc-pnl-bar-hit');
      if (hit) showPnlBarTooltip(hit, false);
    }, { passive: true });
    document.addEventListener('pointerout', e => {
      if (e.pointerType === 'touch') return;
      const hit = e.target.closest?.('.bc-pnl-bar-hit');
      if (!hit) return;
      const card = hit.closest('.bc-pnl-bar-card');
      const tip = card?.querySelector('.bc-pnl-tooltip');
      if (tip?.dataset.pinned === 'true') return;
      const nextHit = e.relatedTarget?.closest?.('.bc-pnl-bar-hit');
      if (!nextHit || nextHit.closest('.bc-pnl-bar-card') !== card) hidePnlBarTooltip(card);
    }, { passive: true });
    document.addEventListener('pointerdown', e => {
      const hit = e.target.closest?.('.bc-pnl-bar-hit');
      if (hit) {
        const card = hit.closest('.bc-pnl-bar-card');
        const tip = card?.querySelector('.bc-pnl-tooltip');
        const wasActive = hit.closest('.bc-pnl-bar-group')?.classList.contains('is-active') && tip?.dataset.pinned === 'true';
        if (wasActive && e.pointerType === 'touch') hidePnlBarTooltip(card);
        else showPnlBarTooltip(hit, e.pointerType === 'touch');
        return;
      }
      document.querySelectorAll('.bc-pnl-bar-card').forEach(card => hidePnlBarTooltip(card));
    }, { passive: true });
    document.addEventListener('focusin', e => {
      const hit = e.target.closest?.('.bc-pnl-bar-hit');
      if (hit) showPnlBarTooltip(hit, false);
    });
    document.addEventListener('focusout', e => {
      const hit = e.target.closest?.('.bc-pnl-bar-hit');
      if (!hit) return;
      const card = hit.closest('.bc-pnl-bar-card');
      if (!card?.contains(e.relatedTarget)) hidePnlBarTooltip(card);
    });
  }

  function animatePnlOverviewBars() {
    if (typeof page !== 'undefined' && page !== 'reports') return;
    const card = document.querySelector('.bc-pnl-bar-card');
    if (!card) return;
    const cardSig = String(card.dataset.chartSig || '');
    if (cardSig && cardSig === lastPnlBarSignature) {
      card.querySelectorAll('.bc-pnl-bar-scale').forEach(node => { node.style.transform = 'scaleY(1)'; });
      return;
    }
    lastPnlBarSignature = cardSig;
    if (pnlBarAnimRaf) {
      cancelAnimationFrame(pnlBarAnimRaf);
      pnlBarAnimRaf = 0;
    }
    const barNodes = card.querySelectorAll('.bc-pnl-bar-scale');
    if (!barNodes.length) return;
    pnlBarAnimRaf = requestAnimationFrame(() => {
      barNodes.forEach(node => {
        node.style.transform = 'scaleY(1)';
      });
      pnlBarAnimRaf = 0;
    });
  }

  let lastOverviewBarHtml = '';
  let lastOverviewBarHtmlSig = '';

  function renderPnlOverviewBarChart(range) {
    if (typeof page !== 'undefined' && page !== 'reports') return '';
    const pnl = window.serverPnl;
    if (!pnl) return '';
    bindPnlBarInteractionsOnce();

    const bars = buildPnlOverviewBarsData(pnl);
    const themeKey = document.documentElement.dataset.theme || '';
    const langKey = (typeof BillCraftLanguage?.getLanguage === 'function' ? BillCraftLanguage.getLanguage() : '') || '';
    const taxUnavailableNote = window.serverIncomeTax?.rateConfigured === false ? pnlTr('Income tax rate not configured') : '';
    const sig = [
      getActiveFY(), range?.label || '', themeKey, langKey, taxUnavailableNote,
      bars.map(b => `${b.key}:${b.value}`).join('|')
    ].join('::');
    if (sig === lastOverviewBarHtmlSig && lastOverviewBarHtml) return lastOverviewBarHtml;

    const finiteValues = bars.filter(b => b.value !== null).map(b => b.value);
    const allZero = !finiteValues.length || finiteValues.every(v => Math.abs(v) < 0.005);
    const axis = allZero ? { min: 0, max: 1000, ticks: [0, 250, 500, 750, 1000] } : financeChartAxis(finiteValues);

    const width = 820, height = 320, left = 84, right = 796, top = 26, bottom = 250;
    const y = val => bottom - ((val - axis.min) * (bottom - top)) / ((axis.max - axis.min) || 1);
    const yZero = y(Math.max(axis.min, Math.min(axis.max, 0)));
    const slot = (right - left) / bars.length;
    const barW = Math.min(54, Math.max(30, slot * 0.56));
    const naText = pnlTr('N/A');

    const gridSvg = axis.ticks.map(tick => {
      const py = y(tick);
      const isZero = Math.abs(tick) < 1e-6;
      const tickLabel = isZero ? '0' : axisMoney(tick);
      return `<g class="bc-pnl-grid-row">
        <line x1="${left}" x2="${right}" y1="${py.toFixed(2)}" y2="${py.toFixed(2)}" class="${isZero ? 'bc-pnl-zero-line' : 'bc-pnl-grid-line'}"/>
        <text x="${left - 10}" y="${(py + 4).toFixed(2)}" text-anchor="end" class="bc-pnl-axis-text">${esc(tickLabel)}</text>
      </g>`;
    }).join('');

    const barsSvg = bars.map((bar, index) => {
      const cx = left + slot * (index + 0.5);
      const bx = cx - barW / 2;
      const isTaxOrMargin = bar.key === 'totalMargin' || bar.key === 'totalTax';
      const noteText = bar.value === null && isTaxOrMargin ? taxUnavailableNote : '';
      const formattedVal = bar.value === null ? naText : money(bar.value);
      const ariaLabel = `${bar.fullLabel}: ${formattedVal}`;

      let shapeSvg = '';
      if (bar.value === null) {
        const naH = Math.min(34, Math.max(22, yZero - top - 8));
        const naY = yZero - naH;
        shapeSvg = `<rect x="${bx.toFixed(2)}" y="${naY.toFixed(2)}" width="${barW.toFixed(2)}" height="${naH.toFixed(2)}" rx="8" class="bc-pnl-bar-na"/>
          <text x="${cx.toFixed(2)}" y="${(naY + naH / 2 + 4).toFixed(2)}" text-anchor="middle" class="bc-pnl-na-text">${esc(naText)}</text>`;
        pnlBarPrevScales.set(bar.key, 0);
      } else {
        const valY = y(bar.value);
        const signedH = yZero - valY;
        const prevH = pnlBarPrevScales.get(bar.key);
        let fromScale = 0;
        if (typeof prevH === 'number' && Math.abs(signedH) > 1 && prevH * signedH > 0) {
          fromScale = Math.max(0.05, Math.min(2.2, prevH / signedH));
        }
        pnlBarPrevScales.set(bar.key, signedH);

        const barPath = roundedPnlBarPath(bx, yZero, valY, barW, 9);
        const fillUrl = bar.value < 0 ? 'url(#bcPnlNegGrad)' : `url(#bcPnlGrad_${bar.key})`;
        shapeSvg = `<g transform="translate(0,${yZero.toFixed(2)})">
          <g class="bc-pnl-bar-scale" data-bar-key="${esc(bar.key)}" style="transform:scaleY(${fromScale.toFixed(3)})">
            <g transform="translate(0,${(-yZero).toFixed(2)})">
              <path d="${barPath}" fill="${fillUrl}" class="bc-pnl-bar-shape ${bar.value < 0 ? 'is-negative' : ''}"/>
            </g>
          </g>
        </g>`;
      }

      return `<g class="bc-pnl-bar-group">
        ${shapeSvg}
        <text x="${cx.toFixed(2)}" y="${(bottom + 24).toFixed(2)}" text-anchor="middle" class="bc-pnl-x-label">${esc(bar.shortLabel)}</text>
        <rect x="${(cx - slot * 0.45).toFixed(2)}" y="${top}" width="${(slot * 0.9).toFixed(2)}" height="${(bottom - top).toFixed(2)}" rx="8"
          fill="transparent" tabindex="0" role="button" aria-label="${esc(ariaLabel)}"
          class="bc-pnl-bar-hit" data-label="${esc(bar.fullLabel)}" data-amount="${esc(formattedVal)}" data-note="${esc(noteText)}" data-accent="${esc(bar.value !== null && bar.value < 0 ? '#fca5a5' : bar.accent)}">
          <title>${esc(ariaLabel)}</title>
        </rect>
      </g>`;
    }).join('');

    const barGradientsSvg = bars.map(bar => `
      <linearGradient id="bcPnlGrad_${esc(bar.key)}" x1="0" y1="0" x2="0" y2="1">
        <stop offset="0%" stop-color="${bar.top}"/>
        <stop offset="55%" stop-color="${bar.mid}"/>
        <stop offset="100%" stop-color="${bar.bottom}"/>
      </linearGradient>`).join('');

    const svg = `<svg viewBox="0 0 ${width} ${height}" class="bc-pnl-bar-svg" role="img" aria-label="${esc(pnlTr('Profit & Loss financial overview bar chart'))}">
      <defs>
        ${barGradientsSvg}
        <linearGradient id="bcPnlNegGrad" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stop-color="#f87171" class="bc-pnl-neg-top"/>
          <stop offset="100%" stop-color="#dc2626" class="bc-pnl-neg-bottom"/>
        </linearGradient>
      </defs>
      ${gridSvg}
      ${barsSvg}
    </svg>`;

    const tableRows = bars.map(bar => [bar.fullLabel, bar.value === null ? naText : money(bar.value)]);
    const body = `<div class="finance-chart-plot bc-pnl-bar-plot">${svg}<div class="bc-pnl-tooltip" hidden role="status" aria-live="polite"></div></div>`
      + financeDataTable([pnlTr('Metric'), pnlTr('Amount')], tableRows);

    lastOverviewBarHtmlSig = sig;
    lastOverviewBarHtml = `<section class="finance-chart-card report-chart-wide bc-pnl-bar-card" data-chart-sig="${esc(sig)}">
      ${financeChartHeading(pnlTr('Profit & Loss Overview Chart'), range?.label || getActiveFY())}
      <p class="report-chart-caption">${esc(pnlTr('Hover or tap any bar to inspect exact period amounts from the Profit & Loss report.'))}</p>
      ${body}
    </section>`;
    return lastOverviewBarHtml;
  }

  if (typeof window.invalidateServerPnl === 'function' && !window.__bcPnlInvWrapped) {
    const origInvalidatePnl = window.invalidateServerPnl;
    window.invalidateServerPnl = function () {
      lastOverviewBarHtml = '';
      lastOverviewBarHtmlSig = '';
      lastVisualSectionKey = '';
      lastVisualSectionHtml = '';
      lastPnlBarSignature = '';
      pnlBarPrevScales.clear();
      return origInvalidatePnl.apply(this, arguments);
    };
    window.__bcPnlInvWrapped = true;
  }

  if (typeof window.render === 'function' && !window.__bcPnlRenderWrapped) {
    const origGlobalRender = window.render;
    window.render = function () {
      const result = origGlobalRender.apply(this, arguments);
      if (typeof page !== 'undefined' && page === 'reports') animatePnlOverviewBars();
      return result;
    };
    window.__bcPnlRenderWrapped = true;
  }

  const origReportsPage = window.reportsPage;
  window.reportsPage = function () {
    let html = origReportsPage();
    const range = getReportDateRange(reportFilterPeriod, getActiveFY());
    if (html.includes('<!-- REPORT_PNL_BAR_CHART_SLOT -->')) {
      html = html.replace('<!-- REPORT_PNL_BAR_CHART_SLOT -->', () => renderPnlOverviewBarChart(range));
    }
    if (html.includes('<!-- REPORT_CHARTS_SLOT -->')) {
      html = html.replace('<!-- REPORT_CHARTS_SLOT -->', () => renderVisualAnalyticsSection(range));
    }
    return html;
  };

  const origProfitPage = window.profitPage;
  window.profitPage = function () {
    const html = origProfitPage();
    return html.replace('<!-- PROFIT_CHARTS_SLOT -->', () => renderVisualAnalyticsSection(getReportDateRange('fy', getActiveFY()), true))
      .replace('<!-- PROFIT_BRIDGE_SLOT -->', () => profitBridge(window.serverPnl, window.serverIncomeTax));
  };

  /* =========================================================================
     3. INDIAN COMPANY & STATUTORY COMPLIANCE HUB (NEW TAB: 'compliance')
     Covers:
     - GSTR-1 Return Filing Register (B2B, B2CL, B2CS) & CSV Export (Rule 59)
     - Mandatory HSN / SAC Summary (GSTR-1 Table 12 / Rule 46) & CSV Export
     - E-Way Bill Monitor (> Rs.50,000 Rule 138) & Turnover Thresholds
     - TDS / TCS Register (Sec 194C, 194J, 194I, 194Q) & Challan ITNS-281
     - GST Credit / Debit Note Register (Section 34 CGST Act)
     - Indian Company Statutory Due-Date Calendar & Legal Registrations
     ========================================================================= */
  function getDaysBetween(dateStr1, dateStr2 = today()) {
    const d1 = new Date((dateStr1 || today()) + 'T00:00:00Z');
    const d2 = new Date((dateStr2 || today()) + 'T00:00:00Z');
    return Math.max(0, Math.floor((d2 - d1) / 86400000));
  }

  function buildGstr1Data() { return window.serverCompliance?.compliance || null; }

  function buildMsmeAgingList() {
    return getMsmeSupplierPaymentTracker();
  }

  window.exportGstr1Csv = async function () {
    try {
      const response = await databaseRequest('get_gstr1_export', activeFY);
      const g = response?.gstr1;
      if (!response?.ok || !g) throw new Error(response?.error || 'GSTR-1 export could not be prepared by PHP.');
      const rows = [
        ['GSTR-1 RETURN FILING WORKBOOK (RULE 59 CGST)', getActiveFY()],
        ['Company', db.settings?.company?.name || 'Company Name'],
        ['GSTIN', db.settings?.company?.gstin || 'Unregistered'],
        ['Generated On', today()],
        [],
        ['1. B2B INVOICES (REGISTERED BUYERS - TABLE 4A)', 'Invoice No', 'Date', 'Customer Name', 'Customer GSTIN', 'Place of Supply', 'Taxable Value', 'CGST', 'SGST', 'IGST', 'Invoice Total']
      ];
      g.b2b.forEach(i => {
        rows.push(['B2B', i.no, i.date, i.customer, i.gstin, `${i.place} - ${stateName(i.place)}`, i.taxable, i.cgst, i.sgst, i.igst, i.total]);
      });
      rows.push([]);
      rows.push(['2. B2CL INVOICES (INTER-STATE > 2.5 LAKH - TABLE 5A)', 'Invoice No', 'Date', 'Customer Name', 'Place of Supply', 'Taxable Value', 'IGST', 'Invoice Total']);
      g.b2cl.forEach(i => {
        rows.push(['B2CL', i.no, i.date, i.customer, `${i.place} - ${stateName(i.place)}`, i.taxable, i.igst, i.total]);
      });
      rows.push([]);
      rows.push(['3. B2CS SUMMARY (OTHER UNREGISTERED SALES - TABLE 7)', 'Place of Supply', 'Supply Type', 'Invoice Count', 'Taxable Value', 'CGST', 'SGST', 'IGST', 'Total Value']);
      g.b2cs.forEach(b => {
        rows.push(['B2CS', `${b.place} - ${stateName(b.place)}`, b.supplyType, b.count, b.taxable, b.cgst, b.sgst, b.igst, b.total]);
      });
      rows.push([]);
      rows.push(['3A. CDNR CREDIT / DEBIT NOTES (REGISTERED BUYERS - TABLE 9B)', 'Note No', 'Date', 'Customer Name', 'GSTIN', 'Original Invoice', 'Taxable Value', 'CGST', 'SGST', 'IGST', 'Total']);
      (g.cdnr || []).forEach(n => {
        rows.push(['CDNR', n.no, n.date, n.customer, n.gstin, n.origInv, n.taxable, n.cgst, n.sgst, n.igst, n.total]);
      });
      rows.push([]);
      rows.push(['3B. CDNUR CREDIT / DEBIT NOTES (UNREGISTERED / EXPORT - TABLE 9B)', 'Note No', 'Date', 'Customer Name', 'Place of Supply', 'Original Invoice', 'Taxable Value', 'CGST', 'SGST', 'IGST', 'Total']);
      (g.cdnur || []).forEach(n => {
        rows.push(['CDNUR', n.no, n.date, n.customer, `${n.place} - ${stateName(n.place)}`, n.origInv, n.taxable, n.cgst, n.sgst, n.igst, n.total]);
      });
      rows.push([]);
      rows.push(['NET OUTPUT GST', g.netOutputGst || 0]);
      rows.push([]);
      rows.push(['4. HSN / SAC WISE SUMMARY (MANDATORY TABLE 12)', 'HSN/SAC Code', 'Description', 'UQC (Unit)', 'GST Rate %', 'Total Qty', 'Taxable Value', 'CGST', 'SGST', 'IGST', 'Total Value']);
      g.hsnSummary.forEach(h => {
        rows.push(['HSN', h.hsn, h.desc, h.unit, `${h.gstRate}%`, h.qty, h.taxable, h.cgst, h.sgst, h.igst, h.total]);
      });

      const csv = '\uFEFF' + rows.map(r => r.map(balanceSheetCsvCell).join(',')).join('\r\n');
      const fn = `GSTR1_Return_${cleanFyString(getActiveFY())}_${today()}.csv`;
      downloadBlob(csv, fn, 'text/csv;charset=utf-8;');
      msg(`GSTR-1 Return CSV (${fn}) exported!`);
    } catch (error) { msg(error?.message || 'GSTR-1 export failed.', true); }
  };

  window.openTdsModal = function () {
    $('sharedModalHost').innerHTML = `
      <div class="form-popup">
        <div class="popup-card" style="max-width:560px">
          <button class="popup-close" onclick="closePopup('sharedModalHost')">&times;</button>
          <h2>🏛️ Record TDS / TCS Entry (Income Tax Act)</h2>
          <p class="muted">Track TDS deducted on payments (ITNS-281) or TDS credit deducted by customers (Form 26AS / AIS).</p>
          <div class="form">
            <div class="field"><label>Date *</label><input id="tds_date" type="date" value="${today()}"></div>
            <div class="field"><label>Category *</label>
              <select id="tds_kind">
                <option value="payable">TDS Deducted by Us (Payable to Govt - ITNS 281)</option>
                <option value="receivable">TDS Deducted by Client (26AS Tax Credit Receivable)</option>
                <option value="tcs">TCS Collected u/s 206C(1H)</option>
              </select>
            </div>
            <div class="field"><label>Section (Income Tax Act) *</label>
              <select id="tds_sec">
                <option value="194C">Sec 194C - Contractor / Sub-Contractor (1% / 2%)</option>
                <option value="194J">Sec 194J - Professional / Technical Fees (10%)</option>
                <option value="194I">Sec 194I - Rent on Building / Machinery (10% / 2%)</option>
                <option value="194Q">Sec 194Q - Purchase of Goods > ₹50 Lakh (0.1%)</option>
                <option value="194H">Sec 194H - Commission / Brokerage (5%)</option>
                <option value="192">Sec 192 - Salary TDS</option>
                <option value="206C">Sec 206C(1H) - TCS on Sale of Goods</option>
              </select>
            </div>
            <div class="field"><label>Party Name &amp; PAN *</label><input id="tds_party" placeholder="Vendor / Customer Name (PAN)"></div>
            <div class="field"><label>Base Amount Paid/Billed (₹)</label><input id="tds_base" type="number" min="0" step="any" placeholder="e.g. 50000"></div>
            <div class="field"><label>TDS / TCS Amount (₹) *</label><input id="tds_amt" type="number" min="0.01" step="any" placeholder="e.g. 5000"></div>
            <div class="field full"><label>Challan CIN / BSR Code / Status</label><input id="tds_ref" placeholder="e.g. Paid via ITNS-281 CIN 12345 or Pending Deposit"></div>
          </div>
          <br><button class="btn primary" onclick="withButtonLoading(this, () => saveTdsEntry())">Save TDS / TCS Record</button>
        </div>
      </div>`;
  };

  window.executeSaveManualTdsRecordRequest = async function (record) {
    const response = await databaseRequest('save_manual_tax_record', activeFY, { record });
    if (!response?.ok || !response.record) throw new Error(response?.error || 'TDS / TCS entry could not be saved.');
    db.tdsEntries = db.tdsEntries || [];
    db.tdsEntries.push(response.record);
    serverDomainCache.clear();
    invalidateServerPnl();
    window.serverTds = null;
    await refreshServerMetrics();
    return response;
  };

  window.saveTdsEntry = async function () {
    try {
      const record = {
        kind: 'tds',
        date: $('tds_date')?.value || today(),
        tdsKind: $('tds_kind')?.value || 'payable',
        section: $('tds_sec')?.value || '194C',
        party: $('tds_party')?.value.trim() || '',
        baseAmount: Number($('tds_base')?.value || 0),
        amount: Number($('tds_amt')?.value || 0),
        ref: $('tds_ref')?.value.trim() || 'Recorded'
      };
      if (!record.party || !Number.isFinite(record.amount) || record.amount <= 0) {
        throw new Error('Enter a valid party and positive TDS/TCS amount.');
      }
      if (typeof confirmYoupiPaymentBeforeSave === 'function') {
        const gate = await confirmYoupiPaymentBeforeSave({
          kind: 'manual_tds_record',
          flowTitle: 'Youpi Pay · TDS / TCS Record',
          flowSubtitle: `Sec ${record.section} · ${record.party}`,
          confirmLabel: '✓ Pay & Save TDS/TCS',
          orderId: `TDS-${record.section}`,
          amount: record.amount,
          payeeName: record.party,
          customer: db.settings?.company?.name || '',
          initialMethod: 'Bank Transfer',
          initialRef: record.ref === 'Recorded' ? '' : record.ref,
          date: record.date,
          modes: ['Bank Transfer', 'UPI', 'Cash', 'Cheque'],
          allowPartial: false,
          note: `TDS_${record.section}_${record.party}`,
          recordPayload: record,
          onExecuteOnline: async payload => {
            if (payload.ref && record.ref === 'Recorded') record.ref = payload.ref;
            return await window.executeSaveManualTdsRecordRequest(record);
          }
        });
        if (gate.status === 'cancelled') return;
        closePopup('sharedModalHost');
        render();
        if (gate.status !== 'queued_offline') msg(gate.result?.message || 'TDS / TCS entry saved.');
        return;
      }
      const response = await window.executeSaveManualTdsRecordRequest(record);
      closePopup('sharedModalHost'); render(); msg(response.message || 'TDS / TCS entry saved.');
    } catch (error) { msg(error?.message || 'TDS / TCS entry could not be saved.', true); }
  };

  window.openCreditNoteModal = function (invoiceNo = '') {
    if (window.currentAccountRole === 'read') {
      msg('You have Read-Only access. You cannot issue credit/debit notes.', true);
      return;
    }
    $('sharedModalHost').innerHTML = `
      <div class="form-popup">
        <div class="popup-card" style="max-width:560px">
          <button class="popup-close" onclick="closePopup('sharedModalHost')">&times;</button>
          <h2>📄 Issue GST Credit / Debit Note (Section 34 CGST)</h2>
          <p class="muted">Mandatory under Section 34 CGST Act for sales returns, post-sale discounts, or rate adjustments.</p>
          <div class="form">
            <div class="field"><label>Note Type *</label>
              <select id="cn_type">
                <option value="Credit Note">Credit Note (Sales Return / Rate Reduction)</option>
                <option value="Debit Note">Debit Note (Tax / Value Enhancement)</option>
              </select>
            </div>
            <div class="field"><label>Note Number *</label><input id="cn_no" value="CN-${String((db.creditNotes?.length || 0) + 1).padStart(3, '0')}"></div>
            <div class="field"><label>Date *</label><input id="cn_date" type="date" value="${today()}"></div>
            <div class="field"><label>Customer Name *</label><input id="cn_cust" placeholder="पहले customer का नाम लिखें" autocomplete="off" oninput="searchCustomerGSTInvoices(this.value)"></div>
            <div class="field"><label>Original Invoice # *</label><select id="cn_inv" onchange="loadCreditNoteInvoiceDetails()"><option value="">पहले customer का नाम लिखें</option></select></div>
            <div class="field full"><label>Returned Product / Invoice Line</label><select id="cn_return_line" onchange="previewCreditNoteReturn()"><option value="">पहले invoice चुनें</option></select></div>
            <div class="field"><label>Return Quantity *</label><input id="cn_return_qty" type="number" min="0.001" step="any" oninput="previewCreditNoteReturn()" placeholder="जितनी units वापस हुईं"></div>
            <div class="field"><label>Taxable Value (₹) *</label><input id="cn_taxable" type="number" min="0.01" step="any"></div>
            <div class="field"><label>GST Rate % *</label><input id="cn_gst" type="number" min="0" max="100" step="0.001"></div>
            <div class="field"><label>Return deduction (%)</label><input id="cn_deduction_pct" type="number" min="0" max="100" step="0.01" value="0" oninput="previewCreditNoteReturn()"></div><div class="field"><label>Refund account</label><select id="cn_refund_method"><option>Bank Transfer</option><option>UPI</option><option>Cheque</option><option>Cash</option></select></div>
            <div class="field full"><small id="cn_invoice_hint" class="muted">Invoice चुनने पर ग्राहक और invoice taxable value PHP से अपने-आप आएँगे। Partial note हो तो taxable value बदलें।</small></div>
            <div class="field"><label>Reason *</label><input id="cn_reason" placeholder="Sales Return / Defective Goods / Post-sale discount"></div>
          </div>
          <br><button class="btn primary" onclick="withButtonLoading(this, () => saveCreditNoteEntry())">Save GST Note</button>
        </div>
      </div>`;
    if (invoiceNo) {
      $('cn_inv').replaceChildren(new Option(invoiceNo, invoiceNo, true, true));
      loadCreditNoteInvoiceDetails();
    }
  };

  let creditNoteInvoiceSearchSequence = 0;
  let creditNoteInvoiceSearchTimer = null;
  window.searchCustomerGSTInvoices = function (customer) {
    clearTimeout(creditNoteInvoiceSearchTimer); const sequence = ++creditNoteInvoiceSearchSequence; const term = String(customer || '').trim(); const select = $('cn_inv'); if (!select) return;
    if (term.length < 2) { select.innerHTML = '<option value="">पहले customer का नाम लिखें</option>'; return; }
    select.innerHTML = '<option value="">Invoices खोज रहे हैं…</option>';
    creditNoteInvoiceSearchTimer = setTimeout(async () => { try { const response = await databaseRequest('get_customer_invoices', activeFY, { customer: term }); if (sequence !== creditNoteInvoiceSearchSequence || !select.isConnected) return; const rows = response?.invoices || []; select.innerHTML = '<option value="">Invoice चुनें</option>' + rows.map(row => `<option value="${esc(row.no || '')}">${esc(row.no || '')} · ${esc(row.customer || '')} · ${money(row.total || 0)}</option>`).join(''); if (!rows.length) select.innerHTML = '<option value="">इस customer की invoice नहीं मिली</option>'; else if ($('cn_cust')) $('cn_cust').value = rows[0].customer || term; } catch (error) { if (sequence === creditNoteInvoiceSearchSequence) select.innerHTML = `<option value="">${esc(error.message || 'Invoice search नहीं हो सकी')}</option>`; } }, 220);
  };
  window.searchCreditNoteInvoices = function (query) {
    clearTimeout(creditNoteInvoiceSearchTimer);
    const sequence = ++creditNoteInvoiceSearchSequence;
    const host = $('cn_invSuggestions');
    const term = String(query || '').trim();
    if (!host) return;
    if (term.length < 2) { host.classList.add('hidden'); host.innerHTML = ''; return; }
    host.innerHTML = '<div class="customer-suggestion muted">Invoice खोज रहे हैं…</div>';
    host.classList.remove('hidden');
    creditNoteInvoiceSearchTimer = setTimeout(async () => {
      try {
        const response = await databaseRequest('search_gst_note_invoices', activeFY, { query: term });
        if (sequence !== creditNoteInvoiceSearchSequence || !host.isConnected) return;
        const rows = response?.invoices || [];
        host.innerHTML = rows.map(row => `<button type="button" class="customer-suggestion" role="option" data-invoice-no="${esc(row.no || '')}" onclick="withButtonLoading(this, () => selectCreditNoteInvoice(this.dataset.invoiceNo))"><b>${esc(row.no || '')}</b><small>${esc(row.customer || '')} · ${money(row.total || 0)}</small></button>`).join('') || '<div class="customer-suggestion muted">कोई मिलती invoice नहीं मिली।</div>';
      } catch (error) {
        if (sequence === creditNoteInvoiceSearchSequence) host.innerHTML = `<div class="customer-suggestion muted">${esc(error.message || 'Invoice खोज नहीं सके।')}</div>`;
      }
    }, 180);
  };

  window.selectCreditNoteInvoice = async function (invoiceNo) {
    if ($('cn_inv')) $('cn_inv').value = String(invoiceNo || '');
    $('cn_invSuggestions')?.classList.add('hidden');
    await loadCreditNoteInvoiceDetails();
  };

  window.loadCreditNoteInvoiceDetails = async function () {
    const invoiceNo = $('cn_inv')?.value || '';
    const hint = $('cn_invoice_hint');
    if (!invoiceNo) return;
    if (hint) hint.textContent = 'Invoice की जानकारी PHP से लाई जा रही है…';
    try {
      const response = await databaseRequest('get_gst_note_invoice', activeFY, { invoiceNo });
      const invoice = response?.invoice || {};
      if ($('cn_cust')) $('cn_cust').value = invoice.customer || '';
      if ($('cn_taxable')) $('cn_taxable').value = invoice.gstRate == null ? '' : Number(invoice.taxable || 0).toFixed(2);
      if ($('cn_gst')) $('cn_gst').value = invoice.gstRate == null ? '' : String(invoice.gstRate);
      const lineResponse = await databaseRequest('get_gst_note_invoice_lines', activeFY, { invoiceNo }); const lineSelect = $('cn_return_line'); if (lineSelect) { const lines = lineResponse?.lines || []; lineSelect.innerHTML = '<option value="">Product चुनें (return units)</option>' + lines.map(line => `<option value="${Number(line.lineIndex)}" data-remaining="${Number(line.remainingQuantity || 0)}" data-product="${esc(line.productId || '')}">${esc(line.productName || 'Product')} · बाकी ${Number(line.remainingQuantity || 0)} ${esc(line.unit || 'units')} · GST ${Number(line.gstRate || 0)}%</option>`).join(''); }
      if (hint) hint.textContent = `Invoice ${invoice.no || invoiceNo} · ${invoice.isIgst ? 'IGST' : 'CGST + SGST'} · मूल taxable value ${money(invoice.taxable || 0)}${invoice.gstRate == null ? ' · अलग-अलग GST दरें हैं, note की सही दर चुनें' : ''}`;
    } catch (error) {
      if (hint) hint.textContent = error.message || 'Invoice विवरण नहीं मिल सका।';
    }
  };

  window.previewCreditNoteReturn = async function () {
    const invoiceNo = $('cn_inv')?.value || ''; const lineRaw = $('cn_return_line')?.value || ''; const lineIndex = lineRaw === '' ? -1 : Number(lineRaw); const quantity = Number($('cn_return_qty')?.value || 0); const hint = $('cn_invoice_hint'); if (!invoiceNo || lineIndex < 0 || quantity <= 0) return;
    if (hint) hint.textContent = 'Returned units का taxable और GST PHP से calculate हो रहा है…';
    try { const response = await databaseRequest('preview_gst_note_return', activeFY, { invoiceNo, lineIndex, quantity, deductionPercent: Number($('cn_deduction_pct')?.value || 0) }); const preview = response?.preview || {}; if ($('cn_taxable')) $('cn_taxable').value = Number(preview.taxable || 0).toFixed(2); if ($('cn_gst')) $('cn_gst').value = String(preview.gstRate || 0); if (hint) hint.innerHTML = `<b>${esc(preview.productName || 'Product')} · ${Number(preview.quantity || 0)} unit</b> · ${Number(preview.remainingQuantity || 0)} unit तक शेष<br>Taxable ${money(preview.taxable || 0)} · CGST ${money(preview.cgst || 0)} · SGST ${money(preview.sgst || 0)} · IGST ${money(preview.igst || 0)} · कुल ${money(preview.total || 0)}<br>कटौती ${Number(preview.deductionPercent || 0)}%: ${money(preview.deduction || 0)} · <b>Customer को वापस: ${money(preview.refund || 0)}</b>`; } catch (error) { if (hint) hint.textContent = error.message || 'Return units का GST calculate नहीं हो सका।'; }
  };

  window.saveCreditNoteEntry = async function () {
    try {
      const returnLine = $('cn_return_line')?.value || ''; const returnQty = Number($('cn_return_qty')?.value || 0); if ((returnLine !== '' && returnQty <= 0) || (returnQty > 0 && returnLine === '')) throw new Error('Returned product और उसकी quantity चुनें।');
      const response = await databaseRequest('save_manual_tax_record', activeFY, { record: { kind: 'credit_note', type: $('cn_type')?.value || 'Credit Note', no: $('cn_no')?.value.trim() || '', date: $('cn_date')?.value || today(), origInv: $('cn_inv')?.value || '', customer: $('cn_cust')?.value.trim() || '', taxable: $('cn_taxable')?.value || 0, gstRate: $('cn_gst')?.value ?? '', returnLineIndex: $('cn_return_line')?.value ?? '', returnQty: $('cn_return_qty')?.value || 0, deductionPercent: $('cn_deduction_pct')?.value || 0, refundMethod: $('cn_refund_method')?.value || 'Bank Transfer', reason: $('cn_reason')?.value.trim() || '' } });
      db.creditNotes = db.creditNotes || []; db.creditNotes.push(response.record); if (response.refundEntry) await fetchServerDomainPage('bankEntries', 1, 25); if (response.returnMove) await Promise.all([refreshServerMetrics(), fetchServerDomainPage('products', productTablePage, productTablePageSize, productSearchQuery, 'record_id', 'DESC', productFilterLowStock), fetchServerDomainPage('moves', 1, 25)]); closePopup('sharedModalHost'); render(); msg(response.message || 'GST Credit/Debit Note saved.');
    } catch (error) { msg(error.message || 'GST Credit/Debit Note could not be saved.', true); }
  };

  window.compliancePage = function () {
    const fy = getActiveFY();
    const c = db.settings?.company || {};
    if (!window.serverCompliance && !window.serverComplianceError && databaseAuthenticated) fetchServerData('get_compliance_summary', 'serverCompliance', 'compliance', { ewayPage: 1, ewayLimit: 25 });
    const compliance = window.serverCompliance?.compliance;
    if (!compliance) {
      const apiError = window.serverComplianceError || '';
      const retry = `<button class="btn sm primary" onclick="invalidateServerCache('serverCompliance');window.serverComplianceError=null;fetchServerData('get_compliance_summary','serverCompliance','compliance',{ewayPage:1,ewayLimit:25})">Retry PHP API</button>`;
      return head('Indian Company & Statutory Compliance Hub', `PHP compliance summary · ${fy}`) + (apiError ? `<div class="info-callout">India Compliance API error: ${esc(apiError)}<br>${retry}</div>` : loadingPlaceholder('GSTR-1 and HSN compliance summary from PHP'));
    }
    const totalTurnover = Number(compliance.totalTurnover || 0);
    const gstr1 = { b2bCount: compliance.b2bCount, b2cCount: compliance.b2cCount, hsnSummary: compliance.hsnSummary || [], b2cs: compliance.b2cs || [], cdnr: compliance.cdnr || [], cdnur: compliance.cdnur || [], netOutputGst: compliance.netOutputGst || 0 };
    const highValueInvoicePage = { records: compliance.highValueInvoices || [], total: compliance.highValueCount || 0, page: compliance.ewayPage || 1, pageSize: compliance.ewayPageSize || 25, totalPages: compliance.ewayTotalPages || 1, hasPrev: (compliance.ewayPage || 1) > 1, hasNext: (compliance.ewayPage || 1) < (compliance.ewayTotalPages || 1) };
    const missingEwayCount = Number(compliance.missingEwayCount || 0);
    const highValueCount = Number(compliance.highValueCount || 0);
    const recordedEwayBills = Number(compliance.recordedEwayCount || 0);

    window.complianceActiveTab = window.complianceActiveTab === 'msme' ? 'hub' : (window.complianceActiveTab || 'hub');
    if (!window.setComplianceTab) {
      window.setComplianceTab = function (tab) { window.complianceActiveTab = tab; render(); };
    }
    const cTab = window.complianceActiveTab;

    const complianceTabsBar = `
      <div class="bc-tabs-bar" role="tablist" aria-label="India Compliance modules">
        <button type="button" class="bc-tab-btn ${cTab === 'hub' ? 'active' : ''}" onclick="setComplianceTab('hub')">🏛️ Indian Company &amp; Statutory Compliance Hub</button>
        <button type="button" class="bc-tab-btn ${cTab === 'hsn' ? 'active' : ''}" onclick="setComplianceTab('hsn')">📦 GSTR-1 Mandatory HSN / SAC Summary (Table 12 &amp; Rule 46) <span class="bc-tab-badge">${gstr1.hsnSummary.length}</span></button>
        <button type="button" class="bc-tab-btn ${cTab === 'eway' ? 'active' : ''}" onclick="setComplianceTab('eway')">🚚 E-Way Bill Compliance Monitor (Rule 138: Bills &gt; ₹50,000) <span class="bc-tab-badge ${missingEwayCount ? 'alert' : ''}">${missingEwayCount || highValueCount}</span></button>
      </div>`;

    const tabHub = () => `
      <div class="grid stats">
        <div class="stat-card-3d">
          <div class="stat-label">GSTR-1 B2B &amp; B2C Bills</div>
          <div class="stat-val green">${gstr1.b2bCount} B2B · ${gstr1.b2cCount} B2C</div>
          <small class="muted">Rule 59 Return Ready</small>
        </div>
        <div class="stat-card-3d blue">
          <div class="stat-label">HSN / SAC Codes Used</div>
          <div class="stat-val blue">${gstr1.hsnSummary.length} HSNs</div>
          <small class="muted">GSTR-1 Table 12 Mandatory</small>
        </div>
        <div class="stat-card-3d">
          <div class="stat-label">CDNR / CDNUR Notes</div>
          <div class="stat-val">${gstr1.cdnr.length} / ${gstr1.cdnur.length}</div>
          <small class="muted">Net GST ${money(gstr1.netOutputGst)}</small>
        </div>
        <div class="stat-card-3d ${missingEwayCount ? 'red' : ''}">
          <div class="stat-label">E-Way Bill Check (&gt;₹50K)</div>
          <div class="stat-val ${missingEwayCount ? 'red' : 'green'}">${missingEwayCount ? `⚠️ ${missingEwayCount} Missing` : `✅ ${highValueCount} OK`}</div>
          <small class="muted">${recordedEwayBills} E-Way Bills recorded · Rule 138</small>
        </div>
        <div class="stat-card-3d ${Number(compliance.b2bMissingHsnCount || 0) ? 'amber' : 'green'}">
          <div class="stat-label">B2B Mandatory HSN</div>
          <div class="stat-val ${Number(compliance.b2bMissingHsnCount || 0) ? 'red' : 'green'}">${Number(compliance.b2bMissingHsnCount || 0)} Issues</div>
          <small class="muted">Notif. 78/2020 · B2CL ₹1L (Aug 24+)</small>
        </div>
        <div class="stat-card-3d ${Number(compliance.sec269stCount || 0) ? 'red' : 'green'}">
          <div class="stat-label">Sec 269ST Cash (&ge;₹2L)</div>
          <div class="stat-val ${Number(compliance.sec269stCount || 0) ? 'red' : 'green'}">${Number(compliance.sec269stCount || 0)} Alerts</div>
          <small class="muted">100% penalty risk u/s 271DA</small>
        </div>
        <div class="stat-card-3d ${Number(compliance.sec40a3Count || 0) ? 'red' : 'green'}">
          <div class="stat-label">Sec 40A(3) Cash (&gt;₹10K)</div>
          <div class="stat-val">${money(compliance.sec40a3DisallowedTotal || 0)}</div>
          <small class="muted">${Number(compliance.sec40a3Count || 0)} disallowed spend(s)</small>
        </div>
        <div class="stat-card-3d ${compliance.periodLockedThrough ? 'green' : 'blue'}">
          <div class="stat-label">Accounting Period Lock</div>
          <div class="stat-val" style="font-size:15px">${esc(compliance.periodLockedThrough || 'Unlocked')}</div>
          <small class="muted">Enforced across all vouchers</small>
        </div>
      </div>

      ${(Array.isArray(compliance.stateWarnings) && compliance.stateWarnings.length) ? `<div role="alert" class="info-callout" style="background:#fff0ed;border-color:#eab7b3;color:#8b2229">
        <strong>Place-of-supply checks need review</strong>
        <ul style="margin:6px 0 0;padding-left:20px">${compliance.stateWarnings.map(warning => `<li>${esc(warning)}</li>`).join('')}</ul>
      </div>` : ''}

      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
          <h2 style="margin:0">🏢 1. Company Legal Registrations Checklist (Indian Law Mandatory IDs)</h2>
          <button class="btn sm" onclick="go('settings')">⚙ Update in Settings →</button>
        </div>
        <div class="grid" style="grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:12px">
          <div style="padding:14px;border-radius:12px;border:1px solid var(--line);background:#fffaf1">
            <div class="stat-label">GSTIN (CGST Rule 46)</div>
            <div style="font-size:14px;font-weight:800;color:${c.gstin ? '#0d6b62' : '#a82e36'};margin-top:5px">${esc(c.gstin || '⚠️ Not Set (Unregistered)')}</div>
            <small class="muted">Mandatory on all Tax Invoices</small>
          </div>
          <div style="padding:14px;border-radius:12px;border:1px solid var(--line);background:#fffaf1">
            <div class="stat-label">Company PAN (Income Tax Act)</div>
            <div style="font-size:14px;font-weight:800;color:${(c.pan || extractPan(c.gstin)) ? '#0d6b62' : '#a82e36'};margin-top:5px">${esc(c.pan || extractPan(c.gstin) || '⚠️ Not Set')}</div>
            <small class="muted">Mandatory for IT Return &amp; Sec 206AA</small>
          </div>
          <div style="padding:14px;border-radius:12px;border:1px solid var(--line);background:#fffaf1">
            <div class="stat-label">CIN / LLPIN (Companies Act Sec 12)</div>
            <div style="font-size:14px;font-weight:800;color:${c.cin ? '#0d6b62' : '#8a492b'};margin-top:5px">${esc(c.cin || 'Optional (For Pvt Ltd / LLP)')}</div>
            <small class="muted">Sec 12(3)(c): Must print on bills if Company</small>
          </div>
          <div style="padding:14px;border-radius:12px;border:1px solid var(--line);background:#fffaf1">
            <div class="stat-label">MSME Udyam No. (MSMED Act)</div>
            <div style="font-size:14px;font-weight:800;color:${c.udyam ? '#0d6b62' : '#8a492b'};margin-top:5px">${esc(c.udyam || 'Recommended for 45-Day Protection')}</div>
            <small class="muted">Protects your payments u/s 43B(h)</small>
          </div>
          <div style="padding:14px;border-radius:12px;border:1px solid var(--line);background:#fffaf1">
            <div class="stat-label">TAN (Sec 203A Income Tax)</div>
            <div style="font-size:14px;font-weight:800;color:${c.tan ? '#0d6b62' : '#8a492b'};margin-top:5px">${esc(c.tan || 'Required if Deducting TDS')}</div>
            <small class="muted">For filing 24Q / 26Q TDS returns</small>
          </div>
        </div>
      </div>

      <div class="card">
        <h2>📅 भारत में कंपनी के जरूरी नियम और सरकारी रिटर्न कैलेंडर (Indian Statutory Due-Date Guide)</h2>
        <div class="tablewrap">
          <table>
            <thead>
              <tr>
                <th>Compliance / Return Name</th><th>Applicable Law / Section</th><th>Who Must File / Follow</th><th>Statutory Due Date</th><th>Penalty for Delay</th>
              </tr>
            </thead>
            <tbody>
              <tr><td><b>GSTR-1 (Outward Supplies Return)</b></td><td>Section 37 &amp; Rule 59 CGST Act</td><td>All Regular GST Registered Businesses</td><td><b>हर महीने की 11 तारीख</b> (13th for QRMP)</td><td>₹50/day (₹20/day Nil)</td></tr>
              <tr><td><b>GSTR-3B (Summary Tax &amp; ITC Return)</b></td><td>Section 39 &amp; Rule 61 CGST Act</td><td>All Regular GST Registered Businesses</td><td><b>हर महीने की 20 तारीख</b></td><td>₹50/day + 18% p.a. Interest u/s 50</td></tr>
              <tr><td><b>TDS Deposit (Challan ITNS-281)</b></td><td>Section 194C / 194J / 194I / 194Q</td><td>Businesses deducting TDS on Rent/Contract/Fees</td><td><b>हर महीने की 7 तारीख</b> (30 Apr for March)</td><td>1.5% per month Interest u/s 201(1A)</td></tr>
              <tr><td><b>PF &amp; ESIC Monthly Contribution</b></td><td>EPF Act (≥20 staff) &amp; ESIC Act (≥10 staff)</td><td>Companies with eligible employees</td><td><b>हर महीने की 15 तारीख</b></td><td>12% Interest + 5% to 25% Damages</td></tr>
              <tr><td><b>Advance Income Tax (ITNS-280)</b></td><td>Section 208 Income Tax Act (Tax ≥ ₹10,000)</td><td>All Companies &amp; Businesses</td><td><b>15 Jun (15%), 15 Sep (45%), 15 Dec (75%), 15 Mar (100%)</b></td><td>1% per month Interest u/s 234B &amp; 234C</td></tr>
              <tr><td><b>E-Way Bill Generation</b></td><td>Rule 138 CGST Rules, 2017</td><td>Movement of goods where Invoice Value &gt; ₹50,000</td><td><b>माल डिस्पैच करने से पहले</b></td><td>200% of tax amount penalty u/s 129</td></tr>
              <tr><td><b>E-Invoicing (IRN &amp; QR Code)</b></td><td>Rule 48(4) CGST Rules</td><td>Aggregate Turnover &gt; ₹5 Crore (Your current: ${money(totalTurnover)})</td><td><b>Real-time at invoice generation</b></td><td>100% of tax due or ₹10,000 per invoice</td></tr>
              <tr><td><b>Books Preservation Period</b></td><td>Sec 36 CGST Act &amp; Sec 128 Companies Act</td><td>Every Registered Business / Company</td><td><b>कम से कम 6 से 8 साल तक रिकॉर्ड सुरक्षित रखें</b></td><td>SQLite backup हर महीने सुरक्षित रखें</td></tr>
            </tbody>
          </table>
        </div>
      </div>`;

    const tabHsn = () => `
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
          <div>
            <h2 style="margin:0">📦 GSTR-1 Mandatory HSN / SAC Summary (Table 12 &amp; Rule 46)</h2>
            <p class="muted" style="margin:3px 0 0">भारत में GST नियम के अनुसार हर महीने GSTR-1 में HSN/SAC कोड के साथ कुल मात्रा (Qty) और टैक्स का ब्योरा देना अनिवार्य है।</p>
          </div>
          <button class="btn primary sm" onclick="withButtonLoading(this, () => exportGstr1Csv())">📥 Download GSTR-1 + HSN CSV</button>
        </div>
        <div class="tablewrap">
          <table data-auto-pager="true" aria-label="GSTR-1 HSN / SAC Summary">
            <thead>
              <tr>
                <th>HSN / SAC Code</th><th>Description</th><th>UQC (Unit)</th><th class="num">GST %</th>
                <th class="num">Total Qty Sold</th><th class="num">Taxable Value (₹)</th>
                <th class="num">CGST (₹)</th><th class="num">SGST (₹)</th><th class="num">IGST (₹)</th><th class="num">Total Value (₹)</th>
              </tr>
            </thead>
            <tbody>
              ${gstr1.hsnSummary.map(h => `
                <tr>
                  <td><b>${esc(h.hsn)}</b></td>
                  <td>${esc(h.desc)}</td>
                  <td><span class="badge">${esc(h.unit)}</span></td>
                  <td class="num">${h.gstRate}%</td>
                  <td class="num"><b>${esc(h.qty)}</b></td>
                  <td class="num">${money(h.taxable)}</td>
                  <td class="num">${money(h.cgst)}</td>
                  <td class="num">${money(h.sgst)}</td>
                  <td class="num">${money(h.igst)}</td>
                  <td class="num"><b>${money(h.total)}</b></td>
                </tr>`).join('') || '<tr><td colspan="10" class="empty">No invoice items recorded yet for HSN summary.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>`;

    const tabEway = () => `
      <div class="grid stats">
        <div class="stat-card-3d blue"><div class="stat-label">Invoices &gt; ₹50,000</div><div class="stat-val blue">${highValueCount}</div><small class="muted">CGST Rule 138 threshold</small></div>
        <div class="stat-card-3d green"><div class="stat-label">E-Way Bills Recorded</div><div class="stat-val green">${recordedEwayBills}</div><small class="muted">Verified numbers on file</small></div>
        <div class="stat-card-3d ${missingEwayCount ? 'red' : 'green'}"><div class="stat-label">Missing E-Way Bills</div><div class="stat-val ${missingEwayCount ? 'red' : 'green'}">${missingEwayCount}</div><small class="muted">${missingEwayCount ? 'Action needed before dispatch' : 'All compliant'}</small></div>
      </div>
      <div class="card">
        <h2>🚚 E-Way Bill Compliance Monitor (Rule 138: Bills &gt; ₹50,000)</h2>
        <p class="muted" style="margin:0 0 14px">नियम 138 के तहत ₹50,000 से अधिक के माल के परिवहन पर E-Way Bill नंबर होना अनिवार्य है (वरना 200% तक पेनल्टी u/s 129 लग सकती है)।</p>
        <div class="tablewrap">
          <table data-skip-auto-pager="true">
            <thead><tr><th>Invoice #</th><th>Date</th><th>Customer</th><th class="num">Bill Total</th><th>E-Way Bill Status</th><th>Action</th></tr></thead>
            <tbody>
              ${highValueInvoicePage.records.map(i => {
      const hasEw = Boolean(i.ewayBill && String(i.ewayBill).trim());
      return `
                  <tr>
                    <td><b>${esc(i.no)}</b></td>
                    <td>${esc(i.date)}</td>
                    <td>${esc(i.customer)}</td>
                    <td class="num"><b>${money(i.total)}</b></td>
                    <td>${hasEw ? `<span class="badge status-paid">✅ ${esc(i.ewayBill)}</span>` : `<span class="badge status-overdue">⚠️ E-Way Bill Missing</span>`}</td>
                    <td><button class="btn sm" onclick="withButtonLoading(this, () => openInvoiceEditor('${i.id}'))">✏ Add E-Way</button></td>
                  </tr>`;
    }).join('') || '<tr><td colspan="6" class="empty">✅ ₹50,000 से ऊपर का कोई बिल बिना E-Way Bill के नहीं है।</td></tr>'}
            </tbody>
          </table>
        </div>${recordListPager('compliance-eway-invoices', highValueInvoicePage, 'invoices')}
      </div>`;

    const activeComplianceHtml = cTab === 'hsn' ? tabHsn
      : cTab === 'eway' ? tabEway
        : tabHub;

    return head(
      '🏛️ Indian Company & Statutory Compliance Hub',
      `CGST Rules 46, 48, 59, 138 · Income Tax TDS · Companies Act Sec 12 (${fy})`,
      `<button class="btn primary" onclick="withButtonLoading(this, () => exportGstr1Csv())">📥 Export GSTR-1 &amp; HSN CSV</button>`
    ) + complianceTabsBar + activeComplianceHtml();
  };
})();
