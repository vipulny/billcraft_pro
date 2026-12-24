const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require.resolve('../bill/billcraft-tax.js'), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

for (const [tab, key, field, title] of [
    ['trialbalance', 'serverTallyTrialBalance', 'trialBalance', 'Trial Balance As of Date'],
    ['balancesheet', 'serverTallyBalanceSheet', 'balanceSheet', 'Balance Sheet As of Date']
]) {
    test(tab + ' opens before audit finishes and handles flagged invoices and failed audits', async () => {
        const slot = {};
        const report = {asOfDate:'2025-03-31',isBalanced:true,groups:[],totalAssets:100,totalLiabilities:100};
        const window = {addEventListener(){}, accountingActiveTab:tab, [key]:{[field]:report}};
        const ctx = {
            window, page:'accounting', databaseAuthenticated:true, money:String,
            esc:value=>String(value).replaceAll('<','&lt;'), today:()=>report.asOfDate,
            getActiveFY:()=> 'FY 2024-25', console:{warn(){}},
            document:{addEventListener(){},getElementById:id=>id==='statementAudit' ? slot : null},
            databaseRequest:async (action,fy,params)=>{
                assert.equal(params.invoiceCheckOnly,true);
                assert.equal(params.asOfDate,report.asOfDate);
                return {ok:true,invoiceCheck:{count:1,rows:[{no:'INV-1',name:'<Tea>',amount:1180,reason:'Missing cost'}]}};
            }
        };
        vm.runInNewContext(source,ctx);
        const html = window.accountingPage();
        assert.ok(html.includes(title));
        assert.match(html,/Checking invoice/);
        await settle();
        assert.match(slot.innerHTML,/INV-1.*&lt;Tea>.*1180.*Missing cost/s);
        ctx.databaseRequest = async () => { throw Error('timeout'); };
        window[key][field] = {...report};
        assert.ok(window.accountingPage().includes(title));
        await settle();
        assert.match(slot.innerHTML,/Retry check/);
        assert.ok(window.accountingPage().includes(title));
    });
}
