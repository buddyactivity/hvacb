/* "My account": sign in with an emailed code, then bookings, rewards, plans and details. */
(function () {
  'use strict';
  var root = document.querySelector('[data-hvx-account]'), cfg = window.hvxConfig, acc = window.hvacbAccount;
  if (!root || !cfg || !acc) return;
  var t = acc.i18n, data = null, tab = 'bookings', shown = 10, cache = {};
  function $(s) { return root.querySelector(s); }
  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function say(m) { $('[data-acc-msg]').textContent = m || ''; }
  function api(path, body) {
    var headers = {};
    if (cfg.nonce) headers['X-WP-Nonce'] = cfg.nonce;
    if (body) headers['Content-Type'] = 'application/json';
    return fetch(cfg.api + path, { method: body ? 'POST' : 'GET', credentials: 'same-origin', headers: headers, body: body ? JSON.stringify(body) : undefined })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) throw new Error(j.message || t.error); return j; }); });
  }

  /* ---- sign in ---- */
  var emailForm = $('[data-acc-email-form]'), codeForm = $('[data-acc-code-form]'), email = $('#hvx-acc-email'), code = $('#hvx-acc-code');
  function showSignin(prefill) { $('[data-acc-signin]').hidden = false; if (prefill) email.value = prefill; }
  function busy(form, on) { form.querySelector('[type=submit]').disabled = on; }
  emailForm.addEventListener('submit', function (e) {
    e.preventDefault(); say(''); busy(emailForm, true);
    api('otp/send', { email: email.value }).then(function () {
      emailForm.hidden = true; codeForm.hidden = false; $('[data-acc-sent]').textContent = t.sent + ' ' + email.value; code.focus();
    }).catch(function (x) { say(x.message); }).then(function () { busy(emailForm, false); });
  });
  codeForm.addEventListener('submit', function (e) {
    e.preventDefault(); say(''); busy(codeForm, true);
    api('account/verify', { email: email.value, code: code.value }).then(function () { window.location.reload(); })
      .catch(function (x) { say(x.message); busy(codeForm, false); });
  });
  $('[data-acc-back]').addEventListener('click', function () { codeForm.hidden = true; emailForm.hidden = false; code.value = ''; say(''); email.focus(); });

  /* ---- book again: put the same options in the cart and open it ---- */
  function bookAgain(ids) {
    var count = function () { var n = document.getElementById('sc-cart-count'); return n ? +n.textContent : 0; };
    var before = count();
    ids.forEach(function (id) {
      var card = el('div', 'sc-card'), btn = el('button', 'sc-add-btn');
      card.setAttribute('data-variant-id', id); btn.setAttribute('data-action', 'add'); btn.type = 'button';
      card.hidden = true; card.appendChild(btn); document.body.appendChild(card); btn.click(); card.remove();
    });
    var open = document.getElementById('sc-view-order');
    if (count() > before && open) { open.click(); } else { say(t.againNo); }
  }

  /* ---- tabs ---- */
  function empty(panel, withBook) {
    var box = el('section', 'hvx-panel hvx-acc-empty'); box.appendChild(el('p', '', t.none));
    if (withBook) { var a = el('a', 'hvx-btn hvx-btn--accent', t.bookNow); a.href = acc.home; box.appendChild(a); }
    panel.appendChild(box);
  }
  function bookingCard(b) {
    var card = el('article', 'hvx-panel hvx-acc-booking'), top = el('div', 'hvx-acc-row'), main = el('div', 'hvx-acc-main');
    main.appendChild(el('strong', 'hvx-acc-title', b.services.join(', ')));
    main.appendChild(el('span', 'hvx-acc-meta', b.when + ' · ' + b.ref));
    top.appendChild(main); top.appendChild(el('span', 'hvx-acc-badge is-' + b.tone, b.status)); card.appendChild(top);
    var foot = el('div', 'hvx-acc-row hvx-acc-foot'), money = el('span', 'hvx-acc-money', b.total);
    if (b.due) money.appendChild(el('small', '', b.checking ? t.checking : t.due + ' ' + b.due));
    foot.appendChild(money);
    if (b.again.length) { var go = el('button', 'hvx-btn hvx-btn--ghost', t.again); go.type = 'button'; go.addEventListener('click', function () { bookAgain(b.again); }); foot.appendChild(go); }
    card.appendChild(foot);
    if (b.points && b.points.length) {
      var pts = el('div', 'hvx-acc-pts');
      b.points.forEach(function (p) {
        var r = el('p', 'hvx-acc-prow'); r.appendChild(el('span', 'hvx-acc-plabel', p.label));
        if (p.chip) r.appendChild(el('span', 'hvx-acc-pchip is-' + p.tone, p.chip));
        r.appendChild(el('strong', 'hvx-acc-pval', p.value)); pts.appendChild(r);
      });
      card.appendChild(pts);
    }
    return card;
  }
  function bookings(panel) {
    if (!data.upcoming.length && !data.past.length) { empty(panel, true); return; }
    [['upcoming', data.upcoming], ['past', data.past.slice(0, shown)]].forEach(function (g) {
      if (!g[1].length) return;
      panel.appendChild(el('h2', 'hvx-acc-h', t[g[0]]));
      g[1].forEach(function (b) { panel.appendChild(bookingCard(b)); });
    });
    if (data.past.length > shown) { var m = el('button', 'hvx-btn hvx-btn--ghost', t.more); m.type = 'button'; m.addEventListener('click', function () { shown += 10; render(); }); panel.appendChild(m); }
  }
  function list(title, rows) {
    var box = el('section', 'hvx-panel'), ul = el('ul', 'hvx-acc-list'); box.appendChild(el('h2', 'hvx-acc-h', title));
    rows.forEach(function (r) { var li = el('li'); li.appendChild(el('span', '', r[0])); li.appendChild(el('span', '', r[1])); ul.appendChild(li); });
    box.appendChild(rows.length ? ul : el('p', '', t.none)); return box;
  }
  function load(key, path, panel, draw) {
    if (cache[key]) { draw(cache[key]); return; }
    api(path).then(function (d) { cache[key] = d; if (tab === key) { panel.textContent = ''; draw(d); } }).catch(function (x) { say(x.message); });
  }
  function chip(text, tone) { return el('span', 'hvx-acc-chip' + (tone ? ' is-' + tone : ''), text); }
  function rewards(panel) {
    load('rewards', 'storefront/me', panel, function (me) {
      if (me.rewards) { var p = el('section', 'hvx-panel hvx-acc-points'); p.appendChild(el('small', '', me.rewards.point_label || t.points)); p.appendChild(el('strong', '', me.rewards.points)); panel.appendChild(p); }
      api('rewards/mine').then(function (d) {
        if (tab !== 'rewards') return;
        var have = el('section', 'hvx-panel'), ul = el('ul', 'hvx-acc-list'); have.appendChild(el('h2', 'hvx-acc-h', t.youCanUse));
        d.rewards.forEach(function (r) { var li = el('li'); li.appendChild(el('span', '', r.label)); li.appendChild(chip(r.code || r.hint || '', 'ok')); ul.appendChild(li); });
        have.appendChild(d.rewards.length ? ul : el('p', 'hvx-acc-ref', t.none)); panel.appendChild(have);
        var act = el('section', 'hvx-panel'), al = el('ul', 'hvx-acc-list'); act.appendChild(el('h2', 'hvx-acc-h', t.pointsAct));
        d.activity.forEach(function (a) { var li = el('li'), s = el('span', '', a.label); s.appendChild(el('small', 'hvx-acc-when', a.when)); li.appendChild(s); li.appendChild(chip((a.delta > 0 ? '+' : '−') + Math.abs(a.delta), a.delta > 0 ? 'ok' : 'muted')); al.appendChild(li); });
        act.appendChild(d.activity.length ? al : el('p', 'hvx-acc-ref', t.none)); panel.appendChild(act);
      }).catch(function (x) { say(x.message); });
    });
  }
  function plans(panel) {
    load('plans', 'plans/mine', panel, function (d) {
      if (!d.plans.length) { empty(panel, false); return; }
      d.plans.forEach(function (p) {
        var box = el('section', 'hvx-panel hvx-acc-plan'), head = el('div', 'hvx-acc-plan-head');
        head.appendChild(el('h2', 'hvx-acc-h', p.name)); head.appendChild(chip(p.status, p.live === 'active' ? 'ok' : 'muted')); box.appendChild(head);
        var pct = p.granted > 0 ? Math.max(0, Math.min(100, Math.round(p.left / p.granted * 100))) : 0, bar = el('div', 'hvx-acc-bar'), fill = el('span'); fill.style.width = pct + '%'; bar.appendChild(fill); bar.setAttribute('role', 'img'); bar.setAttribute('aria-label', p.left + ' ' + t.visitsOf + ' ' + p.granted + ' ' + t.left);
        box.appendChild(el('p', 'hvx-acc-plan-left', p.left + ' ' + t.visitsOf + ' ' + p.granted + ' ' + t.left)); box.appendChild(bar);
        var ul = el('ul', 'hvx-acc-list');
        [[t.validUntil, p.ends], [t.nextVisit, p.next_due]].forEach(function (r) { if (!r[1]) return; var li = el('li'); li.appendChild(el('span', '', r[0])); li.appendChild(el('span', '', r[1])); ul.appendChild(li); });
        if (ul.children.length) box.appendChild(ul);
        if (p.unit_note) box.appendChild(el('p', 'hvx-acc-ref', p.unit_note));
        panel.appendChild(box);
      });
    });
  }
  function details(panel) {
    var box = el('section', 'hvx-panel'), form = el('form'), label = el('label', '', t.name), input = el('input'), save = el('button', 'hvx-btn hvx-btn--accent', t.save);
    input.id = 'hvx-acc-name'; label.htmlFor = input.id; input.value = data.name; input.autocomplete = 'name'; input.required = true; save.type = 'submit';
    form.appendChild(label); form.appendChild(input); form.appendChild(el('p', 'hvx-acc-ref', t.email + ': ' + data.email)); form.appendChild(save);
    form.addEventListener('submit', function (e) { e.preventDefault(); api('account/details', { name: input.value }).then(function (r) { data.name = r.name; say(t.saved); }).catch(function (x) { say(x.message); }); });
    box.appendChild(form);
    if (data.addresses && data.addresses.length) {
      var ad = el('div', 'hvx-acc-addr'); ad.appendChild(el('h3', 'hvx-acc-h', t.addresses));
      data.addresses.forEach(function (a) { var r = el('p', 'hvx-acc-aline'); r.appendChild(el('span', 'hvx-acc-akind', a.label)); r.appendChild(document.createTextNode(a.line)); ad.appendChild(r); });
      ad.appendChild(el('p', 'hvx-acc-ref', t.addrNote)); box.appendChild(ad);
    }
    var out = el('a', 'hvx-acc-link', t.signOut); out.href = acc.logout; box.appendChild(out); panel.appendChild(box);
  }
  function payments(panel) {
    if (!data.payments || !data.payments.length) { empty(panel, false); return; }
    data.payments.forEach(function (p) {
      var card = el('article', 'hvx-panel hvx-acc-booking'), top = el('div', 'hvx-acc-row'), main = el('div', 'hvx-acc-main');
      main.appendChild(el('strong', 'hvx-acc-title', p.services.join(', ')));
      main.appendChild(el('span', 'hvx-acc-meta', p.when + ' · ' + p.ref));
      top.appendChild(main); top.appendChild(el('span', 'hvx-acc-badge is-' + p.tone, p.word)); card.appendChild(top);
      var sums = el('div', 'hvx-acc-sums');
      [[t.total, p.total], [t.paid, p.paid], [t.toPay, p.due || '–']].forEach(function (x) { var c = el('div'); c.appendChild(el('span', '', x[0])); c.appendChild(el('strong', '', x[1])); sums.appendChild(c); });
      card.appendChild(sums);
      if (p.invoice) { var a = el('a', 'hvx-btn hvx-btn--ghost', t.invoice); a.href = p.invoice; a.target = '_blank'; a.rel = 'noopener'; card.appendChild(a); }
      panel.appendChild(card);
    });
  }
  /* ---- saved ACs, vehicles or pets ---- */
  function units(panel) {
    if (!data.units.length) { empty(panel, true); return; }
    data.units.forEach(function (u) {
      var card = el('article', 'hvx-panel hvx-acc-booking');
      card.appendChild(el('strong', 'hvx-acc-title', u.name));
      var chips = el('div', 'hvx-acc-chips'); u.facts.forEach(function (f) { chips.appendChild(el('span', '', f)); }); card.appendChild(chips);
      if (u.last) card.appendChild(el('p', 'hvx-acc-ref', t.lastVisit + ': ' + u.last));
      u.next.forEach(function (n) { card.appendChild(el('p', 'hvx-acc-services', n.service + ' ' + t.dueOn + ' ' + n.date)); });
      (u.warranty || []).forEach(function (w) { card.appendChild(el('p', 'hvx-acc-services', t.warranty + ': ' + w.what + ', ' + t.until + ' ' + w.until)); });
      if (u.visits && u.visits.length) { var hist = el('div', 'hvx-acc-hist'); hist.appendChild(el('h3', 'hvx-acc-h', t.history)); u.visits.forEach(function (v) { var r = el('p', 'hvx-acc-hrow'); r.appendChild(el('span', '', v.date)); r.appendChild(el('strong', '', v.service)); hist.appendChild(r); }); card.appendChild(hist); }
      var form = el('form', 'hvx-acc-row'), input = el('input'), save = el('button', 'hvx-btn hvx-btn--ghost', t.save);
      input.value = u.label; input.placeholder = t.unitName; input.setAttribute('aria-label', t.unitName); input.maxLength = 60; save.type = 'submit';
      form.appendChild(input); form.appendChild(save);
      form.addEventListener('submit', function (e) { e.preventDefault(); api('account/unit', { id: u.id, label: input.value }).then(function (r) { u.label = r.label; if (r.label) u.name = r.label; render(); say(t.saved); }).catch(function (x) { say(x.message); }); });
      card.appendChild(form);
      if (u.again.length) { var go = el('button', 'hvx-btn hvx-btn--ghost', t.again); go.type = 'button'; go.addEventListener('click', function () { bookAgain(u.again); }); card.appendChild(go); }
      panel.appendChild(card);
    });
  }
  var views = { bookings: bookings, payments: payments, units: units, rewards: rewards, plans: plans, details: details };
  function render() {
    var tabs = $('[data-acc-tabs]'), panel = el('div', 'hvx-acc-grid hvx-acc-grid--' + tab);
    tabs.textContent = '';
    Object.keys(views).forEach(function (k) {
      if ((k === 'units' && !t.units) || (k === 'rewards' && !acc.rewards) || (k === 'plans' && !acc.plans)) return;
      var b = el('button', k === tab ? 'is-current' : '', t[k]); b.type = 'button'; b.setAttribute('role', 'tab'); b.setAttribute('aria-selected', k === tab ? 'true' : 'false');
      b.addEventListener('click', function () { tab = k; say(''); render(); }); tabs.appendChild(b);
    });
    $('[data-acc-panel]').textContent = ''; $('[data-acc-panel]').appendChild(panel); views[tab](panel);
  }

  /* ---- header and summary tiles ---- */
  function hero(d) {
    var name = d.name || d.email || '', head = $('.hvx-pagehead'), h1 = $('[data-acc-title]');
    if (d.name) h1.textContent = d.name;
    head.classList.add('hvx-acc-hero');
    var av = el('span', 'hvx-acc-avatar', (name.match(/[A-Za-z0-9]/g) || ['?']).slice(0, 2).join('').toUpperCase()), who = el('div', 'hvx-acc-who');
    head.textContent = ''; who.appendChild(h1); if (d.email) who.appendChild(el('p', 'hvx-acc-sub', d.email));
    head.appendChild(av); head.appendChild(who);
    if (!$('[data-acc-stats]')) { var box = el('div', 'hvx-acc-stats'); box.setAttribute('data-acc-stats', ''); $('[data-acc-tabs]').parentNode.insertBefore(box, $('[data-acc-tabs]')); }
  }
  function tile(box, label, value, note) {
    var c = el('div', 'hvx-acc-stat'); c.appendChild(el('span', '', label)); c.appendChild(el('strong', '', value)); if (note) c.appendChild(el('small', '', note)); box.appendChild(c); return c;
  }
  function stats() {
    var box = $('[data-acc-stats]'), due = 0;
    box.textContent = '';
    tile(box, t.upcoming, String(data.upcoming.length), data.upcoming.length ? data.upcoming[0].when : '');
    tile(box, t.past, String(data.past.length));
    if (t.units) tile(box, t.units, String(data.units.length));
    if (acc.plans) {
      var pl = tile(box, t.activePlans, '–');
      api('plans/mine').then(function (d) { cache.plans = d; var live = d.plans.filter(function (p) { return p.live === 'active'; }); if (live.length) { pl.querySelector('strong').textContent = String(live.length); } else { pl.remove(); } }).catch(function () { pl.remove(); });
    }
    if (acc.rewards) {
      var pts = tile(box, t.points || t.rewards, '–');
      api('storefront/me').then(function (me) { cache.rewards = me; if (me.rewards) pts.querySelector('strong').textContent = String(me.rewards.points); else pts.remove(); }).catch(function () { pts.remove(); });
    }
  }

  if (!cfg.nonce) { showSignin(); return; }
  api('account').then(function (d) {
    if (d.state === 'team') { say(t.team); return; }
    if (d.state === 'confirm') { showSignin(d.email); return; }
    data = d; hero(d); stats();
    $('[data-acc-app]').hidden = false; render();
  }).catch(function () { showSignin(); });
})();
