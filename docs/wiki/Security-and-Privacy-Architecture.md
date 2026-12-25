# Security & Privacy Architecture

BillCraft Pro keeps financial data inside your own MySQL database with strong server-side protections.

## Encryption & Hashing

- **Dual-Layer Authenticated Encryption:** Stored portal host credentials (`pq2.`) and company legal profiles (`enc:pq3:`) use `AES-256-GCM` + `ChaCha20-Poly1305` + `HMAC` with `HKDF-SHA512` keys and per-secret 256-bit salts.
- **No Plaintext Passwords:** User passwords, security recovery answers, and 6-digit recovery PINs are hashed with **`Argon2id`** (or strongest available PHP `PASSWORD_DEFAULT`).
- **Browser Storage Safety:** `localStorage` and `sessionStorage` never store DB passwords, SSL certificates, or secret keys.

## Authentication Protections

- **Single-Use Raster CAPTCHA** (6 characters, 2-minute expiry) protects `index.html`, `billcraft_pro.html`, and `admin.php`.
- **Progressive Lockout:** 3-stage brute-force protection (`10m → 30m → 24h`) + CSRF token enforcement + `HttpOnly` / `SameSite=Lax` sessions.
- **Suspicious Activity & Untrusted Host Blocking:** 5 failed password attempts trigger a persistent block and session revocation; unapproved MySQL hosts remain blocked until explicitly approved in `admin.php`.

## Local-First Privacy

- **QR Codes:** Generated strictly in-browser (`bill/qrcode-local.js`) — no external QR APIs.
- **Bilingual EN/HI UI:** Local dictionary in `bill/language.js`.
- **Barcode Scanning:** Native `BarcodeDetector` with local bundled ZXing fallback (`bill/barcode/`).
- **PWA Service Worker (`bill/sw.js`):** Caches static UI shell only; all PHP/MySQL/API calls remain strictly live (`network-only`).

## License Reminder

BillCraft Pro is released under a **Personal-Device-Only License** (`LICENSE.txt`). Viewing/learning/personal local use is permitted; hosting it publicly for others or reselling it is prohibited.
