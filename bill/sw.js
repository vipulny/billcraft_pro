'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
/* BillCraft Pro offline app shell. Accounting data always comes from MySQL. */
const BASE = new URL(self.registration.scope);
const CACHE_PREFIX = 'billcraft-app-shell-' + encodeURIComponent(BASE.pathname) + '-';
const CACHE_NAME = CACHE_PREFIX + 'v266';
const SW_VERSION_TAG = (() => {
  const m = /-?(v[A-Za-z0-9._-]+)$/i.exec(CACHE_NAME.slice(CACHE_PREFIX.length));
  return m ? m[1] : CACHE_NAME.slice(CACHE_PREFIX.length);
})();
const INDEX = new URL('../billcraft_pro.html', BASE);
const SHELL_ASSETS = [
  'billcraft.css?v=86',
  'language.js?v=59',
  'qrcode-local.js?v=26',
  'youpi-pay.js?v=2',
  'billcraft-business-learning.js?v=6',
  'billcraft-agent.js?v=2',
  'billcraft-mind.js?v=2',
  'billcraft-controller.js?v=1',
  'mcp-accounting-map.js?v=1',
  'invoice-seed.js?v=2',
  'invoice-learning.js?v=2',
  'amount-seed.js?v=1',
  'amount-learning.js?v=1',
  'billcraft-micro-ai.js?v=38',
  'billcraft-response-worker.js?v=1',
  'billcraft-micro-worker.js?v=8',
  'billcraft-micro-pretrained.json',
  'screen-privacy.js?v=2',
  'human-access.js?v=5',
  'billcraft.js?v=204',
  'billcraft-charts.js?v=63',
  'billcraft-tax.js?v=41',
  'barcode/zxing-browser-0.1.5.min.js',
  'manifest.webmanifest',
  'logo.png',
  'icon-192.png',
  'icon-512.png',
  'workspace-preview.jpg'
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
