/*
 * HVACB booking sheet: what this booking earns or unlocks. Loads after booking.js and only ADDS to it.
 *  - a reward tracker docked above the total: milestone circles (free first-booking service, spend levels),
 *    one line saying what to add for the next one, and a tap-to-open list of what each gives and when
 *  - one line under the referral code field saying what the code gives
 * A team member booking for a customer sees the spend levels only (the free first-booking service, loyalty milestones, points and perks need the customer's own history).
 * It reads the cart from sessionStorage and the rewards answer by watching fetch, like booking-extras.js.
 * Display only: the free service is added, and credits and points are awarded, by the server.
 * Also exposes window.HVACB_REWARDS_API so booking-extras.js can show the exact points, loyalty lines and perk tickets.
 */
(function () {
	'use strict';
	var cfg = window.HVACB_BOOKING;
	var plan = cfg && cfg.rewardPlan;
	if (!cfg || !plan || !plan.enabled) { return; }
	var staff = !!cfg.staffMode;   // a team member booking for a customer: spend levels only
	var dec = (cfg.currency && cfg.currency.decimals) || 0, unit = Math.pow(10, dec);
	var wordOne = (cfg.loyalty && cfg.loyalty.point) || 'point', wordMany = (cfg.loyalty && cfg.loyalty.points) || 'points';
	var quote = null, quoteEmail = '';   // last /loyalty/booking-quote answer, and the email it was asked for
	var tax = null;                      // last /booking-tax-preview answer: which services the SERVER included free, and for which cart
	var open = false;                    // tracker details open
	var qSeq = 0, tSeq = 0;   // answers that arrive out of order must not overwrite newer ones
	var root = null, busy = false;

	function cartKey() { try { return window.sessionStorage.getItem('hvacb_cart') || '{}'; } catch (x) { return '{}'; } }

	/* ---------- the server's answers, read from the page's own requests ---------- */
	var realFetch = window.fetch;
	if (typeof realFetch === 'function') {
		window.fetch = function (url, init) {
			var p = realFetch.apply(this, arguments);
			try {
				var u = String(url || ''), isQuote = u.indexOf(cfg.rest + '/loyalty/booking-quote') === 0, isTax = u.indexOf(cfg.rest + '/booking-tax-preview') === 0;
				if (isQuote || isTax) {
					var mySeq = isQuote ? ++qSeq : ++tSeq;
					var email = String((JSON.parse((init && init.body) || '{}') || {}).email || '').trim().toLowerCase(), cart = cartKey();
					p.then(function (r) {
						if (!r || !r.ok) { return; }
						r.clone().json().then(function (j) {
							if (mySeq !== (isQuote ? qSeq : tSeq)) { return; }
							if (isQuote) { quote = j; quoteEmail = email; } else { tax = { cart: cart, email: email, gifts: (j && j.complimentary_services) || [], referral: Math.max(0, +(j && j.referral_discount_minor) || 0), sub: Math.max(0, +(j && j.subtotal_minor) || 0), disc: Math.max(0, +(j && j.discount_minor) || 0), est: !!(j && j.has_estimate) }; }
							run();
						}).catch(function () {});
					}).catch(function () {});
				}
			} catch (e) { /* never get in the way of the booking */ }
			return p;
		};
	}
	function pageEmail() {
		var i = root && root.querySelector('input[data-k="f-email"]');
		if (i) { return String(i.value || '').trim().toLowerCase(); }
		var s = root && root.querySelector('.hb-identity-card span');
		return s ? String(s.textContent || '').trim().toLowerCase() : '';
	}
	/** The rewards answer, while it is still for the email on the page (when the page shows one) and that email is verified. */
	function verifiedQuote() {
		if (!quote || !quote.enabled || !quote.verified || !quoteEmail) { return null; }
		var pe = pageEmail();
		return !pe || pe === quoteEmail ? quote : null;
	}
	/** What the server says it adds free to THIS cart: an array, or null while it has not answered for this cart. */
	function serverGifts() {
		var pe = pageEmail();
		return tax && tax.cart === cartKey() && tax.email && (!pe || pe === tax.email) ? tax.gifts : null;
	}

	/** What a valid referral code takes off this cart (minor units), as the server priced it; 0 until it has answered for this cart. */
	function serverReferral() {
		var pe = pageEmail();
		return tax && tax.cart === cartKey() && tax.email && (!pe || pe === tax.email) ? (tax.referral || 0) : 0;
	}

	/** What the customer pays before tax, as the server priced THIS cart (plan cover, rewards, referral and the free service all taken off); null until it has answered. */
	function serverPaid() {
		var pe = pageEmail();
		if (!tax || tax.cart !== cartKey() || tax.est || typeof tax.sub !== 'number') { return null; }
		if (tax.email && pe && pe !== tax.email) { return null; }
		return Math.max(0, tax.sub - tax.disc);
	}
	function paidBase(f, vq) {
		var sp = serverPaid();
		return sp !== null ? sp : Math.max(0, f.sub - (vq ? (+vq.total_discount_minor || 0) : 0) - serverReferral());
	}

	/* ---------- words ---------- */
	function money(minor) {
		var d = minor % unit === 0 ? 0 : dec;
		return cfg.currency.symbol + (minor / unit).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: dec });
	}
	function roundUp(minor) { return Math.ceil(minor / unit) * unit; }
	function ord(n) { var s = ['th', 'st', 'nd', 'rd'], v = n % 100; return n + (s[(v - 20) % 10] || s[v] || s[0]); }
	function what(r) {
		if (r.type === 'credit') { return money(r.minor) + ' Cashback credit'; }
		if (r.type === 'percent') { return (+r.percent) + '% off' + (r.max_minor > 0 ? ' (up to ' + money(r.max_minor) + ')' : ''); }
		if (r.type === 'points') { return r.points + ' ' + (r.points === 1 ? wordOne : wordMany).toLowerCase(); }
		return r.label || 'a reward';
	}
	function short(r) {
		if (r.type === 'credit') { return money(r.minor); }
		if (r.type === 'percent') { return (+r.percent) + '%'; }
		if (r.type === 'points') { return String(r.points); }
		return '★';
	}
	function forNext(r) { return r.type === 'credit' || r.type === 'percent' ? ' for your next booking' : ''; }
	function valid(r) { return r.days > 0 ? ', valid for ' + r.days + ' days' : ''; }

	/* ---------- what the cart is worth ---------- */
	function cart() { try { return JSON.parse(window.sessionStorage.getItem('hvacb_cart') || '{}') || {}; } catch (x) { return {}; } }
	function figures() {
		var c = cart(), amts = {}, sub = 0, qual = 0, any = false, recurring = false, estimate = false, hasGift = false, giftId = plan.first ? plan.first.variant_id : 0;
		var sg = serverGifts(), giftFree = !!(sg && sg.length);
		Object.keys(c).forEach(function (id) {
			var l = (cfg.lines || {})[id];
			if (!l) { return; }
			any = true;
			if (l.mode === 'subscription') { recurring = true; } else if (l.mode !== 'fixed') { estimate = true; }   // estimates count at their "from" price
			var qty = +c[id] || 0, amount = (+l.price || 0) * qty;
			if (+id === giftId) {
				hasGift = true;
				if (giftFree) { amount = (+l.price || 0) * Math.max(0, qty - 1); }   // the free unit adds nothing to the total, so it adds nothing to the Order Booster either
			} else { qual += amount; }   // the free service never counts towards its own threshold
			sub += amount;
			amts[id] = amount;
		});
		return any && !recurring ? { sub: sub, qual: qual, amts: amts, hasGift: hasGift, estimate: estimate } : null;
	}

	/* ---------- the model: milestones, what each gives, what to add next ---------- */
	/** What counts towards one spend level. A level limited to some services counts only those, as the server does: the same share of what is paid. Null when the cart holds none of them. */
	function tierBasis(t, basis, f) {
		var inc = t.include || [], exc = t.exclude || [];
		if (!inc.length && !exc.length) { return basis; }
		var elig = 0;
		Object.keys(f.amts || {}).forEach(function (id) {
			var n = +id;
			if ((inc.length && inc.indexOf(n) < 0) || exc.indexOf(n) >= 0) { return; }
			elig += f.amts[id];
		});
		if (elig < 1 || f.sub < 1) { return null; }
		return Math.floor(basis * Math.min(elig, f.sub) / f.sub);
	}
	function cap(t) { t = String(t || ''); return t.charAt(0).toUpperCase() + t.slice(1); }
	function model(f) {
		var vq = verifiedQuote(), ms = [], details = [];
		var basis = paidBase(f, vq);

		// Free service on a first booking above the threshold. A signed-in or verified customer is shown it only if their own history says first booking.
		var first = staff ? null : plan.first, gl = first && (cfg.lines || {})[String(first.variant_id)], gift = null;
		var newish = vq ? vq.prior_bookings === 0 : !cfg.user;
		var enquiryCart = f.estimate && !!(cfg.payment && cfg.payment.enquiry);   // an enquiry has no order, so no free service
		if (gl && gl.mode === 'fixed' && newish && enquiryCart) {
			details.push({ ok: false, text: 'The free first-booking service cannot be given on a price enquiry.' });
		} else if (gl && gl.mode === 'fixed' && newish) {   // the server only adds the free service when it has a fixed price
			var gname = gl.name + (gl.title && gl.title !== gl.name && !/^Default/.test(gl.title) ? ' (' + gl.title + ')' : '');
			var worth = gl.price > 0 ? ' (worth ' + money(gl.price) + ')' : '';
			var gdone = f.qual > first.min_minor, sg = serverGifts(), incl = !!(sg && sg.length);   // what the server itself says it is giving free
			gift = { name: gname, worth: worth, done: gdone, known: !!vq, included: incl };
			ms.push({ at: first.min_minor, label: 'FREE', done: gdone, need: gdone ? 0 : first.min_minor - f.qual + 1, base: 0, have: f.qual, chip: 'Free ' + gname, give: 'a free ' + gname + worth });
			if (incl) {
				details.push({ ok: true, title: 'Free ' + gname + worth + ' is in this booking', sub: 'Carried out during the same visit, so your appointment time does not change.', text: 'Your free ' + gname + worth + ' is in this booking.' });
			} else {
				details.push({ ok: gdone, title: 'Free ' + gname + worth, sub: 'On a first booking over ' + money(first.min_minor) + (vq ? '' : ' · new customers') + (gdone ? ' · add it from the offer under your cart; it is yours only if you want it' : ''), text: 'Book over ' + money(first.min_minor) + ' on your first booking and get a free ' + gname + worth + '.' });
			}
		}

		// Spend levels: the highest level reached is the one that is given.
		var prev = 0, top = null;
		(plan.tiers || []).forEach(function (t) {
			var tb = tierBasis(t, basis, f);
			if (tb === null) { return; }   // nothing in the cart counts towards this level
			var narrow = ((t.include || []).length + (t.exclude || []).length) > 0;
			var done = tb >= t.min_minor;
			if (done) { top = t; }
			ms.push({ at: t.min_minor, label: short(t.reward), done: done, tier: true, reward: t.reward, need: done ? 0 : t.min_minor - tb, base: prev, have: tb, chip: what(t.reward), give: (t.reward.type === 'credit' ? 'a ' : '') + what(t.reward) + forNext(t.reward) });
			details.push({ ok: done, title: cap(what(t.reward) + forNext(t.reward)), sub: 'Spend ' + money(t.min_minor) + ' or more before tax' + (narrow ? ' on eligible services' : '') + valid(t.reward), text: 'Spend ' + money(t.min_minor) + ' or more (before tax' + (narrow ? ', on eligible services' : '') + '): ' + what(t.reward) + forNext(t.reward) + valid(t.reward) + '.' });
			prev = t.min_minor;
		});

		// Loyalty milestones, for a verified customer whose history we know.
		if (!staff && vq && typeof vq.visits_done === 'number') {
			var n = vq.visits_done + 1, hits = [], upcoming = null;
			(plan.visits || []).forEach(function (v) {
				if (n === v.visit || (v.every > 0 && n > v.visit && (n - v.visit) % v.every === 0)) { hits.push(v); return; }
				var m = v.visit > n ? v.visit : (v.every > 0 ? v.visit + Math.ceil((n + 1 - v.visit) / v.every) * v.every : 0);
				if (m && (!upcoming || m < upcoming.at)) { upcoming = { at: m, v: v }; }
			});
			if (hits.length) {
				var parts = hits.map(function (v) { return what(v.reward) + (v.reward.type === 'points' ? '' : forNext(v.reward)); });
				details.push({ ok: true, title: cap(parts.join(' and ')), sub: 'For your ' + ord(n) + ' completed service, added once it is completed and paid', text: 'This will be your ' + ord(n) + ' completed service: you will receive ' + parts.join(' and ') + '.' });
			} else if (upcoming) {
				details.push({ ok: false, star: true, title: cap(what(upcoming.v.reward) + (upcoming.v.reward.type === 'points' ? '' : forNext(upcoming.v.reward))), sub: 'Coming up on your ' + ord(upcoming.at) + ' completed service', text: 'Your ' + ord(upcoming.at) + ' completed service earns ' + what(upcoming.v.reward) + '.' });
			}
		}

		ms.sort(function (a, b) { return a.at - b.at; });
		var next = null;
		ms.forEach(function (m) { if (!m.done && (!next || m.need < next.need)) { next = m; } });
		if (next) { next.cur = true; }
		return { ms: ms, details: details, next: next, gift: gift, hasGift: f.hasGift, estimate: f.estimate, top: top };
	}

	/* ---------- public helpers for booking-extras.js ---------- */
	var rewardsApi = {
		/** Exact points for this booking from the server, or null while it has not answered. */
		earnPoints: function () {
			var vq = verifiedQuote();
			var sp = serverPaid(), e0 = cfg.earn;
			if (sp !== null && sp < 1) { return 0; }   // nothing paid (a plan or reward covers it all): nothing is earned
			if (sp !== null && e0 && !(e0.variations && e0.variations.length)) {
				return e0.mode === 'percentage' ? Math.floor(Math.floor(sp / 100) * Math.round((+e0.percent || 0) * 10) / 1000) : (+e0.fixed || 0);
			}
			if (!vq || typeof vq.earn_points !== 'number') { return null; }
			var ref = serverReferral(), e = cfg.earn, f = figures();
			// A referral discount lowers what is paid, so it lowers the points. The quote does not know the code, so work it out the way the server does:
			// a percentage of the amount paid, tax excluded, whole points.
			if (ref > 0 && f && e && e.mode === 'percentage' && !(e.variations && e.variations.length)) {
				var net = Math.max(0, f.sub - (+vq.total_discount_minor || 0) - ref);
				return net < 1 ? 0 : Math.floor(Math.floor(net / 100) * Math.round((+e.percent || 0) * 10) / 1000);
			}
			return vq.earn_points;
		},   // the server preview prices the free service too, so its figure can be used as it is
		/** The variant id of the free service the server is giving in this cart, or 0. */
		giftFreeId: function () { var sg = serverGifts(); return sg && sg.length && plan.first ? +plan.first.variant_id : 0; },
		/** Short customer-facing lines under the points line. Order Booster and visit milestones are drawn elsewhere (circles and perk tickets). */
		infoLines: function () {
			var f = figures(), out = [];
			if (!f) { return out; }
			var m = model(f);
			if (m.gift && m.gift.included) { out.push('Your free ' + m.gift.name + ' adds nothing to your total or your reward points; points are earned on what you pay.'); }
			return out;
		},
		/**
		 * The other rewards tied to this booking, for the perk tickets: Loyalty Milestone, Seasonal Care, Service Growth.
		 * Order Booster and the free first-booking service are shown by the circles and the free-service block, so they are not here.
		 * Display only; the server decides what is actually given when the service is completed and paid.
		 */
		perks: function () {
			var f = figures(), out = [];
			if (!f || f.estimate) { return out; }
			var vq = verifiedQuote(), c = cart();
			// A visit only counts, and a reward is only earned, on a booking with something to pay: nothing is earned when a plan covers it all.
			if (paidBase(f, vq) < 1) { return out; }
			function hit(n, v) { return n === v.visit || (v.every > 0 && n > v.visit && (n - v.visit) % v.every === 0); }
			function nextAt(n, v) { return v.visit > n ? v.visit : (v.every > 0 ? v.visit + Math.ceil((n + 1 - v.visit) / v.every) * v.every : 0); }
			function stamps(n, of) { return of > 0 && of <= 6 ? { n: Math.min(n, of), of: of } : null; }
			// Loyalty Milestone
			if (vq && typeof vq.visits_done === 'number' && (plan.visits || []).length) {
				var n = vq.visits_done + 1, now = null, nowAll = [], later = null;
				(plan.visits || []).forEach(function (v) {
					if (hit(n, v)) { now = now || v; nowAll.push(v); return; }
					var at = nextAt(n, v);
					if (at && (!later || at < later.at)) { later = { at: at, v: v }; }
				});
				if (now || later) {
					out.push({ kind: 'milestone', label: 'Loyalty Milestone', visit: n, of: later ? later.at : n, stamps: later ? stamps(n, later.at) : null,
						now: now ? nowAll.map(function (v) { return what(v.reward); }).join(' + ') : '', later: later ? what(later.v.reward) : '', laterAt: later ? later.at : 0,
						title: now ? 'Visit ' + n + ' reward on completion' : 'Visit ' + n + ' of ' + later.at });
				}
			}
			// Seasonal Care: running dated reward campaigns
			var visitNo = vq && typeof vq.visits_done === 'number' ? vq.visits_done + 1 : 1;   // a guest is counted as a first visit
			var payBase = paidBase(f, vq);
			(plan.seasonal || []).forEach(function (sc) {
				// The same test the server uses when the visit is completed: the first rewarded visit, then every Nth one.
				var from = Math.max(1, sc.from_visit || 1), every = sc.every || 0;
				if (visitNo < from || (every === 0 ? visitNo !== from : (visitNo - from) % every !== 0)) { return; }
				var pz = sc.prizes && sc.prizes[0]; if (!pz) { return; }
				var bits = [];
				if (sc.ends) { bits.push('Ends ' + shortDate(sc.ends)); }
				if (sc.min_minor > 0) { bits.push(payBase >= sc.min_minor ? 'on ' + money(sc.min_minor) + '+ ✓' : 'spend ' + money(sc.min_minor) + '+ to qualify'); }
				if (sc.card) { bits.push('scratch card'); }
				if ((sc.prizes || []).length > 1) { bits.push('prize grows each time'); }
				out.push({ kind: 'seasonal', label: 'Seasonal Care', title: sc.name, badge: short(pz) === '★' ? what(pz) : what(pz).replace(' Cashback credit', ''), sub: bits.join(' · ') });
			});
			// Service Growth: only when the cart holds one of the rule's services
			if (vq) {
				(plan.growth || []).forEach(function (g) {
					if (!(g.include || []).some(function (id) { return c[String(id)] > 0; })) { return; }
					var done = vq.service_visits && +vq.service_visits[g.id] || 0, n = done + 1, ok = hit(n, g), at = ok ? n : nextAt(n, g);
					out.push({ kind: 'growth', label: 'Service Growth', title: g.name, badge: what(g.reward), visit: n, of: at, stamps: stamps(n, at),
						sub: ok ? 'Unlocked on this visit' : (at ? 'Reward on visit ' + at + ' of this service' : '') });
				});
			}
			return out;
		}
	};
	if (!staff) { window.HVACB_REWARDS_API = rewardsApi; }   // the team view keeps its own points and perk lines, as before
	function shortDate(iso) {
		var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || '')); if (!m) { return String(iso || ''); }
		try { return new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); } catch (e) { return String(iso); }
	}

	/* ---------- drawing ---------- */
	function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
	function css() {
		if (document.getElementById('hbr-css')) { return; }
		var s = document.createElement('style');
		s.id = 'hbr-css';
		s.textContent =
			'.hbr-dock{flex:none;background:#fff;border-top:1px solid #E1EAFB;padding:10px 18px 0}' +
			'.hbr-head{display:flex;align-items:center;gap:12px;width:100%;padding:0 0 10px;border:0;background:none;text-align:left;cursor:pointer;font:inherit;color:inherit}' +
			'.hbr-ms{display:flex;gap:8px;flex:none}' +
			'.hbr-c{position:relative;width:44px;height:44px;border-radius:50%;display:grid;place-items:center;font-size:12px;font-weight:800;line-height:1;color:#3F4D69;background:conic-gradient(#2B5FEE calc(var(--p,0)*1%),#D5E0F7 0)}' +
			'.hbr-c::before{content:"";position:absolute;inset:4px;border-radius:50%;background:#fff}' +
			'.hbr-c span{position:relative;z-index:1}' +
			'.hbr-c.is-done{background:#1F8A4C;color:#14653A}.hbr-c.is-done::before{background:#E8F6EE}' +
			'.hbr-b{position:absolute;right:-3px;bottom:-3px;z-index:2;width:18px;height:18px;border-radius:50%;border:2px solid #fff;display:grid;place-items:center;font-size:10px;color:#fff;background:#0B1B3A}' +
			'.hbr-c.is-done .hbr-b{background:#1F8A4C}' +
			'.hbr-msg{flex:1;min-width:0;font-size:13px;line-height:1.4;color:#3F4D69}.hbr-msg b{color:#0B1B3A}' +
			'.hbr-chip{display:inline-block;margin-top:4px;padding:2px 8px;border-radius:5px;background:#2B5FEE;color:#fff;font-size:13px;font-weight:700;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
			'.hbr-chip.is-done{background:#1F8A4C}.hbr-msg .hbr-chip.is-inline{margin-top:0}' +
			'.hbr-plus{flex:none;display:grid;place-items:center;width:34px;height:34px;border-radius:50%;background:#EEF3FF;color:#1D3FBF;font-size:20px;line-height:1}' +
			'.hbr-more{padding:2px 0 14px;font-size:14px;line-height:1.4;color:#2A3A56;max-height:42vh;overflow:auto}.hbr-tx{display:flex;flex-direction:column;gap:2px;min-width:0}.hbr-t{font-weight:700;color:#0B1B3A;font-size:14px}.hbr-s{font-size:13px;color:#52607A}' +
			'.hbr-more ul{list-style:none;margin:0 0 8px;padding:0;display:grid;gap:12px}.hbr-more li{display:flex;gap:10px;align-items:flex-start}' +
			'.hbr-ic{flex:none;width:20px;height:20px;border-radius:50%;display:grid;place-items:center;font-size:12px;font-weight:700;background:#D5E0F7;color:#3F4D69}.hbr-ic.is-done{background:#1F8A4C;color:#fff}' +
			'.hbr-foot{margin:0;font-size:12px;line-height:1.4;color:#52607A}' +
			'.hbr-ref{margin:6px 0 0;font-size:13px;color:#3F4D69}';
		document.head.appendChild(s);
	}
	function circle(m) {
		var c = el('span', 'hbr-c' + (m.done ? ' is-done' : ''));
		var span = m.cur ? Math.max(1, m.at - m.base) : 1, p = m.cur ? Math.max(0, Math.min(100, Math.round((m.have - m.base) / span * 100))) : 0;
		c.style.setProperty('--p', String(p));
		c.appendChild(el('span', '', m.label));
		c.appendChild(el('i', 'hbr-b', m.done ? '✓' : '🔒'));
		return c;
	}
	function dock(r, m) {
		var panel = r.closest ? r.closest('.hb-sheet-panel') : null, foot = document.getElementById('hb-fixed-footer');
		var old = document.getElementById('hbr-dock');
		var show = !!(m && foot && !foot.hidden && panel && (m.ms.length || m.details.length));
		if (!show) { if (old) { old.remove(); } return; }
		var allDone = m.ms.length > 0 && !m.next;
		var key = JSON.stringify([m.ms.map(function (x) { return [x.label, x.done, x.cur, x.cur ? Math.round(x.have / x.at * 100) : 0, x.need]; }), m.details, open, !!m.next, !!m.estimate]);
		if (old && old.getAttribute('data-v') === key) { return; }
		if (old) { old.remove(); }
		css();
		var d = el('div', 'hbr-dock');
		d.id = 'hbr-dock';
		d.setAttribute('data-v', key);
		var head = el('button', 'hbr-head'); head.type = 'button';
		head.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (m.ms.length) { var row = el('span', 'hbr-ms'); m.ms.forEach(function (x) { row.appendChild(circle(x)); }); head.appendChild(row); }
		var msg = el('span', 'hbr-msg');
		if (m.next) {
			var lead = el('span', ''); lead.appendChild(document.createTextNode('Add ')); lead.appendChild(el('b', '', money(roundUp(m.next.need)))); lead.appendChild(document.createTextNode(' more for'));
			msg.appendChild(lead); msg.appendChild(document.createElement('br')); msg.appendChild(el('span', 'hbr-chip', m.next.chip));
		} else if (allDone && m.top) {
			msg.appendChild(document.createTextNode('You have earned '));
			msg.appendChild(el('span', 'hbr-chip is-inline', what(m.top.reward)));
			msg.appendChild(document.createTextNode('.'));
		} else if (allDone) {
			msg.appendChild(el('span', '', 'You have unlocked every reward on this booking.'));
		} else {
			msg.appendChild(el('span', '', m.details[0].text));
		}
		head.appendChild(msg);
		head.appendChild(el('span', 'hbr-plus', open ? '−' : '+'));
		head.addEventListener('click', function () { open = !open; run(); });
		d.appendChild(head);
		if (open) {
			var more = el('div', 'hbr-more'), ul = el('ul');
			m.details.forEach(function (x) {
				var li = el('li');
				li.appendChild(el('span', 'hbr-ic' + (x.ok ? ' is-done' : ''), x.ok ? '✓' : (x.star ? '★' : '+')));
				var tx = el('span', 'hbr-tx');
				if (x.title) { tx.appendChild(el('b', 'hbr-t', x.title)); tx.appendChild(el('span', 'hbr-s', x.sub || '')); } else { tx.appendChild(document.createTextNode(x.text)); }
				li.appendChild(tx);
				ul.appendChild(li);
			});
			more.appendChild(ul);
			more.appendChild(el('p', 'hbr-foot', 'Only the highest spend level you reach is given. Credits and points are added to your account once the service is completed and paid; credits are used on a future booking.' + (m.estimate ? ' Prices shown as "from" are counted at the starting price; your reward is based on the final price you pay.' : '')));
			d.appendChild(more);
		}
		foot.parentNode.insertBefore(d, foot);
	}

	function tracker(r) {
		var f = figures(), sum = r.querySelector('.hb-summary');
		var m = f && sum && sum.querySelector('.hb-cart-items') ? model(f) : null;
		dock(r, m);
	}

	/* ---------- referral code: say what it gives ---------- */
	function referral(r) {
		var inp = r.querySelector('input[data-k="f-referral_code"]'), wrap = inp && inp.closest('.hb-referral-option');
		var t = cfg.referralTerms;
		if (!wrap || !t || wrap.querySelector('.hbr-ref')) { return; }
		var give = '';
		if (t.percent > 0 && !/fixed|amount|point/.test(t.kind)) { give = (+t.percent) + '% off' + (t.cap_minor > 0 ? ' (up to ' + money(t.cap_minor) + ')' : ''); }
		else if (t.amount_minor > 0 && !/point/.test(t.kind)) { give = money(t.amount_minor) + ' off'; }
		else if (t.points > 0) { give = t.points + ' ' + (t.points === 1 ? wordOne : wordMany).toLowerCase(); }
		else if (t.percent > 0) { give = (+t.percent) + '% off' + (t.cap_minor > 0 ? ' (up to ' + money(t.cap_minor) + ')' : ''); }
		else if (t.amount_minor > 0) { give = money(t.amount_minor) + ' off'; }
		if (!give) { return; }
		css();
		var text = 'A valid code gives you ' + give + (t.min_minor > 0 ? ' on a first booking of ' + money(t.min_minor) + ' or more' : ' on your first booking') + '.';
		if (plan.first) { text += ' It cannot be combined with the free first-booking service.'; }
		wrap.appendChild(el('p', 'hbr-ref', text));
	}

	/* ---------- booked screen: the tracker goes away; what the booking earns is not repeated here ---------- */
	function booked(r) {
		var old = document.getElementById('hbr-dock');
		if (old && r.querySelector('.hb-done')) { old.remove(); }
	}

	function run() {
		if (!root || busy) { return; }
		busy = true;
		try { tracker(root); if (!staff) { referral(root); } booked(root); } catch (e) { /* display only */ }
		busy = false;
	}
	function start() {
		root = document.getElementById('hvacb-booking');
		if (!root) { return; }
		new MutationObserver(function () { if (!busy) { run(); } }).observe(root, { childList: true, subtree: true });
		var sheet = document.getElementById('hvacb-sheet');
		if (sheet) { new MutationObserver(function () { if (!busy) { run(); } }).observe(sheet, { attributes: true, attributeFilter: ['hidden'] }); }
		run();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
