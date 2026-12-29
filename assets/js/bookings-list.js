/* All Bookings list: bulk bar, row click, filters, popovers, the phone filter sheet. Runs on the list screen only. */
(function () {
	'use strict';
	var card = document.querySelector('.hvacb-bl');
	if (!card) return;

	var form = document.getElementById('hvacb-bulk-form');
	var filters = document.getElementById('hvacb-filters-form');
	var phone = window.matchMedia('(max-width:782px)');
	var cards = window.matchMedia('(max-width:1320px)');
	var tablet = window.matchMedia('(min-width:783px) and (max-width:1320px)');

	// Bulk bar: shows only while something is ticked.
	if (form) {
		var bar = form.querySelector('.hvacb-bl-bulk');
		var label = form.querySelector('.hvacb-bl-bulk-count');
		var sync = function () {
			var n = form.querySelectorAll('tbody input[name="ids[]"]:checked').length;
			bar.hidden = n === 0;
			label.textContent = n + ' selected';
		};
		form.addEventListener('change', function (e) {
			if (e.target.matches('thead input[type=checkbox]')) {
				form.querySelectorAll('tbody input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; });
			}
			sync();
		});
	}

	// Confirm before anything that asks (bulk confirm, cancel, decline, no-show).
	card.addEventListener('click', function (e) {
		var el = e.target.closest('[data-confirm]');
		if (el && !window.confirm(el.getAttribute('data-confirm'))) e.preventDefault();
	});

	// The whole row opens the booking, unless the click was on something interactive or text is selected.
	card.addEventListener('click', function (e) {
		var tr = e.target.closest('tbody tr[data-href]');
		if (!tr || e.target.closest('a,button,input,select,label,summary,details,.row-actions')) return;
		if (window.getSelection && String(window.getSelection())) return;
		window.location.href = tr.getAttribute('data-href');
	});

	// Filters: on a computer the selects marked data-autosubmit apply at once; the date and More filters panels have
	// Apply. In the phone sheet nothing applies until Apply filters.
	document.addEventListener('change', function (e) {
		if (filters && !phone.matches && e.target.matches('select[data-autosubmit]')) filters.submit();
	});

	// Search placeholder: the long one does not fit on a phone.
	var search = filters && filters.querySelector('.hvacb-bl-search');
	if (search) {
		var full = search.getAttribute('placeholder');
		var short = search.getAttribute('data-short');
		var setHint = function () { search.setAttribute('placeholder', phone.matches && short ? short : full); };
		setHint();
		if (phone.addEventListener) phone.addEventListener('change', setHint);
	}

	// Phone filter sheet: one Filters button opens every filter in a bottom sheet.
	var sheet = document.getElementById('hvacb-bl-sheet');
	var scrim = filters && filters.querySelector('.hvacb-bl-scrim');
	var fbtn = filters && filters.querySelector('.hvacb-bl-fbtn');
	function setSheet(open) {
		if (!sheet || !scrim || !fbtn) return;
		sheet.classList.toggle('is-open', open);
		scrim.hidden = !open;
		fbtn.setAttribute('aria-expanded', open ? 'true' : 'false');
		document.documentElement.classList.toggle('hvacb-sheet-open', open);
		// The date and More filters sections are always open inside the sheet.
		if (open) sheet.querySelectorAll('details.hvacb-bl-panel').forEach(function (d) { d.open = true; });
	}
	if (fbtn) fbtn.addEventListener('click', function (e) { e.stopPropagation(); setSheet(!sheet.classList.contains('is-open')); });
	if (scrim) scrim.addEventListener('click', function () { setSheet(false); });
	if (sheet) {
		var x = sheet.querySelector('.hvacb-bl-sheet-x');
		if (x) x.addEventListener('click', function () { setSheet(false); });
	}
	if (phone.addEventListener) phone.addEventListener('change', function () { if (!phone.matches) setSheet(false); });

	// Popovers (services, row menu, assign) and panels: one open at a time, closed by a click elsewhere or Escape.
	var openers = 'details.hvacb-bl-pop-wrap, details.hvacb-bl-more, details.hvacb-bl-panel';
	function inline(d) {
		// the services list opens inside the card on phones and tablets; the filter sections sit open in the phone sheet
		return (d.matches('.hvacb-bl-items') && cards.matches) || (d.matches('.hvacb-bl-panel') && phone.matches);
	}
	function place(details) {
		var pop = details.querySelector('.hvacb-bl-pop, .hvacb-bl-panel-body');
		var sum = details.querySelector('summary');
		if (!pop || !sum) return;
		var r = sum.getBoundingClientRect();
		pop.style.visibility = 'hidden';
		pop.style.left = '0px';
		pop.style.top = '0px';
		var w = pop.offsetWidth, h = pop.offsetHeight, gap = 6;
		var left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8));
		var below = r.bottom + gap, above = r.top - gap - h;
		var top = below + h <= window.innerHeight - 8 || above < 8 ? below : above; // open upward near the bottom edge
		pop.style.left = left + 'px';
		pop.style.top = Math.max(8, top) + 'px';
		pop.style.visibility = '';
	}
	card.addEventListener('toggle', function (e) {
		var d = e.target;
		if (!d.matches || !d.matches(openers) || !d.open || inline(d)) return;
		card.querySelectorAll(openers).forEach(function (o) { if (o !== d && !o.contains(d) && !d.contains(o) && !inline(o)) o.open = false; });
		if (d.matches('.hvacb-bl-pop-wrap') || (d.matches('.hvacb-bl-panel') && tablet.matches)) place(d);
	}, true);
	document.addEventListener('click', function (e) {
		card.querySelectorAll(openers).forEach(function (o) { if (o.open && !o.contains(e.target) && !inline(o)) o.open = false; });
	});
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape') return;
		setSheet(false);
		card.querySelectorAll(openers).forEach(function (o) { if (!inline(o)) o.open = false; });
	});
	window.addEventListener('scroll', function () {
		card.querySelectorAll('details.hvacb-bl-pop-wrap[open], details.hvacb-bl-panel[open]').forEach(function (o) { if (!inline(o) && (!o.matches('.hvacb-bl-panel') || tablet.matches)) o.open = false; });
	}, { passive: true });

	// Sticky table header sits just below the admin bar.
	var wpbar = document.getElementById('wpadminbar');
	document.documentElement.style.setProperty('--hvacb-sticky', (wpbar ? wpbar.offsetHeight : 0) + 'px');
})();
