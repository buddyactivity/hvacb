/*
 * HVACB scratch cards on the customer's rewards page. The prize is decided by the server when the card is issued;
 * scratching only asks the server to reveal it. Plain JavaScript, no dependencies.
 */
(function () {
  'use strict';
  function ready(fn) { if (document.readyState !== 'loading') fn(); else document.addEventListener('DOMContentLoaded', fn); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

  ready(function () {
    var cfg = window.hvxConfig || {};
    var i18n = cfg.i18n || {};
    function t(k, f) { return i18n[k] || f; }
    var box = document.querySelector('[data-hvx-myrewards]');
    if (!box || !cfg.api || !window.fetch) return;

    // Guests may verify by email without creating a WordPress login session.
    // Verification belongs to this browser for a short period; never save it in localStorage.
    var verifiedEmail = '';
    var auth = document.createElement('section');
    auth.className = 'hvx-panel';
    auth.hidden = true;
    auth.innerHTML =
      '<h2 class="hvx-h2">See your scratch cards</h2>' +
      '<p>Enter the email used for your bookings. We will send you a code to verify it.</p>' +
      '<form data-hvx-rewards-send><label>Email address <input type="email" name="email" required autocomplete="email"></label> ' +
      '<button type="submit" class="hvx-btn hvx-btn--accent">Send code</button></form>' +
      '<form data-hvx-rewards-verify hidden><label>6-digit email code <input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label> ' +
      '<button type="submit" class="hvx-btn hvx-btn--accent">Verify and view cards</button></form>' +
      '<p data-hvx-rewards-status role="status" aria-live="polite"></p>';
    box.parentNode.insertBefore(auth, box);
    var sendForm = auth.querySelector('[data-hvx-rewards-send]');
    var verifyForm = auth.querySelector('[data-hvx-rewards-verify]');
    var status = auth.querySelector('[data-hvx-rewards-status]');
    var pendingEmail = '';
    function postJson(path, data) {
      return fetch(cfg.api + path, { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, data: j }; }); });
    }
    sendForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var email = String(sendForm.elements.email.value || '').trim();
      status.textContent = 'Sending verification code...';
      postJson('rewards/otp/send', { email: email }).then(function (x) {
        if (!x.ok) { status.textContent = 'Code could not be sent. Please try again later.'; return; }
        pendingEmail = email;
        verifyForm.hidden = false;
        sendForm.hidden = true;
        status.textContent = 'Check your email and enter the 6-digit code.';
      }).catch(function () { status.textContent = 'Could not send the code right now.'; });
    });
    verifyForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var code = String(verifyForm.elements.code.value || '').trim();
      status.textContent = 'Verifying...';
      postJson('rewards/otp/verify', { email: pendingEmail, code: code }).then(function (x) {
        if (!x.ok || !x.data || !x.data.verified) { status.textContent = 'Code invalid or expired. Please try again.'; return; }
        verifiedEmail = pendingEmail;
        status.textContent = 'Email verified. Loading your rewards...';
        load();
      }).catch(function () { status.textContent = 'Could not verify right now.'; });
    });

    var sec = document.createElement('section');
    sec.className = 'hvx-panel';
    sec.hidden = true;
    sec.setAttribute('data-hvx-scratch', '');
    box.parentNode.insertBefore(sec, box);

    var COVER = 'background:repeating-linear-gradient(135deg,#c9ccd1,#c9ccd1 8px,#b8bcc2 8px,#b8bcc2 16px);color:#2b2f36;border:0;border-radius:10px;padding:22px 16px;width:100%;font-weight:700;font-size:16px;cursor:pointer;';
    var FACE = 'border:2px dashed currentColor;border-radius:10px;padding:18px 16px;text-align:center;';

    function dateText(s) {
      var d = new Date(String(s).replace(' ', 'T') + 'Z');
      return isNaN(d) ? '' : d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
    }

    function cardHtml(c) {
      var name = esc(c.name);
      if (c.status === 'revealed') {
        return '<li style="list-style:none;margin:0 0 12px"><div style="' + FACE + '"><small>' + name + '</small><br><b style="font-size:20px">' + esc(c.prize) + '</b></div></li>';
      }
      if (c.status === 'expired') {
        return '<li style="list-style:none;margin:0 0 12px;opacity:.6"><div style="' + FACE + '"><small>' + name + '</small><br>' + esc(t('scratchExpired', 'Expired before it was opened')) + '</div></li>';
      }
      var by = dateText(c.expires_at);
      return '<li style="list-style:none;margin:0 0 12px"><button type="button" data-hvx-scratch-id="' + esc(c.id) + '" style="' + COVER + '">' + name + ' &middot; ' + esc(t('scratchNow', 'Scratch to reveal')) + '</button>' +
        (by ? '<small>' + esc(t('scratchBy', 'Open by')) + ' ' + esc(by) + '</small>' : '') + '<span data-hvx-scratch-msg role="status" aria-live="polite"></span></li>';
    }

    function render(cards) {
      if (!cards || !cards.length) { sec.hidden = true; return; }
      sec.innerHTML = '<h2 class="hvx-h2">' + esc(t('scratchCards', 'Your scratch cards')) + '</h2><ul style="margin:0;padding:0">' + cards.map(cardHtml).join('') + '</ul>';
      sec.hidden = false;
    }

    function load() {
      var guest = !!verifiedEmail;
      var uri = cfg.api + (guest ? 'rewards/verified' : 'rewards/mine');
      var opts = guest ?
        { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ email: verifiedEmail }) } :
        { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce || '' } };
      return fetch(uri, opts)
        .then(function (r) {
          if (!r.ok) {
            auth.hidden = !cfg.scratchOn; // no email box when the business has no scratch cards
            if (guest) status.textContent = r.status === 409 ?
              'Your email is verified, but it is not yet linked to a rewards account.' :
              'Your verification has expired. Please request a new email code.';
            return null;
          }
          auth.hidden = true;
          return r.json();
        })
        .then(function (d) { if (d) render(d.scratch); })
        .catch(function () { auth.hidden = !cfg.scratchOn; status.textContent = 'Could not load rewards right now.'; });
    }

    sec.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('[data-hvx-scratch-id]');
      if (!b || b.disabled) return;
      b.disabled = true;
      var msg = b.parentNode.querySelector('[data-hvx-scratch-msg]');
      var endpoint = 'rewards/scratch/' + encodeURIComponent(b.getAttribute('data-hvx-scratch-id')) +
        (verifiedEmail ? '/reveal-verified' : '/reveal');
      var opts = verifiedEmail ?
        { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ email: verifiedEmail }) } :
        { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce || '' } };
      fetch(cfg.api + endpoint, opts)
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (x) {
          if (x.ok && x.j && x.j.ok) { load(); return; }
          var err = x.j && x.j.error;
          if (msg) msg.textContent = err === 'expired' ? t('scratchExpired', 'Expired before it was opened') : t('scratchRetry', 'We could not open this card just now. Please try again in a moment.');
          if (err === 'expired' || err === 'void') load(); else b.disabled = false;
        })
        .catch(function () { if (msg) msg.textContent = t('scratchRetry', 'We could not open this card just now. Please try again in a moment.'); b.disabled = false; });
    });

    load();
  });
})();
