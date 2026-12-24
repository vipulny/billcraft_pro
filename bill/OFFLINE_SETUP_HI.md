# BillCraft Pro — Offline setup (Hindi)

1. ZIP को extract करें। `index.html`, `api.php`, `sw.js` और `bill/` folder एक ही web-root में रखें।
2. PHP + MySQL server पर HTTPS या `localhost` के माध्यम से ऐप खोलें। `file://` से खोलने पर Service Worker काम नहीं करेगा।
3. पहली बार इंटरनेट/लोकल सर्वर उपलब्ध रहते हुए ऐप खोलें और पूरी तरह load होने दें। इससे app shell, QR encoder, manifest और PWA icons cache होंगे।
4. Android Chrome/Edge में उपलब्ध हो तो **Install app / Add to Home screen** चुनें।
5. बाद में network बंद होने पर cached app screen खुल सकती है।

## Offline में उपलब्ध

- App shell / cached interface and local language bundle
- Local QR code generation
- Local fonts via operating-system fallback
- Cached manifest and install icons

## Offline में उपलब्ध नहीं

- PHP API, MySQL reads/writes, login/authentication and server-side reports
- Data sync / multi-device sync
- GST portal, IRN, E-Way Bill, WhatsApp, email/SMTP and remote backup
- Camera barcode scan on browsers without native `BarcodeDetector` (manual barcode entry remains available)

**महत्वपूर्ण:** Service Worker accounting records को local database में save नहीं करता। इसलिए internet/server बंद होने पर invoice या payment दर्ज करने का दावा न करें। API responses को cache नहीं किया जाता ताकि पुराने/गलत financial data न दिखें।
