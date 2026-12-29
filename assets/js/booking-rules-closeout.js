/* Booking rules: live summary for the "Finish work and collect payment" section. Loads after booking-rules.js. */
(function () {
	'use strict';
	var root = document.querySelector('.hvbr');
	if (!root) { return; }
	var form = root.querySelector('.hvbr-form');
	var card = root.querySelector('[data-section="closeout"]');
	if (!form || !card) { return; }

	function val(name) {
		var els = Array.prototype.slice.call(form.querySelectorAll('[name="' + name + '"]'));
		if (!els.length) { return ''; }
		if (els[0].type === 'checkbox') { return els[0].checked ? '1' : '0'; }
		var c = els.filter(function (e) { return e.checked; })[0];
		return c ? c.value : '';
	}

	var PAY = {
		manual: 'Payment is left alone. You record it when it arrives.',
		ask: 'A prompt shows the balance due and asks if it was collected. Yes records the payment.',
		auto: 'The remaining balance is recorded as collected at the visit.'
	};
	var PARTS = {
		manual: 'Parts stay "to be delivered" until you mark them.',
		on_complete: 'Parts are marked delivered straight away.',
		on_complete_paid: 'Parts are marked delivered once the job is complete and paid.'
	};
	var SHORT_PAY = { manual: 'Payment recorded separately', ask: 'Asks if the balance was collected', auto: 'Marked paid automatically' };
	var SHORT_PARTS = { manual: 'parts marked by you', on_complete: 'parts delivered on completion', on_complete_paid: 'parts delivered when complete and paid' };

	function update() {
		var pay = val('payment_on_complete'), parts = val('parts_delivery'), close = val('complete_paid_orders') === '1';
		var sum = card.querySelector('[data-summary]');
		if (sum) { sum.textContent = (SHORT_PAY[pay] || '') + ', ' + (SHORT_PARTS[parts] || '') + (close ? ', order closes itself' : ', you close the order'); }
		var ol = card.querySelector('[data-closeout-list]');
		if (!ol) { return; }
		var steps = ['Your team marks the job complete.', PAY[pay] || '', PARTS[parts] || '', close ? 'When everything is done, the order closes by itself.' : 'You close the order yourself.'];
		ol.innerHTML = '';
		steps.forEach(function (t) {
			if (!t) { return; }
			var li = document.createElement('li');
			li.textContent = t;
			ol.appendChild(li);
		});
	}

	form.addEventListener('input', update);
	form.addEventListener('change', update);
	update();
})();
