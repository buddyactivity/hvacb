/*
 * HVACB > Inbox. Progressive enhancement only: the page is rendered and usable
 * on the server, and this file upgrades the buttons that would otherwise be a
 * full page reload. Every button it drives is marked hidden in the markup and
 * revealed here, so nothing dead is shown when JavaScript does not run.
 */
(function () {
	'use strict';

	var cfg = window.hvacbInbox || {};
	var root = document.querySelector('.hvacb-inbox');
	if (!root || !cfg.api || !cfg.nonce) return;

	var list = root.querySelector('[data-inbox-list]');

	// Reveal the buttons that only work with script.
	Array.prototype.forEach.call(root.querySelectorAll('.hvacb-js'), function (el) {
		el.hidden = false;
	});

	function api(path, options) {
		options = options || {};
		options.credentials = 'same-origin';
		options.headers = Object.assign(
			{ 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' },
			options.headers || {}
		);
		return fetch(cfg.api + path, options).then(function (response) {
			return response.json().catch(function () { return {}; }).then(function (body) {
				if (!response.ok) throw new Error(body.message || 'That did not work. Reload the page and try again.');
				return body;
			});
		});
	}

	function rowFor(el) {
		return el ? el.closest('.hvacb-inbox-row') : null;
	}

	function busy(row, on) {
		if (!row) return;
		row.classList.toggle('is-busy', !!on);
		Array.prototype.forEach.call(row.querySelectorAll('button'), function (b) { b.disabled = !!on; });
	}

	function say(row, message) {
		if (!row) return;
		var note = row.querySelector('[data-inbox-note]');
		if (!note) {
			note = document.createElement('p');
			note.className = 'hvacb-row-summary';
			note.setAttribute('data-inbox-note', '');
			note.setAttribute('role', 'status');
			row.appendChild(note);
		}
		note.textContent = message;
	}

	function markRead(row, thread) {
		busy(row, true);
		api('/threads/' + encodeURIComponent(thread) + '/read', { method: 'POST', body: '{}' })
			.then(function () {
				var dot = row.querySelector('.hvacb-unread');
				if (dot) dot.remove();
				var button = row.querySelector('[data-act="read"]');
				if (button) button.remove();
			})
			.catch(function (error) { say(row, error.message); })
			.finally(function () { busy(row, false); });
	}

	function closeMenus(except) {
		Array.prototype.forEach.call(root.querySelectorAll('.hvacb-snooze-menu'), function (menu) {
			if (menu !== except) menu.remove();
		});
	}

	function snoozeMenu(row, thread, trigger) {
		var existing = row.querySelector('.hvacb-snooze-menu');
		if (existing) { existing.remove(); return; }
		closeMenus();

		var menu = document.createElement('div');
		menu.className = 'hvacb-snooze-menu';
		menu.setAttribute('role', 'group');
		menu.setAttribute('aria-label', 'Put this aside for');

		[[1, 'An hour'], [4, 'Four hours'], [24, 'Until tomorrow'], [72, 'Three days']].forEach(function (choice) {
			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'button';
			button.textContent = choice[1];
			button.addEventListener('click', function () {
				busy(row, true);
				api('/threads/' + encodeURIComponent(thread) + '/snooze', {
					method: 'POST',
					body: JSON.stringify({ hours: choice[0] })
				}).then(function () {
					menu.remove();
					row.classList.add('is-put-aside');
					say(row, 'Put aside for ' + choice[1].toLowerCase() + '. It comes back to Needs you after that.');
					if (trigger) trigger.remove();
				}).catch(function (error) {
					say(row, error.message);
				}).finally(function () { busy(row, false); });
			});
			menu.appendChild(button);
		});

		row.appendChild(menu);
		var first = menu.querySelector('button');
		if (first) first.focus();
	}

	function markAllRead(button) {
		button.disabled = true;
		api('/read-all', { method: 'POST', body: '{}' })
			.then(function () {
				Array.prototype.forEach.call(root.querySelectorAll('.hvacb-unread'), function (dot) { dot.remove(); });
				Array.prototype.forEach.call(root.querySelectorAll('[data-act="read"]'), function (el) { el.remove(); });
				button.textContent = 'All marked read';
			})
			.catch(function () {
				button.textContent = 'Could not mark all read';
				button.disabled = false;
			});
	}

	root.addEventListener('click', function (event) {
		var trigger = event.target.closest('[data-act]');
		if (!trigger) {
			closeMenus();
			return;
		}
		var act = trigger.getAttribute('data-act');
		var row = rowFor(trigger);
		var thread = trigger.getAttribute('data-thread');

		if ('read' === act && row && thread) {
			event.preventDefault();
			markRead(row, thread);
			return;
		}
		if ('snooze' === act && row && thread) {
			event.preventDefault();
			snoozeMenu(row, thread, trigger);
			return;
		}
		if ('read-all' === act) {
			event.preventDefault();
			markAllRead(trigger);
		}
	});

	document.addEventListener('keydown', function (event) {
		if ('Escape' === event.key) closeMenus();
	});

	// The lane and filter links are ordinary links, so they keep working when a
	// request fails or a person opens one in a new tab. Nothing to upgrade there.
	if (list) list.setAttribute('data-enhanced', '1');
})();
