"""Run with Python Playwright and Chromium from the repository root."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

customer = 'Sanjay Electronics and Electrical Supplies'
note = 'Payment for invoice INV-107 by bank transfer'
tables = {
    'invoice': ['INV-107', customer, 'Paid', '₹750', '₹0', '<button>View</button>', 'Owner'],
    'passbook': ['12 May', '10 AM', 'Bank', 'Credit', '₹750', '₹900', 'UPI', note, 'Owner'],
    'daybook': ['12 May', 'V-29', 'Receipt', customer, note, '—', '₹750', 'Owner']
}

def markup(kind, values):
    file = 'billcraft-tax' if kind == 'daybook' else 'billcraft'
    source = Path('bill', file + '.js').read_text()
    start = source.index(f'<table data-record="{kind}"')
    header = source[start:source.index('</thead>',start)+8]
    if kind == 'invoice':
        values = values.copy()
        for index, sub in [(0,'12 May'), (1,'IGST'), (3,'Mgn: ₹90')]:
            values[index] = f'<div class="bc-cell-stack"><b>{values[index]}</b><span>{sub}</span></div>'
    cells = ''.join(f'<td>{value}</td>' for value in values)
    return f'<div class="tablewrap">{header}<tbody><tr>{cells}</tr></tbody></table></div>'

with sync_playwright() as engine:
    browser = engine.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page(viewport={'width':320,'height':640})
    page.set_content('<!doctype html><main id="main">' +
                     ''.join(markup(k,v) for k,v in tables.items()) + '</main>')
    for sheet in ['billcraft','mobile-records','mobile-pages']:
        page.add_style_tag(path=f'bill/{sheet}.css')
    page.add_script_tag(path='bill/mobile-records.js')
    for kind in tables:
        row = page.locator(f'[data-record="{kind}"] tbody tr')
        text = row.evaluate('e=>getComputedStyle(e,"::before").content+getComputedStyle(e,"::after").content')
        assert (customer if kind == 'invoice' else note) in text, text
        if kind == 'invoice':
            assert row.get_attribute('data-summary') == f'INV-107\n{customer}\nOutstanding ₹0'
            assert 'Paid' not in text and '₹750' not in text
        else:
            assert '₹750' in text
        row.click()
        screen = page.locator('dialog[open]')
        assert screen.evaluate('e=>e.scrollWidth<=e.clientWidth')
        if kind == 'invoice':
            assert 'IGST' not in text
            assert 'Tax Type' in screen.inner_text() and 'IGST' in screen.inner_text()
        assert 'Owner' in screen.inner_text()
        assert screen.locator('.phone-actions button').count() == int(kind == 'invoice')
        screen.locator('button').first.click()
    partial = tables['invoice'].copy()
    partial[2:5] = ['Partial', '₹750', '<div class="bc-cell-stack"><span>₹250</span></div>']
    page.locator('main').evaluate('(e, html) => e.innerHTML = html', markup('invoice',partial))
    assert page.locator('tr[data-summary]').get_attribute('data-summary') == f'INV-107\n{customer}\nOutstanding ₹250'
    # The charts bundle overrides invoiceTable after the core workspace loads.
    charts = Path('bill/billcraft-charts.js').read_text()
    start = charts.index('  window.invoiceTable = function')
    renderer = charts[start:charts.index('\n  };',start)+5]
    core = Path('bill/billcraft.js').read_text()
    start = core.index('function invoiceCustomerOutstanding(')
    outstanding = core[start:core.index('\n}',start)+2]
    page.add_script_tag(content="""
        const esc = String, money = n => '₹'+n, badge = () => 'Partial',
              round2 = n => n, canDeleteInvoice = () => false,
              createdByCell = () => '<td>Owner</td>';
    """ + outstanding + renderer)
    page.evaluate("""customer => {
        document.querySelector('main').innerHTML = invoiceTable([250,0].map((amountDue,id) => ({
            no:'INV-'+id, id, date:'2026-04-02', customer, total:750, amountDue,
            msmeInterest:{verified:true, applicable:true, interestAmount:5}
        })));
    }""",customer)
    for index,due in enumerate([250,0]):
        row = page.locator('main tbody tr').nth(index)
        assert row.get_attribute('data-summary') == f'INV-{index}\n{customer}\nOutstanding ₹{due}'
        assert row.is_visible()
        assert customer in row.evaluate('r=>getComputedStyle(r,"::after").content')
        row.click()
        assert 'Balance Due' in page.inner_text('dialog[open]')
        page.click('dialog[open] > button')
    page.set_viewport_size({'width':1280,'height':800})
    page.wait_for_selector('main thead',state='visible')
    assert not page.locator('tr[data-summary]').count()
    browser.close()
