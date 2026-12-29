/*
 * Business admin sidebar: make moving between screens feel immediate.
 *
 * A click on a main menu item goes to its first tab, and a click on a tab goes to that tab (every screen is still
 * a normal page load). Only the section you are in is open. So that the sidebar does not sit still while the next
 * screen loads, a click that will load a new screen straight away:
 * - opens the section you clicked and closes the one you were in,
 * - marks the tab you clicked (the first tab, for a main menu item),
 * - and softly dims the content until the new screen arrives.
 * The new screen then draws the same state from the server. A section that is not open keeps WordPress's hover
 * flyout. Phones, narrow windows and the folded sidebar keep WordPress's own behaviour.
 */
(function () {
	'use strict';
	var PREFIX = 'menu-hvacb-sec-';
	var menu = document.getElementById('adminmenu');
	if (!menu) return;

	// the desktop sidebar only: the folded and phone sidebars are WordPress's own
	function inline() {
		return window.innerWidth > 960 && !document.body.classList.contains('folded');
	}
	// same page + same query = only the #hash can change, so nothing reloads
	function reloads(a) {
		var h = a.getAttribute('href');
		if (!h || /^(#|javascript:|mailto:|tel:)/i.test(h) || a.hasAttribute('download')) return false;
		var u;
		try { u = new URL(a.href, location.href); } catch (err) { return false; }
		if (u.protocol !== 'http:' && u.protocol !== 'https:') return false;
		return !(u.origin === location.origin && u.pathname === location.pathname && u.search === location.search);
	}
	function sectionOf(a) {
		var li = a.closest('li.menu-top');
		return (li && li.parentNode === menu && li.id.indexOf(PREFIX) === 0) ? li : null;
	}
	function openSection(li) {
		menu.querySelectorAll('li.menu-top[id^="' + PREFIX + '"]').forEach(function (o) {
			if (o === li) return;
			o.classList.remove('wp-has-current-submenu', 'wp-menu-open', 'hvacb-active', 'hvacb-switching');
			o.classList.add('wp-not-current-submenu');
		});
		if (!li.classList.contains('hvacb-active') && !li.classList.contains('wp-has-current-submenu')) {
			li.classList.remove('wp-not-current-submenu');
			li.classList.add('hvacb-active', 'hvacb-switching');
		}
	}
	function markTab(li, tab) {
		if (!tab) return;
		li.querySelectorAll('.wp-submenu li.current').forEach(function (t) { t.classList.remove('current'); });
		li.querySelectorAll('.wp-submenu a.current').forEach(function (t) { t.classList.remove('current'); });
		tab.classList.add('current');
		var link = tab.querySelector('a');
		if (link) link.classList.add('current');
	}

	menu.addEventListener('click', function (e) {
		if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || !inline()) return;
		var a = e.target.closest ? e.target.closest('a') : null;
		if (!a || a.target || !reloads(a)) return;
		var li = sectionOf(a);
		if (!li) return;
		var tab = a.closest('.wp-submenu li');
		if (!tab && a.classList.contains('menu-top')) tab = li.querySelector('.wp-submenu li:not(.wp-submenu-head)'); // a main menu item opens its first tab
		openSection(li);
		markTab(li, tab);
		document.body.classList.add('hvacb-nav-pending');
	});

	// back/forward can bring this page back as it was left: draw it fresh
	window.addEventListener('pageshow', function (e) {
		document.body.classList.remove('hvacb-nav-pending');
		if (e.persisted) window.location.reload();
	});
})();

/* Esc closes an open hover flyout (keyboard and mouse users alike) and hands focus back to the page. */
(function () {
	'use strict';
	var menu = document.getElementById('adminmenu');
	if (!menu) return;
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape' || !menu.contains(document.activeElement) && !menu.querySelector('li.opensub')) return;
		menu.querySelectorAll('li.opensub').forEach(function (li) { li.classList.remove('opensub'); });
		if (menu.contains(document.activeElement) && document.activeElement.blur) document.activeElement.blur();
	});
})();

/*
 * A hover flyout must stay inside the window. WordPress shifts a flyout up with a negative top margin, but the business
 * sidebar fixes that margin at 0, so a long flyout near the bottom of the sidebar (Settings) ran off the screen.
 * When a flyout opens, measure it and lift it just enough to end above the bottom edge (with room for the browser's
 * address bubble); if it is taller than the window, cap its height and let it scroll. The lift uses the CSS translate
 * property, never top, because WordPress hides a closed flyout by moving it off-screen with top. It is cleared the moment
 * the flyout closes. Desktop flyouts only: the open section, phones and the folded sidebar are untouched.
 */
(function () {
	'use strict';
	var menu = document.getElementById('adminmenu');
	if (!menu || !window.MutationObserver) return;
	var TOP_GAP = 8, BOTTOM_GAP = 44;
	function reset(sub) {
		if (!sub) return;
		sub.style.translate = '';
		sub.style.maxHeight = '';
		sub.style.overflowY = '';
	}
	function fit(li) {
		var sub = li.querySelector(':scope > .wp-submenu');
		if (!sub) return;
		reset(sub);
		if (li.classList.contains('wp-has-current-submenu') || li.classList.contains('hvacb-active')) return;
		if (window.innerWidth <= 960 || document.body.classList.contains('folded')) return;
		var vh = window.innerHeight;
		var r = sub.getBoundingClientRect();
		if (!r.height) return;
		var room = vh - TOP_GAP - BOTTOM_GAP;
		if (r.height > room) {
			sub.style.maxHeight = room + 'px';
			sub.style.overflowY = 'auto';
			r = sub.getBoundingClientRect();
		}
		var over = r.bottom - (vh - BOTTOM_GAP);
		if (over > 0) {
			var lift = Math.min(over, Math.max(0, r.top - TOP_GAP)); // never lift it above the top of the window
			sub.style.translate = '0 -' + lift + 'px';
		}
	}
	new MutationObserver(function (list) {
		list.forEach(function (m) {
			var li = m.target;
			if (li.nodeType !== 1 || !li.classList.contains('menu-top')) return;
			if (li.classList.contains('opensub')) fit(li);
			else reset(li.querySelector(':scope > .wp-submenu'));
		});
	}).observe(menu, { attributes: true, attributeFilter: ['class'], subtree: true });
})();
