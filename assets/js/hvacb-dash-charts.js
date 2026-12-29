/* Tiny dependency-free chart helpers (inline SVG): no chart library, small file, accessible text fallbacks. */
(function (global) {
  'use strict';
  var HC = { reg: {} };
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  HC.esc = esc;

  function nice(max, ticks) {
    if (max <= 0) return { max: 1, step: 0.25 };
    var raw = max / ticks, mag = Math.pow(10, Math.floor(Math.log10(raw))), n = raw / mag;
    var step = (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * mag;
    return { max: Math.ceil(max / step) * step, step: step };
  }

  function frame(cfg) {
    var W = 640, H = cfg.h || 230, L = 46, Rr = 12, T = 12, B = 26;
    var all = [];
    cfg.series.forEach(function (s) { s.vals.forEach(function (v) { if (v !== null && v !== undefined) all.push(v); }); });
    var nz = nice(Math.max.apply(null, all.concat([0])), 4);
    return { W: W, H: H, L: L, R: Rr, T: T, B: B, pw: W - L - Rr, ph: H - T - B, ymax: nz.max, step: nz.step };
  }

  function axes(f, cfg) {
    var g = '<g class="grid">', t = '<g class="axis">';
    for (var v = 0; v <= f.ymax + 1e-9; v += f.step) {
      var y = f.T + f.ph - (v / f.ymax) * f.ph;
      g += '<line x1="' + f.L + '" x2="' + (f.W - f.R) + '" y1="' + y + '" y2="' + y + '"/>';
      t += '<text x="' + (f.L - 6) + '" y="' + (y + 3.5) + '" text-anchor="end">' + esc((cfg.axisFmt || cfg.fmt)(v)) + '</text>';
    }
    var n = cfg.labels.length, want = Math.min(n, 6), last = -1;
    for (var k = 0; k < want; k++) {
      var i = want === 1 ? 0 : Math.round(k * (n - 1) / (want - 1));
      if (i === last) continue; last = i;
      var x = cfg.cols ? f.L + (i + 0.5) * (f.pw / n) : f.L + (n === 1 ? f.pw / 2 : i * f.pw / (n - 1));
      t += '<text x="' + x + '" y="' + (f.H - 7) + '" text-anchor="' + (k === 0 && !cfg.cols ? 'start' : k === want - 1 && !cfg.cols ? 'end' : 'middle') + '">' + esc(cfg.labels[i]) + '</text>';
    }
    return g + '</g>' + t + '</g>';
  }

  function wrap(id, cfg, svg) {
    HC.reg[id] = cfg;
    return '<div class="chart" id="' + id + '" data-ch="1">' + svg + '<div class="ctt"></div></div>';
  }

  HC.cols = function (id, cfg) {
    cfg.cols = true; var f = frame(cfg), n = cfg.labels.length, k = cfg.series.length;
    cfg._f = f; cfg._kind = 'cols';
    var slot = f.pw / n, gap = Math.min(10, slot * 0.25), bw = Math.max(1.5, (slot - gap) / k);
    var Y = function (v) { return f.T + f.ph - (v / f.ymax) * f.ph; };
    var svg = '<svg viewBox="0 0 ' + f.W + ' ' + f.H + '" role="img" aria-label="' + esc(cfg.aria || 'Column chart') + '">' + axes(f, cfg);
    for (var i = 0; i < n; i++) {
      var x0 = f.L + i * slot + gap / 2;
      cfg.series.forEach(function (s, si) {
        var v = s.vals[i] || 0, y = Y(v);
        svg += '<rect x="' + (x0 + si * bw).toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + Math.max(1, bw - 1).toFixed(1) + '" height="' + Math.max(0, f.T + f.ph - y).toFixed(1) + '" fill="' + (s.colors ? s.colors[i] : s.color) + '" rx="2"/>';
      });
    }
    svg += '<rect class="hl" x="0" y="' + f.T + '" width="' + slot.toFixed(1) + '" height="' + f.ph + '" fill="#0F172A" opacity="0.06" style="display:none"/></svg>';
    return wrap(id, cfg, svg);
  };

  HC.spark = function (vals, color) {
    if (!vals || vals.length < 2) return '<svg class="spark" viewBox="0 0 100 30" aria-hidden="true"></svg>';
    var clean = vals.map(function (v) { return v === null || v === undefined ? 0 : v; });
    var mx = Math.max.apply(null, clean), mn = Math.min.apply(null, clean), r = (mx - mn) || 1;
    var pts = clean.map(function (v, i) { return [i * 100 / (clean.length - 1), 27 - ((v - mn) / r) * 24]; });
    var d = pts.map(function (p, i) { return (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1); }).join(' ');
    return '<svg class="spark" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true"><path d="' + d + ' L100 30 L0 30 Z" fill="' + color + '" opacity="0.12"/><path d="' + d + '" fill="none" stroke="' + color + '" stroke-width="1.8" vector-effect="non-scaling-stroke" stroke-linejoin="round"/></svg>';
  };

  /* drillKey === null: a plain, non-clickable legend */
  HC.donut = function (items, center, drillKey) {
    var tot = items.reduce(function (a, i) { return a + i.v; }, 0), R = 52, C = 2 * Math.PI * R, off = 0;
    var svg = '<svg viewBox="0 0 150 150" role="img" aria-label="' + esc(center.aria || 'Breakdown') + '"><g transform="rotate(-90 75 75)"><circle cx="75" cy="75" r="' + R + '" fill="none" stroke="#EEF1F5" stroke-width="20"/>';
    if (tot > 0) items.forEach(function (it) {
      var len = (it.v / tot) * C;
      svg += '<circle cx="75" cy="75" r="' + R + '" fill="none" stroke="' + it.color + '" stroke-width="20" stroke-dasharray="' + Math.max(0, len - 1.5).toFixed(2) + ' ' + (C - Math.max(0, len - 1.5)).toFixed(2) + '" stroke-dashoffset="' + (-off).toFixed(2) + '"><title>' + esc(it.label + ': ' + it.v) + '</title></circle>';
      off += len;
    });
    svg += '</g><text x="75" y="75" text-anchor="middle" font-size="22" font-weight="650" fill="#0F172A">' + esc(center.big) + '</text><text x="75" y="93" text-anchor="middle" font-size="10.5" fill="#64748B">' + esc(center.small) + '</text></svg>';
    var lg = '<div class="lg">' + items.map(function (it) {
      var p = tot ? Math.round(it.v / tot * 100) : 0;
      return '<div><span><i style="background:' + it.color + '"></i>' + esc(it.label) + '</span><b>' + esc(it.fv || String(it.v)) + ' <span style="color:#94A3B8;font-weight:400">' + p + '%</span></b></div>';
    }).join('') + '</div>';
    return '<div class="donutw">' + svg + lg + '</div>';
  };

  /* items: label, v, color, fv (text shown), href (optional link to an existing page) */
  HC.hbars = function (items, fmt) {
    var mx = Math.max.apply(null, items.map(function (i) { return i.v; }).concat([1]));
    return '<div class="hb">' + items.map(function (it) {
      var tag = it.href ? 'a' : 'div';
      return '<' + tag + ' class="it"' + (it.href ? ' href="' + esc(it.href) + '" style="text-decoration:none;color:inherit"' : '') + '><span class="nm" title="' + esc(it.label) + '">' + esc(it.label) + '</span><span class="tr"><i style="width:' + Math.round(it.v / mx * 100) + '%' + (it.color ? ';background:' + it.color : '') + '"></i></span><span class="vl">' + esc(it.fv || fmt(it.v)) + '</span></' + tag + '>';
    }).join('') + '</div>';
  };

  /* hover and touch behaviour for column charts */
  HC.bind = function (root) {
    (root || document).querySelectorAll('.chart[data-ch]').forEach(function (el) {
      var cfg = HC.reg[el.id]; if (!cfg || el._b) return; el._b = 1;
      var svg = el.querySelector('svg'), tt = el.querySelector('.ctt'), hl = svg.querySelector('.hl'), f = cfg._f, n = cfg.labels.length;
      function show(ev) {
        var r = svg.getBoundingClientRect(); if (!r.width) return;
        var px = (ev.clientX - r.left) / r.width * f.W;
        var i = Math.max(0, Math.min(n - 1, Math.floor((px - f.L) / (f.pw / n))));
        var cx = f.L + i * (f.pw / n);
        hl.setAttribute('x', cx); hl.style.display = '';
        var rows = cfg.series.map(function (s) {
          var v = s.vals[i];
          return '<div><span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:' + (s.colors ? s.colors[i] : s.color) + ';margin-right:6px"></span>' + esc(s.name) + ': ' + (v === null || v === undefined ? 'no data' : esc(cfg.fmt(v))) + '</div>';
        }).join('');
        var rg = cfg.ranges && cfg.ranges[i] ? cfg.ranges[i] : cfg.labels[i];
        tt.innerHTML = '<b>' + esc(rg) + '</b>' + rows; tt.style.display = 'block';
        var w = el.getBoundingClientRect().width, x = (cx / f.W) * w + 12;
        if (x + tt.offsetWidth > w) x = (cx / f.W) * w - tt.offsetWidth - 12;
        tt.style.left = Math.max(0, x) + 'px'; tt.style.top = '4px';
      }
      function hide() { tt.style.display = 'none'; if (hl) hl.style.display = 'none'; }
      svg.addEventListener('pointermove', show); svg.addEventListener('pointerdown', show);
      svg.addEventListener('pointerleave', hide);
    });
  };

  global.HC = HC;
})(typeof window !== 'undefined' ? window : globalThis);
