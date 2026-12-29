/*
 * HVACB cart and booking sheet — reveal-block layout (rebuild step 2).
 * Plain JavaScript, no dependencies; every value is written with textContent.
 * The storefront prints the product cards. Their "Add" buttons (.sc-card .sc-add-btn) put a line in this cart,
 * the floating cart bar (#sc-float) opens the sheet, and the sheet then asks one thing at a time: each answer
 * reveals the next block, instead of numbered steps with Back/Continue. A thin progress bar fills as blocks are
 * answered. The set of blocks that apply is recomputed from state on every render, so a block that doesn't apply
 * (e.g. service address, when the visit is at the business) never shows and never counts toward the total — it
 * simply isn't part of this booking. Earlier answers stay visible and editable; changing one reflows what comes
 * after it, exactly as if it had always been that way.
 *
 * The "How would you like to pay?" block appears AFTER personal details, service address and billing details.
 * After booking, a payment card shows the UPI link and
 * ID, or the bank details, and an "I have paid" button. The server re-checks the choice and never takes an amount
 * from the browser. Staff-assisted bookings intentionally replace payment selection with a clear staff-payment notice.
 */
(function () {
	'use strict';
	var cfg = window.HVACB_BOOKING;
	var root = document.getElementById('hvacb-booking');
	var sheet = document.getElementById('hvacb-sheet');
	var bar = document.getElementById('sc-float');
	if (!cfg || !root || !sheet) { return; }
	root.removeAttribute('aria-live'); // the page is rebuilt on each change; announcing all of it every time would be noise. Errors and results use role=alert/status.

	var MAX_QTY = 20, STORE = 'hvacb_cart', opener = null;
	// The free first-booking service. The customer chooses it like any other service; the
	// server decides whether it is really free. Display here follows the server's answer.
	var GIFT = (cfg.rewardPlan && cfg.rewardPlan.first && +cfg.rewardPlan.first.variant_id) || 0;
	var GIFT_MIN = (cfg.rewardPlan && cfg.rewardPlan.first && +cfg.rewardPlan.first.min_minor) || 0;
	var giftDismissed = false;
	var pay = cfg.payment || { upi: false, bank: false, visit: false, currency: '', enquiry: false };
	var singleLocation = cfg.locations.length <= 1 ? (cfg.locations[0] || 'business') : '';
	var fallbackAddress = cfg.addressDefaults || {};
	// Region: labels and rules follow the business country (cfg.region). India behaves exactly as before.
	var region = cfg.region || {};
	var US = region.country === 'US';
	var US_STATES = [['AL','Alabama'],['AK','Alaska'],['AZ','Arizona'],['AR','Arkansas'],['CA','California'],['CO','Colorado'],['CT','Connecticut'],['DE','Delaware'],['DC','District of Columbia'],['FL','Florida'],['GA','Georgia'],['HI','Hawaii'],['ID','Idaho'],['IL','Illinois'],['IN','Indiana'],['IA','Iowa'],['KS','Kansas'],['KY','Kentucky'],['LA','Louisiana'],['ME','Maine'],['MD','Maryland'],['MA','Massachusetts'],['MI','Michigan'],['MN','Minnesota'],['MS','Mississippi'],['MO','Missouri'],['MT','Montana'],['NE','Nebraska'],['NV','Nevada'],['NH','New Hampshire'],['NJ','New Jersey'],['NM','New Mexico'],['NY','New York'],['NC','North Carolina'],['ND','North Dakota'],['OH','Ohio'],['OK','Oklahoma'],['OR','Oregon'],['PA','Pennsylvania'],['RI','Rhode Island'],['SC','South Carolina'],['SD','South Dakota'],['TN','Tennessee'],['TX','Texas'],['UT','Utah'],['VT','Vermont'],['VA','Virginia'],['WA','Washington'],['WV','West Virginia'],['WI','Wisconsin'],['WY','Wyoming']];
	// A saved or default state may be a name ("Texas") or a code ("TX"); the form works in codes.
	function stateCode(v) {
		var t = String(v || '').trim().toLowerCase();
		for (var i = 0; i < US_STATES.length; i++) { if (US_STATES[i][0].toLowerCase() === t || US_STATES[i][1].toLowerCase() === t) { return US_STATES[i][0]; } }
		return '';
	}
	function zipOk(v) { return /^\d{5}(-\d{4})?$/.test(String(v || '').trim()); }
	/* ---------- field rules: what each kind of field accepts, cleaned as the customer types ---------- */
	var COUNTRY = String(region.country || '').toUpperCase();
	function cleanName(v) { return String(v || '').replace(/[^\p{L}\p{M}\s.'’\-]/gu, '').replace(/\s{2,}/g, ' ').replace(/^\s+/, '').slice(0, 80); }
	function nameOk(v) { return /^[\p{L}\p{M}][\p{L}\p{M}\s.'’\-]{1,79}$/u.test(String(v || '').trim()); }
	function nameCheck(v) { return nameOk(v) ? '' : 'Enter your name using letters only (at least 2).'; }
	function cleanPhone(v) { return String(v || '').replace(/[^0-9+\-()\s]/g, '').replace(/(?!^)\+/g, '').slice(0, 20); }
	function phoneOk(v) {
		var raw = String(v || '').trim(), d = raw.replace(/\D/g, '');
		if (!raw) { return false; }
		if (/^(\+|00)/.test(raw)) { return d.length >= 8 && d.length <= 15; }
		if (COUNTRY === 'IN' || !COUNTRY) { var n = d; if (n.length === 11 && n.charAt(0) === '0') { n = n.slice(1); } if (n.length === 12 && n.indexOf('91') === 0) { n = n.slice(2); } return /^[6-9]\d{9}$/.test(n); }
		if (COUNTRY === 'US') { var u = d.length === 11 && d.charAt(0) === '1' ? d.slice(1) : d; return /^[2-9]\d{9}$/.test(u); }
		return d.length >= 7 && d.length <= 15;
	}
	function phoneCheck(v) { return phoneOk(v) ? '' : (COUNTRY === 'IN' || !COUNTRY ? 'Enter a 10-digit mobile number (starting with 6, 7, 8 or 9), or use +country code.' : 'Enter a valid phone number, digits only.'); }
	function cleanEmail(v) { return String(v || '').replace(/\s+/g, '').slice(0, 120); }
	function emailOk(v) { return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(String(v || '').trim()) && String(v).length <= 120; }
	function cleanPlace(v) { return String(v || '').replace(/[^\p{L}\p{M}\s.'’\-]/gu, '').replace(/\s{2,}/g, ' ').replace(/^\s+/, '').slice(0, 60); }
	function cleanLine(v) { return String(v || '').replace(/[\u0000-\u001f<>]/g, '').replace(/^\s+/, '').slice(0, 120); }
	function cleanPin(v, country) { return String(country || COUNTRY).toUpperCase() === 'IN' ? String(v || '').replace(/\D/g, '').slice(0, 6) : String(v || '').replace(/[^0-9A-Za-z\s-]/g, '').slice(0, 10); }
	function pinOk(v, country) { var t = String(v || '').trim(); return String(country || COUNTRY).toUpperCase() === 'IN' ? /^[1-9]\d{5}$/.test(t) : /^[0-9A-Za-z][0-9A-Za-z\s-]{2,9}$/.test(t); }
	function pinCheck(country) { return function (v) { return pinOk(v, country) ? '' : (String(country || COUNTRY).toUpperCase() === 'IN' ? 'Enter the 6-digit PIN code.' : 'Enter a valid postal code.'); }; }
	function cleanCountry(v) { return String(v || '').replace(/[^A-Za-z]/g, '').toUpperCase().slice(0, 2); }
	function cleanCode(v) { return String(v || '').replace(/[^A-Za-z0-9_-]/g, '').slice(0, 32); }
	function regionFix(a) { if (US) { a.country = 'US'; a.state = stateCode(a.state); } return a; }
	function newServiceAddress() { return regionFix({ address_line1: '', address_line2: '', city: fallbackAddress.city || '', state: fallbackAddress.state || '', postal_code: fallbackAddress.postal_code || '', country: fallbackAddress.country || '' }); }
	function newBillingAddress() { return regionFix({ address_line1: '', address_line2: '', city: fallbackAddress.city || '', state: fallbackAddress.state || '', postal_code: fallbackAddress.postal_code || '', country: fallbackAddress.country || '' }); }
	var state = {
		currency: cfg.currency, staff: [], entryStaff: (cfg.staffIsTech && cfg.myStaffId) ? cfg.myStaffId : 0, staffLoaded: false, staffError: false, staffEntry: !!(cfg.staffMode && cfg.canStaffEntry),
		cart: {},                       // variant_id -> {product, variation, qty}
		location: singleLocation,       // '' until chosen, when there is a real choice to make
		entryDone: false, serviceDate: '',   // team only: the service was already done on serviceDate
		visitType: '',                  // '' | 'walkin' | 'appointment' — only meaningful when cfg.scheduled
		date: '', time: '', staffId: 0, slots: null, slotsError: '', slotSelectionNotice: '', slotChecking: false, detailsUnlocked: false,
		address: newServiceAddress(), billingAddress: newBillingAddress(), billingSameAsService: true, collectBilling: false, prefillEmail: '', savedAddress: {}, addressSource: 'business-default', prefilledProfile: null,
		customer: { name: cfg.user ? cfg.user.name : '', email: cfg.user ? cfg.user.email : '', phone: '', alt: '', referral_code: cfg.referralEnabled ? ((new URLSearchParams(window.location.search)).get('referral') || '') : '' },
		otp: { sent: false, verified: !!cfg.user, error: '', busy: false },
		askVerify: false,
		tax: { key: '', loading: false, quote: null, error: '' },
		plans: { key: '', list: [], loading: false }, planId: 0, loyalty: newLoyalty(),
		recv: '', recvMethod: '', recvAmount: '', payMethod: '', payChoice: 'full', partialAmount: '', payReported: false, payBusy: false, payError: '',
		offers: false, marketing: { key: '', status: 'unknown', consent_requested: false }, referral: { key: '', eligible: null }, busy: false, error: '', done: null, key: String(Date.now()) + Math.random().toString(36).slice(2)
	};

	function h(tag, attrs, kids) {
		var el = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'class') { el.className = attrs[k]; }
			else if (k.indexOf('on') === 0) { el.addEventListener(k.slice(2), attrs[k]); }
			else if (attrs[k] !== false && attrs[k] != null) { el.setAttribute(k, attrs[k]); }
		});
		[].concat(kids == null ? [] : kids).forEach(function (c) { if (c == null || c === false) { return; } el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return el;
	}
	function money(minor) {
		var d = cfg.currency.decimals;
		return cfg.currency.symbol + (minor / Math.pow(10, d)).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: d });
	}
	// WordPress binds REST nonces to the logged-in cookie's session token.
	// An OTP login or login in another tab can invalidate the nonce that
	// this page was initially given. Renew through WordPress core's
	// authenticated AJAX handler; never bypass the REST nonce check.
	function renewRestNonce() {
		if (!cfg.ajaxNonceUrl) return Promise.reject(new Error('Please refresh this page to continue securely.'));
		return fetch(cfg.ajaxNonceUrl, { method: 'GET', credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) {
				if (!r.ok) throw new Error('Please refresh this page to continue securely.');
				return r.text();
			})
			.then(function (value) {
				var nonce = String(value || '').trim();
				if (!/^[a-f0-9]{10}$/i.test(nonce)) throw new Error('Please refresh this page to continue securely.');
				cfg.nonce = nonce;
				return nonce;
			});
	}
	function api(path, opts) {
		opts = opts || {};
		var retriedNonce = false;
		function send() {
			var headers = { 'X-WP-Nonce': cfg.nonce };
			if (opts.body) { headers['Content-Type'] = 'application/json'; }
			return fetch(cfg.rest + path, { method: opts.method || 'GET', headers: headers, body: opts.body ? JSON.stringify(opts.body) : undefined, credentials: 'same-origin' })
				.then(function (r) { return r.json().then(function (j) {
					if (!r.ok) { var err = new Error(j && j.message ? j.message : 'Something went wrong.'); err.code = j && j.code; throw err; }
					return j;
				}); })
				.catch(function (err) {
					if (err.code === 'rest_cookie_invalid_nonce' && !retriedNonce) {
						retriedNonce = true;
						return renewRestNonce().then(send);
					}
					throw err;
				});
		}
		return send();
	}
	/* FluentCart sometimes saves a variation title equal to its product title, with
	   different HTML-entity encoding. Compare decoded plain text before showing both. */
	function decodeTitle(value) {
		var text = String(value || '');
		for (var i = 0; i < 2; i++) {
			text = text.replace(/&(?:amp|#0*38|#x0*26);/gi, '&')
				.replace(/&(?:quot|#0*34|#x0*22);/gi, '"')
				.replace(/&(?:apos|#0*39|#x0*27|#0*039);/gi, "'");
		}
		return text.replace(/\s+/g, ' ').trim();
	}
	function cartLineTitle(line) {
		var name = decodeTitle(line.product.name);
		var variation = decodeTitle(line.variation.title);
		if (!variation || variation.toLocaleLowerCase() === name.toLocaleLowerCase()) return name;
		if (variation.slice(0, name.length).toLocaleLowerCase() === name.toLocaleLowerCase()) {
			var tail = variation.slice(name.length).replace(/^[\s,:;\-–—/|]+/, '').trim();
			if (!tail) return name;
			return name + ' — ' + tail;
		}
		return name + ' — ' + variation;
	}
	function cartLines() { return Object.keys(state.cart).map(function (k) { return state.cart[k]; }); }
	function cartItems() { return cartLines().map(function (l) { return { product_id: l.product.product_id, variant_id: l.variation.variant_id, quantity: l.qty }; }); }
	/** True once the server's price preview says it is giving this service free on this booking. */
	function giftIsFree() {
		var q = state.tax && state.tax.quote;
		if (!GIFT || !q || !q.complimentary_services) { return false; }
		return q.complimentary_services.some(function (g) { return +g.variation_id === GIFT; });
	}
	function isGiftLine(l) { return !!GIFT && +l.variation.variant_id === GIFT && giftIsFree(); }
	/** Units of a line the customer still pays for: the gift makes exactly ONE unit free. */
	function paidQty(l) { return isGiftLine(l) ? Math.max(0, l.qty - 1) : l.qty; }
	/** What counts towards the free-service threshold: everything except the free service itself. */
	function giftQualifying() { return cartLines().reduce(function (s, l) { return s + (GIFT && +l.variation.variant_id === GIFT ? 0 : l.variation.price_minor * l.qty); }, 0); }
	function subtotal() { return cartLines().reduce(function (s, l) { return s + l.variation.price_minor * paidQty(l); }, 0); }
	function minutes() { return cartLines().reduce(function (s, l) { return s + l.product.duration * paidQty(l); }, 0); }
	function hasEstimate() { return cartLines().some(function (l) { return l.variation.pricing_mode === 'estimate'; }); }
	function hasSubscription() { return cartLines().some(function (l) { return l.variation.pricing_mode === 'subscription'; }); }
	function intervalLabel(v) { var x = (v.interval || 'yearly').replace(/_/g, ' '); return x === 'monthly' ? 'month' : x === 'yearly' ? 'year' : x === 'weekly' ? 'week' : x === 'daily' ? 'day' : x; }

	/* Quotes are read-only and recalculated from trusted FluentCart variations. */
	function refreshTaxPreview() {
		loadLoyalty();
		var key = JSON.stringify([cartItems(), String(state.customer.email || '').trim().toLowerCase(), !!state.otp.verified, state.location, state.location === 'customer' ? state.address : null, state.billingSameAsService, billingDetailsProvided() ? state.billingAddress : null, loyaltySel(), referralAvailable() ? String(state.customer.referral_code || '').trim() : '']);
		if (!cartLines().length) { state.tax = { key: '', loading: false, quote: null, error: '' }; return; }
		if (key === state.tax.key) { return; }
		state.tax = { key: key, loading: true, quote: null, error: '' };
		api('/booking-tax-preview', { method: 'POST', body: withLoyalty({ email: String(state.customer.email || '').trim(),
            referral_code: referralAvailable() ? String(state.customer.referral_code || '').trim() : '', items: cartItems(), service_location: state.location, service_address: state.location === 'customer' ? state.address : null, billing_same_as_service: state.location === 'customer' && state.billingSameAsService, billing_address: billingDetailsProvided() ? state.billingAddress : null }) })
			.then(function (quote) {
				if (state.tax.key !== key) { return; }
				state.tax.loading = false; state.tax.quote = quote; state.tax.error = '';
				syncBar();   // the answer can make a line free, which changes the cart bar's total and minutes
				redraw();
			})
			.catch(function (err) {
				if (state.tax.key !== key) { return; }
				state.tax.loading = false; state.tax.quote = null; state.tax.error = err.message || 'Price preview unavailable'; redraw();
			});
	}
	function previewTotal() { return state.tax.quote ? state.tax.quote.total_minor : Math.max(0, subtotal() - loyaltyDiscount() - (loyaltyOn() ? 0 : planCoverNow())); }
	function taxStatus() {
		if (state.tax.loading) { return 'Calculating taxes…'; }
		if (state.tax.error) { return 'Tax preview unavailable: ' + state.tax.error + '. Final amount is determined by the order.'; }
		return '';
	}
	function appendDiscountRows(group, quote) {
		var referral = Math.max(0, Number(quote.referral_discount_minor || 0));
		var other = Math.max(0, Number(quote.discount_minor || 0) - referral);
		var cover = Math.min(planCoverNow(), other);
		if (cover) group.appendChild(h('div', { class: 'hb-row hb-rewards-row' }, [h('span', {}, 'Service plan covers'), h('span', {}, '− ' + money(cover))]));
		other -= cover;
		if (other) group.appendChild(rewardsRow(other));
		if (referral) group.appendChild(h('div', { class: 'hb-row hb-referral-discount' }, [
			h('span', {}, 'Referral discount'), h('strong', {}, '− ' + money(referral))
		]));
	}
	function referralAvailable() {
		return !!(cfg.referralEnabled && state.otp.verified && !state.staffEntry && !hasEstimate() && !hasSubscription()
			&& state.referral.key === String(state.customer.email || '').trim().toLowerCase() && state.referral.eligible === true);
	}
	function referralFeedback() {
		var code = String(state.customer.referral_code || '').trim();
		if (!code || !referralAvailable()) return null;
		if (state.tax.loading) return h('p', { class: 'hb-muted', role: 'status' }, 'Checking referral code and your booking…');
		var quote = state.tax.quote;
		if (!quote) return h('p', { class: 'hb-muted', role: 'status' }, 'We will verify the referral code with your booking price.');
		var applied = quote.referral_status === 'applied' && Number(quote.referral_discount_minor || 0) > 0;
		var accepted = quote.referral_status === 'accepted';
		return h('p', { class: (applied || accepted) ? 'hb-ok' : 'hb-muted', role: 'status' },
			applied ? 'Referral accepted · you save ' + money(Number(quote.referral_discount_minor)) +
			' on this booking.' : (quote.referral_message || 'This referral code is not eligible for this booking.'));
	}
	function viewTaxRows() {
		var quote = state.tax.quote, group = h('div', { class: 'hb-tax-breakdown' });
		if (!quote) {
			group.appendChild(h('p', { class: 'hb-muted', role: 'status' }, taxStatus() || 'Checking your total…'));
			return group;
		}
		group.appendChild(h('div', { class: 'hb-row' }, [
			h('span', {}, 'Services subtotal'), h('span', {}, money(Number(quote.subtotal_minor || 0)))
		]));
		appendDiscountRows(group, quote);
		if (quote.complimentary_services && quote.complimentary_services.length) {
			quote.complimentary_services.forEach(function (gift) {
				group.appendChild(h('div', { class: 'hb-row hb-gift-row' }, [
					h('span', {}, String(gift.name || 'Included service')), h('span', {}, 'Included')
				]));
			});
		}
		if (quote.tax_enabled) {
			if (quote.address_needed) {
				group.appendChild(h('p', { class: 'hb-tax-pending' }, 'Confirm your billing or service address to calculate tax.'));
			} else if (quote.tax_lines && quote.tax_lines.length) {
				quote.tax_lines.forEach(function (line) {
					group.appendChild(h('div', { class: 'hb-row' }, [
						h('span', {}, (quote.tax_included ? 'Includes ' : '') + line.label + (line.rate ? ' (' + line.rate + '%)' : '')),
						h('span', {}, money(Number(line.amount_minor || 0)))
					]));
				});
			} else {
				group.appendChild(h('div', { class: 'hb-row' }, [
					h('span', {}, quote.tax_included ? 'Tax included' : 'Tax'),
					h('span', {}, money(Number(quote.tax_minor || 0)))
				]));
			}
		}
		if (!quote.address_needed) {
			group.appendChild(h('div', { class: 'hb-row hb-total' }, [
				h('strong', {}, quote.has_estimate ? 'Indicative total' : 'Total'),
				h('strong', {}, money(Number(quote.total_minor || 0)))
			]));
		}
		return group;
	}
	function redraw() { render(); }

	/* ---------- rewards: the customer's balance, vouchers and points. The server recomputes every figure. ---------- */
	function newLoyalty() { return { key: '', loading: false, data: null, error: '', points: '', ids: [], seq: 0, email: '', touched: false, auto: false, showAll: false }; }
	/* Staff bookings: the owner's Team setting decides whether the customer must verify their email before benefits apply. */
	function realEmail() { var e = String(state.customer.email || '').trim(); return emailOk(e) && !/@no-email\.invalid$/i.test(e) ? e : ''; }
	function staffTrusted() { return !!(cfg.staffBenefits && cfg.staffBenefits.trusted); }
	function benefitsIdentityOk() { return state.staffEntry ? (!!realEmail() && (staffTrusted() || !!state.otp.verified)) : !!state.otp.verified; }
	function planIdentityOk() { return state.staffEntry ? (staffTrusted() ? !!(state.customer.phone || realEmail()) : (!!realEmail() && !!state.otp.verified)) : true; }
	function loyaltyApplies() {
		return !!(cfg.loyalty && cfg.loyalty.enabled) && benefitsIdentityOk() && !!String(state.customer.email || '').trim()
			&& cartLines().length > 0 && !hasSubscription() && !(hasEstimate() && pay.enquiry);
	}
	function planCoverNow() { var p = chosenPlan(); return p ? Math.min(subtotal(), p.cover_minor) : 0; }
	function loyaltyOn() { var d = state.loyalty.data; return !!(loyaltyApplies() && d && d.enabled && d.verified); }
	function loyaltyDiscount() { return loyaltyOn() ? state.loyalty.data.total_discount_minor : 0; }
	function loyaltySel() { return loyaltyOn() ? [state.loyalty.data.redeem.points, state.loyalty.data.applied_ids, planCoverNow()] : [0, [], planCoverNow()]; }
	/** The chosen plan pays for the whole booking, so there is nothing left for rewards to discount. */
	function planCoversAll() { return !!(chosenPlan() && subtotal() > 0 && planCoverNow() >= subtotal()); }
	function withLoyalty(body) {
		if (loyaltyApplies() || planCoverNow()) {
			var sel = loyaltySel();
			body.email = String(state.customer.email).trim(); body.redeem_points = sel[0]; body.reward_ids = sel[1]; body.plan_cover_minor = sel[2];
		}
		return body;
	}
	function rewardsRow(minor) { return h('div', { class: 'hb-row hb-rewards-row' }, [h('span', {}, 'Rewards applied'), h('span', {}, '− ' + money(minor))]); }
	function loyaltyKey() { var L = state.loyalty; return JSON.stringify([String(state.customer.email || '').trim().toLowerCase(), cartItems(), L.points, L.ids, planCoverNow()]); }
	function loadLoyalty() {
		var L = state.loyalty;
		if (!loyaltyApplies()) { if (L.key || L.data) { state.loyalty = newLoyalty(); } return; }
		var em = String(state.customer.email || '').trim().toLowerCase();
		if (L.email !== em) { L.email = em; L.points = ''; L.ids = []; L.data = null; L.key = ''; L.touched = false; L.auto = false; L.showAll = false; }   // never carry one customer's choices to another
		var k = loyaltyKey();
		if (L.key === k) { return; }
		var seq = ++L.seq; L.key = k; L.loading = true; L.error = '';
		function current() { return state.loyalty === L && L.seq === seq; }
		api('/loyalty/booking-quote', { method: 'POST', body: { email: String(state.customer.email).trim(), items: cartItems(), redeem_points: Number(L.points) || 0, reward_ids: L.ids, plan_cover_minor: planCoverNow() } })
			.then(function (r) {
				if (!current()) { return; }
				L.data = r;
				if (r && r.enabled && r.verified) {
					// Show what the server really applies, and do not ask for it again.
					L.points = r.redeem.points > 0 ? String(r.redeem.points) : ''; L.ids = r.applied_ids.slice(); L.key = loyaltyKey();
					// A customer booking for themselves starts with their best voucher applied (once). Team bookings never do: the team member ticks it.
					if (!state.staffEntry && !L.touched && !L.auto && !L.ids.length && !(Number(L.points) > 0)) {
						var best = bestVoucher(r);
						if (best) { L.auto = true; L.ids = [best.id]; L.key = ''; }
					}
				}
			})
			.catch(function (e) { if (current()) { L.data = null; L.error = e.message || 'Rewards unavailable'; } })
			.then(function () { if (current()) { L.loading = false; redraw(); } });
	}
	/** Team entry: say why no rewards are shown, so an empty area is never a mystery. */
	function staffRewardsNote() {
		if (!state.staffEntry || hasSubscription() || planCoversAll() || !cartLines().length || !(cfg.loyalty && cfg.loyalty.enabled)) { return null; }
		var txt = '';
		if (!realEmail()) { txt = 'Rewards: enter the customer’s email to check their points and vouchers.'; }
		else if (!benefitsIdentityOk()) { txt = 'Rewards: ask the customer to verify their email to use their points and vouchers.'; }
		else {
			var d = state.loyalty.data;
			if (!d || !d.enabled || !d.verified) { return null; }
			if (!d.account) { txt = 'Rewards: this customer has no rewards account yet, so there are no points or vouchers to apply.'; }
			else if (!d.balance && !d.vouchers.length) { txt = 'Rewards: this customer has no points or vouchers to apply right now.'; }
			else { return null; }
		}
		return h('p', { class: 'hb-muted hb-rewards-note', role: 'status' }, txt);
	}
	/** The voucher worth most right now: biggest saving, then the one that expires first. */
	function bestVoucher(d) {
		var list = (d && d.vouchers ? d.vouchers : []).filter(function (v) { return v.usable && v.saving_minor > 0; });
		list.sort(function (a, b) {
			if (a.saving_minor !== b.saving_minor) { return b.saving_minor - a.saving_minor; }
			var ea = a.expires || '9999-12-31', eb = b.expires || '9999-12-31';
			if (ea !== eb) { return ea < eb ? -1 : 1; }
			return a.id - b.id;
		});
		return list[0] || null;
	}
	function rwdDate(ymd) {
		var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(ymd || ''));
		if (!m) { return ''; }
		try { return new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }); } catch (e) { return String(ymd); }
	}
	/* The rewards box on the booking sheet. Display only: the server works every figure out again when the booking is placed. */
	function viewLoyalty() {
		if (!loyaltyApplies() || planCoversAll()) { return null; }
		var L = state.loyalty, d = L.data, lc = cfg.loyalty;
		function word(n) { return n === 1 ? lc.point : lc.points; }
		if (!d) {
			if (L.loading) { return h('p', { class: 'hb-muted', role: 'status' }, 'Checking your rewards…'); }
			return L.error ? h('p', { class: 'hb-muted', role: 'status' }, 'Your rewards could not be loaded just now. You can still book.') : null;
		}
		if (!d.enabled || !d.verified || (!d.balance && !d.vouchers.length && !d.earn_points)) { return null; }
		// Points and rewards earned by THIS booking are given once it is completed and paid, so only what the customer already holds is shown here.
		if (!(d.balance > 0 || d.vouchers.length)) { return null; }
		var staff = !!state.staffEntry, one = d.mix === 'one', single = d.stack === 'single';
		var canPoints = !!(d.account && d.redeem.available);
		var w = h('section', { class: 'hb-block hb-rewards' + (L.loading ? ' is-busy' : ''), id: 'hb-block-rewards' }, [
			h('div', { class: 'hb-block-head' }, [
				h('p', { class: 'hb-block-title' }, staff ? 'Customer rewards' : 'Use your rewards'),
				h('p', { class: 'hb-block-sub' }, (staff ? 'Optional. ' : 'Optional. ') + (one ? 'Use points or one voucher on this booking.' : 'Apply points or vouchers ' + (staff ? 'this customer already holds.' : 'you already hold.')))
			])
		]);
		// one summary line: what is held
		var held = [];
		if (d.account && d.balance > 0) { held.push(h('span', {}, [(staff ? 'Their balance: ' : 'Your balance: '), h('strong', {}, d.balance + ' ' + word(d.balance) + (lc.redeem ? ' · worth ' + money(d.balance_value_minor) : ''))])); }
		if (d.vouchers.length) { held.push(h('span', {}, [h('strong', {}, String(d.vouchers.length)), ' voucher' + (d.vouchers.length === 1 ? '' : 's')])); }
		if (L.loading) { held.push(h('span', { class: 'hb-rwd-spin', role: 'status' }, [h('i', { class: 'hb-spin', 'aria-hidden': 'true' }), 'Updating…'])); }
		if (held.length) { w.appendChild(h('p', { class: 'hb-rwd-sum' }, held)); }

		// vouchers: identical ones are grouped (x3), best first, only the top two until "Show all"
		if (d.vouchers.length) {
			var groups = [], byKey = {};
			d.vouchers.forEach(function (v) {
				var k = [v.label, v.type, v.usable ? v.saving_minor : -1, v.expires || ''].join('|');
				var g = byKey[k];
				if (!g) { g = byKey[k] = { v: v, ids: [], applied: false, usable: !!v.usable }; groups.push(g); }
				g.ids.push(v.id);
				if (L.loading ? L.ids.indexOf(v.id) > -1 : v.applied) { g.applied = true; }   // while the server answers, show the choice just made
			});
			groups.sort(function (a, b) {
				if (a.applied !== b.applied) { return a.applied ? -1 : 1; }
				if (a.usable !== b.usable) { return a.usable ? -1 : 1; }
				if (a.v.saving_minor !== b.v.saving_minor) { return b.v.saving_minor - a.v.saving_minor; }
				var ea = a.v.expires || '9999-12-31', eb = b.v.expires || '9999-12-31';
				return ea < eb ? -1 : (ea > eb ? 1 : 0);
			});
			var shown = L.showAll ? groups : groups.slice(0, 2);
			w.appendChild(h('p', { class: 'hb-rwd-title' }, 'Vouchers'));
			var box = h('div', { class: 'hb-plans' });
			shown.forEach(function (g) {
				box.appendChild(h('label', { class: 'hb-plan' + (g.applied ? ' is-on' : '') + (g.usable ? '' : ' is-off') }, [
					h('input', { type: 'checkbox', name: 'hb-voucher', checked: g.applied ? 'checked' : false, disabled: g.usable ? false : 'disabled', onclick: function () {
						L.touched = true;
						if (g.applied) { L.ids = L.ids.filter(function (x) { return g.ids.indexOf(x) < 0; }); }
						else {
							var pick = g.ids[0];
							L.ids = single ? [pick] : L.ids.concat([pick]);   // one voucher at a time: choosing another replaces it
							if (one) { L.points = ''; }                        // one reward only: a voucher replaces points
						}
						redraw();
					} }),
					h('span', {}, [
						h('strong', {}, [g.v.label, g.ids.length > 1 ? h('span', { class: 'hb-rwd-count' }, '× ' + g.ids.length) : null]),
						h('small', {}, g.usable ? 'Saves ' + money(g.v.saving_minor) + (g.v.expires ? ' · expires ' + rwdDate(g.v.expires) : '') : g.v.note)
					])
				]));
			});
			w.appendChild(box);
			if (groups.length > 2) {
				w.appendChild(h('button', { type: 'button', class: 'hb-rwd-more', onclick: function () { L.showAll = !L.showAll; redraw(); } }, L.showAll ? 'Show fewer' : 'Show all ' + d.vouchers.length + ' vouchers'));
			}
		}

		// points: quick choices instead of a plus and minus box
		if (canPoints) {
			var max = d.redeem.max_points, cur = Number(L.points) || 0, picks = [0];
			[500, 1000, 2000].forEach(function (n) { if (n < max) { picks.push(n); } });
			picks.push(max);
			w.appendChild(h('p', { class: 'hb-rwd-title' }, 'Use ' + lc.points));
			var chips = h('div', { class: 'hb-points-row' });
			picks.forEach(function (n) {
				chips.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm' + (cur === n ? ' is-on' : ''), 'aria-pressed': cur === n ? 'true' : 'false', onclick: function () {
					L.touched = true; L.points = n ? String(n) : '';
					if (one && n > 0) { L.ids = []; }                          // one reward only: points replace a voucher
					redraw();
				} }, n === 0 ? 'None' : (n === max ? 'Most (' + n.toLocaleString() + ')' : n.toLocaleString())));
			});
			w.appendChild(chips);
			w.appendChild(h('label', { class: 'hb-rwd-other' }, ['Or type an amount (up to ' + max.toLocaleString() + ')', h('input', { type: 'number', min: '0', max: String(max), step: '1', inputmode: 'numeric', 'data-k': 'loyalty-points', 'aria-label': 'Points to use', value: L.points,
				onchange: function (e) { var n = Math.max(0, Math.floor(Number(e.target.value) || 0)); L.touched = true; L.points = n ? String(n) : ''; if (one && n > 0) { L.ids = []; } redraw(); } })]));
			// (the points line is not repeated here: 'Customer saves' below says it)
		} else if (d.redeem.message) {
			w.appendChild(h('p', { class: 'hb-muted' }, d.redeem.message));
		}

		// the rule, said once and only when there is a real choice to make
		if (one && canPoints && d.vouchers.length) { w.appendChild(h('p', { class: 'hb-muted hb-rule-note' }, 'One reward per booking: use points or a voucher. Choosing one replaces the other.')); }
		else if (!one && single && d.vouchers.length > 1) { w.appendChild(h('p', { class: 'hb-muted hb-rule-note' }, 'One voucher can be used on a booking. Choosing another replaces it.')); }
		if (d.rewards_discount_minor > 0) { w.appendChild(h('div', { class: 'hb-row hb-total' }, [h('strong', {}, staff ? 'Customer saves' : 'You save'), h('strong', {}, money(d.rewards_discount_minor))])); }
		/* the Updating spinner is at the top of the box */
		return w;
	}

	/* ---------- cart ---------- */
	function lineFor(variantId) {
		var l = cfg.lines[String(variantId)];
		if (!l) { return null; }
		return {
			product: { product_id: l.product_id, name: l.name, duration: l.duration },
			variation: { variant_id: l.variant_id, title: l.title, price_minor: l.price, original_minor: l.original, pricing_mode: l.mode, is_combo: l.combo, interval: l.interval, times: l.times, trial_days: l.trial_days, signup_fee: l.signup_fee }
		};
	}
	function setQty(variantId, q) {
		var base = lineFor(variantId);
		if (!base) { return false; }
		var other = cartLines().some(function (l) { return String(l.variation.variant_id) !== String(variantId); });
		if (q > 0 && (base.variation.pricing_mode === 'subscription' || hasSubscription()) && other) {
			if (sheet.hidden) { openSheet(); }
			state.error = 'Purchase each recurring subscription separately. Remove the current cart items first.'; redraw();
			return false;
		}
		if (q > 1 && base.variation.pricing_mode === 'subscription') {
			state.error = 'Recurring subscriptions can only be purchased one at a time.'; redraw(); return false;
		}
		if (q < 1) { delete state.cart[variantId]; }
		else if (q <= MAX_QTY) { base.qty = q; state.cart[variantId] = base; }
		state.error = '';
		if (state.time && needsAppointment()) { state.apptReset = true; }   // the visit length changes with the services: say so
		state.slots = null; state.time = '';
		saveCart(); syncBar();
		if (sheet.hidden) { return; }
		if (!cartLines().length) { resetSelections(); closeSheet(); return; }
		if (state.date && needsAppointment()) { loadSlots(); } else { redraw(); } // new services can change how long the visit takes
		return true;
	}
	function saveCart() {
		try {
			var o = {};
			Object.keys(state.cart).forEach(function (k) { o[k] = state.cart[k].qty; });
			window.sessionStorage.setItem(STORE, JSON.stringify(o));
		} catch (e) { /* storage can be unavailable; the cart then lasts for this page only */ }
	}
	function restoreCart() {
		try {
			var o = JSON.parse(window.sessionStorage.getItem(STORE) || '{}');
			Object.keys(o).forEach(function (k) {
				var q = parseInt(o[k], 10), base = lineFor(k);
				if (base && q > 0 && q <= MAX_QTY && !(base.variation.pricing_mode === 'subscription' && q !== 1)
					&& !(Object.keys(state.cart).length && (base.variation.pricing_mode === 'subscription' || Object.keys(state.cart).some(function (id) { return state.cart[id].variation.pricing_mode === 'subscription'; })))) { base.qty = q; state.cart[k] = base; }
			});
		} catch (e) { /* ignore a damaged or missing cart */ }
	}
	function clearCart() { state.cart = {}; saveCart(); syncBar(); }

	/** The floating cart bar: shown while the cart has something in it. The storefront script reads its count and total. */
	function syncBar() {
		var lines = cartLines(), n = lines.reduce(function (s, l) { return s + l.qty; }, 0);
		if (!bar) { return; }
		bar.hidden = n === 0;
		var c = document.getElementById('sc-cart-count'), t = document.getElementById('sc-cart-total'), u = document.getElementById('sc-cart-unit'), m = document.getElementById('sc-cart-minutes');
		if (c) { c.textContent = String(n); }
		if (u) { u.textContent = n === 1 ? cfg.i18n.item : cfg.i18n.items; }
		if (t) { t.textContent = (hasEstimate() ? cfg.i18n.from + ' ' : '') + money(subtotal()); }
		if (m) { m.textContent = (cfg.showDuration !== false && minutes()) ? minutes() + ' min' : ''; }
	}

	function openSheet() {
		if (!cartLines().length) { return; }
		state.error = '';
		opener = document.activeElement;
		sheet.hidden = false;
		document.documentElement.style.overflow = 'hidden';
		render();
		if (cfg.user && !state.staffEntry) { loadPreferredAddress(); }
		var x = sheet.querySelector('.hb-sheet-x');
		if (x) { x.focus(); }
		if (state.apptReset) { window.setTimeout(guideToPending, 50); }
	}
	function closeSheet() {
		sheet.hidden = true;
		document.documentElement.style.overflow = '';
		if (state.done) { resetAfterBooking(); }
		if (opener && opener.focus) { try { opener.focus(); } catch (e) { /* the opener may be gone */ } }
	}
	/** An emptied cart starts the next booking fresh: every choice is cleared, but the customer's name, email, phone and saved addresses are kept. */
	function resetSelections() {
		state.date = ''; state.time = ''; state.slots = null; state.slotsError = ''; state.slotQuoteKey = ''; state.slotSelectionNotice = ''; state.slotChecking = false; state.apptReset = false; state.detailsUnlocked = false;
		state.location = singleLocation; state.visitType = ''; state.staffId = 0; state.entryStaff = (cfg.staffIsTech && cfg.myStaffId) ? cfg.myStaffId : 0;
		state.collectBilling = false; state.billingSameAsService = true; state.addrOpen = false; state.billOpen = false; state.refOpen = false;
		state.tax = { key: '', loading: false, quote: null, error: '' };
		state.loyalty = newLoyalty(); giftDismissed = false; state.complimentarySlots = null;
		state.recv = ''; state.recvMethod = ''; state.recvAmount = ''; state.payMethod = ''; state.payChoice = 'full'; state.partialAmount = ''; state.payReported = false; state.payBusy = false; state.payError = '';
		state.planId = 0; state.plans = { key: '', list: [], loading: false };
		state.error = '';
	}
	/** A finished booking must not leave a used code, slot or payment choice behind for the next one. */
	function resetAfterBooking() {
		state.done = null; state.key = String(Date.now()) + Math.random().toString(36).slice(2);
		state.otp = { sent: false, verified: !!cfg.user, error: '', busy: false, code: '' };
		state.askVerify = false;
		state.date = ''; state.time = ''; state.slots = null; state.slotsError = ''; state.slotQuoteKey = ''; state.slotSelectionNotice = ''; state.slotChecking = false; state.detailsUnlocked = false;
		// Each new storefront booking starts as a customer booking, never a
		// leftover staff-assisted booking or another customer's identity.
		state.staffEntry = !!(cfg.staffMode && cfg.canStaffEntry);
		state.tax = { key: '', loading: false, quote: null, error: '' };
		state.customer = { name: cfg.user ? cfg.user.name : '', email: cfg.user ? cfg.user.email : '', phone: '', alt: '' };
		state.address = newServiceAddress(); state.billingAddress = newBillingAddress(); state.billingSameAsService = true; state.collectBilling = false; state.prefillEmail = ''; state.savedAddress = {}; state.savedList = []; state.addressSource = 'business-default';
		state.entryDone = false; state.serviceDate = ''; state.entryStaff = (cfg.staffIsTech && cfg.myStaffId) ? cfg.myStaffId : 0;
		state.location = singleLocation; state.visitType = ''; state.staffId = 0; state.addrOpen = false; state.billOpen = false; state.refOpen = false;
		state.match = null; state.matchKey = ''; state.loyalty = newLoyalty(); giftDismissed = false;
		state.recv = ''; state.recvMethod = ''; state.recvAmount = ''; state.payMethod = ''; state.payChoice = 'full'; state.partialAmount = ''; state.payReported = false; state.payBusy = false; state.payError = '';
		state.planId = 0; state.plans = { key: '', list: [], loading: false };
		state.offers = false; state.marketing = { key: '', status: 'unknown', consent_requested: false }; state.referral = { key: '', eligible: null };
	}

	/* ---------- cart / summary card (always visible once the sheet is open; not a gated block) ---------- */
	function viewSummary() {
		var lines = cartLines();
		var card = h('section', { class: 'hb-summary' });
		card.appendChild(h('div', { class: 'hb-summary-head' }, [h('strong', {}, cfg.i18n.cart), h('span', {}, (hasEstimate() ? 'From ' : 'Subtotal ') + money(subtotal()))]));
		if (!lines.length) { card.appendChild(h('p', { class: 'hb-muted' }, cfg.i18n.empty)); return card; }
		var list = h('ul', { class: 'hb-cart-items' });
		lines.forEach(function (l) {
			var id = l.variation.variant_id;
			var label = cartLineTitle(l);
			if (isGiftLine(l)) {
				// Exactly ONE unit is free on this booking; any further units are charged as normal.
				var charged = paidQty(l);
				list.appendChild(h('li', { class: 'hb-cart-item hb-cart-gift' }, [
					h('div', { class: 'hb-cart-item-body' }, [
						h('strong', {}, label),
						h('span', { class: 'hb-muted' }, charged > 0
							? '1 free with your first booking · ' + charged + ' × ' + money(l.variation.price_minor) + ' charged'
							: 'Free with your first booking' + (l.variation.price_minor > 0 ? ' · worth ' + money(l.variation.price_minor) : ''))
					]),
					h('span', { class: 'hb-gift-tag' }, charged > 0 ? '1 FREE' : 'FREE'),
					h('span', { class: 'hb-qty' }, [
						h('button', { type: 'button', 'data-k': 'minus-' + id, 'aria-label': l.qty > 1 ? cfg.i18n.removeOne : 'Remove the free service', onclick: function () { if (l.qty <= 1) { giftDismissed = true; } setQty(id, l.qty - 1); } }, '−'),
						h('span', { 'aria-live': 'polite' }, String(l.qty)),
						h('button', { type: 'button', 'data-k': 'plus-' + id, 'aria-label': cfg.i18n.addOne, onclick: function () { setQty(id, l.qty + 1); } }, '+')
					])
				]));
				return;
			}
			var body = h('div', { class: 'hb-cart-item-body' }, [
				h('strong', {}, label),
				h('span', { class: 'hb-muted' }, (l.variation.pricing_mode === 'subscription' ? 'Recurring · ' : (l.product.duration && cfg.showDuration !== false ? l.product.duration + ' min · ' : '')) + (l.variation.pricing_mode === 'estimate' ? cfg.i18n.from + ' ' : '') + money(l.variation.price_minor) + (l.variation.pricing_mode === 'subscription' ? ' / ' + intervalLabel(l.variation) + (l.variation.trial_days ? ' · ' + l.variation.trial_days + '-day trial' : '') + (l.variation.signup_fee ? ' · setup ' + money(l.variation.signup_fee) : '') : ''))
			]);
			// This service is in the cart but is not free on this booking. Never leave that unexplained.
			if (GIFT && +id === GIFT && giftOfferPossible()) {
				body.appendChild(h('span', { class: 'hb-muted hb-gift-note' }, loyaltyOn() && state.loyalty.data.prior_bookings > 0
					? 'Charged in full — the free first-booking offer is for new customers.'
					: !state.otp.verified
						? 'Free on your first booking — confirmed when you verify your email below.'
						: 'Charged on this booking — the free first-booking offer does not apply to it.'));
			}
			list.appendChild(h('li', { class: 'hb-cart-item' }, [
				body,
				h('span', { class: 'hb-qty' }, [
					h('button', { type: 'button', 'data-k': 'minus-' + id, 'aria-label': cfg.i18n.removeOne, onclick: function () { setQty(id, l.qty - 1); } }, '−'),
					h('span', { 'aria-live': 'polite' }, String(l.qty)),
					h('button', { type: 'button', 'data-k': 'plus-' + id, 'aria-label': cfg.i18n.addOne, onclick: function () { setQty(id, l.qty + 1); } }, '+')
				])
			]));
		});
		card.appendChild(list);
		/* Tax is visible with the cart rather than appearing only during payment. */
		var quote = state.tax.quote, taxes = h('div', { class: 'hb-cart-taxes', role: 'status' });
		if (quote) {
			if (quote.tax_enabled && quote.address_needed) {
				taxes.appendChild(h('p', { class: 'hb-tax-pending' }, 'Taxes will be calculated after you confirm your address.'));
			} else {
				if (!quote.has_estimate) { appendDiscountRows(taxes, withImpliedDiscount(quote)); }
				if (quote.tax_enabled) {
					taxes.appendChild(h('div', { class: 'hb-row' }, [
						h('span', {}, quote.tax_included ? 'Tax included in price' : 'Estimated tax'),
						h('strong', {}, money(Number(quote.tax_minor || 0)))
					]));
				}

			}
		} else if (cfg.taxEnabled) {
			taxes.appendChild(h('p', { class: 'hb-tax-pending' },
				state.tax.loading ? 'Calculating applicable taxes…' :
				state.tax.error ? 'We couldn’t calculate tax yet. Please check your details.' : 'Checking applicable taxes…'));
		}
		if (taxes.childNodes.length) card.appendChild(taxes);
		return card;
	}

	/* ---------- the free first-booking service: offered, never added behind the customer's back ---------- */
	/** Could this booking carry the free service at all? Used to word the cart, not to promise it. */
	function giftOfferPossible() {
		var gl = GIFT ? cfg.lines[String(GIFT)] : null;
		return !!gl && 'fixed' === gl.mode && (!state.staffEntry || benefitsIdentityOk()) && !hasSubscription() && !(hasEstimate() && pay.enquiry);
	}
	function giftOffer() {
		if (!giftOfferPossible() || giftDismissed || state.cart[String(GIFT)]) { return null; }
		var d = loyaltyOn() ? state.loyalty.data : null;
		if (state.staffEntry && !d) { return null; }       // staff: only once the customer's history is known
		if (d) { if (d.prior_bookings !== 0) { return null; } }       // verified: history is known
		else if (cfg.user || state.otp.verified) { return null; }    // signed in: wait for the quote instead of guessing
		// else: a guest. Offer it now; the server confirms it once the email is verified.
		if (giftQualifying() <= GIFT_MIN) { return null; }
		return cfg.lines[String(GIFT)];
	}
	/** Team entry: when the free first-booking service is not offered yet, say what is missing. */
	function giftStaffHint() {
		if (!state.staffEntry || !GIFT || hasSubscription() || giftDismissed || state.cart[String(GIFT)] || giftOffer()) { return null; }
		var gl = cfg.lines[String(GIFT)];
		if (!gl || 'fixed' !== gl.mode || (hasEstimate() && pay.enquiry)) { return null; }
		var d = loyaltyOn() ? state.loyalty.data : null, txt = '';
		if (d && d.prior_bookings > 0) { txt = 'not available, this customer has booked before.'; }
		else if (giftQualifying() <= GIFT_MIN) { txt = 'offered to a first-time customer when the other services come to more than ' + money(GIFT_MIN) + '.'; }
		else if (!realEmail()) { txt = 'enter the customer’s email to check if this is their first booking.'; }
		else if (!benefitsIdentityOk()) { txt = 'ask the customer to verify their email to check if they qualify.'; }
		else if (!d) { txt = 'checking…'; }
		else { return null; }
		var name = gl.name + (gl.title && gl.title !== gl.name && !/^Default/.test(gl.title) ? ' (' + gl.title + ')' : '');
		return h('p', { class: 'hb-muted hb-gift-hint', role: 'status' }, '🎁 Free first-booking service (' + name + '): ' + txt);
	}
	/* ---------- Loyalty milestone for visits: shown from the very first visit, drawn here so it never depends on the cart or the step ---------- */
	function rewardText(r) {
		if (!r) { return ''; }
		if (r.type === 'credit') { return money(+r.minor || 0) + ' cashback credit'; }
		if (r.type === 'percent') { return (+r.percent) + '% off' + (r.max_minor > 0 ? ' (up to ' + money(+r.max_minor) + ')' : ''); }
		if (r.type === 'points') { return r.points + ' ' + (r.points === 1 ? cfg.loyalty.point : cfg.loyalty.points).toLowerCase(); }
		return r.label || 'a reward';
	}
	function ordinal(n) { var s = ['th', 'st', 'nd', 'rd'], v = n % 100; return n + (s[(v - 20) % 10] || s[v] || s[0]); }
	function viewMilestone() {
		var plan = cfg.rewardPlan, visits = plan && plan.enabled ? (plan.visits || []) : [];
		if (!visits.length || !cartLines().length || hasSubscription() || hasEstimate() || planCoversAll()) { return null; }
		var staff = state.staffEntry, d = loyaltyOn() ? state.loyalty.data : null;
		var known = !!(d && typeof d.visits_done === 'number');
		var card = h('section', { class: 'hb-milestone', id: 'hb-milestone', role: 'status' });
		var head = h('div', { class: 'hb-ms-head' }, [h('span', { class: 'hb-ms-label' }, 'Loyalty milestone')]);
		card.appendChild(head);
		// Someone we already know (signed in, or found by phone/email) but whose visit count is not confirmed yet: do not guess.
		if (!known && ((!staff && cfg.user) || (staff && state.match))) {
			card.appendChild(h('p', { class: 'hb-ms-text' }, staff ? 'Existing customer. Their visit count and next reward show once their email is confirmed.' : 'Your visit count and next reward show once your email is confirmed.'));
			return card;
		}
		var n = known ? d.visits_done + 1 : 1, now = [], later = null;
		function hit(v) { return n === v.visit || (v.every > 0 && n > v.visit && (n - v.visit) % v.every === 0); }
		function nextAt(v) { return v.visit > n ? v.visit : (v.every > 0 ? v.visit + Math.ceil((n + 1 - v.visit) / v.every) * v.every : 0); }
		visits.forEach(function (v) {
			if (hit(v)) { now.push(v); return; }
			var at = nextAt(v);
			if (at && (!later || at < later.at)) { later = { at: at, v: v }; }
		});
		if (!now.length && !later) { return null; }
		head.appendChild(h('span', { class: 'hb-ms-meta' }, later ? 'Visit ' + n + ' of ' + later.at : 'Visit ' + n));
		if (later && later.at <= 6) {
			var st = h('div', { class: 'hb-ms-stamps' });
			for (var i = 1; i <= later.at; i++) {
				if (i > 1) { st.appendChild(h('i', { class: 'hb-ms-link' + (i <= n ? ' is-on' : '') })); }
				st.appendChild(h('span', { class: 'hb-ms-stamp' + (i <= n ? ' is-on' : '') }, i <= n ? '✓' : ''));
			}
			card.appendChild(st);
		}
		var lines = [];
		if (now.length) { lines.push(h('span', {}, [h('b', {}, now.map(function (v) { return rewardText(v.reward); }).join(' + ')), ' after this visit is completed and paid'])); }
		if (later) { lines.push(h('span', { class: 'hb-ms-later' }, rewardText(later.v.reward) + ' at visit ' + later.at)); }
		card.appendChild(h('div', { class: 'hb-ms-foot' }, lines));
		if (!known) { card.appendChild(h('p', { class: 'hb-ms-note' }, staff ? 'Counted as a first visit. Updates if the customer is an existing one.' : 'Counted as your first visit. Verify your email if you have booked with us before.')); }
		return card;
	}
	function viewGiftOffer() {
		var gl = giftOffer();
		if (!gl) { return null; }
		var name = gl.name + (gl.title && gl.title !== gl.name && !/^Default/.test(gl.title) ? ' (' + gl.title + ')' : '');
		return h('section', { class: 'hb-gift-offer', role: 'status' }, [
			h('span', { class: 'hb-gift-ico', 'aria-hidden': 'true' }, '🎁'),
			h('div', { class: 'hb-gift-offer-body' }, [
				h('strong', {}, 'Free first-booking service'),
				h('span', { class: 'hb-gift-line' }, name + (gl.price > 0 ? ' (worth ' + money(gl.price) + ')' : '') + ', free with this booking.' + (loyaltyOn() ? '' : ' Confirmed after email verification.'))
			]),
			h('div', { class: 'hb-gift-offer-actions' }, [
				h('button', { type: 'button', class: 'hb-gift-add', 'data-k': 'gift-add', onclick: function () { setQty(String(GIFT), 1); } }, 'Add free'),
				h('button', { type: 'button', class: 'hb-gift-skip', 'data-k': 'gift-skip', onclick: function () { giftDismissed = true; redraw(); } }, 'No thanks')
			])
		]);
	}

	/* ---------- separate entry paths: public self-booking vs staff for customer ---------- */
	function viewBookingMode() {
		if (!cfg.canStaffEntry) { return null; }
		var staff = state.staffEntry;
		function opt(label, on, url) {
			return h('label', { class: 'hb-mode-opt' + (on ? ' is-on' : '') }, [
				h('input', { type: 'radio', name: 'hb-mode', 'data-k': 'mode-' + label, checked: on ? 'checked' : false, onchange: function () { if (!on) { window.location.href = url; } } }),
				h('span', {}, label)
			]);
		}
		return h('div', { class: 'hb-mode-row', role: 'radiogroup', 'aria-label': 'Who is this booking for' }, [
			h('span', { class: 'hb-mode-row-label' }, 'Booking for'),
			opt('A customer', staff, cfg.staffUrl),
			opt('Myself', !staff, cfg.customerUrl)
		]);
	}

	/* ---------- block: location ---------- */
	function locationDone() { return !!state.location; }
	function viewLocation() {
		return h('section', { class: 'hb-block', id: 'hb-block-location' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Where should we do the work?')]),
			h('div', { class: 'hb-choice hb-choice-2', role: 'radiogroup', 'aria-label': 'Service location' }, [
				choiceCard('hb-location', '📍', 'At the business', '', state.location === 'business', function () { state.location = 'business'; state.visitType = ''; state.date = ''; state.time = ''; redraw(); }),
				choiceCard('hb-location', '🏠', 'At my location', '', state.location === 'customer', function () { state.location = 'customer'; state.visitType = cfg.scheduled ? 'appointment' : ''; state.date = ''; state.time = ''; redraw(); })
			])
		]);
	}
	function choiceCard(group, icon, title, desc, checked, onclick) {
		return h('label', { class: 'hb-choice-card' + (checked ? ' is-on' : '') }, [
			h('input', { type: 'radio', name: group, 'data-k': group + '-' + title, checked: checked ? 'checked' : false, onchange: onclick }),
			icon ? h('span', { class: 'hb-choice-ico' }, icon) : null,
			h('span', { class: 'hb-choice-text' }, desc ? [h('span', { class: 'hb-choice-title' }, title), h('span', { class: 'hb-choice-desc' }, desc)] : [h('span', { class: 'hb-choice-title' }, title)]),
			h('span', { class: 'hb-choice-check' }, '✓')
		]);
	}

	/* ---------- block: visit type (walk-in / appointment) — only when the business takes appointments and the visit is at the business ---------- */
	function isDone() { return !!(state.staffEntry && state.entryDone && !hasSubscription()); }
	function todayStr() { var t = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; }; return t.getFullYear() + '-' + p(t.getMonth() + 1) + '-' + p(t.getDate()); }
	function entryStateDone() { return !isDone() || (/^\d{4}-\d{2}-\d{2}$/.test(state.serviceDate) && state.serviceDate <= todayStr()); }
	function viewEntryState() {
		var box = h('section', { class: 'hb-block', id: 'hb-block-entry' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Has the service been done?'), h('p', { class: 'hb-block-sub' }, 'Choose "Already done" to record a visit that is finished. The customer is sent only the thank-you and invoice.')]),
			h('div', { class: 'hb-choice hb-choice-2', role: 'radiogroup', 'aria-label': 'Service status' }, [
				choiceCard('hb-entry', '🗓️', 'Now or upcoming', 'Walk-in or a future appointment', !state.entryDone, function () { state.entryDone = false; redraw(); }),
				choiceCard('hb-entry', '✅', 'Already done', 'Record a finished visit', state.entryDone, function () { state.entryDone = true; state.visitType = ''; state.date = ''; state.time = ''; if (!state.serviceDate) { state.serviceDate = todayStr(); } redraw(); })
			])
		]);
		if (state.entryDone) {
			box.appendChild(h('label', { class: 'hb-field' }, ['Date the service was done', h('input', { type: 'date', 'data-k': 'service-date', value: state.serviceDate, max: todayStr(), onchange: function (e) { state.serviceDate = e.target.value; redraw(); } })]));
			if (!entryStateDone()) { box.appendChild(h('p', { class: 'hb-error', role: 'alert' }, 'Choose a date up to today.')); }
		}
		return box;
	}
	/* ---------- team entry: who did / will do the work (optional) ---------- */
	function entryStaffApplies() { return !!(state.staffEntry && !hasSubscription() && !needsAppointment() && visitTypeDone() && state.staffLoaded && state.staff.length); }
	function viewEntryStaff() {
		var done = isDone();
		var sel = h('select', { 'data-k': 'entry-staff', onchange: function (e) { state.entryStaff = +e.target.value; redraw(); } }, [h('option', { value: '0' }, done ? 'Not recorded' : 'Assign as usual')].concat(state.staff.map(function (s) {
			return h('option', { value: s.id, selected: s.id === state.entryStaff ? 'selected' : false }, s.name);
		})));
		var box = h('section', { class: 'hb-block', id: 'hb-block-entry-staff' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, done ? 'Who did the service?' : 'Who will do it?'), h('p', { class: 'hb-block-sub' }, done ? 'Optional. Credit the technician who did the work.' : 'Optional. Leave as it is to let your assignment rule choose.')]),
			h('label', { class: 'hb-field' }, ['Technician', sel])
		]);
		var me = cfg.myStaffId && state.staff.some(function (s) { return s.id === cfg.myStaffId; });
		if (me && state.entryStaff !== cfg.myStaffId) {
			box.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm hb-me', onclick: function () { state.entryStaff = cfg.myStaffId; redraw(); } }, done ? 'It was me' : 'It will be me'));
		}
		return box;
	}
	function visitTypeApplies() { return !hasSubscription() && cfg.scheduled && state.location === 'business' && !isDone(); }
	function visitTypeDone() { return !visitTypeApplies() || !!state.visitType; }
	function viewVisitType() {
		return h('section', { class: 'hb-block', id: 'hb-block-visit-type' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'How would you like to visit?')]),
			h('div', { class: 'hb-choice hb-choice-2', role: 'radiogroup', 'aria-label': 'Visit type' }, [
				choiceCard('hb-visit', '🚶', 'Walk-in', 'Come over, no time slot', state.visitType === 'walkin', function () { state.visitType = 'walkin'; state.date = ''; state.time = ''; redraw(); }),
				choiceCard('hb-visit', '📅', 'Appointment', 'Pick a date and time', state.visitType === 'appointment', function () { state.visitType = 'appointment'; redraw(); })
			])
		]);
	}

	/* ---------- block: staff & time — when the booking needs a slot ---------- */
	function needsAppointment() { return !hasSubscription() && !isDone() && cfg.scheduled && (state.location === 'customer' || state.visitType === 'appointment'); }
	function apptApplies() { return needsAppointment() && visitTypeDone() && locationDone(); }
	function apptDone() { return !apptApplies() || !!(state.date && state.time && (!cfg.requireStaff || state.staffId)); }
	function viewAppt() {
		var wrap = h('section', { class: 'hb-block', id: 'hb-block-appt' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Your appointment'), h('p', { class: 'hb-block-sub' }, (state.staff.length > 1 || cfg.requireStaff) ? 'Choose a technician, then a date and time.' : 'Choose a date and time.')])
		]);
		var t = new Date(), pad = function (n) { return (n < 10 ? '0' : '') + n; };
		var today = t.getFullYear() + '-' + pad(t.getMonth() + 1) + '-' + pad(t.getDate());
		if (state.staff.length > 1 || cfg.requireStaff) {
			var sel = h('select', { 'data-k': 'staff', onchange: function (e) {
				state.staffId = +e.target.value;
				state.date = ''; state.time = ''; state.slots = null; state.slotQuoteKey = '';
				redraw();
			} }, [h('option', { value: '0' }, cfg.requireStaff ? 'Choose a technician' : 'Anyone available')].concat(state.staff.map(function (s) {
				return h('option', { value: s.id, selected: s.id === state.staffId ? 'selected' : false }, s.name);
			})));
			wrap.appendChild(h('label', { class: 'hb-field' }, ['Preferred technician', sel]));
		}
		if (cfg.requireStaff && !state.staffId) {
			wrap.appendChild(h('p', { class: 'hb-muted hb-step-hint', role: 'status' },
				!state.staffLoaded ? 'Loading technicians…' : state.staffError || !state.staff.length ?
				'Technicians are unavailable. Please contact the business.' :
				'Pick a technician above to see open times.'));
			return wrap;
		}
		var dateInput = h('input', { type: 'date', 'data-k': 'date', min: today, value: state.date, onchange: function (e) { state.date = e.target.value; state.time = ''; loadSlots(); } });
		dateInput.addEventListener('click', function () { try { if (dateInput.showPicker) { dateInput.showPicker(); } } catch (x) { /* the browser's own control still works */ } });
		function t12(tm) { var m = /^(\d{1,2}):(\d{2})/.exec(String(tm)); if (!m) { return String(tm); } var hr = +m[1]; return (hr % 12 || 12) + ':' + m[2] + ' ' + (hr < 12 ? 'AM' : 'PM'); }
		var haveSlots = !!(state.slots && state.slots.length && !state.slotsError);
		var timeSel = h('select', { 'data-k': 'time', 'aria-label': 'Appointment time', disabled: haveSlots ? false : 'disabled', onchange: function (e) { state.time = e.target.value; state.slotSelectionNotice = ''; state.apptReset = false; redraw(); } },
			[h('option', { value: '' }, !state.date ? 'Choose a date first' : (state.slots === null && !state.slotsError ? 'Checking…' : (haveSlots ? 'Select a time' : 'No times open'))) ].concat(haveSlots ? state.slots.map(function (sl) {
				return h('option', { value: sl.time, selected: state.time === sl.time ? 'selected' : false }, t12(sl.time));
			}) : []));
		wrap.appendChild(h('div', { class: 'hb-row2' }, [
			h('label', { class: 'hb-field' }, ['Appointment date', dateInput]),
			h('label', { class: 'hb-field' }, ['Time', timeSel])
		]));
		var box = h('div', { class: 'hb-slots', 'aria-live': 'polite' });
		if (state.apptReset && !state.time) { wrap.appendChild(h('p', { class: 'hb-error hb-slot-notice', role: 'status' }, 'You changed your services, so the visit length changed. Please choose your appointment time again.')); }
		if (state.slotSelectionNotice) { wrap.appendChild(h('p', { class: 'hb-error hb-slot-notice', role: 'status' }, state.slotSelectionNotice)); }
		if (state.slotsError) { box.appendChild(h('p', { class: 'hb-error' }, state.slotsError)); }
		else if (state.slots && !state.slots.length) { box.appendChild(h('p', { class: 'hb-muted' }, 'No times are open on this day. Please try another date.')); }
		if (state.slots && state.slots.length) {
			// Not shown: the chosen time as a plain element that booking-extras.js reads for its summary line and fold.
			var shadow = h('span', { class: 'hb-slots-shadow', hidden: 'hidden' });
			state.slots.forEach(function (sl) { shadow.appendChild(h('span', { class: 'hb-slot' + (state.time === sl.time ? ' is-on' : '') }, sl.time)); });
			box.appendChild(shadow);
		}
		wrap.appendChild(box);
		return wrap;
	}
	function loadSlots(preserveSelection) {
		// OTP verification may alter complimentary-service duration. Recheck the
		// appointment without silently discarding the time already selected.
		var previousTime = preserveSelection ? state.time : '';
		state.slots = null; state.slotsError = ''; state.slotSelectionNotice = '';
		state.complimentarySlots = []; state.slotChecking = !!previousTime;
		redraw();
		if (!state.date || (cfg.requireStaff && !state.staffId)) {
			state.slotQuoteKey = ''; state.slotChecking = false; return;
		}
		var d = state.date;
		var email = String(state.customer.email || '').trim().toLowerCase();
		var key = JSON.stringify([d, email, !!state.otp.verified, state.staffId, cartItems()]);
		state.slotQuoteKey = key;
		api('/slots', { method: 'POST', body: { date: d, staff: state.staffId, email: email, items: cartItems() } })
			.then(function (r) {
				if (key !== state.slotQuoteKey || d !== state.date) return;
				state.slots = Array.isArray(r.slots) ? r.slots : [];
				state.complimentarySlots = r.complimentary_services || [];
				state.slotChecking = false;
				if (previousTime && state.time === previousTime &&
					!state.slots.some(function (slot) { return slot.time === previousTime; })) {
					state.time = '';
					state.slotSelectionNotice = 'Your selected time is no longer available. Please choose another time below.';
				}
				redraw();
			})
			.catch(function (e) {
				if (key !== state.slotQuoteKey || d !== state.date) return;
				state.slotChecking = false;
				state.slotsError = e.message || 'Could not check availability. Please try again.';
				redraw();
			});
	}
	/* ---------- block: service address — only when the visit is at the customer's place ---------- */
	function addressApplies() { return state.location === 'customer' && locationDone(); }
	function addressDone() { if (US) { var u = state.address; return !addressApplies() || !!(u.address_line1.trim() && u.address_line2.trim() && u.city.trim() && stateCode(u.state) && zipOk(u.postal_code)); } var a = state.address, country = (a.country || '').trim().toUpperCase(); return !addressApplies() || !!(a.address_line1.trim() && a.address_line2.trim() && a.city.trim() && /^[A-Z]{2}$/.test(country) && (!(cfg.requirePostcode || country === 'IN') || a.postal_code.trim()) && (!a.postal_code.trim() || pinOk(a.postal_code, country)) && (country !== 'IN' || a.state.trim())); }
	function savedAddressLabel(a) {
		return [a.address_line1, a.address_line2, a.city, a.state, a.postal_code, a.country].filter(function (v) { return !!(v && v.trim()); }).join(', ');
	}
	/** The address form shared by the service and billing address: Apartment / building, then Street, then the place (PIN) as one line that opens to City, PIN, State and Country on Change. */
	function placeComplete(a) {
		if (US) { return !!(String(a.city || '').trim() && stateCode(a.state) && zipOk(a.postal_code)); }
		var c = String(a.country || '').trim().toUpperCase();
		return !!(String(a.city || '').trim() && /^[A-Z]{2}$/.test(c) && (!(cfg.requirePostcode || c === 'IN') || String(a.postal_code || '').trim()) && (!String(a.postal_code || '').trim() || pinOk(a.postal_code, c)) && (c !== 'IN' || String(a.state || '').trim()));
	}
	function pair(a, b) { return h('div', { class: 'hb-row2' }, [a, b]); }
	function addressEditor(obj, o) {
		var dk = o.dk, ac = o.ac || '', box = h('div', { class: 'hb-addr' });
		box.appendChild(field('Apartment / building', 'address_line1', obj, 'text', { dk: dk, ac: ac + 'address-line1', clean: cleanLine, max: 120 }));
		box.appendChild(field('Street address', 'address_line2', obj, 'text', { dk: dk, ac: ac + 'address-line2', clean: cleanLine, max: 120, optional: o.street !== 'req' }));
		var open = !!state[o.openKey] || !placeComplete(obj);
		if (!open) {
			var where = [obj.city, US ? stateCode(obj.state) : obj.state].filter(function (x) { return x && String(x).trim(); }).join(', ');
			box.appendChild(h('div', { class: 'hb-place' }, [
				h('span', { class: 'hb-place-pin', 'aria-hidden': 'true' }, '📍'),
				h('span', { class: 'hb-place-text' }, [h('strong', {}, String(obj.postal_code || '')), where ? ' · ' + where : '']),
				h('button', { type: 'button', class: 'hb-linkbtn', 'data-k': dk + 'place-change', onclick: function () { state[o.openKey] = true; state.focusKey = dk + 'city'; redraw(); } }, 'Change')
			]));
			return box;
		}
		var req = function (c) { return cfg.requirePostcode || String(c || '').toUpperCase() === 'IN'; };
		if (US) {
			box.appendChild(pair(field('City', 'city', obj, 'text', { dk: dk, ac: ac + 'address-level2', clean: cleanPlace, max: 60 }), zipField(o.pin || 'ZIP code', obj, ac + 'postal-code', dk)));
			box.appendChild(stateSelect('State', obj, ac + 'address-level1', dk));
		} else {
			box.appendChild(pair(field('City', 'city', obj, 'text', { dk: dk, ac: ac + 'address-level2', clean: cleanPlace, max: 60 }),
				field('PIN / postal code', 'postal_code', obj, 'text', { dk: dk, ac: ac + 'postal-code', mode: 'numeric', clean: function (v) { return cleanPin(v, obj.country); }, max: 10, check: function (v) { return pinCheck(obj.country)(v); }, optional: !req(obj.country) })));
			box.appendChild(pair(field('State / region', 'state', obj, 'text', { dk: dk, ac: ac + 'address-level1', clean: cleanPlace, max: 60, optional: String(obj.country || '').toUpperCase() !== 'IN' }),
				field('Country (e.g. IN)', 'country', obj, 'text', { dk: dk, ac: ac + 'country', clean: cleanCountry, max: 2 })));
		}
		return box;
	}
	function viewAddress() {
		var section = h('section', { class: 'hb-block', id: 'hb-block-address' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Where should we visit?'), h('p', { class: 'hb-block-sub' }, 'Service address — you can change it for this booking')])
		]);
		if ((state.savedList || []).length > 1) {
			var pick = h('div', { class: 'hb-saved-pick', role: 'group', 'aria-label': 'Choose a saved address' });
			state.savedList.forEach(function (it) {
				var A = it.address || {}, on = state.addressSource === 'saved' && A.address_line1 === state.address.address_line1 && (A.address_line2 || '') === (state.address.address_line2 || '') && (A.postal_code || '') === (state.address.postal_code || '');
				pick.appendChild(h('button', { type: 'button', class: 'hb-saved-opt' + (on ? ' is-on' : ''), 'aria-pressed': on ? 'true' : 'false', onclick: function () {
					state.address = regionFix(Object.assign(newServiceAddress(), it.address)); state.addressSource = 'saved'; state.addrOpen = false; redraw();
				} }, [h('small', {}, it.label), h('span', {}, it.line)]));
			});
			pick.appendChild(h('button', { type: 'button', class: 'hb-saved-opt hb-saved-new' + (state.addressSource === 'custom' ? ' is-on' : ''), onclick: function () {
				state.address = newServiceAddress(); state.addressSource = 'custom'; redraw();
			} }, [h('span', {}, 'Enter a different address')]));
			section.appendChild(pick);
		} else if (state.savedAddress.service && state.savedAddress.service.address_line1) {
			var usingSaved = state.addressSource === 'saved';
			var savedCard = h('div', { class: 'hb-saved-address', role: 'group', 'aria-label': 'Saved service address' }, [
				h('strong', {}, usingSaved ? 'Using your saved service address' : 'Your saved service address'),
				h('p', { class: 'hb-muted' }, savedAddressLabel(state.savedAddress.service)),
				h('button', { type: 'button', class: 'hb-btn hb-btn-sm', onclick: function () {
					if (usingSaved) {
						state.address = newServiceAddress();
						state.addressSource = 'custom';
					} else {
						state.address = regionFix(Object.assign(newServiceAddress(), state.savedAddress.service));
						state.addressSource = 'saved';
					}
					redraw();
				} }, usingSaved ? 'Enter a different address' : 'Use saved address')
			]);
			section.appendChild(savedCard);
		}
		// A saved address that is in use is shown as one line. The form only opens
		// when the customer chooses "Enter a different address" (or has none saved).
		if (state.addressSource === 'saved' && state.savedAddress.service && state.savedAddress.service.address_line1 && addressDone()) {
			return section;
		}
		if (state.addressSource === 'saved' && !addressDone()) { section.appendChild(h('p', { class: 'hb-address-hint' }, 'Your saved address is filled in below. Please add the missing details (the street address is needed) to continue.')); }
		section.appendChild(addressEditor(state.address, { dk: 'f-', ac: '', openKey: 'addrOpen', street: 'req', pin: 'ZIP code' }));
		return section;
	}

	/* Billing is separate from the address where service takes place. */
	function billingApplies() { return locationDone(); }
	function billingNeedsDetails() {
		return !!(cfg.taxEnabled && cfg.taxBasis !== 'store' && state.location !== 'customer');
	}
	function billingDetailsProvided() {
		return state.location === 'customer' ? state.billingSameAsService === false : (billingNeedsDetails() || state.collectBilling);
	}
	function billingDone() {
		if (!billingApplies()) { return true; }
		if (state.location === 'customer') { if (state.billingSameAsService === null) { return false; } if (state.billingSameAsService === true) { return true; } }
		if (!billingDetailsProvided()) { return true; }
		var a = state.billingAddress;
		if (US) { return !!(a.address_line1.trim() && a.city.trim() && stateCode(a.state) && zipOk(a.postal_code)); }
		return !!(a.address_line1.trim() && a.city.trim() && /^[A-Z]{2}$/.test(a.country.trim().toUpperCase()) && (a.country.toUpperCase() !== 'IN' || (a.postal_code.trim() && pinOk(a.postal_code, 'IN') && a.state.trim())));
	}
	function viewBilling() {
		var atCustomer = state.location === 'customer';
		var required = billingNeedsDetails();
		var wrap = h('section', { class: 'hb-block', id: 'hb-block-billing' });
		var editor = function () {
			var box = h('div', {});
			if (state.savedAddress.billing && state.savedAddress.billing.address_line1) {
				box.appendChild(h('p', { class: 'hb-address-hint' }, 'Your saved billing address is filled in below. Please check it or edit it for this booking.'));
			}
			box.appendChild(addressEditor(state.billingAddress, { dk: 'b-', ac: 'billing ', openKey: 'billOpen', street: 'opt', pin: 'ZIP code' }));
			return box;
		};
		if (atCustomer) {
			if (state.billingSameAsService === null) { state.billingSameAsService = true; }
			if (state.billingSameAsService !== false) {
				// Compact: the billing address is treated as the service address unless the customer changes it.
				wrap.classList.add('hb-block-compact');
				wrap.appendChild(h('div', { class: 'hb-same' }, [
					h('span', { class: 'hb-same-text' }, [h('strong', {}, 'Billing address: '), 'same as your service address']),
					h('button', { type: 'button', class: 'hb-linkbtn', 'data-k': 'billing-change', onclick: function () { state.billingSameAsService = false; state.focusKey = 'b-address_line1'; redraw(); } }, 'Change')
				]));
				return wrap;
			}
			wrap.appendChild(h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Billing address'), h('p', { class: 'hb-block-sub' }, 'Used for your invoice and applicable taxes. Your service visit address stays unchanged.')]));
			wrap.appendChild(editor());
			wrap.appendChild(h('button', { type: 'button', class: 'hb-linkbtn hb-linkbtn-left', 'data-k': 'billing-same', onclick: function () { state.billingSameAsService = true; redraw(); } }, 'Use my service address instead'));
			return wrap;
		}
		if (required) {
			wrap.appendChild(h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Billing address'), h('p', { class: 'hb-block-sub' }, 'Please enter your billing address so the correct tax can be calculated.')]));
			wrap.appendChild(editor());
			return wrap;
		}
		// At the business, billing is optional: a quiet link opens the form.
		wrap.classList.add('hb-block-compact');
		var on = !!state.collectBilling;
		wrap.appendChild(h('button', { type: 'button', class: 'hb-optional-label hb-reveal' + (on ? ' is-open' : ''), 'data-k': 'billing-toggle', 'aria-expanded': on ? 'true' : 'false', onclick: function () {
			state.collectBilling = !state.collectBilling;
			if (state.collectBilling) { state.focusKey = 'b-address_line1'; }
			redraw();
		} }, [h('span', {}, 'I want to add a billing address to my invoice (optional)'), h('span', { class: 'hb-reveal-chev', 'aria-hidden': 'true' }, on ? '▴' : '▾')]));
		if (on) { wrap.appendChild(editor()); }
		return wrap;
	}

	// US: a State dropdown (codes) and a ZIP field; the country is fixed and not asked.
	function stateSelect(label, obj, ac, dk) {
		var opts = [h('option', { value: '' }, 'Select state')].concat(US_STATES.map(function (st) {
			return h('option', { value: st[0], selected: stateCode(obj.state) === st[0] ? 'selected' : false }, st[1]);
		}));
		return h('label', { class: 'hb-field' }, [label, h('select', { 'data-k': (dk || 'f-') + 'state', autocomplete: ac, required: 'required', 'aria-required': 'true', onchange: function (e) {
			obj.state = e.target.value;
			if (obj === state.address) { state.addressSource = 'custom'; }
			window.setTimeout(function () { if (!sheet.hidden && !state.done) { redraw(); } }, 0);
		} }, opts)]);
	}
	function zipField(label, obj, ac, dk) {
		var bad = String(obj.postal_code || '').trim() !== '' && !zipOk(obj.postal_code);
		return h('label', { class: 'hb-field' }, [label, h('input', { type: 'text', 'data-k': (dk || 'f-') + 'postal_code', value: obj.postal_code, autocomplete: ac, inputmode: 'numeric', maxlength: '10', required: 'required', 'aria-required': 'true', 'aria-invalid': bad ? 'true' : false, placeholder: '12345', oninput: function (e) {
			obj.postal_code = e.target.value;
			if (obj === state.address) { state.addressSource = 'custom'; }
		}, onchange: function () { window.setTimeout(function () { if (!sheet.hidden && !state.done) { redraw(); } }, 0); } }),
			bad ? h('small', { class: 'hb-muted', role: 'alert' }, 'Enter a 5-digit ZIP code (for example 90210).') : ''
		]);
	}

	function field(label, key, obj, type, opts) {
		opts = opts || {};
		return h('label', { class: 'hb-field' }, [label + (opts.optional ? ' (optional)' : ''),
			h('input', { type: type || 'text', 'data-k': (opts.dk || 'f-') + key, value: obj[key], autocomplete: opts.ac || 'off', inputmode: opts.mode || false, maxlength: opts.max ? String(opts.max) : false, 'aria-invalid': (opts.check && String(obj[key] || '').trim() && opts.check(obj[key])) ? 'true' : false, onchange: function (e) {
				if (opts.onchange) { opts.onchange(e); }
				// Changing email must not redraw and destroy a newly-clicked Send Code button.
				if (opts.noBlurRedraw) { return; }
				// Rebuild after the change/blur event finishes, rather than while
				// the browser is moving focus or committing an IME composition.
				// This reveals the next section and email verification prompt.
				window.setTimeout(function () { if (!sheet.hidden && !state.done) { redraw(); } }, 0);
			}, required: opts.optional ? false : 'required', 'aria-required': opts.optional ? false : 'true',
				oninput: function (e) {
					if (opts.oninput) { window.setTimeout(function () { opts.oninput(e); }, 0); }
					// Replacing the focused input on every keystroke moves its caret
					// on real devices, making email/name/address appear backwards.
					// Update state in place while the SAME DOM input keeps focus.
					if (opts.clean) { var cv = opts.clean(e.target.value); if (cv !== e.target.value) { e.target.value = cv; } }
					var previous = obj[key];
					obj[key] = e.target.value;
					if (obj === state.address) { state.addressSource = 'custom'; }
					// Clear a PIN suggested for another city, without erasing a PIN
					// the customer has already entered explicitly.
					if (key === 'city' && previous !== e.target.value) {
						var suggestion = obj === state.address ? (state.savedAddress.service || fallbackAddress) : (state.savedAddress.billing || fallbackAddress);
						if ((suggestion.city || '') === previous && suggestion.postal_code && obj.postal_code === suggestion.postal_code) {
							obj.postal_code = '';
						}
					}
					if (key === 'email' && previous !== e.target.value) {
						var normalized = e.target.value.trim().toLowerCase();
						state.otp.sent = false; state.otp.error = ''; state.otp.code = '';
						state.otp.verified = !!(cfg.user && String(cfg.user.email || '').trim().toLowerCase() === normalized);
						if (state.prefilledProfile && state.prefilledProfile.email !== normalized) {
							if (obj.name === state.prefilledProfile.name) obj.name = '';
							if (obj.phone === state.prefilledProfile.phone) obj.phone = '';
							if (obj.alt === state.prefilledProfile.alt) obj.alt = '';
							state.prefilledProfile = null;
						}
						if (state.marketing.key !== normalized) { state.marketing = { key: '', status: 'unknown', consent_requested: false }; state.offers = false; }
						if (state.referral.key !== normalized) { state.referral = { key: '', eligible: null }; }
						if (state.prefillEmail && state.prefillEmail !== normalized) {
							state.prefillEmail = ''; state.address = newServiceAddress();
							state.billingAddress = newBillingAddress(); state.savedAddress = {}; state.savedList = [];
							state.addressSource = 'business-default'; state.billingSameAsService = true;
						}
					}
					if (opts.oninput) { opts.oninput(e); }
				} }),
			(opts.check && String(obj[key] || '').trim() && opts.check(obj[key])) ? h('small', { class: 'hb-field-error', role: 'alert' }, opts.check(obj[key])) : ''
		]);
	}

	/* ---------- block: details — identify before collecting editable saved addresses ---------- */
	function priorDone() { return locationDone() && visitTypeDone() && apptDone(); }
	function detailsApplies() { return priorDone(); }
	function detailsDone() {
		if (!detailsApplies()) { return false; }
		var c = state.customer;
		var contact = state.staffEntry ? (c.email || c.phone) : (c.email && c.phone);
		var valid = nameOk(c.name) && (!c.email || emailOk(c.email)) && (!c.phone || phoneOk(c.phone)) && (!c.alt || phoneOk(c.alt));
		return !!(valid && contact && (state.staffEntry || state.otp.verified));
	}
	var matchTimer = 0;
	/** Look the customer up as the email or number is typed: no need to leave the field. */
	function lookupSoon(box) {
		window.clearTimeout(matchTimer);
		matchTimer = window.setTimeout(function () {
			var c = state.customer;
			if (!(emailOk(c.email || '') || phoneOk(c.phone || ''))) { state.match = null; state.matchKey = ''; drawMatch(root.querySelector('.hb-match') || box); return; }
			lookupMatch(box);
		}, 450);
	}
	function lookupMatch(box) {
		var c = state.customer;
		if (!state.staffEntry) { return; }
		var k = c.email + '|' + c.phone;
		if (state.matchKey === k) { return; }
		state.matchKey = k;
		// A corrected or cleared email/phone must never leave the previous customer's card on screen.
		state.match = null; drawMatch(root.querySelector('.hb-match') || box);
		if (!c.email && !c.phone) { return; }
		api('/customers/match', { method: 'POST', body: { email: c.email, phone: c.phone } })
			.then(function (r) {
				if (state.matchKey !== k) { return; }
				state.match = r.match;
				// Render just the match card: never replace another field while
				// an operator may already be typing the next customer detail.
				drawMatch(root.querySelector('.hb-match') || box);
			})
			.catch(function () {
				if (state.matchKey !== k) { return; }
				state.match = null;
				drawMatch(root.querySelector('.hb-match') || box);
			});
	}
	function drawMatch(box) {
		box.textContent = '';
		var m = state.match;
		if (!m) { return; }
		var c = state.customer;
		var same = m.name === c.name && (m.email || '') === (c.email || '') && m.phone === c.phone;
		var line = 'Matches an existing customer: ' + m.name + ' (' + m.bookings + (m.bookings === 1 ? ' booking' : ' bookings') + ', last ' + m.last_on + ')';
		var card = h('div', { class: 'hb-match-card' }, [h('strong', {}, line)]);
		if (same) {
			card.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm', 'data-k': 'match-clear', onclick: function () {
				c.name = ''; c.email = ''; c.phone = ''; c.alt = ''; state.match = null; state.matchKey = '';
				state.otp = { sent: false, verified: false, error: '', busy: false, code: '' }; state.prefilledProfile = null; redraw();
			} }, 'Not this customer'));
		} else {
			card.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm', onclick: function () {
				c.name = m.name; if (m.email) { c.email = m.email; } c.phone = m.phone || c.phone;
				if (m.address && m.address.address_line1) { state.address = regionFix(Object.assign(newServiceAddress(), m.address)); }
				state.matchKey = ''; redraw();
			} }, 'Use their details'));
		}
		box.appendChild(card);
	}

	/* Staff approval: the customer confirms their email, or the owner's setting trusts the team. */
	function viewStaffApproval() {
		var mail = realEmail();
		if (!mail || !(cfg.plansOn || (cfg.loyalty && cfg.loyalty.enabled) || GIFT)) { return null; }
		var trusted = staffTrusted();
		var sub = state.otp.verified ? 'Email verified. Rewards, plans and the first-booking offer can be applied.'
			: trusted ? 'Your team can apply rewards directly. Verifying the email is optional.'
			: 'Rewards, plans and the first-booking offer apply once the customer confirms their email.';
		var w = h('section', { class: 'hb-block hb-approval', id: 'hb-block-approval' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Customer approval'), h('p', { class: 'hb-block-sub' }, sub)])
		]);
		if (state.otp.verified) {
			w.appendChild(h('div', { class: 'hb-identity-card', role: 'status' }, [h('span', { class: 'hb-identity-icon', 'aria-hidden': 'true' }, '✓'), h('div', {}, [h('strong', {}, 'Verified'), h('span', {}, mail)])]));
			return w;
		}
		if (trusted && !state.askVerify) {
			w.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm', 'data-k': 'ask-verify', onclick: function () { state.askVerify = true; redraw(); } }, 'Ask customer to verify email'));
			return w;
		}
		w.appendChild(viewOtp());
		return w;
	}
	function viewOtp() {
		var box = h('div', { class: 'hb-otp' });
		if (!state.otp.sent) {
			box.appendChild(h('p', { class: 'hb-muted' }, state.staffEntry ? 'We email the customer a one-time code. It stays valid for 10 minutes.' : 'We’ll email you a one-time code to securely verify your address.'));
			box.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm', disabled: state.otp.busy ? 'disabled' : false, onclick: sendOtp }, state.staffEntry ? 'Email the customer a code' : 'Send code'));
		} else {
			var input = h('input', { type: 'text', 'data-k': 'otp', inputmode: 'numeric', maxlength: '6', autocomplete: 'one-time-code', placeholder: '6-digit code', 'aria-label': 'Verification code', value: state.otp.code || '', oninput: function (e) { state.otp.code = e.target.value; } });
			box.appendChild(h('label', { class: 'hb-field' }, [state.staffEntry ? 'Enter the code the customer received' : 'Enter the code we emailed you', input]));
			box.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm', onclick: function () { verifyOtp(input.value); } }, 'Confirm'));
		}
		if (state.otp.error) { box.appendChild(h('p', { class: 'hb-error', role: 'alert' }, state.otp.error)); }
		return box;
	}
	function sendOtp() {
		if (state.otp.busy || state.otp.verified) return;
		var email = (state.customer.email || '').trim().toLowerCase();
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { state.otp.error = 'Enter a valid email address.'; redraw(); return; }
		state.otp.busy = true; state.otp.error = ''; redraw();
		api('/otp/send', { method: 'POST', body: { email: email } })
			.then(function () { if (state.customer.email.trim().toLowerCase() !== email) return; state.otp.sent = true; state.otp.code = ''; })
			.catch(function (e) { if (state.customer.email.trim().toLowerCase() === email) state.otp.error = e.message; })
			.then(function () { state.otp.busy = false; redraw(); });
	}
	function verifyOtp(code) {
		var email = (state.customer.email || '').trim().toLowerCase();
		if (!/^\d{6}$/.test(String(code || '').trim())) { state.otp.error = 'Enter the six-digit code.'; redraw(); return; }
		api('/otp/verify', { method: 'POST', body: { email: email, code: String(code).trim() } })
			.then(function (result) {
				if (state.customer.email.trim().toLowerCase() !== email) return;
				// A newly authenticated WordPress session needs its new REST nonce.
				if (result.signed_in && result.nonce) {
					cfg.nonce = String(result.nonce);
					cfg.user = { email: email, name: state.customer.name || '' };
				}
				state.otp.verified = true; state.otp.error = '';
				state.tax.key = '';
				refreshTaxPreview();
				if (state.date && needsAppointment()) { loadSlots(true); }
				loadPreferredAddress();
			})
			.catch(function (e) { if (state.customer.email.trim().toLowerCase() === email) state.otp.error = e.message; })
			.then(redraw);
	}

	function viewDetails() {
		var c = state.customer, w = h('section', { class: 'hb-block', id: 'hb-block-details' }, [
			h('div', { class: 'hb-block-head' }, [
				h('p', { class: 'hb-block-title' }, cfg.i18n.details),
				h('p', { class: 'hb-block-sub' }, cfg.user && !state.staffEntry ? 'Welcome back. Check your saved details.' : 'Verify your email once to continue securely.')
			])
		]);
		if (state.staffEntry) {
			var matchBox = h('div', { class: 'hb-match' });
			drawMatch(matchBox);
			// Mobile and email first: a returning customer is recognised as soon as one of them is typed,
			// then one tap fills in their name and address.
			w.appendChild(pair(field('Mobile number', 'phone', c, 'tel', { ac: 'tel', mode: 'tel', optional: true, clean: cleanPhone, max: 20, check: phoneCheck, oninput: function () { lookupSoon(matchBox); }, onchange: function () { lookupMatch(matchBox); } }),
				field('Email', 'email', c, 'email', { ac: 'email', optional: true, clean: cleanEmail, max: 120, check: function (v) { return emailOk(v) ? '' : 'Enter a valid email address.'; }, oninput: function () { lookupSoon(matchBox); }, onchange: function () { lookupMatch(matchBox); } })));
			w.appendChild(matchBox);
			w.appendChild(field('Full name', 'name', c, 'text', { ac: 'name', clean: cleanName, max: 80, check: nameCheck }));
		} else {
			// Email first: guest can prove identity before typing name and phone.
			// Render only the OTP mount as email changes. Never replace the
			// focused email input on blur, which swallowed the first click.
			var otpMount = h('div', { class: 'hb-otp-mount' });
			function paintOtp() {
				otpMount.textContent = '';
				if (!state.otp.verified && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((c.email || '').trim())) {
					otpMount.appendChild(viewOtp());
				}
			}
			var signedInEmail = cfg.user && String(cfg.user.email || '').trim().toLowerCase() === String(c.email || '').trim().toLowerCase();
			if (signedInEmail) {
				w.appendChild(h('div', { class: 'hb-identity-card', role: 'status' }, [
					h('span', { class: 'hb-identity-icon', 'aria-hidden': 'true' }, '✓'),
					h('div', {}, [h('strong', {}, 'Signed in'), h('span', {}, c.email)])
				]));
			} else {
				w.appendChild(field('Email address', 'email', c, 'email',
					{ ac: 'email', noBlurRedraw: true, clean: cleanEmail, max: 120, oninput: paintOtp }));
				w.appendChild(otpMount);
				paintOtp();
			}
			if (state.otp.verified) {
				if (!signedInEmail) w.appendChild(h('p', { class: 'hb-muted', role: 'status' }, 'Email verified. Check your details below.'));
				w.appendChild(pair(field('Full name', 'name', c, 'text', { ac: 'name', clean: cleanName, max: 80, check: nameCheck }),
					field('Mobile number', 'phone', c, 'tel', { ac: 'tel', mode: 'tel', clean: cleanPhone, max: 20, check: phoneCheck })));
				if (c.alt) { w.appendChild(field('Alternate phone', 'alt', c, 'tel', { ac: 'tel', mode: 'tel', optional: true, clean: cleanPhone, max: 20, check: phoneCheck })); }
				if (referralAvailable()) {
					// First bookings only (referralAvailable). The code field, and what the code gives, appear after the customer asks for them.
					var refOpen = state.refOpen === undefined || state.refOpen === null ? !!c.referral_code : !!state.refOpen;
					var refWrap = h('div', { class: 'hb-referral-option' }, [
						h('button', { type: 'button', class: 'hb-optional-label hb-reveal' + (refOpen ? ' is-open' : ''), 'data-k': 'ref-toggle', 'aria-expanded': refOpen ? 'true' : 'false', onclick: function () {
							state.refOpen = !refOpen;
							if (state.refOpen) { state.focusKey = 'f-referral_code'; }
							redraw();
						} }, [h('span', {}, 'Have a referral code?'), h('span', { class: 'hb-reveal-chev', 'aria-hidden': 'true' }, refOpen ? '▴' : '▾')])
					]);
					if (refOpen) {
						refWrap.appendChild(field('Referral code', 'referral_code', c, 'text', { optional: true, clean: cleanCode, max: 32 }));
						var refNote = referralFeedback();
						if (refNote) refWrap.appendChild(refNote);
					}
					w.appendChild(refWrap);
				}
			} else {
				w.appendChild(h('p', { class: 'hb-muted' }, 'Enter the code sent to your email. If you’ve booked before, your saved details will appear.'));
			}
			if (cfg.offersOn && state.otp.verified) {
				var consent = state.marketing.key === String(c.email || '').trim().toLowerCase()
					? state.marketing : { status: 'unknown', consent_requested: false };
				if (consent.status === 'subscribed') {
					w.appendChild(h('p', { class: 'hb-consent-status', role: 'status' }, '✓ You are already subscribed to offers. No need to sign up again.'));
				} else if (consent.status === 'unsubscribed' || consent.status === 'bounced') {
					w.appendChild(h('p', { class: 'hb-consent-status', role: 'status' }, 'Your existing email preferences will remain unchanged.'));
				} else if (consent.consent_requested) {
					w.appendChild(h('p', { class: 'hb-consent-status', role: 'status' }, 'Your subscription request is pending email confirmation.'));
				} else if (consent.status === 'unknown' || consent.status === 'unavailable') {
					w.appendChild(h('p', { class: 'hb-muted', role: 'status' }, consent.status === 'unknown'
						? 'Checking your offer preferences…'
						: 'Offer preferences are unavailable right now. Your subscription will not be changed.'));
				} else {
					w.appendChild(h('label', { class: 'hb-check hb-consent-choice' }, [
						h('input', { type: 'checkbox', checked: state.offers ? 'checked' : false,
							onchange: function (e) { state.offers = e.target.checked; } }),
						' ' + cfg.i18n.offers
					]));
				}
			}
		}
		return w;
	}


	/* Address prefill requires actual ownership of email; do not use phone-only lookup. */
	function loadPreferredAddress() {
		var email = (state.customer.email || '').trim().toLowerCase();
		if (!email || state.staffEntry || !state.otp.verified || state.prefillEmail === email) { return; }
		state.prefillEmail = email;
		api('/booking-address-prefill', { method: 'POST', body: { email: email } })
			.then(function (res) {
				if (state.customer.email.trim().toLowerCase() !== email || state.staffEntry) { return; }
				if (!state.otp.verified) { return; } // email may have been edited while request was running
				var marketing = res.marketing || {};
				state.referral = { key: email, eligible: !!(res.referral && res.referral.eligible === true) };
				if (!state.referral.eligible) state.customer.referral_code = '';
				state.marketing = { key: email, status: String(marketing.status || 'pending'), consent_requested: !!marketing.consent_requested };
				if (state.marketing.status === 'subscribed' || state.marketing.consent_requested || state.marketing.status === 'unsubscribed' || state.marketing.status === 'bounced') state.offers = false;
				var profile = res.profile || {};
				var autoName = '';
				var autoPhone = '';
				var autoAlt = '';
				if (profile.name && !state.customer.name.trim()) {
					state.customer.name = String(profile.name); autoName = state.customer.name;
				}
				if (profile.phone && !state.customer.phone.trim()) {
					state.customer.phone = String(profile.phone); autoPhone = state.customer.phone;
				}
				if (profile.alt_phone && !state.customer.alt.trim()) {
					state.customer.alt = String(profile.alt_phone); autoAlt = state.customer.alt;
				}
				if (autoName || autoPhone || autoAlt) {
					state.prefilledProfile = { email: email, name: autoName, phone: autoPhone, alt: autoAlt };
				}
				var data = res.addresses || {};
				state.savedAddress = data;
				state.savedList = Array.isArray(res.saved) ? res.saved : [];
				if (data.service && data.service.address_line1 && !state.address.address_line1.trim() && state.addressSource !== 'custom') {
					state.address = regionFix(Object.assign(newServiceAddress(), data.service));
					state.addressSource = 'saved';
				}
				if (data.billing && data.billing.address_line1 && !state.billingAddress.address_line1.trim()) {
					state.billingAddress = regionFix(Object.assign(newBillingAddress(), data.billing));
				}
				// A saved billing address is a suggestion, not consent to use it
				// or switch a previously chosen "same as service" decision.
				if (!sheet.hidden && !state.done) { redraw(); }
			}).catch(function () {
				// A failed lookup must never invite a repeat opt-in or claim consent.
				if (state.customer.email.trim().toLowerCase() === email && state.otp.verified) {
					state.marketing = { key: email, status: 'unavailable', consent_requested: false };
					state.referral = { key: email, eligible: false };
					if (!sheet.hidden && !state.done) redraw();
				}
			});
	}

	/* ---------- block: how to pay — after service, time and address; not for staff (they record payments themselves) ---------- */
	/** True when the server's own price preview says nothing is left to pay (plan cover, rewards and the free service took it all). */
	function zeroDue() {
		if (state.staffEntry || hasSubscription() || hasEstimate() || subtotal() <= 0) { return false; }
		var q = state.tax && state.tax.quote;
		if (q) { return +q.total_minor === 0; }
		return !!(state.tax && state.tax.loading && planCoversAll());   // plan just applied: do not flash the payment choices while the preview reloads
	}
	/* Lets the rewards and points code ask: is anything left to pay? */
	window.HVACB_SHEET = window.HVACB_SHEET || {};
	window.HVACB_SHEET.nothingToPay = function () { try { return zeroDue(); } catch ( e ) { return false; } };
	/* What the customer pays before tax, from the same price preview that draws the total (plan cover, rewards, referral and free service already taken off). Null while unknown. */
	window.HVACB_SHEET.paidBeforeTax = function () {
		try {
			var q = state.tax && state.tax.quote;
			if ( ! q || state.tax.loading || hasEstimate() || q.has_estimate ) { return null; }
			var t = q.address_needed ? 0 : ( +q.tax_minor || 0 );
			return Math.max( 0, ( +q.total_minor || 0 ) - t );
		} catch ( e ) { return null; }
	};
	/* The preview with the discount worked out from its own totals, so the cart card always shows what was taken off. */
	function withImpliedDiscount( q ) {
		var t = q.address_needed ? 0 : ( +q.tax_minor || 0 );
		var implied = Math.max( 0, ( +q.subtotal_minor || 0 ) - ( ( +q.total_minor || 0 ) - t ) );
		var c = {}; Object.keys( q ).forEach( function ( k ) { c[ k ] = q[ k ]; } );
		c.discount_minor = Math.max( +q.discount_minor || 0, implied );
		return c;
	}
	function payMethods() {
		if (!subtotal() || (state.staffEntry && !staffPlanApplies())) { return []; }   // team: only an advance booking carries a payment plan
		if (hasEstimate() && pay.enquiry) { return []; }            // an enquiry has no order yet, so nothing to pay
		var out = [];
		if (zeroDue()) { return out; }   // a plan or reward covers it all: no payment step
		// Online first: it settles at once, so it is the simplest outcome for
		// both sides. Whether it appears at all is the server's decision
		// (a ready gateway AND the owner's switch); this only reflects it.
		// Never for a recurring subscription or an estimate: those have their own billing / pricing steps.
		if (pay.online && !hasSubscription() && !hasEstimate() && !state.staffEntry) { out.push('online'); }
		if (pay.upi) { out.push('upi'); }
		if (pay.bank) { out.push('bank'); }
		if (pay.visit) { out.push('pay_at_visit'); }
		return out; // never invent Pay at Visit when the business disabled its native gateway
	}
	function payApplies() { return payMethods().length > 0; }
	/* Paying online is the booking: nothing exists until the payment is confirmed, so the button says so. */
	function payNowChosen() { return !state.staffEntry && state.payMethod === 'online' && payMethods().indexOf('online') !== -1; }
	function submitLabel() { return payNowChosen() ? 'Pay ' + money(previewTotal()) + ' and book' : (isApprovalRequest() ? 'Send request' : 'Confirm booking'); }
	function paymentUnavailable() { return !state.staffEntry && subtotal() > 0 && !(hasEstimate() && pay.enquiry) && !zeroDue() && payMethods().length === 0; }
	function recommendedAdvance() {
		var p = pay.partial || {}, total = previewTotal();
		if (!p.partial_enabled || total <= 1) { return 0; }
		var scale = Math.pow(10, cfg.currency.decimals);
		var minimum = Math.round((+p.partial_minimum || 0) * scale);
		var value = p.partial_type === 'fixed' ? Math.round((+p.partial_value || 0) * scale)
			: Math.ceil(total * (+p.partial_value || 0) / 100);
		var planned = Math.max(value, minimum, 1);
		return planned >= total ? 0 : planned;
	}
	function partialAvailable() {
		return (!state.staffEntry || staffPlanApplies()) && !hasSubscription() && (state.payMethod === 'upi' || state.payMethod === 'bank') && recommendedAdvance() > 0;
	}
	function selectedAdvance() {
		var total = previewTotal(), suggested = recommendedAdvance(), p = pay.partial || {};
		if (!partialAvailable() || state.payChoice !== 'partial') { return total; }
		if (!p.partial_editable || state.partialAmount === '') { return suggested; }
		var major = Number(state.partialAmount), scale = Math.pow(10, cfg.currency.decimals);
		return Number.isFinite(major) ? Math.round(major * scale) : 0;
	}
	function advanceValid() {
		if (!partialAvailable() || state.payChoice !== 'partial') { return true; }
		var value = selectedAdvance(), min = Math.round((+(pay.partial || {}).partial_minimum || 0) * Math.pow(10, cfg.currency.decimals));
		return value > 0 && value >= min && value < previewTotal();
	}
	/* Team: money the customer has already handed over at entry. Recorded on the order straight away, no back-end step. */
	function staffPayApplies() { return !!(state.staffEntry && cfg.canRecordPayments && !hasSubscription() && !hasEstimate() && previewTotal() > 0); }
	function staffPayValid() {
		if (!staffPayApplies() && !planReceivedApplies()) { return true; }
		if (!state.recv) { return false; }
		// A UPI or bank plan asks one question (received now, or not yet); anything else is the cash block below.
		if (planReceivedApplies()) { return state.recv === 'plan_now' || state.recv === 'none'; }
		if (state.recv === 'plan_now') { return false; }
		if (state.recv === 'none') { return true; }
		if (!state.recvMethod) { return false; }
		if (state.recv === 'full') { return true; }
		var a = Number(state.recvAmount), top = previewTotal() / Math.pow(10, cfg.currency.decimals);
		return isFinite(a) && a > 0 && a < top;
	}
	/* Team: a UPI or bank plan has been chosen on an appointment. Any team member can say the customer says they paid; no payment permission is needed because nothing is recorded as money. */
	function planReceivedApplies() { return !!(state.staffEntry && !hasEstimate() && previewTotal() > 0 && staffPlanApplies() && (state.payMethod === 'upi' || state.payMethod === 'bank')); }
	/* Has the customer said they paid what the plan asks? Yes is reported exactly like the customer's own "I have paid" and the owner confirms it; Not yet leaves the booking waiting. */
	function viewPlanReceived() {
		var amt = selectedAdvance(), adv = partialAvailable() && state.payChoice === 'partial';
		var how = state.payMethod === 'bank' ? 'bank transfer' : 'UPI';
		return h('section', { class: 'hb-block', id: 'hb-block-staffpay' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Has the customer paid?'), h('p', { class: 'hb-block-sub' }, (adv ? 'Advance of ' : 'Full amount of ') + money(amt) + ' by ' + how + '.')]),
			h('div', { class: 'hb-choice hb-choice-2', role: 'radiogroup', 'aria-label': 'Payment received' }, [
				choiceCard('hb-recv', '', 'Yes, they say they have paid', 'Sent to the owner to confirm', state.recv === 'plan_now', function () { state.recv = 'plan_now'; redraw(); }),
				choiceCard('hb-recv', '', 'Not yet', 'Waiting for the customer to pay', state.recv === 'none', function () { state.recv = 'none'; redraw(); })
			]),
			state.recv === 'none' ? h('p', { class: 'hb-muted' }, 'The booking stays open. When the customer says they have paid, press "Customer says they have paid" on the booking. The owner then confirms it.') : null
		]);
	}
	function viewStaffPayment() {
		if (planReceivedApplies()) { return viewPlanReceived(); }
		var total = previewTotal();
		var box = h('section', { class: 'hb-block', id: 'hb-block-staffpay' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Payment received'), h('p', { class: 'hb-block-sub' }, 'Total ' + money(total) + '. Record only money you have actually received. Money recorded here needs no back-end confirmation.')]),
			h('div', { class: 'hb-choice hb-choice-2', role: 'radiogroup', 'aria-label': 'Payment received' }, [
				choiceCard('hb-recv', '', 'Paid in full', '', state.recv === 'full', function () { state.recv = 'full'; redraw(); }),
				choiceCard('hb-recv', '', 'Part paid', '', state.recv === 'partial', function () { state.recv = 'partial'; redraw(); }),
				choiceCard('hb-recv', '', 'Nothing yet', 'Customer pays later', state.recv === 'none', function () { state.recv = 'none'; state.recvMethod = ''; state.recvAmount = ''; redraw(); })
			])
		]);
		if (state.recv === 'partial') {
			box.appendChild(h('label', { class: 'hb-field' }, ['Amount received', h('input', { type: 'number', min: '0', step: 'any', inputmode: 'decimal', 'data-k': 'recv-amount', value: state.recvAmount, oninput: function (e) { state.recvAmount = e.target.value; }, onchange: function () { redraw(); } })]));
			if (state.recvAmount !== '' && !staffPayValid() && state.recvMethod) { box.appendChild(h('p', { class: 'hb-error', role: 'alert' }, 'Enter an amount above zero and below the total. For the full amount choose Paid in full.')); }
		}
		if (state.recv === 'full' || state.recv === 'partial') {
			var methods = [['cash', 'Cash'], ['upi', 'UPI'], ['bank', 'Bank transfer'], ['other', 'Other']];
			box.appendChild(h('label', { class: 'hb-field' }, ['How was it paid?', h('select', { 'data-k': 'recv-method', onchange: function (e) { state.recvMethod = e.target.value; redraw(); } }, [h('option', { value: '' }, 'Choose')].concat(methods.map(function (m) { return h('option', { value: m[0], selected: state.recvMethod === m[0] ? 'selected' : false }, m[1]); })))]));
		}
		if (state.recv === 'none') { box.appendChild(h('p', { class: 'hb-muted' }, 'The balance stays due. Record the payment later from the booking when the customer pays.')); }
		return box;
	}
	/* Team: an advance booking (a visit booked for later) records how the customer will pay, with the same choices a customer gets. Walk-ins and finished visits only record money received. */
	function staffPlanApplies() { return !!(state.staffEntry && !isDone() && !hasSubscription() && needsAppointment()); }
	/* The payment method (and advance, if any) is chosen. Shared by the customer's flow and the team's plan. */
	function planDone() {
		var m = payMethods();
		if (!m.length) { return true; }
		if (m.length === 1) { state.payMethod = m[0]; }
		if (!partialAvailable()) { state.payChoice = 'full'; state.partialAmount = ''; }
		return m.indexOf(state.payMethod) !== -1 && advanceValid();
	}
	function payDone() {
		var m = payMethods();
		if (!m.length) { return staffPayApplies() ? staffPayValid() : !paymentUnavailable(); }
		return planDone() && ((!staffPayApplies() && !planReceivedApplies()) || staffPayValid());
	}
	function viewPay() {
		var m = payMethods(), w = h('section', { class: 'hb-block', id: 'hb-block-pay' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, state.staffEntry ? 'How will the customer pay?' : 'How would you like to pay?'), state.staffEntry ? h('p', { class: 'hb-block-sub' }, 'The plan agreed with the customer. It does not record any money received; that comes next.') : null])
		]);
		var box = h('div', { class: 'hb-choice hb-choice-2', role: 'radiogroup', 'aria-label': 'Payment method' });
		var cards = {
			online: function () { return choiceCard('hb-pay', '💳', 'Pay online', 'Card or wallet, now', state.payMethod === 'online', function () { state.payMethod = 'online'; redraw(); }); },
			upi: function () { return choiceCard('hb-pay', '📲', 'UPI', 'Pay after booking', state.payMethod === 'upi', function () { state.payMethod = 'upi'; redraw(); }); },
			bank: function () { return choiceCard('hb-pay', '🏦', 'Bank transfer', 'Transfer after booking', state.payMethod === 'bank', function () { state.payMethod = 'bank'; redraw(); }); },
			pay_at_visit: function () { return choiceCard('hb-pay', '💵', 'Pay at the visit', 'Pay our team', state.payMethod === 'pay_at_visit', function () { state.payMethod = 'pay_at_visit'; redraw(); }); }
		};
		// Show what customers in this country mostly use first. Only the order changes, never what is offered.
		var order = COUNTRY === 'IN' ? ['upi', 'pay_at_visit', 'online', 'bank'] : ['online', 'bank', 'pay_at_visit', 'upi'];
		order.forEach(function (k) { if (m.indexOf(k) !== -1) { box.appendChild(cards[k]()); } });
		w.appendChild(box);
		return w;
	}
	/* Full amount or advance: its own block, so it never runs into the payment-method block above it. */
	function viewPayAmount() {
		if (!payApplies() || !partialAvailable()) { return null; }
		var w = h('section', { class: 'hb-block', id: 'hb-block-pay-amount' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, 'Pay in full or pay an advance?')])
		]);
		var proposed = recommendedAdvance();
		var choices = h('div', { class: 'hb-choice hb-choice-2', role: 'radiogroup', 'aria-label': 'Payment amount' });
		choices.appendChild(choiceCard('hb-deposit', '', 'Pay full amount', money(previewTotal()),
			state.payChoice !== 'partial', function () { state.payChoice = 'full'; redraw(); }));
		choices.appendChild(choiceCard('hb-deposit', '', 'Pay advance', money(proposed) + ' now, rest later',
			state.payChoice === 'partial', function () { state.payChoice = 'partial'; redraw(); }));
		w.appendChild(choices);
		if (state.payChoice === 'partial') {
			if (pay.partial.partial_editable) {
				var scale = Math.pow(10, cfg.currency.decimals);
				var input = h('input', {
					type: 'number', inputmode: 'decimal', min: String(Math.max(+(pay.partial.partial_minimum || 0), 1 / scale)),
					max: String((previewTotal() - 1) / scale), step: String(1 / scale),
					value: state.partialAmount !== '' ? state.partialAmount : String(proposed / scale),
					'aria-label': 'Advance amount', 'data-k': 'partial-amount',
					onchange: function (e) { state.partialAmount = e.target.value; redraw(); }
				});
				w.appendChild(h('label', { class: 'hb-field hb-deposit-input' }, [
					h('span', {}, 'Advance amount (' + cfg.currency.symbol + ')'), input
				]));
				if (!advanceValid()) {
					w.appendChild(h('p', { class: 'hb-error', role: 'alert' }, 'Enter an advance above the minimum and less than the total.'));
				}
			}
			w.appendChild(h('p', { class: 'hb-muted' }, 'The balance is payable later. It is not marked received until the business verifies it.'));
		}
		return w;
	}

	/* Explain skipped payment steps for staff bookings, free services and price enquiries. */
	function viewPaymentNotice() {
		var message = paymentUnavailable()
			? 'Booking payments are temporarily unavailable. Please contact the business to arrange a payment method.'
			: state.staffEntry
			? 'Payment will be recorded by your team after the booking.'
			: hasEstimate() && pay.enquiry
				? 'This is a price enquiry. Payment options will be available after the amount is confirmed.'
				: (zeroDue() ? (planCoversAll() ? 'Your plan covers this booking, so there is nothing to pay.' : 'Nothing to pay for this booking after your plan and rewards.') : 'Nothing is payable at this stage for the selected services.');
		return h('section', { class: 'hb-block hb-payment-notice', id: 'hb-block-pay' }, [
			h('div', { class: 'hb-block-head' }, [
				h('p', { class: 'hb-block-title' }, 'Payment'),
				h('p', { class: 'hb-block-sub', role: paymentUnavailable() ? 'alert' : 'status' }, message)
			])
		]);
	}

	/* Legacy-inspired payment breakdown; selecting a method is never a payment receipt. */
	function viewPaymentSummary() {
		var method = state.payMethod, total = previewTotal();
		var payOnline = !state.staffEntry && method === 'online';
		var payLater = (!state.staffEntry || staffPlanApplies()) && (method === 'upi' || method === 'bank');
		var deposit = payLater && partialAvailable() && state.payChoice === 'partial'
			? selectedAdvance() : total;
		var block = h('section', { class: 'hb-payment-summary hb-final-total', id: 'hb-payment-summary',
			'aria-label': 'Your booking price and tax' }, [
			h('div', { class: 'hb-payment-summary-head' }, [
				h('strong', {}, hasEstimate() ? 'Indicative price' : 'Payment summary'),
				h('span', {}, state.tax.loading ? 'Calculating…' : '')
			])
		]);
		block.appendChild(viewTaxRows());
		if (hasEstimate() && pay.enquiry) {
			block.appendChild(h('p', { class: 'hb-payment-status-note' },
				'This is a price enquiry. We will confirm your final price and any taxes before asking for payment.'));
		} else if (state.staffEntry && !staffPlanApplies()) {
			block.appendChild(h('p', { class: 'hb-payment-status-note' },
				'Payment is recorded separately by your team after the booking.'));
		} else if (payOnline) {
			block.appendChild(h('div', { class: 'hb-payment-plan' }, [h('div', { class: 'hb-row' }, [h('span', {}, 'Paying now'), h('strong', {}, money(total))])]));
			block.appendChild(h('p', { class: 'hb-payment-status-note' },
				'You’ll be directed to secure payment after confirming. Your booking is confirmed when payment succeeds.'));
		} else if (payLater && state.payChoice === 'partial' && partialAvailable()) {
			block.appendChild(h('div', { class: 'hb-payment-plan' }, [
				h('div', { class: 'hb-row' }, [h('span', {}, 'Paying now (advance)'), h('strong', {}, money(deposit))]),
				h('div', { class: 'hb-row' }, [h('span', {}, 'Remaining after the advance is verified'), h('strong', {}, money(Math.max(0, total - deposit)))])
			]));
			block.appendChild(h('p', { class: 'hb-payment-status-note' },
				'The advance is not marked paid until your payment has been verified.'));
		} else if (payLater) {
			block.appendChild(h('div', { class: 'hb-payment-plan' }, [h('div', { class: 'hb-row' }, [h('span', {}, 'Paying now'), h('strong', {}, money(total))])]));
			block.appendChild(h('p', { class: 'hb-payment-status-note' },
				(state.staffEntry ? 'The payment plan is saved on the booking. Record money as it is received.' : 'Payment instructions will appear after you place your booking.')));
		} else if (method === 'pay_at_visit') {
			block.appendChild(h('div', { class: 'hb-payment-plan' }, [
				h('div', { class: 'hb-row' }, [h('span', {}, 'Paying now'), h('strong', {}, money(0))]),
				h('div', { class: 'hb-row' }, [h('span', {}, 'Pay at the visit'), h('strong', {}, money(total))])
			]));
			block.appendChild(h('p', { class: 'hb-payment-status-note' }, 'Pay at your appointment. No payment is collected now.'));
		}
		return block;
	}
	/* ---------- plans: which of the customer's plans would cover this cart (a preview; the server recomputes) ---------- */
	function planBase() { return state.customer.email + '|' + state.customer.phone + '|' + JSON.stringify(cartItems()); }
	function planUnitsNow() { return Math.max(0, parseInt(state.planUnits, 10) || 0); }
	/* Where and when the plan would be used, so the server can check the plan's days and times. */
	function planWhen() { var s = needsAppointment(); return s ? ['scheduled', state.date, state.time] : ['immediate']; }
	/* Which unit (AC, vehicle, pet) each item is for, so a plan kept to one unit can say it is not for this one. */
	function planUnitsChosen() { var b = {}; if (window.HVACB_PROFILES) { window.HVACB_PROFILES.fill(b, cartItems()); } return b.profiles || {}; }
	function planKey() { return planBase() + '|' + planWhen().join('|') + '|' + state.planId + '|' + planUnitsNow() + '|' + JSON.stringify(planUnitsChosen()); }
	function loadPlans() {
		if (!cfg.plansOn || hasSubscription() || !planIdentityOk() || (!state.customer.email && !(state.staffEntry && state.customer.phone))) { return; }
		var k = planKey(), b = planBase();
		if (state.plans.key === k) { return; }
		// Same customer and cart, only the time or the chosen units moved: keep what is on screen while the server re-checks.
		var same = state.plans.base === b;
		if (!same) { state.planId = 0; state.planUnits = 0; }
		state.plans = { key: k, base: b, list: same ? state.plans.list : [], loading: true };
		var when = planWhen(), sched = when[0] === 'scheduled';
		api('/plans/options', { method: 'POST', body: { email: state.customer.email, phone: state.customer.phone, items: cartItems(), staff_entry: state.staffEntry,
			booking_mode: when[0], appointment_date: sched ? state.date : '', appointment_start_time: sched ? state.time : '', plan_id: state.planId, plan_units: planUnitsNow(), profiles: planUnitsChosen() } })
			.then(function (r) {
				if (state.plans.key !== k) { return; }
				state.plans.list = r.plans || [];
				if (state.planId && !chosenPlan()) { state.planId = 0; state.planUnits = 0; }   // no longer usable at this time
			})
			.catch(function () { if (state.plans.key === k) { state.plans.list = []; } })
			.then(function () { if (state.plans.key === k) { state.plans.loading = false; redraw(); } });
	}
	function chosenPlan() { return state.plans.list.filter(function (p) { return p.id === state.planId && p.available !== false; })[0] || null; }
	function planFmt(tpl) { var a = [].slice.call(arguments, 1), i = 0; return tpl.replace(/%(\d\$)?s/g, function () { return a[i++]; }); }
	function viewPlans() {
		if (!cfg.plansOn || hasSubscription() || !planIdentityOk()) { return null; }
		loadPlans();
		if (!state.plans.list.length) { return null; }
		var w = h('section', { class: 'hb-block hb-plan-block', id: 'hb-block-plan' }, [
			h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, state.staffEntry ? 'Customer service plan' : 'Use your service plan'), h('p', { class: 'hb-block-sub' }, state.staffEntry ? 'Optional. The plan pays for this visit first.' : 'Optional. Your plan pays for this visit first.')])
		]);
		var box = h('div', { class: 'hb-plans' });
		state.plans.list.forEach(function (p) {
			var off = p.available === false, on = state.planId === p.id && !off;
			var info = [
				h('strong', {}, planFmt(cfg.i18n.planUse, p.name, p.balance, p.unit)),
				h('small', {}, planFmt(cfg.i18n.planSave, money(p.cover_minor)) + (p.expires_on ? ' · ' + p.expires_on : ''))
			];
			(p.terms || []).forEach(function (line) { info.push(h('small', { class: 'hb-plan-term' }, line)); });
			if (off && p.reason) { info.push(h('small', { class: 'hb-plan-reason', role: 'note' }, p.reason)); }
			var wrap = h('div', { class: 'hb-plan-wrap' }, [
				h('label', { class: 'hb-plan' + (on ? ' is-on' : '') + (off ? ' is-off' : '') }, [
					h('input', { type: 'checkbox', name: 'hb-plan', checked: on ? 'checked' : false, disabled: off ? 'disabled' : false, onclick: function () { state.planId = on ? 0 : p.id; state.planUnits = 0; redraw(); } }),
					h('span', {}, info)
				])
			]);
			// How many to use now, when the plan counts each item and the booking could use more than one.
			if (on && p.basis !== 'booking' && p.max_units > 1) {
				var now = Math.max(1, Math.min(p.max_units, planUnitsNow() || p.units || p.max_units));
				var many = String((p.words && p.words.many) || p.unit || '').toLowerCase();
				wrap.appendChild(h('div', { class: 'hb-plan-step' }, [
					h('span', {}, 'Use'),
					h('button', { type: 'button', 'aria-label': 'Use one fewer', disabled: now <= 1 ? 'disabled' : false, onclick: function () { state.planUnits = now - 1; redraw(); } }, '−'),
					h('output', { 'aria-live': 'polite' }, String(now)),
					h('button', { type: 'button', 'aria-label': 'Use one more', disabled: now >= p.max_units ? 'disabled' : false, onclick: function () { state.planUnits = now + 1; redraw(); } }, '+'),
					h('span', {}, 'of ' + p.max_units + ' ' + many)
				]));
			}
			box.appendChild(wrap);
		});
		w.appendChild(box);
		if (planCoversAll()) { w.appendChild(h('p', { class: 'hb-ok', role: 'status' }, 'Your plan covers this booking in full. Nothing is left to pay.')); }
		return w;
	}

	/* One source of truth: the backend's acceptance policy for this booking type. */
	function isApprovalRequest() { var mode = needsAppointment() ? 'scheduled' : 'immediate'; return !!(!state.staffEntry && cfg.acceptance && cfg.acceptance[mode] !== 'automatic'); }

	/* ---------- block: review & confirm — the last block, shown once details are answered ---------- */
	function viewReview() {
		var w = h('section', { class: 'hb-block hb-review', id: 'hb-block-review' });
		if (hasSubscription()) w.appendChild(h('p', { class: 'hb-note' }, 'Renewal and payment details will be provided with your subscription order.'));
		if (isApprovalRequest()) w.appendChild(h('p', { class: 'hb-note' }, 'We will review your request and confirm the appointment.'));
		w.appendChild(viewPaymentSummary());
		return w;
	}
	/** The first thing still needed before the booking can be placed, in the customer's words, and where it is on screen. */
	function pendingStep() {
		if (!cartLines().length) { return null; }
		if (cfg.locations.length > 1 && !locationDone()) { return { id: 'hb-block-location', label: 'Choose location', msg: 'Choose where you would like the service.' }; }
		if (visitTypeApplies() && !visitTypeDone()) { return { id: 'hb-block-visit-type', label: 'Choose visit type', msg: 'Choose how you would like to visit.' }; }
		if (apptApplies() && !apptDone()) {
			var needTech = cfg.requireStaff && !state.staffId;
			var label = needTech ? 'Choose technician' : (!state.date ? 'Choose date' : 'Choose a time');
			var msg = state.apptReset ? 'You changed your services, so the visit length changed. Please choose your appointment time again.'
				: needTech ? 'Choose a technician to see their open times.' : !state.date ? 'Choose a date for your appointment.' : 'Choose a time for your appointment.';
			return { id: 'hb-block-appt', label: label, msg: msg };
		}
		if (detailsApplies() && !detailsDone()) {
			return { id: 'hb-block-details', label: state.otp.verified || state.staffEntry ? 'Check your details' : 'Verify your email',
				msg: state.otp.verified || state.staffEntry ? 'Add your name and a valid mobile number to continue.' : 'Verify your email with the code we send to continue.' };
		}
		if (unitPending()) { return unitPending(); }
		if (addressApplies() && !addressDone()) { return { id: 'hb-block-address', label: 'Add address', msg: 'Complete the service address, including a valid PIN / postal code.' }; }
		if (billingApplies() && !billingDone()) { return { id: 'hb-block-billing', label: 'Billing address', msg: 'Choose your billing address option, or complete the billing address.' }; }
		if (payApplies() && !payDone()) {
			if ((staffPayApplies() || planReceivedApplies()) && planDone()) { return planReceivedApplies() ? { id: 'hb-block-staffpay', label: 'Has the customer paid?', msg: 'Say whether the customer says they have paid.' } : { id: 'hb-block-staffpay', label: 'Payment received', msg: 'Say whether any money has been received.' }; }
			return { id: 'hb-block-pay', label: 'Choose payment', msg: state.staffEntry ? 'Choose how the customer will pay.' : 'Choose how you would like to pay.' };
		}
		return null;
	}
	/** Scroll to the part of the sheet that needs attention and put the cursor on it. */
	function guideToPending() {
		var step = pendingStep(), t = step && document.getElementById(step.id);
		if (!t) { return; }
		try { t.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (e) { try { t.scrollIntoView(); } catch (e3) { /* nothing to scroll */ } }
		var f = t.querySelector('input:not([type=hidden]), select, button.hb-slot, button.hb-choice-card, button');
		if (f && f.focus) { try { f.focus({ preventScroll: true }); } catch (e2) { f.focus(); } }
	}
	function readyForReview() { if (unitPending()) { return false; } var taxReady = !cfg.taxEnabled || (!state.tax.loading && !!state.tax.quote && !state.tax.quote.address_needed && !state.tax.error); var slotReady = !needsAppointment() || (!state.slotChecking && !state.slotsError && !!state.slots && state.slots.some(function (slot) { return slot.time === state.time; })); return entryStateDone() && apptDone() && detailsDone() && billingDone() && payDone() && cartLines().length > 0 && taxReady && slotReady && !(loyaltyApplies() && state.loyalty.loading); }

	/* ---------- progress: fraction of the blocks that currently apply, and are answered ---------- */
	function progressBlocks() {
		var list = [{ applies: cfg.locations.length > 1, done: locationDone() }];
		list.push({ applies: visitTypeApplies(), done: visitTypeDone() });
		list.push({ applies: apptApplies(), done: apptDone() });
		list.push({ applies: detailsApplies(), done: detailsDone() });
		list.push({ applies: addressApplies(), done: addressDone() });
		list.push({ applies: billingApplies(), done: billingDone() });
		list.push({ applies: payApplies(), done: payApplies() && payDone() });
		return list.filter(function (b) { return b.applies; });
	}
	function progressFraction() {
		var blocks = progressBlocks();
		if (!blocks.length) { return detailsDone() ? 1 : 0; }
		var done = blocks.filter(function (b) { return b.done; }).length;
		return done / blocks.length;
	}

	/* Which AC, vehicle or pet each service is for (booking-profiles.js, when the business uses profiles). */
	function unitContext() {
		var email = (state.customer.email || '').trim().toLowerCase();
		return {
			h: h, api: api, redraw: redraw, items: cartItems(), email: email,
			verified: state.staffEntry ? emailOk(email) : !!state.otp.verified,
			name: function (id) { var l = state.cart[String(id)]; return l ? cartLineTitle(l) : ''; },
			swap: function (from, to) {
				var line = lineFor(String(from));
				var qty = state.cart[String(from)] ? state.cart[String(from)].qty : 0;
				if (!qty || !cfg.lines[String(to)]) { return; }
				var there = state.cart[String(to)] ? state.cart[String(to)].qty : 0;
				setQty(String(to), there + qty); setQty(String(from), 0); redraw();
			}
		};
	}
	function unitPending() { return window.HVACB_PROFILES ? window.HVACB_PROFILES.pending(cartItems()) : null; }

	function submit() {
		if (!readyForReview() || state.busy) { return; }
		state.busy = true; state.error = ''; redraw();
		var c = state.customer;
		var scheduled = needsAppointment();
		var body = {
			customer_name: c.name, customer_email: c.email || (c.phone ? 'walkin@no-email.invalid' : ''), customer_phone: c.phone, customer_alt_phone: c.alt || '',
			booking_mode: scheduled ? 'scheduled' : 'immediate', items: cartItems(), service_location: state.location || 'business', service_address: state.location === 'customer' ? state.address : undefined,
			billing_same_as_service: state.location === 'customer' && state.billingSameAsService === true,
			billing_address: billingDetailsProvided() ? state.billingAddress : undefined,
			staff_entry: state.staffEntry, idempotency_key: state.key
		};
		if (referralAvailable() && c.referral_code) { body.referral_code = String(c.referral_code).trim(); }
		if (state.planId && !hasSubscription()) {
			body.plan_entitlement_id = state.planId;
			var cp = chosenPlan();
			if (cp && cp.basis !== 'booking' && planUnitsNow() > 0) { body.plan_units = planUnitsNow(); }
		}
		if (loyaltyOn()) {
			var ld = state.loyalty.data;
			if (ld.redeem.points > 0) { body.redeem_points = ld.redeem.points; }
			if (ld.applied_ids.length) { body.reward_ids = ld.applied_ids; }
		}
		if (payMethods().length) {
			body.payment_method = state.payMethod;
			body.payment_choice = partialAvailable() ? state.payChoice : 'full';
			if (body.payment_choice === 'partial' && pay.partial && pay.partial.partial_editable && state.partialAmount !== '') { body.partial_amount = state.partialAmount; }
		}
		if (cfg.offersOn && state.offers && c.email) { body.marketing_opt_in = 1; }
		if (state.staffEntry) {
			if (isDone()) { body.entry_state = 'done'; body.service_date = state.serviceDate; }
			else if (!scheduled) { body.entry_state = 'walk_in'; }
			if (planReceivedApplies()) {
				// The customer says they paid: the server reports it like the customer's own "I have paid". No money is recorded here.
				if (state.recv === 'plan_now') { body.plan_received = 1; }
			} else if (staffPayApplies()) {
				body.payment_received = state.recv;
				if (state.recv === 'full' || state.recv === 'partial') { body.payment_received_method = state.recvMethod; }
				if (state.recv === 'partial') { body.payment_amount = state.recvAmount; }
			} else if (isDone()) { body.payment_received = 'none'; }
			if (state.confirmDup) { body.confirm_duplicate = 1; }
		}
		if (scheduled) { body.appointment_date = state.date; body.appointment_start_time = state.time; if (state.staffId) { body.staff_id = state.staffId; } }
		else if (state.staffEntry && state.entryStaff && entryStaffApplies()) { body.staff_id = state.entryStaff; }
		if (window.HVACB_PROFILES) { window.HVACB_PROFILES.fill(body, cartItems()); }
		api('/bookings', { method: 'POST', body: body }).then(function (r) { state.done = r; state.loyalty = newLoyalty(); state.planId = 0; state.plans = { key: '', list: [], loading: false }; state.payReported = false; state.payError = ''; clearCart(); if (window.HVACB_PROFILES) { window.HVACB_PROFILES.reset(); } })
			.catch(function (e) {
				state.error = e.message;
				if (e.code === 'possible_duplicate' && window.confirm(e.message + '\n\nEnter it anyway?')) { state.dupPending = true; }
				state.loyalty.key = ''; // after any failure, ask for fresh figures
				// Verification is browser-bound and expires; allow a fresh code
				// without discarding the cart, appointment, payment or typed details.
				if (e.code === 'email_not_verified' || e.code === 'verification_required') {
					state.otp.verified = false; state.otp.sent = false; state.otp.code = '';
					state.otp.error = 'Please verify your email again to finish this booking.';
				}
				if (e.code === 'slot_unavailable' || e.code === 'slot_busy') { state.time = ''; state.slots = null; state.key = String(Date.now()) + Math.random().toString(36).slice(2); window.setTimeout(loadSlots, 0); }
			})
			.then(function () {
				state.busy = false;
				if (state.dupPending) { state.dupPending = false; state.confirmDup = true; submit(); return; }
				state.confirmDup = false; redraw();
				// The customer already chose to pay online, so take them straight to
				// the payment page. The card below stays as the fallback if the
				// handoff is refused, or if they return to this page unpaid.
				var d = state.done;
				if (d && !d.enquiry && d.payment && d.payment.method === 'online') { startOnlinePayment(d.payment); }
			});
	}

	/* ---------- after booking: the payment card ---------- */
	function reportPaid(p) {
		if (state.payBusy) { return; }
		state.payBusy = true; state.payError = ''; redraw();
		api('/payments/report', { method: 'POST', body: { reference: state.done.reference, token: p.token } })
			.then(function () { state.payReported = true; })
			.catch(function (e) { state.payError = e.message; })
			.then(function () { state.payBusy = false; redraw(); });
	}
	function copyText(text, btn) {
		var ok = function () { var old = btn.textContent; btn.textContent = 'Copied'; window.setTimeout(function () { btn.textContent = old; }, 1500); };
		if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(ok, function () { /* the ID stays visible to copy by hand */ }); }
	}
	/*
	 * Online payment. There is deliberately no "I have paid" here: a gateway
	 * confirms its own payment by webhook, so a customer claim would mean
	 * nothing. The URL is built server-side from the order — this sends only
	 * the booking reference and its token, never an amount or an order id.
	 */
	function startOnlinePayment(p) {
		if (state.payBusy) { return; }
		state.payBusy = true; state.payError = ''; redraw();
		api('/payments/online-handoff', { method: 'POST', body: { reference: state.done.reference, token: p.token } })
			.then(function (r) {
				if (r && r.url) { window.location.assign(r.url); return; }  // leaving the page; no redraw
				state.payError = 'The payment page could not be opened. Please try again.';
				state.payBusy = false; redraw();
			})
			.catch(function (e) { state.payError = e.message; state.payBusy = false; redraw(); });
	}
	function viewOnlineCard(p, card) {
		card.appendChild(h('p', { class: 'hb-paycard-title' }, 'Pay ' + p.due + ' online'));
		card.appendChild(h('p', { class: 'hb-muted' }, 'You will be taken to our secure payment page. Your booking is confirmed once the payment is confirmed.'));
		if (p.hold > 0) { card.appendChild(h('p', { class: 'hb-note' }, 'Your time is held for ' + p.hold + ' minutes. If the payment is not completed in that time, the booking is not made and the time is released.')); }
		card.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-submit', 'data-k': 'pay-online', disabled: state.payBusy ? 'disabled' : false, onclick: function () { startOnlinePayment(p); } }, state.payBusy ? 'Opening secure payment…' : 'Pay ' + p.due + ' now'));
		if (state.payError) { card.appendChild(h('p', { class: 'hb-error', role: 'alert' }, state.payError)); }
		return card;
	}
	function viewBankCard(p, card) {
		card.appendChild(h('p', { class: 'hb-paycard-title' }, 'Pay ' + p.due + ' by bank transfer'));
		card.appendChild(h('pre', { class: 'hb-bank', 'data-k': 'bank-details' }, p.details));
		var copy = h('button', { type: 'button', class: 'hb-btn hb-btn-sm hb-btn-ghost', 'data-k': 'copy-bank' }, 'Copy bank details');
		copy.addEventListener('click', function () { copyText(p.details, copy); });
		card.appendChild(copy);
		card.appendChild(h('p', { class: 'hb-muted' }, 'Please use the reference ' + state.done.reference + ' when you transfer.'));
		if (p.hold > 0 && !state.payReported) { card.appendChild(h('p', { class: 'hb-note' }, 'Please pay within ' + p.hold + ' minutes, or the booking is released.')); }
		if (state.payReported) {
			card.appendChild(h('p', { class: 'hb-ok', role: 'status' }, 'Thank you. We will confirm your booking once we see the payment.'));
		} else {
			card.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-ghost hb-btn-submit', 'data-k': 'paid', disabled: state.payBusy ? 'disabled' : false, onclick: function () { reportPaid(p); } }, state.payBusy ? 'Please wait…' : 'I have paid'));
		}
		if (state.payError) { card.appendChild(h('p', { class: 'hb-error', role: 'alert' }, state.payError)); }
		return card;
	}
	function viewPayCard(p) {
		var card = h('section', { class: 'hb-paycard', 'aria-label': 'Payment' });
		if (p.method === 'online') { return viewOnlineCard(p, card); }
		if (p.method === 'bank') { return viewBankCard(p, card); }
		if (p.method !== 'upi') {
			card.appendChild(h('p', {}, [h('strong', {}, 'To pay: ' + p.due), state.done && state.done.subscription ? ' at the business, pending confirmation.' : ' when we do the service.']));
			return card;
		}
		card.appendChild(h('p', { class: 'hb-paycard-title' }, 'Pay ' + p.due + ' by UPI'));
		card.appendChild(h('p', { class: 'hb-muted' }, 'To ' + p.payee));
		if (p.qr_url) {
			card.appendChild(h('img', { src: p.qr_url, class: 'hb-upi-qr', alt: 'Business UPI QR code', loading: 'lazy', width: '180', height: '180' }));
			
		}

		var idrow = h('div', { class: 'hb-upi-id' }, [h('code', {}, p.vpa)]);
		var copy = h('button', { type: 'button', class: 'hb-btn hb-btn-sm hb-btn-ghost', 'data-k': 'copy-upi' }, 'Copy UPI ID');
		copy.addEventListener('click', function () { copyText(p.vpa, copy); });
		idrow.appendChild(copy);
		card.appendChild(idrow);
		if (p.phone) {
			var phone = h('p', { class: 'hb-upi-id' }, ['UPI phone: ', h('strong', {}, p.phone)]);
			var copyPhone = h('button', { type: 'button', class: 'hb-btn hb-btn-sm hb-btn-ghost' }, 'Copy phone');
			copyPhone.addEventListener('click', function () { copyText(p.phone, copyPhone); });
			card.appendChild(phone);
			card.appendChild(copyPhone);
		}

		if (p.link) { card.appendChild(h('a', { class: 'hb-btn hb-btn-submit', href: p.link, 'data-k': 'upi-open' }, 'Open my UPI app')); }
		card.appendChild(h('p', { class: 'hb-muted' }, 'If the button does not open an app, pay to the UPI ID above from any UPI app.'));
		if (p.hold > 0 && !state.payReported) { card.appendChild(h('p', { class: 'hb-note' }, 'Please pay within ' + p.hold + ' minutes, or the booking is released.')); }
		if (state.payReported) {
			card.appendChild(h('p', { class: 'hb-ok', role: 'status' }, 'Thank you. We will confirm your booking once we see the payment.'));
		} else {
			card.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-ghost hb-btn-submit', 'data-k': 'paid', disabled: state.payBusy ? 'disabled' : false, onclick: function () { reportPaid(p); } }, state.payBusy ? 'Please wait…' : 'I have paid'));
		}
		if (state.payError) { card.appendChild(h('p', { class: 'hb-error', role: 'alert' }, state.payError)); }
		return card;
	}

	/* ---------- shell ---------- */
	/** Keep what the customer is looking at in place across a rebuild: remember the first block on screen and where it sat, and put it back. */
	function anchorBefore() {
		var rr = root.getBoundingClientRect(), bs = root.querySelectorAll('[id^="hb-block-"]');
		for (var i = 0; i < bs.length; i++) {
			var r = bs[i].getBoundingClientRect();
			if (r.bottom > rr.top + 24) { return { id: bs[i].id, off: r.top - rr.top }; }
		}
		return null;
	}
	function anchorAfter(a) {
		if (!a) { return; }
		var el = root.querySelector('#' + a.id);
		if (!el) { return; }
		var delta = (el.getBoundingClientRect().top - root.getBoundingClientRect().top) - a.off;
		if (Math.abs(delta) > 1) { root.scrollTop += delta; }
	}
	function render() {
		var panel = sheet.querySelector('.hb-sheet-panel'), top = root.scrollTop;
		var act = document.activeElement, key = act && root.contains(act) ? act.getAttribute('data-k') : null, ss = null, se = null;
		if (key) { try { ss = act.selectionStart; se = act.selectionEnd; } catch (e) { /* not every input type has a caret */ } }
		var anchor = sheet.hidden ? null : anchorBefore(), want = state.focusKey || ''; state.focusKey = '';
		refreshTaxPreview();
		root.textContent = '';
		build();
		syncFixedFooter();
		// The page is rebuilt on every change; put the cursor, caret and scroll position back where they were.
		if (key) {
			var again = root.querySelector('[data-k="' + key.replace(/"/g, '\\"') + '"]');
			if (again) { try { again.focus({ preventScroll: true }); if (ss !== null && again.setSelectionRange) { again.setSelectionRange(ss, se); } } catch (e) { /* ignore */ } }
		}
		root.scrollTop = top;
		anchorAfter(anchor);
		// The helper scripts re-fold and re-label blocks right after a rebuild; settle the position once more after they have run.
		if (anchor) { window.requestAnimationFrame(function () { anchorAfter(anchor); }); window.setTimeout(function () { anchorAfter(anchor); }, 60); }
		if (want) {
			var f = root.querySelector('[data-k="' + want + '"]');
			if (f) { try { f.focus(); } catch (e) { /* ignore */ } }
		}
	}
	function build() {
		if (state.done) {
			var d = state.done, p = d.payment || null;
			var first = String(state.customer.name || '').trim().split(/\s+/)[0] || '';
			var title = d.subscription ? 'Subscription order received' : d.enquiry ? cfg.i18n.enquiryDone
				: d.status === 'requested' ? 'Request received'
				: p && p.method === 'online' ? 'Complete your payment'
				: p && (p.method === 'upi' || p.method === 'bank') ? 'Booking received' : 'You are booked';
			var line = d.subscription ? 'We will share payment and renewal details with you.'
				: d.enquiry ? cfg.i18n.enquiryNote
				: p && p.method === 'online' ? 'Your time is held while you pay. Taking you to secure payment now.'
				: p && (p.method === 'upi' || p.method === 'bank') ? 'Follow the payment steps below. Our team confirms once the payment is verified.'
				: d.status === 'requested' ? 'We will confirm your booking shortly.' : 'See you soon!';
			root.appendChild(h('div', { class: 'hb-done hb-done-head', role: 'status' }, [
				h('span', { class: 'hb-done-tick', 'aria-hidden': 'true' }, '✓'),
				h('h2', {}, title + (first ? ', ' + first : '') + '!'),
				h('p', { class: 'hb-muted' }, line)
			]));
			if (d.subscription) { root.appendChild(h('p', { class: 'hb-note', role: 'status' }, 'Subscription #' + d.subscription.id + ' · ' + d.subscription.status + '. Renewal invoices are managed by FluentCart.')); }
			var facts = h('div', { class: 'hb-done-card' }, [
				h('div', { class: 'hb-row' }, [h('span', {}, 'Reference'), h('strong', {}, d.reference)])
			]);
			if (d.when) { facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'When'), h('strong', {}, d.when)])); }
			if (d.total && !d.enquiry) {
				facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Order total' + (d.tax ? ' (incl. ' + d.tax + ' tax)' : '')), h('strong', {}, d.total)]));
				if (d.plan) {
					var planWord = { upi: 'UPI', bank: 'Bank transfer', pay_at_visit: 'Pay at the visit' }[d.plan.method] || d.plan.method;
					facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Payment plan'), h('strong', {}, planWord + (d.plan.choice === 'partial' ? ' · advance' : ' · full amount') + (d.plan_reported ? ' · reported, owner to confirm' : ''))]));
					if (d.plan.choice === 'partial' && !d.plan_reported) {
						facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Advance expected'), h('strong', {}, d.plan.paying_now)]));
						facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Balance after the advance'), h('strong', {}, d.plan.remaining_after_confirmation)]));
					}
				}
				if (p && p.choice === 'partial') {
					facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Advance to pay now'), h('strong', {}, p.paying_now)]));
					facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Balance once verified'), h('strong', {}, p.remaining_after_confirmation)]));
				} else {
					if (d.paid) { facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Received'), h('strong', {}, d.paid)])); }
					if (d.balance) { facts.appendChild(h('div', { class: 'hb-row' }, [h('span', {}, 'Still to pay'), h('strong', {}, d.balance)])); }
				}
			}
			root.appendChild(facts);
			if (d.plan_reported) { root.appendChild(h('p', { class: 'hb-note', role: 'status' }, 'Reported as paid. The owner will confirm it once the money is in the account.')); }
			if (d.entry_state === 'done') { root.appendChild(h('p', { class: d.completed ? 'hb-note' : 'hb-error', role: 'status' }, d.completed ? 'Recorded as completed. The customer is sent the thank-you and invoice.' : 'Booking saved, but it could not be marked completed: ' + (d.completion_error || 'please complete it from All Bookings.'))); }
			if (d.payment_error) { root.appendChild(h('p', { class: 'hb-error', role: 'alert' }, 'Booking saved, but the payment was not recorded: ' + d.payment_error + ' You can record it from the booking.')); }
			if (d.payment_adjusted) { root.appendChild(h('p', { class: 'hb-note', role: 'status' }, 'This booking needs full payment. Nothing has been collected yet.')); }
			if (p) { root.appendChild(viewPayCard(p)); }
			if (state.staffEntry && cfg.canRecordPayments && cfg.staffPaymentUrl && !d.enquiry) {
				root.appendChild(h('div', { class: 'hb-block' }, [
					h('p', { class: 'hb-muted' }, 'Record only payments actually received from the customer. An advance or full payment can be recorded.'),
					h('a', { href: cfg.staffPaymentUrl, class: 'hb-btn hb-btn-submit' }, 'Record a customer payment')
				]));
			}
			root.appendChild(h('div', { class: 'hb-done' }, [h('button', { type: 'button', class: 'hb-btn', 'data-k': 'done-close', onclick: closeSheet }, cfg.i18n.close)]));
			return;
		}
		root.appendChild(h('div', { class: 'hb-progress', role: 'progressbar', 'aria-label': 'Booking progress', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.round(progressFraction() * 100)) }, [h('div', { class: 'hb-progress-fill', style: 'width:' + Math.round(progressFraction() * 100) + '%' })]));
		root.appendChild(viewSummary());
		if (cartLines().length) { var giftBox = viewGiftOffer() || giftStaffHint(); if (giftBox) { root.appendChild(giftBox); } var msBox = viewMilestone(); if (msBox) { root.appendChild(msBox); } }
		if (state.error) { root.appendChild(h('p', { class: 'hb-error', role: 'alert' }, state.error)); }
		if (!cartLines().length) { return; }
		if (hasSubscription()) { root.appendChild(h('p', { class: 'hb-note' }, 'This is a recurring plan. Choose your preferred payment method to complete the order.')); }
		if (cfg.canStaffEntry) { root.appendChild(viewBookingMode()); }
		if (cfg.locations.length > 1) { root.appendChild(viewLocation()); }
		if (!locationDone()) { return; }
		if (state.staffEntry && !hasSubscription()) { root.appendChild(viewEntryState()); if (!entryStateDone()) { return; } }
		if (visitTypeApplies()) { root.appendChild(viewVisitType()); }
		if (!visitTypeDone()) { return; }
		if (apptApplies()) { root.appendChild(viewAppt()); }
		if (entryStaffApplies()) { root.appendChild(viewEntryStaff()); }
		// Once reached, keep the contact form visible even if a later slot
		// refresh invalidates the appointment. Final submission still requires
		// a valid slot; we never erase verified customer fields unnecessarily.
		if (apptDone()) { state.detailsUnlocked = true; }
		if (!apptDone() && !state.detailsUnlocked) { return; }
		root.appendChild(viewDetails());
		if (!detailsDone()) { return; }
		if (state.staffEntry) { var ap = viewStaffApproval(); if (ap) { root.appendChild(ap); } }
		if (window.HVACB_PROFILES) { var ub = window.HVACB_PROFILES.view(unitContext()); if (ub) { root.appendChild(ub); } }
		{ var pb = viewPlans(); if (pb) { root.appendChild(pb); } }
		if (addressApplies()) { root.appendChild(viewAddress()); }
		if (!addressDone()) { return; }
		if (billingApplies()) { root.appendChild(viewBilling()); }
		if (!billingDone()) { return; }
		{ var rw = viewLoyalty() || staffRewardsNote(); if (rw) { root.appendChild(rw); } }
		if (payApplies()) { root.appendChild(viewPay()); var pa = viewPayAmount(); if (pa) { root.appendChild(pa); } if ((staffPayApplies() || planReceivedApplies()) && planDone()) { root.appendChild(viewStaffPayment()); } }
		else if (staffPayApplies()) { root.appendChild(viewStaffPayment()); }
		else { root.appendChild(viewPaymentNotice()); }
		if (!payDone()) { return; }
		root.appendChild(viewReview());
	}

	/* Footer remains visible while choosing options, and guides the next step. */
	function syncFixedFooter() {
		var bar = document.getElementById('hb-fixed-footer'), amount = document.getElementById('hb-fixed-total');
		var button = document.getElementById('hb-fixed-action'), hint = document.getElementById('hb-fixed-hint');
		if (!bar || !button) { return; }
		bar.hidden = !!state.done || !cartLines().length;
		if (bar.hidden) { return; }
		var quote = state.tax.quote, ready = readyForReview();
		if (amount) {
			amount.textContent = !quote && cfg.taxEnabled ? money(subtotal()) + ' + tax if applicable'
				: quote && quote.address_needed ? money(quote.total_minor) + ' + tax pending'
				: money(previewTotal()) + (quote && quote.has_estimate ? ' est.' : '');
		}
		var totalLabel = bar.querySelector('.hb-fixed-totals small');
		if (totalLabel) totalLabel.textContent = quote && !quote.address_needed
			? (quote.has_estimate ? 'Estimated total' : 'Total including applicable tax')
			: cfg.taxEnabled ? 'Price before final tax' : 'Estimated price';
		bar.classList.toggle('is-awaiting', !ready && !state.busy);
		var step = !ready && !state.busy ? pendingStep() : null;
		button.hidden = !ready && !state.busy && !step;
		button.disabled = !!state.busy || (ready && paymentUnavailable());
		button.setAttribute('data-mode', step ? 'guide' : 'submit');
		button.textContent = state.busy ? (payNowChosen() ? 'Opening payment…' : 'Placing booking…') : step ? step.label : submitLabel();
		if (step && hint) { hint.textContent = step.msg; return; }
		if (hint) hint.textContent = paymentUnavailable() ? 'No booking payment methods are enabled. Contact the business.'
			: state.tax.loading ? 'Checking taxes…' : state.tax.error ? 'Tax preview unavailable: review details above.'
			: ready ? 'Please confirm the details above to place your booking.' : 'Complete the fields above to review and confirm.';
	}
	function footerAction() { if (state.busy) { return; } if (readyForReview()) { submit(); } else { guideToPending(); } }
	var fixedAction = document.getElementById('hb-fixed-action');
	if (fixedAction) { fixedAction.addEventListener('click', footerAction); }

	/* ---------- wiring ---------- */
	document.addEventListener('click', function (e) {
		var add = e.target.closest && e.target.closest('.sc-card .sc-add-btn[data-action="add"]');
		if (add) {
			var card = add.closest('.sc-card'), id = card && card.getAttribute('data-variant-id');
			if (id && cfg.lines[id]) {
				var cur = state.cart[id] ? state.cart[id].qty : 0;
				if (cur < MAX_QTY && !setQty(id, cur + 1)) { return; }
				if (!add.hasAttribute('data-hb-label')) { add.setAttribute('data-hb-label', add.textContent); }
				add.classList.add('is-added'); add.textContent = cfg.i18n.added;
				window.setTimeout(function () { add.classList.remove('is-added'); add.textContent = add.getAttribute('data-hb-label'); }, 1400);
			}
			return;
		}
		if (e.target.closest && e.target.closest('#sc-view-order')) { openSheet(); return; }
		if (e.target.closest && e.target.closest('[data-hb-close]')) { closeSheet(); }
	});
	document.addEventListener('keydown', function (e) {
		if (sheet.hidden) { return; }
		if (e.key === 'Escape') { closeSheet(); return; }
		if (e.key !== 'Tab') { return; }
		// Keep Tab inside the open sheet.
		var f = [].slice.call(sheet.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled])')).filter(function (el) { return el.offsetParent !== null || el === document.activeElement; });
		if (!f.length) { return; }
		var first = f[0], last = f[f.length - 1];
		if (e.shiftKey && (document.activeElement === first || !sheet.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
		else if (!e.shiftKey && (document.activeElement === last || !sheet.contains(document.activeElement))) { e.preventDefault(); first.focus(); }
	});

	restoreCart();
	syncBar();
	if (cfg.scheduled || (cfg.staffMode && cfg.canStaffEntry)) {
		api('/staff').then(function (r) {
			state.staff = Array.isArray(r.staff) ? r.staff : []; state.staffLoaded = true;
			if (!sheet.hidden && !state.done) redraw();
		}).catch(function () {
			state.staffLoaded = true; state.staffError = true;
			if (!sheet.hidden && !state.done) redraw();
		});
	}
}());
