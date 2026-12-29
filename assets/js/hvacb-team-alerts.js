/*
 * HVACB team alerts set-up: the banner, the three-step sheet, and the proof alert.
 * It only guides. Install and the browser's permission question each need the
 * person's own tap, which is what the buttons are for. Nothing happens silently.
 */
(function () {
  'use strict';
  var cfg = window.hvacbTeamAlerts || {};
  var push = window.hvacbPush;
  var banner = document.querySelector('[data-team-alerts-banner]');
  var sheet = document.querySelector('[data-team-alerts-sheet]');
  if (!sheet || !push || !cfg.ready || !cfg.nonce) return;

  var message = sheet.querySelector('[data-team-alerts-message]');
  var installText = sheet.querySelector('[data-install-text]');
  var allowText = sheet.querySelector('[data-allow-text]');
  var proofText = sheet.querySelector('[data-proof-text]');
  var installButton = sheet.querySelector('[data-ta="install"]');
  var allowButton = sheet.querySelector('[data-ta="allow"]');
  var steps = {
    install: sheet.querySelector('[data-step="install"]'),
    allow: sheet.querySelector('[data-step="allow"]'),
    proof: sheet.querySelector('[data-step="proof"]')
  };
  var subscribed = false;
  // Chrome, Firefox and Edge on iPhone can add to the Home Screen too, but Safari is the sure way.
  var isSafari = !/CriOS|FxiOS|EdgiOS|OPiOS/i.test(navigator.userAgent);

  function post(path, body) {
    return fetch(cfg.api + path, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json'},
      body: JSON.stringify(body || {})
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok) throw new Error(data.message || 'That did not work. Please try again.');
        return data;
      });
    });
  }

  function mark(step, state) { steps[step].setAttribute('data-state', state); }

  // What each step says depends on the phone: iPhone cannot install from a button and
  // cannot allow alerts until the app is on the Home Screen; Android and desktop can do both here.
  function render() {
    var ios = push.isIOS();
    var installed = push.standalone();

    if (installed) {
      installText.textContent = 'Done. You are using the app.';
      installButton.hidden = true;
      mark('install', 'done');
    } else if (ios) {
      installText.textContent = (isSafari ? '' : 'Open this page in Safari first.\n') + '1. In Safari, tap the Share icon (a square with an arrow pointing up). On newer iPhones it is inside the ••• menu at the bottom right.\n2. In the list that opens, tap “Add to Home Screen”. If you cannot see it, scroll down or tap “View More” first.\n3. Tap Add, then close Safari and open the new app icon on your Home Screen.\n4. Tap “Set it up” again inside that app. Step 2 stays grey while you are in Safari.';
      installButton.hidden = true;
      mark('install', 'todo');
    } else if (push.canInstall()) {
      installText.textContent = 'Recommended. It then opens like any other app on your phone.';
      installButton.hidden = false;
      mark('install', 'todo');
    } else {
      installText.textContent = 'Recommended. Open your browser menu and choose “Install app” or “Add to Home Screen”.';
      installButton.hidden = true;
      mark('install', 'todo');
    }

    allowButton.hidden = false;
    allowButton.disabled = false;
    if (subscribed) {
      allowText.textContent = 'Alerts are on for this phone.';
      allowButton.hidden = true;
      mark('allow', 'done');
    } else if (ios && !installed) {
      allowText.textContent = 'Grey because you are in Safari. Add the app first (step 1), then open the new app icon and tap “Set it up” there.';
      allowButton.disabled = true;
      mark('allow', 'blocked');
    } else if (!push.available) {
      allowText.textContent = 'This browser cannot show alerts. Open this page in Chrome, Safari or Edge.';
      allowButton.disabled = true;
      mark('allow', 'blocked');
    } else if ('Notification' in window && Notification.permission === 'denied') {
      allowText.textContent = 'Alerts are blocked for this site. Allow notifications for it in your phone or browser settings, then reload this page.';
      allowButton.disabled = true;
      mark('allow', 'blocked');
    } else {
      allowText.textContent = 'Tap the button, then choose Allow when your phone asks.';
      mark('allow', 'todo');
    }

    if (!subscribed) {
      proofText.textContent = 'We will send you one alert straight away so you can see it arrive.';
      mark('proof', 'todo');
    }
  }

  function hideBanner() { if (banner) banner.hidden = true; }

  function showStatus() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-team-alerts-status]'), function (el) {
      el.textContent = subscribed ? 'Alerts are on for this phone.' : 'Alerts are off on this phone.';
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-team-alerts-off]'), function (el) {
      el.hidden = !subscribed;
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-team-alerts-open]'), function (el) {
      el.hidden = subscribed;
    });
  }

  function openSheet() {
    message.textContent = '';
    render();
    if (typeof sheet.showModal === 'function') {
      if (!sheet.open) sheet.showModal();
    } else {
      sheet.setAttribute('open', '');
    }
  }

  function closeSheet() {
    if (typeof sheet.close === 'function') sheet.close();
    else sheet.removeAttribute('open');
  }

  function snooze(choice) {
    hideBanner();
    closeSheet();
    post('prompt', {choice: choice}).catch(function () {});
  }

  function allow() {
    allowButton.disabled = true;
    message.textContent = '';
    push.enable().then(function () {
      subscribed = true;
      render();
      showStatus();
      hideBanner();
      proofText.textContent = 'Sending an alert to this phone…';
      return post('test');
    }).then(function (result) {
      var delivered = result && result.sent > 0;
      proofText.textContent = delivered
        ? 'We just sent an alert. Check your phone. If it does not appear within a minute, check that Do Not Disturb is off.'
        : 'Alerts are set up, but the first alert could not be delivered yet. It will be tried again when a job needs you.';
      mark('proof', delivered ? 'done' : 'todo');
    }).catch(function (error) {
      message.textContent = (error && error.message) || 'Alerts could not be turned on.';
      render();
    });
  }

  document.addEventListener('click', function (event) {
    var open = event.target.closest('[data-team-alerts-open]');
    if (open) {
      event.preventDefault();
      openSheet();
      return;
    }
    var off = event.target.closest('[data-team-alerts-off]');
    if (off) {
      event.preventDefault();
      off.disabled = true;
      push.disable().then(function () {
        subscribed = false;
        showStatus();
      }).catch(function (error) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-team-alerts-status]'), function (el) {
          el.textContent = (error && error.message) || 'Could not turn alerts off on this phone.';
        });
      }).finally(function () { off.disabled = false; });
      return;
    }
    var trigger = event.target.closest('[data-ta]');
    if (!trigger) return;
    var action = trigger.getAttribute('data-ta');
    if ('open' === action) openSheet();
    else if ('close' === action) closeSheet();
    else if ('later' === action || 'never' === action) snooze(action);
    else if ('allow' === action) allow();
    else if ('install' === action) {
      push.promptInstall().then(function () { render(); });
    }
  });

  // Decide whether to ask. Someone who already has this phone registered is never asked again.
  push.hasSubscription().then(function (has) {
    subscribed = has;
    showStatus();
    if (banner && !has && 'ask' === cfg.prompt) banner.hidden = false;
  });
})();
