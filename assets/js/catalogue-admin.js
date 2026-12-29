/* Booking catalogue: search, filters, live row state and unsaved-changes guard. The form saves without this script. */
(function () {
	'use strict';
	var form = document.getElementById('hvacb-cat-form');
	if (!form) { return; }
	var rows = Array.prototype.slice.call(form.querySelectorAll('.hvacb-cat-row'));
	var bar = document.getElementById('hvacb-cat-toolbar');
	var search = document.getElementById('hvacb-cat-search');
	var cat = document.getElementById('hvacb-cat-category');
	var kind = document.getElementById('hvacb-cat-kind');
	var views = document.getElementById('hvacb-cat-views');
	var countEl = document.getElementById('hvacb-cat-count');
	var none = document.getElementById('hvacb-cat-none');
	var dirtyEl = document.getElementById('hvacb-cat-dirty');
	var filter = 'all';
	var saving = false;

	function snap() {
		var parts = [];
		Array.prototype.forEach.call(form.elements, function (el) {
			if (!el.name || el.name === '_wpnonce' || el.name === 'action' || el.name === '_wp_http_referer') { return; }
			if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) { return; }
			parts.push(el.name + '=' + el.value);
		});
		return parts.join('&');
	}
	var base = snap();

	function isDirty() { return snap() !== base; }

	function info(row) {
		// A yearly plan has no Bookable switch: it counts as its saved value (data-on).
		var box = row.querySelector('[data-role=enabled]');
		var on = box ? box.checked : row.getAttribute('data-on') === '1';
		return {
			all: true,
			on: on,
			off: !on,
			estimate: !!row.querySelector('[data-role=estimate]:checked'),
			attention: on && row.getAttribute('data-issue') === '1',
			draft: row.getAttribute('data-draft') === '1'
		};
	}

	// "Shown in": a chip for each section picked, or the empty words.
	function summarise(box) {
		var names = [];
		Array.prototype.forEach.call(box.querySelectorAll('input:checked'), function (i) {
			names.push(i.getAttribute('data-label'));
		});
		var text = box.querySelector('.hvacb-multi-text');
		while (text.firstChild) { text.removeChild(text.firstChild); }
		if (!names.length) {
			text.textContent = box.getAttribute('data-empty');
		} else {
			var all = Array.prototype.slice.call(box.querySelectorAll('input[type=checkbox]'));
			names.forEach(function (n) {
				var tone = 0;
				all.forEach(function (c, ci) { if (c.getAttribute('data-label') === n) { tone = ci % 4; } });
				var chip = document.createElement('span');
				chip.className = 'hvacb-multi-chip hvacb-tone-' + tone;
				chip.textContent = n;
				text.appendChild(chip);
			});
		}
		text.classList.toggle('is-empty', !names.length);
		text.classList.toggle('has-chips', !!names.length);
	}

	function apply() {
		var term = search ? search.value.trim().toLowerCase() : '';
		var slug = cat ? cat.value : '';
		var k = kind ? kind.value : '';
		var counts = { all: 0, on: 0, off: 0, estimate: 0, attention: 0, draft: 0 };
		var shown = 0;
		rows.forEach(function (row) {
			var s = info(row);
			row.classList.toggle('is-on', s.on);
			Object.keys(counts).forEach(function (key) { if (s[key]) { counts[key]++; } });
			var okText = !term || (row.getAttribute('data-name') || '').indexOf(term) !== -1;
			var okCat = !slug || (row.getAttribute('data-cats') || '').indexOf(' ' + slug + ' ') !== -1;
			var okKind = !k || row.getAttribute('data-kind') === k;
			var okView = !!s[filter];
			var show = okText && okCat && okKind && okView;
			row.hidden = !show;
			if (show) { shown++; }
		});
		if (views) {
			Array.prototype.forEach.call(views.querySelectorAll('[data-count]'), function (el) {
				el.textContent = counts[el.getAttribute('data-count')];
			});
		}
		if (countEl) { countEl.textContent = countEl.getAttribute('data-template').replace('%1$d', shown).replace('%2$d', rows.length); }
		if (none) { none.hidden = shown !== 0; }
	}

	function refreshDirty() {
		var d = isDirty();
		if (dirtyEl) {
			dirtyEl.classList.toggle('is-dirty', d);
			dirtyEl.textContent = dirtyEl.getAttribute(d ? 'data-dirty' : 'data-clean');
		}
		return d;
	}

	if (bar) { bar.hidden = false; }
	if (views) {
		views.hidden = false;
		views.addEventListener('click', function (e) {
			var btn = e.target.closest('button[data-view]');
			if (!btn) { return; }
			filter = btn.getAttribute('data-view');
			Array.prototype.forEach.call(views.querySelectorAll('button[data-view]'), function (b) {
				b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
			});
			apply();
		});
	}
	if (search) {
		search.addEventListener('input', apply);
		search.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); }
			if (e.key === 'Escape') { search.value = ''; apply(); }
		});
	}
	if (cat) { cat.addEventListener('change', apply); }
	if (kind) { kind.addEventListener('change', apply); }

	form.addEventListener('change', function (e) {
		var box = e.target.closest ? e.target.closest('.hvacb-multi') : null;
		if (box) { summarise(box); }
		refreshDirty();
		apply();
	});
	form.addEventListener('input', refreshDirty);
	// Close an open "Shown in" list when clicking anywhere outside it, or pressing Escape.
	document.addEventListener('click', function (e) {
		Array.prototype.forEach.call(form.querySelectorAll('.hvacb-multi[open]'), function (d) {
			if (!d.contains(e.target)) { d.open = false; }
		});
	});
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape') { return; }
		Array.prototype.forEach.call(form.querySelectorAll('.hvacb-multi[open]'), function (d) { d.open = false; });
	});
	form.addEventListener('submit', function () { saving = true; });
	window.addEventListener('beforeunload', function (e) {
		if (!saving && isDirty()) { e.preventDefault(); e.returnValue = ''; }
	});

	// A browser can restore old form values on reload; make the summaries and the indicator match what is shown.
	Array.prototype.forEach.call(form.querySelectorAll('.hvacb-multi'), summarise);
	base = snap();
	refreshDirty();
	apply();
})();
