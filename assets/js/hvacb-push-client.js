/* Opt-in HVACB Web Push. No silent permission requests or customer identity guessing.
 * Exposes window.hvacbPush so other screens (the team set-up sheet) can drive the same steps. */
(function () {
  'use strict';
  var cfg = window.hvacbPushConfig || {};
  var cards = Array.prototype.slice.call(document.querySelectorAll('[data-hvacb-push-card]'));
  function text(node, value) { if (node) node.textContent = value; }
  var standalone = function () {
    return window.matchMedia && window.matchMedia('(display-mode: standalone)').matches ||
      (typeof navigator.standalone === 'boolean' && navigator.standalone);
  };
  var available = !!(window.isSecureContext && 'serviceWorker' in navigator &&
    'PushManager' in window && 'Notification' in window);
  var promptEvent = null;
  window.addEventListener('beforeinstallprompt', function (event) {
    event.preventDefault(); promptEvent = event;
  });
  function uaIOS() { return /iPad|iPhone|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1); }
  function updateCard(card, message) {
    text(card.querySelector('[data-push-status]'), message);
  }
  function decodeVapid(key) {
    var base = (key + '==='.slice((key.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    var str = atob(base);
    return Uint8Array.from(str, function (c) { return c.charCodeAt(0); });
  }
  function request(path, options) {
    options = options || {};
    options.credentials = 'same-origin';
    options.headers = Object.assign({'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json'}, options.headers || {});
    return fetch(cfg.api + path, options).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) throw new Error(data.message || 'Could not update notifications.');
        return data;
      });
    });
  }
  function sameRegistration(workerUrl, reg) {
    var known = reg && (reg.active || reg.waiting || reg.installing);
    if (!known) return true;
    try { return new URL(known.scriptURL).href === new URL(workerUrl).href; } catch (_) { return false; }
  }
  async function registerWorker() {
    var existing = await navigator.serviceWorker.getRegistration(cfg.scope);
    if (existing && !sameRegistration(cfg.sw, existing)) {
      throw new Error('Another application already controls background notifications on this site.');
    }
    return navigator.serviceWorker.register(cfg.sw, {scope: cfg.scope});
  }
  async function endpointHash(subscription) {
    var bytes = new TextEncoder().encode(subscription.endpoint);
    var digest = await crypto.subtle.digest('SHA-256', bytes);
    return Array.from(new Uint8Array(digest)).map(function (v) {
      return v.toString(16).padStart(2, '0');
    }).join('');
  }
  // The steps themselves. Both the card buttons and the team sheet call these; they throw an
  // Error whose message is safe to show to the person.
  async function enableCore() {
    if (uaIOS() && !standalone()) throw new Error('On iPhone, first use Share → Add to Home Screen. Open that app, then enable notifications.');
    if (!available || !cfg.ready || !cfg.nonce) throw new Error('Background notifications are not ready for this account.');
    // The prompt must start within the user's direct click, not inside a background effect.
    if (Notification.permission === 'denied') throw new Error('Notifications are blocked in your browser settings.');
    var permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
    if (permission !== 'granted') throw new Error('Notification permission was not granted.');
    var registration = await registerWorker();
    var existing = await registration.pushManager.getSubscription();
    var keyBytes = decodeVapid(cfg.publicKey);
    if (existing && existing.options && existing.options.applicationServerKey) {
      var old = new Uint8Array(existing.options.applicationServerKey);
      var matches = old.length === keyBytes.length && old.every(function (byte, index) {
        return byte === keyBytes[index];
      });
      if (!matches) {
        await existing.unsubscribe();
        existing = null;
      }
    }
    var subscription = existing || await registration.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: keyBytes
    });
    await request('devices', {method: 'POST', body: JSON.stringify({subscription: subscription.toJSON(), audience: cfg.audience})});
    return subscription;
  }
  async function disableCore() {
    var status = await request('status');
    var registration = await navigator.serviceWorker.getRegistration(cfg.scope);
    var subscription = registration ? await registration.pushManager.getSubscription() : null;
    // Only revoke this browser's exact subscription; do not touch a user's
    // other phones. The endpoint is never transmitted back by the REST API.
    if (subscription) {
      var hash = await endpointHash(subscription);
      var devices = (status.devices || []).filter(function (d) { return d.endpointHash === hash; });
      if (!devices.length) throw new Error('This device is no longer registered to your account.');
      await request('devices/' + devices[0].id, {method: 'DELETE'});
      await subscription.unsubscribe();
    }
  }
  // True only when this browser holds a subscription that the server also has on file for this account.
  async function hasSubscription() {
    try {
      if (!available || !cfg.nonce || Notification.permission !== 'granted') return false;
      var registration = await navigator.serviceWorker.getRegistration(cfg.scope);
      var subscription = registration ? await registration.pushManager.getSubscription() : null;
      if (!subscription) return false;
      var hash = await endpointHash(subscription);
      var status = await request('status');
      return (status.devices || []).some(function (d) { return d.endpointHash === hash; });
    } catch (_) { return false; }
  }
  async function promptInstall() {
    if (!promptEvent) return 'manual';
    promptEvent.prompt();
    var choice = await promptEvent.userChoice;
    promptEvent = null;
    return choice && choice.outcome ? choice.outcome : 'dismissed';
  }
  window.hvacbPush = {
    available: available,
    ready: !!cfg.ready,
    isIOS: uaIOS,
    standalone: function () { return !!standalone(); },
    canInstall: function () { return !!promptEvent; },
    promptInstall: promptInstall,
    enable: enableCore,
    disable: disableCore,
    hasSubscription: hasSubscription
  };

  async function enable(card) {
    var button = card.querySelector('[data-push-enable]');
    if (button) button.disabled = true;
    try {
      await enableCore();
      updateCard(card, 'Notifications enabled for this device. You can turn them off at any time.');
    } catch (err) {
      updateCard(card, (err && err.message) || 'Notifications could not be enabled.');
    } finally { if (button) button.disabled = false; }
  }
  async function disable(card) {
    var button = card.querySelector('[data-push-disable]');
    if (button) button.disabled = true;
    try {
      await disableCore();
      updateCard(card, 'Notifications turned off on this browser.');
    } catch (err) { updateCard(card, (err && err.message) || 'Could not update this device.'); }
    finally { if (button) button.disabled = false; }
  }
  // Customer's private in-app history uses the existing verified portal
  // identity and REST nonce. Every row and detail is server-authorized again.
  var inbox = document.querySelector('[data-hvacb-customer-inbox]');
  if (inbox && cfg.audience === 'customer' && cfg.nonce && cfg.inboxApi) {
    var state = inbox.querySelector('[data-hvacb-inbox-status]');
    var list = inbox.querySelector('[data-hvacb-inbox-items]');
    var headers = {'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json'};
    var privateFetch = function (url, options) {
      return fetch(url, Object.assign({credentials: 'same-origin', headers: headers}, options || {}))
        .then(function (r) {
          if (!r.ok) throw new Error('Your account could not load notifications.');
          return r.json();
        });
    };
    privateFetch(cfg.inboxApi).then(function (data) {
      while (list && list.firstChild) list.removeChild(list.firstChild);
      var threads = data && Array.isArray(data.threads) ? data.threads : [];
      text(state, threads.length ? 'Only you can see these private updates.' : 'No updates yet.');
      threads.slice(0, 15).forEach(function (item) {
        var row = document.createElement('div');
        row.style.padding = '10px 0';
        row.style.borderBottom = '1px solid #dedede';
        var heading = document.createElement('strong');
        heading.textContent = (item.booking_reference || 'Booking') + ': ' + (item.title || 'Update');
        row.appendChild(heading);
        if (item.summary) {
          var summary = document.createElement('p');
          summary.textContent = String(item.summary);
          summary.style.margin = '5px 0';
          row.appendChild(summary);
        }
        if (item.unread) {
          var marker = document.createElement('span');
          marker.textContent = ' · New';
          row.appendChild(marker);
        }
        var controls = document.createElement('div');
        controls.style.marginTop = '6px';
        var show = document.createElement('button');
        show.type = 'button'; show.className = 'hvx-sbtn'; show.textContent = 'View updates';
        var detail = document.createElement('div');
        show.addEventListener('click', function () {
          show.disabled = true;
          privateFetch(cfg.inboxApi + '/' + encodeURIComponent(String(item.id))).then(function (result) {
            while (detail.firstChild) detail.removeChild(detail.firstChild);
            (result.events || []).forEach(function (ev) {
              var el = document.createElement('p');
              el.textContent = (ev.title || 'Update') + ' · ' + (ev.occurred_at_utc || '');
              detail.appendChild(el);
            });
          }).catch(function () { text(detail, 'Could not load these updates.'); })
            .finally(function () { show.disabled = false; });
        });
        controls.appendChild(show);
        if (item.unread) {
          var read = document.createElement('button');
          read.type = 'button'; read.className = 'hvx-sbtn'; read.textContent = 'Mark read';
          read.addEventListener('click', function () {
            read.disabled = true;
            privateFetch(cfg.inboxApi + '/' + encodeURIComponent(String(item.id)) + '/read',
              {method: 'POST', body: '{}'}).then(function () {
              read.remove();
            }).catch(function () { read.disabled = false; });
          });
          controls.appendChild(read);
        }
        row.appendChild(controls); row.appendChild(detail);
        if (list) list.appendChild(row);
      });
    }).catch(function () {
      text(state, 'Sign in to your verified customer account to view personal booking updates.');
    });
  }
  cards.forEach(function (card) {
    var enableButton = card.querySelector('[data-push-enable]');
    var disableButton = card.querySelector('[data-push-disable]');
    var install = card.querySelector('[data-push-install]');
    if (enableButton) enableButton.addEventListener('click', function () { enable(card); });
    if (disableButton) disableButton.addEventListener('click', function () { disable(card); });
    if (install) install.addEventListener('click', async function () {
      var outcome = await promptInstall();
      if (outcome === 'manual') {
        updateCard(card, uaIOS()
          ? 'Use Safari Share → Add to Home Screen, then open the installed app.'
          : 'Use your browser menu → Install app or Add to Home Screen.');
      }
    });
    if (!cfg.nonce) {
      updateCard(card, 'Sign in to your verified customer account to enable personal notifications.');
      if (enableButton) enableButton.disabled = true;
    } else if (!available) {
      updateCard(card, 'This browser does not currently support background notifications.');
      if (enableButton) enableButton.disabled = true;
    } else if (!cfg.ready) {
      updateCard(card, 'Background notifications are being configured for this business.');
      if (enableButton) enableButton.disabled = true;
    } else if (uaIOS() && !standalone()) {
      updateCard(card, 'Add this website to your iPhone Home Screen, open it, then enable notifications.');
    } else {
      updateCard(card, 'Get important booking and account updates, even when the app is closed.');
    }
  });
})();
