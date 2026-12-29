/*
 * Customer engagement screens: collapsible email categories, search, and a preview/detail swap
 * that does not reload the page. Everything here is progressive: with JavaScript off, every link
 * and form still works as a normal page load.
 *
 * Nothing here sends, saves or changes a setting. Forms inside a swapped panel are the server's own
 * forms, with their own nonces, and they still post normally.
 */
(function () {
	'use strict';
	var root = document.querySelector('.hvacb-eng');
	if (!root) { return; }
	root.classList.add('hve-js');

	var live = document.createElement('div');
	live.setAttribute('role', 'status');
	live.setAttribute('aria-live', 'polite');
	live.style.cssText = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)';
	root.appendChild(live);

	/* ---- collapsible categories ---- */
	root.addEventListener('click', function (e) {
		var head = e.target.closest('.hve-cat__head');
		if (!head || !root.contains(head)) { return; }
		var cat = head.closest('.hve-cat');
		var open = !cat.classList.contains('is-open');
		cat.classList.toggle('is-open', open);
		head.setAttribute('aria-expanded', open ? 'true' : 'false');
	});

	/* ---- the "what does ticking mean" popover ---- */
	root.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-hve-tip]');
		if (!btn) { return; }
		var tip = document.getElementById(btn.getAttribute('data-hve-tip'));
		if (!tip) { return; }
		var show = tip.hasAttribute('hidden');
		if (show) { tip.removeAttribute('hidden'); } else { tip.setAttribute('hidden', ''); }
		btn.setAttribute('aria-expanded', show ? 'true' : 'false');
	});

	/* ---- search ---- */
	var search = root.querySelector('[data-hve-search]');
	if (search) {
		var remembered = null;
		var cats = [].slice.call(root.querySelectorAll('.hve-cat'));
		var none = root.querySelector('.hve-nomatch');
		search.addEventListener('input', function () {
			var q = search.value.trim().toLowerCase();
			if (q && remembered === null) {
				remembered = cats.map(function (c) { return c.classList.contains('is-open'); });
			}
			var any = false;
			cats.forEach(function (c, i) {
				var hits = 0;
				[].forEach.call(c.querySelectorAll('.hve-row'), function (r) {
					var ok = !q || (r.getAttribute('data-name') || '').indexOf(q) > -1;
					r.hidden = !ok;
					if (ok) { hits++; }
				});
				c.hidden = q !== '' && hits === 0;
				var open = q ? hits > 0 : (remembered ? remembered[i] : c.classList.contains('is-open'));
				c.classList.toggle('is-open', open);
				var h = c.querySelector('.hve-cat__head');
				if (h) { h.setAttribute('aria-expanded', open ? 'true' : 'false'); }
				if (hits) { any = true; }
			});
			if (!q) { remembered = null; }
			if (none) { none.hidden = any || !q; }
		});
	}

	/* ---- swap the detail panel without a reload ---- */
	function mark(href) {
		var a = root.querySelectorAll('a.hve-row, .hve-camprow a.hve-camprow__name');
		[].forEach.call(a, function (el) {
			var on = el.href === href;
			if (el.classList.contains('hve-row')) {
				if (on) { el.setAttribute('aria-current', 'page'); var c = el.closest('.hve-cat'); if (c) { c.classList.add('is-open'); } }
				else { el.removeAttribute('aria-current'); }
			} else {
				var row = el.closest('.hve-camprow');
				if (row) { row.classList.toggle('is-cur', on); }
				if (on) { el.setAttribute('aria-current', 'page'); } else { el.removeAttribute('aria-current'); }
			}
		});
	}

	function swap(href, push) {
		var region = root.querySelector('[data-hve-region]');
		if (!region) { window.location.href = href; return; }
		region.style.opacity = '.6';
		fetch(href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'hve' } })
			.then(function (r) { if (!r.ok) { throw new Error('http'); } return r.text(); })
			.then(function (html) {
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var fresh = doc.querySelector('[data-hve-region]');
				if (!fresh) { throw new Error('region'); }
				var node = document.importNode(fresh, true);
				region.replaceWith(node);
				mark(href);
				if (push) { window.history.pushState({ hve: 1 }, '', href); }
				var h = node.querySelector('[data-hve-focus]');
				if (h) {
					h.setAttribute('tabindex', '-1');
					h.focus({ preventScroll: true });
					live.textContent = h.textContent;
				}
			})
			.catch(function () { window.location.href = href; });
	}

	root.addEventListener('click', function (e) {
		var a = e.target.closest('a[data-hve-swap]');
		if (!a || !root.contains(a)) { return; }
		if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
		if (a.origin !== window.location.origin) { return; }
		e.preventDefault();
		swap(a.href, true);
	});

	window.addEventListener('popstate', function (e) {
		if (e.state && e.state.hve) { swap(window.location.href, false); }
	});
	window.history.replaceState({ hve: 1 }, '', window.location.href);
}());
