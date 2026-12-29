/*
 * Service Plans screens. Progressive enhancement only: every field is a real input inside a real form, so the
 * screen still saves without this file. It adds: fields that appear only when they apply, a searchable picker
 * with chips, the status switch, an unsaved-changes guard, a live summary and the schedule preview (which asks
 * the server, so the preview always comes from the same engine that creates the visits).
 */
(function () {
	'use strict';

	var cfg = window.hvacbPlans || { i18n: {} };
	var t = cfg.i18n || {};

	function all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

	// Confirm before a destructive button (list and editor).
	document.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('[data-confirm]') : null;
		if (b && !window.confirm(b.getAttribute('data-confirm'))) { e.preventDefault(); }
	});

	var form = document.getElementById('hvacb-plan-form');
	if (!form) { return; }

	// ---- reading the form ----
	function val(name) {
		var el = form.elements[name];
		if (!el) { return ''; }
		if (!el.tagName) { return el.value; } // a group of radios
		if (el.type === 'checkbox') { return el.checked ? '1' : '0'; }
		return el.value;
	}
	function checkedLabels(name) {
		return all('input[name="' + name + '"]:checked', form).map(function (i) { return i.getAttribute('data-label') || ''; }).filter(Boolean);
	}

	// ---- fields that appear only when they apply: data-when="name=a,b" or "name!=a" ----
	function applyWhen() {
		all('[data-when]').forEach(function (el) {
			var rule = el.getAttribute('data-when');
			var neg = rule.indexOf('!=') > -1;
			var parts = rule.split(neg ? '!=' : '=');
			var allowed = (parts[1] || '').split(',');
			var hit = allowed.indexOf(val(parts[0])) > -1;
			el.hidden = neg ? hit : !hit;
		});
	}

	// ---- searchable pickers with chips ----
	function initPicker(box) {
		var chips = box.querySelector('[data-chips]');
		var find = box.querySelector('[data-find]');
		var none = box.querySelector('[data-none]');
		var boxes = all('input[type=checkbox]', box);
		function renderChips() {
			while (chips.firstChild) { chips.removeChild(chips.firstChild); }
			var on = boxes.filter(function (b) { return b.checked; });
			if (!on.length) {
				var s = document.createElement('span');
				s.className = 'hvacb-chips-empty';
				s.textContent = box.getAttribute('data-empty') || '';
				chips.appendChild(s);
			}
			on.forEach(function (b) {
				var c = document.createElement('span');
				c.className = 'hvacb-chip';
				c.appendChild(document.createTextNode(b.getAttribute('data-label')));
				var x = document.createElement('button');
				x.type = 'button';
				x.textContent = '×';
				x.setAttribute('aria-label', (t.remove || 'Remove') + ' ' + b.getAttribute('data-label'));
				x.addEventListener('click', function () { b.checked = false; b.dispatchEvent(new Event('change', { bubbles: true })); });
				c.appendChild(x);
				chips.appendChild(c);
			});
		}
		function filter() {
			var q = (find ? find.value : '').trim().toLowerCase();
			var shown = 0;
			boxes.forEach(function (b) {
				var row = b.closest('label');
				var hit = !q || (b.getAttribute('data-label') || '').toLowerCase().indexOf(q) > -1;
				row.hidden = !hit;
				if (hit) { shown++; }
			});
			if (none) { none.hidden = shown > 0; }
		}
		box.addEventListener('change', renderChips);
		if (find) {
			find.addEventListener('input', filter);
			find.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
		}
		renderChips();
	}
	all('[data-picker]').forEach(initPicker);

	// ---- status switch (rail) ----
	var sw = document.getElementById('hvacb-status-switch');
	var activeBox = document.getElementById('hvacb-active');
	var stateText = document.getElementById('hvacb-status-text');
	var stateHelp = document.getElementById('hvacb-status-help');
	var pill = document.getElementById('hvacb-status-pill');
	function paintStatus() {
		var on = !!(activeBox && activeBox.checked);
		if (sw) { sw.setAttribute('aria-checked', on ? 'true' : 'false'); }
		if (stateText) { stateText.textContent = on ? t.on : t.off; }
		if (stateHelp) { stateHelp.textContent = on ? t.onHelp : t.offHelp; }
		if (pill) {
			pill.textContent = on ? t.on : t.off;
			pill.className = 'hvacb-badge ' + (on ? 'hvacb-badge--success' : 'hvacb-badge--muted');
		}
	}
	if (sw && activeBox) {
		sw.addEventListener('click', function () { activeBox.checked = !activeBox.checked; paintStatus(); markDirty(); });
	}

	// ---- unsaved changes ----
	var dirty = false;
	var dirtyEl = document.getElementById('hvacb-dirty');
	function markDirty() {
		dirty = true;
		if (dirtyEl) { dirtyEl.textContent = t.unsaved; dirtyEl.className = 'hvacb-dirty is-dirty'; }
	}
	form.addEventListener('submit', function () { dirty = false; });
	window.addEventListener('beforeunload', function (e) {
		if (dirty) { e.preventDefault(); e.returnValue = ''; }
	});

	// ---- inline checks and the live summary ----
	function setText(id, text) { var el = document.getElementById(id); if (el) { el.textContent = text; } }
	function validityText() {
		var mode = val('validity_mode');
		var n = parseInt(val('validity_value'), 10) || 0;
		if (mode === 'none' || n < 1) { return t.noEnd; }
		return n + ' ' + (mode === 'days' ? t.days : t.months);
	}
	function summarize() {
		var name = val('name').trim();
		setText('hvacb-sum-name', name || t.untitled);
		setText('hvacb-crumb-name', name || t.untitled);
		var unit = val('unit_label').trim() || t.units;
		setText('hvacb-sum-gives', (parseInt(val('quantity'), 10) || 1) + ' ' + unit + ', ' + t.valid + ' ' + validityText());
		var bought = checkedLabels('grant_services[]');
		setText('hvacb-sum-bought', bought.length ? bought.join(', ') : t.byHand);
		var used = val('use_scope') === 'all' ? t.usedAll : t.usedSome;
		setText('hvacb-sum-used', used + ', ' + (val('cover_mode') === 'percent' ? (parseInt(val('cover_value'), 10) || 100) + '% ' + t.ofPrice : t.fullPrice));
		var m = val('visits[mode]');
		var vt = t.onDemand;
		if (m !== 'on_demand') {
			var ty = val('visits[type]');
			vt = ty === 'every' ? t.every.replace('%d', parseInt(val('visits[every_months]'), 10) || 1) : (ty === 'offsets' ? t.atMonths + ' ' + val('visits[offsets]') : t.spread);
		}
		setText('hvacb-sum-visits', vt);

		// inline messages
		var noGrant = document.getElementById('hvacb-no-grant');
		if (noGrant) { noGrant.hidden = bought.length > 0; }
		var tooMany = document.getElementById('hvacb-count-warn');
		if (tooMany) {
			var c = parseInt(val('visits[count]'), 10) || 0;
			tooMany.hidden = !(m !== 'on_demand' && c > (parseInt(val('quantity'), 10) || 1));
		}
	}

	// ---- schedule preview: asks the server so it matches what customers get ----
	var previewBox = document.getElementById('hvacb-preview-list');
	var endsEl = document.getElementById('hvacb-ends');
	var timer = null;
	var seq = 0;
	function clear(el) { while (el.firstChild) { el.removeChild(el.firstChild); } }
	function line(tag, cls, text) { var el = document.createElement(tag); if (cls) { el.className = cls; } el.textContent = text; return el; }
	function paintPreview(d) {
		if (endsEl) { endsEl.textContent = d.ends ? t.endsOn.replace('%s', d.ends) : t.neverEnds; }
		if (!previewBox) { return; }
		clear(previewBox);
		var sched = d.scheduled;
		var wrap = document.getElementById('hvacb-preview');
		if (wrap) { wrap.hidden = !sched; }
		if (!sched) { return; }
		var ol = document.createElement('ol');
		d.rows.forEach(function (r) {
			var li = document.createElement('li');
			li.appendChild(line('span', 'n', String(r.seq)));
			var body = document.createElement('span');
			body.appendChild(line('strong', '', t.due + ' ' + r.due));
			body.appendChild(line('span', 'sub', t.remindFrom + ' ' + r.remind + ' · ' + t.overdueAfter + ' ' + r.overdue));
			if (r.warn === 'on_end') { body.appendChild(line('span', 'hvacb-field-err', t.warnOnEnd)); }
			if (r.warn === 'window') { body.appendChild(line('span', 'hvacb-field-err', t.warnWindow)); }
			li.appendChild(body);
			ol.appendChild(li);
		});
		previewBox.appendChild(ol);
		if (!d.rows.length) { previewBox.appendChild(line('p', 'hvacb-field-err', t.noDates)); }
		if (d.dropped > 0) { previewBox.appendChild(line('p', 'hvacb-field-err', t.dropped.replace('%d', d.dropped))); }
	}
	function requestPreview() {
		if (!cfg.ajax) { return; }
		var mine = ++seq;
		var data = new FormData(form);
		data.set('action', cfg.action || 'hvacb_plan_preview');
		data.set('_wpnonce', cfg.nonce);
		fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: data })
			.then(function (r) { return r.json(); })
			.then(function (j) { if (mine === seq && j && j.success) { paintPreview(j.data); } })
			.catch(function () {});
	}
	function later() { clearTimeout(timer); timer = setTimeout(requestPreview, 350); }

	function onChange(e) {
		applyWhen();
		summarize();
		// Any input or change counts, including the change a removed chip fires from script.
		if (e) { markDirty(); }
		later();
	}
	form.addEventListener('input', onChange);
	form.addEventListener('change', onChange);

	applyWhen();
	summarize();
	paintStatus();
	requestPreview();
})();
