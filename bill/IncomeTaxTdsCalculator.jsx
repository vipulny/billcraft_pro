import React, { useMemo } from 'react';

const NEW_REGIME_SLABS = [
  { from: 0, to: 400000, rate: 0, range: '₹0 – ₹4,00,000' },
  { from: 400000, to: 800000, rate: 0.05, range: '₹4,00,001 – ₹8,00,000' },
  { from: 800000, to: 1200000, rate: 0.10, range: '₹8,00,001 – ₹12,00,000' },
  { from: 1200000, to: 1600000, rate: 0.15, range: '₹12,00,001 – ₹16,00,000' },
  { from: 1600000, to: 2000000, rate: 0.20, range: '₹16,00,001 – ₹20,00,000' },
  { from: 2000000, to: 2400000, rate: 0.25, range: '₹20,00,001 – ₹24,00,000' },
  { from: 2400000, to: Infinity, rate: 0.30, range: 'Above ₹24,00,000' },
];

const INR_FORMATTERS = new Map();
function inr(value, maximumFractionDigits = 0) {
  const amount = Number.isFinite(value) ? value : 0;
  let fmt = INR_FORMATTERS.get(maximumFractionDigits);
  if (!fmt) {
    fmt = new Intl.NumberFormat('en-IN', {
      style: 'currency',
      currency: 'INR',
      maximumFractionDigits,
      minimumFractionDigits: 0,
    });
    INR_FORMATTERS.set(maximumFractionDigits, fmt);
  }
  return fmt.format(amount);
}

// Income-tax Act Sec 288A / Sec 288B: round to nearest multiple of Rs 10
function roundStatutoryTen(amount) {
  const clean = Math.max(0, Number.isFinite(amount) ? amount : 0);
  return Math.round(clean / 10) * 10;
}

function calculateIncomeTax(netProfit) {
  const taxableIncome = roundStatutoryTen(Math.max(0, netProfit));
  const slabBreakdown = NEW_REGIME_SLABS.map((slab) => {
    const incomeInSlab = Math.max(0, Math.min(taxableIncome, slab.to) - slab.from);
    return { ...slab, incomeInSlab, tax: Math.round(incomeInSlab * slab.rate * 100) / 100 };
  });
  const taxBeforeRebate = Math.round(slabBreakdown.reduce((total, slab) => total + slab.tax, 0) * 100) / 100;
  const rebate = taxableIncome <= 1200000
    ? Math.min(60000, taxBeforeRebate)
    : Math.min(taxBeforeRebate, Math.max(0, taxBeforeRebate - (taxableIncome - 1200000)));
  const baseTax = Math.max(0, Math.round((taxBeforeRebate - rebate) * 100) / 100);

  let surchargeRate = 0;
  let threshold = 0;
  let priorRate = 0;
  if (taxableIncome > 20000000) { threshold = 20000000; surchargeRate = 25; priorRate = 15; }
  else if (taxableIncome > 10000000) { threshold = 10000000; surchargeRate = 15; priorRate = 10; }
  else if (taxableIncome > 5000000) { threshold = 5000000; surchargeRate = 10; }

  const taxAtThreshold = threshold > 0
    ? Math.round(NEW_REGIME_SLABS.reduce((total, slab) => {
        const incomeInSlab = Math.max(0, Math.min(threshold, slab.to) - slab.from);
        return total + Math.round(incomeInSlab * slab.rate * 100) / 100;
      }, 0) * 100) / 100
    : 0;
  const rawSurcharge = Math.round(baseTax * surchargeRate) / 100;
  const maxTaxAndSurcharge = taxAtThreshold * (1 + priorRate / 100) + Math.max(0, taxableIncome - threshold);
  const surcharge = surchargeRate > 0
    ? Math.round(Math.max(0, Math.min(rawSurcharge, maxTaxAndSurcharge - baseTax)) * 100) / 100
    : 0;
  const surchargeRelief = Math.round((rawSurcharge - surcharge) * 100) / 100;
  const cess = Math.round((baseTax + surcharge) * 0.04 * 100) / 100;

  return {
    taxableIncome,
    slabBreakdown,
    taxBeforeRebate,
    rebate: Math.round(rebate * 100) / 100,
    baseTax,
    surcharge,
    surchargeRate,
    surchargeRelief,
    cess,
    totalTax: roundStatutoryTen(baseTax + surcharge + cess),
  };
}

function hasValidServerPersonalTax(incomeTax) {
  const fields = ['baseTax', 'rebate', 'taxBeforeRebate', 'surcharge', 'surchargeRate', 'cess', 'grossTax'];
  return fields.every((field) => incomeTax?.[field] !== null
    && incomeTax?.[field] !== undefined
    && incomeTax?.[field] !== ''
    && Number.isFinite(Number(incomeTax[field]))
    && Number(incomeTax[field]) >= 0)
    && Array.isArray(incomeTax?.slabBreakdown)
    && incomeTax.slabBreakdown.every((slab) => slab && typeof slab === 'object'
      && ['rate', 'tax', 'income'].every((field) => Number.isFinite(Number(slab[field]))));
}

function normalizeServerSlabs(slabs) {
  return slabs.map((slab, index) => ({
    from: Number(slab.lower ?? slab.from ?? 0),
    to: Number(slab.upper ?? slab.to ?? Infinity),
    rate: Number(slab.rate ?? 0) / 100,
    range: String(slab.label ?? slab.range ?? `Slab ${index + 1}`),
    incomeInSlab: Number(slab.income ?? slab.incomeInSlab ?? 0),
    tax: Number(slab.tax ?? 0),
  }));
}

function getTdsOutcome(totalTax, tds) {
  const adjusted = Math.min(totalTax, tds);
  const difference = Math.abs(totalTax - tds);

  if (totalTax === 0) {
    return {
      adjusted: 0,
      payable: 0,
      refund: tds,
      title: tds > 0 ? 'Full refund · पूरा रिफंड' : 'No tax due · कोई कर देय नहीं',
      detail: tds > 0 ? 'No income tax is due under the selected assumptions.' : 'There is no tax due and no TDS credit to refund.',
      tone: 'refund',
    };
  }
  if (totalTax > tds) {
    return {
      adjusted,
      payable: difference,
      refund: 0,
      title: 'Tax payable · कर देय',
      detail: `${inr(adjusted)} TDS adjusted · ${inr(difference)} still payable`,
      tone: 'payable',
    };
  }
  if (totalTax === tds) {
    return {
      adjusted,
      payable: 0,
      refund: 0,
      title: 'Fully adjusted · पूरा समायोजित',
      detail: `${inr(adjusted)} TDS fully covers the tax liability.`,
      tone: 'neutral',
    };
  }
  return {
    adjusted,
    payable: 0,
    refund: difference,
    title: 'Bank refund · बैंक रिफंड',
    detail: `${inr(adjusted)} TDS adjusted · ${inr(difference)} estimated refund`,
    tone: 'refund',
  };
}

function StatCard({ label, hindi, value, tone = 'default', note }) {
  const tones = {
    default: 'border-slate-200 bg-white text-slate-900',
    green: 'border-emerald-200 bg-emerald-50 text-emerald-800',
    amber: 'border-amber-200 bg-amber-50 text-amber-900',
    red: 'border-rose-200 bg-rose-50 text-rose-800',
  };

  return (
    <div className={`rounded-2xl border p-4 ${tones[tone]}`}>
      <p className="text-xs font-semibold uppercase tracking-wide opacity-75">{hindi} / {label}</p>
      <p className="mt-2 text-xl font-extrabold tabular-nums">{value}</p>
      {note && <p className="mt-1 text-xs opacity-75">{note}</p>}
    </div>
  );
}

export default function IncomeTaxTdsCalculator({
  pnl,
  incomeTax,
  financialYear = 'FY 2026–27',
  loading = false,
  error = null,
  companyCategory = 'corporate',
  profitRouting = {},
}) {
  const turnover = Number(pnl?.turnover);
  const cogs = Number(pnl?.cogs);
  const operatingExpenses = Number(pnl?.expenses);
  const losses = Number(pnl?.losses);
  const otherIncome = Number(pnl?.otherIncome);
  const netProfit = Number(pnl?.netProfit);
  const tds = Number(incomeTax?.tdsTcsPaid);
  const directTaxPaid = Math.max(0, Number(incomeTax?.directTaxPaid) || 0);
  const totalPrepaidTax = Math.max(0, tds) + directTaxPaid;
  const isPersonal = companyCategory === 'personal';
  const profitBankAccount = isPersonal ? profitRouting.personal : profitRouting.corporate;
  const normalizedFY = String(financialYear).replace(/[–—]/g, '-');
  const isApplicableFY = normalizedFY === 'FY 2025-26' || normalizedFY === 'FY 2026-27' || !isPersonal || hasValidServerPersonalTax(incomeTax);
  const hasReport = [turnover, cogs, operatingExpenses, losses, otherIncome, netProfit, tds]
    .every(Number.isFinite)
    && [pnl?.turnover, pnl?.cogs, pnl?.expenses, pnl?.losses, pnl?.otherIncome, pnl?.netProfit, incomeTax?.tdsTcsPaid]
      .every((value) => value !== null && value !== undefined && value !== '');
  const totalBusinessExpenses = cogs + operatingExpenses + losses;
  const calculation = useMemo(() => {
    if (!hasReport || !isApplicableFY) return null;
    const serverPersonalTaxIsValid = isPersonal && hasValidServerPersonalTax(incomeTax);
    const tax = serverPersonalTaxIsValid
      ? {
          taxableIncome: Math.max(0, Number(netProfit)),
          slabBreakdown: normalizeServerSlabs(incomeTax.slabBreakdown),
          taxBeforeRebate: Number(incomeTax.taxBeforeRebate),
          rebate: Number(incomeTax.rebate),
          baseTax: Number(incomeTax.baseTax),
          surcharge: Number(incomeTax.surcharge),
          surchargeRate: Number(incomeTax.surchargeRate),
          surchargeRelief: Number(incomeTax.surchargeRelief) || 0,
          cess: Number(incomeTax.cess),
          totalTax: Number(incomeTax.grossTax),
        }
      : isPersonal
        ? calculateIncomeTax(netProfit)
        : {
          taxableIncome: Math.max(0, netProfit),
          slabBreakdown: [],
          taxBeforeRebate: Number(incomeTax?.taxBeforeRebate ?? incomeTax?.baseTax) || 0,
          rebate: 0,
          baseTax: Number(incomeTax?.baseTax) || 0,
          surcharge: Number(incomeTax?.surcharge) || 0,
          surchargeRate: Number(incomeTax?.surchargeRate) || 0,
          surchargeRelief: Number(incomeTax?.surchargeRelief) || 0,
          cess: Number(incomeTax?.cess) || 0,
          totalTax: Number(incomeTax?.grossTax) || 0,
        };
    return { tax, outcome: getTdsOutcome(roundStatutoryTen(tax.totalTax), totalPrepaidTax) };
  }, [hasReport, isApplicableFY, isPersonal, netProfit, totalPrepaidTax, incomeTax?.baseTax, incomeTax?.rebate, incomeTax?.taxBeforeRebate, incomeTax?.surcharge, incomeTax?.surchargeRate, incomeTax?.surchargeRelief, incomeTax?.cess, incomeTax?.grossTax, incomeTax?.slabBreakdown]);
  if (error || loading || !isApplicableFY || !calculation) {
    return (
      <main className="mx-auto w-full max-w-7xl p-4 sm:p-6 lg:p-8">
        <section className={`rounded-2xl border p-5 ${error ? 'border-rose-200 bg-rose-50 text-rose-800' : 'border-slate-200 bg-slate-50 text-slate-700'}`} role={error ? 'alert' : 'status'}>
          <h1 className="font-bold">Income Tax &amp; TDS Calculator · आयकर और TDS</h1>
          <p className="mt-2 text-sm">{error || (loading ? `Loading ${financialYear} accounts…` : !isApplicableFY ? `These built-in new-regime slabs apply to FY 2025-26 and FY 2026-27; the selected year is ${financialYear}.` : 'Connect/sign in to load this financial year’s P&L and buyer TDS totals. No sample figures are used.')}</p>
        </section>
      </main>
    );
  }
  const { tax, outcome } = calculation;
  const isZeroTax = tax.totalTax === 0;
  const resultTone = outcome.tone === 'payable' ? 'border-rose-200 bg-rose-50 text-rose-900'
    : outcome.tone === 'refund' ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
      : 'border-teal-200 bg-teal-50 text-teal-900';

  return (
    <main className="mx-auto w-full max-w-7xl space-y-8 p-4 text-slate-800 sm:p-6 lg:p-8">
      <header className="overflow-hidden rounded-3xl bg-gradient-to-br from-teal-950 via-teal-800 to-emerald-700 p-6 text-white shadow-xl sm:p-9">
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div>
            <p className="text-sm font-bold uppercase tracking-[0.18em] text-teal-100">{financialYear} · {isPersonal ? 'Personal / Proprietorship' : 'Corporate / Company'}</p>
            <h1 className="mt-3 text-2xl font-extrabold tracking-tight sm:text-4xl">Income Tax &amp; TDS Calculator</h1>
            <p className="mt-3 max-w-2xl text-sm leading-6 text-teal-50 sm:text-base">
              कारोबार के शुद्ध लाभ पर अनुमानित कर, खरीदारों के TDS के समायोजन और संभावित रिफंड का हिसाब।
            </p>
          </div>
          <span className="rounded-full border border-white/20 bg-white/10 px-4 py-2 text-xs font-bold tracking-wide">
            {isPersonal ? 'PERSONAL NEW REGIME · 4% CESS' : `CORPORATE · ${incomeTax?.rate ?? 0}%${incomeTax?.applyCess === false ? '' : ' + CESS'}`}
          </span>
        </div>
      </header>

      <section className="grid gap-6 lg:grid-cols-[minmax(0,1.05fr)_minmax(360px,0.95fr)]" aria-label="Automatically loaded income and TDS">
        <div className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7">
          <div className="mb-6">
            <h2 className="text-lg font-extrabold text-slate-900">Auto-fetched account figures <span className="text-slate-500">/ खाते से स्वतः प्राप्त आंकड़े</span></h2>
            <p className="mt-1 text-sm text-slate-500">{financialYear} P&amp;L और buyer-TDS register से; कोई manual input या sample default नहीं।</p>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <StatCard label="Total sales / turnover" hindi="कुल बिक्री" value={inr(turnover)} />
            <StatCard label="P&L costs, expenses & losses" hindi="व्यावसायिक लागत व खर्च" value={inr(totalBusinessExpenses)} />
            <StatCard label="Other business income" hindi="अन्य व्यावसायिक आय" value={inr(otherIncome)} />
            <StatCard label="Buyer TDS credit" hindi="खरीदार TDS क्रेडिट" value={inr(tds)} tone="green" />
          </div>
          <div className={`mt-4 rounded-2xl border p-4 ${netProfit < 0 ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-slate-50'}`}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="font-bold text-slate-700">शुद्ध लाभ / Net Profit · P&amp;L</span>
              <span className={`text-xl font-extrabold tabular-nums ${netProfit < 0 ? 'text-amber-800' : 'text-slate-900'}`}>{inr(netProfit)}</span>
            </div>
            <p className="mt-1 text-xs text-slate-500">Server-calculated P&amp;L: turnover − costs/expenses/losses + other income.</p>
            <p className="mt-1 text-xs font-medium text-slate-600">Profit routing / लाभ बैंक: {profitBankAccount || 'Settings में destination account चुनें'}</p>
            {netProfit < 0 && <p className="mt-2 text-xs font-medium text-amber-800">Loss shown as ₹0 taxable income in this estimate; loss carry-forward is not included.</p>}
          </div>
        </div>

        <div className="space-y-4">
          <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="live-result-title">
            <div className="mb-5 flex items-center justify-between gap-3">
              <div>
                <h2 id="live-result-title" className="text-lg font-extrabold text-slate-900">Live tax estimate <span className="text-slate-500">/ कर अनुमान</span></h2>
                <p className="mt-1 text-sm text-slate-500">{isPersonal ? 'Personal new-regime slabs and rebate apply to P&L net profit only.' : 'The configured company tax rate applies to P&L net profit; personal Section 87A rebate is not applied.'}</p>
              </div>
              <span className={`rounded-full px-3 py-1 text-xs font-bold ${isZeroTax ? 'bg-emerald-100 text-emerald-800' : 'bg-teal-100 text-teal-800'}`}>
                {isZeroTax ? 'ZERO TAX' : 'NEW REGIME'}
              </span>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <StatCard label="Taxable net profit" hindi="कर योग्य शुद्ध लाभ" value={inr(tax.taxableIncome)} />
              <StatCard label="Tax before rebate" hindi="रिबेट से पहले कर" value={inr(tax.taxBeforeRebate, 2)} />
              <StatCard label="87A rebate" hindi="धारा 87A रिबेट" value={inr(tax.rebate)} tone={tax.rebate > 0 ? 'green' : 'default'} />
              <StatCard label="Base tax" hindi="मूल कर" value={inr(tax.baseTax)} />
              {tax.surcharge > 0 && <StatCard label={`Surcharge${tax.surchargeRate > 0 ? ` (${tax.surchargeRate}%)` : ''}`} hindi="सरचार्ज" value={inr(tax.surcharge)} tone="amber" note={tax.surchargeRelief > 0 ? `Marginal relief: ${inr(tax.surchargeRelief)}` : undefined} />}
              <StatCard label="4% health & education cess" hindi="स्वास्थ्य व शिक्षा उपकर" value={inr(tax.cess)} />
              <StatCard label="Total tax liability" hindi="कुल कर देयता" value={inr(tax.totalTax)} tone={isZeroTax ? 'green' : 'amber'} />
            </div>
            {isPersonal && <div className="mt-5 overflow-x-auto rounded-2xl border border-slate-200">
              <table className="w-full min-w-[380px] text-left text-xs">
                <thead className="bg-slate-50 text-slate-600">
                  <tr>
                    <th scope="col" className="px-3 py-2.5 font-bold">New-regime slab</th>
                    <th scope="col" className="px-3 py-2.5 text-right font-bold">Income in slab</th>
                    <th scope="col" className="px-3 py-2.5 text-right font-bold">Tax</th>
                  </tr>
                </thead>
                <tbody>
                  {tax.slabBreakdown.map((slab) => (
                    <tr key={slab.from} className="border-t border-slate-100">
                      <th scope="row" className="px-3 py-2 font-medium text-slate-600">{slab.range} <span className="text-slate-400">· {slab.rate * 100}%</span></th>
                      <td className="px-3 py-2 text-right tabular-nums">{inr(slab.incomeInSlab)}</td>
                      <td className="px-3 py-2 text-right font-semibold tabular-nums">{inr(slab.tax, 2)}</td>
                    </tr>
                  ))}
                </tbody>
                <tfoot className="border-t-2 border-slate-200 bg-slate-50">
                  <tr>
                    <th scope="row" colSpan="2" className="px-3 py-2 text-left font-semibold">Tax before rebate − Section 87A rebate</th>
                    <td className="px-3 py-2 text-right font-bold tabular-nums">{inr(tax.baseTax)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>}
            {!isPersonal && <p className="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Corporate tax is calculated using the configured company tax rate and cess. Personal slabs and the Section 87A rebate are not applied.</p>}
            <div className={`mt-4 rounded-2xl border p-4 ${resultTone}`} role="status" aria-live="polite">
              <p className="text-base font-extrabold">{outcome.title}</p>
              <p className="mt-1 text-sm">{outcome.detail}</p>
              {outcome.refund > 0 && <p className="mt-2 text-sm font-bold">Estimated bank refund / अनुमानित बैंक रिफंड: {inr(outcome.refund)}</p>}
              {outcome.payable > 0 && <p className="mt-2 text-sm font-bold">Net payable / शुद्ध देय: {inr(outcome.payable)}</p>}
            </div>
          </section>

        </div>
      </section>

      {isPersonal && <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-label="Personal income tax slabs">
          <div className="mb-5">
            <p className="text-xs font-bold uppercase tracking-wider text-teal-700">{financialYear} · Personal tax slabs</p>
            <h2 className="mt-1 text-lg font-extrabold text-slate-900">Income tax slab comparison <span className="text-slate-500">/ कर स्लैब तुलना</span></h2>
            <p className="mt-1 text-xs text-slate-500">The calculator applies the new-regime slabs and rebate shown here.</p>
          </div>
          <div className="grid gap-4 md:grid-cols-2">
            <div className="overflow-hidden rounded-2xl border border-teal-200">
              <div className="bg-teal-800 px-4 py-3 text-sm font-bold text-white">New Tax Regime · नया टैक्स रिजीम</div>
              <div className="divide-y divide-slate-100">
                {NEW_REGIME_SLABS.map((slab) => (
                  <div key={slab.from} className="flex items-center justify-between gap-2 px-4 py-2.5 text-xs">
                    <span className="text-slate-600">{slab.range}</span><strong className="shrink-0 text-slate-900">{slab.rate * 100}%</strong>
                  </div>
                ))}
              </div>
              <div className="border-t border-teal-100 bg-teal-50 px-4 py-3 text-xs leading-5 text-teal-900">
                Basic exemption: <b>₹4,00,000</b><br />
                87A rebate: taxable income up to <b>₹12,00,000</b> → nil tax under these assumptions.
              </div>
            </div>
            <div className="overflow-hidden rounded-2xl border border-slate-200">
              <div className="bg-slate-700 px-4 py-3 text-sm font-bold text-white">Old Tax Regime · पुराना टैक्स रिजीम</div>
              <div className="divide-y divide-slate-100">
                {[
                  ['₹0 – ₹2,50,000', '0%'],
                  ['₹2,50,001 – ₹5,00,000', '5%'],
                  ['₹5,00,001 – ₹10,00,000', '20%'],
                  ['Above ₹10,00,000', '30%'],
                ].map(([range, rate]) => (
                  <div key={range} className="flex items-center justify-between gap-2 px-4 py-2.5 text-xs">
                    <span className="text-slate-600">{range}</span><strong className="shrink-0 text-slate-900">{rate}</strong>
                  </div>
                ))}
              </div>
              <div className="border-t border-slate-100 bg-slate-50 px-4 py-3 text-xs leading-5 text-slate-700">
                Basic exemption: <b>₹2,50,000</b><br />
                87A rebate threshold: income up to <b>₹5,00,000</b> (eligibility conditions apply).
              </div>
            </div>
          </div>
          <p className="mt-4 text-xs leading-5 text-slate-500">
            Old-regime slabs are a reference for an individual below 60; age, residency, deductions and eligibility can change the result. Old-regime tax is not calculated here.
          </p>
      </section>}

      <section className="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-xs leading-5 text-slate-600">
        <h2 className="font-bold text-slate-800">Calculation notes · गणना नोट</h2>
        <p className="mt-1">
          {isPersonal
            ? 'Personal tax estimate uses server-calculated P&L net profit and the FY 2026–27 slabs, Section 87A rebate and 4% cess. Only buyer TDS credit supplied by the app is adjusted. Other income, deductions, surcharge and filing-specific adjustments may change the final liability.'
            : 'Corporate tax estimate uses the company rate and cess saved in Settings. No personal slab or Section 87A rebate is used. Other income-tax adjustments may change the final liability.'}
          {' '}Profit destination is informational; bank routing does not divide or alter P&amp;L profit. Confirm current rules and reconcile buyer TDS with Form 26AS/AIS before filing.
        </p>
      </section>
    </main>
  );
}
