from playwright.sync_api import sync_playwright
from pathlib import Path
s=Path('bill/billcraft.js').read_text()
with sync_playwright() as w:
 b=w.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
 p=b.new_page(viewport={'width':320,'height':640})
 p.set_default_timeout(5000)
 p.on('pageerror',lambda e:print('js error',e))
 p.set_content('''<!doctype html><main id="main"><div class="tablewrap"><table><thead><tr><th>Invoice #<br>Date</th><th>Customer</th><th>Total</th><th>Actions</th></tr></thead><tbody><tr><td><div class="bc-cell-stack"><b>INV-001</b><span>Today</span></div></td><td><div class="bc-cell-stack"><b>Sanjay</b><span>Local</span></div></td><td>500</td><td><button onclick="showInvoiceModal()">Edit</button></td></tr></tbody></table></div></main><div id="sharedModalHost"></div>''')
 for f in ['billcraft','mobile-records','mobile-pages']:p.add_style_tag(path='bill/'+f+'.css')
 p.add_script_tag(path='bill/mobile-records.js')
 p.add_script_tag(content="""const $=id=>document.getElementById(id),editingId='',db={settings:{}},GST_STATES={'09':'Uttar Pradesh'},esc=x=>x,getActiveFY=()=>'',invoiceStateCode=getActiveFY,extractStateCode=getActiveFY,invoiceDefaultGstRate=getActiveFY,closeInvoiceCustomerSuggestions=getActiveFY,closeInvoiceProductSuggestions=getActiveFY,drawInvoiceItems=getActiveFY,previewInvoicePaper=getActiveFY,today=getActiveFY,hasVerifiedMsmeRule=getActiveFY,extractPan=getActiveFY,invNo=getActiveFY,closeItemChoices=getActiveFY,money=getActiveFY,updateTransportGstAmountDisplay=getActiveFY,onInvoiceCustomerNameInput=getActiveFY,handleInvoiceCustomerBlur=getActiveFY;"""+s[s.index('function showInvoiceModal('):s.index('function onTransportChargeModeChanged')])
 start=s.index('async function saveInvoice()')
 p.add_script_tag(content="window.msg=text=>window.lastError=text;"+s[start:s.index('\n}',start)+2])
 p.add_script_tag(content="const barcodeCameraTargetId='',items=[{name:'Pen',qty:1,unit:'PCS'}];"+s[s.index('function toggleInvoiceUnitScan()'):s.index('function onCustomerGstinChanged')]+s[s.index('function renderBarcodeCameraScannedItems'):s.index('function resetBarcodeCameraVotes')])
 for width in [1366,970,390,320]:
  p.set_viewport_size({'width':width,'height':768})
  p.evaluate('showInvoiceModal()')
  p.wait_for_timeout(300)
  assert not p.locator('#customer').is_visible()
  if width>960: assert p.locator(".inv-items-summary-table").evaluate("e=>e.offsetWidth<=e.parentElement.clientWidth")
  for section,field in [('invoiceBasics',None),('recipient','customer'),('dispatch','transporter')]:
   p.click('[data-step='+section+']')
   assert p.locator('.phone-edit [data-return]').is_visible()
   assert p.locator('.popup-card').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
   if field:p.fill('#'+field,'Sanjay')
   if section=='recipient':
    p.click('.phone-edit [data-apply]')
    assert p.locator('#place:invalid:focus').is_visible()
    p.click('.phone-edit [data-return]')
    assert p.inner_text('[data-step=recipient]')=='Add customer'
    p.evaluate('saveInvoice()')
    assert p.locator('#place:invalid:focus').is_visible()
    assert 'Place of Supply' in p.evaluate('window.lastError')
    p.select_option('#place','09')
   p.click('.phone-edit [data-apply]' if field else '.phone-edit [data-return]')
   assert p.locator('.phone-edit').count()==0
   if field: assert p.inner_text('[data-step='+section+']')=='Sanjay'
  p.check('#inv_scan_each_unit')
  panel=p.locator('#invQuickBarcodeWrap')
  if width<=960:
   assert panel.bounding_box()==dict(x=0,y=0,width=width,height=768),panel.bounding_box()
   assert 'Pen' in panel.inner_text()
   assert panel.evaluate("e=>e.scrollWidth<=e.clientWidth")
   panel.get_by_text("Camera Scan",exact=True).click(trial=True)
   panel.get_by_text("Add",exact=True).click(trial=True)
   panel.locator('.phone-tools button').click()
  else:
   assert not panel.locator('.phone-tools').is_visible()
   p.uncheck('#inv_scan_each_unit')
  assert not panel.is_visible() and p.input_value('#customer')=='Sanjay'
  print(width,'pass')
