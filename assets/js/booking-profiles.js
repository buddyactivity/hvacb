/*
 * "Which AC is this for?" inside the booking sheet. booking.js owns the sheet and calls in here.
 * New customers see nothing unless the service cannot tell us what the unit is.
 */
(function () {
	'use strict';
	var cfg = window.HVACB_PROFILES_CFG;
	if (!cfg) { return; }
	var t = cfg.i18n, choices = {}, saved = { email: '', list: [], loading: false };

	function service(item) { return cfg.services[item.product_id]; }
	function mapped(item) { var s = service(item); return (s && s.variants[item.variant_id]) || {}; }
	function slots(items) {
		var out = [], count = {};
		items.forEach(function (item) {
			if (!service(item)) { return; }
			for (var i = 0; i < item.quantity; i++) {
				var n = count[item.variant_id] || 0;
				if (n >= 10) { return; }
				count[item.variant_id] = n + 1;
				out.push({ key: item.variant_id + ':' + n, item: item });
			}
		});
		return out;
	}
	function matches(item) {
		var m = mapped(item);
		return saved.list.filter(function (p) {
			return cfg.fields.every(function (f) { return !f.match || !m[f.key] || !p.values[f.key] || p.values[f.key] === m[f.key]; });
		});
	}
	function load(ctx) {
		var email = ctx.email;
		if (!ctx.verified || !email) { if (saved.list.length) { choices = {}; } saved = { email: '', list: [], loading: false }; return; }
		if (saved.email === email) { return; }
		choices = {};
		saved = { email: email, list: [], loading: true };
		ctx.api('/profiles/mine', { method: 'POST', body: { email: email } })
			.then(function (r) { if (saved.email === email) { saved.list = r.profiles || []; } })
			.catch(function () { /* booking carries on without saved units */ })
			.then(function () { if (saved.email === email) { saved.loading = false; ctx.redraw(); } });
	}
	/* The choice in force: what was tapped, else the only matching saved unit (not used twice). */
	function choiceFor(slot, all) {
		if (choices[slot.key]) { return choices[slot.key]; }
		var m = matches(slot.item);
		if (m.length !== 1) { return null; }
		var taken = all.some(function (o) { return o.key !== slot.key && ((choices[o.key] && choices[o.key].id === m[0].id) || (o.key < slot.key && !choices[o.key] && matches(o.item).length === 1 && matches(o.item)[0].id === m[0].id)); });
		return taken ? null : { id: m[0].id };
	}
	/* Fields still unknown for a new unit. */
	function wanted(item) { var m = mapped(item); return cfg.fields.filter(function (f) { return !m[f.key]; }); }

	function view(ctx) {
		var h = ctx.h, all = slots(ctx.items);
		load(ctx);
		if (!all.length || saved.loading) { return null; }
		var box = h('section', { class: 'hb-block', id: 'hb-block-unit' }, []);
		var shown = 0;
		all.forEach(function (slot) {
			var list = matches(slot.item), c = choiceFor(slot, all), fields = wanted(slot.item);
			var isNew = !!(c && c.new) || !list.length;
			if (!list.length && !fields.length) { return; }
			shown++;
			var row = h('div', { class: 'hb-unit' }, []);
			if (all.length > 1) { row.appendChild(h('p', { class: 'hb-muted' }, ctx.name(slot.item.variant_id) + (slot.item.quantity > 1 ? ' · ' + (+slot.key.split(':')[1] + 1) : ''))); }
			if (list.length === 1 && !isNew && c) {
				row.appendChild(h('p', { class: 'hb-unit-one' }, [h('strong', {}, t['for'].replace('%s', list[0].name)), ' ',
					h('button', { type: 'button', class: 'hb-link', 'data-k': 'unit-other-' + slot.key, onclick: function () { choices[slot.key] = { new: true, values: {}, label: '' }; ctx.redraw(); } }, t.another)]));
			} else if (list.length) {
				var chips = h('div', { class: 'hb-unit-chips' }, []);
				list.forEach(function (p) {
					var on = !!(c && c.id === p.id);
					chips.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm' + (on ? ' is-on' : ''), 'aria-pressed': on ? 'true' : 'false', 'data-k': 'unit-' + slot.key + '-' + p.id,
						onclick: function () { choices[slot.key] = { id: p.id }; ctx.redraw(); } }, p.name));
				});
				chips.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm' + (c && c.new ? ' is-on' : ''), 'aria-pressed': c && c.new ? 'true' : 'false', 'data-k': 'unit-' + slot.key + '-new',
					onclick: function () { choices[slot.key] = { new: true, values: {}, label: '' }; ctx.redraw(); } }, t.add));
				row.appendChild(chips);
			}
			/* A chosen unit whose size differs from the booked option: offer to switch, never do it silently. */
			if (c && c.id) {
				var p = list.filter(function (x) { return x.id === c.id; })[0], variants = service(slot.item).variants, m = mapped(slot.item);
				if (p && p.values.capacity && m.capacity && p.values.capacity !== m.capacity) {
					var better = Object.keys(variants).filter(function (v) { return variants[v].capacity === p.values.capacity; });
					if (better.length === 1) {
						row.appendChild(h('button', { type: 'button', class: 'hb-btn hb-btn-sm', onclick: function () { ctx.swap(slot.item.variant_id, +better[0]); } }, t['switch'].replace('%s', p.values.capacity)));
					}
				}
			}
			if (isNew) {
				var state = choices[slot.key] || (choices[slot.key] = { new: saved.list.length > 0, values: {}, label: '' });
				fields.forEach(function (f) {
					var set = function (e) { state.values[f.key] = e.target.value; };
					var control = f.type === 'choice'
						? h('select', { 'data-k': 'unit-' + slot.key + '-' + f.key, onchange: function (e) { set(e); ctx.redraw(); } }, [h('option', { value: '' }, t.select)].concat(Object.keys(f.options).map(function (k) { return h('option', { value: k, selected: state.values[f.key] === k ? 'selected' : false }, f.options[k]); })))
						: h('input', { type: 'text', maxlength: '120', 'data-k': 'unit-' + slot.key + '-' + f.key, value: state.values[f.key] || '', oninput: set, onchange: function () { ctx.redraw(); } });
					row.appendChild(h('label', { class: 'hb-field' }, [f.label + (service(slot.item).ask === 'required' ? '' : ' (' + t.optional + ')'), control]));
				});
				if (list.length) {
					row.appendChild(h('label', { class: 'hb-field' }, [t.name, h('input', { type: 'text', maxlength: '60', 'data-k': 'unit-' + slot.key + '-label', value: state.label || '', oninput: function (e) { state.label = e.target.value; } })]));
				}
			}
			box.appendChild(row);
		});
		if (!shown) { return null; }
		box.insertBefore(h('div', { class: 'hb-block-head' }, [h('p', { class: 'hb-block-title' }, t.title)]), box.firstChild);
		return box;
	}

	/* Only services the owner marked "required" ever block the booking. */
	function pending(items) {
		var all = slots(items);
		var missing = all.some(function (slot) {
			if (service(slot.item).ask !== 'required') { return false; }
			var c = choiceFor(slot, all);
			if (c && c.id) { return false; }
			if (matches(slot.item).length && !c) { return true; }
			var values = (c && c.values) || {}, m = mapped(slot.item);
			return !cfg.fields.some(function (f) { return m[f.key] || values[f.key]; });
		});
		return missing ? { id: 'hb-block-unit', label: t.choose, msg: t.title } : null;
	}

	function fill(body, items) {
		var out = {}, all = slots(items);
		all.forEach(function (slot) {
			var c = choiceFor(slot, all);
			if (!c) { return; }
			if (c.id) { out[slot.key] = { id: c.id }; return; }
			var values = {};
			Object.keys(c.values || {}).forEach(function (k) { if (c.values[k]) { values[k] = c.values[k]; } });
			if (c.new || Object.keys(values).length) { out[slot.key] = { new: c.new && saved.list.length > 0, values: values, label: c.label || '' }; }
		});
		if (Object.keys(out).length) { body.profiles = out; }
		return body;
	}

	window.HVACB_PROFILES = { view: view, pending: pending, fill: fill, reset: function () { choices = {}; saved = { email: '', list: [], loading: false }; } };
}());
