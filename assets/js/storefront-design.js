/* HVACB storefront design layer: rewards slider, option sheet fix, "All" tab, subscription search. Plain JS. */
(function () {
  'use strict';
  var root = document.getElementById('hvx-root');
  if (!root) return;
  function $(s, c) { return (c || document).querySelector(s); }
  function $$(s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); }

  /* Option sheet: while open, lift it out of the card to the page level so a hover transform or blur on the card can no longer move it (the flicker). */
  var scrim = document.getElementById('hvx-scrim');
  if (scrim && window.MutationObserver) {
    var homes = new WeakMap();
    var watch = function (pk) {
      new MutationObserver(function () {
        if (!pk.hidden) {
          if (!homes.has(pk) && scrim.parentNode && pk.parentNode !== scrim.parentNode) {
            homes.set(pk, { p: pk.parentNode, n: pk.nextSibling });
            scrim.parentNode.appendChild(pk);
          }
        } else if (homes.has(pk)) {
          var h = homes.get(pk);
          homes.delete(pk);
          if (h.p) h.p.insertBefore(pk, h.n && h.n.parentNode === h.p ? h.n : null);
        }
      }).observe(pk, { attributes: true, attributeFilter: ['hidden'] });
    };
    $$('.hvx-picker').forEach(watch);
  }

  /* Rewards slider */
  var rw = $('[data-hvx-rw]');
  if (rw) {
    var go = function (delta, to) {
      var bodies = $$('[data-hvx-slidebody]', rw), pips = $$('[data-hvx-slide]', rw), cur = 0;
      if (!bodies.length) return;
      bodies.forEach(function (b, i) { if (b.classList.contains('is-on')) cur = i; });
      var next = typeof to === 'number' ? to : (cur + delta + bodies.length) % bodies.length;
      bodies.forEach(function (b, i) { b.classList.toggle('is-on', i === next); b.setAttribute('aria-hidden', i === next ? 'false' : 'true'); });
      pips.forEach(function (p, i) { p.classList.toggle('is-on', i === next); p.setAttribute('aria-selected', i === next ? 'true' : 'false'); });
    };
    rw.addEventListener('click', function (e) {
      var pip = e.target.closest('[data-hvx-slide]');
      if (pip) { go(0, parseInt(pip.getAttribute('data-hvx-slide'), 10) || 0); return; }
      var a = e.target.closest('[data-hvx-action]');
      if (!a) return;
      var act = a.getAttribute('data-hvx-action');
      if (act === 'slide-next') go(1); else if (act === 'slide-prev') go(-1);
    });
    var x0 = null;
    rw.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; }, { passive: true });
    rw.addEventListener('touchend', function (e) {
      if (x0 === null) return;
      var dx = e.changedTouches[0].clientX - x0; x0 = null;
      if (Math.abs(dx) > 40) go(dx < 0 ? 1 : -1);
    }, { passive: true });
  }

  /* "All" stays in All Services and lists every category */
  root.addEventListener('click', function (e) {
    var c = e.target.closest && e.target.closest('[data-hvx-cat="all"]');
    if (!c) return;
    setTimeout(function () {
      var b = $('[data-hvx-action="browse-cats"]');
      if (b) b.click();
      $$('.hvx-block').forEach(function (blk) { blk.classList.add('is-expanded'); });
      var sv = $('.hvx-services');
      if (sv && sv.scrollIntoView) sv.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, 0);
  });

  /* Subscriptions take part in search */
  var search = document.getElementById('hvx-search');
  if (search) search.addEventListener('input', function () {
    var q = search.value.trim().toLowerCase(), sec = document.getElementById('hvx-subs');
    if (!sec) return;
    var hits = 0;
    $$('.hvx-sub', sec).forEach(function (c) {
      var t = (($('.hvx-sub-t', c) || {}).textContent || '').toLowerCase();
      var hit = !q || t.indexOf(q) !== -1;
      c.hidden = !hit;
      if (hit) hits++;
    });
    if (q) {
      sec.hidden = hits === 0;
      if (hits) { var none = document.getElementById('hvx-noresult'); if (none) none.hidden = true; }
    }
  });

  /* ---------- Phones and tablets: carousels with dots, pages of four per category, sticky-bar offset ---------- */
  var mqP = window.matchMedia ? window.matchMedia('(max-width:700px)') : { matches: false };
  var mqT = window.matchMedia ? window.matchMedia('(max-width:1180px)') : { matches: false };
  var rowsAll = ['.hvx-sp-grid', '.hvx-fp-col', '.hvx-rail--combos', '.hvx-pc-grid', '.hvx-sub-grid'];
  var rowsTab = ['.hvx-rail--combos', '.hvx-pc-grid'];
  function mode() { return mqP.matches ? 'phone' : (mqT.matches ? 'tab' : 'desk'); }

  function dropDots(box) {
    var old = box.nextElementSibling;
    if (old && old.classList.contains('hvx-car-dots')) old.parentNode.removeChild(old);
  }

  function dotsFor(box, n, target) {
    dropDots(box);
    if (n < 2) return;
    var d = document.createElement('div');
    d.className = 'hvx-car-dots';
    d.setAttribute('aria-hidden', 'true');
    for (var i = 0; i < n; i++) d.appendChild(document.createElement('i'));
    box.parentNode.insertBefore(d, box.nextSibling);
    var dots = $$('i', d);
    function mark() {
      var max = box.scrollWidth - box.clientWidth, idx = 0;
      if (max > 4) idx = Math.round(box.scrollLeft / max * (n - 1));
      dots.forEach(function (x, k) { x.classList.toggle('is-on', k === idx); });
    }
    if (box._hvxMark) box.removeEventListener('scroll', box._hvxMark);
    box._hvxMark = mark;
    box.addEventListener('scroll', mark, { passive: true });
    dots.forEach(function (x, k) {
      x.addEventListener('click', function () {
        var t = target(k);
        if (t) box.scrollTo({ left: Math.max(0, t.offsetLeft - (parseFloat(window.getComputedStyle(box).paddingLeft) || 0)), behavior: 'smooth' });
      });
    });
    mark();
  }

  function visible(el) { return !el.hasAttribute('data-hvx-hide') && !el.hidden; }

  /* pages of four: 2 columns by 2 rows on phones and narrow tablets, 4 across on wide ones */
  function layoutPages(grid) {
    var m = mode();
    var w = (grid.parentNode && grid.parentNode.clientWidth) || 0;
    var cols = m === 'phone' ? 2 : (w >= 820 ? 4 : 2);
    var per = 4;
    var all = $$(':scope > .hvx-svc', grid);
    var items = all.filter(visible);
    all.forEach(function (c) { c.style.gridColumn = ''; c.style.gridRow = ''; c.removeAttribute('data-hvx-snap'); });
    items.forEach(function (c, i) {
      var page = Math.floor(i / per), k = i % per;
      c.style.gridColumn = String(page * cols + (k % cols) + 1);
      c.style.gridRow = String(Math.floor(k / cols) + 1);
      if (k % cols === 0) c.setAttribute('data-hvx-snap', '1');
    });
    var oneRow = cols === 4 || items.length <= cols;
    grid.style.setProperty('--pg-cols', String(cols));
    grid.style.setProperty('--pg-rows', oneRow ? '1' : '2');
    grid.classList.toggle('hvx-pg1', oneRow);
    dotsFor(grid, Math.ceil(items.length / per), function (k) { return items[k * per]; });
  }

  function clearPages(grid) {
    grid.classList.remove('hvx-pg', 'hvx-pg1');
    grid.style.removeProperty('--pg-cols');
    grid.style.removeProperty('--pg-rows');
    $$(':scope > .hvx-svc', grid).forEach(function (c) { c.style.gridColumn = ''; c.style.gridRow = ''; c.removeAttribute('data-hvx-snap'); });
    dropDots(grid);
  }

  function setup() {
    var m = mode();
    rowsAll.forEach(function (sel) {
      var on = m === 'phone' || (m === 'tab' && rowsTab.indexOf(sel) !== -1);
      $$(sel).forEach(function (box) {
        if (on) {
          box.classList.add('hvx-car');
          var kids = Array.prototype.slice.call(box.children).filter(function (c) { return c.tagName === 'ARTICLE'; });
          dotsFor(box, kids.length, function (k) { return kids[k]; });
        } else {
          box.classList.remove('hvx-car');
          dropDots(box);
        }
      });
    });
    $$('.hvx-block .hvx-grid').forEach(function (grid) {
      if (m !== 'desk') { grid.classList.add('hvx-pg'); layoutPages(grid); }
      else clearPages(grid);
    });
    stick();
    railState();
  }

  /* the category bar sticks to the top; jump targets stop just below it */
  function stick() {
    var bar = $('.hvx-railbar');
    if (!bar) return;
    var cs = window.getComputedStyle(bar), h = 0;
    if (cs.position === 'sticky' || cs.position === 'fixed') h = bar.offsetHeight + (parseFloat(cs.top) || 0);
    root.style.setProperty('--hvx-stick', h + 'px');
  }

  /* one-line category bar: arrows appear only when there is more to see */
  var rbar = $('.hvx-railbar'), rchips = rbar && $('.hvx-rail-chips', rbar);
  function railState() {
    if (!rbar || !rchips) return;
    var max = rchips.scrollWidth - rchips.clientWidth;
    rbar.classList.toggle('has-prev', rchips.scrollLeft > 4);
    rbar.classList.toggle('has-next', max > 4 && rchips.scrollLeft < max - 4);
  }
  if (rbar && rchips) {
    ['prev', 'next'].forEach(function (dir) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'hvx-rail-nav hvx-rail-nav--' + dir;
      b.setAttribute('aria-label', dir === 'prev' ? 'Previous categories' : 'More categories');
      b.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + (dir === 'prev' ? 'M15 5l-7 7 7 7' : 'M9 5l7 7-7 7') + '"/></svg>';
      b.addEventListener('click', function () {
        rchips.scrollBy({ left: (dir === 'prev' ? -1 : 1) * Math.max(160, rchips.clientWidth * 0.7), behavior: 'smooth' });
      });
      rbar.appendChild(b);
    });
    rchips.addEventListener('scroll', railState, { passive: true });
    if (window.ResizeObserver) new ResizeObserver(railState).observe(rchips);
  }

  /* bring the chosen chip to the middle of the bar without moving the page */
  function centerChip(chip) {
    if (!rchips || !chip) return;
    var left = chip.offsetLeft - (rchips.clientWidth - chip.offsetWidth) / 2;
    rchips.scrollTo({ left: Math.max(0, left), behavior: 'smooth' });
  }

  setup();
  if (mqP.addEventListener) { mqP.addEventListener('change', setup); mqT.addEventListener('change', setup); }
  else if (mqP.addListener) { mqP.addListener(setup); mqT.addListener(setup); }
  var rz = null;
  window.addEventListener('resize', function () { stick(); railState(); clearTimeout(rz); rz = setTimeout(setup, 150); });
  window.addEventListener('load', function () { setup(); });

  /* keep the pages right after a search or a category change, and show the picked chip */
  function relayout() { setTimeout(function () { if (mode() !== 'desk') $$('.hvx-block .hvx-grid.hvx-pg').forEach(layoutPages); stick(); railState(); }, 30); }
  var s2 = document.getElementById('hvx-search');
  if (s2) s2.addEventListener('input', relayout);
  root.addEventListener('click', function (e) {
    var c = e.target.closest && e.target.closest('[data-hvx-cat]');
    if (!c) return;
    relayout();
    setTimeout(function () { centerChip($('.hvx-rail-chips [data-hvx-cat="' + c.getAttribute('data-hvx-cat') + '"]')); }, 40);
  });
})();
