/*
 * HVACB booking sheet extras. Loads after booking.js and only ADDS to it:
 *  - booked screen: "Send your booking on WhatsApp" step, "Add to calendar", and the "tap I have paid" reminder
 *  - cart card: Service and Estimated total rows, the "+N POINTS" chip, and the perk tickets
 *    (Loyalty Milestone, Seasonal Care, Service Growth) tied to the booking being placed
 * It reads the booking request/response by watching fetch, and the page itself. It never changes booking logic.
 * WhatsApp is shown only when the back-end switch is on (cfg.whatsapp.enabled).
 */
(function () {
	'use strict';
	var cfg = window.HVACB_BOOKING;
	if (!cfg) { return; }
	var wa = cfg.whatsapp || { enabled: false };
	var last = null;           // { req, res, staffName }
	var staffNames = {};       // id -> name, read from the technician dropdown

	/* ---------- font ---------- */
	try {
		var lk = document.createElement('link');
		lk.rel = 'stylesheet';
		lk.href = 'https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap';
		document.head.appendChild(lk);
	} catch (e) { /* the page still works in its normal font */ }

	/* ---------- watch the booking request and its answer ---------- */
	var realFetch = window.fetch;
	if (typeof realFetch === 'function') {
		window.fetch = function (url, init) {
			var p = realFetch.apply(this, arguments);
			try {
				var u = String(url || '');
				var isBooking = u.indexOf(cfg.rest + '/bookings') === 0 && u.slice((cfg.rest + '/bookings').length).charAt(0) !== '/' && init && String(init.method || '').toUpperCase() === 'POST';
				if (isBooking) {
					var req = JSON.parse(init.body || '{}');
					var staffName = staffNameFor(req.staff_id);
					p.then(function (r) {
						if (!r || !r.ok) { return; }
						r.clone().json().then(function (res) { last = { req: req, res: res, staffName: staffName }; run(); }).catch(function () {});
					}).catch(function () {});
				}
			} catch (e) { /* never get in the way of the booking */ }
			return p;
		};
	}
	function staffNameFor(id) {
		if (!id) { return ''; }
		var sel = document.querySelector('#hvacb-booking select[data-k="staff"]');
		if (sel) {
			for (var i = 0; i < sel.options.length; i++) {
				staffNames[sel.options[i].value] = sel.options[i].text;
			}
		}
		return staffNames[String(id)] || '';
	}

	/* ---------- message and calendar data ---------- */
	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function parseWhen(s) { // "YYYY-MM-DD HH:MM" in the business time zone
		var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(s || ''));
		return m ? { y: +m[1], mo: +m[2], d: +m[3], h: +m[4], mi: +m[5] } : null;
	}
	function whenText(w) {
		var dt = new Date(w.y, w.mo - 1, w.d, w.h, w.mi);
		var days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], mons = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
		var h12 = w.h % 12 === 0 ? 12 : w.h % 12;
		return days[dt.getDay()] + ' ' + w.d + ' ' + mons[w.mo - 1] + ' ' + w.y + ', ' + h12 + ':' + pad(w.mi) + ' ' + (w.h < 12 ? 'am' : 'pm');
	}
	// UTC instant for a wall-clock time in the business time zone.
	function toUtcMs(w) {
		var guess = Date.UTC(w.y, w.mo - 1, w.d, w.h, w.mi);
		var tz = String(cfg.timezone || '');
		var off = /^([+-])(\d{2}):?(\d{2})$/.exec(tz);
		if (off) { return guess - (off[1] === '-' ? -1 : 1) * (+off[2] * 60 + +off[3]) * 60000; }
		if (tz === 'UTC' || tz === '') { return tz === 'UTC' ? guess : new Date(w.y, w.mo - 1, w.d, w.h, w.mi).getTime(); }
		try {
			var fmt = new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric' });
			var wallAt = function (ms) {
				var o = {};
				fmt.formatToParts(new Date(ms)).forEach(function (p) { o[p.type] = +p.value; });
				return Date.UTC(o.year, o.month - 1, o.day, o.hour, o.minute);
			};
			var t = guess - (wallAt(guess) - guess);
			t = guess - (wallAt(t) - t);
			return t;
		} catch (e) { return new Date(w.y, w.mo - 1, w.d, w.h, w.mi).getTime(); }
	}
	function services() {
		if (!last) { return ''; }
		return (last.req.items || []).map(function (i) {
			var l = (cfg.lines || {})[String(i.variant_id)] || {};
			var n = l.name || 'Service';
			if (l.title && l.title !== l.name && l.title !== 'Default' && l.title !== 'Default Title') { n += ' (' + l.title + ')'; }
			return n + (i.quantity > 1 ? ' x ' + i.quantity : '');
		}).join(', ');
	}
	function minutes() {
		return (last.req.items || []).reduce(function (s, i) { var l = (cfg.lines || {})[String(i.variant_id)] || {}; return s + (+l.duration || 0) * (+i.quantity || 1); }, 0);
	}
	function whereText() {
		if (!last) { return ''; }
		if (last.req.service_location === 'customer' && last.req.service_address) {
			var a = last.req.service_address;
			return [a.address_line1, a.address_line2, a.city, a.state, a.postal_code].filter(function (x) { return x && String(x).trim(); }).join(', ');
		}
		return cfg.businessAddress || '';
	}
	function paymentText() {
		var p = last && last.res && last.res.payment;
		if (!p) { return ''; }
		var label = { online: 'Online', upi: 'UPI', bank: 'Bank transfer' }[p.method] || 'Pay at the service';
		return label + (p.due ? ' (' + p.due + ')' : '');
	}
	// Same rule as the server: a line whose tokens are all empty is dropped.
	function renderTemplate(tpl, v) {
		var out = [];
		String(tpl).split(/\r\n|\r|\n/).forEach(function (line) {
			var toks = line.match(/\{([a-z_]+)\}/g);
			if (toks) {
				var any = toks.some(function (t) { var x = v[t.slice(1, -1)]; return x != null && String(x).trim() !== ''; });
				if (!any) { return; }
				line = line.replace(/\{([a-z_]+)\}/g, function (m, k) { return v[k] != null ? String(v[k]).trim() : ''; });
			}
			out.push(line.replace(/\s+$/, ''));
		});
		return out.join('\n').trim();
	}
	function waLink() {
		var w = parseWhen(last.res.when);
		var msg = renderTemplate(wa.template, {
			business: wa.business || cfg.businessName || '', name: last.req.customer_name || '', reference: last.res.reference || '',
			services: services(), when: w ? whenText(w) : '', staff: last.staffName || '', where: whereText(),
			total: last.res.total || '', payment: paymentText()
		});
		return 'https://wa.me/' + wa.number + '?text=' + encodeURIComponent(msg);
	}
	function calTimes() {
		var w = last && last.res && !last.res.enquiry ? parseWhen(last.res.when) : null;
		if (!w) { return null; }
		var start = toUtcMs(w), mins = minutes() || 60;
		return { start: start, end: start + mins * 60000 };
	}
	function ymdhms(ms) { var d = new Date(ms); return d.getUTCFullYear() + pad(d.getUTCMonth() + 1) + pad(d.getUTCDate()) + 'T' + pad(d.getUTCHours()) + pad(d.getUTCMinutes()) + pad(d.getUTCSeconds()) + 'Z'; }
	function calTitle() { var b = cfg.businessName || wa.business || ''; var s = services(); return s + (s && b ? ' - ' : '') + b; }
	function googleLink(t) {
		var q = 'action=TEMPLATE&text=' + encodeURIComponent(calTitle()) + '&dates=' + ymdhms(t.start) + '/' + ymdhms(t.end) +
			'&details=' + encodeURIComponent('Booking ' + (last.res.reference || '')) + '&location=' + encodeURIComponent(whereText());
		if (String(cfg.timezone || '').indexOf('/') > 0) { q += '&ctz=' + cfg.timezone; }
		return 'https://calendar.google.com/calendar/render?' + q;
	}
	function icsEsc(s) { return String(s).replace(/\\/g, '\\\\').replace(/;/g, '\\;').replace(/,/g, '\\,').replace(/\r?\n/g, '\\n'); }
	function icsFold(line) { // 75 octets, never inside a UTF-8 character
		var enc = new TextEncoder(), dec = new TextDecoder(), bytes = enc.encode(line), out = [], i = 0, limit = 75;
		while (bytes.length - i > limit) {
			var cut = i + limit;
			while (cut > i && (bytes[cut] & 0xC0) === 0x80) { cut--; }
			out.push(dec.decode(bytes.slice(i, cut)));
			i = cut; limit = 74;
		}
		out.push(dec.decode(bytes.slice(i)));
		return out.join('\r\n ');
	}
	function icsText(t) {
		var host = location.hostname || 'booking';
		var lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//HVACB//Booking//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'BEGIN:VEVENT',
			'UID:' + icsEsc((last.res.reference || String(t.start)) + '@' + host), 'DTSTAMP:' + ymdhms(Date.now()), 'DTSTART:' + ymdhms(t.start), 'DTEND:' + ymdhms(t.end),
			'SUMMARY:' + icsEsc(calTitle())];
		if (whereText()) { lines.push('LOCATION:' + icsEsc(whereText())); }
		lines.push('DESCRIPTION:' + icsEsc('Booking ' + (last.res.reference || '')), 'BEGIN:VALARM', 'ACTION:DISPLAY', 'TRIGGER:-PT60M', 'DESCRIPTION:Booking reminder', 'END:VALARM', 'END:VEVENT', 'END:VCALENDAR');
		return lines.map(icsFold).join('\r\n') + '\r\n';
	}
	function downloadIcs(t) {
		var blob = new Blob([icsText(t)], { type: 'text/calendar;charset=utf-8' });
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = 'booking.ics';
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1500);
	}

	/* ---------- booked screen ---------- */
	var waOpened = false;
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
	function decorateDone(root) {
		var done = root.querySelectorAll('.hb-done');
		if (!done.length || !last || !last.res) { return; }
		// The "I have paid" reminder sits directly above the existing button.
		var paid = root.querySelector('[data-k="paid"]');
		if (paid && !root.querySelector('.hbx-paid-note')) {
			var note = el('p', 'hbx-paid-note', 'After you have paid, tap \u201cI have paid\u201d below. Your booking is only confirmed once we have checked your payment.');
			paid.parentNode.insertBefore(note, paid);
		}
		if (root.querySelector('.hbx-extras')) { return; }
		var box = el('div', 'hbx-extras');
		if (wa.enabled && wa.number && wa.template) {
			var card = el('section', 'hbx-wa');
			card.appendChild(el('h3', '', 'Last step: send your booking on WhatsApp'));
			card.appendChild(el('p', '', 'Please send your booking details to ' + (wa.business || cfg.businessName || 'us') + ' now, so we can get ready for you. Tap the button, then press Send in WhatsApp.'));
			var a = el('a', 'hbx-wa-btn', 'Send on WhatsApp');
			a.href = waLink(); a.target = '_blank'; a.rel = 'noopener';
			a.addEventListener('click', function () {
				waOpened = true;
				if (!card.querySelector('.hbx-wa-done')) { card.appendChild(el('p', 'hbx-wa-done', 'WhatsApp opened. Press Send there to finish. Nothing reached us until you do.')); }
			});
			card.appendChild(a);
			if (waOpened) { card.appendChild(el('p', 'hbx-wa-done', 'WhatsApp opened. Press Send there to finish. Nothing reached us until you do.')); }
			box.appendChild(card);
		}
		var t = calTimes();
		if (t) {
			var cal = el('div', 'hbx-cal');
			var g = el('a', '', 'Add to Google Calendar'); g.href = googleLink(t); g.target = '_blank'; g.rel = 'noopener';
			var b = el('button', '', 'Download for Apple / Outlook'); b.type = 'button';
			b.addEventListener('click', function () { downloadIcs(t); });
			cal.appendChild(g); cal.appendChild(b);
			box.appendChild(cal);
		}
		if (box.childNodes.length) { done[done.length - 1].parentNode.insertBefore(box, done[done.length - 1]); }
	}

	/* Bottom bar on the booked screen: "Add to calendar" opens the calendar choices, "Done" closes. */
	function bar(root, again) {
		var dones = root.querySelectorAll('.hb-done');
		var wrap = dones[dones.length - 1];
		if (!wrap || wrap.classList.contains('hbx-bar')) { return; }
		var btn = wrap.querySelector('[data-k="done-close"]');
		if (!btn) { return; }
		var cal = root.querySelector('.hbx-cal');
		var expectCal = last && last.res && last.res.when && !last.res.enquiry;
		if (!cal && expectCal && !again) { setTimeout(function () { bar(root, true); }, 0); return; }
		wrap.classList.add('hbx-bar');
		btn.textContent = 'Done';
		if (cal) {
			cal.classList.add('hbx-cal-pop');
			var b = el('button', 'hbx-addcal', 'Add to calendar'); b.type = 'button';
			b.addEventListener('click', function () { cal.classList.toggle('is-open'); });
			wrap.insertBefore(b, btn);
		}
	}

	/* ---------- cart card: Service and Estimated total rows ---------- */
	function row(cls, k, v) {
		var r = document.createElement('div');
		r.className = cls;
		var a = document.createElement('span'), b = document.createElement('strong');
		a.textContent = k; b.textContent = v;
		r.appendChild(a); r.appendChild(b);
		return r;
	}
	function cartRows(root) {
		var sum = root.querySelector('.hb-summary');
		if (!sum || !sum.querySelector('.hb-cart-items')) { return; }
		var head = sum.querySelector('.hb-summary-head>span');
		var svc = head ? head.textContent.replace(/^\s*(Subtotal|From)\s*/i, '').trim() : '';
		var tot = document.getElementById('hb-fixed-total');
		var est = tot ? tot.textContent.trim() : '';
		var taxes = sum.querySelector('.hb-cart-taxes');
		var a = sum.querySelector('.hbx-svc'), b = sum.querySelector('.hbx-est');
		if (svc && (!a || a.lastChild.textContent !== svc)) {
			if (a) { a.remove(); }
			a = row('hbx-svc hbx-line', 'Service', svc);
			sum.insertBefore(a, taxes || null);
		}
		if (est && (!b || b.lastChild.textContent !== est)) {
			if (b) { b.remove(); }
			b = row('hbx-est', 'Estimated total', est);
			sum.insertBefore(b, sum.querySelector('.hbx-earn') || null);
		}
	}

	/* ---------- cart card: "+N POINTS" chip, the loyalty lines and the perk tickets ---------- */
	var e = cfg.earn && cfg.earn.enabled && !cfg.staffMode ? cfg.earn : null;
	function cart() { try { return JSON.parse(window.sessionStorage.getItem('hvacb_cart') || '{}') || {}; } catch (x) { return {}; } }
	function estimate(freeId) {
		var c = cart(), base = 0, any = false;
		Object.keys(c).forEach(function (id) {
			var l = (cfg.lines || {})[id];
			if (!l || l.mode === 'subscription') { return; }
			any = true;
			if (e.variations && e.variations.length && e.variations.indexOf(+id) < 0) { return; }
			var qty = (+c[id] || 0) - (+id === freeId ? 1 : 0);
			base += (+l.price || 0) * Math.max(0, qty);
		});
		if (!any || base < 1) { return 0; }
		if (e.mode === 'percentage') { return Math.floor(Math.floor(base / 100) * Math.round((+e.percent || 0) * 10) / 1000); }
		return +e.fixed || 0;
	}
	// A cart with a plan-granting service earns no regular points (the plan is the reward), exactly as the server decides.
	function cartSellsPlan(freeId) {
		var ids = e && e.planVariations ? e.planVariations : [];
		if (!ids.length) { return false; }
		if (freeId && ids.indexOf(+freeId) > -1) { return true; }
		var c = cart();
		return Object.keys(c).some(function (id) { return (+c[id] || 0) > 0 && ids.indexOf(+id) > -1; });
	}
	var ICON = {
		milestone: '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
		seasonal: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
		growth: '<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>'
	};
	function svg(kind) {
		var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		s.setAttribute('width', '18'); s.setAttribute('height', '18'); s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('fill', 'none');
		s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-width', '2.2'); s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round'); s.setAttribute('aria-hidden', 'true');
		s.innerHTML = ICON[kind] || '';
		return s;
	}
	function stampRow(st) {
		var w = el('div', 'hbx-stamps');
		for (var i = 1; i <= st.of; i++) {
			if (i > 1) { w.appendChild(el('i', 'hbx-link' + (i <= st.n ? ' is-on' : ''))); }
			var d = el('span', 'hbx-stamp' + (i <= st.n ? ' is-on' : ''), i <= st.n ? '\u2713' : '');
			w.appendChild(d);
		}
		return w;
	}
	function ticket(p) {
		var t = el('div', 'hbx-tk hbx-tk-' + p.kind);
		var top = el('div', 'hbx-tk-top');
		var ic = el('span', 'hbx-tk-ic'); ic.appendChild(svg(p.kind));
		top.appendChild(ic);
		top.appendChild(el('span', 'hbx-tk-label', p.label));
		if (p.kind === 'milestone' && p.of > p.visit) { top.appendChild(el('span', 'hbx-tk-meta', 'Visit ' + p.visit + ' of ' + p.of)); }
		if (p.badge) { top.appendChild(el('span', 'hbx-tk-badge', p.badge)); }
		t.appendChild(top);
		if (p.kind !== 'milestone' && p.title) { t.appendChild(el('div', 'hbx-tk-title', p.title)); }
		if (p.stamps) { t.appendChild(stampRow(p.stamps)); }
		if (p.kind === 'milestone') {
			var f = el('div', 'hbx-tk-foot');
			if (p.now) { var l = el('span', ''); l.appendChild(el('b', '', p.now)); l.appendChild(document.createTextNode(' after this booking')); f.appendChild(l); }
			if (p.later) { f.appendChild(el('span', 'hbx-tk-later', p.later + ' at visit ' + p.laterAt)); }
			if (!p.now && !p.later) { f.appendChild(el('span', '', p.title)); }
			t.appendChild(f);
		} else if (p.sub) { t.appendChild(el('div', 'hbx-tk-sub', p.sub)); }
		return t;
	}
	function earnAndPerks(root) {
		var sum = root.querySelector('.hb-summary');
		var oldBox = root.querySelector('.hbx-earn'), oldLoy = root.querySelector('.hbx-loy'), oldPerks = root.querySelector('.hbx-perks');
		var api = window.HVACB_REWARDS_API;
		if (!sum || !sum.querySelector('.hb-cart-items') || !e) {
			if (oldBox) { oldBox.remove(); } if (oldLoy) { oldLoy.remove(); } if (oldPerks) { oldPerks.remove(); }
			return;
		}
		var n = api ? api.earnPoints() : null;
		var sheet = window.HVACB_SHEET;
		if ( sheet && sheet.nothingToPay && sheet.nothingToPay() ) { n = 0; }   // a plan or reward covers it all: no payment, no points
		// Points are earned on what is actually paid before tax, so work them out from the same figure the total uses.
		var pb = sheet && sheet.paidBeforeTax ? sheet.paidBeforeTax() : null;
		if ( pb !== null ) {
			if ( pb < 1 ) { n = 0; }
			else if ( e.mode === 'percentage' && ! ( e.variations && e.variations.length ) ) { n = Math.floor( Math.floor( pb / 100 ) * Math.round( ( +e.percent || 0 ) * 10 ) / 1000 ); }
		}
		if ( cartSellsPlan( api && api.giftFreeId ? api.giftFreeId() : 0 ) ) { n = 0; }   // selling a plan earns no regular points
		if (n === null) { n = estimate(api ? api.giftFreeId() : 0); }
		var box = oldBox;
		if (n < 1) {
			if (oldBox) { oldBox.remove(); } if (oldLoy) { oldLoy.remove(); } if (oldPerks) { oldPerks.remove(); }
			return;
		}
		if (!box || box.getAttribute('data-n') !== String(n)) {
			if (box) { box.remove(); }
			box = el('div', 'hbx-earn');
			box.setAttribute('data-n', String(n));
			var word = e.word === 'points' ? 'reward points' : (n === 1 ? e.wordOne : e.word);
			box.appendChild(el('span', 'hbx-earn-chip', '+' + n + ' ' + (n === 1 ? e.wordOne : e.word).toUpperCase()));
			var txt = el('span', 'hbx-earn-text');
			txt.appendChild(document.createTextNode('Earn about '));
			txt.appendChild(el('strong', '', n + ' ' + word));
			txt.appendChild(document.createTextNode(' once this booking is completed.'));
			box.appendChild(txt);
			sum.appendChild(box);
		}
		var anchor = box;
		// Short lines under the points line (e.g. the free service adds nothing to the points).
		var lines = api ? api.infoLines() : [], lkey = lines.join('|');
		if (!lines.length) { if (oldLoy) { oldLoy.remove(); } }
		else if (!oldLoy || oldLoy.getAttribute('data-v') !== lkey || oldLoy.previousSibling !== box) {
			if (oldLoy) { oldLoy.remove(); }
			var ul = el('ul', 'hbx-loy'); ul.setAttribute('data-v', lkey);
			lines.forEach(function (t) { ul.appendChild(el('li', '', t)); });
			box.parentNode.insertBefore(ul, box.nextSibling);
			anchor = ul;
		}
		if (!lines.length) { anchor = box; } else { anchor = root.querySelector('.hbx-loy') || box; }
		// Perk tickets.
		var perks = api && api.perks ? api.perks() : [], pkey = JSON.stringify(perks);
		if (!perks.length) { if (oldPerks) { oldPerks.remove(); } return; }
		if (oldPerks && oldPerks.getAttribute('data-v') === pkey && oldPerks.previousSibling === anchor) { return; }
		if (oldPerks) { oldPerks.remove(); }
		var wrap = el('div', 'hbx-perks' + (perks.length === 1 ? ' is-one' : ''));
		wrap.setAttribute('data-v', pkey);
		wrap.setAttribute('aria-label', 'More rewards on this booking');
		perks.forEach(function (p) { wrap.appendChild(ticket(p)); });
		anchor.parentNode.insertBefore(wrap, anchor.nextSibling);
	}
	function css() {
		var s = document.createElement('style');
		s.textContent =
			'.hbx-loy{list-style:none;margin:6px 0 0;padding:0 2px;display:grid;gap:4px}.hbx-loy li{font-size:12.5px;line-height:1.4;color:#52607A;padding-left:14px;position:relative}.hbx-loy li::before{content:"\u2022";position:absolute;left:3px;color:#2B5FEE}' +
			'.hbx-perks{display:flex;gap:10px;margin:10px -2px 0;padding:2px 2px 6px;overflow-x:auto;scroll-snap-type:x mandatory;-webkit-overflow-scrolling:touch}' +
			'.hbx-tk{flex:0 0 min(262px,86%);scroll-snap-align:start;box-sizing:border-box;display:flex;flex-direction:column;gap:8px;padding:12px 13px;border-radius:16px;background:#fff;border:1px solid #E1EAFB;border-left:5px solid var(--tk,#6D3FD1);box-shadow:0 2px 8px rgba(30,60,140,.06)}' +
			'.hbx-perks.is-one .hbx-tk{flex:1 1 100%}' +
			'.hbx-tk-milestone{--tk:#6D3FD1;--tkt:#4B2AA0;--tkb:#F8F5FF}.hbx-tk-seasonal{--tk:#0B8F7F;--tkt:#0B5C55;--tkb:#EAF8F4}.hbx-tk-growth{--tk:#D9831F;--tkt:#8A4A06;--tkb:#FFF6E8}' +
			'.hbx-tk{background:linear-gradient(135deg,#fff 55%,var(--tkb) 100%)}' +
			'.hbx-tk-top{display:flex;align-items:center;gap:8px;min-width:0}.hbx-tk-ic{flex:none;display:grid;place-items:center;color:var(--tkt)}' +
			'.hbx-tk-label{font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--tkt);white-space:nowrap}' +
			'.hbx-tk-meta{margin-left:auto;font-size:12px;color:#52607A;white-space:nowrap}' +
			'.hbx-tk-badge{margin-left:auto;flex:none;padding:4px 10px;border-radius:999px;background:var(--tkt);color:#fff;font-size:12px;font-weight:800;white-space:nowrap}' +
			'.hbx-tk-title{font-size:13px;font-weight:700;line-height:1.3;color:#0B1B3A}.hbx-tk-sub{font-size:12px;line-height:1.35;color:#52607A}' +
			'.hbx-stamps{display:flex;align-items:center}.hbx-stamp{flex:none;width:24px;height:24px;border-radius:50%;box-sizing:border-box;border:2px solid #CDBEF0;display:grid;place-items:center;font-size:12px;font-weight:800;color:#fff;background:#fff}' +
			'.hbx-stamp.is-on{background:var(--tk);border-color:var(--tk)}.hbx-link{flex:1 1 0;min-width:8px;height:4px;background:#E9E0FC}.hbx-link.is-on{background:var(--tk)}' +
			'.hbx-tk-foot{display:flex;justify-content:space-between;gap:8px;font-size:12px;line-height:1.3;color:#0B1B3A}.hbx-tk-later{color:#52607A;text-align:right}';
		document.head.appendChild(s);
	}

	/* ---------- keep it applied after every redraw ---------- */
	var root = null, busy = false;
	function run() {
		if (!root || busy) { return; }
		busy = true;
		try { decorateDone(root); bar(root, false); cartRows(root); earnAndPerks(root); } catch (x) { /* cosmetic only */ }
		busy = false;
	}
	function start() {
		root = document.getElementById('hvacb-booking');
		if (!root) { return; }
		css();
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true });
		var foot = document.getElementById('hb-fixed-footer');
		if (foot) { new MutationObserver(function () { if (!busy) { run(); } }).observe(foot, { childList: true, subtree: true, characterData: true }); }
		run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* ===== HVACB booking sheet V5 — premium look, display only. Adds small visual helpers; never changes booking logic or state. ===== */
(function () {
	'use strict';
	var cfg = window.HVACB_BOOKING;
	if (!cfg) { return; }
	var root = null, busy = false, SVGNS = 'http://www.w3.org/2000/svg';
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
	function cart() { try { return JSON.parse(window.sessionStorage.getItem('hvacb_cart') || '{}') || {}; } catch (x) { return {}; } }
	var dec = (cfg.currency && cfg.currency.decimals) || 0, unit = Math.pow(10, dec);
	function money(minor) { return cfg.currency.symbol + (minor / unit).toLocaleString(undefined, { minimumFractionDigits: dec, maximumFractionDigits: dec }); }

	/* cart: "N items" at the top right, and an amount at the end of every line */
	function cartLook(r) {
		var sum = r.querySelector('.hb-summary'); if (!sum) { return; }
		var head = sum.querySelector('.hb-summary-head'), c = cart(), n = 0;
		Object.keys(c).forEach(function (id) { n += Math.max(0, +c[id] || 0); });
		if (head && !head.querySelector('.hbv-count') && n > 0) {
			head.appendChild(el('span', 'hbv-count', n + ' ' + (n === 1 ? (cfg.i18n.item || 'item') : (cfg.i18n.items || 'items'))));
		}
		sum.querySelectorAll('.hb-cart-item:not(.hb-cart-gift)').forEach(function (li) {
			if (li.querySelector('.hbv-am')) { return; }
			var plus = li.querySelector('button[data-k^="plus-"]'); if (!plus) { return; }
			var id = plus.getAttribute('data-k').slice(5), l = (cfg.lines || {})[id], q = +c[id] || 0;
			if (!l || !q || l.mode === 'estimate') { return; }
			li.appendChild(el('span', 'hbv-am', money((+l.price || 0) * q)));
		});
	}

	/* service plan: "Use my Plan | (2 visits left)" — the visits left in red after a divider */
	function planLook(r) {
		r.querySelectorAll('.hb-plan strong').forEach(function (s) {
			if (s.getAttribute('data-v5')) { return; }
			var m = /^([\s\S]*?)\s*\(([^()]*\bleft\b[^()]*)\)\s*$/.exec(s.textContent);
			s.setAttribute('data-v5', '1');
			if (!m || !m[1]) { return; }
			s.textContent = '';
			s.appendChild(document.createTextNode(m[1]));
			s.appendChild(el('i', 'hbv-vb'));
			s.appendChild(el('span', 'hbv-left', '(' + m[2] + ')'));
		});
	}

	/* rewards: points as a − / + stepper with a short "Max" button */
	function rewardsLook(r) {
		var inp = r.querySelector('input[data-k="loyalty-points"]');
		if (inp && !inp.parentNode.classList.contains('hbv-step')) {
			var max = Math.max(0, +inp.getAttribute('max') || 0), st = max >= 100 ? 10 : 1;
			var wrap = el('div', 'hbv-step');
			function bump(d) {
				var v = Math.max(0, Math.min(max, (Math.floor(+inp.value) || 0) + d));
				inp.value = String(v);
				inp.dispatchEvent(new Event('change', { bubbles: true }));
			}
			var minus = el('button', 'hbv-stepbtn', '−'), plus = el('button', 'hbv-stepbtn', '+');
			minus.type = 'button'; plus.type = 'button';
			minus.setAttribute('aria-label', 'Use fewer'); plus.setAttribute('aria-label', 'Use more');
			minus.addEventListener('click', function () { bump(-st); });
			plus.addEventListener('click', function () { bump(st); });
			inp.parentNode.insertBefore(wrap, inp);
			wrap.appendChild(minus); wrap.appendChild(inp); wrap.appendChild(plus);
		}
		r.querySelectorAll('.hb-points-row .hb-btn').forEach(function (b) {
			if (/use the most/i.test(b.textContent)) { b.setAttribute('title', 'Use the most I can'); b.setAttribute('aria-label', 'Use the most I can'); b.textContent = 'Max'; }
		});
	}

	/* UPI card: the phone number's copy button sits in its own row, like the UPI ID */
	function upiLook(r) {
		r.querySelectorAll('.hb-paycard .hb-upi-id').forEach(function (row) {
			var nxt = row.nextElementSibling;
			if (nxt && nxt.tagName === 'BUTTON' && /copy phone/i.test(nxt.textContent) && !row.contains(nxt)) { row.appendChild(nxt); }
		});
	}

	/* "What you will receive": the rewards this booking brings, gathered in one panel at the end of the form */
	function ico(path) {
		var s = document.createElementNS(SVGNS, 'svg');
		s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('fill', 'none'); s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-width', '1.8');
		s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round'); s.setAttribute('aria-hidden', 'true'); s.innerHTML = path;
		return s;
	}
	var ICON = {
		points: '<circle cx="12" cy="12" r="9"/><path d="M12 7v10M9 10h4.5a1.8 1.8 0 010 3.6H9"/>',
		cash: '<rect x="3" y="6" width="18" height="12" rx="2.5"/><circle cx="12" cy="12" r="2.6"/>',
		card: '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M8 12l2.5 2.5L16 9"/>',
		star: '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>'
	};
	function tile(kind, big, small) {
		var t = el('div', 'hbv-tile'); t.appendChild(ico(ICON[kind])); t.appendChild(el('b', '', big)); t.appendChild(el('span', '', small)); return t;
	}
	function receive(r) {
		var api = window.HVACB_REWARDS_API, old = r.querySelector('.hbv-recv');
		var blocks = r.querySelectorAll(':scope > .hb-block'), last = blocks[blocks.length - 1];
		var tiles = [], next = '', pts = null, perks = [];
		try { pts = api && api.earnPoints ? api.earnPoints() : null; perks = api && api.perks ? api.perks() : []; } catch (x) { /* display only */ }
		if (r.querySelector('.hb-done') || !last || !r.querySelector('.hb-summary .hb-cart-items')) { if (old) { old.remove(); } return; }
		var pointWord = (cfg.loyalty && (pts === 1 ? cfg.loyalty.point : cfg.loyalty.points)) || 'points';
		if (pts > 0) { tiles.push(['points', '+' + pts, 'Reward ' + pointWord]); }
		perks.forEach(function (p) {
			if (p.kind === 'milestone') {
				if (p.now) { var cm = /^(.*?)\s+(cashback credit.*)$/i.exec(p.now); tiles.push(['cash', cm ? cm[1] : p.now, cm ? cm[2] : 'After this visit']); }
				if (p.later) { next = p.later + ' at visit ' + p.laterAt; }
			} else if (p.kind === 'seasonal') {
				tiles.push([/scratch/i.test(p.sub || '') ? 'card' : 'star', p.badge || p.title, /scratch/i.test(p.sub || '') ? 'Scratch card' : p.title]);
			} else if (p.kind === 'growth') {
				tiles.push(['star', p.badge || p.title, p.title]);
			}
		});
		var key = JSON.stringify([tiles, next]);
		if (!tiles.length) { if (old) { old.remove(); } return; }
		if (old && old.getAttribute('data-v') === key && old.previousElementSibling === last) { return; }
		if (old) { old.remove(); }
		var box = el('section', 'hbv-recv'); box.setAttribute('data-v', key);
		box.appendChild(el('h3', '', 'What you will receive'));
		var grid = el('div', 'hbv-tiles'); grid.style.marginTop = '16px';
		tiles.forEach(function (t) { grid.appendChild(tile(t[0], t[1], t[2])); });
		box.appendChild(grid);
		if (next) { box.appendChild(el('p', 'hbv-next', 'Next visit: ' + next)); }
		last.parentNode.insertBefore(box, last.nextSibling);
	}

	function run() {
		if (!root || busy) { return; }
		busy = true;
		try { cartLook(root); planLook(root); rewardsLook(root); upiLook(root); receive(root); } catch (x) { /* look only */ }
		busy = false;
	}
	function start() {
		root = document.getElementById('hvacb-booking'); if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true });
		run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* ===== HVACB booking sheet V5b — "What you will receive" on the booked screen (after payment and WhatsApp). Display only. ===== */
(function () {
	'use strict';
	var cfg = window.HVACB_BOOKING;
	if (!cfg || !cfg.rest) { return; }
	var snap = null, root = null, busy = false, SVGNS = 'http://www.w3.org/2000/svg';
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
	var ICON = {
		points: '<circle cx="12" cy="12" r="9"/><path d="M12 7v10M9 10h4.5a1.8 1.8 0 010 3.6H9"/>',
		cash: '<rect x="3" y="6" width="18" height="12" rx="2.5"/><circle cx="12" cy="12" r="2.6"/>',
		card: '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M8 12l2.5 2.5L16 9"/>',
		star: '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>'
	};
	function ico(path) {
		var s = document.createElementNS(SVGNS, 'svg');
		s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('fill', 'none'); s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-width', '1.8');
		s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round'); s.setAttribute('aria-hidden', 'true'); s.innerHTML = path;
		return s;
	}
	/* what this booking brings, worked out from the same figures the rewards tracker uses (read while the cart still exists) */
	function compute() {
		var api = window.HVACB_REWARDS_API, tiles = [], next = '', pts = null, perks = [];
		try { pts = api && api.earnPoints ? api.earnPoints() : null; perks = api && api.perks ? api.perks() : []; } catch (x) { return { tiles: [], next: '' }; }
		var pointWord = (cfg.loyalty && (pts === 1 ? cfg.loyalty.point : cfg.loyalty.points)) || 'points';
		if (pts > 0) { tiles.push(['points', '+' + pts, 'Reward ' + pointWord]); }
		perks.forEach(function (p) {
			if (p.kind === 'milestone') {
				if (p.now) { var cm = /^(.*?)\s+(cashback credit.*)$/i.exec(p.now); tiles.push(['cash', cm ? cm[1] : p.now, cm ? cm[2] : 'After this visit']); }
				if (p.later) { next = p.later + ' at visit ' + p.laterAt; }
			} else if (p.kind === 'seasonal') {
				var sc = /scratch/i.test(p.sub || '');
				tiles.push([sc ? 'card' : 'star', p.badge || p.title, sc ? 'Scratch card' : p.title]);
			} else if (p.kind === 'growth') {
				tiles.push(['star', p.badge || p.title, p.title]);
			}
		});
		return { tiles: tiles, next: next };
	}
	var realFetch = window.fetch;
	if (typeof realFetch === 'function') {
		window.fetch = function (url, init) {
			try {
				var u = String(url || ''), base = cfg.rest + '/bookings';
				if (u.indexOf(base) === 0 && u.slice(base.length).charAt(0) !== '/' && init && String(init.method || '').toUpperCase() === 'POST') { snap = compute(); }
			} catch (e) { /* never get in the way of the booking */ }
			return realFetch.apply(this, arguments);
		};
	}
	function build() {
		var box = el('section', 'hbv-final'); box.setAttribute('data-v', JSON.stringify(snap));
		box.appendChild(el('h3', '', 'What you will receive'));
		var grid = el('div', 'hbv-tiles');
		snap.tiles.forEach(function (t) {
			var d = el('div', 'hbv-tile'); d.appendChild(ico(ICON[t[0]])); d.appendChild(el('b', '', t[1])); d.appendChild(el('span', '', t[2])); grid.appendChild(d);
		});
		box.appendChild(grid);
		if (snap.next) { box.appendChild(el('p', 'hbv-next', 'Next visit: ' + snap.next)); }
		return box;
	}
	function run() {
		if (!root || busy) { return; }
		busy = true;
		try {
			var old = root.querySelector('.hbv-final'), dones = root.querySelectorAll('.hb-done');
			if (!dones.length || !snap || !snap.tiles.length) { if (old) { old.remove(); } }
			else {
				if (!old || old.getAttribute('data-v') !== JSON.stringify(snap)) { if (old) { old.remove(); } old = build(); }
				var bar = dones[dones.length - 1];
				if (bar.previousElementSibling !== old) { bar.parentNode.insertBefore(old, bar); }   // always after the payment card and the WhatsApp step
			}
		} catch (x) { /* look only */ }
		busy = false;
	}
	function start() {
		root = document.getElementById('hvacb-booking'); if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true });
		run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* ===== HVACB booking sheet V5c — steadier date picking on phones. The sheet is rebuilt on every change; iOS reports a "change" on every spin of the date wheel, so each spin rebuilt the field (flicker) and restarted the time check. Now the date is applied once the picker settles. ===== */
(function () {
	'use strict';
	var root = null, timer = 0, pending = null, passing = false;
	var IOS = /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
	function field() { return root && root.querySelector('input[data-k="date"]'); }
	function apply() {
		clearTimeout(timer); timer = 0;
		if (pending === null) { return; }
		var v = pending; pending = null;
		var f = field(); if (!f) { return; }
		if (f.value !== v) { f.value = v; }
		passing = true;
		try { f.dispatchEvent(new Event('change', { bubbles: true })); } finally { passing = false; }
	}
	function start() {
		root = document.getElementById('hvacb-booking'); if (!root) { return; }
		// hold back the date until it has stopped changing (or the picker is closed)
		root.addEventListener('change', function (e) {
			var t = e.target;
			if (passing || !t || !t.matches || !t.matches('input[data-k="date"]')) { return; }
			e.stopImmediatePropagation();
			pending = t.value;
			clearTimeout(timer);
			timer = setTimeout(apply, 650);
		}, true);
		root.addEventListener('focusout', function (e) {
			if (e.target && e.target.matches && e.target.matches('input[data-k="date"]') && pending !== null) { apply(); }
		}, true);
		// iOS already opens its own picker on tap; opening it a second time made it flash
		if (IOS) {
			root.addEventListener('click', function (e) {
				if (e.target && e.target.matches && e.target.matches('input[data-k="date"]')) { e.stopImmediatePropagation(); }
			}, true);
		}
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* ===== HVACB booking sheet V5d — (1) calendar/time pickers stay closed after a choice on phones, (2) loyalty milestone as the sheet header, (3) one "Your savings" panel for service plan + rewards. Display and clicks only; the booking logic is untouched. ===== */
(function () {
	'use strict';
	var cfg = window.HVACB_BOOKING || {};
	var root = null, sheet = null, busy = false, applying = false;
	var TOUCH = (window.matchMedia && window.matchMedia('(pointer:coarse)').matches) || /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
	var SVGNS = 'http://www.w3.org/2000/svg';
	function flag(size) {
		var s = document.createElementNS(SVGNS, 'svg'); s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('width', size); s.setAttribute('height', size);
		s.setAttribute('fill', 'none'); s.setAttribute('stroke', '#1D3FBF'); s.setAttribute('stroke-width', '2.2'); s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round'); s.setAttribute('aria-hidden', 'true');
		s.innerHTML = '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>'; return s;
	}

	/* (1) After a date or time is chosen on a phone, let go of the field. The sheet is rebuilt after every change and puts the cursor back
	   where it was; on iOS that "cursor back" opens the picker again, once for every rebuild. */
	function letGo(e) {
		var t = e.target;
		if (!TOUCH || !t || !t.matches || !t.matches('select[data-k], input[type="date"][data-k]')) { return; }
		try { t.blur(); } catch (x) { /* nothing to release */ }
	}

	/* (2) Loyalty milestone as the header. Reads the milestone card the sheet already draws, so it always shows what the sheet works out. */
	function reward(s) {
		return String(s || '').split(' + ').map(function (p) {
			p = p.trim();
			var c = /^(\S+)\s+cashback credit/i.exec(p);
			if (c) { return '+' + c[1].replace(/([.,]\d*?)0+$/, '$1').replace(/[.,]$/, '') + ' cashback'; }
			if (/^\d/.test(p)) { return '+' + p; }
			return p;
		}).join(' + ');
	}
	function milestoneData() {
		var m = root.querySelector('#hb-milestone'); if (!m) { return null; }
		var meta = (m.querySelector('.hb-ms-meta') || {}).textContent || '', mm = /(\d+)(?:\D+(\d+))?/.exec(meta);
		var b = m.querySelector('.hb-ms-foot b'), lt = m.querySelector('.hb-ms-later'), lm = lt && /^(.*)\s+at visit\s+(\d+)\s*$/i.exec(lt.textContent);
		if (!mm || (!b && !lm)) { return null; }
		return { n: +mm[1], of: lm ? +lm[2] : 0, now: b ? reward(b.textContent) : '', later: lm ? reward(lm[1]) : '' };
	}
	function hero(d) {
		var box = el('div', 'hbv-hero'); box.setAttribute('role', 'group'); box.setAttribute('aria-label', 'Complete your booking'); box.setAttribute('data-v', JSON.stringify(d));
		var tile = el('span', 'hbv-hero-ico'); tile.appendChild(flag(22)); box.appendChild(tile);
		var tx = el('div', 'hbv-hero-tx'), h = el('strong', 'hbv-hero-h'), sub = el('span', 'hbv-hero-s');
		if (d.now) {
			h.appendChild(el('b', 'hbv-pts', d.now)); h.appendChild(document.createTextNode(' this visit'));
			if (d.later) { sub.appendChild(el('b', 'hbv-amb', d.later.replace(/^\+/, '+') + ' more')); sub.appendChild(document.createTextNode(' at visit ' + d.of)); } else { sub.textContent = 'Added after your visit'; }
		} else {
			h.appendChild(document.createTextNode('Unlock ')); h.appendChild(el('b', 'hbv-pts', d.later)); h.appendChild(document.createTextNode(' at visit ' + d.of));
			var left = d.of - d.n; sub.textContent = left === 1 ? 'You are on visit ' + d.n + ' · your next visit unlocks it' : 'You are on visit ' + d.n + ' · ' + left + ' more to go';
		}
		tx.appendChild(h); tx.appendChild(sub); box.appendChild(tx);
		if (d.of > d.n - 1 && d.of <= 6 && d.later) {
			var trk = el('div', 'hbv-trk');
			for (var i = 1; i <= d.of; i++) {
				if (i > 1) { trk.appendChild(el('i', 'hbv-ln' + (i <= d.n ? ' on' : ''))); }
				trk.appendChild(el('span', 'hbv-dot' + (i < d.n ? ' on' : '') + (i === d.n ? ' cur' : '') + (i === d.of ? ' end' : ''), String(i)));
			}
			box.appendChild(trk);
		}
		return box;
	}
	function header() {
		var head = sheet && sheet.querySelector('.hb-sheet-heading'); if (!head) { return; }
		var d = root.querySelector('.hb-done') ? null : milestoneData(), old = head.querySelector('.hbv-hero');
		if (!d) { if (old) { old.remove(); } sheet.classList.remove('hbv-hero-on'); return; }
		var key = JSON.stringify(d);
		if (!old || old.getAttribute('data-v') !== key) { if (old) { old.remove(); } head.appendChild(hero(d)); }
		sheet.classList.add('hbv-hero-on');
	}

	/* (3) Service plan + rewards: one panel, with one tap to apply the best of what the customer holds. */
	function num(s) { var m = /[\d.,]+/.exec(String(s || '').replace(/,/g, '')); return m ? parseFloat(m[0]) || 0 : 0; }
	function moneyFmt(v) {
		var dec = (cfg.currency && cfg.currency.decimals) || 0, d = v % 1 === 0 ? 0 : dec;
		return ((cfg.currency && cfg.currency.symbol) || '') + v.toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: dec });
	}
	function saving(w) {
		var t = 0, p = w.querySelector('#hb-block-plan .hb-plan.is-on small'), r = w.querySelector('#hb-block-rewards .hb-total strong:last-child');
		if (p) { t += num(p.textContent); }
		if (r) { t += num(r.textContent); }
		return t;
	}
	function todo() {
		var out = [], plan = root.querySelector('#hb-block-plan'), rw = root.querySelector('#hb-block-rewards');
		if (plan && !plan.querySelector('input[name="hb-plan"]:checked')) { var pc = plan.querySelector('input[name="hb-plan"]:not(:disabled)'); if (pc) { out.push(pc); } }
		if (rw && !(plan && plan.querySelector('.hb-ok'))) {
			var v = rw.querySelectorAll('input[name="hb-voucher"]:not(:checked):not(:disabled)');
			var single = /One reward can be used/i.test(rw.textContent);
			if (v.length && !(single && rw.querySelector('input[name="hb-voucher"]:checked'))) {
				var best = v[0], bv = -1;
				v.forEach(function (c) { var s = c.closest('label'); var x = s ? num((s.querySelector('small') || {}).textContent) : 0; if (x > bv) { bv = x; best = c; } });
				out.push(single ? best : v[0]);
			}
			var inp = rw.querySelector('input[data-k="loyalty-points"]'), mx = rw.querySelector('.hb-points-row .hb-btn');
			if (inp && mx && String(inp.value || '') !== String(inp.max || '')) { out.push(mx); }
		}
		return out;
	}
	function settle(done) {
		var t0 = Date.now();
		(function tick() {
			var wait = root.querySelector('.hb-rewards') && /Updating|Checking your rewards/.test(root.querySelector('.hb-rewards').textContent);
			if ((!wait && Date.now() - t0 > 450) || Date.now() - t0 > 5000) { done(); } else { setTimeout(tick, 150); }
		})();
	}
	function applyBest(btn) {
		if (applying) { return; }
		applying = true; btn.disabled = true;
		var guard = 0;
		(function step() {
			var next = todo()[0];
			if (!next || ++guard > 8) { applying = false; run(); return; }
			next.click();
			settle(step);
		})();
	}
	function savings() {
		var plan = root.querySelector('#hb-block-plan'), rw = root.querySelector('#hb-block-rewards'), box = root.querySelector('.hbv-save');
		if (!(plan && rw)) { if (box && !box.contains(plan || rw)) { box.remove(); } return; }
		if (!box || !box.contains(plan) || !box.contains(rw)) {
			if (box) { box.remove(); }
			box = el('section', 'hb-block hbv-save'); box.id = 'hb-block-savings';
			var staff = /^Customer/.test((plan.querySelector('.hb-block-title') || {}).textContent || '');
			var hd = el('div', 'hb-block-head'); hd.appendChild(el('p', 'hb-block-title', staff ? 'Customer savings' : 'Your savings'));
			hd.appendChild(el('p', 'hb-block-sub', staff ? 'Optional. The plan pays first, then rewards.' : 'Optional. Your plan pays first, then your rewards.'));
			box.appendChild(hd);
			plan.parentNode.insertBefore(box, plan);
			box.appendChild(plan); box.appendChild(rw);
		}
		var strip = box.querySelector('.hbv-strip'), act = box.querySelector('.hbv-apply'), s = saving(box), left = todo().length;
		if (!strip) { strip = el('div', 'hbv-strip'); strip.appendChild(el('span', '', 'You save')); strip.appendChild(el('b', '', '')); box.appendChild(strip); }
		strip.hidden = !(s > 0); var mt = moneyFmt(s); if (strip.lastChild.textContent !== mt) { strip.lastChild.textContent = mt; }
		if (!act) { act = el('button', 'hb-btn hb-btn-sm hbv-apply', 'Apply best savings'); act.type = 'button'; act.addEventListener('click', function () { applyBest(act); }); box.insertBefore(act, box.querySelector('.hbv-strip')); }
		act.hidden = !left; act.disabled = applying;
	}

	function run() {
		if (!root || busy) { return; }
		busy = true;
		try { header(); savings(); } catch (x) { /* look only */ }
		busy = false;
	}
	function start() {
		root = document.getElementById('hvacb-booking'); sheet = document.getElementById('hvacb-sheet'); if (!root) { return; }
		root.addEventListener('change', letGo, true);
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true });
		run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* ===== HVACB booking sheet V5e — shorter cart and free-service text, QR save button and tidier UPI card. Wording and layout only. ===== */
(function () {
	'use strict';
	var root = null, busy = false;
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
	function trimMoney(s) { return String(s).replace(/([.,]\d*?)0+$/, '$1').replace(/[.,]$/, ''); }

	/* one service at quantity 1: the price is already on the right, so it is not repeated under the name; more than one: "price × quantity" */
	function cart() {
		root.querySelectorAll('.hb-cart-item:not(.hb-cart-gift)').forEach(function (li) {
			var sp = li.querySelector('.hb-cart-item-body > .hb-muted:not(.hb-gift-note)'), q = li.querySelector('.hb-qty > span'); if (!sp || !q || sp.getAttribute('data-hbv')) { return; }
			var qty = parseInt(q.textContent, 10) || 1, t = sp.textContent;
			if (/Recurring|from/i.test(t)) { sp.setAttribute('data-hbv', '1'); return; }
			var parts = t.split(' · '), last = parts[parts.length - 1], isPrice = /\d/.test(last) && /[^\w\s.,·-]/.test(last.replace(/\d|min/g, ''));
			if (!isPrice) { sp.setAttribute('data-hbv', '1'); return; }
			if (qty <= 1) { parts.pop(); } else { parts[parts.length - 1] = last + ' × ' + qty; }
			sp.textContent = parts.join(' · ');
			if (!parts.length) { sp.hidden = true; }
			sp.setAttribute('data-hbv', '1');
		});
	}

	/* free first-booking service: name and worth on one line, the condition on a small second line */
	function gift() {
		var g = root.querySelector('.hb-gift-line'); if (!g || g.getAttribute('data-hbv')) { return; }
		var t = g.textContent.trim(), m = /^(.*?)\s*\(worth\s*([^)]+)\)\s*,?\s*free with this booking\.?\s*(.*)$/i.exec(t), note = '';
		if (m) {
			g.textContent = m[1] + ' · worth ' + trimMoney(m[2]); note = m[3].replace(/\.$/, '');
		} else {
			var n = /^(.*?),?\s*free with this booking\.?\s*(.*)$/i.exec(t);
			if (n) { g.textContent = n[1]; note = n[2].replace(/\.$/, ''); }
		}
		g.title = t;
		if (note) { g.parentNode.appendChild(el('small', 'hbv-gift-note', note)); }
		g.setAttribute('data-hbv', '1');
	}

	/* payment card: QR on the left with a save button, UPI ID and phone beside it */
	function saveQr(img, btn) {
		var src = img.currentSrc || img.src, fail = function () { try { window.open(src, '_blank'); } catch (x) { /* nothing more to try */ } };
		try {
			fetch(src).then(function (r) { return r.blob(); }).then(function (b) {
				var file = new File([b], 'upi-qr.png', { type: b.type || 'image/png' });
				if (navigator.canShare && navigator.canShare({ files: [file] }) && navigator.share) { return navigator.share({ files: [file], title: 'UPI QR code' }); }
				var a = document.createElement('a'); a.href = URL.createObjectURL(b); a.download = 'upi-qr.png'; document.body.appendChild(a); a.click(); a.remove();
				setTimeout(function () { URL.revokeObjectURL(a.href); }, 4000);
			}).catch(function (e) { if (!e || e.name !== 'AbortError') { fail(); } });
		} catch (x) { fail(); }
	}
	function pay() {
		var card = root.querySelector('.hb-paycard'); if (!card || card.querySelector('.hbv-payrow')) { return; }
		var img = card.querySelector('.hb-upi-qr'), ids = card.querySelectorAll('.hb-upi-id'); if (!img || !ids.length) { return; }
		var row = el('div', 'hbv-payrow'), qc = el('div', 'hbv-qrcol'), ic = el('div', 'hbv-idcol');
		img.parentNode.insertBefore(row, img);
		qc.appendChild(img);
		var sv = el('button', 'hb-btn hb-btn-sm hbv-qrsave', 'Save QR'); sv.type = 'button'; sv.addEventListener('click', function () { saveQr(img, sv); }); qc.appendChild(sv);
		row.appendChild(qc); row.appendChild(ic);
		ids.forEach(function (n, i) { ic.appendChild(el('span', 'hbv-cap', i ? 'UPI phone number' : 'Pay to this UPI ID')); ic.appendChild(n); });
	}
	function run() {
		if (!root || busy) { return; }
		busy = true;
		try { cart(); gift(); pay(); } catch (x) { /* look only */ }
		busy = false;
	}
	function start() {
		root = document.getElementById('hvacb-booking'); if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true });
		run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* ===== HVACB booking sheet V5f — iPhone date field: apply the date when the picker closes (iOS fills in today's date as soon as the field is tapped; applying it then rebuilt the sheet and shut the picker). ===== */
(function () {
	'use strict';
	var TOUCH = (window.matchMedia && window.matchMedia('(pointer:coarse)').matches) || /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
	if (!TOUCH) { return; }
	var held = null, mine = false;
	function isDate(t) { return !!(t && t.matches && t.matches('input[type="date"][data-k="date"]')); }
	// while the picker is open, keep every "change" away from the sheet, and remember the latest date
	document.addEventListener('change', function (e) {
		if (mine || !e.isTrusted || !isDate(e.target)) { return; }
		e.stopImmediatePropagation();
		held = e.target.value || held;
	}, true);
	// when it closes, hand over the final date once
	document.addEventListener('focusout', function (e) {
		var f = e.target; if (!isDate(f) || held === null) { return; }
		var v = held; held = null;
		if (!v) { return; }
		if (f.value !== v) { f.value = v; }
		mine = true;
		try { f.dispatchEvent(new Event('change', { bubbles: true })); } finally { mine = false; }
	}, true);
})();

/* ===== HVACB booking sheet V5g — (1) header also for customers whose visit count is not confirmed yet, (2) "What you will receive" as step 2 on the booked screen, (3) choose-your-UPI-app buttons on phones, a QR hint on desktop. Display and links only. ===== */
(function () {
	'use strict';
	var cfg = window.HVACB_BOOKING || {};
	var root = null, sheet = null, busy = false, snap = null, SVGNS = 'http://www.w3.org/2000/svg';
	var UA = navigator.userAgent, IOS = /iPhone|iPad|iPod/.test(UA) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
	var MOBILE = /Android|iPhone|iPad|iPod/i.test(UA) || IOS;
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }

	/* (1) milestone header when the customer is known but not verified yet */
	function heroB() {
		var head = sheet && sheet.querySelector('.hb-sheet-heading'); if (!head) { return; }
		var tx = !root.querySelector('.hb-done') && root.querySelector('#hb-milestone .hb-ms-text'), old = head.querySelector('.hbv-heroB');
		if (!tx || head.querySelector('.hbv-hero')) { if (old) { old.remove(); } sheet.classList.remove('hbv-heroB-on'); return; }
		if (!old) {
			var staff = /^Existing customer/.test(tx.textContent), box = el('div', 'hbv-heroB'); box.setAttribute('role', 'group'); box.setAttribute('aria-label', 'Complete your booking');
			var tile = el('span', 'hbv-hero-ico'), s = document.createElementNS(SVGNS, 'svg');
			s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('width', '22'); s.setAttribute('height', '22'); s.setAttribute('fill', 'none'); s.setAttribute('stroke', '#1D3FBF'); s.setAttribute('stroke-width', '2.2'); s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round'); s.setAttribute('aria-hidden', 'true'); s.innerHTML = '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>';
			tile.appendChild(s); box.appendChild(tile);
			var t = el('div', 'hbv-hero-tx'); t.appendChild(el('strong', 'hbv-hero-h', 'Your loyalty rewards')); t.appendChild(el('span', 'hbv-hero-s', staff ? tx.textContent : 'Confirm your email to see your next reward')); box.appendChild(t);
			head.appendChild(box);
		}
		sheet.classList.add('hbv-heroB-on');
	}

	/* (2) what this booking brings, read while the cart is still on screen */
	function compute() {
		var api = window.HVACB_REWARDS_API, tiles = [], next = '', pts = null, perks = [], gotMs = false;
		try { pts = api && api.earnPoints ? api.earnPoints() : null; perks = api && api.perks ? api.perks() : []; } catch (x) { /* fall back to the page */ }
		if (typeof pts !== 'number') { var chip = root.querySelector('.hbx-earn-chip'), n = chip && /(\d+)/.exec(chip.textContent); pts = n ? +n[1] : 0; }
		var word = (cfg.loyalty && (pts === 1 ? cfg.loyalty.point : cfg.loyalty.points)) || 'points';
		if (pts > 0) { tiles.push(['points', '+' + pts, 'Reward ' + word]); }
		(perks || []).forEach(function (p) {
			if (p.kind === 'milestone') {
				gotMs = true;
				if (p.now) { var cm = /^(.*?)\s+(cashback credit.*)$/i.exec(p.now); tiles.push(['cash', cm ? cm[1] : p.now, cm ? cm[2] : 'After this visit']); }
				if (p.later) { next = p.later + ' at visit ' + p.laterAt; }
			} else if (p.kind === 'seasonal') {
				var sc = /scratch/i.test(p.sub || ''); tiles.push([sc ? 'card' : 'star', p.badge || p.title, sc ? 'Scratch card' : p.title]);
			} else if (p.kind === 'growth') { tiles.push(['star', p.badge || p.title, p.title]); }
		});
		if (!gotMs) {
			var b = root.querySelector('#hb-milestone .hb-ms-foot b'), lt = root.querySelector('#hb-milestone .hb-ms-later');
			if (b) { var c2 = /^(.*?)\s+(cashback credit.*)$/i.exec(b.textContent); tiles.push(['cash', c2 ? c2[1] : b.textContent, c2 ? c2[2] : 'After this visit']); }
			if (lt) { next = lt.textContent.trim(); }
		}
		return { tiles: tiles, next: next };
	}
	var ICON = {
		points: '<circle cx="12" cy="12" r="9"/><path d="M12 7v10M9 10h4.5a1.8 1.8 0 010 3.6H9"/>',
		cash: '<rect x="3" y="6" width="18" height="12" rx="2.5"/><circle cx="12" cy="12" r="2.6"/>',
		card: '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M8 12l2.5 2.5L16 9"/>',
		star: '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>'
	};
	function build() {
		var box = el('section', 'hbv-rcv'); box.appendChild(el('h3', '', 'What you will receive'));
		var grid = el('div', 'hbv-tiles');
		snap.tiles.forEach(function (t) {
			var d = el('div', 'hbv-tile'), s = document.createElementNS(SVGNS, 'svg');
			s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('fill', 'none'); s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-width', '1.8'); s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round'); s.setAttribute('aria-hidden', 'true'); s.innerHTML = ICON[t[0]];
			d.appendChild(s); d.appendChild(el('b', '', t[1])); d.appendChild(el('span', '', t[2])); grid.appendChild(d);
		});
		box.appendChild(grid);
		if (snap.next) { box.appendChild(el('p', 'hbv-next', 'Next visit: ' + snap.next)); }
		return box;
	}
	function receive() {
		var done = root.querySelector('.hb-done'), old = root.querySelector('.hbv-rcv');
		if (!done) { var c = compute(); if (c.tiles.length) { snap = c; } if (old) { old.remove(); } return; }
		if (!snap || !snap.tiles.length) { return; }
		if (!old) { var bar = root.querySelector('.hb-done.hbx-bar') || done; bar.parentNode.insertBefore(build(), bar); }
	}

	/* (3) UPI app choice */
	function upi() {
		var card = root.querySelector('.hb-paycard'), a = card && card.querySelector('[data-k="upi-open"]'); if (!a || card.querySelector('.hbv-apps, .hbv-scan')) { return; }
		var hint = a.nextElementSibling; if (hint && !/^P$/.test(hint.tagName)) { hint = null; }
		var link = a.getAttribute('href') || '', q = link.indexOf('?') > -1 ? link.slice(link.indexOf('?')) : '';
		if (!MOBILE) {
			a.hidden = true; if (hint) { hint.hidden = true; }
			card.insertBefore(el('p', 'hbv-scan', 'Scan the QR code with any UPI app on your phone.'), a); return;
		}
		var apps = [['Google Pay', IOS ? 'gpay://upi/pay' : 'tez://upi/pay'], ['PhonePe', 'phonepe://pay'], ['Paytm', 'paytmmp://pay'], ['BHIM', 'upi://pay']];
		var box = el('div', 'hbv-apps'); box.appendChild(el('span', 'hbv-cap', 'Pay with your UPI app'));
		var grid = el('div', 'hbv-appgrid');
		apps.forEach(function (x) { var b = el('a', 'hb-btn hb-btn-sm hbv-app', x[0]); b.href = q ? x[1] + q : link; grid.appendChild(b); });
		a.textContent = 'Other UPI apps'; a.className = 'hb-btn hb-btn-sm hbv-app'; grid.appendChild(a);
		box.appendChild(grid); card.insertBefore(box, hint || card.querySelector('[data-k="paid"]'));
		if (hint) { hint.textContent = 'Or scan the QR code, or pay to the UPI ID above.'; }
	}

	function phoneLabel() {
		root.querySelectorAll('.hbv-idcol p.hb-upi-id').forEach(function (p) { var n = p.firstChild; if (n && n.nodeType === 3 && /UPI phone/i.test(n.nodeValue)) { n.nodeValue = ''; } });
	}
	function run() {
		if (!root || busy) { return; }
		busy = true;
		try { heroB(); receive(); upi(); phoneLabel(); } catch (x) { /* look only */ }
		busy = false;
	}
	function start() {
		root = document.getElementById('hvacb-booking'); sheet = document.getElementById('hvacb-sheet'); if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true });
		run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* V5h: single UPI button; Pay/Done clarity */
(function () {
	'use strict';
	var root, busy = false, MOBILE = /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent) || (navigator.maxTouchPoints > 1 && /Mac/.test(navigator.platform));
	function el(t, c, x) { var e = document.createElement(t); if (c) { e.className = c; } if (x != null) { e.textContent = x; } return e; }
	function upiOne() {
		var card = root.querySelector('.hb-paycard'), a = card && card.querySelector('[data-k="upi-open"]'); if (!a || !MOBILE) { return; }
		var box = card.querySelector('.hbv-apps');
		if (box) { box.parentNode.insertBefore(a, box); box.remove(); }
		if (!card.querySelector('.hbv-scan')) { var m = el('span', 'hbv-scan'); m.hidden = true; card.insertBefore(m, card.firstChild); }
		if (a.getAttribute('data-hbh') !== '1') { a.setAttribute('data-hbh', '1'); a.className = 'hb-btn hb-btn-submit hbv-upi1'; }
		if (a.textContent !== 'Pay via your UPI app') { a.textContent = 'Pay via your UPI app'; }
		var h = a.nextElementSibling;
		if (h && h.tagName === 'P' && h.textContent !== 'Or scan the QR code, or pay to the UPI ID above.') { h.textContent = 'Or scan the QR code, or pay to the UPI ID above.'; }
	}
	function doneClarity() {
		var btn = root.querySelector('[data-k="done-close"]'); if (!btn) { return; }
		var unpaid = !!root.querySelector('.hb-paycard [data-k="paid"]');
		var want = unpaid ? 'Done without paying' : 'Done';
		if (btn.textContent !== want) { btn.textContent = want; }
		var bar = btn.parentNode, note = bar.querySelector('.hbv-donenote');
		if (unpaid && !note) { bar.insertBefore(el('p', 'hbv-donenote', "Not paid yet? Tap “I have paid” above after paying. You can’t mark it paid once you leave this screen."), btn); }
		if (!unpaid && note) { note.remove(); }
	}
	function run() { if (!root || busy) { return; } busy = true; try { upiOne(); doneClarity(); } catch (x) { } busy = false; }
	function start() {
		root = document.getElementById('hvacb-booking'); if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true }); run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* V5i: iOS UPI app panel, iOS date display, unpaid Done note */
(function () {
	'use strict';
	var root, busy = false, iosOpen = false;
	var IOS = /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.maxTouchPoints > 1 && /Mac/.test(navigator.platform));
	function el(t, c, x) { var e = document.createElement(t); if (c) { e.className = c; } if (x != null) { e.textContent = x; } return e; }
	if (IOS) { document.documentElement.classList.add('hbv-ios'); }
	function iosUpi() {
		if (!IOS) { return; }
		var card = root.querySelector('.hb-paycard'), a = card && card.querySelector('[data-k="upi-open"]'); if (!a || card.querySelector('.hbv-ipanel')) { return; }
		var link = a.getAttribute('href') || '', q = link.indexOf('?') > -1 ? link.slice(link.indexOf('?')) : ''; if (!q) { return; }
		var apps = [['Google Pay', 'tez://upi/pay'], ['PhonePe', 'phonepe://pay'], ['Paytm', 'paytmmp://upi/pay'], ['BHIM', 'bhim://upi/pay'], ['CRED', 'credpay://upi/pay'], ['Other UPI app', 'upi://pay']];
		var p = el('div', 'hbv-ipanel' + (iosOpen ? ' is-open' : ''));
		p.appendChild(el('span', 'hbv-cap', 'Choose your UPI app'));
		var g = el('div', 'hbv-igrid');
		apps.forEach(function (x) { var b = el('a', 'hb-btn hb-btn-sm hbv-iapp', x[0]); b.href = x[1] + q; g.appendChild(b); });
		p.appendChild(g);
		p.appendChild(el('p', 'hbv-ihelp', 'An app opens only if it is installed on this iPhone. If nothing happens, copy the UPI ID above or save the QR code and pay from inside your UPI app.'));
		a.parentNode.insertBefore(p, a.nextSibling);
		a.setAttribute('aria-expanded', iosOpen ? 'true' : 'false');
		a.addEventListener('click', function (e) { e.preventDefault(); iosOpen = !iosOpen; p.classList.toggle('is-open', iosOpen); a.setAttribute('aria-expanded', iosOpen ? 'true' : 'false'); });
	}
	var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	function dateShow() {
		if (!IOS) { return; }
		root.querySelectorAll('input[data-k="date"]').forEach(function (inp) {
			var lab = inp.parentNode; if (!lab || lab.tagName !== 'LABEL') { return; }
			lab.classList.add('hbv-dwrap');
			var s = lab.querySelector('.hbv-dshow'); if (!s) { s = el('span', 'hbv-dshow'); s.setAttribute('aria-hidden', 'true'); lab.appendChild(s); }
			var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(inp.value || ''), t = m ? (+m[3]) + ' ' + MON[+m[2] - 1] + ' ' + m[1] : 'Select date';
			if (s.textContent !== t) { s.textContent = t; }
			s.classList.toggle('is-empty', !m);
		});
		root.querySelectorAll('select[data-k="time"] option[value=""]').forEach(function (o) { if (o.textContent === 'Choose a date first') { o.textContent = 'Pick a date'; } });
	}
	function doneNote() {
		var n = root.querySelector('.hbv-donenote'), w = 'You can’t mark it paid after you leave this screen.';
		if (n && n.textContent !== w) { n.textContent = w; }
	}
	function run() { if (!root || busy) { return; } busy = true; try { iosUpi(); dateShow(); doneNote(); } catch (x) { } busy = false; }
	function start() {
		root = document.getElementById('hvacb-booking'); if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true }); run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();

/* V5j: show information only when it makes sense */
(function () {
	'use strict';
	var root, busy = false;
	function off(n, v) { if (n) { n.classList.toggle('hbv-off', !!v); } }
	function details() {
		var d = root.querySelector('#hb-block-details'); if (!d) { return; }
		var sub = d.querySelector('.hb-block-sub');
		var okLine = [].slice.call(d.querySelectorAll('p.hb-muted')).filter(function (p) { return /^Email verified\./.test(p.textContent); })[0];
		var codeLine = [].slice.call(d.querySelectorAll('p.hb-muted')).filter(function (p) { return /^Enter the code sent to your email/.test(p.textContent); })[0];
		if (codeLine) { off(codeLine, !d.querySelector('input[data-k="otp"]')); }
		if (okLine) {
			off(okLine, true);
			if (sub && sub.textContent !== 'Email verified. Check your details below.') { sub.textContent = 'Email verified. Check your details below.'; }
		}
	}
	function address() {
		var a = root.querySelector('#hb-block-address'); if (!a) { return; }
		var sub = a.querySelector('.hb-block-sub'); if (!sub) { return; }
		var t = a.querySelector('.hb-saved-address') ? 'Service address — you can change it for this booking' : 'Enter the address where we should do the work.';
		if (sub.textContent !== t) { sub.textContent = t; }
	}
	function payNow() {
		var s = root.querySelector('#hb-payment-summary'); if (!s) { return; }
		var plan = s.querySelector('.hb-payment-plan'); if (!plan) { return; }
		var rows = plan.querySelectorAll('.hb-row');
		var total = [].slice.call(s.querySelectorAll('.hb-row')).filter(function (r) { return !plan.contains(r) && /^\s*Total\b/i.test(r.textContent); })[0];
		var val = function (r) { var n = r && r.lastElementChild; return n ? n.textContent.trim() : ''; };
		var same = rows.length === 1 && !!total && /Paying now/i.test(rows[0].textContent) && val(rows[0]) !== '' && val(rows[0]) === val(total);
		off(plan, same);
	}
	function run() { if (!root || busy) { return; } busy = true; try { details(); address(); payNow(); } catch (x) { } busy = false; }
	function start() {
		root = document.getElementById('hvacb-booking'); if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true }); run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
