'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
/**
 * BillCraft Pro Background Micro-AI Web Worker (Brain v4)
 * Runs off the main UI thread for:
 *  - Trained SGD latency & page-policy inference + online continual SGD training on base DB
 *  - Trained Hindi, Hinglish and English intent classification
 *  - Chunked GST / invoice / register calculations
 *  - Dynamic capacity scaling based on MySQL row volume & latency
 */

const DEFAULT_BRAIN = {
  "epochs": 172,
  "episodesTrained": 648,
  "learningRate": 0.08,
  "latencyWeights": [
    -0.0351,
    0.02997,
    0.00894,
    0.08676
  ],
  "pagePolicyWeights": [
    0.59927,
    -0.09055,
    -0.15043,
    0.13029
  ],
  "lastLoss": 0.00039,
  "intentAccuracyPct": 99.13
};
let INTENT_WEIGHTS = {
  "sales": {
    "बिक्री": 3.582,
    "लिए बिक्री": 2.652,
    "बिक्री समझाओ": 0.619,
    "turn": 1.821,
    "over": 1.821,
    "ki": 0.477,
    "report": 1.821,
    "liye turn": 1.692,
    "turn over": 1.821,
    "over ki": 1.821,
    "ki report": 1.821,
    "turnover": 2.101,
    "show turnover": 0.691,
    "turnover for": 1.804,
    "कुल": 0.812,
    "कारोबार": 1.855,
    "कुल कारोबार": 1.855,
    "trurover": 1.769,
    "liye trurover": 1.638,
    "total": 0.794,
    "sales": 1.835,
    "total sales": 2.01,
    "sales for": 0.663,
    "check total": 0.269,
    "टर्नओवर": 1.867,
    "लिए टर्नओवर": 1.734,
    "bikri": 2.887,
    "liye total": 1.752,
    "total bikri": 1.889,
    "bikri bata": 0.671,
    "me turnover": 0.878,
    "kul": 0.688,
    "kul sale": 1.9,
    "की": 0.299,
    "रकम": 0.496,
    "बिक्री की": 1.769,
    "की रकम": 1.769,
    "revenue": 2.027,
    "display sales": 0.671,
    "sales revenue": 2.027,
    "revenue for": 1.746,
    "बिक्री विस्तार": 0.74,
    "लिए कुल": 0.775,
    "कुल बिक्री": 1.71,
    "bikri detail": 0.711,
    "check sales": 1.16,
    "liye kul": 0.668,
    "मुझे मार्च": 0.136,
    "bikri batana": 0.691,
    "bikri samjhao": 0.721,
    "amount": 0.576,
    "sales amount": 2.059,
    "amount for": 1.734,
    "बिक्री दिखाओ": 0.576,
    "bikri batao": 0.629,
    "liye bikri": 1.734,
    "display total": 0.291,
    "me total": 0.377,
    "बिक्री दिखाइए": 0.73,
    "bikri batyo": 0.597,
    "need sales": 0.721,
    "mujhe march": 0.132,
    "up sales": 0.65,
    "बिक्री बताइए": 0.65,
    "बिक्री समझाइए": 0.73,
    "me sales": 1.312,
    "रकम विस्तार": 0.229,
    "mujhe aaj": 0.141,
    "show total": 0.286,
    "बिक्री बताएं": 0.553,
    "bikri rupees": 0.64,
    "show sales": 1.076,
    "बिक्री संक्षेप": 0.711,
    "bikri check": 0.711,
    "bikri dikha": 0.597,
    "bikri dikhao": 0.619,
    "बिक्री बताओ": 0.564,
    "summarize sales": 0.661,
    "check turnover": 0.73
  },
  "productDraft": {
    "product": 2.406,
    "banao": 0.797,
    "white": 0.465,
    "tape": 0.478,
    "sale": 3.309,
    "number": 1.404,
    "product banao": 3.489,
    "banao white": 0.733,
    "tape sale": 1.502,
    "sale number": 6.809,
    "नया": 1.051,
    "प्रोडक्ट": 1.571,
    "silver": 0.486,
    "register": 0.501,
    "नया प्रोडक्ट": 3.364,
    "प्रोडक्ट silver": 0.375,
    "register sale": 1.479,
    "add": 1.379,
    "green": 0.485,
    "pen": 0.502,
    "add product": 4.843,
    "product green": 0.572,
    "pen sale": 1.471,
    "grey": 0.511,
    "stapler": 0.498,
    "gst": 0.833,
    "product grey": 0.642,
    "stapler gst": 0.876,
    "gst number": 4.256,
    "gold": 0.458,
    "pencil": 0.498,
    "product gold": 0.44,
    "pencil gst": 0.896,
    "purple": 0.468,
    "brush": 0.459,
    "प्रोडक्ट purple": 0.427,
    "brush sale": 1.319,
    "create": 0.791,
    "item": 1.355,
    "orange": 0.528,
    "price": 1.603,
    "create item": 3.452,
    "item orange": 0.454,
    "brush price": 0.767,
    "price number": 3.452,
    "yellow": 0.512,
    "product yellow": 0.6,
    "उत्पाद": 2.797,
    "जोड़ें": 0.813,
    "folder": 0.501,
    "उत्पाद जोड़ें": 2.797,
    "जोड़ें purple": 0.625,
    "folder gst": 0.957,
    "notebook": 0.511,
    "product purple": 0.536,
    "notebook gst": 0.886,
    "प्रोडक्ट yellow": 0.465,
    "folder sale": 1.44,
    "product silver": 0.511,
    "pencil sale": 1.471,
    "प्रोडक्ट green": 0.41,
    "stapler sale": 1.54,
    "black": 0.489,
    "item black": 0.418,
    "blue": 0.508,
    "जोड़ें blue": 0.637,
    "brush gst": 0.833,
    "item silver": 0.456,
    "register price": 0.778,
    "banao orange": 0.767,
    "product blue": 0.669,
    "paper": 0.507,
    "paper sale": 1.502,
    "प्रोडक्ट black": 0.533,
    "eraser": 0.474,
    "eraser gst": 0.947,
    "banao yellow": 0.744,
    "red": 0.518,
    "clip": 0.422,
    "clip gst": 0.844,
    "pink": 0.478,
    "product pink": 0.546,
    "marker": 0.552,
    "item yellow": 0.352,
    "marker price": 0.812,
    "item purple": 0.384,
    "clip price": 0.625,
    "banao pink": 0.662,
    "marker sale": 1.494,
    "banao gold": 0.698,
    "notebook sale": 1.479,
    "जोड़ें grey": 0.573,
    "जोड़ें black": 0.546,
    "register gst": 0.865,
    "product red": 0.616,
    "pen gst": 0.812,
    "tape price": 0.573,
    "प्रोडक्ट grey": 0.42,
    "clip sale": 1.302,
    "paper gst": 0.865,
    "जोड़ें silver": 0.599,
    "banao blue": 0.721,
    "product orange": 0.624,
    "eraser sale": 1.327,
    "प्रोडक्ट pink": 0.445,
    "प्रोडक्ट white": 0.462,
    "banao purple": 0.599,
    "प्रोडक्ट gold": 0.5,
    "banao black": 0.79,
    "banao silver": 0.733,
    "प्रोडक्ट red": 0.56,
    "tape gst": 0.896,
    "product black": 0.459,
    "orange marker": 0.267,
    "item pink": 0.371,
    "pen price": 0.79,
    "marker gst": 0.907,
    "item gold": 0.419,
    "eraser price": 0.65,
    "जोड़ें pink": 0.573,
    "item blue": 0.423,
    "pencil price": 0.674,
    "item red": 0.402,
    "item green": 0.36,
    "item white": 0.383,
    "product white": 0.448,
    "banao red": 0.662,
    "paper price": 0.801,
    "जोड़ें gold": 0.637,
    "banao green": 0.744,
    "प्रोडक्ट blue": 0.366,
    "प्रोडक्ट orange": 0.482,
    "folder price": 0.744,
    "green paper": 0.24,
    "notebook price": 0.721,
    "stapler price": 0.546,
    "item grey": 0.34,
    "banao grey": 0.744,
    "grey pencil": 0.213,
    "जोड़ें yellow": 0.586
  },
  "invoice": {
    "bill": 0.455,
    "invoiceid": 9.672,
    "kitna": 0.972,
    "baki": 0.411,
    "hai": 1.831,
    "zara bill": 0.846,
    "bill invoiceid": 2.967,
    "invoiceid me": 1.453,
    "me kitna": 1.453,
    "kitna baki": 1.453,
    "baki hai": 1.453,
    "balance": 0.687,
    "invoiceid balance": 2.277,
    "इनवॉइस": 1.541,
    "का": 0.631,
    "विवरण": 1.541,
    "बार इनवॉइस": 0.646,
    "इनवॉइस invoiceid": 1.541,
    "invoiceid का": 3.788,
    "का विवरण": 1.541,
    "बिल": 0.887,
    "आईडी": 1.526,
    "भुगतान": 0.892,
    "बार बिल": 1.505,
    "बिल आईडी": 1.526,
    "आईडी invoiceid": 1.526,
    "का भुगतान": 0.892,
    "kindly": 0.702,
    "payment": 0.897,
    "by": 0.455,
    "invoice": 1.77,
    "id": 2.237,
    "kindly payment": 0.75,
    "payment by": 1.51,
    "by invoice": 1.51,
    "invoice id": 2.237,
    "id invoiceid": 2.237,
    "invioce": 1.556,
    "mai": 1.556,
    "kya": 1.556,
    "invioce invoiceid": 1.556,
    "invoiceid mai": 1.556,
    "mai kya": 1.556,
    "kya hai": 1.556,
    "नकद": 1.747,
    "जमा": 1.747,
    "बिल invoiceid": 3.275,
    "invoiceid में": 1.747,
    "में नकद": 1.747,
    "नकद जमा": 1.747,
    "after": 0.321,
    "credit": 0.382,
    "note": 1.383,
    "kindly invoice": 1.442,
    "invoice invoiceid": 3.467,
    "balance after": 0.472,
    "after credit": 1.383,
    "credit note": 1.383,
    "invoiceid ka": 3.411,
    "please invioce": 0.719,
    "ज़रा बिल": 1.607,
    "upi": 1.437,
    "please invoiceid": 0.903,
    "ka upi": 1.437,
    "upi payment": 1.437,
    "please payment": 0.719,
    "ki": 0.299,
    "invoiceid ki": 1.437,
    "ki baki": 1.437,
    "kindly bill": 0.742,
    "baar bill": 0.984,
    "zara invoice": 0.882,
    "ka payment": 0.374,
    "zara invoiceid": 1.01,
    "का बकाया": 0.503,
    "zara invioce": 0.532,
    "items": 1.378,
    "please items": 0.646,
    "items in": 1.378,
    "in invoiceid": 1.378,
    "कृपया बिल": 1.631,
    "baar invoice": 0.817,
    "जानकारी": 1.546,
    "invoiceid की": 1.546,
    "की जानकारी": 1.546,
    "details": 1.521,
    "invoiceid details": 1.521,
    "please invoice": 1.917,
    "invoice number": 1.562,
    "number invoiceid": 1.562,
    "baar invoiceid": 0.882,
    "please bill": 1.306,
    "ka detail": 1.453,
    "cash": 1.405,
    "receipts": 1.405,
    "cash receipts": 1.405,
    "receipts for": 1.405,
    "for invoice": 1.405,
    "कृपया invoiceid": 0.629,
    "please cash": 0.646,
    "ज़रा invoiceid": 0.679,
    "kindly cash": 0.78,
    "कृपया इनवॉइस": 0.646,
    "ज़रा इनवॉइस": 0.541,
    "baar invioce": 0.662,
    "kindly items": 0.662,
    "बार invoiceid": 0.726
  },
  "pnl": {
    "net": 4.457,
    "loss": 3.487,
    "me net": 1.514,
    "net loss": 2.218,
    "loss for": 3.017,
    "मुनाफा": 2.201,
    "profit": 5.284,
    "show net": 1.224,
    "net profit": 3.487,
    "profit for": 2.944,
    "liye net": 2.111,
    "लाभ": 3.304,
    "और": 2.044,
    "हानि": 2.044,
    "लिए लाभ": 1.925,
    "लाभ और": 2.044,
    "और हानि": 2.044,
    "profit today": 0.772,
    "munafa": 2.259,
    "liye munafa": 2.147,
    "शुद्ध": 2.23,
    "लिए शुद्ध": 2.087,
    "शुद्ध लाभ": 2.23,
    "लाभ समझाइए": 0.598,
    "लिए मुनाफा": 2.057,
    "मुनाफा समझाइए": 0.573,
    "check net": 1.224,
    "नुकसान": 2.207,
    "लिए नुकसान": 2.05,
    "and": 2.3,
    "profit and": 2.3,
    "and loss": 2.3,
    "gross": 2.099,
    "gross profit": 2.099,
    "नुकसान बताइए": 0.547,
    "munafa check": 0.623,
    "loss today": 0.825,
    "me gross": 0.907,
    "nuksan": 2.248,
    "नुकसान विस्तार": 0.67,
    "profit detail": 0.56,
    "liye nuksan": 2.111,
    "nuksan batao": 0.573,
    "need net": 0.772,
    "मुनाफा दिखाइए": 0.623,
    "display net": 0.75,
    "हानि समझाइए": 0.598,
    "check profit": 0.846,
    "nuksan dikha": 0.56,
    "munafa batana": 0.547,
    "लाभ संक्षेप": 0.585,
    "मुझे पिछले": 0.127,
    "summarize net": 0.716,
    "नुकसान संक्षेप": 0.547,
    "लाभ दिखाइए": 0.659,
    "up profit": 0.56,
    "show profit": 0.761,
    "me profit": 1.003,
    "nuksan batyo": 0.547,
    "show gross": 0.705,
    "मुनाफा संक्षेप": 0.585,
    "nuksan bata": 0.598,
    "profit rupees": 0.635,
    "नुकसान समझाइए": 0.585,
    "check gross": 0.682,
    "munafa batao": 0.647,
    "नुकसान दिखाइए": 0.598,
    "up net": 0.61,
    "munafa bata": 0.547
  },
  "expenses": {
    "व्यय": 2.038,
    "लिए व्यय": 1.91,
    "व्यय समझाइए": 0.55,
    "expenses": 3.829,
    "hisab": 0.42,
    "liye expenses": 1.847,
    "expenses ka": 1.955,
    "ka hisab": 0.42,
    "expense": 1.916,
    "summary": 0.418,
    "me expense": 0.864,
    "expense summary": 1.916,
    "summary for": 0.538,
    "kharchon": 2.066,
    "total": 0.814,
    "liye kharchon": 1.949,
    "kharchon ka": 2.066,
    "ka total": 0.781,
    "total rupees": 0.55,
    "कुल": 0.378,
    "खर्च": 4.046,
    "लिए कुल": 0.353,
    "कुल खर्च": 1.949,
    "खर्च दिखाइए": 1.107,
    "kharcha": 2.146,
    "liye kharcha": 1.983,
    "spending": 1.829,
    "on": 1.829,
    "operations": 1.829,
    "check spending": 0.66,
    "spending on": 1.829,
    "on operations": 1.829,
    "लिए खर्च": 2.005,
    "खर्च दिखाओ": 0.751,
    "kharch": 2.082,
    "me spending": 0.789,
    "operations for": 1.514,
    "कारोबारी": 2.011,
    "लिए कारोबारी": 1.904,
    "कारोबारी खर्च": 2.011,
    "expenditure": 1.893,
    "me total": 0.291,
    "total expenditure": 1.893,
    "show expenses": 0.628,
    "expenses for": 2.586,
    "liye kharch": 1.949,
    "show expense": 0.628,
    "check total": 0.302,
    "expenditure for": 1.611,
    "check expense": 0.66,
    "व्यय विस्तार": 0.573,
    "खर्च विस्तार": 1.123,
    "me expenses": 0.836,
    "operating": 1.927,
    "operating expenses": 1.927,
    "खर्च समझाओ": 0.711,
    "खर्च समझाइए": 1.092,
    "kharch bata": 0.539,
    "खर्च बताइए": 1.052,
    "खर्च संक्षेप": 1.115,
    "खर्च दिखा": 0.789,
    "show total": 0.264,
    "खर्च बताओ": 0.818,
    "show operating": 0.701,
    "check expenses": 0.617,
    "expenses today": 0.67,
    "me operating": 0.799,
    "check operating": 0.562,
    "kharcha check": 0.539,
    "show spending": 0.584,
    "खर्च बताएं": 0.741,
    "total bata": 0.539
  },
  "search": {
    "product": 0.617,
    "green": 0.269,
    "pen": 0.286,
    "khojo": 2.181,
    "baar product": 0.575,
    "सप्लायर": 0.224,
    "wholesale": 1.98,
    "खोजें": 3.617,
    "सप्लायर demo": 1.005,
    "demo wholesale": 1.98,
    "wholesale number": 1.98,
    "number खोजें": 1.005,
    "lookup": 2.593,
    "white": 0.35,
    "eraser": 0.28,
    "please lookup": 0.856,
    "lookup product": 1.156,
    "product white": 0.207,
    "phone": 2.142,
    "ka phone": 1.465,
    "gold": 0.31,
    "stapler": 0.249,
    "भाव": 1.465,
    "दिखाओ": 0.243,
    "का भाव": 1.465,
    "भाव दिखाओ": 1.465,
    "sku": 2.703,
    "से": 0.349,
    "orange": 0.297,
    "brush": 0.309,
    "ज़रा sku": 0.654,
    "sku से": 1.404,
    "barcode": 1.99,
    "register": 0.294,
    "barcode lookup": 1.086,
    "कीमत": 0.389,
    "की कीमत": 0.389,
    "कीमत खोजें": 1.264,
    "se": 2.251,
    "red": 0.271,
    "paper": 0.348,
    "dhundo": 2.589,
    "zara barcode": 0.673,
    "barcode se": 1.453,
    "clip": 0.3,
    "rate": 1.29,
    "ka rate": 1.29,
    "rate dikhao": 1.29,
    "search": 1.82,
    "please search": 0.952,
    "search sku": 1.177,
    "item": 0.484,
    "black": 0.256,
    "price": 0.24,
    "baar item": 0.534,
    "ka price": 1.398,
    "by": 0.62,
    "name": 1.121,
    "product lookup": 1.121,
    "lookup by": 1.121,
    "by name": 1.121,
    "kindly": 0.551,
    "kindly lookup": 0.789,
    "lookup supplier": 0.905,
    "supplier demo": 1.507,
    "फोन": 1.392,
    "का फोन": 1.392,
    "find": 2.401,
    "find item": 1.204,
    "blue": 0.26,
    "folder": 0.281,
    "please find": 1.204,
    "pink": 0.301,
    "marker": 0.274,
    "please product": 0.889,
    "product gold": 0.196,
    "number dhundo": 1.02,
    "silver": 0.313,
    "search product": 1.156,
    "yellow": 0.286,
    "tape": 0.297,
    "baar customer": 0.55,
    "प्रोडक्ट": 0.235,
    "ढूँढो": 1.361,
    "बार प्रोडक्ट": 0.555,
    "notebook": 0.266,
    "kindly search": 0.823,
    "pencil": 0.3,
    "बारकोड": 1.435,
    "बारकोड से": 1.435,
    "grey": 0.271,
    "purple": 0.301,
    "बार बारकोड": 0.585,
    "find customer": 1.197,
    "kindly find": 1.149,
    "please item": 0.565,
    "please customer": 0.842,
    "sku se": 1.441,
    "baar sku": 0.605,
    "code": 1.17,
    "find by": 1.17,
    "by product": 1.17,
    "product code": 1.17,
    "कृपया बारकोड": 0.615,
    "please sku": 0.605,
    "ज़रा ग्राहक": 0.457,
    "zara product": 0.575,
    "product purple": 0.171,
    "zara sku": 0.534,
    "please barcode": 0.905,
    "ज़रा प्रोडक्ट": 0.534,
    "zara item": 0.544,
    "बार ग्राहक": 0.471,
    "कृपया ग्राहक": 0.501,
    "zara customer": 0.413,
    "kindly customer": 0.544,
    "customer neha": 0.169
  },
  "billDraft": {
    "jaya": 0.549,
    "dev": 0.604,
    "bill": 2.378,
    "banao": 0.697,
    "number": 1.437,
    "pink": 0.494,
    "eraser": 0.498,
    "dev ka": 0.345,
    "ka bill": 3.229,
    "bill banao": 3.229,
    "banao number": 3.229,
    "number pink": 1.334,
    "craete": 3.2,
    "patel": 0.559,
    "purple": 0.497,
    "paper": 0.461,
    "x": 4.916,
    "craete bill": 3.2,
    "bill jaya": 0.607,
    "paper x": 0.987,
    "x number": 4.916,
    "create": 0.693,
    "khan": 0.578,
    "grey": 0.497,
    "clip": 0.534,
    "create bill": 3.2,
    "bill for": 3.2,
    "for jaya": 0.833,
    "clip x": 1.128,
    "mohan": 0.54,
    "gupta": 0.535,
    "बिल": 1.41,
    "बनाओ": 3.212,
    "red": 0.495,
    "marker": 0.45,
    "gupta का": 0.388,
    "का बिल": 3.212,
    "बिल बनाओ": 3.212,
    "बनाओ number": 3.212,
    "number red": 1.341,
    "deepak": 0.439,
    "kumar": 0.543,
    "yellow": 0.484,
    "for deepak": 0.694,
    "marker x": 1.004,
    "riya": 0.615,
    "jain": 0.526,
    "black": 0.5,
    "pencil": 0.485,
    "number black": 1.282,
    "nisha": 0.466,
    "register": 0.526,
    "bill nisha": 0.537,
    "register x": 1.128,
    "priya": 0.558,
    "verma": 0.531,
    "green": 0.518,
    "bill priya": 0.607,
    "eraser x": 0.934,
    "बनाएं": 3.263,
    "ravi": 0.494,
    "orange": 0.532,
    "मात्रा": 1.457,
    "बिल बनाएं": 3.263,
    "paper मात्रा": 0.607,
    "मात्रा number": 3.263,
    "ajay": 0.614,
    "sen": 0.505,
    "blue": 0.557,
    "stapler": 0.501,
    "sen ka": 0.352,
    "number blue": 1.398,
    "blue stapler": 0.265,
    "make": 3.305,
    "invoice": 0.629,
    "arjun": 0.585,
    "das": 0.616,
    "pen": 0.529,
    "make invoice": 3.305,
    "invoice for": 3.305,
    "for arjun": 0.943,
    "das number": 0.651,
    "number yellow": 1.37,
    "kapur": 0.479,
    "बनाएं ajay": 0.629,
    "clip मात्रा": 0.694,
    "for ajay": 0.943,
    "farah": 0.539,
    "tape": 0.505,
    "for farah": 0.916,
    "jain number": 0.596,
    "raj": 0.562,
    "brush": 0.527,
    "बनाएं mohan": 0.573,
    "eraser मात्रा": 0.64,
    "meera": 0.592,
    "sharma": 0.518,
    "sharma ka": 0.37,
    "number green": 1.377,
    "rahul": 0.541,
    "gold": 0.556,
    "number gold": 1.502,
    "aman": 0.581,
    "shah": 0.585,
    "for aman": 0.907,
    "notebook": 0.523,
    "patel का": 0.407,
    "khan का": 0.431,
    "neha": 0.528,
    "silver": 0.478,
    "for neha": 0.852,
    "gupta number": 0.596,
    "number silver": 1.304,
    "bill riya": 0.561,
    "stapler x": 1.013,
    "kavya": 0.571,
    "bill aman": 0.549,
    "joshi": 0.636,
    "बनाएं deepak": 0.573,
    "register मात्रा": 0.704,
    "kumar ka": 0.342,
    "number orange": 1.44,
    "folder": 0.525,
    "बनाएं jaya": 0.561,
    "folder मात्रा": 0.725,
    "for nisha": 0.814,
    "shah number": 0.618,
    "bill rahul": 0.573,
    "blue tape": 0.229,
    "tape x": 1.088,
    "बनाएं farah": 0.596,
    "for ravi": 0.88,
    "singh": 0.573,
    "folder x": 1.096,
    "verma का": 0.433,
    "for meera": 0.824,
    "kumar number": 0.537,
    "number grey": 1.312,
    "roy": 0.497,
    "roy का": 0.387,
    "pencil x": 0.961,
    "white": 0.45,
    "tape मात्रा": 0.704,
    "for mohan": 0.943,
    "yellow brush": 0.244,
    "bill kavya": 0.561,
    "shah का": 0.393,
    "bill raj": 0.537,
    "number white": 1.245,
    "rao": 0.474,
    "number purple": 1.297,
    "das का": 0.335,
    "dev का": 0.36,
    "pen x": 1.046,
    "joshi number": 0.673,
    "blue pencil": 0.209,
    "pen मात्रा": 0.683,
    "for kavya": 0.889,
    "pencil मात्रा": 0.596,
    "singh ka": 0.433,
    "brush मात्रा": 0.673,
    "dev number": 0.561,
    "das ka": 0.444,
    "notebook मात्रा": 0.824,
    "for raj": 0.735,
    "joshi का": 0.429,
    "bill ajay": 0.64,
    "shah ka": 0.378,
    "for riya": 0.907,
    "rao number": 0.549,
    "brush x": 0.934,
    "बनाएं kavya": 0.584,
    "singh number": 0.715,
    "patel ka": 0.378,
    "for priya": 0.843,
    "notebook x": 0.952,
    "for rahul": 0.88,
    "बनाएं neha": 0.549,
    "bill arjun": 0.618,
    "khan ka": 0.39,
    "verma ka": 0.483,
    "sharma number": 0.584,
    "बनाएं meera": 0.629,
    "rao का": 0.36,
    "बनाएं raj": 0.549,
    "बनाएं riya": 0.651,
    "gold notebook": 0.207,
    "बनाएं aman": 0.549,
    "stapler मात्रा": 0.64,
    "khan number": 0.549
  },
  "gst": {
    "output": 2.119,
    "gst": 2.612,
    "summary": 0.493,
    "output gst": 2.119,
    "gst for": 1.837,
    "amount": 1.006,
    "liye gst": 3.339,
    "gst ka": 2.727,
    "ka total": 0.535,
    "total amount": 1.737,
    "amount batao": 0.583,
    "input": 3.043,
    "tax": 2.068,
    "credit": 0.8,
    "check input": 0.727,
    "input tax": 2.068,
    "tax credit": 2.068,
    "भरा": 1.964,
    "गया": 1.964,
    "जीएसटी": 3.193,
    "लिए भरा": 1.825,
    "भरा गया": 1.964,
    "गया जीएसटी": 1.964,
    "जीएसटी संक्षेप": 0.838,
    "paid": 2.147,
    "check gst": 1.163,
    "gst paid": 2.147,
    "paid for": 1.862,
    "show output": 0.737,
    "kul": 0.58,
    "liye kul": 0.547,
    "kul gst": 1.775,
    "gst amount": 1.775,
    "amount batyo": 0.617,
    "show input": 0.684,
    "credit for": 1.756,
    "कुल": 0.417,
    "लिए कुल": 0.394,
    "कुल gst": 2.045,
    "itc": 1.862,
    "liye input": 1.75,
    "input itc": 1.862,
    "hisab": 0.336,
    "mujhe pichle": 0.12,
    "ka hisab": 0.336,
    "display gst": 0.737,
    "gst summary": 2.164,
    "summary for": 0.728,
    "amount bata": 0.583,
    "me output": 0.866,
    "लिए जीएसटी": 2.022,
    "जीएसटी बताओ": 0.706,
    "gst baki": 1.737,
    "up gst": 0.695,
    "amount check": 0.662,
    "summarize gst": 0.778,
    "amount dikhao": 0.64,
    "amount rupees": 0.673,
    "इनपुट": 2.219,
    "टैक्स": 2.219,
    "क्रेडिट": 2.219,
    "लिए इनपुट": 2.034,
    "इनपुट टैक्स": 2.219,
    "टैक्स क्रेडिट": 2.219,
    "check output": 0.727,
    "जीएसटी बताइए": 0.857,
    "show gst": 1.055,
    "जीएसटी दिखा": 0.559,
    "gst संक्षेप": 0.571,
    "amount samjhao": 0.617,
    "need gst": 0.798,
    "me gst": 1.413,
    "जीएसटी समझाइए": 0.959,
    "जीएसटी दिखाइए": 0.737,
    "क्रेडिट बताइए": 0.629,
    "amount batana": 0.716,
    "क्रेडिट विस्तार": 0.571,
    "जीएसटी विस्तार": 0.818,
    "gst समझाइए": 0.559,
    "क्रेडिट संक्षेप": 0.64,
    "amount dikha": 0.606,
    "जीएसटी बताएं": 0.594,
    "me input": 0.838,
    "gst दिखाइए": 0.583,
    "जीएसटी दिखाओ": 0.727
  },
  "receivables": {
    "ग्राहकों": 1.463,
    "मिलने": 1.463,
    "वाली": 1.463,
    "रकम": 0.844,
    "लिए ग्राहकों": 1.355,
    "ग्राहकों से": 1.463,
    "से मिलने": 1.463,
    "मिलने वाली": 1.463,
    "वाली रकम": 1.463,
    "रकम बताइए": 0.292,
    "customer": 0.613,
    "receivables": 1.602,
    "me customer": 1.328,
    "customer receivables": 1.602,
    "receivables for": 1.393,
    "bakaya": 2.554,
    "liye bakaya": 1.5,
    "bakaya bata": 0.597,
    "unpaid": 1.387,
    "invoices": 1.387,
    "me unpaid": 0.576,
    "unpaid invoices": 1.387,
    "invoices for": 1.214,
    "टीडीएस": 1.38,
    "बाद": 2.138,
    "बकाया": 0.826,
    "टीडीएस के": 1.38,
    "के बाद": 2.138,
    "बाद बकाया": 2.138,
    "उधार": 0.348,
    "ग्राहक का": 1.335,
    "का उधार": 0.348,
    "outstanding": 2.442,
    "after": 0.916,
    "partial": 2.428,
    "payments": 1.5,
    "me outstanding": 1.122,
    "outstanding after": 1.5,
    "after partial": 1.5,
    "partial payments": 1.5,
    "payments for": 1.282,
    "dues": 0.371,
    "up customer": 0.686,
    "customer dues": 1.596,
    "dues for": 0.463,
    "display outstanding": 0.545,
    "udhar": 0.493,
    "liye customer": 1.518,
    "customer udhar": 1.671,
    "लिए ग्राहक": 1.228,
    "show outstanding": 0.76,
    "outstanding sales": 1.643,
    "sales for": 0.442,
    "किस्त": 1.368,
    "लिए किस्त": 1.302,
    "किस्त के": 1.368,
    "बकाया बताइए": 0.415,
    "grahak": 1.671,
    "baki": 0.533,
    "liye grahak": 1.56,
    "grahak ka": 1.671,
    "ka baki": 1.671,
    "baki samjhao": 0.239,
    "बकाया संक्षेप": 0.436,
    "tds": 2.437,
    "baad": 2.567,
    "liye tds": 1.578,
    "tds ke": 1.683,
    "ke baad": 2.567,
    "baad bakaya": 1.683,
    "bakaya dikhao": 0.618,
    "baki batao": 0.212,
    "accounts": 0.498,
    "receivable": 1.554,
    "check accounts": 0.254,
    "accounts receivable": 1.554,
    "receivable for": 1.348,
    "अवैतनिक": 1.438,
    "चालान": 1.438,
    "लिए अवैतनिक": 1.322,
    "अवैतनिक चालान": 1.438,
    "check outstanding": 0.76,
    "summarize outstanding": 0.618,
    "लिए बकाया": 1.361,
    "बकाया समझाइए": 0.443,
    "need customer": 0.724,
    "bakaya check": 0.607,
    "बकाया दिखाइए": 0.409,
    "customer balance": 1.45,
    "balance after": 0.486,
    "after tds": 1.45,
    "tds for": 1.234,
    "summarize customer": 0.657,
    "बाकी": 1.431,
    "लिए बाकी": 1.335,
    "बाकी रकम": 1.431,
    "partial payment": 1.625,
    "payment ke": 1.625,
    "baad baki": 1.625,
    "baki batana": 0.282,
    "लिए टीडीएस": 1.295,
    "बकाया दिखा": 0.312,
    "baki dikhao": 0.279,
    "baki batyo": 0.202,
    "लंबित": 1.268,
    "लिए लंबित": 1.179,
    "लंबित बिल": 1.268,
    "liye partial": 1.512,
    "baki check": 0.229,
    "check customer": 1.048,
    "रकम विस्तार": 0.282,
    "baki detail": 0.273,
    "रकम समझाइए": 0.291,
    "bakaya batyo": 0.696,
    "baki dikha": 0.268,
    "bakaya dikha": 0.576,
    "show customer": 1.009,
    "bakaya rupees": 0.534,
    "बकाया विस्तार": 0.34,
    "bakaya detail": 0.545,
    "display customer": 0.705,
    "me accounts": 0.247,
    "bakaya batao": 0.566
  },
  "customerDraft": {
    "add": 1.443,
    "customer": 1.983,
    "mohan": 0.566,
    "gupta": 0.566,
    "email": 9.698,
    "demo": 4.863,
    "number": 1.437,
    "example": 9.698,
    "invalid": 9.698,
    "add customer": 3.195,
    "customer mohan": 0.539,
    "gupta email": 1.745,
    "email demo": 9.698,
    "demo number": 9.698,
    "number example": 9.698,
    "example invalid": 9.698,
    "ग्राहक": 2.101,
    "जोड़ें": 1.111,
    "neha": 0.61,
    "ग्राहक जोड़ें": 3.174,
    "जोड़ें neha": 0.583,
    "नया": 1.025,
    "aman": 0.504,
    "das": 0.515,
    "नया ग्राहक": 3.246,
    "das email": 1.726,
    "nisha": 0.659,
    "dev": 0.529,
    "customer nisha": 0.574,
    "dev email": 1.745,
    "costome": 3.097,
    "riya": 0.497,
    "kapur": 0.611,
    "add costome": 3.097,
    "kapur email": 1.818,
    "ravi": 0.57,
    "shah": 0.552,
    "जोड़ें ravi": 0.56,
    "shah email": 1.745,
    "priya": 0.473,
    "rao": 0.591,
    "rao email": 1.818,
    "banao": 0.763,
    "ajay": 0.541,
    "kumar": 0.51,
    "customer banao": 3.366,
    "banao ajay": 0.595,
    "kumar email": 1.663,
    "customer aman": 0.409,
    "jaya": 0.54,
    "sen": 0.508,
    "sen email": 1.625,
    "rahul": 0.59,
    "joshi": 0.515,
    "costome rahul": 0.672,
    "joshi email": 1.738,
    "create": 0.754,
    "verma": 0.605,
    "create customer": 3.325,
    "customer ajay": 0.558,
    "verma email": 1.854,
    "arjun": 0.523,
    "banao arjun": 0.583,
    "जोड़ें rahul": 0.583,
    "customer rahul": 0.477,
    "banao neha": 0.595,
    "farah": 0.595,
    "khan": 0.528,
    "costome farah": 0.572,
    "khan email": 1.682,
    "sharma": 0.529,
    "customer farah": 0.515,
    "sharma email": 1.682,
    "deepak": 0.616,
    "patel": 0.554,
    "ग्राहक deepak": 0.377,
    "patel email": 1.781,
    "ग्राहक neha": 0.369,
    "jain": 0.533,
    "costome nisha": 0.572,
    "jain email": 1.689,
    "customer priya": 0.451,
    "ग्राहक rahul": 0.369,
    "banao deepak": 0.703,
    "ग्राहक farah": 0.395,
    "raj": 0.499,
    "customer raj": 0.527,
    "meera": 0.463,
    "kavya": 0.522,
    "singh": 0.564,
    "ग्राहक kavya": 0.36,
    "singh email": 1.818,
    "customer meera": 0.412,
    "banao farah": 0.606,
    "जोड़ें ajay": 0.548,
    "banao jaya": 0.65,
    "ग्राहक nisha": 0.545,
    "banao mohan": 0.606,
    "ग्राहक ajay": 0.445,
    "जोड़ें nisha": 0.56,
    "costome deepak": 0.548,
    "जोड़ें kavya": 0.536,
    "customer jaya": 0.493,
    "ग्राहक riya": 0.36,
    "roy": 0.564,
    "costome aman": 0.617,
    "roy email": 1.751,
    "banao ravi": 0.628,
    "customer neha": 0.488,
    "costome neha": 0.672,
    "customer arjun": 0.528,
    "customer riya": 0.471,
    "ग्राहक ravi": 0.327,
    "ग्राहक meera": 0.351,
    "banao rahul": 0.536,
    "जोड़ें farah": 0.628,
    "customer kavya": 0.453,
    "customer deepak": 0.489,
    "banao meera": 0.536,
    "जोड़ें mohan": 0.583,
    "banao kavya": 0.583,
    "customer ravi": 0.465
  },
  "payables": {
    "purchase": 3.089,
    "udhar": 0.836,
    "liye purchase": 2.056,
    "purchase udhar": 2.209,
    "pending": 1.821,
    "suppliers": 2.787,
    "balance": 0.382,
    "me pending": 0.775,
    "pending suppliers": 1.821,
    "suppliers balance": 1.821,
    "balance for": 1.579,
    "खरीद": 2.181,
    "का": 0.736,
    "उधार": 0.926,
    "लिए खरीद": 2.038,
    "खरीद का": 2.181,
    "का उधार": 0.926,
    "उधार संक्षेप": 0.354,
    "check pending": 0.623,
    "vendor": 1.858,
    "विक्रेता": 2.038,
    "भुगतान": 0.535,
    "लिए विक्रेता": 1.883,
    "विक्रेता का": 2.038,
    "का भुगतान": 0.535,
    "उधार समझाइए": 0.366,
    "supplier": 1.9,
    "baki": 0.366,
    "liye supplier": 3.094,
    "supplier baki": 2.209,
    "देय": 2.102,
    "राशि": 2.102,
    "लिए देय": 1.931,
    "देय राशि": 2.102,
    "accounts": 0.701,
    "payable": 1.883,
    "show accounts": 0.272,
    "accounts payable": 1.883,
    "payable for": 1.627,
    "udhar dikhao": 0.285,
    "balances": 1.833,
    "vendor balances": 1.833,
    "payables": 1.77,
    "purchase payables": 1.77,
    "payables for": 1.517,
    "सप्लायर": 0.975,
    "बकाया": 0.414,
    "लिए सप्लायर": 1.956,
    "सप्लायर का": 2.062,
    "का बकाया": 0.722,
    "बकाया समझाइए": 0.177,
    "show purchase": 0.539,
    "भुगतान विस्तार": 0.539,
    "balances for": 1.573,
    "payment": 0.388,
    "supplier ka": 2.073,
    "ka payment": 0.81,
    "dues": 1.171,
    "supplier dues": 1.84,
    "dues for": 0.619,
    "भुगतान समझाइए": 0.588,
    "me supplier": 0.864,
    "udhar dikha": 0.34,
    "check vendor": 0.646,
    "उधार बताइए": 0.364,
    "me vendor": 0.815,
    "राशि संक्षेप": 0.576,
    "baki batyo": 0.217,
    "udhar batana": 0.305,
    "to": 1.777,
    "dues to": 1.777,
    "to suppliers": 1.777,
    "show supplier": 0.564,
    "भुगतान संक्षेप": 0.564,
    "me purchase": 0.815,
    "me accounts": 0.38,
    "बकाया विस्तार": 0.215,
    "बकाया बताइए": 0.185,
    "उधार विस्तार": 0.28,
    "राशि बताइए": 0.588,
    "suppliers for": 1.552,
    "check purchase": 0.611,
    "me dues": 0.835,
    "check supplier": 0.599,
    "बकाया दिखाइए": 0.187,
    "उधार दिखाइए": 0.294,
    "show dues": 0.668,
    "show vendor": 0.623,
    "baki rupees": 0.222,
    "show pending": 0.646,
    "check dues": 0.551,
    "राशि समझाइए": 0.564,
    "check accounts": 0.289,
    "udhar check": 0.305
  },
  "stock": {
    "बचा": 1.628,
    "माल": 1.628,
    "लिए बचा": 1.533,
    "बचा माल": 1.628,
    "stock": 6.111,
    "valuation": 1.708,
    "me stock": 1.156,
    "stock valuation": 1.708,
    "valuation for": 1.546,
    "hisab": 0.31,
    "stock ka": 1.714,
    "ka hisab": 0.31,
    "inventory": 1.774,
    "value": 2.677,
    "me inventory": 0.805,
    "inventory value": 1.774,
    "स्टॉक": 4.018,
    "low": 2.64,
    "liye low": 1.603,
    "low stock": 2.64,
    "की": 0.652,
    "उपलब्ध": 1.578,
    "मात्रा": 0.3,
    "की उपलब्ध": 1.578,
    "उपलब्ध मात्रा": 1.578,
    "show low": 0.625,
    "stock for": 2.342,
    "liye stock": 2.474,
    "fifo": 3.234,
    "fifo stock": 2.455,
    "कम": 1.678,
    "लिए कम": 1.565,
    "कम स्टॉक": 1.678,
    "स्टॉक संक्षेप": 0.728,
    "ki": 0.399,
    "stock ki": 1.678,
    "ki value": 1.678,
    "का fifo": 1.684,
    "fifo स्टॉक": 1.684,
    "levels": 1.678,
    "show stock": 0.823,
    "stock levels": 1.678,
    "कीमत": 0.651,
    "लिए स्टॉक": 2.426,
    "स्टॉक की": 1.647,
    "की कीमत": 0.651,
    "value for": 1.507,
    "स्टॉक बताइए": 0.657,
    "up stock": 0.57,
    "ka fifo": 1.565,
    "check stock": 0.913,
    "levels for": 1.441,
    "स्टॉक बताएं": 0.548,
    "please fifo": 0.832,
    "for black": 0.593,
    "kitne": 1.641,
    "unit": 1.641,
    "bache": 1.641,
    "kitne unit": 1.641,
    "unit bache": 1.641,
    "स्टॉक समझाइए": 0.786,
    "available": 1.768,
    "units": 1.768,
    "kindly available": 0.956,
    "available units": 1.768,
    "units for": 1.768,
    "for purple": 0.581,
    "check inventory": 0.678,
    "स्टॉक विस्तार": 0.728,
    "please available": 0.823,
    "for green": 0.57,
    "स्टॉक दिखाइए": 0.581,
    "kindly fifo": 0.805,
    "need stock": 0.678,
    "for yellow": 0.57,
    "for gold": 0.548,
    "me low": 0.738
  }
};

const API_MCP_BLUEPRINT = {
  load_counts: { mcpTool: 'calc.split_summary', category: 'read', batchable: true, directShift: true, minSamples: 2 },
  search_suggestions: { mcpTool: 'db.search', category: 'read', batchable: true, directShift: true, minSamples: 2 },
  load_record: { mcpTool: 'db.record', category: 'read', batchable: true, directShift: true, minSamples: 2 },
  load_page: { mcpTool: 'db.paginate', category: 'read', batchable: true, directShift: false, minSamples: 3 },
  dashboard_metrics: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
  get_pnl: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
  get_gst_summary: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
  get_stock_valuation: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
  get_tds_summary: { mcpTool: 'calc.split_summary', category: 'report', batchable: true, directShift: false, minSamples: 3 },
  system_health: { mcpTool: 'optimize.diagnose', category: 'ops', batchable: true, directShift: false, minSamples: 2 },
  ai_chat: { mcpTool: 'chat.ask', category: 'ai', batchable: false, directShift: false, minSamples: 3 }
};

const workerTelemetry = {
  emaMs: Object.create(null),
  counts: Object.create(null),
  collections: Object.create(null),
  actions: Object.create(null),
  transitions: Object.create(null),
  brain: JSON.parse(JSON.stringify(DEFAULT_BRAIN)),
  experienceCount: 216,
  capacityTier: 2,
  capacityLabel: 'Growth',
  learningLevel: 3,
  learningLabel: 'Tuned',
  cacheHits: 0,
  cacheMisses: 0,
  prefetchHits: 0,
  errors: 0,
  learningLog: [],
  lastAnalysis: null
};

const round2 = v => Math.round((Number(v || 0) + Number.EPSILON) * 100) / 100;
const round5 = v => Math.round((Number(v || 0) + Number.EPSILON) * 100000) / 100000;

function snapPageSize(rawSize, rows) {
  const ladder = Number(rows || 0) >= 50000 ? [10, 15, 20, 25] : [10, 15, 20, 25, 35, 50];
  let best = ladder[0];
  let bestDiff = Infinity;
  for (let i = 0; i < ladder.length; i++) {
    const diff = Math.abs(ladder[i] - rawSize);
    if (diff < bestDiff) {
      bestDiff = diff;
      best = ladder[i];
    }
  }
  return best;
}

function predictOptimalPageSize(col, rows, emaMs) {
  const w = workerTelemetry.brain.pagePolicyWeights || DEFAULT_BRAIN.pagePolicyWeights;
  const density = col === 'invoices' ? 1.0 : (col === 'products' ? 0.55 : 0.35);
  const logRowsNorm = Math.log(1 + Math.max(0, Number(rows || 0))) / 14.0;
  const emaNorm = Math.min(1.0, Math.max(0, Number(emaMs || 0)) / 250.0);
  const predNorm = w[0] + w[1] * logRowsNorm + w[2] * emaNorm + w[3] * density;
  const rawSize = Math.max(10, Math.min(50, predNorm * 50.0));
  return snapPageSize(rawSize, rows);
}

function stepPageSize(current, direction, rowCount) {
  const ladder = Number(rowCount || 0) >= 50000 ? [10, 15, 20, 25] : [10, 15, 20, 25, 35, 50];
  let idx = ladder.indexOf(current);
  if (idx === -1) {
    idx = 0;
    for (let i = 0; i < ladder.length; i++) {
      if (ladder[i] <= current) idx = i;
    }
  }
  const nextIdx = Math.max(0, Math.min(ladder.length - 1, idx + direction));
  return ladder[nextIdx];
}

function computeCapacityScale(totalRecords, avgMs, errorRate) {
  let tier = 1, label = 'Starter', concurrency = 3, budgetMs = 250, prefetchDepth = 1;
  if (totalRecords >= 500000) {
    tier = 5; label = 'Hyper-Scale'; concurrency = 6; budgetMs = 650; prefetchDepth = 2;
  } else if (totalRecords >= 150000) {
    tier = 4; label = 'Enterprise'; concurrency = 6; budgetMs = 550; prefetchDepth = 2;
  } else if (totalRecords >= 25000) {
    tier = 3; label = 'Scale'; concurrency = 5; budgetMs = 450; prefetchDepth = 2;
  } else if (totalRecords >= 1000) {
    tier = 2; label = 'Growth'; concurrency = 4; budgetMs = 350; prefetchDepth = 2;
  }

  if (errorRate > 0.15 || avgMs > 650) {
    concurrency = Math.max(2, concurrency - 2);
    budgetMs = Math.max(200, Math.round(budgetMs * 0.65));
    prefetchDepth = Math.min(prefetchDepth, 1);
  } else if (avgMs > 350) {
    concurrency = Math.max(3, concurrency - 1);
  }
  return { tier, label, concurrency, budgetMs, prefetchDepth };
}

function computeMaturity(exp) {
  if (exp >= 800) return { level: 5, label: 'Autonomous' };
  if (exp >= 250) return { level: 4, label: 'Self-Optimizing' };
  if (exp >= 80) return { level: 3, label: 'Tuned' };
  if (exp >= 20) return { level: 2, label: 'Adapting' };
  return { level: 1, label: 'Observing' };
}

function pushLearnNote(note) {
  workerTelemetry.learningLog.unshift({ at: new Date().toLocaleTimeString(), note });
  if (workerTelemetry.learningLog.length > 15) workerTelemetry.learningLog.length = 15;
}

function hydrateMemory(payload) {
  const profile = payload?.aiProfile || {};
  const counts = payload?.collectionCounts || {};
  Object.assign(workerTelemetry.counts, counts);

  if (Number.isFinite(Number(profile.experienceCount))) {
    workerTelemetry.experienceCount = Math.max(workerTelemetry.experienceCount, Number(profile.experienceCount));
  }
  if (profile.brain && typeof profile.brain === 'object') {
    if (Array.isArray(profile.brain.latencyWeights) && profile.brain.latencyWeights.length === 4) {
      workerTelemetry.brain.latencyWeights = profile.brain.latencyWeights.map(Number);
    }
    if (Array.isArray(profile.brain.pagePolicyWeights) && profile.brain.pagePolicyWeights.length === 4) {
      workerTelemetry.brain.pagePolicyWeights = profile.brain.pagePolicyWeights.map(Number);
    }
    if (Number.isFinite(Number(profile.brain.epochs))) {
      workerTelemetry.brain.epochs = Math.max(workerTelemetry.brain.epochs, Number(profile.brain.epochs));
    }
    if (Number.isFinite(Number(profile.brain.episodesTrained))) {
      workerTelemetry.brain.episodesTrained = Math.max(workerTelemetry.brain.episodesTrained, Number(profile.brain.episodesTrained));
    }

  }
  if (profile.collections && typeof profile.collections === 'object') {
    for (const [col, stats] of Object.entries(profile.collections)) {
      if (!stats || typeof stats !== 'object') continue;
      const existing = workerTelemetry.collections[col] || {};
      workerTelemetry.collections[col] = {
        ...existing,
        ...stats,
        samples: Math.max(Number(existing.samples || 0), Number(stats.samples || 0))
      };
      if (Number.isFinite(Number(stats.emaMs)) && Number(stats.emaMs) > 0) {
        workerTelemetry.emaMs[col] = Number(stats.emaMs);
      }
    }
  }
  if (profile.apiActions && typeof profile.apiActions === 'object') {
    for (const [act, stats] of Object.entries(profile.apiActions)) {
      if (!stats || typeof stats !== 'object') continue;
      const existing = workerTelemetry.actions[act] || {};
      workerTelemetry.actions[act] = {
        ...existing,
        ...stats,
        calls: Math.max(Number(existing.calls || 0), Number(stats.calls || 0))
      };
    }
  }
  if (profile.apiTransitions && typeof profile.apiTransitions === 'object') {
    for (const [fromAct, targets] of Object.entries(profile.apiTransitions)) {
      if (!targets || typeof targets !== 'object') continue;
      const dest = workerTelemetry.transitions[fromAct] || (workerTelemetry.transitions[fromAct] = Object.create(null));
      for (const [toAct, cnt] of Object.entries(targets)) {
        dest[toAct] = Math.max(Number(dest[toAct] || 0), Number(cnt || 0));
      }
    }
  }
  if (Array.isArray(profile.learningLog) && profile.learningLog.length && !workerTelemetry.learningLog.length) {
    workerTelemetry.learningLog = profile.learningLog.slice(0, 15);
  }
  return analyzeTelemetry({ collectionCounts: counts });
}

/**
 * Real online SGD training step against base-database observations.
 */
function onlineTrainStep(payload) {
  const obsList = Array.isArray(payload?.observations) ? payload.observations : [];
  if (!obsList.length) {
    return { updated: false, brain: workerTelemetry.brain };
  }
  const lr = Number(workerTelemetry.brain.learningRate || 0.08) * 0.25;
  const wLat = workerTelemetry.brain.latencyWeights.slice();
  const wPage = workerTelemetry.brain.pagePolicyWeights.slice();
  let lossSum = 0;
  let trainedNow = 0;
  let rejectedQuality = 0;
  const seenBatch = new Set();

  for (let i = 0; i < obsList.length; i++) {
    const obs = obsList[i] || {};
    const col = String(obs.collection || 'general');
    const ms = Number(obs.elapsedMs);
    if (!Number.isFinite(ms) || ms <= 0 || ms > 60000 || obs.error === true) {
      if (obs.error === true || !Number.isFinite(ms)) rejectedQuality++;
      continue;
    }
    const sig = col + '|' + Math.round(ms) + '|' + Number(obs.pageSize || 0);
    if (seenBatch.has(sig) && obsList.length > 3) {
      rejectedQuality++;
      continue;
    }
    seenBatch.add(sig);

    const rows = Number(workerTelemetry.counts[col] || 0);
    const density = col === 'invoices' ? 1.0 : (col === 'products' ? 0.55 : 0.35);
    const logRowsNorm = Math.log(1 + rows) / 14.0;
    const curPage = Number(obs.pageSize || workerTelemetry.collections[col]?.optimalPageSize || predictOptimalPageSize(col, rows, ms));
    const pageNorm = curPage / 50.0;
    const targetLat = Math.min(1.0, ms / 250.0);

    const xLat = [1.0, logRowsNorm, pageNorm, density];
    const predLat = wLat[0] * xLat[0] + wLat[1] * xLat[1] + wLat[2] * xLat[2] + wLat[3] * xLat[3];
    const errLat = Math.max(-0.5, Math.min(0.5, predLat - targetLat));
    lossSum += errLat * errLat;
    for (let j = 0; j < 4; j++) {
      wLat[j] = round5(Math.max(-3.0, Math.min(3.0, wLat[j] - lr * errLat * xLat[j])));
    }

    // Policy target: shift smaller on slow (>240ms), larger on fast (<90ms)
    const targetPage = ms > 240 ? Math.max(0.2, pageNorm - 0.1) : (ms < 90 && rows < 50000 ? Math.min(1.0, pageNorm + 0.08) : pageNorm);
    const xPage = [1.0, logRowsNorm, targetLat, density];
    const predPage = wPage[0] * xPage[0] + wPage[1] * xPage[1] + wPage[2] * xPage[2] + wPage[3] * xPage[3];
    const errPage = Math.max(-0.4, Math.min(0.4, predPage - targetPage));
    for (let j = 0; j < 4; j++) {
      wPage[j] = round5(Math.max(-3.0, Math.min(3.0, wPage[j] - lr * errPage * xPage[j])));
    }
    trainedNow++;
  }

  if (trainedNow > 0) {
    workerTelemetry.brain.latencyWeights = wLat;
    workerTelemetry.brain.pagePolicyWeights = wPage;
    workerTelemetry.brain.epochs++;
    workerTelemetry.brain.episodesTrained += trainedNow;
    workerTelemetry.brain.lastLoss = round5(lossSum / trainedNow);
    pushLearnNote(`SGD Epoch #${workerTelemetry.brain.epochs}: trained on ${trainedNow} base-DB episodes (loss=${workerTelemetry.brain.lastLoss})`);
  }

  return {
    updated: trainedNow > 0,
    trainedNow,
    brain: workerTelemetry.brain
  };
}

// Shared by the offline trainer and this worker. Keep Devanagari combining marks.
function intentFeatures(text) {
  const words=String(text || '').normalize('NFC').toLowerCase()
    .replace(/\binv[-/]?\d+\b/gu,'invoiceid').replace(/\p{N}+/gu,' number ')
    .match(/[\p{L}\p{M}]+/gu) || [];
  return [...new Set([...words,...words.slice(1).map((w,i)=>words[i]+' '+w)])];
}

// Index only tokens that carry a learned weight. Keep original class order for ties.
let intentIndex;
function classifyIntent(payload) {
  const tokens=intentFeatures(payload?.text);
  if (intentIndex?.source !== INTENT_WEIGHTS) {
    const names=Object.keys(INTENT_WEIGHTS), postings=new Map();
    names.forEach((name,i)=>{
      for (const [term,weight] of Object.entries(INTENT_WEIGHTS[name])) {
        if (!postings.has(term)) postings.set(term,[]);
        postings.get(term).push({i,weight});
      }
    });
    intentIndex={source:INTENT_WEIGHTS,names,postings};
  }
  const {names,postings}=intentIndex;
  const scores=new Float64Array(names.length);
  for(const term of tokens){
    const entries=postings.get(term);
    if(entries)for(const {i,weight} of entries)scores[i]+=weight;
  }
  let bestIntent = 'snapshot';
  let bestScore = 0;
  let secondScore = 0;
  for (let i=0;i<names.length;i++) {
    const score=scores[i], intent=names[i];
    if (score > bestScore) {
      secondScore = bestScore;
      bestScore = score;
      bestIntent = intent;
    } else if (score > secondScore) {
      secondScore = score;
    }
  }
  const confidence = bestScore > 0 ? round2(bestScore / Math.max(1, bestScore + secondScore * 0.5)) : 0;
  return { intent: bestScore > 0 ? bestIntent : 'snapshot', confidence, score: bestScore };
}

function recordObservation(payload) {
  const key = String(payload.key || 'general');
  const ms = Math.max(0, Number(payload.elapsedMs) || 0);
  const rowCount = Number(workerTelemetry.counts[key] || 0);

  if (payload.cacheHit === true) workerTelemetry.cacheHits++;
  else if (payload.cacheHit === false) workerTelemetry.cacheMisses++;
  if (payload.prefetchHit === true) workerTelemetry.prefetchHits++;
  if (payload.error === true) workerTelemetry.errors++;

  if (ms > 0) {
    const prev = workerTelemetry.emaMs[key];
    workerTelemetry.emaMs[key] = prev === undefined ? ms : (prev * 0.65 + ms * 0.35);
  }

  const col = workerTelemetry.collections[key] || {
    emaMs: ms,
    samples: 0,
    accessCount: 0,
    errorCount: 0,
    cacheHits: 0,
    prefetchIssued: 0,
    prefetchHits: 0,
    optimalPageSize: predictOptimalPageSize(key, rowCount, ms),
    prefetchDepth: 1
  };
  col.samples++;
  if (!payload.background) col.accessCount = (col.accessCount || 0) + 1;
  if (payload.cacheHit === true) col.cacheHits = (col.cacheHits || 0) + 1;
  if (payload.prefetchIssued === true) col.prefetchIssued = (col.prefetchIssued || 0) + 1;
  if (payload.prefetchHit === true) col.prefetchHits = (col.prefetchHits || 0) + 1;
  if (payload.error === true) col.errorCount = (col.errorCount || 0) + 1;
  if (ms > 0) col.emaMs = round2(workerTelemetry.emaMs[key] || ms);

  if (workerTelemetry.counts[key] !== undefined && col.samples >= 5 && (col.samples % 5 === 0 || payload.error || ms > 450)) {
    const curSize = Number(col.optimalPageSize || predictOptimalPageSize(key, rowCount, col.emaMs));
    if ((payload.error || col.emaMs > 340) && curSize > 10) {
      const nextSize = stepPageSize(curSize, -1, rowCount);
      if (nextSize !== curSize) {
        col.optimalPageSize = nextSize;
        pushLearnNote(`Brain tuned ${key} pageSize ${curSize} -> ${nextSize} (${col.emaMs}ms)`);
      }
    } else if (!payload.error && col.emaMs > 0 && col.emaMs < 115 && rowCount < 50000) {
      const nextSize = stepPageSize(curSize, 1, rowCount);
      if (nextSize !== curSize) {
        col.optimalPageSize = nextSize;
        pushLearnNote(`Brain boosted ${key} pageSize ${curSize} -> ${nextSize} (${col.emaMs}ms)`);
      }
    }

    if ((col.prefetchIssued || 0) >= 6) {
      const hitRate = (col.prefetchHits || 0) / Math.max(1, col.prefetchIssued);
      const curDepth = Number(col.prefetchDepth ?? 1);
      if (hitRate >= 0.35 && curDepth < 2 && col.emaMs < 300) {
        col.prefetchDepth = 2;
        pushLearnNote(`Brain expanded ${key} prefetch depth -> 2x`);
      } else if (col.prefetchIssued >= 10 && hitRate < 0.08 && curDepth > 0) {
        col.prefetchDepth = 0;
        pushLearnNote(`Brain paused ${key} prefetch (low ${Math.round(hitRate * 100)}% hit)`);
      }
    }
  }

  workerTelemetry.collections[key] = col;
  workerTelemetry.experienceCount++;
  return { key, emaMs: round2(col.emaMs), experienceCount: workerTelemetry.experienceCount };
}

function recommendDebounce(emaMs) {
  const ms = Number(emaMs || 0);
  if (ms <= 0) return 200;
  return Math.round(Math.max(110, Math.min(350, 90 + ms * 0.3)));
}

// Keep at most one bounded preview in this worker. Only normalized arithmetic
// inputs participate. The order of addition and all rounding remain unchanged.
let previousPreview = null;
function computeLineItemsSlice(items, interState) {
  const list = Array.isArray(items) ? items : [];
  const previous = previousPreview?.interState === interState ? previousPreview : null;
  const keys = list.length>=17 && list.length<=2048 ? new Float64Array(list.length*5) : null;
  let reused=0;
  let taxable = 0, cgst = 0, sgst = 0, igst = 0, cess = 0, total = 0;
  const lines = new Array(list.length);

  for (let i = 0; i < list.length; i++) {
    const it = list[i] || {};
    const qty = Math.max(0, Number(it.qty ?? it.quantity ?? 1));
    const rate = Math.max(0, Number(it.rate ?? it.sale ?? it.price ?? 0));
    const discPct = Math.min(100, Math.max(0, Number(it.discount ?? it.disc ?? 0)));
    const gstRate = Math.max(0, Number(it.gst ?? it.gstRate ?? 0));
    const cessRate = Math.max(0, Number(it.cess ?? it.cessRate ?? 0));
    if(keys){
      const k=5*i;
      keys[k]=qty; keys[k+1]=rate; keys[k+2]=discPct; keys[k+3]=gstRate; keys[k+4]=cessRate;
      if(previous && previous.keys[k]===qty && previous.keys[k+1]===rate &&
         previous.keys[k+2]===discPct && previous.keys[k+3]===gstRate && previous.keys[k+4]===cessRate){
        const line=previous.lines[i];
        taxable+=line.taxable; cgst+=line.cgst; sgst+=line.sgst;
        igst+=line.igst; cess+=line.cess; total+=line.total;
        lines[i]=line;
        reused++;
        continue;
      }
    }

    const gross = qty * rate;
    const discAmt = gross * (discPct / 100);
    const lineTaxable = round2(gross - discAmt);
    const lineGst = round2(lineTaxable * (gstRate / 100));
    const lineCess = round2(lineTaxable * (cessRate / 100));
    const lineCgst = interState ? 0 : round2(lineGst / 2);
    const lineSgst = interState ? 0 : round2(lineGst - lineCgst);
    const lineIgst = interState ? lineGst : 0;
    const lineTotal = round2(lineTaxable + lineGst + lineCess);

    taxable += lineTaxable;
    cgst += lineCgst;
    sgst += lineSgst;
    igst += lineIgst;
    cess += lineCess;
    total += lineTotal;

    lines[i] = { index: i, taxable: lineTaxable, gst: lineGst, cgst: lineCgst, sgst: lineSgst, igst: lineIgst, cess: lineCess, total: lineTotal };
  }

  previousPreview=keys?{keys,lines,interState,reused}:null;
  return { lines, taxable: round2(taxable), cgst: round2(cgst), sgst: round2(sgst), igst: round2(igst), gst: round2(cgst + sgst + igst), cess: round2(cess), total: round2(total) };
}

function classifyApiCategory(action, explicitReadOnly) {
  const act = String(action || '');
  if (API_MCP_BLUEPRINT[act]) return API_MCP_BLUEPRINT[act].category;
  if (/^(?:save_|delete_|restore_|create_|close_|switch_|client_save|client_delete|ai_action_commit|recalculate_|ledger_post|ledger_reverse|ledger_lock|ledger_setup|import_)/.test(act)) {
    return 'write';
  }
  if (/^(?:connect|account_|portal_|session_|captcha_)/.test(act)) return 'auth';
  if (explicitReadOnly === true || /^(?:get_|load_|search_|dashboard_|preview_|owner_activity|client_list|system_health|sync_heartbeat)/.test(act)) {
    return 'read';
  }
  return explicitReadOnly === false ? 'write' : 'ops';
}

function computeActionReadiness(entry) {
  const bp = API_MCP_BLUEPRINT[entry.action] || null;
  const calls = Math.max(0, Number(entry.calls || 0));
  const errRate = calls > 0 ? Number(entry.errorCount || 0) / calls : 0;
  if (entry.category === 'write' || entry.category === 'auth') {
    return Math.round(Math.min(45, calls * 5) * Math.max(0.2, 1 - errRate));
  }
  if (bp) {
    const samplePts = Math.min(35, calls * (35 / Math.max(1, bp.minSamples + 2)));
    const reliabilityPts = Math.max(0, (1 - errRate * 2) * 20);
    const speedBonus = (Number(entry.emaMs || 0) > 0 && Number(entry.emaMs) < 350) ? 5 : 0;
    return Math.max(0, Math.min(100, Math.round(40 + samplePts + reliabilityPts + speedBonus)));
  }
  // Unmapped read/report actions earn shadow-readiness as they are observed cleanly.
  const shadowPts = Math.min(45, calls * 6) + Math.max(0, (1 - errRate * 2) * 20);
  return Math.max(0, Math.min(68, Math.round(shadowPts)));
}

function recordApiAction(payload) {
  const action = String(payload?.action || '').replace(/[^A-Za-z0-9_.:-]/g, '').slice(0, 64);
  if (!action) return null;

  const bp = API_MCP_BLUEPRINT[action] || null;
  const category = classifyApiCategory(action, payload?.readOnly);
  const ms = Math.max(0, Math.min(60000, Number(payload?.elapsedMs || 0)));
  const serverMs = Math.max(0, Math.min(60000, Number(payload?.serverMs || 0)));
  const sqlMs = Math.max(0, Math.min(60000, Number(payload?.sqlMs || 0)));
  const queries = Math.max(0, Number(payload?.queries || 0));
  const bytes = Math.max(0, Number(payload?.bytes || 0));
  const prevAction = String(payload?.prevAction || '').replace(/[^A-Za-z0-9_.:-]/g, '').slice(0, 64);
  const routedVia = String(payload?.routedVia || 'api');
  const isError = payload?.error === true;
  const isCacheHit = routedVia === 'mcp_cache' || payload?.cacheHit === true;
  const isCoalesced = routedVia === 'mcp_batch' || routedVia === 'coalesced';
  const isMcpRouted = routedVia === 'mcp_tool' || routedVia === 'mcp_batch';

  const cur = workerTelemetry.actions[action] || {
    action,
    category,
    readOnly: category === 'read' || category === 'report',
    mcpTool: bp ? bp.mcpTool : null,
    directShift: Boolean(bp && bp.directShift),
    batchable: Boolean(bp && bp.batchable),
    calls: 0,
    emaMs: ms,
    emaServerMs: serverMs,
    emaSqlMs: sqlMs,
    emaQueries: queries,
    emaBytes: bytes,
    errorCount: 0,
    slowCount: 0,
    cacheHits: 0,
    coalescedHits: 0,
    mcpRoutedCalls: 0,
    assistedCalls: 0,
    readinessScore: 0,
    lastSeenAt: 0
  };

  const prevReady = Number(cur.readinessScore || 0);
  const blend = (prev, next) => next > 0 ? round2(prev > 0 ? prev * 0.7 + next * 0.3 : next) : round2(prev || 0);
  cur.calls++;
  if (ms > 0) cur.emaMs = blend(cur.emaMs, ms);
  if (serverMs > 0) cur.emaServerMs = blend(cur.emaServerMs, serverMs);
  if (sqlMs > 0) cur.emaSqlMs = blend(cur.emaSqlMs, sqlMs);
  if (queries > 0) cur.emaQueries = blend(cur.emaQueries, queries);
  if (bytes > 0) cur.emaBytes = blend(cur.emaBytes, bytes);
  if (isError) cur.errorCount++;
  if (ms > 450 || serverMs > 450 || Number(payload?.slow || 0) > 0) cur.slowCount++;
  if (isCacheHit) {
    cur.cacheHits++;
    cur.assistedCalls++;
  }
  if (isCoalesced) {
    cur.coalescedHits++;
    cur.assistedCalls++;
  }
  if (isMcpRouted) {
    cur.mcpRoutedCalls++;
    cur.assistedCalls++;
  }
  cur.lastSeenAt = Date.now();
  cur.readinessScore = computeActionReadiness(cur);
  workerTelemetry.actions[action] = cur;

  if (prevReady < 75 && cur.readinessScore >= 75 && bp) {
    pushLearnNote(`Action '${action}' trained to ${cur.readinessScore}% MCP readiness (${bp.mcpTool})`);
  }

  if (prevAction && prevAction !== action) {
    const dest = workerTelemetry.transitions[prevAction] || (workerTelemetry.transitions[prevAction] = Object.create(null));
    dest[action] = Number(dest[action] || 0) + 1;
    const targets = Object.entries(dest).sort((a, b) => b[1] - a[1]);
    if (targets.length > 10) {
      workerTelemetry.transitions[prevAction] = Object.fromEntries(targets.slice(0, 10));
    }
    const sources = Object.keys(workerTelemetry.transitions);
    if (sources.length > 36) {
      delete workerTelemetry.transitions[sources[0]];
    }
  }

  return {
    action,
    readinessScore: cur.readinessScore,
    mcpTool: cur.mcpTool,
    calls: cur.calls
  };
}

function predictNextActions(payload) {
  const fromAction = String(payload?.action || '');
  const map = workerTelemetry.transitions[fromAction];
  if (!map) return { fromAction, predictions: [] };
  const entries = Object.entries(map);
  const total = entries.reduce((sum, [, cnt]) => sum + Number(cnt || 0), 0);
  if (total < 2) return { fromAction, predictions: [] };
  const predictions = entries
    .map(([nextAction, count]) => ({
      action: nextAction,
      count: Number(count),
      prob: round2(Number(count) / total),
      mcpTool: API_MCP_BLUEPRINT[nextAction]?.mcpTool || workerTelemetry.actions[nextAction]?.mcpTool || null,
      readOnly: classifyApiCategory(nextAction) !== 'write'
    }))
    .filter(item => item.prob >= 0.25)
    .sort((a, b) => b.prob - a.prob)
    .slice(0, 4);
  return { fromAction, totalTransitions: total, predictions };
}

function presentResultSlice(payload) {
  const domain = String(payload?.domain || 'general');
  const rows = Array.isArray(payload?.records) ? payload.records : [];
  const baseSummary = summarizeRegisterSlice(domain, rows);
  const statusCounts = Object.create(null);
  let settled = 0, partial = 0, unpaid = 0;

  for (let i = 0; i < rows.length; i++) {
    const r = rows[i] || {};
    const st = String(r.status || r.paymentStatus || r.serviceStatus || '').trim();
    if (st) {
      statusCounts[st] = (statusCounts[st] || 0) + 1;
      const lower = st.toLowerCase();
      if (lower === 'paid' || lower === 'active' || lower === 'settled') settled++;
      else if (lower.includes('part')) partial++;
      else if (lower.includes('unpaid') || lower.includes('overdue') || lower.includes('pending')) unpaid++;
    }
  }

  return {
    ...baseSummary,
    statusCounts,
    settled,
    partial,
    unpaid,
    formattedAt: Date.now()
  };
}

function summarizeRegisterSlice(domain, records) {
  const rows = Array.isArray(records) ? records : [];
  let amountSum = 0, dueSum = 0, gstSum = 0, lowStock = 0;
  for (let i = 0; i < rows.length; i++) {
    const r = rows[i] || {};
    amountSum += Number(r.total ?? r.grandTotal ?? r.amount ?? 0) || 0;
    dueSum += Number(r.amountDue ?? r.due ?? r.balanceDue ?? 0) || 0;
    gstSum += Number(r.gst ?? 0) || 0;
    if (domain === 'products') {
      const stock = Number(r.stock ?? r.currentStock ?? r.opening ?? 0);
      if (stock <= Number(r.min ?? 5)) lowStock++;
    }
  }
  return { domain, count: rows.length, amountSum: round2(amountSum), dueSum: round2(dueSum), gstSum: round2(gstSum), lowStock };
}

function splitWorkIntoChunks(items, maxChunkSize) {
  const list = Array.isArray(items) ? items : [];
  const size = Math.max(1, Math.min(250, Number(maxChunkSize) || 10));
  const chunks = [];
  for (let i = 0; i < list.length; i += size) chunks.push(list.slice(i, i + size));
  return chunks;
}

function analyzeTelemetry(payload) {
  const counts = payload?.collectionCounts || workerTelemetry.counts;
  if (payload?.collectionCounts) Object.assign(workerTelemetry.counts, payload.collectionCounts);

  const domains = new Set([...Object.keys(counts), ...Object.keys(workerTelemetry.emaMs), 'invoices', 'products', 'customers', 'purchases', 'expenses']);
  const pageSizes = {};
  const prefetchDepths = {};
  const debounces = {};
  let latencySum = 0, latencyCount = 0, totalRecords = 0;

  for (const cnt of Object.values(counts)) totalRecords += Number(cnt || 0);

  for (const d of domains) {
    const ms = workerTelemetry.emaMs[d] || 0;
    if (ms > 0) { latencySum += ms; latencyCount++; }
    const learned = workerTelemetry.collections[d];
    pageSizes[d] = ms > 450 ? 10 : predictOptimalPageSize(d, counts[d] || 0, ms);
    prefetchDepths[d] = learned?.prefetchDepth !== undefined ? Number(learned.prefetchDepth) : 1;
    debounces[d] = recommendDebounce(ms);
  }

  const avgMs = latencyCount > 0 ? latencySum / latencyCount : 0;
  const totalLookups = workerTelemetry.cacheHits + workerTelemetry.cacheMisses;
  const hitRate = totalLookups > 0 ? round2((workerTelemetry.cacheHits / totalLookups) * 100) : 100;
  const errorRate = totalLookups > 0 ? workerTelemetry.errors / Math.max(1, totalLookups) : 0;

  const cap = computeCapacityScale(totalRecords, avgMs, errorRate);
  if (cap.tier !== workerTelemetry.capacityTier && workerTelemetry.experienceCount > 0) {
    pushLearnNote(`Capacity scaled to Tier ${cap.tier} (${cap.label}) · ${cap.concurrency} parallel lanes`);
  }
  workerTelemetry.capacityTier = cap.tier;
  workerTelemetry.capacityLabel = cap.label;

  const maturity = computeMaturity(workerTelemetry.experienceCount);
  workerTelemetry.learningLevel = maturity.level;
  workerTelemetry.learningLabel = maturity.label;

  const actionEntries = Object.values(workerTelemetry.actions);
  let mappedActions = 0, readyActions = 0, assistedCalls = 0, mcpRoutedCalls = 0;
  for (let i = 0; i < actionEntries.length; i++) {
    const a = actionEntries[i];
    if (a.mcpTool) mappedActions++;
    if (Number(a.readinessScore || 0) >= 75) readyActions++;
    assistedCalls += Number(a.assistedCalls || 0);
    mcpRoutedCalls += Number(a.mcpRoutedCalls || 0);
  }
  const migrationReadinessPct = actionEntries.length > 0
    ? round2(actionEntries.reduce((s, a) => s + Number(a.readinessScore || 0), 0) / actionEntries.length)
    : 0;

  const analysis = {
    avgLatencyMs: round2(avgMs),
    cacheHitRatePct: hitRate,
    prefetchHits: workerTelemetry.prefetchHits,
    experienceCount: workerTelemetry.experienceCount,
    learningLevel: maturity.level,
    learningLabel: maturity.label,
    capacityTier: cap.tier,
    capacityLabel: cap.label,
    recommendedConcurrency: cap.concurrency,
    recommendedBudgetMs: cap.budgetMs,
    defaultPrefetchDepth: cap.prefetchDepth,
    recommendedPageSizes: pageSizes,
    recommendedPrefetchDepths: prefetchDepths,
    recommendedDebounces: debounces,
    prefetchEnabled: avgMs < 650 && errorRate < 0.2,
    apiActionsObserved: actionEntries.length,
    mcpMappedActions: mappedActions,
    mcpReadyActions: readyActions,
    assistedCalls,
    mcpRoutedCalls,
    migrationReadinessPct,
    brain: workerTelemetry.brain,
    learningLog: workerTelemetry.learningLog.slice(0, 12),
    analyzedAt: Date.now()
  };
  workerTelemetry.lastAnalysis = analysis;
  return analysis;
}

self.onmessage = function (event) {
  const msg = event.data || {};
  const id = msg.id;
  const op = msg.op;
  const payload = msg.payload || {};

  try {
    let result;
    if (op === 'ping') {
      result = { ready: true, worker: 'billcraft-micro-worker/5.0' };
    } else if (op === 'hydrate_memory') {
      result = hydrateMemory(payload);
    } else if (op === 'note_metric') {
      result = recordObservation(payload);
    } else if (op === 'record_api_action') {
      result = recordApiAction(payload);
    } else if (op === 'predict_next_actions') {
      result = predictNextActions(payload);
    } else if (op === 'present_result') {
      result = presentResultSlice(payload);
    } else if (op === 'online_train_step') {
      result = onlineTrainStep(payload);
    } else if (op === 'classify_intent') {
      result = classifyIntent(payload);
    } else if (op === 'get_memory_snapshot') {
      result = {
        experienceCount: workerTelemetry.experienceCount,
        collections: workerTelemetry.collections,
        apiActions: workerTelemetry.actions,
        apiTransitions: workerTelemetry.transitions,
        brain: workerTelemetry.brain,
        learningLog: workerTelemetry.learningLog,
        analysis: workerTelemetry.lastAnalysis
      };
    } else if (op === 'analyze_telemetry') {
      result = analyzeTelemetry(payload);
    } else if (op === 'calc_lines') {
      result = computeLineItemsSlice(payload.items, Boolean(payload.interState));
    } else if (op === 'summarize_slice') {
      result = summarizeRegisterSlice(String(payload.domain || ''), payload.records);
    } else if (op === 'split_chunks') {
      result = { chunks: splitWorkIntoChunks(payload.items, payload.chunkSize) };
    } else if (op === 'diagnose_worker') {
      const b = workerTelemetry.brain || {};
      const finiteArr = arr => Array.isArray(arr) && arr.length === 4 && arr.every(v => Number.isFinite(v) && Math.abs(v) <= 5);
      const weightsOk = finiteArr(b.latencyWeights) && finiteArr(b.pagePolicyWeights);
      result = {
        status: weightsOk ? 'healthy' : 'critical',
        weightsValid: weightsOk,
        epochs: Number(b.epochs || 0),
        lastLoss: Number(b.lastLoss || 0),
        observedActions: Object.keys(workerTelemetry.actions || {}).length,
        experienceCount: workerTelemetry.experienceCount
      };
    } else {
      throw new Error(`Unknown worker op: ${op}`);
    }
    self.postMessage({ id, ok: true, result });
  } catch (err) {
    self.postMessage({ id, ok: false, error: err?.message || 'Worker error' });
  }
};
