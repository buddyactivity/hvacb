/*
 * Business admin shell behaviour (loaded with admin-shell.css, business view only):
 * 1. a thin progress bar and a centred "Loading" spinner while moving between admin screens;
 * 2. on screens that render client-side inside #bit-apps-root (Bit CRM), hide the vendor's
 *    "YouTube Video Tutorials" card as soon as it appears.
 *
 * The bar only runs for navigations that really reload the page. Links that change only the #hash
 * (Bit CRM / FluentCart tabs, the screen you are already on), links the app handles itself, mailto:,
 * downloads and cancelled "leave site?" prompts never unload the page, so they must not start it;
 * and a safety timer always ends it.
 */
(function () {
	'use strict';
	var bar = document.createElement('div');
	bar.id = 'hvacb-topbar';
	bar.setAttribute('aria-hidden', 'true');
	document.body.appendChild(bar);

	// The spinner draws itself (its own styles are injected here), so it works even when a cached stylesheet is older than this script.
	// It sits in the middle of the screen: in the installed iPhone/iPad app the top edge is under the status bar and easy to miss.
	var st = document.createElement('style');
	st.textContent = '#hvacb-loading{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:2147483000;display:none;align-items:center;gap:12px;padding:14px 22px;border-radius:14px;background:#fff;color:#1d2327;font:600 16px/1.2 system-ui,-apple-system,sans-serif;box-shadow:0 8px 30px rgba(15,23,42,.38);pointer-events:none}'
		+ '#hvacb-loading.on{display:flex}'
		+ '#hvacb-loading i{display:block;width:26px;height:26px;box-sizing:border-box;border:3px solid rgba(34,113,177,.25);border-top-color:var(--hv-accent,#2271B1);border-radius:50%;animation:hvacb-loading-spin .7s linear infinite}'
		+ '@keyframes hvacb-loading-spin{to{transform:rotate(360deg)}}'
		+ '@media (prefers-reduced-motion:reduce){#hvacb-loading i{animation-duration:1.8s}}';
	document.head.appendChild(st);
	var busyEl = document.createElement('div');
	busyEl.id = 'hvacb-loading';
	busyEl.setAttribute('role', 'status');
	busyEl.innerHTML = '<i></i><span>Loading…</span>';
	document.body.appendChild(busyEl);
	var busyTimer = null, busyGuard = null;
	function busyOn() {
		clearTimeout(busyTimer);
		busyTimer = setTimeout(function () {
			busyEl.classList.add('on');
			var wb = document.getElementById('wpbody');
			if (wb) wb.style.opacity = '.55';
		}, 80);
		clearTimeout(busyGuard);
		busyGuard = setTimeout(busyOff, 20000);
	}
	function busyOff() {
		clearTimeout(busyTimer);
		clearTimeout(busyGuard);
		busyEl.classList.remove('on');
		var wb = document.getElementById('wpbody');
		if (wb) wb.style.opacity = '';
	}

	var guard = null;
	function start() {
		busyOn();
		clearTimeout(guard);
		bar.classList.remove('on', 'done');
		void bar.offsetWidth;
		bar.classList.add('on');
		guard = setTimeout(finish, 10000); // a real page load replaces this page long before; if we are still here, stop
	}
	function finish() {
		clearTimeout(guard);
		if (!bar.classList.contains('on')) return;
		bar.classList.remove('on');
		bar.classList.add('done');
		setTimeout(function () { bar.classList.remove('done'); }, 600);
	}
	function cancel() {
		busyOff();
		clearTimeout(guard);
		bar.classList.remove('on', 'done');
	}

	// same page + same query = only the #hash can change, so the browser will not reload
	function reloads(a) {
		var h = a.getAttribute('href');
		if (!h || /^(#|javascript:|mailto:|tel:)/i.test(h) || a.hasAttribute('download')) return false;
		var u;
		try { u = new URL(a.href, location.href); } catch (err) { return false; }
		if (u.protocol !== 'http:' && u.protocol !== 'https:') return false;
		if (/export|download/i.test(u.href)) return false; // a file download never replaces the page
		if (u.origin === location.origin && u.pathname === location.pathname && u.search === location.search) return false;
		return true;
	}

	// Any link on the screen (the sidebar, the page, the bottom tab bar), not only those inside the page body.
	document.addEventListener('click', function (e) {
		var a = e.target.closest && e.target.closest('a[href]');
		if (!a || a.target || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || !reloads(a)) return;
		start();
		// if the app (or anything else) handled the click itself, the page is not going anywhere
		setTimeout(function () { if (e.defaultPrevented) cancel(); }, 0);
	}, true);

	// a booking row (the whole row opens the booking), a form (service actions, search) and a filter that reloads the list
	document.addEventListener('click', function (e) {
		var tr = e.target.closest && e.target.closest('tr[data-href]');
		if (!tr || e.button !== 0 || e.target.closest('a,button,input,select,textarea,label,summary,.row-actions')) return;
		if (window.getSelection && String(window.getSelection())) return;
		start();
	}, true);
	document.addEventListener('submit', function (e) {
		var f = e.target, s = e.submitter;
		if (!f || (f.target && f.target !== '_self')) return;
		if (s && /export|download/i.test(String(s.value || '') + ' ' + String(s.textContent || ''))) return;
		start();
		setTimeout(function () { if (e.defaultPrevented) cancel(); }, 0);
	}, true);
	document.addEventListener('change', function (e) {
		if (e.target.matches && e.target.matches('select[data-autosubmit]')) start();
	}, true);

	window.addEventListener('pageshow', cancel);   // back/forward cache
	window.addEventListener('pagehide', cancel);
	window.addEventListener('hashchange', finish);

	var root = document.getElementById('bit-apps-root');
	if (!root) return;

	function isYT(n) {
		return !!n.querySelector('a[href*="youtu"],iframe[src*="youtu"]') || /youtube|video\s+tutorial/i.test(n.textContent || '');
	}
	function hideTutorials() {
		// the card style Bit CRM uses: rounded-[14px] with a #E5E3FE border
		var cards = root.querySelectorAll('div.rounded-\\[14px\\]');
		for (var i = 0; i < cards.length; i++) {
			var c = cards[i];
			if (c.classList.contains('hvacb-wl-hide')) continue;
			if (String(c.className).indexOf('E5E3FE') > -1 && c.textContent.length < 4000 && isYT(c)) c.classList.add('hvacb-wl-hide');
		}
		// fallback: any leaf element that names the section
		var all = root.querySelectorAll('h1,h2,h3,h4,h5,h6,p,span,div,strong');
		for (var j = 0; j < all.length; j++) {
			var el = all[j];
			if (el.children.length > 0 || el.closest('.hvacb-wl-hide')) continue;
			if (!/youtube\s+video\s+tutorials?/i.test(el.textContent || '')) continue;
			var node = el.closest('div.rounded-\\[14px\\]');
			if (!node) {
				node = el;
				while (node.parentElement && node.parentElement !== root && !node.querySelector('iframe,img,a[href*="youtu"],video')) node = node.parentElement;
			}
			node.classList.add('hvacb-wl-hide');
		}
	}
	var t = null;
	new MutationObserver(function () {
		if (t) return;
		t = setTimeout(function () { t = null; hideTutorials(); }, 120);
	}).observe(root, { childList: true, subtree: true });
	hideTutorials();
})();


/* 27 Nov 2026: the pinned action bar on the booking page sits exactly on top of the bottom tab bar.
 * The tab bar's real height (it changes with the device and its safe area) is copied into --hvacb-tabbar-h on the page;
 * booking-page.css reads it. With no tab bar the variable is removed and the stylesheet uses its own default. */
(function(){
	var root=document.documentElement;
	function set(){
		var b=document.getElementById("hvacb-tabbar");
		if(!b||window.getComputedStyle(b).display==="none"){root.style.removeProperty("--hvacb-tabbar-h");return;}
		var h=Math.round(b.getBoundingClientRect().height);
		if(h>0){root.style.setProperty("--hvacb-tabbar-h",h+"px");}
	}
	set();
	window.addEventListener("load",set);
	window.addEventListener("resize",set);
	window.addEventListener("orientationchange",set);
	var bar=document.getElementById("hvacb-tabbar");
	if(bar&&window.ResizeObserver){new ResizeObserver(set).observe(bar);}
})();
