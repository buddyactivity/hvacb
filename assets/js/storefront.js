/*
 * HVACB storefront behaviour: menus and panels, option sheet, rewards slides, search and category filter,
 * sideways rails, and the signed-in customer's points. Plain JavaScript, no dependencies.
 * The cart and booking sheet live in booking.js; this file only mirrors the cart count and total.
 */
(function () {
  'use strict';
  var root = document.getElementById('hvx-root');
  if (!root) return;
  var cfg = window.hvxConfig || {};
  var i18n = cfg.i18n || {};
  var more = document.getElementById('hvx-more');
  var scrim = document.getElementById('hvx-scrim');
  var openPicker = null;

  function $(s, c) { return (c || document).querySelector(s); }
  function $$(s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  /** Interface text from the server (translatable); the English fallback keeps the page working if a key is missing. */
  function t(key, fallback) { return i18n[key] || fallback; }

  // A signed-in visitor gets the nonce; hide the guest cards at once instead of waiting for the member request.
  if (cfg.nonce) root.classList.add('is-user');

  function lockScroll(on) { document.documentElement.style.overflow = on ? 'hidden' : ''; }

  function openMore(open) {
    if (!more) return;
    more.hidden = !open;
    lockScroll(open);
  }

  function toggleRefer(open) {
    var r = document.getElementById('hvx-refer');
    if (!r) return;
    r.hidden = !open;
    lockScroll(open);
    if (open) loadPersonalReferralPanel();
  }
  function copyText(text) {
    var m = document.getElementById('hvx-refer-msg');
    function done(ok) { if (m) { m.hidden = false; m.textContent = ok ? t('linkCopied', 'Link copied.') : text; } }
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
    else done(false);
  }

  // ---- option picker ----
  function closePicker() {
    if (!openPicker) return;
    openPicker.hidden = true;
    if (scrim) scrim.hidden = true;
    lockScroll(false);
    openPicker = null;
  }
  function showPickerEl(pk) {
    if (!pk) return;
    closePicker();
    pk.hidden = false;
    if (scrim) scrim.hidden = false;
    lockScroll(true);
    openPicker = pk;
    var first = pk.querySelector('button');
    if (first) first.focus();
  }
  function showPicker(btn) { showPickerEl(btn.parentNode.querySelector('.hvx-picker')); }

  // ---- rewards slides (arrows, dots, swipe) ----
  function slide(delta, to) {
    var rw = $('[data-hvx-guest-reward]');
    if (!rw) return;
    var bodies = $$('[data-hvx-slidebody]', rw), pips = $$('[data-hvx-slide]', rw);
    if (!bodies.length) return;
    var cur = 0;
    bodies.forEach(function (b, i) { if (b.classList.contains('is-on')) cur = i; });
    var next = typeof to === 'number' ? to : (cur + delta + bodies.length) % bodies.length;
    bodies.forEach(function (b, i) { b.classList.toggle('is-on', i === next); b.setAttribute('aria-hidden', i === next ? 'false' : 'true'); });
    pips.forEach(function (p, i) { p.classList.toggle('is-on', i === next); p.setAttribute('aria-selected', i === next ? 'true' : 'false'); if (i === next && p.scrollIntoView && p.parentNode.scrollWidth > p.parentNode.clientWidth) p.parentNode.scrollLeft = p.offsetLeft - 12; });
  }
  (function swipe() {
    var rw = $('[data-hvx-guest-reward]'), x0 = null;
    if (!rw) return;
    rw.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; }, { passive: true });
    rw.addEventListener('touchend', function (e) {
      if (x0 === null) return;
      var dx = e.changedTouches[0].clientX - x0;
      x0 = null;
      if (Math.abs(dx) > 40) slide(dx < 0 ? 1 : -1);
    }, { passive: true });
  })();

  // ---- category filter / search / see all ----
  var state = { cat: 'all', q: '', allCats: false };
  function applyFilter() {
    var q = state.q.trim().toLowerCase(), any = false;
    var searching = q.length > 0;
    $$('.hvx-block').forEach(function (blk) {
      var inCat = state.cat === 'all' || blk.getAttribute('data-hvx-block') === state.cat;
      var shown = 0;
      $$('.hvx-svc', blk).forEach(function (c) {
        var hit = !searching || (c.getAttribute('data-hvx-name') || '').indexOf(q) !== -1;
        c.toggleAttribute('data-hvx-hide', !hit);
        if (hit) shown++;
      });
      if (searching || state.cat !== 'all') blk.classList.add('is-expanded');
      else blk.classList.remove('is-expanded');
      var late = blk.hasAttribute('data-hvx-late') && state.cat === 'all' && !searching && !state.allCats;
      var vis = inCat && shown > 0 && !late;
      blk.hidden = !vis;
      if (vis) any = true;
    });
    // Highlight sections are for browsing: hide them while searching or filtering.
    $$('.hvx-sec:not(.hvx-services)').forEach(function (s) { s.hidden = searching || state.cat !== 'all'; });
    var browse = $('.hvx-browse');
    if (browse) browse.hidden = searching || state.cat !== 'all' || state.allCats;
    var none = document.getElementById('hvx-noresult');
    if (none) none.hidden = any || (!searching && state.cat === 'all');
  }

  function toggleCats(open) {
    var p = document.getElementById('hvx-catpanel'), b = $('[data-hvx-action="cats"]');
    if (!p) return;
    p.hidden = !open;
    if (b) {
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
      var l = $('[data-hvx-label]', b);
      if (l) l.textContent = b.getAttribute(open ? 'data-less' : 'data-more');
    }
  }

  // FluentCart's shopping-cart drawer links product images and titles to its own single-product pages.
  // Ignore those links on the storefront, where the cards are the product pages.
  document.addEventListener('click', function (event) {
    var link = event.target.closest && event.target.closest(
      '[data-fluent-cart-cart-drawer] .fct-cart-item-image a, ' +
      '[data-fluent-cart-cart-drawer] .fct-cart-item-title a'
    );
    if (link) event.preventDefault();
  }, true);

  root.addEventListener('click', function (e) {
    var tg = e.target;
    // FluentCart's own buy buttons (retail and subscription items) are handled by FluentCart.
    // Close our option sheet without cancelling their cart or checkout event.
    var nativeBuy = tg.closest && tg.closest('[data-fluent-cart-add-to-cart-button], [data-fluent-cart-direct-checkout-button]');
    if (nativeBuy) {
      closePicker();
      return;
    }
    var cat = tg.closest && tg.closest('[data-hvx-cat]');
    if (cat) {
      state.cat = cat.getAttribute('data-hvx-cat');
      $$('[data-hvx-cat]').forEach(function (b) { b.classList.toggle('is-on', b.getAttribute('data-hvx-cat') === state.cat); });
      toggleCats(false);
      applyFilter();
      var first = state.cat !== 'all' ? $('.hvx-block[data-hvx-block="' + state.cat + '"]') : null;
      if (first && first.scrollIntoView) first.scrollIntoView({ behavior: 'smooth', block: 'start' });
      return;
    }
    var pip = tg.closest && tg.closest('[data-hvx-slide]');
    if (pip) { slide(0, parseInt(pip.getAttribute('data-hvx-slide'), 10) || 0); return; }
    var el = tg.closest ? tg.closest('[data-hvx-action]') : null;
    if (!el) return;
    var action = el.getAttribute('data-hvx-action');
    if (action === 'more') { e.preventDefault(); openMore(true); }
    else if (action === 'close-more') { e.preventDefault(); openMore(false); }
    else if (action === 'refer') { e.preventDefault(); openMore(false); toggleRefer(true); }
    else if (action === 'close-refer') { e.preventDefault(); toggleRefer(false); }
    else if (action === 'share') {
      e.preventDefault();
      var data = { title: el.getAttribute('data-title'), text: el.getAttribute('data-text'), url: el.getAttribute('data-url') };
      if (navigator.share) navigator.share(data).catch(function () {});
      else copyText(data.url);
    }
    else if (action === 'copy-link') { e.preventDefault(); copyText(el.getAttribute('data-url')); }
    else if (action === 'slide-next') slide(1);
    else if (action === 'slide-prev') slide(-1);
    else if (action === 'choose') { e.preventDefault(); showPicker(el); }
    else if (action === 'close-picker') { e.preventDefault(); closePicker(); }
    else if (action === 'see-all') {
      var blk = el.closest('.hvx-block');
      if (blk) { var on = blk.classList.toggle('is-expanded'); el.textContent = on ? el.getAttribute('data-less') : el.getAttribute('data-more'); }
    }
    else if (action === 'expand') {
      var sec = el.closest('.hvx-sec');
      if (sec) { var all = sec.classList.toggle('is-all'); el.textContent = all ? el.getAttribute('data-less') : el.getAttribute('data-more'); }
    }
    else if (action === 'compare') { e.preventDefault(); showPickerEl(document.getElementById('hvx-compare')); }
    else if (action === 'cats') { e.preventDefault(); var p = document.getElementById('hvx-catpanel'); toggleCats(p ? p.hidden : false); }
    else if (action === 'browse-cats') { e.preventDefault(); state.allCats = true; applyFilter(); }
    else if (action === 'toggle-subnav') {
      e.preventDefault();
      var grp = el.closest('[data-hvx-nav-more]');
      if (grp) el.setAttribute('aria-expanded', grp.classList.toggle('is-open') ? 'true' : 'false');
    }
    else if (action === 'rail-prev' || action === 'rail-next') {
      e.preventDefault();
      var rail = $('[data-hvx-rail="' + el.getAttribute('data-hvx-rail-for') + '"]');
      if (rail) rail.scrollBy({ left: (action === 'rail-next' ? 1 : -1) * rail.clientWidth * 0.9, behavior: 'smooth' });
    }
    else if (action === 'open-cart') {
      var vb = document.getElementById('sc-view-order'), fl = document.getElementById('sc-float');
      if (vb && fl && !fl.hidden) vb.click();
    }
  });
  // Sideways rows with arrows: the arrows switch off at either end.
  function railState(rail) {
    var key = rail.getAttribute('data-hvx-rail');
    $$('[data-hvx-rail-for="' + key + '"]').forEach(function (b) {
      b.disabled = b.getAttribute('data-hvx-action') === 'rail-next'
        ? rail.scrollLeft + rail.clientWidth >= rail.scrollWidth - 4
        : rail.scrollLeft <= 4;
    });
  }
  $$('[data-hvx-rail]').forEach(function (r) {
    r.addEventListener('scroll', function () { railState(r); }, { passive: true });
    railState(r);
  });
  if (scrim) scrim.addEventListener('click', closePicker);
  // Adding an option from the picker is the normal add; close the picker afterwards.
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.hvx-opt .sc-add-btn');
    if (b) setTimeout(closePicker, 120);
  });

  var search = document.getElementById('hvx-search');
  if (search) search.addEventListener('input', function () { state.q = search.value; applyFilter(); });

  // "See all": remember the original label so it can toggle back.
  $$('[data-hvx-action="see-all"]').forEach(function (b) { b.setAttribute('data-more', b.textContent); });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { openMore(false); closePicker(); toggleRefer(false); }
  });

  // ---- cart count mirrors the booking script's own counter ----
  function syncCount() {
    var src = document.getElementById('sc-cart-count');
    var n = src ? parseInt(src.textContent, 10) || 0 : 0;
    $$('[data-hvx-cartcount]').forEach(function (b) { b.textContent = n; });
  }
  var cc = document.getElementById('sc-cart-count');
  if (cc && window.MutationObserver) new MutationObserver(syncCount).observe(cc, { childList: true, characterData: true, subtree: true });
  syncCount();

  // ---- cart bar: points this cart would earn (only when earning is per amount) ----
  function syncEarn() {
    if (!cfg.earnPct) return;
    var tot = document.getElementById('sc-cart-total'), lab = document.querySelector('#sc-view-order .sc-float-label');
    if (!tot || !lab) return;
    var el = lab.querySelector('.hvx-float-earn');
    if (!el) { el = document.createElement('small'); el.className = 'hvx-float-earn'; lab.appendChild(el); }
    var amount = parseFloat(String(tot.textContent).replace(/[^0-9.]/g, '')) || 0;
    var pts = Math.floor(amount * cfg.earnPct / 100);
    el.textContent = pts > 0 ? t('earnHint', 'earn') + ' ' + pts + ' ' + (cfg.pointWord || 'pts') : '';
  }
  var ct = document.getElementById('sc-cart-total');
  if (ct && window.MutationObserver) new MutationObserver(syncEarn).observe(ct, { childList: true, characterData: true, subtree: true });
  syncEarn();

  // ---- signed-in customer ----
  var GIFT = '<svg class="hvx-i" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13M19 12v9H5v-9M7.5 8a2.5 2.5 0 1 1 0-5C11 3 12 8 12 8s1-5 4.5-5a2.5 2.5 0 1 1 0 5"/></svg>';
  function greeting() { var h = new Date().getHours(); return h < 12 ? t('goodMorning', 'Good morning') : (h < 17 ? t('goodAfternoon', 'Good afternoon') : t('goodEvening', 'Good evening')); }
  function initials(n) { var p = String(n || '').trim().split(/\s+/); return ((p[0] || '').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase() || '?'; }

  /** Signed-in rewards banner: balance, progress to the next reward, the way in, and ways to earn. */
  function memberBanner(r, url) {
    var cta = url ? '<a class="hvx-btn hvx-btn--accent" href="' + esc(url) + '">' + esc(t('openRewards', 'Open my rewards')) + '</a>' : '';
    var st = r.start;
    var tag = '<div class="hvx-reward-tag"><span class="hvx-gift">' + GIFT + '</span>' + esc(st ? t('startEarning', 'START EARNING TODAY') : t('yourRewards', 'YOUR REWARDS')) + '</div>';
    if (st) {
      var steps = (st.steps || []).map(function (x) { return '<span class="hvx-step"><i>' + esc(x.n) + '</i>' + esc(x.label) + '<b>+' + esc(x.pts) + '</b></span>'; }).join('');
      if (st.total) steps += '<span class="hvx-step hvx-step--sum">= ' + esc(st.total) + '</span>';
      return '<div class="hvx-m-lead">' + tag + '<h2 class="hvx-reward-title" style="margin-top:8px">' + esc(st.head) + '</h2>' + (st.sub ? '<p class="hvx-reward-text">' + esc(st.sub) + '</p>' : '') + '</div>' +
        '<div class="hvx-m-prog">' + (steps ? '<div class="hvx-steps" style="margin-top:0">' + steps + '</div>' : '') + (st.ladder ? '<p class="hvx-m-next">' + esc(st.ladder) + '</p>' : '') + '</div>' +
        '<div class="hvx-m-cta">' + cta + '</div>';
    }
    var worth = r.redeem_worth ? '<span class="hvx-m-use">' + esc(t('useUpTo', 'Use up to')) + ' <b>' + esc(r.redeem_worth) + '</b> ' + esc(t('onNextOrder', 'on your next order')) + '</span>' : '';
    var pct = r.next ? (+r.next.percent || 0) : 100;
    var ring = '<div class="hvx-pts-ring hvx-pts-ring--m" style="--p:' + pct + '"><div><strong>' + esc(r.points) + '</strong><small>' + esc(r.point_label) + '</small></div></div>';
    var eyebrow = '<div class="hvx-m-eye">' + esc(t('yourRewards', 'YOUR REWARDS')) + (r.redeem_worth ? ' &middot; ' + esc(t('worth', 'worth').toUpperCase()) + ' ' + esc(r.redeem_worth) : '') + '</div>';
    var head = r.next
      ? '<h2 class="hvx-reward-title">' + esc(r.next.remaining) + ' ' + esc(r.point_label) + ' ' + esc(t('toUnlock', 'to unlock')) + ' <span class="hvx-hl">' + esc(r.next.label) + '</span></h2>'
      : '<h2 class="hvx-reward-title">' + esc(t('topReward', 'You have reached every reward.')) + '</h2>';
    var marks = (r.marks || []).map(function (m) { return '<span class="hvx-rmark' + (m.reached ? ' is-on' : '') + '" style="left:' + Math.min(100, m.at) + '%" title="' + esc(m.label) + '"></span>'; }).join('');
    var hasMarks = !!(r.marks && r.marks.length);
    var bar = '<div class="hvx-bar hvx-bar--m"><i style="width:' + (hasMarks ? Math.round(fillPct(r)) : pct) + '%"></i>' + marks + '</div>';
    var ways = (r.quick && r.quick.length) ? '<div class="hvx-steps">' + r.quick.map(function (q) { return '<span class="hvx-step"><b>+' + esc(q.pts) + '</b>' + esc(q.label) + '</span>'; }).join('') + '</div>' : '';
    var pv = r.point_value ? '<p class="hvx-pointvalue hvx-pointvalue--dark">' + esc(r.point_value) + '</p>' : '';
    return '<div class="hvx-m-lead">' + ring + '</div>' +
      '<div class="hvx-m-prog">' + eyebrow + head + bar + ways + pv + '</div>' +
      '<div class="hvx-m-cta">' + cta + worth + '</div>';
  }

  /** Where the balance sits on the bar: markers are placed by cost, so the fill uses the same scale. */
  function fillPct(r) {
    if (!r.next) return 100;
    var maxCost = r.next.cost;
    (r.marks || []).forEach(function (m) { if (m.label === r.next.label) maxCost = r.next.cost / Math.max(1, m.at) * 100; });
    return Math.min(100, r.points / Math.max(1, maxCost) * 100);
  }

  /** A plan the customer holds, shown in the sidebar (fed by the plans module through the member endpoint). */
  function planCard(p) {
    var due = p.days_left == null ? (p.expires_on ? t('until', 'Until') + ' ' + p.expires_on : '') : (p.days_left < 0 ? t('expired', 'Expired') : (p.days_left === 0 ? t('endsToday', 'Ends today') : (p.days_left === 1 ? t('endsInDay', 'Ends in 1 day') : t('endsInDays', 'Ends in %d days').replace('%d', p.days_left))));
    return '<div class="hvx-side-plan"><span class="hvx-side-plan-ico"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16v15H4zM4 10h16M8 3v4M16 3v4"/></svg></span>' +
      '<span class="hvx-side-plan-txt"><strong>' + esc(p.name) + '</strong><small>' + esc(p.left) + (p.granted ? ' ' + esc(t('of', 'of')) + ' ' + esc(p.granted) : '') + ' ' + esc(t('left', 'left')) + (due ? ' · ' + esc(due) : '') + '</small>' +
      (p.next_due ? '<small' + (p.overdue ? ' class="hvx-side-plan-late"' : '') + '>' + esc(p.overdue ? t('visitOverdue', 'Visit overdue since') : t('nextVisit', 'Next visit')) + ' ' + esc(p.next_due) + '</small>' : '') + '</span></div>';
  }

  function hydrate() {
    if (!cfg.nonce || !cfg.api || !window.fetch) return;
    fetch(cfg.api + 'storefront/me', { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (me) {
        if (!me) return;
        var h = $('[data-hvx-greet] .hvx-h1');
        if (h && me.first) { h.textContent = greeting() + ', ' + me.first; var sub = $('[data-hvx-greet] .hvx-sub'); if (sub) sub.textContent = t('whatToday', 'What do you need today?'); }
        var r = me.rewards, box = $('[data-hvx-member-reward]'), guest = $('[data-hvx-guest-reward]');
        var url = me.rewards_url || '';
        if (r && box && guest) {
          box.innerHTML = memberBanner(r, url);
          box.hidden = false;
          guest.hidden = true;
        }
        var su = $('[data-hvx-side-user]'), sp = $('[data-hvx-side-points]');
        if (su) { su.hidden = false; su.innerHTML = '<span class="hvx-avatar">' + esc(initials(me.name)) + '</span><span class="hvx-user-txt"><b>' + esc(me.name) + '</b><small>' + esc(me.email || '') + '</small></span>'; }
        if (sp && r) {
          sp.innerHTML = '<span class="hvx-scard-k"><span>' + esc(t('your', 'YOUR')) + ' ' + esc(String(r.point_label).toUpperCase()) + '</span>' + (r.redeem_worth ? '<small>' + esc(t('worth', 'worth')) + ' ' + esc(r.redeem_worth) + '</small>' : '') + '</span>' +
            '<strong class="hvx-spts">' + esc(r.points) + '</strong>' +
            (r.next ? '<span class="hvx-sbar"><i style="width:' + (+r.next.percent || 0) + '%"></i></span><span class="hvx-scard-n">' + esc(r.next.remaining) + ' ' + esc(r.point_label) + ' ' + esc(t('to', 'to')) + ' <b>' + esc(r.next.label) + '</b></span>' : '') +
            (r.point_value ? '<span class="hvx-scard-pv">' + esc(r.point_value) + '</span>' : '');
          sp.hidden = false;
        }
        var side = $('[data-hvx-member]');
        if (side && me.plans && me.plans.length) side.innerHTML = me.plans.map(planCard).join('');
      })
      .catch(function () {});
  }
  hydrate();

  // ---- my plans page ----
  function myPlans() {
    var box = $('[data-hvx-myplans]');
    if (!box || !cfg.nonce || !cfg.api || !window.fetch) return;
    fetch(cfg.api + 'plans/mine', { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d) return;
        var guest = $('[data-hvx-myplans-guest]'); if (guest) guest.hidden = true;
        box.hidden = false;
        if (!d.plans.length) { box.innerHTML = '<section class="hvx-panel"><p>' + esc(t('noPlans', 'You do not have any yet.')) + '</p></section>'; return; }
        box.innerHTML = d.plans.map(function (p) {
          var meta = [p.status, p.ends ? t('until', 'Until') + ' ' + p.ends : ''].filter(Boolean).map(esc).join(' · ');
          var next = p.next_due ? '<p class="hvx-myplan-next' + (p.overdue ? ' is-late' : '') + '">' + esc(p.overdue ? t('visitOverdue', 'Visit overdue since') : t('nextVisit', 'Next visit')) + ' ' + esc(p.next_due) + '</p>' : '';
          var hist = p.history.length ? '<h3 class="hvx-myplan-h">' + esc(t('recent', 'Recent activity')) + '</h3><ul class="hvx-myplan-hist">' + p.history.map(function (h) {
            return '<li><span>' + esc(h.label) + '</span><span>' + (h.delta ? (h.delta > 0 ? '+' : '') + esc(h.delta) + ' · ' : '') + esc(h.when) + '</span></li>';
          }).join('') + '</ul>' : '';
          return '<section class="hvx-panel hvx-myplan"><div class="hvx-myplan-top"><h2 class="hvx-h2">' + esc(p.name) + '</h2><strong class="hvx-myplan-left">' + esc(p.left) + ' <small>' + esc(t('of', 'of')) + ' ' + esc(p.granted) + ' ' + esc(p.unit) + ' ' + esc(t('left', 'left')) + '</small></strong></div><p class="hvx-myplan-meta">' + meta + '</p>' + next + hist + '</section>';
        }).join('');
      })
      .catch(function () {});
  }
  myPlans();

  // ---- rewards page: points activity and the rewards the customer holds ----
  function myRewards() {
    var box = $('[data-hvx-myrewards]');
    if (!box || !cfg.nonce || !cfg.api || !window.fetch) return;
    fetch(cfg.api + 'rewards/mine', { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d) return;
        var held = d.rewards.length ? '<ul class="hvx-myplan-hist">' + d.rewards.map(function (r) {
          return '<li><span><b>' + esc(r.label) + '</b><br><small>' + esc(r.hint) + (r.code ? ' · ' + esc(t('code', 'Code')) + ' ' + esc(r.code) : '') + '</small></span><span>' + esc(r.cost) + '</span></li>';
        }).join('') + '</ul>' : '<p>' + esc(t('noRewards', 'Rewards you claim will show here.')) + '</p>';
        var act = d.activity.length ? '<ul class="hvx-myplan-hist">' + d.activity.map(function (a) {
          return '<li><span>' + esc(a.label) + '</span><span>' + (a.delta > 0 ? '+' : '') + esc(a.delta) + ' · ' + esc(a.when) + '</span></li>';
        }).join('') + '</ul>' : '<p>' + esc(t('noActivity', 'Your points activity will show here after your first visit.')) + '</p>';
        box.innerHTML = '<section class="hvx-panel"><h2 class="hvx-h2">' + esc(t('myRewards', 'Your rewards')) + '</h2>' + held + '</section>' +
          '<section class="hvx-panel"><h2 class="hvx-h2">' + esc(t('pointsActivity', 'Points activity')) + '</h2>' + act + '</section>';
        box.hidden = false;
      })
      .catch(function () {});
  }
  myRewards();

  // Personal code and link are returned only to the signed-in account after
  // the server proves this customer has a qualifying completed/paid booking.
  function loadPersonalReferralPanel() {
    var box = $('[data-hvx-personal-referral]');
    if (!box || !cfg.nonce || !cfg.api || !window.fetch) return;
    box.textContent = 'Checking your referral eligibility…';
    fetch(cfg.api + 'referrals/mine', {
      credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce }
    }).then(function (response) {
      if (!response.ok) return response.json().catch(function () { return {}; }).then(function (problem) {
        throw new Error(problem.message || 'Your referral link is not available yet.');
      });
      return response.json();
    }).then(function (data) {
      if (!data || !data.code || !data.share_url) throw new Error('Your personal referral link is not available.');
      box.textContent = '';
      var code = document.createElement('p');
      var b = document.createElement('strong');
      b.textContent = 'Your referral code: ' + data.code;
      code.appendChild(b);
      var summary = data.summary || {};
      var progress = document.createElement('p');
      progress.className = 'hvx-sec-sub';
      progress.textContent = 'Pending: ' + Number(summary.pending || 0) +
        ' · Qualified: ' + Number(summary.qualified || 0) +
        ' · Needs review: ' + Number(summary.review || 0);
      var actions = document.createElement('div');
      actions.className = 'hvx-actions';
      var share = document.createElement('button');
      share.type = 'button'; share.className = 'hvx-btn hvx-btn--accent';
      share.setAttribute('data-hvx-action', 'share');
      share.setAttribute('data-title', 'Refer & Reward');
      share.setAttribute('data-text', 'Book with my referral link: ' + data.share_url);
      share.setAttribute('data-url', data.share_url);
      share.textContent = 'Share my referral link';
      var copy = document.createElement('button');
      copy.type = 'button'; copy.className = 'hvx-btn hvx-btn--ghost';
      copy.setAttribute('data-hvx-action', 'copy-link');
      copy.setAttribute('data-url', data.share_url);
      copy.textContent = 'Copy link';
      var wa = document.createElement('a');
      wa.className = 'hvx-btn hvx-btn--ghost'; wa.textContent = 'WhatsApp';
      wa.href = 'https://wa.me/?text=' + encodeURIComponent('Book with my referral link: ' + data.share_url);
      wa.target = '_blank'; wa.rel = 'noopener noreferrer';
      actions.appendChild(share); actions.appendChild(wa); actions.appendChild(copy);
      box.appendChild(code); box.appendChild(progress); box.appendChild(actions);
    }).catch(function (e) {
      box.textContent = '';
      var message = document.createElement('p');
      message.className = 'hvx-sec-sub';
      message.textContent = e.message || 'Your referral link is unavailable.';
      var rewardsLink = document.createElement('a');
      rewardsLink.className = 'hvx-btn hvx-btn--ghost';
      rewardsLink.textContent = 'View my rewards';
      rewardsLink.href = $('[data-hvx-side-points]')?.getAttribute('href') || window.location.href;
      box.appendChild(message); box.appendChild(rewardsLink);
    });
  }

  // Personal referral codes must be fetched after authentication, never placed
  // in cacheable storefront HTML or shared with an unverified visitor.
  function myReferral() {
    var box = $('[data-hvx-myreferral]');
    if (!box || !cfg.nonce || !cfg.api || !window.fetch) return;
    fetch(cfg.api + 'referrals/mine', { credentials: 'same-origin',
      headers: { 'X-WP-Nonce': cfg.nonce } })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) {
        if (!data || !data.code || !data.share_url) return;
        var summary = data.summary || {};
        box.textContent = '';
        var section = document.createElement('section');
        section.className = 'hvx-panel';
        var heading = document.createElement('h2');
        heading.className = 'hvx-h2';
        heading.textContent = 'Refer & Reward';
        var explanation = document.createElement('p');
        explanation.textContent = 'Share your link. After your friend completes and pays for their first eligible service, you can earn referral points.';
        var code = document.createElement('p');
        code.textContent = 'Your referral code: ' + data.code;
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'hvx-btn hvx-btn--accent';
        button.textContent = 'Copy my referral link';
        button.setAttribute('data-hvx-action', 'copy-link');
        button.setAttribute('data-url', data.share_url);
        var progress = document.createElement('p');
        progress.textContent = 'Pending: ' + Number(summary.pending || 0) +
          ' · Qualified: ' + Number(summary.qualified || 0) +
          ' · Needs review: ' + Number(summary.review || 0);
        section.appendChild(heading);
        section.appendChild(explanation);
        section.appendChild(code);
        section.appendChild(button);
        section.appendChild(progress);
        box.appendChild(section);
        box.hidden = false;
      }).catch(function () {});
  }
  myReferral();
})();
