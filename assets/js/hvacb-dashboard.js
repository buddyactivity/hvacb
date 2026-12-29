/* HVACB Owner Dashboard. Reads hvacb/v1/dashboard and draws the sections. Plain JavaScript, no libraries. */
(function () {
  'use strict';
  var CFG = window.HVACB_DASH || {};
  var C = window.HC;
  if (!CFG.rest || !C) { return; }
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var esc = C.esc;
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var MONL = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  var PRESETS = [['today', 'Today'], ['yesterday', 'Yesterday'], ['l7', 'Last 7 days'], ['l30', 'Last 30 days'], ['thisMonth', 'This month'], ['lastMonth', 'Last month'], ['l3m', 'Last 3 months'], ['l6m', 'Last 6 months'], ['thisYear', 'This year'], ['lastYear', 'Last year'], ['ytd', 'Year to date'], ['all', 'All time']];
  var CMPS = [['prev', 'Previous period'], ['month', 'Previous month'], ['yoy', 'Same period last year'], ['custom', 'Custom dates'], ['none', 'No comparison']];
  var COL = { overview: '#2563EB', bookings: '#4F8FA8', payments: '#059669' };
  var SECS = [['overview', 'Business Overview'], ['bookings', 'Bookings & Service Performance'], ['payments', 'Orders & Payments'], ['rewards', 'Rewards & Customer Loyalty'], ['insights', 'Business Insights']];
  var L = CFG.links || {};

  var S = { preset: 'l30', month: 0, year: 0, yearOnly: 0, from: '', to: '', cmp: 'prev', cs: '', ce: '', gran: 'auto', collapsed: {}, open: {}, data: null, loading: true, error: '' };
  try { var sv = JSON.parse(localStorage.getItem('hvacb-dash-collapsed') || '{}'); if (sv && typeof sv === 'object') { S.collapsed = sv; } } catch (e) {}
  function save() { try { localStorage.setItem('hvacb-dash-collapsed', JSON.stringify(S.collapsed)); } catch (e) {} }

  /* ---------- formatting ---------- */
  var SYM = { INR: '₹', USD: '$', EUR: '€', GBP: '£' };
  function cur() { return (S.data && S.data.currency) || CFG.currency || 'INR'; }
  function sym() { var c = cur(); return SYM[c] || (c + ' '); }
  function grp(n) {
    var s = String(Math.abs(Math.round(n)));
    if (cur() === 'INR') { return s.length > 3 ? s.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + s.slice(-3) : s; }
    return s.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function money(minor) { if (minor === null || minor === undefined) { return '—'; } var v = minor / 100; return (v < 0 ? '-' : '') + sym() + grp(v); }
  function moneyC(minor) {
    if (minor === null || minor === undefined) { return '—'; }
    var v = Math.abs(minor / 100), sg = minor < 0 ? '-' : '', y = sym();
    if (cur() === 'INR') {
      if (v >= 1e7) { return sg + y + (v / 1e7).toFixed(2).replace(/\.?0+$/, '') + 'Cr'; }
      if (v >= 1e5) { return sg + y + (v / 1e5).toFixed(1).replace(/\.0$/, '') + 'L'; }
    } else if (v >= 1e6) { return sg + y + (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M'; }
    if (v >= 1e3) { return sg + y + (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'K'; }
    return sg + y + Math.round(v);
  }
  function num(n) { return n === null || n === undefined ? '—' : String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function pct(n, d) { return n === null ? '—' : (d ? n.toFixed(d) : Math.round(n)) + '%'; }
  function ratio(a, b) { return b > 0 ? a / b * 100 : null; }
  function pd(s) { var p = s.split('-'); return new Date(Date.UTC(+p[0], +p[1] - 1, +p[2])); }
  function fd(s, y) { var d = pd(s); return d.getUTCDate() + ' ' + MON[d.getUTCMonth()] + (y ? ' ' + d.getUTCFullYear() : ''); }
  function fr(s, e) {
    if (s === e) { return fd(s, true); }
    return s.slice(0, 4) === e.slice(0, 4) ? fd(s) + ' to ' + fd(e, true) : fd(s, true) + ' to ' + fd(e, true);
  }

  /* ---------- change indicator: arrow = direction, colour = good or bad ---------- */
  function delta(now, prev, kind, good) {
    if (prev === null || prev === undefined || now === null || now === undefined) { return { cls: 'na', txt: 'No comparison', arrow: '' }; }
    var d;
    if (kind === 'pts') {
      d = now - prev;
      if (Math.abs(d) < 0.5) { return { cls: 'flat', txt: 'No change', arrow: '' }; }
      return { cls: good === 'neutral' ? 'flat' : ((d > 0) === (good !== 'down') ? 'good' : 'bad'), txt: Math.abs(d).toFixed(1) + ' pts', arrow: d > 0 ? '▲' : '▼' };
    }
    if (prev === 0) { return now > 0 ? { cls: 'na', txt: 'New', arrow: '' } : { cls: 'na', txt: 'No data', arrow: '' }; }
    var p = (now - prev) / prev * 100;
    if (Math.abs(p) < 1) { return { cls: 'flat', txt: 'No change', arrow: '' }; }
    return { cls: good === 'neutral' ? 'flat' : ((p > 0) === (good !== 'down') ? 'good' : 'bad'), txt: Math.abs(p).toFixed(Math.abs(p) < 10 ? 1 : 0) + '%', arrow: p > 0 ? '▲' : '▼' };
  }
  function dl(d) { return '<span class="dl ' + d.cls + '">' + (d.arrow ? d.arrow + ' ' : '') + esc(d.txt) + '</span>'; }

  /* ---------- building blocks ---------- */
  var CHEV = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>';
  function tip(t) { return '<button type="button" class="tip" aria-label="' + esc(t) + '">i<span class="tt" role="tooltip">' + esc(t) + '</span></button>'; }
  function badge(live) { return live ? '<span class="live">Live now</span>' : '<span class="hist">Follows date range</span>'; }
  function empty(t, s) { return '<div class="empty"><b>' + esc(t) + '</b>' + esc(s) + '</div>'; }
  function more(id, title, body) { var o = S.open[id]; return '<div class="more-d" data-open="' + (o ? 'true' : 'false') + '" data-id="' + id + '"><button type="button" class="mh" aria-expanded="' + (o ? 'true' : 'false') + '"><span>' + esc(title) + '<span class="s">Level 2</span></span>' + CHEV + '</button><div class="mb">' + body + '</div></div>'; }
  function link(label, url) { return url ? '<a href="' + esc(url) + '" class="more">' + esc(label) + ' →</a>' : ''; }
  function table(id, cols, rows) {
    return '<div class="tw"><table id="' + id + '"><thead><tr>' + cols.map(function (c) { return '<th class="' + (c.n ? 'n' : '') + '">' + esc(c.h) + '</th>'; }).join('') + '</tr></thead><tbody>' + rows.map(function (r) { return '<tr>' + r.map(function (c, i) { return '<td class="' + (cols[i].n ? 'n' : '') + '">' + c + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table></div><div class="row"><button type="button" class="btn sm" data-csv="' + id + '">Download CSV</button><span class="note">Saves exactly what is shown</span></div>';
  }

  /* One number, with its change against the comparison period. o: l label, v shown value, now, prev, kind, good, spark, tip, live, na */
  function kpi(o, X) {
    var v, d = '', sp = '';
    if (o.live) { v = o.v; d = '<span class="note">Right now, not filtered</span>'; }
    else if (!X.now) { v = '—'; d = '<span class="note">No data for this period</span>'; }
    else if (o.na) { v = '—'; d = '<span class="note">' + esc(o.na) + '</span>'; }
    else {
      v = o.v;
      if (X.compare) {
        d = X.prev && o.prev !== undefined ? dl(delta(o.now, o.prev, o.kind, o.good)) + '<span class="note">vs ' + esc(X.compare.name) + '</span>' : '<span class="dl na">No comparison data</span>';
      }
      if (o.spark && o.spark.length > 1) { sp = C.spark(o.spark, o.color || 'var(--acc)'); }
    }
    return '<div class="card kpi"><div class="l"><span>' + esc(o.l) + '</span>' + (o.tip ? tip(o.tip) : '') + '</div><div class="v">' + v + '</div><div class="d">' + d + '</div>' + sp + '</div>';
  }
  function labelFor(b, gran) {
    var a = String(b).split('|')[0];
    if (gran === 'month') { return MON[pd(a).getUTCMonth()] + ' ' + a.slice(2, 4); }
    if (gran === 'year') { return a.slice(0, 4); }
    return fd(a);
  }
  function rangeText(r) { var p = String(r).split('|'); return p.length > 1 ? fr(p[0], p[1]) : fr(p[0], p[0]); }
  function ser(X, key) { return X.series ? X.series[key] : []; }

  /* ---------- sections ---------- */
  function secOverview(X) {
    var n = X.now || {}, pv = X.prev, s = X.series;
    var comp = n.bookings ? ratio(n.completed, n.bookings) : null, pcomp = pv && pv.bookings ? ratio(pv.completed, pv.bookings) : null;
    var ret = n.with_email ? ratio(n.returning, n.with_email) : null, pret = pv && pv.with_email ? ratio(pv.returning, pv.with_email) : null;
    var net = n.collected === null || n.collected === undefined ? null : n.collected - n.refunded, pnet = pv && pv.collected !== null ? pv.collected - pv.refunded : null;
    var k = [
      { l: 'Bookings', v: num(n.bookings), now: n.bookings, prev: pv && pv.bookings, spark: s && s.bookings, tip: 'Bookings made in the period. Cancelled, declined, refunded, test and enquiry bookings are left out.' },
      { l: 'Billed value', v: moneyC(n.billed), now: n.billed, prev: pv && pv.billed, spark: s && s.billed, tip: 'Value of the bookings made in the period, before any refund.' },
      { l: 'Money received', v: moneyC(net), now: net, prev: pnet, na: net === null ? 'Payment data not available' : null, spark: s && s.collected, tip: 'Payments received in the period (by payment date) minus refunds (by refund date).' },
      { l: 'Customers', v: num(n.customers), now: n.customers, prev: pv && pv.customers, tip: 'Different customers in the period. Each is counted once, never added up across days.' },
      { l: 'Return rate', v: pct(ret, 1), now: ret, prev: pret, kind: 'pts', na: ret === null ? 'No bookings with an email' : null, tip: 'Share of bookings from customers who had booked before. Your history starts ' + (X.data_start ? fd(X.data_start, true) : 'with your first booking') + ', so early figures read low.' },
      { l: 'Completed jobs', v: pct(comp, 1), now: comp, prev: pcomp, kind: 'pts', na: comp === null ? 'No bookings' : null, tip: 'Share of the bookings made in the period that are completed.' }
    ];
    var ch = '';
    if (!X.now || !n.bookings) { ch = empty('No bookings in this period', 'Pick a wider date range to see the money received.'); }
    else if (net === null) { ch = empty('Payment data is not available', 'The payments table could not be read.'); }
    else {
      var cur_ = ser(X, 'collected'), hasP = !!(X.prev_series && X.prev), pr = hasP ? X.prev_series.collected : [];
      var unit = X.gran;
      var colors = cur_.map(function (v, i) { return hasP && pr[i] !== undefined && pr[i] !== null ? (v >= pr[i] ? '#16A34A' : '#F59E0B') : '#16A34A'; });
      var best = 0, low = 0; cur_.forEach(function (v, i) { if (v > cur_[best]) { best = i; } if (v < cur_[low]) { low = i; } });
      var diff = hasP ? net - pnet : 0, say;
      if (!hasP || pnet === null) { say = 'You received <em class="good">' + esc(money(net)) + '</em> in this period.'; }
      else { say = diff >= 0 ? 'You received <em class="good">' + esc(money(net)) + '</em>. That is <b>' + esc(money(diff)) + ' more</b> than the ' + esc(X.compare.name) + '.' : 'You received <em class="bad">' + esc(money(net)) + '</em>. That is <b>' + esc(money(-diff)) + ' less</b> than the ' + esc(X.compare.name) + '.'; }
      ch = '<p class="say">' + say + '</p>' + C.cols('hvx-c-ov', { labels: cur_.map(function (_, i) { return labelFor(s.labels[i], X.gran); }), ranges: s.ranges.map(rangeText), fmt: money, axisFmt: moneyC, aria: 'Money received for each ' + unit, series: [{ name: 'This period', color: '#16A34A', colors: colors, vals: cur_ }].concat(hasP ? [{ name: 'Before', color: '#CBD5E1', vals: cur_.map(function (_, i) { return pr[i] === undefined ? null : pr[i]; }) }] : []) }) +
        '<div class="legend">' + (hasP ? '<span><i class="sq" style="background:#16A34A"></i>More than before</span><span><i class="sq" style="background:#F59E0B"></i>Less than before</span><span><i class="sq" style="background:#CBD5E1"></i>The period before</span>' : '<span><i class="sq" style="background:#16A34A"></i>Money received</span>') + '</div>' +
        '<div class="call"><span>🏆 Best ' + unit + ': <b>' + esc(rangeText(s.ranges[best])) + '</b> · ' + esc(money(cur_[best])) + '</span><span>Slowest ' + unit + ': <b>' + esc(rangeText(s.ranges[low])) + '</b> · ' + esc(money(cur_[low])) + '</span></div>';
    }
    var det = !X.now ? empty('No data for this period', '') : table('hvx-t-ov', [{ h: 'Measure' }, { h: 'This period', n: 1 }, { h: 'Comparison', n: 1 }, { h: 'Change', n: 1 }], [
      ['Bookings', num(n.bookings), pv ? num(pv.bookings) : '—', pv ? dl(delta(n.bookings, pv.bookings, 'rel', 'up')) : '—'],
      ['Billed value', money(n.billed), pv ? money(pv.billed) : '—', pv ? dl(delta(n.billed, pv.billed, 'rel', 'up')) : '—'],
      ['Money received', money(n.collected), pv ? money(pv.collected) : '—', pv && n.collected !== null && pv.collected !== null ? dl(delta(n.collected, pv.collected, 'rel', 'up')) : '—'],
      ['Refunded', money(n.refunded), pv ? money(pv.refunded) : '—', pv && n.refunded !== null && pv.refunded !== null ? dl(delta(n.refunded, pv.refunded, 'rel', 'down')) : '—'],
      ['Average booking', money(n.avg_booking), pv ? money(pv.avg_booking) : '—', pv && pv.avg_booking ? dl(delta(n.avg_booking, pv.avg_booking, 'rel', 'up')) : '—'],
      ['Cancelled', pct(ratio(n.cancelled, n.all_requests), 1), pv ? pct(ratio(pv.cancelled, pv.all_requests), 1) : '—', pv && pv.all_requests && n.all_requests ? dl(delta(ratio(n.cancelled, n.all_requests), ratio(pv.cancelled, pv.all_requests), 'pts', 'down')) : '—']
    ]);
    return '<div class="g-kpi">' + k.map(function (o) { return kpi(o, X); }).join('') + '</div>' +
      '<div class="card"><div class="hd"><h3>Money received</h3><div class="meta">' + badge(false) + '<div class="seg" role="group" aria-label="Chart grouping">' + ['auto', 'day', 'week', 'month', 'year'].map(function (g) { return '<button type="button" data-gran="' + g + '" aria-pressed="' + (S.gran === g) + '">' + (g === 'auto' ? 'Auto' : g[0].toUpperCase() + g.slice(1)) + '</button>'; }).join('') + '</div></div></div>' + ch + '<p class="note" style="margin-top:8px">One bar per ' + X.gran + (S.gran === 'auto' ? ' (picked for you)' : '') + '.</p></div>' + more('ov', 'Full comparison table', det);
  }

  function secBookings(X) {
    var n = X.now || {}, pv = X.prev, lv = X.live;
    var canc = ratio(n.cancelled, n.all_requests), pcanc = pv ? ratio(pv.cancelled, pv.all_requests) : null;
    var ns = ratio(n.no_show, n.bookings), pns = pv ? ratio(pv.no_show, pv.bookings) : null;
    var k = [
      { l: 'Completed', v: num(n.completed), now: n.completed, prev: pv && pv.completed, tip: 'Of the bookings made in the period, how many are completed.' },
      { l: 'Cancelled', v: pct(canc, 1), now: canc, prev: pcanc, kind: 'pts', good: 'down', na: canc === null ? 'No bookings' : null, tip: 'Share of booking requests that were cancelled. Lower is better.' },
      { l: 'No-shows', v: pct(ns, 1), now: ns, prev: pns, kind: 'pts', good: 'down', na: ns === null ? 'No bookings' : null },
      { l: 'Rescheduled', v: num(n.rescheduled), now: n.rescheduled, prev: pv && pv.rescheduled, good: 'neutral', tip: 'Neither good nor bad on its own, so it is shown in grey. Counts bookings moved at least once.' },
      { l: 'Bookings to approve', live: 1, v: num(lv.requests), tip: 'New booking requests waiting for you to accept or decline. Live count, not affected by the date range.' },
      { l: 'Average booking', v: money(n.avg_booking), now: n.avg_booking, prev: pv && pv.avg_booking, na: n.avg_booking === null ? 'No bookings' : null }
    ];
    if (!X.now || !n.bookings) { return '<div class="g-kpi">' + k.map(function (o) { return kpi(o, X); }).join('') + '</div>' + empty('No bookings in this period', 'Nothing to chart yet.'); }
    var fn = [['Booked', n.bookings], ['Confirmed', n.confirmed], ['Completed', n.completed], ['Fully paid', n.paid_done]], FC = ['#7DB8D9', '#7FC8A9', '#A9A2D8', '#E6C07B'];
    var funnel = '<div class="funnel">' + fn.map(function (f, i) { var w = Math.max(8, f[1] / n.bookings * 100); return '<div class="st"><span class="fl">' + f[0] + '</span><div style="flex:1"><div class="fb" style="width:' + w + '%;background:' + FC[i] + ';color:#1E293B">' + num(f[1]) + '</div></div><span class="fr">' + (i && fn[i - 1][1] ? Math.round(f[1] / fn[i - 1][1] * 100) + '% of previous' : '') + '</span></div>'; }).join('') + '</div>';
    var open = Math.max(0, n.bookings - n.completed - n.no_show), tot = n.completed + n.cancelled + n.no_show + open;
    var status = C.donut([{ label: 'Completed', v: n.completed, color: '#5FB894', fv: num(n.completed) }, { label: 'Cancelled', v: n.cancelled, color: '#E48A8A', fv: num(n.cancelled) }, { label: 'No-show', v: n.no_show, color: '#E8C170', fv: num(n.no_show) }, { label: 'Open / upcoming', v: open, color: '#C9D3DD', fv: num(open) }], { big: num(tot), small: 'requests', aria: 'Booking outcomes' }, null);
    var SC = ['#7DB8D9', '#7FC8A9', '#A9A2D8', '#E6C07B', '#E7A0A0', '#9DB4C8'];
    var svc = X.services.length ? C.hbars(X.services.map(function (s, i) { return { label: s.name, v: s.value, color: SC[i % 6], fv: moneyC(s.value) + ' · ' + s.count, href: L.services }; }), moneyC, null) + link('Open Services', L.services) : empty('No services yet', '');
    var DN = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], BL = ['Before 11', '11 to 1', '1 to 3', '3 to 5', 'After 5'], g = X.busy.grid, mx = 0;
    g.forEach(function (r) { r.forEach(function (v) { if (v > mx) { mx = v; } }); });
    var heat = X.busy.total > 0 ? '<div class="heat" style="grid-template-columns:62px repeat(7,1fr)"><span></span>' + DN.map(function (d) { return '<span class="h">' + d + '</span>'; }).join('') + g.map(function (r, i) { return '<span class="rl">' + BL[i] + '</span>' + r.map(function (v, c) { var a = mx ? 0.1 + v / mx * 0.8 : 0.1; return '<span class="c" style="background:rgba(95,170,150,' + a.toFixed(2) + ')" title="' + v + ' bookings">' + v + '</span>'; }).join(''); }).join('') + '</div><p class="note" style="margin-top:8px">Visits by weekday and start time, for appointments in this period.</p>' : empty('No appointment times yet', 'This fills in once bookings in this period have a start time.');
    var team = X.team.length ? table('hvx-t-team', [{ h: 'Team member' }, { h: 'Bookings', n: 1 }, { h: 'Completed', n: 1 }, { h: 'Value', n: 1 }], X.team.map(function (t) { return [esc(t.name), num(t.jobs), num(t.done), money(t.value)]; })) + '<p class="note" style="margin-top:8px">On-time and ratings need new tracking and are not shown.</p>' : empty('No team members', '');
    return '<div class="g-kpi">' + k.map(function (o) { return kpi(o, X); }).join('') + '</div><div class="g21"><div class="card"><div class="hd"><h3>From booking to paid</h3>' + badge(false) + '</div>' + funnel + '</div><div class="card"><div class="hd"><h3>Outcomes</h3></div>' + status + '</div></div>' +
      '<div class="g2"><div class="card"><div class="hd"><h3>Top services by value</h3>' + badge(false) + '</div>' + svc + '</div><div class="card"><div class="hd"><h3>Busiest times</h3></div>' + heat + '</div></div>' + more('bk', 'Team', team);
  }

  var METH = { offline_payment: 'Pay at the visit', upi_manual: 'UPI', bank_transfer: 'Bank transfer', razorpay: 'Card or online' };
  var MC = ['#059669', '#0EA5E9', '#F59E0B', '#94A3B8', '#A78BFA'];
  function secPayments(X) {
    var n = X.now || {}, pv = X.prev, lv = X.live, pay = n.collected !== null && n.collected !== undefined;
    var net = pay ? n.collected - n.refunded : null, pnet = pv && pv.collected !== null ? pv.collected - pv.refunded : null;
    var rate = pay ? ratio(n.collected, n.billed) : null, prate = pv && pv.collected !== null ? ratio(pv.collected, pv.billed) : null;
    var k = [
      { l: 'Collected', v: moneyC(n.collected), now: n.collected, prev: pv && pv.collected, na: pay ? null : 'Payment data not available', tip: 'Payments received, by the date the payment was made.' },
      { l: 'Refunded', v: moneyC(n.refunded), now: n.refunded, prev: pv && pv.refunded, good: 'down', na: pay ? null : 'Payment data not available', tip: 'Refunds, by the date the refund was made.' },
      { l: 'Net collected', v: moneyC(net), now: net, prev: pnet, na: pay ? null : 'Payment data not available' },
      { l: 'Collection rate', v: pct(rate, 1), now: rate, prev: prate, kind: 'pts', na: rate === null ? 'Nothing billed' : null, tip: 'Money collected in the period as a share of the value booked in it. The two use different dates, so a late payment can push this over 100%.' },
      { l: 'Outstanding', live: 1, v: moneyC(lv.owed), tip: 'Live total still owed on confirmed bookings. Not affected by the date range.' },
      { l: 'Failed payments', v: num(n.failed), now: n.failed, prev: pv && pv.failed, good: 'down', na: pay ? null : 'Payment data not available' }
    ];
    var body;
    if (!X.now) { body = empty('No data for this period', ''); }
    else if (!pay) { body = empty('Payment data is not available', 'The payments table could not be read.'); }
    else {
      var cs_ = ser(X, 'collected'), rs = ser(X, 'refunded'), s = X.series;
      var tr = C.cols('hvx-c-pay', { labels: cs_.map(function (_, i) { return labelFor(s.labels[i], X.gran); }), ranges: s.ranges.map(rangeText), fmt: money, axisFmt: moneyC, aria: 'Collected and refunded', series: [{ name: 'Collected', color: COL.payments, vals: cs_ }, { name: 'Refunded', color: '#F87171', vals: rs }] }) + '<div class="legend"><span><i style="background:' + COL.payments + '"></i>Collected</span><span><i style="background:#F87171"></i>Refunded</span></div>';
      var meths = Object.keys(n.methods).map(function (m, i) { return { label: METH[m] || m, v: n.methods[m], color: MC[i % 5], fv: moneyC(n.methods[m]) }; });
      var donut = meths.length ? C.donut(meths, { big: moneyC(n.collected), small: 'collected', aria: 'Payment methods' }, null) : empty('No payments in this period', '');
      body = '<div class="g21"><div class="card"><div class="hd"><h3>Collected and refunded</h3>' + badge(false) + '</div>' + tr + '</div><div class="card"><div class="hd"><h3>How customers paid</h3></div>' + donut + '</div></div>';
    }
    var AL = ['0 to 7 days', '8 to 30 days', '31 to 60 days', 'Over 60 days'], ag = lv.aging, mxn = 1;
    ag.forEach(function (a) { if (a.n > mxn) { mxn = a.n; } });
    var aging = lv.unpaid_n ? C.hbars(ag.map(function (a, i) { return { label: AL[i], v: a.n, color: i === 3 ? '#DC2626' : '#059669', fv: a.n + ' · ' + moneyC(a.v), href: L.unpaid }; }), String, null) + link('Open unpaid bookings', L.unpaid) : empty('Nothing unpaid', 'Confirmed bookings with money still owed appear here.');
    var st = n.states || {};
    var types = X.now ? table('hvx-t-pm', [{ h: 'Payment state' }, { h: 'Bookings', n: 1 }], [['Paid in full', num(st.paid)], ['Part paid', num(st.partial)], ['Not paid yet', num(st.unpaid)], ['Covered by a service plan', num(st.plan)]]) : '';
    return '<div class="g-kpi">' + k.map(function (o) { return kpi(o, X); }).join('') + '</div>' + body + '<div class="card"><div class="hd"><h3>Unpaid, by age</h3>' + badge(true) + '</div>' + aging + '</div>' + (X.now ? more('pm', 'Payment state of bookings', types) : '');
  }

  function attention(lv) {
    var a = [[lv.requests, 'Bookings to approve', 'New requests waiting for you', 'warn', L.requests], [lv.to_check, 'Payments to check', 'Customer says paid; you confirm', lv.to_check ? 'warn' : '', L.payments || L.unpaid], [lv.unpaid_n, 'Unpaid bookings', 'Customer has not paid yet', '', L.unpaid], [lv.over60_n, 'Unpaid 60+ days', 'Owed for over two months', lv.over60_n ? 'bad' : '', L.unpaid], [lv.today_n, 'Today\'s jobs', 'Scheduled for today', '', L.bookings]];
    if (lv.plans_on && lv.plans_ending > 0) { a.push([lv.plans_ending, 'Plans ending soon', 'A chance to renew', 'warn', L.plans]); }
    var AC = [['#D97706', '#FFF4E0'], ['#2563EB', '#EAF1FF'], ['#DB2777', '#FDEBF4'], ['#DC2626', '#FEECEC'], ['#059669', '#E3F7EF'], ['#7C3AED', '#F0EAFE']];
    var AI = ['<path d="M18 8a6 6 0 10-12 0c0 7-3 8-3 8h18s-3-1-3-8M10 21h4"/>', '<rect x="2" y="6" width="20" height="13" rx="2"/><path d="M2 11h20"/>', '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>', '<path d="M12 3l10 18H2L12 3zM12 10v5M12 18v.5"/>', '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>', '<path d="M17 2l4 4-4 4M3 11V9a3 3 0 013-3h15M7 22l-4-4 4-4M21 13v2a3 3 0 01-3 3H3"/>'];
    return '<div class="attn-h"><b>Needs your attention</b><span class="live">Live now</span></div><div class="attn" aria-label="Needs attention now">' + a.map(function (x, i) { var c = AC[i] || AC[0]; return '<a class="at' + (x[0] > 0 ? '' : ' zero') + '" style="--tc:' + c[0] + ';--tb:' + c[1] + '" href="' + esc(x[4] || '#') + '"><span class="ai"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + AI[i] + '</svg></span><span class="am"><b>' + num(x[0]) + '</b><span>' + esc(x[1]) + '</span><small>' + esc(x[2]) + '</small></span><em class="go" aria-hidden="true">→</em></a>'; }).join('') + '</div>';
  }
  function skeleton() { return '<div class="sk"><div class="g-kpi">' + [1, 2, 3, 4, 5, 6].map(function () { return '<div class="card kpi"><div class="l">&nbsp;</div><div class="v">0000</div></div>'; }).join('') + '</div><div class="card" style="height:220px;margin-top:16px"><h3>&nbsp;</h3></div></div>'; }
  function errbox() { return '<div class="errbox" role="alert"><div><b>The figures could not be loaded.</b><br>' + esc(S.error) + '</div><button type="button" class="btn" data-act="retry">Try again</button></div>'; }

  /* ---------- rewards: one verdict card per programme. Counts are exact; "with a reward" against "without" is only ever an estimate. ---------- */
  var VCOL = { good: ['#15803D', '#ECFDF3'], early: ['#B45309', '#FFFBEB'], off: ['#64748B', '#F1F5F9'], none: ['#64748B', '#F1F5F9'] };
  function tri(a) { return '<div class="tri">' + a.map(function (x) { return '<div><b>' + x[0] + '</b><span>' + esc(x[1]) + '</span></div>'; }).join('') + '</div>'; }
  function pcard(o) {
    var c = VCOL[o.v] || VCOL.none;
    return '<div class="card pgm' + (o.v === 'off' ? ' off' : '') + '" style="--vc:' + c[0] + ';--vb:' + c[1] + '"><div class="top2"><h3>' + esc(o.t) + '</h3><span class="vd">' + esc(o.vt) + '</span></div>' +
      (o.big !== undefined ? '<div class="big">' + o.big + '<small>' + esc(o.bigl) + '</small></div>' : '') + (o.tri ? tri(o.tri) : '') + (o.say ? '<p class="say2">' + o.say + '</p>' : '') + (o.bars || '') +
      '<div class="ft"><span>' + (o.note ? esc(o.note) : '') + '</span>' + (o.href ? '<a href="' + esc(o.href) + '">' + esc(o.cta) + ' →</a>' : '') + '</div></div>';
  }
  /* Estimate: bookings made in the period that used the reward, against the others. Needs 5 of each before it says anything. */
  function est(e, what) {
    if (!e || e.with_n === 0) { return { v: 'none', vt: 'No activity', say: 'No bookings made in this period ' + what + '.' }; }
    if (e.with_n < 5 || e.without_n < 5 || e.with_avg === null || e.without_avg === null) { return { v: 'early', vt: 'Too early', say: 'Too early to judge: only <b>' + e.with_n + '</b> booking' + (e.with_n === 1 ? '' : 's') + ' made in this period ' + what + '.' }; }
    var d = e.with_avg - e.without_avg, mx = Math.max(e.with_avg, e.without_avg, 1);
    var bars = '<div class="vs2"><div class="r"><span>With reward</span><span class="tr"><i style="width:' + Math.round(e.with_avg / mx * 100) + '%;background:#7C3AED"></i></span><b>' + moneyC(e.with_avg) + '</b></div><div class="r"><span>Others</span><span class="tr"><i style="width:' + Math.round(e.without_avg / mx * 100) + '%;background:#CBD5E1"></i></span><b>' + moneyC(e.without_avg) + '</b></div></div>';
    return { v: d >= 0 ? 'good' : 'early', vt: d >= 0 ? 'Looks positive' : 'Not lifting orders', say: 'Average order is <b>' + esc(money(Math.abs(d))) + (d >= 0 ? ' higher' : ' lower') + '</b> for bookings that ' + what + '. <span class="tag">Estimate</span> It shows a link, not proof.', bars: bars };
  }
  function secRewards(X) {
    var R = X.rewards;
    if (!X.now || !R) { return empty('No data for this period', 'Rewards appear once there are bookings in the period.'); }
    var P = R.programs || {}, cards = [], e, pt = R.points, bo = R.booster, rf = R.referrals, wb = R.winback, rv = R.reviews;
    if (pt) {
      e = (pt.given === 0 && pt.used === 0) ? { v: 'none', vt: 'No activity', say: 'No points were given or spent in this period.' } : ((pt.est && pt.est.with_n === 0 && pt.uses > 0) ? { v: 'none', vt: 'Points spent', say: 'Points were spent in this period, but not on bookings made in it, so there is nothing to compare yet.' } : est(pt.est, 'spent points'));
      cards.push(pcard({ t: 'Points for completed jobs', v: e.v, vt: e.vt, big: num(pt.given), bigl: 'points given', tri: [[num(pt.jobs), 'jobs rewarded'], [num(pt.uses), 'times spent'], [num(pt.used), 'points spent']], say: e.say, bars: e.bars, note: num(pt.unused_now) + ' points unused right now', href: L.rewards, cta: 'Manage' }));
    }
    if (bo) {
      e = bo.given === 0 ? { v: 'none', vt: 'No activity', say: 'No Order Booster or visit rewards were given in this period.' } : { v: 'none', vt: 'Rewards given', say: 'These rewards start at a set spend, so rewarded bookings are bigger by design. The averages below cannot show that the reward made them bigger.' };
      cards.push(pcard({ t: 'Order Booster and visit rewards', v: e.v, vt: e.vt, big: num(bo.bookings), bigl: 'bookings rewarded', tri: [[num(bo.given), 'points given'], [bo.est && bo.est.with_avg !== null ? moneyC(bo.est.with_avg) : '—', 'avg order, rewarded'], [bo.est && bo.est.without_avg !== null ? moneyC(bo.est.without_avg) : '—', 'avg order, others']], say: e.say, bars: e.bars, note: 'Points given by the reward rules', href: L.rewards, cta: 'Manage' }));
    }
    if (rf) {
      var rvd = rf.total === 0 ? (P.referrals ? { v: 'none', vt: 'No activity' } : { v: 'off', vt: 'Off' }) : (rf.active === 0 ? { v: 'early', vt: 'All reversed' } : { v: 'good', vt: 'Bringing customers' });
      cards.push(pcard({ t: 'Friend referrals', v: rvd.v, vt: rvd.vt, big: num(rf.total), bigl: 'friends referred', tri: [[num(rf.active), 'still counted'], [num(rf.reversed), 'reversed'], [moneyC(rf.value), 'value of bookings']], say: rf.total === 0 ? (P.referrals ? 'No friend came through a referral in this period.' : 'Customers earn a reward for every friend they bring. Switch it on to start.') : (rf.active === 0 ? 'Every referral in this period was reversed (cancelled or refunded), so none brought money.' : 'Bookings from referred friends are worth <b>' + esc(money(rf.value)) + '</b>.'), note: P.referrals ? 'On' : 'Off', href: L.marketing, cta: P.referrals ? 'Manage' : 'Turn on' }));
    }
    if (wb) {
      var wvd = wb.issued === 0 ? (P.winback ? { v: 'none', vt: 'No activity' } : { v: 'off', vt: 'Off' }) : (wb.issued < 5 ? { v: 'early', vt: 'Too early' } : (wb.used > 0 ? { v: 'good', vt: 'Bringing customers back' } : { v: 'early', vt: 'None used yet' }));
      cards.push(pcard({ t: 'We miss you offer', v: wvd.v, vt: wvd.vt, big: num(wb.issued), bigl: 'offers sent', tri: [[num(wb.used), 'came back and used it'], [wb.issued ? pct(ratio(wb.used, wb.issued)) : '—', 'came back'], [moneyC(wb.value), 'value of their bookings']], say: wb.issued === 0 ? (P.winback ? 'No offers were sent in this period.' : 'A reward to bring back customers who have gone quiet. Switch it on to start.') : (wb.issued < 5 ? 'Too early to judge: only <b>' + wb.issued + '</b> offer' + (wb.issued === 1 ? '' : 's') + ' sent in this period.' : ''), note: P.winback ? 'On' : 'Off', href: L.marketing, cta: P.winback ? 'Manage' : 'Turn on' }));
    }
    if (rv) {
      var vvd = rv.received === 0 ? (P.reviews ? { v: 'none', vt: 'No reviews yet' } : { v: 'off', vt: 'Off' }) : { v: 'good', vt: 'Reviews coming in' };
      cards.push(pcard({ t: 'Customer reviews', v: vvd.v, vt: vvd.vt, big: num(rv.received), bigl: 'reviews received', tri: [[rv.avg === null ? '—' : rv.avg + ' / 5', 'average rating'], [num(rv.completed), 'jobs completed'], [rv.completed ? pct(ratio(rv.received, rv.completed)) : '—', 'left a review']], say: rv.received === 0 ? (P.reviews ? 'No reviews arrived in this period.' : 'Ask customers for a review after the job. Switch it on to start.') : '', note: P.reviews ? 'On' : 'Off', href: L.reputation, cta: P.reviews ? 'Manage' : 'Turn on' }));
    }
    var src = '';
    if (R.sources && R.sources.by) {
      var SB = R.sources.by, SL = [['first', 'First orders', '#CBD5E1'], ['repeat', 'Repeat customers', '#7C3AED'], ['plan', 'Service plan visits', '#8B5CF6'], ['referral', 'Friend referrals', '#A78BFA'], ['winback', 'We miss you offer', '#C4B5FD'], ['reward', 'Reward vouchers', '#6D28D9'], ['points', 'Points spent', '#5B21B6']], tn = 0, tv = 0, bn = 0, bv = 0, cs = R.sources.cost || {};
      SL.forEach(function (x) { tn += SB[x[0]].n; tv += SB[x[0]].v; if (x[0] !== 'first') { bn += SB[x[0]].n; bv += SB[x[0]].v; } });
      if (tn > 0) {
        var cost = (cs.points_minor || 0) + (cs.vouchers_minor || 0);
        src = '<div class="card"><div class="hd"><h3>Where your booked revenue came from</h3>' + badge(false) + '</div><p class="say">' + (bn > 0 ? '<em class="good">' + esc(money(bv)) + '</em> of ' + esc(money(tv)) + ' came from <b>' + bn + '</b> booking' + (bn === 1 ? '' : 's') + ' beyond first orders.' : 'All <em class="bad">' + tn + '</em> booking' + (tn === 1 ? '' : 's') + ' in this period were first orders.') + '</p>' +
          C.hbars(SL.map(function (x) { return { label: x[1], v: SB[x[0]].v, color: x[2], fv: moneyC(SB[x[0]].v) + ' · ' + SB[x[0]].n }; }), moneyC) +
          '<p class="note" style="margin-top:10px">Each booking is counted once, under the first reason that applies: plan visit, referral, We miss you offer, reward voucher, points spent, repeat customer, then first order. Reward cost recorded in this period: <b>' + esc(money(cost)) + '</b> (points spent and fixed vouchers).' + (cs.unrecorded_n > 0 ? ' ' + cs.unrecorded_n + ' percentage or free-service reward' + (cs.unrecorded_n === 1 ? '' : 's') + ' used, with no cost recorded, so this is not a net figure.' : '') + '</p></div>';
      }
    }
    if (!cards.length) { return empty('Rewards figures are not available', 'The rewards tables could not be read.'); }
    return src + '<p class="note">Counts are exact. Where a card says <span class="tag">Estimate</span>, it compares bookings that used a reward with the others made in the same period. That shows a link, not proof that the reward caused it.</p><div class="g3">' + cards.join('') + '</div>';
  }

  /* ---------- insights: plain rules over the figures above. Each shows how sure we are; a rule with too little data stays out. ---------- */
  var DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
  function secInsights(X) {
    var n = X.now, pv = X.prev, lv = X.live || {}, c = [], ag = lv.aging || [];
    if (lv.over60_n > 0) { c.push({ v: moneyC(ag[3] ? ag[3].v : 0), t: lv.over60_n + ' unpaid booking' + (lv.over60_n === 1 ? ' is' : 's are') + ' over 60 days old.', c: 'High', a: 'Review unpaid bookings', h: L.unpaid }); }
    else if (lv.unpaid_n > 0) { c.push({ v: moneyC(lv.owed), t: lv.unpaid_n + ' confirmed booking' + (lv.unpaid_n === 1 ? ' still owes' : 's still owe') + ' money.', c: 'High', a: 'Review unpaid bookings', h: L.unpaid }); }
    if (lv.quiet_n > 0) { c.push({ v: num(lv.quiet_n), t: 'customer' + (lv.quiet_n === 1 ? ' has' : 's have') + ' unused points and ' + (lv.quiet_n === 1 ? 'has' : 'have') + ' not booked in 90 days (' + num(lv.quiet_pts) + ' points in all).', c: 'High', a: 'Plan a win-back', h: L.marketing }); }
    if (lv.plans_on && lv.plans_ending > 0) { c.push({ v: num(lv.plans_ending), t: 'service plan' + (lv.plans_ending === 1 ? ' ends' : 's end') + ' in the next 30 days. A chance to renew.', c: 'High', a: 'See plans', h: L.plans }); }
    if (n && n.bookings > 0 && pv && pv.bookings > 0) {
      var a = ratio(n.completed, n.bookings), b = ratio(pv.completed, pv.bookings), d = delta(a, b, 'pts', 'up');
      if (d.txt !== 'No comparison') { c.push({ v: (d.arrow ? d.arrow + ' ' : '') + d.txt, t: 'change in completed jobs against the ' + (X.compare ? X.compare.name : 'comparison period') + '.', c: n.bookings >= 20 && pv.bookings >= 20 ? 'Medium' : 'Low', a: 'See bookings', h: L.bookings }); }
    }
    if (X.busy && X.busy.total >= 10) {
      var tot = [0, 0, 0, 0, 0, 0, 0], hi = 0, lo = 0;
      X.busy.grid.forEach(function (r) { r.forEach(function (v, i) { tot[i] += v; }); });
      tot.forEach(function (v, i) { if (v > tot[hi]) { hi = i; } if (v < tot[lo]) { lo = i; } });
      if (hi !== lo) { c.push({ v: DAYS[hi], t: 'is your busiest day for visits. ' + DAYS[lo] + ' is the quietest.', c: X.busy.total >= 30 ? 'Medium' : 'Low', a: 'See bookings', h: L.bookings }); }
    }
    var sv = (X.services || []).filter(function (s) { return s.count >= 3; });
    if (sv.length > 1) {
      var best = sv.slice().sort(function (p, q) { return q.value / q.count - p.value / p.count; })[0], most = sv.slice().sort(function (p, q) { return q.count - p.count; })[0];
      if (best.name !== most.name) { c.push({ v: moneyC(Math.round(best.value / best.count)), t: best.name + ' earns the most per booking, but ' + most.name + ' is booked most often.', c: 'Medium', a: 'Open services', h: L.services }); }
    }
    if (n && n.all_requests >= 10) {
      var cr = ratio(n.cancelled, n.all_requests);
      if (cr !== null && cr >= 20) { c.push({ v: pct(cr), t: 'of booking requests in this period were cancelled.', c: n.all_requests >= 30 ? 'Medium' : 'Low', a: 'See bookings', h: L.bookings }); }
    }
    if (!c.length) { return empty('Nothing stands out right now', 'Insights appear here when your figures show something worth acting on.'); }
    return '<div class="g3">' + c.slice(0, 6).map(function (x) { return '<div class="card ins"><div class="v">' + esc(x.v) + '</div><div class="t">' + esc(x.t) + '</div><div class="r">' + (x.h ? '<a href="' + esc(x.h) + '">' + esc(x.a) + ' →</a>' : '<span></span>') + '<span class="conf">Confidence: ' + esc(x.c) + '</span></div></div>'; }).join('') + '</div><p class="note">Every insight is a plain rule on your own figures, never a guess. A rule appears only when there is enough data behind it.</p>';
  }

  var BUILD = { overview: secOverview, bookings: secBookings, payments: secPayments, rewards: secRewards, insights: secInsights };

  function render() {
    var D = S.data;
    if (D) {
      $('#hvx-ctl').innerHTML = '<b>' + esc(plabel(D.period)) + '</b> <small>' + esc(fr(D.period.s, D.period.e)) + '</small>';
      $('#hvx-cmp').innerHTML = D.compare ? 'vs <b>' + esc(D.compare.name) + '</b> <small>' + esc(fr(D.compare.s, D.compare.e)) + '</small>' : 'No comparison';
    }
    var notes = '';
    if (D && !S.loading) {
      if (D.period.partial) { notes += '<div class="notice info">This period is not finished.' + (D.compare ? ' It is compared with the ' + esc(D.compare.name) + ' (' + esc(fr(D.compare.s, D.compare.e)) + ').' : '') + '</div>'; }
      if (D.data_start && D.period.s < D.data_start && D.now) { notes += '<div class="notice info">Your data starts on ' + esc(fd(D.data_start, true)) + '. Earlier days are not included, and are never shown as zero.</div>'; }
      if (D.cmp_missing) { notes += '<div class="notice info">There is no data for the comparison period, so no change is shown.</div>'; }
      else if (D.cmp_partial) { notes += '<div class="notice info">The comparison period starts before your data does, so it is only partly covered.</div>'; }
    }
    $('#hvx-notes').innerHTML = notes;
    if (D) { $('#hvx-attn').innerHTML = attention(D.live); }
    Object.keys(BUILD).forEach(function (key) {
      var host = $('#hvx-b-' + key), sec = $('#sec-' + key);
      if (!host || !sec) { return; }
      var col = !!S.collapsed[key];
      sec.classList.toggle('collapsed', col);
      var t = $('.tog', sec); t.setAttribute('aria-expanded', String(!col)); t.firstChild.nodeValue = (col ? 'Show' : 'Hide') + ' ';
      if (S.error && !D) { host.innerHTML = errbox(); }
      else if (S.loading || !D) { host.innerHTML = skeleton(); }
      else { try { host.innerHTML = BUILD[key](D); } catch (e) { host.innerHTML = '<div class="errbox" role="alert"><div><b>This section could not be drawn.</b></div></div>'; if (window.console) { console.error(e); } } }
    });
    ['rewards', 'insights'].forEach(function (key) { var sec = $('#sec-' + key); if (!sec) { return; } var col = !!S.collapsed[key]; sec.classList.toggle('collapsed', col); var t = $('.tog', sec); t.setAttribute('aria-expanded', String(!col)); t.firstChild.nodeValue = (col ? 'Show' : 'Hide') + ' '; });
    C.bind($('#hvx'));
    $$('#hvx-nav a').forEach(function (a) { a.classList.remove('on'); }); spy();
  }
  function plabel(p) {
    var m = PRESETS.filter(function (x) { return x[0] === p.preset; })[0];
    if (m) { return m[1]; }
    if (p.preset === 'month') { return MONL[pd(p.s).getUTCMonth()] + ' ' + p.s.slice(0, 4); }
    if (p.preset === 'year') { return p.s.slice(0, 4); }
    return 'Custom';
  }

  /* ---------- data ---------- */
  var seq = 0;
  function params() {
    var q = ['preset=' + encodeURIComponent(S.preset), 'cmp=' + encodeURIComponent(S.cmp), 'gran=' + encodeURIComponent(S.gran)];
    if (S.preset === 'month') { q.push('month=' + S.month, 'year=' + S.year); }
    if (S.preset === 'year') { q.push('year_only=' + S.yearOnly); }
    if (S.preset === 'custom') { q.push('from=' + S.from, 'to=' + S.to); }
    if (S.cmp === 'custom') { q.push('cs=' + S.cs, 'ce=' + S.ce); }
    return q.join('&');
  }
  function load() {
    var my = ++seq; S.loading = true; S.error = ''; render();
    fetch(CFG.rest + (CFG.rest.indexOf('?') > -1 ? '&' : '?') + params(), { credentials: 'same-origin', headers: { 'X-WP-Nonce': CFG.nonce } })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j && j.message ? j.message : 'Request failed (' + r.status + ')'); } return j; }); })
      .then(function (j) { if (my !== seq) { return; } S.data = j; S.loading = false; render(); })
      .catch(function (e) { if (my !== seq) { return; } S.loading = false; S.error = e && e.message ? e.message : 'Something went wrong.'; render(); });
  }

  /* ---------- controls ---------- */
  function panels() {
    var ds = CFG.dataStart || '', y0 = ds ? +ds.slice(0, 4) : +CFG.today.slice(0, 4), y1 = +CFG.today.slice(0, 4), years = [];
    for (var y = y0; y <= y1; y++) { years.push(y); }
    var yo = years.map(function (y) { return '<option' + (S.year === y ? ' selected' : '') + '>' + y + '</option>'; }).join('');
    var yo2 = years.map(function (y) { return '<option' + (S.yearOnly === y ? ' selected' : '') + '>' + y + '</option>'; }).join('');
    var mo = MONL.map(function (m, i) { return '<option value="' + i + '"' + (S.month === i ? ' selected' : '') + '>' + m + '</option>'; }).join('');
    $('#hvx-pdate').innerHTML = '<h4>Date range</h4><div class="presets">' + PRESETS.map(function (p) { return '<button type="button" class="chip" data-preset="' + p[0] + '" aria-pressed="' + (S.preset === p[0]) + '">' + p[1] + '</button>'; }).join('') + '</div><div class="row"><span class="note">Month</span><select id="hvx-m">' + mo + '</select><select id="hvx-y">' + yo + '</select><button type="button" class="btn sm" data-preset="month">Apply</button></div><div class="row"><span class="note">Year</span><select id="hvx-yo">' + yo2 + '</select><button type="button" class="btn sm" data-preset="year">Apply</button></div><div class="row"><span class="note">Custom</span><input type="date" id="hvx-from" value="' + S.from + '" min="' + ds + '" max="' + CFG.today + '"><input type="date" id="hvx-to" value="' + S.to + '" min="' + ds + '" max="' + CFG.today + '"><button type="button" class="btn sm" data-preset="custom">Apply</button></div>';
    $('#hvx-pcmp').innerHTML = '<h4>Compare with</h4><div class="presets">' + CMPS.map(function (c) { return '<button type="button" class="chip" data-cmp="' + c[0] + '" aria-pressed="' + (S.cmp === c[0]) + '">' + c[1] + '</button>'; }).join('') + '</div>' + (S.cmp === 'custom' ? '<div class="row"><input type="date" id="hvx-cs" value="' + S.cs + '" max="' + CFG.today + '"><input type="date" id="hvx-ce" value="' + S.ce + '" max="' + CFG.today + '"><button type="button" class="btn sm" data-cmp="custom">Apply</button></div>' : '') + '<p class="note" style="margin-top:8px">If the period is not finished, the same number of days is compared.</p>';
  }
  function spy() {
    var secs = $$('#hvx .sec'), y = window.scrollY + 190, cur_ = secs[0] && secs[0].dataset.s;
    secs.forEach(function (s) { if (s.getBoundingClientRect().top + window.scrollY <= y) { cur_ = s.dataset.s; } });
    $$('#hvx-nav a').forEach(function (a) { a.classList.toggle('on', a.dataset.nav === cur_); });
  }
  function closePanels() { $$('#hvx .panel').forEach(function (p) { p.hidden = true; }); $$('#hvx [data-pop]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); }); }
  function toast(t) { var el = $('#hvx-toast'); el.textContent = t; el.hidden = false; clearTimeout(toast._t); toast._t = setTimeout(function () { el.hidden = true; }, 2600); }
  function csvCell(v) { v = String(v).replace(/\s+/g, ' ').trim(); if (/^[=+\-@]/.test(v)) { v = "'" + v; } return '"' + v.replace(/"/g, '""') + '"'; }

  document.addEventListener('click', function (e) {
    var t = e.target.closest('#hvx button, #hvx a'); if (!t) { if (!e.target.closest('#hvx .panel')) { closePanels(); } return; }
    var d = t.dataset;
    if (d.pop) { var p = $('#' + d.pop), was = !p.hidden; closePanels(); p.hidden = was; t.setAttribute('aria-expanded', String(!was)); panels(); return; }
    if (d.preset) {
      S.preset = d.preset;
      if (d.preset === 'month') { S.month = +$('#hvx-m').value; S.year = +$('#hvx-y').value; }
      if (d.preset === 'year') { S.yearOnly = +$('#hvx-yo').value; }
      if (d.preset === 'custom') { S.from = $('#hvx-from').value || S.from; S.to = $('#hvx-to').value || S.to; if (!S.from || !S.to) { toast('Pick both dates first.'); return; } }
      closePanels(); load(); return;
    }
    if (d.cmp) {
      S.cmp = d.cmp;
      if (d.cmp === 'custom' && $('#hvx-cs')) { S.cs = $('#hvx-cs').value; S.ce = $('#hvx-ce').value; if (!S.cs || !S.ce) { toast('Pick both dates first.'); return; } closePanels(); }
      else if (d.cmp !== 'custom') { closePanels(); }
      panels(); load(); return;
    }
    if (d.gran) { S.gran = d.gran; load(); return; }
    if (d.tog) { S.collapsed[d.tog] = !S.collapsed[d.tog]; save(); render(); return; }
    if (t.classList.contains('mh')) { var m = t.closest('.more-d'); S.open[m.dataset.id] = !S.open[m.dataset.id]; m.dataset.open = String(!!S.open[m.dataset.id]); t.setAttribute('aria-expanded', String(!!S.open[m.dataset.id])); return; }
    if (d.csv) {
      var tb = document.getElementById(d.csv), txt = $$('tr', tb).map(function (r) { return $$('th,td', r).map(function (c) { return csvCell(c.textContent); }).join(','); }).join('\r\n');
      try { var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + txt], { type: 'text/csv;charset=utf-8' })); a.download = 'hvacb-' + d.csv.replace('hvx-t-', '') + '-' + (S.data ? S.data.period.s + '-to-' + S.data.period.e : 'report') + '.csv'; document.body.appendChild(a); a.click(); document.body.removeChild(a); toast('CSV saved'); } catch (x) { toast('Could not save the file.'); }
      return;
    }
    if (d.nav) { e.preventDefault(); if (S.collapsed[d.nav]) { S.collapsed[d.nav] = false; save(); render(); } var sec = $('#sec-' + d.nav); if (sec) { var off = parseInt(getComputedStyle(sec).scrollMarginTop, 10) || 160; window.scrollTo({ top: sec.getBoundingClientRect().top + window.scrollY - off, behavior: (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) ? 'auto' : 'smooth' }); } return; }
    if (d.act === 'retry') { load(); return; }
    if (d.act === 'collapse') { var all = SECS.every(function (s) { return S.collapsed[s[0]]; }); SECS.forEach(function (s) { S.collapsed[s[0]] = !all; }); save(); render(); return; }
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closePanels(); } });
  window.addEventListener('scroll', spy, { passive: true });

  var T = CFG.today || '';
  S.month = +T.slice(5, 7) - 1; S.year = +T.slice(0, 4); S.yearOnly = +T.slice(0, 4);
  S.from = CFG.dataStart || T; S.to = T; S.cs = CFG.dataStart || T; S.ce = T;
  panels();
  load();
})();
