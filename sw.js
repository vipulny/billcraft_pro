'use strict';
/* BillCraft Pro offline app shell. Accounting data always comes from MySQL. */
const BASE = new URL(self.registration.scope);
const CACHE_PREFIX = 'billcraft-app-shell-' + encodeURIComponent(BASE.pathname) + '-';
const CACHE_NAME = CACHE_PREFIX + 'v170';
const INDEX = new URL('index.html', BASE);
const SHELL_ASSETS = [
  'bill/billcraft.css?v=77',
  'bill/language.js?v=58',
  'bill/qrcode-local.js?v=26',
  'bill/youpi-pay.js?v=2',
  'bill/billcraft.js?v=150',
  'bill/billcraft-charts.js?v=62',
  'bill/billcraft-tax.js?v=37',
  'bill/barcode/zxing-browser-0.1.5.min.js',
  'bill/manifest.webmanifest',
  'bill/icon-192.png',
  'bill/icon-512.png'
].map(path => new URL(path, BASE).href);
const STATIC_URLS = new Set(SHELL_ASSETS);

self.addEventListener('install', event => {
  event.waitUntil((async () => {
    const cache = await caches.open(CACHE_NAME);
    await cache.addAll([INDEX.href, ...SHELL_ASSETS].map(url =>
      new Request(url, { cache: 'reload' })
    ));
    await self.skipWaiting();
  })());
});

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter(key => key.startsWith(CACHE_PREFIX) && key !== CACHE_NAME)
      .map(key => caches.delete(key)));
    await self.clients.claim();
  })());
});

async function loadAppNavigation(request) {
  const cache = await caches.open(CACHE_NAME);
  try {
    const response = await fetch(request, { cache: 'no-cache' });
    if (response && response.ok) await cache.put(INDEX.href, response.clone());
    return response;
  } catch {
    return (await cache.match(INDEX.href)) || Response.error();
  }
}

async function loadShellAsset(request) {
  const cache = await caches.open(CACHE_NAME);
  const cached = await cache.match(request);
  if (cached) return cached;
  try {
    const response = await fetch(request, { cache: 'no-cache' });
    if (response && response.ok) await cache.put(request, response.clone());
    return response;
  } catch {
    return Response.error();
  }
}

self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== BASE.origin) return;

  if (request.mode === 'navigate' && (url.pathname === BASE.pathname || url.pathname === INDEX.pathname)) {
    event.respondWith(loadAppNavigation(request));
  } else if (STATIC_URLS.has(url.href)) {
    event.respondWith(loadShellAsset(request));
  }
});
