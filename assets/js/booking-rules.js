/* HVACB Booking rules page behaviour. The form works without this; JS only adds guidance. */
(function () {
	'use strict';
	var root = document.querySelector('.hvbr');
	if (!root) { return; }
	var cfg = {};
	try { cfg = JSON.parse(root.getAttribute('data-hvbr') || '{}'); } catch (e) { cfg = {}; }
	var T = cfg.i18n || {};
	var form = root.querySelector('.hvbr-form');
	var team = cfg.teamWord || 'team member';
	var $ = function (s, c) { return (c || root).querySelector(s); };
	var $$ = function (s, c) { return Array.prototype.slice.call((c || root).querySelectorAll(s)); };
	var fmt = function (s, a, b) { return String(s).replace('%1$d', a).replace('%2$d', b).replace('%d', a); };

	/* ---------- reading values ---------- */
	function field(name) { return $$('[name="' + name + '"]', form); }
	function val(name) {
		var els = field(name);
		if (!els.length) { return ''; }
		if (els[0].type === 'radio') {
			var c = els.filter(function (e) { return e.checked; })[0];
			return c ? c.value : '';
		}
		if (els[0].type === 'checkbox') { return els[0].checked ? '1' : '0'; }
		return els[0].value;
	}
	function setVal(name, v) {
		var els = field(name);
		if (!els.length) { return; }
		if (els[0].type === 'radio') {
			els.forEach(function (e) { e.checked = e.value === String(v); });
		} else if (els[0].type === 'checkbox') {
			els[0].checked = String(v) === '1' || v === true;
		} else { els[0].value = v; }
	}
	function optLabel(name, v) {
		var el = field(name).filter(function (e) { return e.value === String(v); })[0];
		if (el) {
			var t = el.parentNode.querySelector('.hvbr-tile-title');
			if (t) { return t.firstChild.textContent.trim(); }
			var s = el.parentNode.querySelector('span');
			return s ? s.textContent.trim() : String(v);
		}
		return String(v);
	}
	function fieldLabel(name) {
		var el = field(name)[0];
		var f = el && el.closest('.hvbr-field');
		if (f) { return f.getAttribute('data-label') || name; }
		var sw = el && el.closest('.hvbr-switch-row');
		return sw ? sw.querySelector('.hvbr-switch-title').textContent : name;
	}
	function defOf(name) {
		var els = field(name);
		if (!els.length) { return ''; }
		if (els[0].type === 'radio') { var g = els[0].closest('[data-default]'); return g ? g.getAttribute('data-default') : ''; }
		return els[0].getAttribute('data-default') || '';
	}

	/* ---------- initial snapshot / dirty ---------- */
	var names = {};
	$$('[name]', form).forEach(function (e) {
		if (['action', '_wpnonce', '_wp_http_referer'].indexOf(e.name) === -1) { names[e.name] = true; }
	});
	var initial = {};
	Object.keys(names).forEach(function (n) { initial[n] = val(n); });

	function sectionOf(name) { var e = field(name)[0]; return e ? e.closest('.hvbr-card') : null; }
	function dirtyNames() { return Object.keys(initial).filter(function (n) { return val(n) !== initial[n]; }); }

	/* ---------- conditional rows ---------- */
	/* Choosing how work is handed out never touches "Offer appointments": they are separate decisions. */
	function applyConditions() {
		$$('[data-show-when]').forEach(function (el) {
			var ok = el.getAttribute('data-show-when').split('|').some(function (p) {
				var kv = p.split('=');
				return val(kv[0]) === kv[1];
			});
			el.classList.toggle('is-off', !ok);
		});
	}

	/* ---------- summaries ---------- */
	function summaries() {
		var s = {};
		s.assignment = optLabel('assignment_mode', val('assignment_mode'));
		s.acceptance = optLabel('booking_immediate', val('booking_immediate')) + ' / ' + optLabel('booking_scheduled', val('booking_scheduled'));
		s.service = optLabel('service_start', val('service_start')) + ' start, ' + optLabel('service_complete', val('service_complete')) + ' finish';
		s.closeout = val('complete_paid_orders') === '1' ? (val('physical_fulfilment') === 'installed' ? 'Close paid jobs; installed parts recorded' : 'Close paid jobs after parts are delivered') : 'Manual order closure';
		s.quotations = val('quote_staff_can_send') === '1' ? 'Staff can send within -' + val('quote_staff_max_discount_pct') + '% / +' + val('quote_staff_max_markup_pct') + '%' : 'Manager sends every quote';
		s.crm = optLabel('stage_immediate', val('stage_immediate')) + ' / ' + optLabel('stage_scheduled', val('stage_scheduled')) + (val('crm_pipeline_enabled') === '1' ? ' · Milestone mapping on' : ' · Native stages unchanged');
		s.whatsapp = val('whatsapp_on') === '1' ? (T.on || 'On') : (T.off || 'Off');
		var on = ['appointments_enabled', 'require_postcode', 'enquiry_estimates', 'enquiry_team'].filter(function (n) { return val(n) === '1'; }).length;
		s.other = on + ' of 4 on';
		return s;
	}

	/* ---------- quote band ---------- */
	function quoteBand() {
		var d = Math.max(0, Math.min(100, parseInt(val('quote_staff_max_discount_pct'), 10) || 0));
		var m = Math.max(0, Math.min(100, parseInt(val('quote_staff_max_markup_pct'), 10) || 0));
		var total = 100 + d + m, lo = $('[data-band-lo]'), ok = $('[data-band-ok]'), hi = $('[data-band-hi]');
		if (!lo) { return; }
		// the green band sits on the catalogue price: left = discount room, right = markup room
		lo.style.width = (d / total * 100) + '%';
		ok.style.width = (100 / total * 100) + '%';
		hi.style.width = (m / total * 100) + '%';
		lo.style.background = '#f3b27a'; hi.style.background = '#f3b27a';
		var t = $('[data-band-text]');
		if (t && T.bandText) { t.textContent = fmt(T.bandText, d, m); }
	}

	/* ---------- whatsapp ---------- */
	function waRender() {
		var tpl = val('whatsapp_template'), out = [];
		var vars = cfg.sample || {};
		tpl.split(/\r\n|\r|\n/).forEach(function (line) {
			var toks = line.match(/\{([a-z_]+)\}/g);
			if (toks) {
				var any = toks.some(function (t) { var v = vars[t.slice(1, -1)]; return v && String(v).trim() !== ''; });
				if (!any) { return; }
				line = line.replace(/\{([a-z_]+)\}/g, function (m0, k) { return vars[k] ? String(vars[k]).trim() : ''; });
			}
			out.push(line.replace(/\s+$/, ''));
		});
		var p = $('[data-wa-preview]');
		if (p) { p.textContent = out.join('\n').trim(); }
		var st = $('[data-wa-status]'), num = val('whatsapp_number').replace(/\D+/g, '');
		if (st) {
			st.classList.remove('hvbr-bad', 'hvbr-good');
			if (val('whatsapp_number').trim() === '') { st.textContent = T.useFront; }
			else if (num.length >= 8 && num.length <= 15) { st.textContent = T.validNum; st.classList.add('hvbr-good'); }
			else { st.textContent = T.badNum; st.classList.add('hvbr-bad'); }
		}
	}

	/* ---------- aside: scenarios and checks ---------- */
	var scenario = 'immediate';
	var modeWords = {
		automatic: 'is confirmed straight away',
		one_tap: 'waits for an Owner or Manager to decide from a secure email',
		timed: 'is confirmed automatically after your delay unless someone decides first',
		manual: 'waits in All Bookings for you to approve'
	};
	function assignWord() {
		var a = val('assignment_mode');
		if (a === 'auto') { return 'It is given to the least busy ' + team + ' who is free.'; }
		if (a === 'customer') { return 'Online, the customer picks their ' + team + ', or takes the first one free. For a booking your team enters, the team decides.'; }
		if (a === 'owner') { return 'It waits in a To assign list until you pick a ' + team + '. You can also leave it unassigned.'; }
		return 'Nobody is assigned. Your team sees it in one shared list and takes the ones they handle.';
	}
	function renderFlow() {
		var steps = [], k;
		if (scenario === 'team') {
			steps = [['Your team enters it', 'It is accepted as soon as an authorised team member creates it.'], ['Assignment', assignWord()]];
			if (val('enquiry_team') === '1') { steps.push(['Starts as an enquiry', 'Useful when the price is agreed after the call.']); }
		} else {
			k = scenario === 'immediate' ? val('booking_immediate') : val('booking_scheduled');
			steps = [['Customer books', scenario === 'immediate' ? 'No time is picked; the job is requested.' : 'They pick a date and time' + (val('appointments_enabled') === '1' ? '.' : ' (appointments are switched off, so this is taken as a request).')],
				['Acceptance', 'The booking ' + (modeWords[k] || '') + '.'], ['Assignment', assignWord()]];
			if (val('enquiry_estimates') === '1') { steps.push(['Estimate-priced services', 'Start as an enquiry: you prepare a quotation and the customer approves it before an order is created.']); }
		}
		var sk = val('service_start'), ck = val('service_complete');
		steps.push(['On the day', 'Start: ' + optLabel('service_start', sk).toLowerCase() + '. Finish: ' + optLabel('service_complete', ck).toLowerCase() + '.']);
		var ol = $('[data-flow]');
		ol.innerHTML = '';
		steps.forEach(function (s) {
			var li = document.createElement('li'), b = document.createElement('b');
			b.textContent = s[0]; li.appendChild(b); li.appendChild(document.createTextNode(s[1])); ol.appendChild(li);
		});
	}
	function renderChecks() {
		var list = [];
		function add(t, warn) { list.push([t, !!warn]); }
		if (val('assignment_mode') === 'shared' && val('appointments_enabled') === '1') { add('Appointment times come from each ' + team + '\'s working hours, so someone needs hours set under Team.', false); }
		if (val('assignment_mode') === 'owner' && val('booking_immediate') === 'automatic') { add('Bookings are confirmed instantly but assigned by you; check the To assign list daily.', true); }
		['booking_immediate', 'booking_scheduled'].forEach(function (n) {
			if (val(n) === 'timed') { add('Timed acceptance relies on WordPress cron; make sure scheduled tasks run reliably.', true); }
		});
		if (val('whatsapp_on') === '1') {
			var d = val('whatsapp_number').replace(/\D+/g, ''), front = (field('whatsapp_number')[0] || {}).getAttribute ? field('whatsapp_number')[0].getAttribute('data-front') : '';
			if (val('whatsapp_number').trim() !== '' && (d.length < 8 || d.length > 15)) { add('The WhatsApp number is not valid.', true); }
			else if (val('whatsapp_number').trim() === '' && !front) { add('WhatsApp is on but no number is set here or in storefront contact details.', true); }
		}
		if (val('quote_staff_can_send') === '1' && parseInt(val('quote_staff_max_discount_pct'), 10) > 30) { add('Staff can discount more than 30%; consider a lower limit.', true); }
		if (!list.length) { add('No problems found.'); }
		var ul = $('[data-checks]');
		ul.innerHTML = '';
		list.forEach(function (c) {
			var li = document.createElement('li'); li.textContent = c[0]; if (c[1]) { li.className = 'is-warn'; } ul.appendChild(li);
		});
	}

	/* ---------- master refresh ---------- */
	var savebar = $('[data-savebar]');
	function refresh() {
		applyConditions();
		var dn = dirtyNames(), bySec = {};
		dn.forEach(function (n) { var s = sectionOf(n); if (s) { bySec[s.getAttribute('data-section')] = true; } });
		var sums = summaries();
		$$('.hvbr-card').forEach(function (c) {
			var id = c.getAttribute('data-section');
			c.querySelector('[data-summary]').textContent = sums[id] || '';
			c.querySelector('.hvbr-dirty').hidden = !bySec[id];
			var tab = $('[data-tab="' + id + '"] .hvbr-tab-dot');
			if (tab) { tab.hidden = !bySec[id]; }
			var reset = c.querySelector('[data-reset]');
			var atDef = $$('[name]', c).every(function (e) { return e.type === 'hidden' || val(e.name) === String(defOf(e.name)); });
			reset.hidden = atDef;
		});
		var n = dn.length;
		savebar.classList.toggle('is-dirty', n > 0);
		$('[data-savebar-text]').textContent = n === 0 ? savebar.getAttribute('data-clean') || 'All changes saved' : (n === 1 ? T.unsaved1 : fmt(T.unsavedN, n));
		$('[data-discard]').disabled = n === 0;
		quoteBand(); waRender(); renderFlow(); renderChecks();
		markPresets();
	}
	savebar.setAttribute('data-clean', $('[data-savebar-text]').textContent);

	/* ---------- presets ---------- */
	function markPresets() {
		$$('.hvbr-preset').forEach(function (b, i) {
			var v = (cfg.presets[i] || {}).v || {};
			b.classList.toggle('is-on', Object.keys(v).every(function (k) { return val(k) === String(v[k]); }));
		});
	}
	var pending = null;
	$$('.hvbr-preset').forEach(function (b) {
		b.addEventListener('click', function () {
			var p = cfg.presets[parseInt(b.getAttribute('data-preset'), 10)];
			if (!p) { return; }
			pending = p;
			var rows = $('[data-preview-rows]');
			rows.innerHTML = '';
			var changes = 0;
			Object.keys(p.v).forEach(function (k) {
				var cur = val(k), nxt = String(p.v[k]);
				if (cur === nxt) { return; }
				changes++;
				var li = document.createElement('li'), a = document.createElement('b'), o = document.createElement('s'), n2 = document.createElement('span');
				a.textContent = fieldLabel(k);
				var show = function (v) {
					if (k === 'quote_staff_can_send') { return v === '1' ? T.on : T.off; }
					return optLabel(k, v);
				};
				o.textContent = show(cur); n2.textContent = '→ ' + show(nxt);
				li.appendChild(a); li.appendChild(o); li.appendChild(n2); rows.appendChild(li);
			});
			$('[data-preview-title]').textContent = p.name + (changes ? '' : ' — ' + (T.changesNothing || ''));
			$('[data-preview-apply]').hidden = !changes;
			$('[data-preview]').hidden = false;
		});
	});
	$('[data-preview-cancel]').addEventListener('click', function () { $('[data-preview]').hidden = true; pending = null; });
	$('[data-preview-apply]').addEventListener('click', function () {
		if (pending) { Object.keys(pending.v).forEach(function (k) { setVal(k, pending.v[k]); }); }
		$('[data-preview]').hidden = true; pending = null; refresh();
	});

	/* ---------- events ---------- */
	form.addEventListener('input', refresh);
	form.addEventListener('change', refresh);

	$$('.hvbr-step').forEach(function (b) {
		b.addEventListener('click', function () {
			var inp = b.parentNode.querySelector('input'), step = parseInt(b.getAttribute('data-dir'), 10);
			var min = parseInt(inp.min, 10), max = parseInt(inp.max, 10), v = (parseInt(inp.value, 10) || 0) + step;
			inp.value = Math.max(min, Math.min(max, v));
			refresh();
		});
	});
	$$('.hvbr-stepper input').forEach(function (inp) {
		inp.addEventListener('blur', function () {
			var min = parseInt(inp.min, 10), max = parseInt(inp.max, 10), v = parseInt(inp.value, 10);
			inp.value = isNaN(v) ? min : Math.max(min, Math.min(max, v));
			refresh();
		});
	});

	$$('.hvbr-chip').forEach(function (b) {
		b.addEventListener('click', function () {
			var ta = field('whatsapp_template')[0], t = b.getAttribute('data-token');
			var s = ta.selectionStart || 0, e = ta.selectionEnd || 0;
			ta.value = ta.value.slice(0, s) + t + ta.value.slice(e);
			ta.focus(); ta.selectionStart = ta.selectionEnd = s + t.length;
			refresh();
		});
	});

	$$('[data-reset]').forEach(function (b) {
		b.addEventListener('click', function () {
			var card = b.closest('.hvbr-card');
			$$('[name]', card).forEach(function (e) { setVal(e.name, defOf(e.name)); });
			refresh();
		});
	});

	$('[data-discard]').addEventListener('click', function () {
		Object.keys(initial).forEach(function (n) { setVal(n, initial[n]); });
		refresh();
	});

	/* collapse / expand */
	function setOpen(card, open) {
		card.classList.toggle('is-open', open);
		card.querySelector('.hvbr-card-toggle').setAttribute('aria-expanded', open ? 'true' : 'false');
	}
	$$('.hvbr-card-toggle').forEach(function (b) {
		b.addEventListener('click', function () { var c = b.closest('.hvbr-card'); setOpen(c, !c.classList.contains('is-open')); });
	});
	$$('[data-expand]').forEach(function (b) {
		b.addEventListener('click', function () { var o = b.getAttribute('data-expand') === '1'; $$('.hvbr-card').forEach(function (c) { if (!c.classList.contains('is-hidden')) { setOpen(c, o); } }); });
	});

	/* tabs: open the target and mark the one in view */
	$$('.hvbr-tab').forEach(function (a) {
		a.addEventListener('click', function (e) {
			var c = $('#hvbr-' + a.getAttribute('data-tab'));
			if (!c) { return; }
			e.preventDefault(); setOpen(c, true); c.scrollIntoView({ behavior: 'smooth', block: 'start' });
		});
	});
	function onScroll() {
		var best = null, y = 160;
		$$('.hvbr-card').forEach(function (c) { if (c.getBoundingClientRect().top - y < 1 && !c.classList.contains('is-hidden')) { best = c; } });
		$$('.hvbr-tab').forEach(function (t) { t.classList.toggle('is-active', !!best && t.getAttribute('data-tab') === best.getAttribute('data-section')); });
	}
	window.addEventListener('scroll', onScroll, { passive: true });

	/* search */
	var search = $('.hvbr-search');
	search.addEventListener('input', function () {
		var q = search.value.trim().toLowerCase(), shown = 0;
		$$('.hvbr-card').forEach(function (c) {
			var hit = q === '' || c.textContent.toLowerCase().indexOf(q) !== -1 || (c.getAttribute('data-title') || '').toLowerCase().indexOf(q) !== -1;
			c.classList.toggle('is-hidden', !hit);
			if (hit) { shown++; if (q !== '') { setOpen(c, true); } }
		});
		var em = $('.hvbr-empty');
		em.hidden = shown !== 0; em.textContent = T.noMatch || '';
	});

	/* scenario switch */
	$$('[data-scn]').forEach(function (b) {
		b.addEventListener('click', function () {
			scenario = b.getAttribute('data-scn');
			$$('[data-scn]').forEach(function (x) { x.classList.toggle('is-on', x === b); });
			renderFlow();
		});
	});

	/* leave warning */
	var submitting = false;
	form.addEventListener('submit', function () { submitting = true; });
	window.addEventListener('beforeunload', function (e) {
		if (!submitting && dirtyNames().length) { e.preventDefault(); e.returnValue = ''; }
	});

	refresh();
	onScroll();
})();
