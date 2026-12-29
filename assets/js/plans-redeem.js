/*
 * Plan editor: "Limits and quiet times". Progressive enhancement only: every field is a real input in the plan form,
 * so the card saves without this file. It adds: showing only the time rows in use, quick-fill buttons, and a live
 * one-line summary (under the times and in the side rail).
 */
(function () {
	'use strict';

	var form = document.getElementById('hvacb-plan-form');
	var box = document.getElementById('limits');
	if (!form || !box) { return; }
	var cfg = window.hvacbRedeem || {};
	var t = cfg.i18n || {};
	var names = cfg.days || {};

	function all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
	function val(name) {
		var el = form.elements[name];
		return el ? el.value : '';
	}
	function setText(el, text) { if (el) { el.textContent = text; } }
	function fire(el) { el.dispatchEvent(new Event('change', { bubbles: true })); }

	var wins = all('[data-win]', box);
	var addBtn = box.querySelector('[data-win-add]');
	var note = box.querySelector('[data-win-note]');

	function daysOf(w) {
		return all('input[type=checkbox]:checked', w).map(function (c) { return parseInt(c.value, 10); }).sort(function (a, b) { return a - b; });
	}
	function timesOf(w) {
		var f = w.querySelector('input[name$="[from]"]');
		var o = w.querySelector('input[name$="[to]"]');
		return { from: f ? f.value : '', to: o ? o.value : '' };
	}
	function isFilled(w) { return daysOf(w).length > 0; }

	// Show the rows that are in use, plus the first; "Add another time" opens the next.
	function sync() {
		var shown = 0;
		wins.forEach(function (w, i) {
			var show = i === 0 || isFilled(w) || w.getAttribute('data-open') === '1';
			w.hidden = !show;
			if (show) { shown++; }
		});
		if (addBtn) { addBtn.hidden = shown >= wins.length; }
	}

	// "Mon-Fri", "Sat, Sun": runs of three or more days are joined, like the server does.
	function daysText(list) {
		var out = [];
		var i = 0;
		while (i < list.length) {
			var j = i;
			while (j + 1 < list.length && list[j + 1] === list[j] + 1) { j++; }
			if (j - i >= 2) { out.push(names[list[i]] + '–' + names[list[j]]); }
			else { for (var k = i; k <= j; k++) { out.push(names[list[k]]); } }
			i = j + 1;
		}
		return out.join(', ');
	}
	function windowTexts() {
		var out = [];
		wins.forEach(function (w) {
			var d = daysOf(w);
			if (!d.length) { return; }
			var tm = timesOf(w);
			var s = daysText(d);
			if (tm.from || tm.to) { s += ', ' + (tm.from || '00:00') + ' ' + (t.to || 'to') + ' ' + (tm.to || '23:59'); }
			out.push(s);
		});
		return out;
	}

	function summary() {
		var parts = [];
		var basis = val('redeem[basis]');
		var maxUnits = parseInt(val('redeem[max_units]'), 10) || 0;
		var uses = parseInt(val('redeem[period_uses]'), 10) || 0;
		var days = parseInt(val('redeem[period_days]'), 10) || 1;
		if (basis === 'booking') { parts.push(t.basisBooking); }
		else if (basis === 'line') { parts.push(t.basisLine); }
		if (basis !== 'booking' && maxUnits > 0) { parts.push((t.maxPer || '').replace('%n', maxUnits)); }
		if (uses > 0) {
			parts.push((days === 1 ? (t.periodDay || '') : (t.periodDays || '')).replace('%n', uses).replace('%d', days));
		}
		var limited = val('redeem[when]') === 'limited';
		var wt = limited ? windowTexts() : [];
		if (wt.length) { parts.push(wt.join('; ')); }
		return { text: parts.length ? parts.join(' · ') : (t.none || ''), windows: wt, limited: limited };
	}

	function paint() {
		var s = summary();
		setText(document.getElementById('hvacb-sum-limits'), s.text);
		if (note) {
			var bad = s.limited && !s.windows.length;
			note.className = 'hvacb-help' + (bad ? ' hvacb-field-err' : '');
			setText(note, bad ? (t.noDays || '') : (s.windows.length ? (t.only || 'Only') + ' ' + s.windows.join('; ') : ''));
		}
	}

	function clearWin(w) {
		all('input[type=checkbox]', w).forEach(function (c) { c.checked = false; });
		all('input[type=time]', w).forEach(function (c) { c.value = ''; });
		w.setAttribute('data-open', '0');
	}

	box.addEventListener('click', function (e) {
		var el = e.target.closest ? e.target.closest('button') : null;
		if (!el) { return; }
		if (el.hasAttribute('data-win-clear')) {
			clearWin(el.closest('[data-win]'));
			sync(); paint(); fire(form);
		} else if (el.hasAttribute('data-win-add')) {
			for (var i = 0; i < wins.length; i++) {
				if (wins[i].hidden) {
					wins[i].setAttribute('data-open', '1');
					sync();
					var first = wins[i].querySelector('input');
					if (first) { first.focus(); }
					break;
				}
			}
		} else if (el.hasAttribute('data-preset-clear')) {
			wins.forEach(clearWin);
			sync(); paint(); fire(form);
		} else if (el.hasAttribute('data-preset')) {
			// Into the first empty time, else the last one.
			var target = null;
			wins.forEach(function (w) { if (!target && !isFilled(w)) { target = w; } });
			target = target || wins[wins.length - 1];
			clearWin(target);
			var want = (el.getAttribute('data-days') || '').split(',');
			all('input[type=checkbox]', target).forEach(function (c) { c.checked = want.indexOf(c.value) > -1; });
			var f = target.querySelector('input[name$="[from]"]');
			var o = target.querySelector('input[name$="[to]"]');
			if (f) { f.value = el.getAttribute('data-from') || ''; }
			if (o) { o.value = el.getAttribute('data-to') || ''; }
			target.setAttribute('data-open', '1');
			var radio = form.querySelector('input[name="redeem[when]"][value="limited"]');
			if (radio && !radio.checked) { radio.checked = true; }
			sync(); paint(); fire(form);
		}
	});

	box.addEventListener('input', function () { sync(); paint(); });
	box.addEventListener('change', function () { sync(); paint(); });
	form.addEventListener('change', paint);

	sync();
	paint();
})();
