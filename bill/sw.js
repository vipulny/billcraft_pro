'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
/* BillCraft Pro offline app shell. Accounting data always comes from MySQL. */
const BASE = new URL(self.registration.scope);
const CACHE_PREFIX = 'billcraft-app-shell-' + encodeURIComponent(BASE.pathname) + '-';
const CACHE_NAME = CACHE_PREFIX + 'v367';
const SW_VERSION_TAG = (() => {
  const m = /-?(v[A-Za-z0-9._-]+)$/i.exec(CACHE_NAME.slice(CACHE_PREFIX.length));
  return m ? m[1] : CACHE_NAME.slice(CACHE_PREFIX.length);
})();
const INDEX = new URL('../billcraft_pro.html', BASE);
const SHELL_ASSETS = [
  'routes.js?v=3',
  'billcraft.css?v=119',
  'access.css?v=4',
  'access-waves.svg',
  'loading.css?v=2',
  'language.js?v=60',
  'qrcode-local.js?v=27',
  'portal-2fa.js?v=5',
  'vngp-pay.js?v=1',
  'billcraft-business-learning.js?v=11',
  'billcraft-agent.js?v=7',
  'billcraft-mind.js?v=4',
  'billcraft-controller.js?v=3',
  'mcp-accounting-map.js?v=2',
  'invoice-seed.js?v=3',
  'invoice-learning.js?v=5',
  'amount-seed.js?v=2',
  'amount-learning.js?v=4',
  'billcraft-micro-ai.js?v=59',
  'billcraft-response-worker.js?v=1',
  'billcraft-micro-worker.js?v=10',
  'screen-privacy.js?v=3',
  'human-access.js?v=7',
  'billcraft.js?v=299',
  'mobile-records.css?v=10',
  'mobile-pages.css?v=2',
  'mobile-records.js?v=9',
  'billcraft-charts.js?v=69',
  'billcraft-tax.js?v=50',
  'manifest.webmanifest',
  'logo.png'
].map(path => new URL(path, BASE).href);
// Large optional assets are cached lazily on first actual use instead of blocking initial SW install.
const LAZY_SHELL_ASSETS = [
  'billcraft-micro-pretrained.json',
  'barcode/zxing-browser-0.1.5.min.js'
].map(path => new URL(path, BASE).href);
const STATIC_URLS = new Set([...SHELL_ASSETS, ...LAZY_SHELL_ASSETS]);

self.addEventListener('install', event => {
  event.waitUntil((async () => {
    const cache = await caches.open(CACHE_NAME);
    // Reuse browser HTTP cache for versioned ?v= assets on first visit to prevent double downloads.
    await cache.addAll([INDEX.href, ...SHELL_ASSETS].map(url =>
      new Request(url, { cache: url.includes('?v=') ? 'default' : 'no-cache' })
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
    const clientsList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    clientsList.forEach(client => client.postMessage({
      type: 'SW_CACHE_UPDATED',
      version: SW_VERSION_TAG,
      cacheName: CACHE_NAME
    }));
  })());
});

self.addEventListener('message', event => {
  if (event.data?.type === 'GET_APP_VERSION') {
    const reply = { type: 'SW_APP_VERSION', version: SW_VERSION_TAG, cacheName: CACHE_NAME };
    if (event.ports?.[0]) event.ports[0].postMessage(reply);
    else if (event.source && typeof event.source.postMessage === 'function') event.source.postMessage(reply);
  }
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
    const response = await fetch(request, { cache: request.url.includes('?v=') ? 'default' : 'no-cache' });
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