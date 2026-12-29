/* HVACB Web Push service worker. No private data cache. Its only fetch handler is the offline page for team screens. */
'use strict';
self.addEventListener('push', function (event) {
  var payload = {};
  try { payload = event.data ? event.data.json() : {}; } catch (_) { payload = {}; }
  if (!payload || typeof payload !== 'object') payload = {};
  var title = typeof payload.title === 'string' ? payload.title.slice(0, 100) : 'Booking update';
  var body = typeof payload.body === 'string' ? payload.body.slice(0, 180) : 'Open the app for the latest information.';
  var origin = new URL(self.registration.scope).origin;
  var path = '/';
  if (typeof payload.url === 'string') {
    try {
      var target = new URL(payload.url, origin);
      if (target.origin === origin) path = target.pathname + target.search;
    } catch (_) {}
  }
  var id = String(payload.tag || '').replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 48);
  var acts = [], amap = {};
  if (Array.isArray(payload.actions)) {
    payload.actions.slice(0, 2).forEach(function (a) {
      if (!a || typeof a.action !== 'string' || typeof a.title !== 'string' || typeof a.url !== 'string') return;
      try {
        var t = new URL(a.url, origin);
        var k = a.action.replace(/[^a-z_]/g, '').slice(0, 20);
        if (t.origin !== origin || !k) return;
        acts.push({action: k, title: a.title.slice(0, 30)});
        amap[k] = t.pathname + t.search;
      } catch (_) {}
    });
  }
  var options = {body: body, tag: id ? 'hvacb-' + id : 'hvacb-update',
    renotify: false, data: {url: path, actions: amap}};
  if (acts.length) options.actions = acts;
  if (typeof payload.icon === 'string') {
    try {
      var icon = new URL(payload.icon, origin);
      if (icon.origin === origin) options.icon = icon.href;
    } catch (_) {}
  }
  event.waitUntil(self.registration.showNotification(title, options));
});
// Team screens only (wp-admin and the app start address): if the phone has no connection, show a plain page with a way out
// instead of a browser error with no buttons. Nothing is stored; the website and the customer app keep the browser's own behaviour.
var OFFLINE_PAGE = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title>' +
  '<style>body{margin:0;font:16px/1.5 system-ui,-apple-system,sans-serif;background:#f5f7f9;color:#18222d;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:20px}' +
  'main{max-width:420px;background:#fff;border:1px solid #dde3e8;border-radius:14px;padding:26px;text-align:center}h1{font-size:22px;margin:0 0 8px}p{margin:0 0 18px;color:#52616e}' +
  'button{min-height:48px;margin:4px;padding:0 20px;font:600 16px system-ui,sans-serif;border-radius:10px;border:1px solid #c9d3dc;background:#f3f6f9;color:#103b55;cursor:pointer}button.p{background:#103b55;color:#fff;border-color:#103b55}</style></head>' +
  '<body><main><h1>You are offline</h1><p>This screen needs a connection. Check your signal, then try again.</p>' +
  '<button class="p" onclick="location.reload()">Try again</button><button onclick="if(history.length>1){history.back()}else{location.href=\'/\'}">Go back</button></main></body></html>';
self.addEventListener('fetch', function (event) {
  var req = event.request;
  if (req.mode !== 'navigate' || req.method !== 'GET') return;
  var url;
  try { url = new URL(req.url); } catch (_) { return; }
  if (url.pathname.indexOf('/wp-admin/') === -1 && !url.searchParams.has('hvacb_app_start')) return;
  event.respondWith(fetch(req).catch(function () {
    return new Response(OFFLINE_PAGE, {status: 200, headers: {'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store'}});
  }));
});
self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var origin = new URL(self.registration.scope).origin;
  var nd = event.notification.data || {};
  var path = (event.action && nd.actions && nd.actions[event.action]) || nd.url || '/';
  var target;
  try {
    target = new URL(path, origin);
    if (target.origin !== origin) target = new URL('/', origin);
  } catch (_) { target = new URL('/', origin); }
  event.waitUntil((async function () {
    var windows = await clients.matchAll({type: 'window', includeUncontrolled: true});
    for (var i = 0; i < windows.length; i++) {
      try {
        if (new URL(windows[i].url).origin === origin) {
          await windows[i].navigate(target.href);
          return windows[i].focus();
        }
      } catch (_) {}
    }
    return clients.openWindow(target.href);
  })());
});
