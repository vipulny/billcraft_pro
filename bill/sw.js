'use strict';
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */
/* BillCraft Pro offline app shell. Accounting data always comes from MySQL. */
const BASE = new URL(self.registration.scope);
const CACHE_PREFIX = 'billcraft-app-shell-' + encodeURIComponent(BASE.pathname) + '-';
const CACHE_NAME = CACHE_PREFIX + 'v194';
const INDEX = new URL('../billcraft_pro.html', BASE);
const SHELL_ASSETS = [
  'billcraft.css?v=79',
  'language.js?v=58',
  'qrcode-local.js?v=26',
  'youpi-pay.js?v=2',
  'billcraft.js?v=157',
  'billcraft-charts.js?v=62',
  'billcraft-tax.js?v=40',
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
