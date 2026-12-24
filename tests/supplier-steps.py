from playwright.sync_api import sync_playwright
from pathlib import Path
from urllib.parse import urlparse
with sync_playwright() as w:
 b=w.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
 for auth in (True,):
  p=b.new_page(service_workers='block')
  p.set_default_timeout(3500)
  p.on('pageerror',lambda e:print('error',str(e)[:100]))
  p.add_init_script("sessionStorage.setItem('billcraft.api.tabSessionKey.v1','a'.repeat(64));sessionStorage.setItem('billcraft.api.csrfToken.v1','b'.repeat(64))")
  calls=[]
  def reply(r):
   path=urlparse(r.request.url).path[1:]
   if path=='bill/api.php':
    req=r.request.post_data_json or {}
    calls.append(req.get('action'))
    db='billcraft_pro_test'
    data=dict(ok=True,hostConnected=True,linkedBook=True,defaultDatabaseInfo=dict(database=db,accountExists=True,authenticated=auth,financialYear=req.get('financialYear'),thinBootstrap=dict(ok=True,authenticated=True,database=db,financialYear=req.get('financialYear'),role='admin',settings={},thin=True)))
    return r.fulfill(json=data if calls[-1]=='resume_remembered_account' else dict(ok=True))
   f=Path('billcraft_pro.html' if path=='launch' else path)
   if f.is_file() and f.suffix!='.php': return r.fulfill(path=f)
   r.abort()
  p.route('**/*',reply)
  p.goto('https://test.invalid/launch',wait_until='domcontentloaded')
  p.wait_for_selector('#dataGate.hidden',state='attached')
  p.evaluate("""db.products=[{id:'demo',name:'Pen',itcPaid:true}];loadVerifiedTdsOptions=async()=>{};""")
  for width in [1280,360]:
   p.set_viewport_size(dict(width=width,height=760))
   p.evaluate("hasVerifiedTdsRule=()=>"+str(width==360).lower())
   for key,fn,tds in [('p','productForm()','p_tdsSection'),('sm',"stockMoveModal('demo')",'sm_tds_section'),('pur','purchaseEntryForm()','pur_section')]:
    print(width,key,flush=True)
    p.evaluate(fn)
    launch=p.locator('#'+key+'_addSupplier')
    launch.click()
    dialog=p.locator('dialog.supplier-step[open]')
    print(dialog.bounding_box(),dialog.evaluate('d=>[d.scrollWidth,d.clientWidth]'))
    assert dialog.locator('#'+tds).is_visible()==(width==360)
    assert dialog.locator('#'+key+'_supplierPaymentMode').is_visible()
    dialog.locator('#'+key+'_supplierPaymentMode').select_option('UPI')
    assert dialog.evaluate('d=>d.scrollWidth<=d.clientWidth+1')
    assert (dialog.bounding_box()['width']==width)==(width<960)
    name=dialog.locator('#'+key+'_supplier')
    itc=dialog.locator('#p_itcPaid,#sm_itc,#pur_itc')
    assert itc.input_value()=='false'
    name.fill('Demo')
    dialog.locator('[data-apply-supplier]').click()
    assert dialog.is_visible()
    itc.select_option('true')
    dialog.locator('[data-cancel]').click()
    assert not launch.get_attribute('data-saved')
    launch.click()
    assert name.input_value()=='' and itc.input_value()=='false'
    name.fill('Test')
    dialog.locator('#'+key+'_supplier_state').select_option('09')
    if key=='pur':dialog.locator('#pur_bill').fill('B1')
    itc.select_option('true')
    dialog.locator('[data-apply-supplier]').click()
    assert launch.get_attribute('data-saved')=='yes'
    remove=p.locator('#'+key+'_addSupplier + .supplier-remove')
    assert remove.is_visible()
    remove.click()
    assert not launch.get_attribute('data-saved') and remove.is_hidden()
    assert itc.input_value()=='false' and dialog.locator('#'+key+'_supplierPaymentMode').input_value()=='Credit'
    launch.click()
    name.fill('Test')
    dialog.locator('#'+key+'_supplier_state').select_option('09')
    if key=='pur':dialog.locator('#pur_bill').fill('B1')
    itc.select_option('true')
    dialog.locator('[data-apply-supplier]').click()
    assert launch.get_attribute('data-saved')=='yes'
    launch.click()
    name.fill('Other')
    p.keyboard.press('Escape')
    assert p.input_value('#'+key+'_supplier')=='Test'
    if key=='sm':
     p.select_option('#sm_type','damaged')
     assert not launch.is_visible()
  assert not any(x in calls for x in ['save_product','save_purchase_entry','save_stock_movement','save_supplier'])
  for enabled in [False,True]:
   text=p.evaluate("""yes=>{
    window.serverGstPeriodKey='';
    window.serverGst={gst:{hasSupplierItc:yes,slabRows:[],headWisePayable:{}}};
    const page=document.createElement('div');
    page.innerHTML=gstPage();
    return page.textContent;
   }""",enabled)
   assert ('Eligible Input Tax Credit' in text)==enabled
   print('ITC',enabled,[x.strip()[:65] for x in text.splitlines() if 'ITC' in x][:4])
