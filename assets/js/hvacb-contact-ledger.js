/* HVACB: Points ledger button and panel on the Bit CRM contact page. Read-only. */
(function () {
	'use strict';
	var C = window.HVACB_LEDGER;
	if (!C) { return; }
	var T = C.i18n, btn = null, panel = null, state = { id: 0, view: 'all', page: 1 };

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined && text !== null) { n.textContent = text; }
		return n;
	}
	function contactId() {
		var m = /#\/contacts\/details\/(\d+)/.exec(window.location.hash || '');
		return m ? parseInt(m[1], 10) : 0;
	}
	function closePanel() { if (panel) { panel.remove(); panel = null; document.body.classList.remove('hvacb-lg-open'); } }

	function load(append) {
		var body = panel.querySelector('.hvacb-lgp-body'), id = state.id;
		if (!append) { body.textContent = T.loading; }
		var url = C.root + id + '?view=' + encodeURIComponent(state.view) + '&page=' + state.page;
		fetch(url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce } })
			.then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
			.then(function (d) { if (panel && state.id === id) { draw(d, append); } })
			.catch(function () { if (panel) { body.textContent = T.error; } });
	}

	function draw(d, append) {
		var body = panel.querySelector('.hvacb-lgp-body'), s = d.summary;
		if (!append) {
			body.textContent = '';
			panel.querySelector('.hvacb-lgp-title').textContent = d.name;
			var cards = el('div', 'hvacb-lg-cards');
			[[T.balance, s.has_account ? s.balance : '—'], [T.earnedT, s.earned], [T.spentT, s.spent], [T.waitingT, s.waiting], [T.vouchers, s.vouchers]].forEach(function (c) {
				var card = el('div', 'hvacb-lg-card'); card.appendChild(el('span', '', c[0])); card.appendChild(el('strong', '', c[1])); cards.appendChild(card);
			});
			body.appendChild(cards);
			if (!s.has_account) { body.appendChild(el('p', 'hvacb-lg-note', d.no_email ? T.noemail : T.noacct)); }
			var tabs = el('nav', 'hvacb-lg-tabs');
			[['all', T.all], ['earned', T.earned], ['redeemed', T.redeemed]].forEach(function (t) {
				var a = el('a', t[0] === state.view ? 'is-active' : '', t[1]); a.href = '#';
				a.addEventListener('click', function (e) { e.preventDefault(); state.view = t[0]; state.page = 1; load(false); });
				tabs.appendChild(a);
			});
			body.appendChild(tabs);
			body.appendChild(el('div', 'hvacb-lg-list'));
			var foot = el('div', 'hvacb-lgp-foot'), full = el('a', 'button', T.full); full.href = d.full_url; foot.appendChild(full); body.appendChild(foot);
		}
		var list = body.querySelector('.hvacb-lg-list'), more = body.querySelector('.hvacb-lgp-more');
		if (more) { more.remove(); }
		if (!d.rows.length && !append) { list.appendChild(el('p', '', T.empty)); }
		d.rows.forEach(function (r) {
			var row = el('div', 'hvacb-lg-row hvacb-lg-' + r.tone), when = el('div', 'hvacb-lg-when', r.date), what = el('div', 'hvacb-lg-what'), amt = el('div', 'hvacb-lg-amt', r.benefit);
			when.appendChild(el('small', '', r.time));
			what.appendChild(el('strong', '', r.label));
			if (r.note) { what.appendChild(el('small', '', r.note)); }
			if (r.booking) {
				var b = el('small');
				if (r.url) { var a = el('a', '', r.booking); a.href = r.url; b.appendChild(a); } else { b.textContent = r.booking; }
				what.appendChild(b);
			}
			if (r.balance) { amt.appendChild(el('small', '', T.bal + ' ' + r.balance)); }
			row.appendChild(when); row.appendChild(what); row.appendChild(amt); list.appendChild(row);
		});
		if (d.page < d.pages) {
			var m = el('button', 'button hvacb-lgp-more', T.more); m.type = 'button';
			m.addEventListener('click', function () { state.page += 1; load(true); });
			list.after(m);
		}
	}

	function openPanel() {
		closeP();
		state.id = contactId(); state.view = 'all'; state.page = 1;
		if (!state.id) { return; }
		panel = el('div', 'hvacb-lgp'); panel.setAttribute('role', 'dialog'); panel.setAttribute('aria-modal', 'true');
		var head = el('div', 'hvacb-lgp-head'), title = el('strong', 'hvacb-lgp-title', T.button), x = el('button', 'button', T.close); x.type = 'button';
		x.addEventListener('click', closePanel); head.appendChild(title); head.appendChild(x);
		panel.appendChild(head); panel.appendChild(el('div', 'hvacb-lgp-body'));
		document.body.appendChild(panel); document.body.classList.add('hvacb-lg-open');
		load(false);
	}
	function closeP() { closePanel(); }

	function sync() {
		var id = contactId();
		if (id && !btn) {
			btn = el('button', 'hvacb-lg-fab', T.button); btn.type = 'button'; btn.addEventListener('click', openPanel); document.body.appendChild(btn);
		} else if (!id && btn) { btn.remove(); btn = null; closePanel(); }
		else if (id && panel && state.id !== id) { closePanel(); }
	}
	window.addEventListener('hashchange', sync);
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closePanel(); } });
	sync();
})();
