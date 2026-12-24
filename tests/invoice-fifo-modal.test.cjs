const assert = require('node:assert/strict');
const test = require('node:test');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require.resolve('../bill/billcraft.js'), 'utf8');

function setup() {
    const elements = {};
    const $ = id => elements[id] ??= {
        classList: {add() {}, remove() {}, toggle(key, value) { this[key] = value; }}, focus() {},
        querySelectorAll() {
            return [...this.innerHTML.matchAll(/data-source-index="(\d+)"/g)]
                .map(match => ({dataset: {sourceIndex: match[1]}}));
        }
    };
    const ctx = {
        $, items: [], db: {settings: {gst: 18}}, esc: String, money: n => '₹' + n,
        databaseAuthenticated: true, setTimeout() {}, previewInvoicePaper() {},
        invoiceSuggestionMatches: () => [],
        scheduleCollectionSuggestionSearch(key, collection, query, callback) {
            ctx.reply = callback;
        }
    };
    vm.runInNewContext(source.slice(source.indexOf('function drawInvoiceItems('),
        source.indexOf('function addInvoiceItemRow(')), ctx);
    return ctx;
}

test('FIFO rows keep one editable draft and collapse after quantity reduction', () => {
    const c = setup();
    c.items.push({name: 'Tea', qty: 30, rate: 100});
    c.drawInvoiceItems();
    const body = c.$('invoiceItemRows');
    const lines = [{sourceIndex: 0, qty: 20, rate: 100, total: 2000},
        {sourceIndex: 0, qty: 10, rate: 120, total: 1200}];
    c.applyServerInvoiceLinePreview(lines);
    c.applyServerInvoiceLinePreview(lines);
    assert.equal(body.querySelectorAll().length, 2);
    assert.match(body.innerHTML, />20<.*₹100.*₹2000.*>10<.*₹120.*₹1200/s);
    assert.equal(body.innerHTML.match(/openInvoiceItemModal/g).length, 1);
    assert.equal(c.items[0].qty, 30);
    c.items[0].qty = 20;
    c.applyServerInvoiceLinePreview(lines.slice(0, 1));
    assert.equal(body.querySelectorAll().length, 1);
    assert.doesNotMatch(body.innerHTML, /₹120/);
});

test('selection fills product fields, late replies and edits cannot reopen search', () => {
    const c = setup(), $ = c.$;
    c.openInvoiceItemModal();
    c.onInvItemModalSearch('tea');
    c.reply([{id:'t', name:'Tea', stock:50, hsn:'0902', unit:'KG', gst:5, fifoActiveSaleRate:100}]);
    c.pickInvItemModalProduct(0);
    assert.deepEqual(['name','hsn','unit','gst','rate'].map(k => $('iim_'+k).value),
        ['Tea','0902','KG',5,100]);
    $('iim_qty').value = 30;
    c.saveInvoiceItemFromModal({preventDefault() {}});
    c.openInvoiceItemModal(0);
    assert.doesNotMatch($('invItemModalHost').innerHTML, /onInvItemModalSearch/);
    c.reply([{name:'Late'}]);
    assert.doesNotMatch($('iim_suggestions').innerHTML, /Late/);
    $('iim_qty').value = 15;
    c.closeInvoiceItemModal();
    assert.equal(c.items[0].qty, 30);
    c.openInvoiceItemModal(0);
    c.saveInvoiceItemFromModal({preventDefault() {}});
    assert.equal(c.items.length, 1);
    assert.equal(c.items[0].qty, 15);
    assert.equal(c.items[0].pid, 't');
});

test('manual rate and GST cannot add an unknown or renamed product', () => {
    const c = setup(), $ = c.$;

    c.openInvoiceItemModal();
    $('iim_name').value = 'Unknown';
    $('iim_rate').value = 120;
    $('iim_gst').value = 18;
    $('iim_qty').value = 1;
    c.saveInvoiceItemFromModal({preventDefault() {}});
    c.onInvItemModalSearch('Tea');
    c.reply([{id:'t', name:'Tea', stock:20, sale:100}]);
    c.pickInvItemModalProduct(0);
    $('iim_name').value = 'Unknown';
    c.saveInvoiceItemFromModal({preventDefault() {}});
    assert.equal(c.items.length, 0);
    assert.equal($('iim_warning').classList.hidden, false);
    assert.equal($('iim_add_product').hidden, false);
});

test('missing product offers creation above the item fields and resumes the draft', () => {
    const c = setup(), $ = c.$;
    c.openInvoiceItemModal();
    assert.match($('invItemModalHost').innerHTML, /iim_warning.*color:#b91c1c.*Add Product.*iim_name/s);
    $('iim_qty').value = 7;
    $('iim_name').value = 'Coffee';
    c.onInvItemModalSearch('Coffee');
    assert.equal($('iim_warning').classList.hidden, true);
    c.reply([]);
    assert.equal($('iim_warning').classList.hidden, false);
    assert.equal($('iim_add_product').hidden, false);
    c.db.products = [];
    Object.assign(c, {window: {currentAccountRole: 'admin'}, GST_STATES: {}, accountBalances: () => ({})});
    for (const fn of ['extraBarcodeTextForProduct','hasVerifiedMsmeRule','hasVerifiedTdsRule',
        'normalizedMsmeType','safeBarcodeQty','tdsRuleOptionsHtml','today','updateProductItcCalc',
        'updateProductMsmeHint','updateProductTdsCalc','loadVerifiedTdsOptions']) c[fn] = () => '';
    vm.runInContext(source.slice(source.indexOf('function supplierStepMarkup('), source.indexOf('function openSupplierStep(')), c);
    vm.runInContext(source.slice(source.indexOf('function productForm('),
        source.indexOf('function pSupplierNameFallback(')), c);
    $('iim_rate').value = 120;
    c.addProductFromInvoice();
    assert.match($('iim_product_host').innerHTML, /Add New Product/);
    assert.equal($('p_name').value, 'Coffee');
    assert.equal($('p_sale').value, 120);
    assert.equal($('invItemPopupModal').inert, true);
    c.returnToInvoiceItem();
    assert.equal($('iim_qty').value, 7);
    c.addProductFromInvoice();
    const saved = {id:'coffee', name:'Coffee', stock:20, sale:120};
    c.returnToInvoiceItem(saved);
    c.reply([saved]);
    assert.equal($('iim_warning').classList.hidden, true);
    assert.match($('iim_suggestions').innerHTML, /Coffee/);
    assert.equal(c.items.length, 0);
});

test('show Product not found only for a completed nonempty search without matches', () => {
    const c = setup();
    c.openInvoiceItemModal();
    const box = c.$('iim_suggestions');
    c.onInvItemModalSearch('Unknown');
    assert.equal(box.classList.hidden, true);
    c.reply([]);
    assert.equal(box.classList.hidden, false);
    assert.match(box.innerHTML, /Product not found/);
    c.onInvItemModalSearch('');
    assert.equal(box.innerHTML, '');
    assert.equal(box.classList.hidden, true);
});

test('same price adds up once, insufficient total or failed edit leaves draft intact', async () => {
    const c = setup();
    Object.assign(c, {editingId:'',activeFY:'FY 2025-26',today:()=> '2025-05-01',
        databaseRequest:async (action, fy, {invoice}) => {
            assert.equal(invoice.checkStockOnly,true);
            const units=invoice.items.reduce((n,i)=>n+i.qty-i.ret,0);
            if (units>30) throw new Error('Insufficient stock');
            return {stockChecked:true};
        }});
    async function add(qty) {
        c.openInvoiceItemModal();
        c.onInvItemModalSearch('');
        c.reply([{id:'p',name:'Tea',stock:30,sale:100}]);
        c.pickInvItemModalProduct(0);
        c.$('iim_qty').value=qty;
        await c.saveInvoiceItemFromModal({preventDefault() {}});
    }
    await add(20);
    await add(10);
    assert.equal(c.items.length,1);
    assert.equal(c.items[0].qty,30);
    await add(1);
    assert.match(c.$('iim_error').textContent,/Insufficient/);
    assert.equal(c.items[0].qty,30);
    c.closeInvoiceItemModal();
    c.openInvoiceItemModal(0);
    c.$('iim_qty').value=31;
    await c.saveInvoiceItemFromModal({preventDefault() {}});
    assert.equal(c.items[0].qty,30);
    c.$('iim_qty').value=25;
    await c.saveInvoiceItemFromModal({preventDefault() {}});
    assert.equal(c.items[0].qty,25);
});

test('suggestions match from first character and load the next page on scroll', async () => {
    const host={isConnected:true,clientHeight:160,scrollHeight:800};
    const c={$:()=>host,db:{products:[{id:1,name:'Tea'},{id:2,name:'Iced Tea'}]},
        activeFY:'FY',supportNotificationScope:()=> 'test',productBarcodeEntries:()=>[],
        window:{},setTimeout:fn=>{c.fire=fn;},clearTimeout(){},collectionSuggestionTimers:new Map(),
        collectionSuggestionVersions:new Map(),collectionSuggestionRecords:new Map(),
        collectionSuggestionCache:new Map(),collectionSuggestionPending:new Map(),
        databaseRequest:async (_,fy,{offset,limit})=>({ok:true,records:Array.from({length:offset?1:limit},(_,i)=>({id:offset+i}))})};
    vm.runInNewContext(source.slice(source.indexOf('function collectionSuggestionScope('),source.indexOf('function fyFromGate(')),c);
    assert.equal(c.invoiceSuggestionMatches('products','te').length,1);
    let count=0;
    c.scheduleCollectionSuggestionSearch('item-modal','products','',rows=>count=rows.length,e=>{throw e;});
    c.fire();
    await new Promise(setImmediate);
    assert.equal(count,25);
    host.scrollTop=640;
    host.onscroll();
    await new Promise(setImmediate);
    assert.equal(count,26);
});

test('receipt balance only changes the matching invoice and picker entry', () => {
    const db = {invoices:[{id:'a',amountDue:100},{id:'b',amountDue:200}]};
    const activeInvoiceModalRecord = {id:'a',amountDue:100};
    const paymentModalInvoices = new Map(db.invoices.map(row=>[row.id,{...row}]));
    const c = {db,activeInvoiceModalRecord,paymentModalInvoices,sameRecordId:(a,b)=>a===b};
    vm.runInNewContext(source.slice(source.indexOf('function applyReceiptBalance('),source.indexOf('let paymentSaveInProgress')),c);
    const invoiceBalance = {id:'a',paid:30,amountDue:70,creditImpact:0};
    c.applyReceiptBalance({payment:{inv:'b'},invoiceBalance});
    assert.equal(activeInvoiceModalRecord.amountDue,100);
    c.applyReceiptBalance({payment:{inv:'a'},invoiceBalance});
    assert.equal(activeInvoiceModalRecord.amountDue,70);
    assert.equal(db.invoices[0].paid,30);
    assert.equal(db.invoices[1].amountDue,200);
    assert.deepEqual([...paymentModalInvoices.keys()],['b']);
});
