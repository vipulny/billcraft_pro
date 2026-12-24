"""Exercise Business Finance renderers with local records in Chromium."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

source = Path('bill/billcraft.js').read_text()
def function(name):
    start = source.index('function ' + name + '(')
    return source[start:source.index('\n}',start)+2]

setup = """
const databaseAuthenticated = true, TABLE_PAGE_SIZE_DEFAULT = 25, recordListPagination = new Map(),
    companyModuleSearchQueries = {}, expenseRegisterSearchQuery = '', expenseRegisterStatusFilter = 'all',
    fixedAssetPaymentStatusFilter = 'all', employeeSalaryStatusFilter = 'all',
    today = () => '2026-01-01', esc = String, money = n => '₹'+n, head = (t,s,a)=>a,
    recordListPager = () => '', loadingPlaceholder = () => '', isEmployeeActive = () => true,
    employeeSalaryStatus = () => ({status:'unpaid',unpaidMonths:[],salaryDue:400}),
    readRelationalDomainPage = () => ({records:[1,2].map(id=>({
        id, name:'Ravi', role:'Staff', party:'Supplier A', category:'Equipment',
        amount:150, balanceDue:50+id, date:'2026-01-01', cost:500, outstanding:100+id,
        quantity:1, salary:1200, phone:'12345', note:'Damage', method:'Cash'
    })),total:2});
window.currentAccountRole='admin';
window.serverExpenses={expenses:{}};
window.serverPayroll={payroll:{}};
window.serverAssets={assets:{}};
window.serverLoss={expenses:{totalLoss:300}};
window.serverLoans={loans:{activePage:{rows:[{id:1,lender:'Bank',balance:400,totalDueEstimate:450,date:'2026-01-01'}]}}};
"""
setup += source[source.index('const companyModuleConfig ='):source.index('function getFixedAssetRegisterRows')]
for name in ['employeeNameCell','employeeStatusCell','companyModulePage','createdByCell','loansPage',
             'expensesPage','mobileLossRegister','lossPage','employeesPage','assetsPage']:
    setup += '\n'+function(name)
with sync_playwright() as w:
    browser = w.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page(viewport={'width':320,'height':640})
    page.set_default_timeout(15000)
    page.on('pageerror',lambda e:print(e))
    page.set_content('<!doctype html><main id="main"></main><div id="sharedModalHost"></div>')
    for sheet in ['billcraft','mobile-records','mobile-pages']:
        page.add_style_tag(path='bill/'+sheet+'.css')
    page.add_script_tag(content=setup)
    page.add_script_tag(path='bill/mobile-records.js')
    for tab,expected in [('expenses','₹52'),('assets','₹102'),('employees','₹1200'),('loans','₹450'),('loss','Damage')]:
        page.evaluate('main.innerHTML='+tab+'Page()')
        row = page.locator('tbody tr[data-summary]').last
        summary = row.get_attribute('data-summary')
        assert page.evaluate('main.scrollWidth<=main.clientWidth')
        if tab in ['assets','expenses']:
            assert page.locator('tr[data-summary]').count() == 2
            assert ('Supplier A' if tab == 'expenses' else 'Ravi') in summary
        assert expected in summary
        card = page.locator('.finance-record').last
        assert expected in card.inner_text()
        assert not row.is_visible()
        card.click()
        dialog = page.locator('dialog[open]')
        assert expected in dialog.inner_text()
        assert dialog.evaluate('e=>e.scrollWidth<=e.clientWidth')
        if tab != 'loss':
            assert dialog.locator('.phone-actions button').count()
        if tab in ['employees','expenses']:
            assert dialog.locator('.phone-actions button').filter(has_text='activate').count() == 1
        dialog.locator('button').first.click()
    browser.close()
