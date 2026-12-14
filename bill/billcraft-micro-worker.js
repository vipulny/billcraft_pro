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
    -0.02741,
    0.06816,
    0.01381,
    0.15641
  ],
  "pagePolicyWeights": [
    0.60259,
    -0.08596,
    -0.14468,
    0.13669
  ],
  "lastLoss": 0.00875,
  "intentAccuracyPct": 97.15
};
let INTENT_WEIGHTS = {
  "sales": {
    "बिक्री": 3.566,
    "लिए बिक्री": 2.523,
    "trurover": 1.811,
    "turnover": 1.909,
    "turnover for": 1.657,
    "रकम": 0.447,
    "बिक्री की": 1.749,
    "की रकम": 1.749,
    "total": 0.928,
    "sales": 1.821,
    "total sales": 2.087,
    "sales for": 0.675,
    "liye trurover": 1.686,
    "bikri": 2.769,
    "liye bikri": 1.586,
    "कुल": 0.862,
    "लिए कुल": 0.824,
    "कुल बिक्री": 1.888,
    "revenue": 2.158,
    "me sales": 1.406,
    "sales revenue": 2.158,
    "revenue for": 1.893,
    "kul": 1.941,
    "liye kul": 1.833,
    "kul sale": 1.941,
    "कारोबार": 1.822,
    "कुल कारोबार": 1.822,
    "liye total": 1.732,
    "total bikri": 1.833,
    "turn": 1.789,
    "over": 1.789,
    "ki": 0.347,
    "report": 1.789,
    "liye turn": 1.681,
    "turn over": 1.789,
    "over ki": 1.789,
    "ki report": 1.789,
    "टर्नओवर": 1.952,
    "लिए टर्नओवर": 1.833,
    "amount": 1.989,
    "sales amount": 1.989,
    "amount for": 1.738
  },
  "productDraft": {
    "product": 2.468,
    "banao": 0.81,
    "white": 0.581,
    "tape": 0.597,
    "sale": 3.305,
    "number": 1.338,
    "product banao": 3.56,
    "tape sale": 1.473,
    "sale number": 6.912,
    "नया": 1.068,
    "प्रोडक्ट": 1.492,
    "silver": 0.55,
    "register": 0.628,
    "नया प्रोडक्ट": 3.414,
    "register sale": 1.57,
    "add": 1.322,
    "green": 0.563,
    "pencil": 0.527,
    "add product": 4.792,
    "gold": 0.592,
    "notebook": 0.544,
    "notebook sale": 1.466,
    "clip": 0.62,
    "clip sale": 1.548,
    "create": 0.755,
    "item": 1.185,
    "grey": 0.538,
    "price": 1.492,
    "create item": 3.409,
    "price number": 3.409,
    "blue": 0.575,
    "gst": 0.838,
    "gst number": 4.091,
    "black": 0.581,
    "brush": 0.568,
    "brush sale": 1.451,
    "purple": 0.545,
    "stapler": 0.532,
    "उत्पाद": 2.695,
    "जोड़ें": 0.763,
    "उत्पाद जोड़ें": 2.695,
    "eraser": 0.627,
    "eraser sale": 1.627,
    "red": 0.548,
    "pen": 0.522,
    "pen sale": 1.481,
    "marker": 0.548,
    "orange": 0.624,
    "marker sale": 1.57,
    "yellow": 0.609,
    "paper": 0.578,
    "paper sale": 1.412,
    "pink": 0.541,
    "stapler sale": 1.373,
    "folder": 0.553,
    "folder sale": 1.326
  },
  "search": {
    "lookup": 2.076,
    "wholesale": 2.263,
    "supplier demo": 1.69,
    "demo wholesale": 2.263,
    "wholesale number": 2.263,
    "dhundo": 2.197,
    "खोजें": 3.062,
    "kindly": 0.714,
    "product": 0.594,
    "tape": 0.232,
    "lookup product": 1.591,
    "फोन": 1.726,
    "का फोन": 1.726,
    "silver": 0.24,
    "marker": 0.274,
    "rate": 1.683,
    "dikhao": 0.293,
    "ka rate": 1.683,
    "rate dikhao": 1.683,
    "कीमत": 0.496,
    "की कीमत": 0.496,
    "कीमत खोजें": 1.653,
    "find": 2.667,
    "item": 0.737,
    "green": 0.265,
    "find item": 1.744,
    "प्रोडक्ट": 0.341,
    "grey": 0.267,
    "ढूँढो": 1.683,
    "stapler": 0.229,
    "khojo": 1.659,
    "find customer": 1.696,
    "white": 0.25,
    "pen": 0.249,
    "phone": 2.794,
    "भाव": 1.641,
    "दिखाओ": 0.285,
    "का भाव": 1.641,
    "भाव दिखाओ": 1.641,
    "search": 1.702,
    "pink": 0.247,
    "search product": 1.702,
    "eraser": 0.237,
    "pencil": 0.251,
    "ka phone": 1.82,
    "red": 0.274,
    "price": 0.339,
    "ka price": 1.677,
    "notebook": 0.282
  },
  "pnl": {
    "net": 4.362,
    "loss": 3.444,
    "me net": 1.499,
    "net loss": 2.235,
    "loss for": 2.934,
    "लाभ": 3.405,
    "और": 2.162,
    "हानि": 2.162,
    "लिए लाभ": 2.034,
    "लाभ और": 2.162,
    "और हानि": 2.162,
    "profit": 5.247,
    "and": 2.224,
    "profit and": 2.224,
    "and loss": 2.224,
    "मुनाफा": 2.116,
    "लिए मुनाफा": 1.998,
    "nuksan": 2.167,
    "net profit": 3.362,
    "profit for": 2.972,
    "liye nuksan": 2.028,
    "शुद्ध": 2.246,
    "लिए शुद्ध": 2.098,
    "शुद्ध लाभ": 2.246,
    "gross": 2.274,
    "gross profit": 2.274,
    "liye net": 2.081,
    "munafa": 2.301,
    "liye munafa": 2.179,
    "नुकसान": 2.139,
    "लिए नुकसान": 1.974
  },
  "expenses": {
    "व्यय": 2.044,
    "लिए व्यय": 1.918,
    "expenses": 3.772,
    "hisab": 0.323,
    "liye expenses": 1.832,
    "expenses ka": 1.951,
    "ka hisab": 0.323,
    "expense": 1.895,
    "summary": 0.398,
    "expense summary": 1.895,
    "summary for": 0.547,
    "खर्च": 4.035,
    "लिए खर्च": 1.94,
    "total": 0.893,
    "expenditure": 1.889,
    "total expenditure": 1.889,
    "expenditure for": 1.617,
    "kharch": 2.192,
    "liye kharch": 2.044,
    "spending": 1.815,
    "on": 1.815,
    "operations": 1.815,
    "spending on": 1.815,
    "on operations": 1.815,
    "कुल": 0.363,
    "लिए कुल": 0.346,
    "कुल खर्च": 1.957,
    "operating": 1.838,
    "operating expenses": 1.838,
    "kharchon": 2.001,
    "liye kharchon": 1.844,
    "kharchon ka": 2.001,
    "ka total": 2.001,
    "operations for": 1.541,
    "kharcha": 2.124,
    "liye kharcha": 2.012,
    "कारोबारी": 2.071,
    "लिए कारोबारी": 1.951,
    "कारोबारी खर्च": 2.071,
    "expenses for": 2.571
  },
  "invoice": {
    "bill": 0.523,
    "invoiceid": 9.651,
    "balance": 0.766,
    "bill invoiceid": 3.232,
    "invoiceid balance": 2.098,
    "इनवॉइस": 1.99,
    "का": 0.729,
    "विवरण": 1.99,
    "इनवॉइस invoiceid": 1.99,
    "invoiceid का": 4.105,
    "का विवरण": 1.99,
    "please bill": 1.334,
    "zara": 0.351,
    "ki": 0.503,
    "baki": 0.36,
    "invoiceid ki": 2.079,
    "ki baki": 2.079,
    "बकाया": 0.518,
    "का बकाया": 0.661,
    "invioce": 2.079,
    "mai": 2.079,
    "kya": 2.079,
    "hai": 1.613,
    "invioce invoiceid": 2.079,
    "invoiceid mai": 2.079,
    "mai kya": 2.079,
    "kya hai": 2.079,
    "invoice": 1.453,
    "invoice number": 2.065,
    "number invoiceid": 2.065,
    "details": 2.157,
    "please invoice": 2.061,
    "invoice invoiceid": 3.346,
    "invoiceid details": 2.157,
    "बिल": 0.637,
    "की": 0.414,
    "जानकारी": 2.056,
    "ज़रा बिल": 1.358,
    "बिल invoiceid": 3.263,
    "invoiceid की": 2.056,
    "की जानकारी": 2.056,
    "भुगतान": 0.727,
    "का भुगतान": 0.727,
    "hisab": 0.339,
    "invoiceid ka": 3.2,
    "ka hisab": 0.339,
    "बार बिल": 1.382,
    "items": 2.075,
    "items in": 2.075,
    "in invoiceid": 2.075,
    "kindly": 0.823,
    "कृपया बिल": 1.405,
    "ka detail": 2.17,
    "kindly invoice": 1.623
  },
  "billDraft": {
    "jaya": 0.526,
    "dev": 0.57,
    "bill": 2.36,
    "banao": 0.705,
    "number": 1.367,
    "pink": 0.599,
    "eraser": 0.566,
    "ka bill": 3.294,
    "bill banao": 3.294,
    "banao number": 3.294,
    "number pink": 1.414,
    "बिल": 1.52,
    "बनाएं": 3.204,
    "ravi": 0.524,
    "joshi": 0.529,
    "black": 0.579,
    "notebook": 0.601,
    "मात्रा": 3.204,
    "बिल बनाएं": 3.204,
    "मात्रा number": 3.204,
    "neha": 0.449,
    "kumar": 0.509,
    "red": 0.546,
    "create": 0.702,
    "nisha": 0.507,
    "kapur": 0.546,
    "x": 4.942,
    "create bill": 3.253,
    "bill for": 3.253,
    "x number": 4.942,
    "das": 0.497,
    "grey": 0.617,
    "marker": 0.59,
    "number grey": 1.359,
    "green": 0.571,
    "craete": 3.178,
    "deepak": 0.574,
    "purple": 0.618,
    "brush": 0.619,
    "craete bill": 3.178,
    "make": 3.162,
    "invoice": 0.704,
    "stapler": 0.588,
    "make invoice": 3.162,
    "invoice for": 3.162,
    "number red": 1.373,
    "riya": 0.539,
    "silver": 0.562,
    "register": 0.567,
    "farah": 0.541,
    "gupta": 0.521,
    "number purple": 1.366,
    "raj": 0.497,
    "rao": 0.537,
    "gold": 0.603,
    "pen": 0.623,
    "kavya": 0.519,
    "blue": 0.649,
    "white": 0.586,
    "arjun": 0.506,
    "clip": 0.579,
    "roy": 0.49,
    "बनाओ": 3.241,
    "का बिल": 3.241,
    "बिल बनाओ": 3.241,
    "बनाओ number": 3.241,
    "number gold": 1.421,
    "jain": 0.518,
    "tape": 0.556,
    "number black": 1.345,
    "verma": 0.548,
    "yellow": 0.584,
    "sharma": 0.461,
    "rahul": 0.552,
    "paper": 0.59,
    "khan": 0.583,
    "pencil": 0.576,
    "priya": 0.498,
    "ajay": 0.541,
    "shah": 0.445,
    "mohan": 0.459,
    "number blue": 1.414,
    "meera": 0.509,
    "orange": 0.541,
    "sen": 0.58,
    "number green": 1.309,
    "patel": 0.523,
    "aman": 0.568,
    "singh": 0.447,
    "folder": 0.605,
    "number white": 1.359
  },
  "gst": {
    "output": 2.198,
    "gst": 2.447,
    "summary": 0.526,
    "output gst": 2.198,
    "gst for": 1.956,
    "paid": 2.244,
    "gst paid": 2.244,
    "paid for": 2,
    "input": 3.39,
    "itc": 2.267,
    "liye input": 2.133,
    "input itc": 2.267,
    "इनपुट": 2.238,
    "टैक्स": 2.238,
    "क्रेडिट": 2.238,
    "लिए इनपुट": 2.079,
    "इनपुट टैक्स": 2.238,
    "टैक्स क्रेडिट": 2.238,
    "tax": 2.121,
    "credit": 2.121,
    "input tax": 2.121,
    "tax credit": 2.121,
    "credit for": 1.835,
    "me gst": 1.604,
    "hisab": 0.406,
    "liye gst": 3.223,
    "gst ka": 2.168,
    "ka hisab": 0.406,
    "baki": 0.418,
    "gst baki": 2.267,
    "कुल": 0.391,
    "लिए कुल": 0.369,
    "कुल gst": 2.043,
    "भरा": 2.244,
    "गया": 2.244,
    "जीएसटी": 3.395,
    "लिए भरा": 2.139,
    "भरा गया": 2.244,
    "गया जीएसटी": 2.244,
    "gst summary": 2.284,
    "summary for": 0.724,
    "लिए जीएसटी": 1.975
  },
  "receivables": {
    "customer": 0.636,
    "receivables": 2.043,
    "customer receivables": 2.043,
    "receivables for": 1.779,
    "बकाया": 0.298,
    "लिए बकाया": 1.536,
    "udhar": 0.723,
    "liye customer": 1.952,
    "customer udhar": 2.138,
    "unpaid": 1.998,
    "invoices": 1.998,
    "unpaid invoices": 1.998,
    "invoices for": 1.73,
    "bakaya": 2.16,
    "liye bakaya": 1.992,
    "accounts": 0.635,
    "receivable": 1.84,
    "accounts receivable": 1.84,
    "अवैतनिक": 1.779,
    "चालान": 1.779,
    "लिए अवैतनिक": 1.679,
    "अवैतनिक चालान": 1.779,
    "लंबित": 1.711,
    "लिए लंबित": 1.576,
    "लंबित बिल": 1.711,
    "ग्राहकों": 1.66,
    "से": 0.48,
    "मिलने": 1.66,
    "वाली": 1.66,
    "रकम": 1.03,
    "लिए ग्राहकों": 1.556,
    "ग्राहकों से": 1.66,
    "से मिलने": 1.66,
    "मिलने वाली": 1.66,
    "वाली रकम": 1.66,
    "receivable for": 1.602,
    "उधार": 0.539,
    "लिए ग्राहक": 1.705,
    "ग्राहक का": 1.798,
    "का उधार": 0.539,
    "grahak": 2.121,
    "baki": 0.362,
    "liye grahak": 1.998,
    "grahak ka": 2.121,
    "ka baki": 2.121,
    "dues": 0.492,
    "customer dues": 1.87,
    "dues for": 0.621,
    "outstanding": 1.893,
    "outstanding sales": 1.893,
    "sales for": 0.527,
    "बाकी": 1.73,
    "लिए बाकी": 1.602,
    "बाकी रकम": 1.73
  },
  "customerDraft": {
    "add": 1.462,
    "customer": 1.862,
    "mohan": 0.536,
    "gupta": 0.505,
    "email": 9.667,
    "demo": 4.713,
    "number": 1.367,
    "example": 9.667,
    "invalid": 9.667,
    "add customer": 3.272,
    "gupta email": 1.706,
    "email demo": 9.667,
    "demo number": 9.667,
    "number example": 9.667,
    "example invalid": 9.667,
    "ग्राहक": 1.897,
    "जोड़ें": 1.1,
    "neha": 0.525,
    "ग्राहक जोड़ें": 3.139,
    "banao": 0.701,
    "priya": 0.605,
    "dev": 0.482,
    "customer banao": 3.285,
    "dev email": 1.675,
    "patel": 0.53,
    "patel email": 1.761,
    "deepak": 0.452,
    "singh": 0.536,
    "singh email": 1.712,
    "meera": 0.531,
    "roy": 0.571,
    "roy email": 1.785,
    "rao": 0.529,
    "rao email": 1.797,
    "costome": 3.127,
    "kapur": 0.494,
    "add costome": 3.127,
    "kapur email": 1.706,
    "नया": 0.977,
    "arjun": 0.539,
    "kumar": 0.554,
    "नया ग्राहक": 3.202,
    "kumar email": 1.791,
    "farah": 0.519,
    "jain": 0.468,
    "jain email": 1.644,
    "nisha": 0.529,
    "create": 0.727,
    "ravi": 0.513,
    "create customer": 3.305,
    "kavya": 0.537,
    "joshi": 0.532,
    "joshi email": 1.761,
    "khan": 0.48,
    "khan email": 1.706,
    "verma": 0.472,
    "verma email": 1.656,
    "rahul": 0.522,
    "raj": 0.485,
    "jaya": 0.515,
    "riya": 0.558,
    "sharma": 0.559,
    "sharma email": 1.743,
    "das": 0.542,
    "das email": 1.773,
    "sen": 0.495,
    "sen email": 1.743,
    "shah": 0.569,
    "shah email": 1.803,
    "ajay": 0.449,
    "aman": 0.494
  },
  "stock": {
    "कम": 2.161,
    "स्टॉक": 4.245,
    "लिए कम": 2.037,
    "कम स्टॉक": 2.161,
    "stock": 6.797,
    "ki": 0.565,
    "value": 3.426,
    "liye stock": 3.259,
    "stock ki": 2.269,
    "ki value": 2.269,
    "बचा": 2.224,
    "माल": 2.224,
    "लिए बचा": 2.079,
    "बचा माल": 2.224,
    "लिए स्टॉक": 3.034,
    "की": 0.439,
    "कीमत": 0.834,
    "स्टॉक की": 2.166,
    "की कीमत": 0.834,
    "hisab": 0.427,
    "stock ka": 2.212,
    "ka hisab": 0.427,
    "inventory": 2.166,
    "inventory value": 2.166,
    "value for": 1.858,
    "low": 3.538,
    "liye low": 2.149,
    "low stock": 3.538,
    "valuation": 2.184,
    "me stock": 1.529,
    "stock valuation": 2.184,
    "stock for": 1.976,
    "levels": 2.178,
    "stock levels": 2.178,
    "levels for": 1.896,
    "valuation for": 1.87
  },
  "payables": {
    "purchase": 3.046,
    "payables": 1.845,
    "purchase payables": 1.845,
    "payables for": 1.608,
    "खरीद": 2.207,
    "का": 0.762,
    "उधार": 0.827,
    "लिए खरीद": 2.075,
    "खरीद का": 2.207,
    "का उधार": 0.827,
    "pending": 1.808,
    "suppliers": 2.793,
    "balance": 0.516,
    "pending suppliers": 1.808,
    "suppliers balance": 1.808,
    "balance for": 1.575,
    "देय": 2.042,
    "राशि": 2.042,
    "लिए देय": 1.916,
    "देय राशि": 2.042,
    "supplier": 1.8,
    "payment": 2.109,
    "supplier ka": 2.109,
    "ka payment": 2.109,
    "सप्लायर": 0.954,
    "बकाया": 0.538,
    "सप्लायर का": 2.12,
    "का बकाया": 0.672,
    "liye supplier": 3.146,
    "dues": 1.046,
    "supplier dues": 1.646,
    "dues for": 0.488,
    "udhar": 0.688,
    "liye purchase": 1.91,
    "purchase udhar": 2.087,
    "लिए सप्लायर": 1.997,
    "baki": 0.399,
    "supplier baki": 2.207,
    "vendor": 1.886,
    "balances": 1.862,
    "vendor balances": 1.862,
    "balances for": 1.595,
    "विक्रेता": 2.109,
    "भुगतान": 0.638,
    "लिए विक्रेता": 1.968,
    "विक्रेता का": 2.109,
    "का भुगतान": 0.638,
    "accounts": 0.63,
    "payable": 1.833,
    "accounts payable": 1.833,
    "payable for": 1.549,
    "to": 1.796,
    "dues to": 1.796,
    "to suppliers": 1.796,
    "suppliers for": 1.601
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

function classifyIntent(payload) {
  const tokens=intentFeatures(payload?.text);
  const vocab=INTENT_WEIGHTS;
  let bestIntent = 'snapshot';
  let bestScore = 0;
  let secondScore = 0;

  for (const [intent, weights] of Object.entries(vocab)) {
    let score = 0;
    for (let i = 0; i < tokens.length; i++) {
      const w = weights[tokens[i]];
      if (typeof w === "number") score += w;
    }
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
