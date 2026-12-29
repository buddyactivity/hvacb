/*
 * Customer plans: fold each row's detail panel behind its Manage button. Without this script every panel
 * stays open, so nothing is lost. With a single result (for example after "Open plan" from Visits due)
 * the panel starts open.
 */
(function () {
	'use strict';
	var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-detail]'));
	if (!buttons.length) { return; }

	function set(btn, open) {
		var row = document.getElementById(btn.getAttribute('data-detail'));
		if (!row) { return; }
		row.hidden = !open;
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
	}

	buttons.forEach(function (btn) {
		set(btn, buttons.length === 1);
		btn.addEventListener('click', function () {
			set(btn, btn.getAttribute('aria-expanded') !== 'true');
		});
	});
})();
