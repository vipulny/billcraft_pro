'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
(function (global) {

  const dictionary = Object.freeze({
    'Financial reports':'वित्तीय रिपोर्ट',
    'Company details':'कंपनी का विवरण',
    'Report sections':'रिपोर्ट के भाग',
    'Overview & P&L':'सारांश और लाभ-हानि',
    'Charts':'चार्ट',
    'Operations':'परिचालन',
    'Party balances':'पार्टी बकाया',
    'Financial position':'वित्तीय स्थिति',
    'Period performance':'चुनी अवधि का प्रदर्शन',
    'Current balances':'मौजूदा शेष',
    'Performance charts':'वित्तीय प्रदर्शन के चार्ट',
    'Download SVG':'SVG डाउनलोड करें',
    'Export CSV':'CSV निर्यात करें',
    'Largest expense categories':'सबसे बड़ी खर्च श्रेणियाँ',
    'Monthly sales, costs and profit':'मासिक बिक्री, लागत और लाभ',
    'Profit & Loss Overview Chart':'लाभ-हानि वित्तीय सारांश चार्ट',
    'Hover or tap any bar to inspect exact period amounts from the Profit & Loss report.':'लाभ-हानि रिपोर्ट से सटीक राशि देखने के लिए किसी भी स्तंभ पर होवर या टैप करें।',
    'Profit & Loss financial overview bar chart':'लाभ-हानि वित्तीय सारांश स्तंभ चार्ट',
    'Cost of Goods Sold':'बेचे गए माल की लागत (COGS)',
    'COGS':'COGS',
    'Total Expenses':'कुल खर्च',
    'Expenses':'खर्च',
    'Profit Before Tax (PBT)':'कर से पहले का लाभ (PBT)',
    'PBT':'PBT',
    'Total Margin (Item Sales)':'कुल मार्जिन (आइटम बिक्री)',
    'Item Margin':'आइटम मार्जिन',
    'Total Margin':'कुल मार्जिन',
    'Total Income':'कुल आय',
    'Total Tax Payable (GST + Income Tax)':'कुल देय कर (जीएसटी + आयकर)',
    'Net Income Tax Payable':'शुद्ध देय आयकर',
    'Net Income Tax Payable (from GST & Taxes)':'शुद्ध देय आयकर (GST व कर से)',
    'Income Tax':'आयकर',
    'Tax Payable':'देय कर',
    'Total Tax (GST + Income Tax)':'कुल कर (जीएसटी + आयकर)',
    'Total Tax':'कुल कर',
    'Income tax rate not configured':'आयकर दर सेट नहीं है',
    'Metric':'मद',
    'Custom Range':'कस्टम अवधि',
    'Start Date':'शुरू तारीख',
    'End Date':'अंतिम तारीख',
    'N/A':'उपलब्ध नहीं',
    'View exact values':'सटीक आँकड़े देखें',
    'From sales to profit':'बिक्री से लाभ तक',
    'All records in this FY':'इस वित्तीय वर्ष के सभी रिकॉर्ड',
    'Cash flow':'नकदी प्रवाह',
    'Bars show sales and costs. The line shows profit before tax.':'स्तंभ बिक्री और लागत दिखाते हैं। रेखा कर से पहले का लाभ दिखाती है।',
    'There is too little activity to compare for this period. See the statement for exact amounts.':'इस अवधि में तुलना के लिए पर्याप्त लेनदेन नहीं हैं। सटीक रकम के लिए विवरण देखें।',
    'Choose a product from the suggestions before opening the camera.':'कैमरा खोलने से पहले सुझावों में से प्रोडक्ट चुनें।',
    'Camera access requires HTTPS or localhost and camera permission.':'कैमरे के लिए HTTPS या लोकलहोस्ट और कैमरा अनुमति ज़रूरी है।',
    'Barcode camera decoder could not load. Try again or enter the barcode manually.':'बारकोड स्कैनर लोड नहीं हुआ। फिर कोशिश करें या बारकोड लिखें।',

    'Scan Product Barcode':'प्रोडक्ट बारकोड स्कैन करें',
    'Hold the barcode in front of the camera.':'बारकोड कैमरे के सामने रखें।',
    'Starting camera…':'कैमरा शुरू हो रहा है…',
    'Barcode added. Scan the next unit.':'बारकोड जुड़ गया। अगली यूनिट स्कैन करें।',
    'Barcode not added. Check the message below.':'बारकोड नहीं जुड़ा। नीचे दिया संदेश देखें।',
    'Barcode could not be added.':'बारकोड नहीं जुड़ सका।',
    'This barcode has already been scanned.':'यह बारकोड पहले ही स्कैन हो चुका है।',
    'Full Pay':'पूरा भुगतान','Save Payment':'भुगतान सहेजें',
    'Client access':'क्लाइंट की पहुँच','Active':'सक्रिय','Inactive':'निष्क्रिय',
    'Dashboard':'डैशबोर्ड','Invoices & Bills':'चालान और बिल','Products & Stock':'उत्पाद और स्टॉक',
    'Customers':'ग्राहक','Suppliers':'आपूर्तिकर्ता','Bank Passbook':'बैंक पासबुक',
    'Employees & Payroll':'कर्मचारी और वेतन','Fixed Assets':'अचल संपत्तियां','Loans':'ऋण',
    'Company Expenses':'कंपनी के खर्च','Loss Register':'हानि रजिस्टर','GST & Taxes':'जीएसटी और कर',
    'India Compliance':'भारत अनुपालन','Reports':'रिपोर्ट','Profit & Loss':'लाभ और हानि',
    'Accounting':'लेखांकन','Settings':'सेटिंग्स','English':'अंग्रेज़ी','Hindi':'हिंदी',
    'Save':'सहेजें','Save Changes':'परिवर्तन सहेजें','Cancel':'रद्द करें','Close':'बंद करें',
    'Delete':'हटाएं','Edit':'संपादित करें','View':'देखें','Print':'प्रिंट करें',
    'Search':'खोजें','Filter':'फ़िल्टर','Refresh':'रीफ़्रेश करें','Retry':'फिर प्रयास करें',
    'Previous':'पिछला','Next':'अगला','Showing':'दिखाए जा रहे हैं','of':'में से',
    'Page':'पृष्ठ','Rows':'पंक्तियां','Loading…':'लोड हो रहा है…',
    'Loading...':'लोड हो रहा है...','No records found':'कोई रिकॉर्ड नहीं मिला',
    'Add':'जोड़ें','Add New':'नया जोड़ें','Create':'बनाएं','Update':'अपडेट करें',
    'Submit':'जमा करें','Download':'डाउनलोड करें','Export':'निर्यात करें',
    'Import':'आयात करें','Upload':'अपलोड करें','Select':'चुनें','Choose':'चुनें',
    'Name':'नाम','Date':'तारीख','Amount':'राशि','Total':'कुल','Balance':'शेष',
    'Status':'स्थिति','Type':'प्रकार','Description':'विवरण','Category':'श्रेणी',
    'Customer':'ग्राहक','Supplier':'आपूर्तिकर्ता','Product':'उत्पाद','Quantity':'मात्रा',
    'Rate':'दर','Price':'मूल्य','Tax':'कर','Invoice':'चालान','Bill':'बिल',
    'Paid':'भुगतान किया गया','Unpaid':'अवैतनिक','Pending':'लंबित','Overdue':'समय सीमा पार',
    'Cash':'नकद','Bank':'बैंक','Payment':'भुगतान','Payments':'भुगतान',
    'Cash Balance':'नकद शेष','Bank Balance':'बैंक शेष','Total Credit':'कुल जमा',
    'Total Debit':'कुल निकासी','Liquid Balance':'कुल उपलब्ध शेष',
    'Business Dashboard':'व्यवसाय डैशबोर्ड','Financial Year':'वित्तीय वर्ष',
    'Language & Currency':'भाषा और मुद्रा','Application Language':'ऐप की भाषा',
    'Transaction Currency':'लेन-देन की मुद्रा','Company Profile':'कंपनी प्रोफ़ाइल',
    'Company Name':'कंपनी का नाम','Address':'पता','Phone':'फ़ोन','Email':'ईमेल',
    'GSTIN':'जीएसटीआईएन','PAN':'पैन','Bank Name':'बैंक का नाम',
    'Account Number':'खाता संख्या','IFSC Code':'आईएफएससी कोड',
    'Products & Stock List':'उत्पाद और स्टॉक सूची','Add Product':'उत्पाद जोड़ें',
    'Add Customer':'ग्राहक जोड़ें','Add Supplier':'आपूर्तिकर्ता जोड़ें',
    'New Invoice':'नया चालान','Create Invoice':'चालान बनाएं','Invoice Number':'चालान संख्या',
    'Invoice Date':'चालान की तारीख','Due Date':'देय तिथि','Grand Total':'कुल योग',
    'Subtotal':'उप-योग','Taxable Value':'कर योग्य मूल्य','GST Amount':'जीएसटी राशि',
    'Stock':'स्टॉक','Available Stock':'उपलब्ध स्टॉक','Low Stock':'कम स्टॉक',
    'Stock Value':'स्टॉक मूल्य','Purchase':'खरीद','Sales':'बिक्री',
    'Sales Invoice':'बिक्री चालान','Purchase Bill':'खरीद बिल','Expenses':'खर्च',
    'Other Income':'अन्य आय','Net Profit':'शुद्ध लाभ','Gross Profit':'सकल लाभ',
    'Trial Balance':'ट्रायल बैलेंस','Balance Sheet':'बैलेंस शीट',
    'Profit & Loss Statement':'लाभ और हानि विवरण','Debit':'डेबिट','Credit':'क्रेडिट',
    'Opening Balance':'प्रारंभिक शेष','Closing Balance':'अंतिम शेष',
    'GST Summary':'जीएसटी सारांश','Output GST':'आउटपुट जीएसटी','Input ITC':'इनपुट आईटीसी',
    'Net Payable':'कुल देय','Credit Note':'क्रेडिट नोट','Debit Note':'डेबिट नोट',
    'Customer Name':'ग्राहक का नाम','Supplier Name':'आपूर्तिकर्ता का नाम',
    'Product Name':'उत्पाद का नाम','Invoice History':'चालान इतिहास',
    'No data available':'कोई डेटा उपलब्ध नहीं','Are you sure?':'क्या आप सुनिश्चित हैं?',
    'Required':'आवश्यक','Optional':'वैकल्पिक','Yes':'हां','No':'नहीं',
    'OK':'ठीक है','Search...':'खोजें...','Search…':'खोजें…',
    'All':'सभी','All Transactions':'सभी लेन-देन','All Products':'सभी उत्पाद',
    'Select Date':'तारीख चुनें','Select Customer':'ग्राहक चुनें',
    'Select Supplier':'आपूर्तिकर्ता चुनें','Select Product':'उत्पाद चुनें',
    'Customer Details':'ग्राहक विवरण','Supplier Details':'आपूर्तिकर्ता विवरण',
    'Invoice Details':'चालान विवरण','Payment Details':'भुगतान विवरण',
    'Company Expenses':'कंपनी के खर्च','Employees':'कर्मचारी',
    'Payroll':'वेतन','Fixed Asset Register':'अचल संपत्ति रजिस्टर',
    'Cash & Bank Passbook':'नकद और बैंक पासबुक','India Compliance Hub':'भारत अनुपालन केंद्र',
    'Tax Rate':'कर दर','Tax Details':'कर विवरण','Bank Details':'बैंक विवरण',
    'Account Details':'खाता विवरण','Payment History':'भुगतान इतिहास',
    'Save Successfully':'सफलतापूर्वक सहेजा गया','Please Select':'कृपया चुनें',
    'Are you sure you want to delete this?':'क्या आप इसे हटाना चाहते हैं?',
    'Loading data…':'डेटा लोड हो रहा है…',
    'No new changes. All data is already saved.':'कोई नया बदलाव नहीं है। सभी डेटा पहले से सुरक्षित है।',
    'Some changes are not saved yet.':'कुछ बदलाव अभी सेव नहीं हैं।',
    'Save your changes using the Save button in the relevant tab, then sign out again.': 'संबंधित टैब में सेव बटन से अपने बदलाव सहेजें, फिर दोबारा लॉगआउट करें।',
    'Signed out. The saved MySQL connection and automatic sign-in were removed from this browser.': 'लॉगआउट हो गया। इस ब्राउज़र से सहेजा गया MySQL कनेक्शन और अपने आप लॉगिन करने की जानकारी हटा दी गई है।',
    'First connect to MySQL, choose a database, and press Load Selected Database.':'पहले MySQL से जुड़कर database चुनें और Load Selected Database दबाएँ।',
    'Currency saved.':'मुद्रा सेव हो गई।',
    'Hindi enabled offline on this browser.':'इस ब्राउज़र में हिंदी ऑफ़लाइन सक्षम है।',
    'Language set to English.':'भाषा अंग्रेज़ी पर सेट है।'
  });
  const wordTranslations = Object.freeze({
    'a':'एक','an':'एक','the':'यह','this':'यह','that':'वह','these':'ये','those':'वे',
    'you':'आप','your':'आपका','we':'हम','all':'सभी','any':'कोई','each':'प्रत्येक',
    'and':'और','or':'या','but':'लेकिन','if':'यदि','then':'तब','with':'के साथ',
    'without':'के बिना','from':'से','to':'को','for':'के लिए','in':'में','on':'पर',
    'at':'पर','by':'द्वारा','as':'के रूप में','is':'है','are':'हैं','was':'था',
    'were':'थे','be':'हो','been':'रहा','being':'होना','have':'है','has':'है',
    'had':'था','do':'करें','does':'करता है','did':'किया','will':'होगा',
    'would':'होगा','can':'सकते हैं','could':'सकता है','should':'चाहिए',
    'must':'अवश्य','not':'नहीं','no':'नहीं','yes':'हाँ','please':'कृपया',
    'yet':'अभी','load':'लोड करें',
    'want':'चाहते हैं','need':'ज़रूरत','more':'अधिक','less':'कम','other':'अन्य',
    'new':'नया','old':'पुराना','current':'वर्तमान','previous':'पिछला','next':'अगला',
    'last':'अंतिम','first':'पहला','today':'आज','tomorrow':'कल','daily':'दैनिक',
    'weekly':'साप्ताहिक','monthly':'मासिक','quarterly':'तिमाही','annual':'वार्षिक',
    'year':'वर्ष','month':'महीना','day':'दिन','week':'सप्ताह','date':'तारीख',
    'time':'समय','period':'अवधि','financial':'वित्तीय','name':'नाम','number':'संख्या',
    'details':'विवरण','description':'विवरण','address':'पता','phone':'फ़ोन',
    'email':'ईमेल','code':'कोड','reference':'संदर्भ','remarks':'टिप्पणी',
    'note':'नोट','notes':'नोट्स','item':'वस्तु','items':'वस्तुएँ','entry':'प्रविष्टि',
    'entries':'प्रविष्टियाँ','record':'रिकॉर्ड','records':'रिकॉर्ड','result':'परिणाम',
    'results':'परिणाम','list':'सूची','page':'पृष्ठ','rows':'पंक्तियाँ','showing':'दिखाए जा रहे हैं',
    'found':'मिला','available':'उपलब्ध','selected':'चयनित','select':'चुनें',
    'choose':'चुनें','required':'आवश्यक','optional':'वैकल्पिक',
    'add':'जोड़ें','added':'जोड़ा गया','create':'बनाएँ','created':'बनाया गया',
    'edit':'संपादित करें','update':'अपडेट करें','updated':'अपडेट किया गया',
    'save':'सहेजें','saved':'सहेजा गया','delete':'हटाएँ','deleted':'हटाया गया',
    'remove':'हटाएँ','cancel':'रद्द करें','close':'बंद करें','open':'खोलें',
    'view':'देखें','print':'प्रिंट करें','search':'खोजें','filter':'फ़िल्टर',
    'refresh':'रीफ़्रेश करें','retry':'फिर प्रयास करें','submit':'जमा करें',
    'download':'डाउनलोड करें','export':'निर्यात करें','import':'आयात करें',
    'upload':'अपलोड करें','send':'भेजें','copy':'कॉपी करें','clear':'साफ़ करें',
    'reset':'रीसेट करें','apply':'लागू करें','generate':'बनाएँ','preview':'पूर्वावलोकन',
    'calculate':'गणना करें','scan':'स्कैन करें','verify':'सत्यापित करें',
    'connect':'कनेक्ट करें','backup':'बैकअप','restore':'पुनर्स्थापित करें',
    'success':'सफलता','successful':'सफल','failed':'विफल','failure':'विफलता',
    'error':'त्रुटि','warning':'चेतावनी','loading':'लोड हो रहा है','processing':'प्रक्रिया जारी है',
    'active':'सक्रिय','inactive':'निष्क्रिय','enabled':'सक्षम','disabled':'अक्षम',
    'complete':'पूर्ण','completed':'पूरा हुआ','pending':'लंबित','approved':'स्वीकृत',
    'rejected':'अस्वीकृत','paid':'भुगतान किया गया','unpaid':'अवैतनिक',
    'overdue':'समय-सीमा पार','locked':'लॉक किया गया','unlocked':'अनलॉक किया गया',
    'total':'कुल','net':'शुद्ध','gross':'सकल','amount':'राशि','value':'मूल्य',
    'balance':'शेष','opening':'प्रारंभिक','closing':'अंतिम',
    'minimum':'न्यूनतम','maximum':'अधिकतम','rate':'दर','price':'कीमत','cost':'लागत',
    'quantity':'मात्रा','unit':'इकाई','type':'प्रकार','status':'स्थिति',
    'category':'श्रेणी','source':'स्रोत','target':'लक्ष्य','mode':'मोड',
    'customer':'ग्राहक','customers':'ग्राहक','supplier':'आपूर्तिकर्ता',
    'suppliers':'आपूर्तिकर्ता','product':'उत्पाद','products':'उत्पाद',
    'employee':'कर्मचारी','employees':'कर्मचारी','company':'कंपनी',
    'business':'व्यवसाय','branch':'शाखा','warehouse':'गोदाम',
    'invoice':'चालान','invoices':'चालान','bill':'बिल','bills':'बिल',
    'payment':'भुगतान','payments':'भुगतान','purchase':'खरीद','sales':'बिक्री',
    'income':'आय','expense':'खर्च','expenses':'खर्च','salary':'वेतन','payroll':'वेतन',
    'cash':'नकद','bank':'बैंक','account':'खाता','accounts':'खाते','ledger':'बहीखाता',
    'debit':'डेबिट','credit':'क्रेडिट','profit':'लाभ','loss':'हानि',
    'tax':'कर','taxes':'कर','gst':'जीएसटी','cgst':'सीजीएसटी','sgst':'एसजीएसटी',
    'igst':'आईजीएसटी','tds':'टीडीएस','tcs':'टीसीएस','itc':'आईटीसी',
    'gstin':'जीएसटीआईएन','pan':'पैन','ifsc':'आईएफएससी','upi':'यूपीआई',
    'hsn':'एचएसएन','sac':'एसएसी','pf':'पीएफ','msme':'एमएसएमई',
    'taxable':'कर योग्य','payable':'देय','outstanding':'बकाया','turnover':'टर्नओवर',
    'interest':'ब्याज','deduction':'कटौती','capital':'पूंजी','asset':'संपत्ति',
    'assets':'संपत्तियाँ','liability':'देयता','liabilities':'देयताएँ',
    'stock':'स्टॉक','inventory':'इन्वेंटरी','transfer':'स्थानांतरण','return':'रिटर्न',
    'summary':'सारांश','report':'रिपोर्ट','reports':'रिपोर्ट','register':'रजिस्टर',
    'section':'धारा','act':'अधिनियम','days':'दिन',
    'before':'पहले','after':'बाद','per':'प्रति','within':'के भीतर',
    'verified':'सत्यापित','recorded':'दर्ज','eligible':'पात्र','transport':'परिवहन',
    'provision':'प्रावधान','book':'खाता-बही','cheque':'चेक','challan':'चालान',
    'database':'डेटाबेस','mysql':'MySQL','api':'API','csv':'CSV','barcode':'बारकोड',
    'data':'डेटा','e':'ई','income-tax':'आयकर','e-way':'ई-वे','gstr':'जीएसटीआर','fy':'वित्तीय वर्ष',
    'sec':'सेकंड','times':'बार','join':'जोड़ें','rule':'नियम','tab':'टैब',
    'money':'धन','input':'इनपुट','output':'आउटपुट','supply':'आपूर्ति',
    'taxpayer':'करदाता','discount':'छूट','field':'फ़ील्ड','fields':'फ़ील्ड',
    'label':'लेबल','labels':'लेबल','rates':'दरें','automatic':'स्वचालित',
    'connection':'कनेक्शन','changes':'बदलाव','currency':'मुद्रा',
    'language':'भाषा','browser':'ब्राउज़र','offline':'ऑफ़लाइन','safe':'सुरक्षित',
    'goods':'माल','percentage':'प्रतिशत','percent':'प्रतिशत','exempt':'छूट प्राप्त',
    'exemption':'छूट','registration':'पंजीकरण','settings':'सेटिंग्स',
    'dashboard':'डैशबोर्ड','loan':'ऋण','loans':'ऋण','fixed':'स्थिर',
    'liquid':'तरल','trial':'ट्रायल','sheet':'शीट','average':'औसत',
    'margin':'मार्जिन','compliance':'अनुपालन','units':'इकाइयाँ',
    'loading data':'डेटा लोड हो रहा है'
  });
  const englishWords = new Map();
  const interfacePhrases = {
    'Application settings saved.': 'ऐप की सेटिंग्स सहेज दी गईं।',
    'Company profile exceeds the MySQL size limit. Use smaller branding images.': 'कंपनी प्रोफ़ाइल का आकार MySQL की सीमा से अधिक है। लोगो, हस्ताक्षर या क्यूआर कोड की छोटी फ़ाइलें इस्तेमाल करें।',
    'Support ticket submitted.': 'सपोर्ट टिकट भेज दिया गया।',
    'Support ticket approved.': 'सपोर्ट टिकट स्वीकृत हो गया।',
    'Owner': 'मालिक',
    'Created By': 'बनाने वाला',
    'Checking database…': 'डेटाबेस की जाँच हो रही है…',
    'Import .db': '.db आयात करें',
    'Preparing import…': 'आयात तैयार हो रहा है…',
    'Uploading backup…': 'बैकअप अपलोड हो रहा है…',
    'Saving records to MySQL…': 'रिकॉर्ड MySQL में सहेजे जा रहे हैं…',
    'Backup uploaded · Saving to MySQL…': 'बैकअप अपलोड पूरा · MySQL में सेव जारी…',
    'Importing records…': 'रिकॉर्ड आयात हो रहे हैं…',
    'Finishing import…': 'आयात पूरा हो रहा है…',
    'Import complete': 'आयात पूरा',
    'Import failed': 'आयात विफल',
    'Sign in to this database before importing a backup.': 'बैकअप आयात करने से पहले इसी डेटाबेस में लॉगिन करें।',
    'Save pending changes before importing a backup.': 'बैकअप आयात करने से पहले लंबित बदलाव सहेजें।',
    'The database or financial year changed. Open Import .db again.': 'डेटाबेस या वित्तीय वर्ष बदल गया है। .db आयात फिर से खोलें।',
    'Active account': 'सक्रिय खाता',
    'Set Time': 'समय सेट करें',
    'Save Time': 'समय सहेजें',
    'Choose two different working hours, or leave both blank.': 'शुरू और खत्म होने के अलग-अलग समय चुनें, या दोनों खाली छोड़ें।',
    'Activate': 'सक्रिय करें',
    'Deactivate': 'निष्क्रिय करें',
    'Working hours start (IST)': 'काम शुरू होने का समय (IST)',
    'Working hours end (IST)': 'काम खत्म होने का समय (IST)',
    'Leave both times blank for access all day. If the end is earlier than the start, access continues past midnight.': 'पूरे दिन की अनुमति के लिए दोनों समय खाली रखें। समाप्ति का समय शुरू होने से पहले है तो अनुमति आधी रात के बाद तक रहेगी।',
    'Client access is inactive or the working hours have ended.': 'क्लाइंट खाता निष्क्रिय है या काम का समय खत्म हो गया है।',
    'Client access is inactive or outside working hours.': 'क्लाइंट खाता निष्क्रिय है या अभी काम का समय नहीं है।',
    'Too many incorrect sign-in attempts. Try again in about {minutes} min.': 'कई बार गलत लॉगिन हुआ है। लगभग {minutes} मिनट बाद फिर कोशिश करें।',
    'Filter by account': 'खाते के अनुसार फ़िल्टर करें',
    "Ticket #": "टिकट #",
    "Category:": "श्रेणी:",
    "Date:": "दिनांक:",
    "Resolved": "हल हो गया",
    "Under review": "समीक्षा जारी",
    "The owner resolved this ticket.": "ओनर द्वारा इस अनुरोध को स्वीकृत और निस्तारित कर दिया गया है।",
    "Write a message to the owner…": "ओनर को संदेश या अतिरिक्त विवरण लिखें...",
    "Attach a file": "फ़ाइल जोड़ें",
    "Send message": "संदेश भेजें",
    "Could not load the ticket.": "टिकट लोड नहीं हो सका।",
    "Client Support": "क्लाइंट सहायता",
    "Send a support request or chat with the owner.": "गलत प्रविष्टि सुधार, स्पष्टीकरण हेतु ओनर को विवरण भेजें और 1-on-1 चैट करें।",
    "New support ticket": "नया सहायता टिकट",
    "Your name *": "आपका नाम / पहचान *",
    "Enter your name": "उदा. राहुल शर्मा",
    "Category *": "समस्या श्रेणी (Category) *",
    "Invoice correction": "गलत बिल / प्रविष्टि सुधार",
    "Payment correction": "भुगतान प्रविष्टि संशोधन",
    "Bank reconciliation": "बैंक पासबुक / मिलान सुधार",
    "Stock or purchase correction": "स्टॉक या खरीद बिल सुधार",
    "Other support": "अन्य सहायता व पूछताछ",
    "Subject *": "विषय / शीर्षक (Subject) *",
    "Enter a short subject": "उदा. बिल संख्या INV-2026-004 में गलत पार्टी का नाम दर्ज हो गया है",
    "Description *": "विस्तृत विवरण (Comment / What went wrong?) *",
    "Describe the issue…": "कृपया स्पष्ट रूप से लिखें कि क्या गलती हुई है और सही प्रविष्टि क्या होनी चाहिए...",
    "Submit ticket": "टिकट सबमिट करें",
    "Your tickets": "आपके पिछले टिकट व 1-on-1 चैट",
    "Last updated:": "अंतिम अपडेट:",
    "Messages:": "संदेश:",
    "Open chat": "चैट खोलें",
    "No tickets yet.": "अभी तक कोई टिकट दर्ज नहीं किया गया है। ऊपर दिए गए फॉर्म से अपनी समस्या दर्ज करें।",
    "Could not load support tickets.": "सहायता टिकट लोड करने में त्रुटि हुई।",
    "Please enter a ticket subject.": "कृपया टिकट का विषय (Subject) दर्ज करें।",
    "Please describe the issue.": "कृपया समस्या का विस्तृत विवरण (Comment/Description) लिखें।",
    "Support ticket submitted.": "टिकट दर्ज कर दिया गया है।",
    "Could not submit the ticket.": "टिकट दर्ज नहीं हो सका।",
    "Enter a message or attach a file.": "कृपया संदेश लिखें या कोई फ़ाइल संलग्न करें।",
    "Could not send the message.": "संदेश नहीं भेजा जा सका।",
    "Client:": "क्लाइंट:",
    "The client has been notified.": "क्लाइंट को समाधान की पुष्टि भेज दी गई है।",
    "Write a reply to the client…": "क्लाइंट को जवाब लिखें...",
    "Send reply": "क्लाइंट को उत्तर भेजें",
    "Client Support Hub": "क्लाइंट सहायता केंद्र",
    "Review client tickets, reply and resolve issues.": "क्लाइंट की गलत प्रविष्टियों के सुधार अनुरोध, संदेश, PDF/चित्र देखें और समस्या हल होने पर स्वीकृत करें।",
    "Open tickets": "खुले / लंबित टिकट",
    "Resolved tickets": "स्वीकृत व हल किए गए",
    "All tickets": "📋 सभी टिकट",
    "Ticket / Date": "टिकट # / दिनांक",
    "Client details": "क्लाइंट विवरण",
    "Category and subject": "श्रेणी व विषय",
    "Actions": "कार्य",
    "Showing:": "दिखाए जा रहे हैं:",
    " / total ": " / कुल ",
    "Page ": "पृष्ठ ",
    "No tickets in this category.": "इस श्रेणी में कोई टिकट उपलब्ध नहीं है।",
    "Support ticket approved.": "टिकट सफलतापूर्वक स्वीकृत कर दिया गया है।",
    "Could not resolve the ticket.": "टिकट स्वीकृत नहीं हो सका।",
    "Ticket list": "टिकट सूची",
    "No open tickets.": "कोई खुला टिकट नहीं है।",
    "Approve and resolve": "स्वीकृत करके हल करें",
    "Resolve this ticket?": "यह टिकट हल किया गया मानें?",
    'Support notifications': 'सहायता की सूचनाएँ',
    'Open support desk': 'सहायता केंद्र खोलें',
    'Ticket': 'टिकट',
    'Ticket / Date': 'टिकट / तारीख',
    'Messages': 'संदेश',
    'Unread': 'अपठित',
    'All company records': 'कंपनी की सभी प्रविष्टियाँ',
    'Show all company records': 'कंपनी की सभी प्रविष्टियाँ दिखाएँ',
    'Account activity': 'खाते की गतिविधि',
    'Read-only activity view': 'सिर्फ़ देखने के लिए',
    'Loading account activity…': 'खाते की गतिविधि लोड हो रही है…',
    'No attributed records found.': 'इस खाते की पहचान वाली कोई प्रविष्टि नहीं मिली।',
    'Entries by record type': 'प्रकार के अनुसार प्रविष्टियाँ',
    'Recorded value': 'दर्ज राशि',
    'Record type': 'प्रविष्टि का प्रकार',
    'Choose a record type': 'प्रविष्टि का प्रकार चुनें',
    'No clients found.': 'कोई क्लाइंट नहीं मिला।',
    'Upload photo': 'फ़ोटो लगाएँ',
    'Change photo': 'फ़ोटो बदलें',
    'Remove photo': 'फ़ोटो हटाएँ',
    'Remove your profile photo?': 'अपनी प्रोफ़ाइल फ़ोटो हटाएँ?',
    'Profile photo saved.': 'प्रोफ़ाइल फ़ोटो सहेज दी गई।',
    'Profile photo removed.': 'प्रोफ़ाइल फ़ोटो हटा दी गई।',
    'Choose a JPEG, PNG or WebP photo under 15 MB.': '15 MB से छोटी JPEG, PNG या WebP फ़ोटो चुनें।',
    'Preparing download…': 'डाउनलोड तैयार हो रहा है…',
    'Downloading data…': 'डेटा डाउनलोड हो रहा है…',
    'Loading dashboard…': 'डैशबोर्ड लोड हो रहा है…',
    'Loading charts…': 'चार्ट लोड हो रहे हैं…',
    'Loading invoices…': 'इनवॉइस लोड हो रहे हैं…',
    'Loading products…': 'उत्पाद लोड हो रहे हैं…',
    'Loading customers…': 'ग्राहक लोड हो रहे हैं…',
    'vs yesterday': 'कल की तुलना में',
    'vs same days last month': 'पिछले महीने की समान अवधि से',
    'Bill To': 'बिल प्राप्तकर्ता',
    'Supply Details': 'आपूर्ति का विवरण',
    'Taxable': 'कर योग्य मूल्य',
    'Payable Balance in Words': 'देय राशि शब्दों में',
    'Payable Balance': 'देय शेष राशि',
    'Items Taxable Value': 'आइटम का कर योग्य मूल्य',
    'Items Total (incl. GST)': 'आइटम का कुल मूल्य (जीएसटी सहित)',
    'Invoice Total': 'चालान का कुल योग',
    'Total After TDS': 'टीडीएस के बाद कुल राशि',
    'Delete This Database': 'यह डेटाबेस हटाएँ',
    'Sign in as the owner of this database to delete it.': 'यह डेटाबेस हटाने के लिए इसके मालिक के खाते से लॉगिन करें।',
    'Client Name': 'क्लाइंट का नाम',
    'Unknown': 'अज्ञात',
    'Enter a client name of up to 150 characters.': 'क्लाइंट का नाम दर्ज करें। अधिकतम 150 अक्षर।',
    'You': 'आप',
    'Please enter a ticket subject.': 'कृपया टिकट का विषय दर्ज करें।',
    'Please describe the issue.': 'कृपया समस्या का विवरण दें।',
    'Enter a message or attach a file.': 'संदेश लिखें या फ़ाइल जोड़ें।',
    'The owner reviewed and approved this ticket.': 'मालिक ने टिकट की समीक्षा करके उसे स्वीकृत कर दिया।',
    'Loss entry saved.': 'हानि की प्रविष्टि सहेजी गई।',
    'Other income entry saved.': 'अन्य आय की प्रविष्टि सहेजी गई।',
    'Customer saved.': 'ग्राहक सहेजा गया।',
    'Invoice saved.': 'चालान सहेजा गया।',
    'TDS calculated.': 'टीडीएस की गणना हो गई।',
    'Contra voucher saved.': 'कॉन्ट्रा वाउचर सहेजा गया।',
    'Journal voucher saved.': 'जर्नल वाउचर सहेजा गया।',
    'Accounting period locked.': 'लेखांकन अवधि लॉक कर दी गई।',
    'changes saved to MySQL.': 'बदलाव मायएसक्यूएल में सहेजे गए।',
    'Remember me on this browser': 'इस ब्राउज़र पर मेरा लॉगिन याद रखें',
    'Select a BillCraft database': 'बिलक्राफ्ट डेटाबेस चुनें',
    'Select a BillCraft database from the list.': 'सूची से बिलक्राफ्ट डेटाबेस चुनें।',
    'MySQL connected. Create your first BillCraft database.': 'मायएसक्यूएल से कनेक्शन हो गया। अपना पहला बिलक्राफ्ट डेटाबेस बनाएँ।',
    'Create BillCraft Database': 'बिलक्राफ्ट डेटाबेस बनाएँ',
    'Delete Selected Database': 'चुना हुआ डेटाबेस हटाएँ',
    'Delete Database': 'डेटाबेस हटाएँ',
    'Permanently Delete': 'स्थायी रूप से हटाएँ',
    'Type the database name to confirm *': 'पुष्टि के लिए डेटाबेस का नाम लिखें *',
    'Owner Password *': 'ओनर का पासवर्ड *',
    'Enter owner account password': 'ओनर खाते का पासवर्ड लिखें',
    'Incorrect owner password. Database deletion was cancelled.': 'ओनर का पासवर्ड गलत है। डेटाबेस हटाना रद्द हुआ।',
    'This database has no owner account. Confirm deletion by typing its exact name.': 'इस डेटाबेस का ओनर खाता नहीं है। हटाने की पुष्टि के लिए उसका पूरा नाम लिखें।',
    'Client accounts cannot delete records. Contact the owner through the support desk.': 'क्लाइंट खाते रिकॉर्ड नहीं हटा सकते। सपोर्ट डेस्क से ओनर से संपर्क करें।',
    "First-time setup: save the provider, model and API key.": "पहली बार सेटअप: provider, model और API key सेव करें।",
    "AI settings saved securely for this account.": "AI settings इस खाते के लिए सुरक्षित रूप से सेव हुईं।",
    "Response from an alternative Gemini model:": "वैकल्पिक Gemini मॉडल से जवाब मिला:",
    "Error:": "त्रुटि:",
    "New Pro Forma Invoice": "नया प्रोफ़ॉर्मा इनवॉइस",
    "New Customer Draft": "नया ग्राहक ड्राफ्ट (New Customer)",
    "New Supplier Draft": "नया सप्लायर ड्राफ्ट (New Supplier)",
    "Item Details": "आइटम विवरण",
    "No items": "कोई आइटम नहीं",
    "Select Customer:": "ग्राहक चुनें (Select Customer):",
    "Choose customer": "ग्राहक चुनें / Choose customer",
    "Match Stock Product": "स्टॉक उत्पाद मिलान",
    "Select product": "उत्पाद चुनें / Select product",
    "Review Preview": "विवरण और प्रीव्यू जांचें (Review Preview)",
    "Preparing preview…": "प्रीव्यू तैयार हो रहा है...",
    "Loans": "लोन",
    "Principal, interest and repayments": "मूल राशि, ब्याज और भुगतान",
    "Record Loan Received": "लोन प्राप्ति दर्ज करें",
    "Active Loan Principal Outstanding": "सक्रिय लोन का मूल बकाया",
    "Estimated Interest Outstanding": "अनुमानित बकाया ब्याज",
    "Total Due · Based on Available Rates": "कुल बकाया · उपलब्ध दरों के आधार पर",
    "Estimated Total Due Including Interest": "ब्याज सहित अनुमानित कुल बकाया",
    "Interest Expense Recorded This Financial Year": "इस वित्त वर्ष का दर्ज ब्याज खर्च",
    "Active Loans": "सक्रिय लोन",
    "Estimated interest uses the recorded annual rate, interest-free period and actual days divided by 365 on the reducing principal. Recorded interest payments reduce the estimate.": "ब्याज का अनुमान दर्ज वार्षिक दर, ब्याज-मुक्त अवधि और घटते मूलधन पर वास्तविक दिनों / 365 से निकलता है। दर्ज ब्याज भुगतान अनुमानित बकाये से घटता है।",
    "loans are missing interest terms.": "लोन की ब्याज शर्तें दर्ज होना बाकी हैं।",
    "Date": "तारीख",
    "Lender": "ऋणदाता",
    "Principal Outstanding": "मूल बकाया",
    "Annual Rate": "वार्षिक दर",
    "Interest-Free Days": "ब्याज-मुक्त दिन",
    "Estimated Interest (Reference Only)": "अनुमानित ब्याज (केवल संदर्भ)",
    "Total Including Interest": "ब्याज सहित कुल",
    "Actions": "कार्रवाई",
    "Not Recorded": "दर्ज नहीं",
    "Interest starts": "ब्याज शुरू",
    "Payment": "भुगतान",
    "Edit": "संपादित करें",
    "No active loans.": "कोई सक्रिय लोन नहीं है।",
    "Loading loans.": "लोन लोड हो रहे हैं।",
    "Edit Loan Entry": "लोन एंट्री संपादित करें",
    "Loan Repayment": "लोन भुगतान",
    "Loan Receipt": "लोन प्राप्ति",
    "Principal Paid (₹)": "चुकाया मूलधन (₹)",
    "Principal Amount (₹)": "मूल राशि (₹)",
    "Payment Method": "भुगतान माध्यम",
    "Actual Bank Interest Paid (₹)": "वास्तव में चुकाया बैंक ब्याज (₹)",
    "Total Bank Payment": "कुल बैंक भुगतान",
    "Agreed Annual Interest Rate (%)": "समझौते की वार्षिक ब्याज दर (%)",
    "Agreed Interest-Free Days": "समझौते के ब्याज-मुक्त दिन",
    "Reference / Note": "संदर्भ / नोट",
    "Save": "सहेजें",
    "Could not save the loan entry.": "लोन की एंट्री सहेजी नहीं जा सकी।",
    "Loan entry saved.": "लोन की एंट्री सहेजी गई।",
    "MSME Payment Alert": "एमएसएमई भुगतान अलर्ट",
    "bills are due within two days. Principal outstanding": "बिल अगले दो दिनों में देय हैं। मूल बकाया",
    "View Bills": "बिल देखें",
    "days overdue": "दिन की देरी",
    "Due Today": "आज देय",
    "days remaining": "दिन बाकी",
    "Verification Pending": "सत्यापन बाकी",
    "Rate history unavailable": "दर का इतिहास उपलब्ध नहीं",
    "Calculation Pending": "गणना बाकी",
    "Pay Principal": "मूल राशि चुकाएँ",
    "MSME 15/45-Day Payment Tracker": "एमएसएमई 15/45 दिन भुगतान ट्रैकर",
    "MSME 15/45 Days": "एमएसएमई 15/45 दिन",
    "Supplier Directory": "सप्लायर सूची",
    "Supplier": "सप्लायर",
    "Bill": "बिल",
    "Acceptance Date": "स्वीकृति",
    "Due Date": "देय तारीख",
    "Estimated Interest": "अनुमानित ब्याज",
    "Estimated Total": "अनुमानित कुल",
    "Status / Tax Provision": "स्थिति / कर प्रावधान",
    "No outstanding MSME bills.": "कोई बकाया एमएसएमई बिल नहीं है।",
    "Total Across All Pages": "सभी पेजों का योग",
    "Available Interest": "उपलब्ध ब्याज",
    "Partial Total": "आंशिक कुल",
    "bills are excluded from the interest total because rate data is missing.": "बिलों का ब्याज इस योग में शामिल होना बाकी है।",
    "MSME Bills": "एमएसएमई बिल",
    "Outstanding bills from micro and small suppliers. Under Section 15 the agreed written term may be up to 45 days from acceptance or deemed acceptance. The period is 15 days without a written agreement.": "सूक्ष्म और लघु सप्लायरों के बकाया बिल। धारा 15 के तहत स्वीकृति या मानी गई स्वीकृति से, लिखित समझौता होने पर तय अवधि अधिकतम 45 दिन है। लिखित समझौते के बिना 15 दिन की अवधि लागू है।",
    "Section 16 interest is estimated on outstanding principal at three times the RBI Bank Rate, compounded monthly. Estimates for suppliers awaiting verification are provisional.": "धारा 16 का अनुमान बची हुई मूल राशि पर लागू आरबीआई बैंक दर की तीन गुना वार्षिक दर और मासिक चक्रवृद्धि से निकलता है। जिन सप्लायरों का सत्यापन बाकी है, उनके लिए ब्याज अस्थायी अनुमान है।",
    "For late payments, deduction in the year of actual payment is governed by Section 43B(h) for earlier tax years and Section 37(2)(g) for tax years beginning from 1 April 2026.": "देरी से चुकाई गई राशि पर पुराने कर वर्षों में धारा 43B(h) और 1 अप्रैल 2026 से शुरू होने वाले कर वर्षों में धारा 37(2)(g) के तहत वास्तविक भुगतान के वर्ष में कटौती का नियम लागू होता है।",
    "GST Correction": "जीएसटी सुधार",
    "Corporate Tax Regime": "कॉर्पोरेट कर व्यवस्था",
    "Regular Corporate Income Tax Rate (%)": "सामान्य कॉर्पोरेट आयकर दर (%)",
    "Surcharge (%) · Leave blank to use the selected regime rate": "अधिभार (%) · खाली रखने पर चुनी हुई व्यवस्था की दर",
    "Regular": "सामान्य",
    "Ask about your business, reports, or records": "व्यापार, रिपोर्ट या रिकॉर्ड के बारे में लिखें",
    "Preparing a response…": "जवाब तैयार हो रहा है…",
    "Set your AI provider API key. The key is encrypted for your account. Records relevant to your question may be sent to your selected provider.": "अपनी AI provider की API key सेट करें। यह key आपके खाते के लिए encrypted रूप में सेव होगी। सवाल से जुड़े रिकॉर्ड चुने गए provider को भेजे जा सकते हैं।",
    "Enter a new key or leave blank to keep the current key": "नया key दें; खाली छोड़ने पर मौजूदा key रहेगी",
    "Ask about your business, reports, or records…": "व्यापार, रिपोर्ट या रिकॉर्ड के बारे में पूछें…",
    "Actual MSME Interest Paid (₹)": "वास्तव में चुकाया एमएसएमई ब्याज (₹)",
    "Refresh this supplier's balance and try again.": "इस सप्लायर का बकाया रीफ़्रेश करके फिर प्रयास करें।",
    "AI can only read records in a read-only client account.": "रीड-ओनली क्लाइंट में एआई केवल रिकॉर्ड पढ़ सकता है।",
    "AI can only read records in this client account.": "इस क्लाइंट खाते में एआई केवल रिकॉर्ड पढ़ सकता है।",
    "Only the owner can edit loans.": "केवल ओनर लोन संपादित कर सकता है।",
    "Hindi enabled offline on this browser.": "इस ब्राउज़र में हिंदी चालू है।",
  };
  const englishPhrases = new Map();
  const allTranslations = {...dictionary, ...wordTranslations};
  for (const [source, translated] of Object.entries(allTranslations)) {
    englishPhrases.set(source.replace(/\s+/g, ' ').trim().toLocaleLowerCase(), translated);
    if (!/\s/.test(source)) englishWords.set(source.toLocaleLowerCase(), translated);
  }
  const hindiWords = new Map();
  const hindiPhrases = new Map();
  for (const [source, translated] of Object.entries(allTranslations)) {
    const key = translated.replace(/\s+/g, ' ').trim().toLocaleLowerCase();
    if (/\s/.test(translated)) hindiPhrases.set(key, source);
    else hindiWords.set(key, source);
  }
  for (const [source, translated] of Object.entries({
    'से':'from','नहीं':'not','में':'in','पर':'on','के':'of','का':'of','की':'of',
    'और':'and','पहले':'before','करें':'do','है':'is','हैं':'are','हो':'be',
    'इस':'this','ही':'only','अलग':'separate','लिए':'for','होने':'being',
    'हुआ':'done','हुई':'done','दर्ज':'recorded','माल':'goods',
    'नया':'new','हर':'each','दिन':'day','कोई':'no','भुगतान':'payment',
    'करने':'to','चुनें':'select','रहे':'being','यहाँ':'here','स्कैन':'scan',
    'महीने':'months','कुल':'total','विवरण':'details','नाम':'name','स्टॉक':'stock',
    'सेव':'save','अपने':'your','सका':'could','खोज':'search','बारकोड':'barcode',
    'चालान':'invoice','इस्तेमाल':'use','रेट':'rate','हानि':'loss','अभी':'now',
    'लिखित':'written','लिया':'taken','अवधि':'period','दोबारा':'again','गया':'done',
    'खाता':'account','कितने':'how many','ग्राहक':'customer','आप':'you','किए':'done',
    'मिला':'found','करके':'after','अनुपात':'ratio','सूची':'list','पुराने':'old',
    'शुरू':'start','तारीख':'date','लोड':'load','फिर':'again','पूँजी':'capital',
    'तलपट':'trial balance','रहा':'being','बाद':'after','अन्य':'other','लिखें':'enter',
    'रिकॉर्ड':'record','समझौते':'agreement','अधिकतम':'maximum','सही':'correct',
    'सकती':'can','तहत':'under','मिलान':'match','अनिवार्य':'required','स्वतः':'automatically',
    'चुका':'already','आय':'income','दूसरे':'other','आयकर':'income tax','रही':'remaining',
    'वापस':'back','रखें':'keep','खत्म':'finished','कब':'when','हटाया':'deleted',
    'पुराना':'old','आपके':'your','नियम':'rule','भी':'also','बिल':'bill','तक':'until',
    'कैमरे':'camera','होगा':'will be','नीचे':'below','इनवॉइस':'invoice','कर':'tax',
    'सकते':'can','मौजूद':'exists','पत्र':'letter','होना':'be','डेटा':'data',
    'उसी':'same','संपत्तियां':'assets','ऊपर':'above','दायित्व':'liability',
    'संबंधित':'related','राशि':'amount','सरकारी':'government','नंबर':'number',
    'सभी':'all','ऋण':'loan','मिली':'received','आधार':'basis','सुरक्षित':'safe',
    'बदलाव':'changes','सहेजें':'save','सहेजा':'saved','सक्षम':'enabled',
    'ऑफ़लाइन':'offline','ब्राउज़र':'browser','भाषा':'language','मुद्रा':'currency',
    'पहुँच':'access','जुड़कर':'connect','दबाएँ':'press','चुनने':'selecting',
    'हटाएँ':'delete','संपादित':'edit','प्रविष्टि':'entry','वित्तीय':'financial',
    'मासिक':'monthly','वार्षिक':'annual','लेखा':'accounting','लेन-देन':'transaction'
  })) {
    hindiWords.set(source.toLocaleLowerCase(), translated);
  }
  for (const [source, translated] of Object.entries({
    'अंतरण':'transfer','अगले':'next','अतिरिक्त':'additional','अनुसार':'according',
    'अप्रैल':'April','अर्थ':'meaning','असर':'effect','आ':'come','आंकड़े':'figures',
    'आएँगे':'will come','आएगा':'will come','आती':'comes','आधारित':'based',
    'आया':'came','आहरण':'withdrawal','इतना':'this much','इन':'these',
    'इससे':'from this','उन्हें':'them','उपयोग':'use','उस':'that','उसका':'its',
    'उसकी':'its','उसे':'it','एंट्री':'entry','ऑटोमैटिक':'automatic','कई':'many',
    'कटेगा':'will be deducted','करतीं':'do','करना':'do','करेगा':'will do',
    'कानूनी':'legal','कार्यशील':'active','कार्रवाई':'action','कि':'that',
    'कितना':'how much','किया':'done','किस':'which','किसी':'any','कुछ':'some',
    'केवल':'only','कैटलॉग':'catalog','कैलेंडर':'calendar','कोशिश':'try','कौन':'who',
    'क्लिक':'click','क्षतिग्रस्त':'damaged','खुला':'open','खुलेंगे':'will open',
    'खुलेगा':'will open','खुलेगी':'will open','खोलकर':'after opening','खोलें':'open',
    'गई':'went','गए':'went','गिनी':'counted','गुना':'times','घटाती':'reduces',
    'घटाने':'deducting','चार्ट':'chart','चालू':'active','चाहिए':'should',
    'चुकी':'already','चोरी':'theft','छोड़ता':'leaves','जगह':'place',
    'जनरेट':'generate','जरूरी':'required','जाँच':'check','जाँचें':'check',
    'जाएगा':'will go','जाएगी':'will go','जानकारी':'information','जितनी':'as many',
    'जिनमें':'in which','जुड़ता':'is added','जुड़ते':'are added','जुड़ा':'connected',
    'जुड़े':'connected','जुड़ेगा':'will be added','जुड़ेगी':'will be added',
    'जैसे':'such as','जोड़':'add','जोड़ने':'adding','जोड़ा':'added','जोड़े':'add',
    'टैक्स':'tax','डिफ़ॉल्ट':'default','डिस्पैच':'dispatch','तथा':'and',
    'तभी':'only then','तरलता':'liquidity','तरह':'type','तरीका':'method',
    'तारीख़वार':'date-wise','तुरंत':'immediately','तुलन':'comparison','तो':'then',
    'त्वरित':'quick','दावा':'claim','दिए':'given','दिख':'appear','दिखाई':'visible',
    'दिखाएँ':'show','दिखाता':'shows','दिखाया':'shown','दिखेंगी':'will appear',
    'दिखेगा':'will appear','दिखेगी':'will appear','दिया':'given','दी':'given',
    'देंगे':'will give','देखें':'view','देनदारियां':'liabilities','देनदारी':'liability',
    'देना':'give','देने':'giving','देर':'late','न':'not','नई':'new','नामे':'debit',
    'निकलेगा':'will come out','निकलेगी':'will come out','निकालेगा':'will withdraw',
    'निर्भर':'depends','नुकसान':'loss','ने':'by','पढ़':'read','पढ़ने':'reading',
    'पात्रता':'eligibility','पाने':'getting','पाया':'found','पास':'with',
    'पुष्टि':'confirmation','पूरी':'complete','पेनल्टी':'penalty','पैसा':'money',
    'पोर्टल':'portal','पोस्ट':'post','प्रमाणित':'certified','प्रमोटर':'promoter',
    'प्रविष्टियां':'entries','प्रोडक्ट्स':'products','फिलहाल':'currently',
    'फ्रेम':'frame','बटन':'button','बट्टा':'discount','बड़ा':'large',
    'बढ़ाई':'increased','बदलें':'change','बदलेगा':'will change','बनती':'becomes',
    'बाकी':'remaining','बिका':'sold','बीच':'between','बेचना':'sell','बैकएंड':'backend',
    'बैच':'batch','ब्योरा':'details','भर':'fill','भाव':'price','मंगाएं':'order',
    'मिनिमम':'minimum','मिल':'get','मिलती':'is received','मिलने':'getting',
    'मिलीं':'received','मिले':'received','मिलेगी':'will receive','मूल':'original',
    'यही':'same','यूनिट':'unit','रकम':'amount','रखता':'keeps','रिवर्स':'reverse',
    'रू':'rupee','रोज़नामचा':'journal','लग':'apply','लगना':'apply',
    'लगेगा':'will apply','लाइन':'line','लाई':'brought','लिखने':'writing',
    'लेवल':'level','लौटें':'return','व':'and','वरना':'otherwise','वहाँ':'there',
    'वहीं':'there','वाउचर':'voucher','वाला':'one','वाले':'those',
    'वास्तविक':'actual','विक्रय':'sale','विशेष':'special','वैध':'valid',
    'शर्तें':'conditions','शामिल':'included','शून्य':'zero','सकती':'can',
    'सकी':'could','सके':'can','सत्यापन':'verification','समता':'equality',
    'समान':'same','समाप्त':'ended','समायोजन':'adjustment','सम्पत्तियां':'assets',
    'सहित':'including','सा':'like','साल':'year','सिर्फ':'only','सेलिंग':'selling',
    'स्थाई':'permanent','स्वीकार':'accept','हट':'remove','हटा':'removed',
    'हटाकर':'after removing','हिसाब':'calculation','हुईं':'happened','हुए':'happened',
    'होंगे':'will be','होगी':'will be','होता':'happens','होते':'happen'
  })) {
    hindiWords.set(source.toLocaleLowerCase(), translated);
  }
  for (const [english, hindi] of Object.entries(interfacePhrases)) {
    englishPhrases.set(english.toLocaleLowerCase(), hindi);
    hindiPhrases.set(hindi.toLocaleLowerCase(), english);
    if (!/\s/.test(hindi)) hindiWords.set(hindi.toLocaleLowerCase(), english);
  }
  const hindiPhraseEntries = Array.from(hindiPhrases.entries())
    .filter(([phrase]) => /\s/.test(phrase))
    .sort((a, b) => b[0].length - a[0].length)
    .map(([phrase, english]) => ({
      pattern: new RegExp(`(^|[^\\u0900-\\u0963\\u0971-\\u097F])${phrase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/\s+/g, '\\s+')}(?=$|[^\\u0900-\\u0963\\u0971-\\u097F])`, 'g'),
      english
    }));
  const englishInterfaceEntries = Object.entries(interfacePhrases)
    .filter(([phrase]) => /\s/.test(phrase) && phrase.length < 160)
    .sort((a, b) => b[0].length - a[0].length)
    .map(([english, hindi]) => ({
      pattern: new RegExp(`(^|[^a-z])${english.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?=$|[^a-z])`, 'gi'),
      hindi
    }));
  const languageStorageKey = 'billcraft_app_language';
  const originalText = new WeakMap();
  const lastRenderedText = new WeakMap();
  const originalAttributes = new WeakMap();
  let translationObserver = null;
  let lastAppliedLanguage = null;

  function appLanguage() {
    try {
      const saved = localStorage.getItem(languageStorageKey);
      if (saved === 'hi' || saved === 'en') return saved;
    } catch (_) {}
    return 'en';
  }

  const noticeLegacyBytes = new Map(
    Array.from(new TextDecoder('windows-1252').decode(Uint8Array.from({length:32},(_,i)=>128+i)),
      (character, index) => [character, 128 + index])
  );

  function repairNotice(value) {
    return String(value ?? '').replace(/\u00e0([\u00a4\u00a5])([^\r\n])/gu, (encoded, middle, tail) => {
      const last = noticeLegacyBytes.get(tail) ?? tail.codePointAt(0);
      if (last < 128 || last > 191) return encoded;
      return String.fromCodePoint(((middle.charCodeAt(0) & 63) << 6) | (last & 63));
    });
  }

  function translateText(value, language) {
    const text = String(value || '');
    if (language === 'en' && !/[\u0900-\u097F]/.test(text)) return null;
    const normalized = text.replace(/\s+/g, ' ').trim().toLocaleLowerCase();
    const exact = language === 'hi' ? englishPhrases.get(normalized)
      : hindiPhrases.get(normalized) || hindiWords.get(normalized);
    if (exact) return text.replace(/^(\s*)[\s\S]*?(\s*)$/, `$1${exact}$2`);

    if (language === 'en' && /[\u0900-\u097F]/.test(text)) {
      let translated = text;
      for (const {pattern, english} of hindiPhraseEntries) {
        translated = translated.replace(pattern, (_, prefix) => `${prefix}${english}`);
      }
      const byWords = translated.replace(/[\u0900-\u0963\u0971-\u097F]+/g, word => hindiWords.get(word.toLocaleLowerCase()) || word);
      return byWords === text ? null : byWords;
    }

    const wordMap = language === 'hi' ? englishWords : hindiWords;
    const pattern = language === 'hi' ? /[A-Za-z]+(?:[-'’][A-Za-z]+)*/g : /[\u0900-\u0963\u0971-\u097F]+/g;
    let translated = text;
    if (language === 'hi') {
      for (const {pattern: phrase, hindi} of englishInterfaceEntries) {
        translated = translated.replace(phrase, (_, prefix) => prefix + hindi);
      }
    }
    translated = translated.replace(pattern, word => wordMap.get(word.toLocaleLowerCase()) || word);
    return translated === text ? null : translated;
  }

  function translateNode(node, language) {
    if (node.nodeType === Node.TEXT_NODE) {
      if (language === 'en' && !originalText.has(node) && !/[\u0900-\u097F]/.test(node.data)) return;
      const parent = node.parentElement;
      if (!parent || parent.closest('script,style,noscript,code,pre,textarea,input,[data-no-translate="true"],.bc-ai-message')
        || (parent.closest('td') && !parent.closest('button,[data-localize]'))) return;
      if (!originalText.has(node) || lastRenderedText.get(node) !== node.data) originalText.set(node, node.data);
      const original = originalText.get(node);
      const translated = translateText(original, language) ?? original;
      if (translated !== original && parent.tagName === 'OPTION' && !parent.hasAttribute('value')) {
        parent.setAttribute('value', parent.value);
      }
      lastRenderedText.set(node, translated);
      if (node.data !== translated) node.data = translated;
      return;
    }
    if (node.nodeType !== Node.ELEMENT_NODE) return;
    if (node.closest && node.closest('[data-no-translate="true"],.bc-ai-message')) return;
    if (node.hasAttribute && node.getAttribute('data-no-translate') === 'true') return;
    const attributes = ['placeholder','title','aria-label'];
    let originals = originalAttributes.get(node);
    for (const attribute of attributes) {
      if (!node.hasAttribute(attribute)) continue;
      if (!originals) { originals = new Map(); originalAttributes.set(node, originals); }
      if (!originals.has(attribute)) originals.set(attribute, node.getAttribute(attribute));
      const original = originals.get(attribute);
      const translated = translateText(original, language);
      if (translated !== null) {
        if (node.getAttribute(attribute) !== translated) node.setAttribute(attribute, translated);
      } else if (node.getAttribute(attribute) !== original) {
        node.setAttribute(attribute, original);
      }
    }
    for (const child of node.childNodes) translateNode(child, language);
  }

  function applyOfflineHindiDictionary(language = appLanguage()) {
    document.documentElement.lang = language;
    if (!translationObserver && document.body && global.MutationObserver) {
      translationObserver = new MutationObserver(records => {
        const target = appLanguage();
        for (const record of records) {
          if (record.type === 'characterData' && record.target.isConnected) translateNode(record.target, target);
          for (const node of record.addedNodes || []) if (node.isConnected) translateNode(node, target);
        }
      });
      translationObserver.observe(document.body, {subtree:true, childList:true, characterData:true});
    }
    if (lastAppliedLanguage === language) return;
    lastAppliedLanguage = language;
    if (document.body) translateNode(document.body, language);
  }

  function setAppLanguage(language) {
    const target = language === 'hi' ? 'hi' : 'en';
    try {
      localStorage.setItem(languageStorageKey, target);
    } catch (error) {
      msg(`Language preference could not be saved on this browser: ${error.message}`, true);
      return;
    }
    db.settings = {...db.settings, language:target};
    document.documentElement.lang = target;
    render();
    const select = document.getElementById('appLanguageSelect');
    if (select) select.value = target;
    applyOfflineHindiDictionary(target);
    msg(target === 'hi' ? 'Hindi enabled offline on this browser.' : 'Language set to English.');
  }

  function hindiLoadingText(text) {
    if (text.includes('सुरक्षित करें') || text.includes('सहेजें') || text.includes('सेव करें')) return 'सेव हो रहा है...';
    if (text.includes('जोड़ें')) return 'जोड़ा जा रहा है...';
    if (text.includes('हटाएं') || text.includes('डिलीट')) return 'हटाया जा रहा है...';
    if (text.includes('खोजें')) return 'खोजा जा रहा है...';
    if (text.includes('डाउनलोड')) return 'डाउनलोड हो रहा है...';
    return null;
  }

  function currencySavedMessage() {
    return appLanguage() === 'hi' ? 'मुद्रा सेव हो गई।' : 'Currency saved.';
  }

  global.BillCraftLanguage = Object.freeze({
    appLanguage,
    applyOfflineHindiDictionary,
    currencySavedMessage,
    hindiLoadingText,
    repairNotice,
    text: (value, language = appLanguage()) => translateText(value, language) ?? value,
    setAppLanguage
  });
  applyOfflineHindiDictionary();
})(window);
