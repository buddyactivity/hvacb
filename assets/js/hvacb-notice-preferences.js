(function () {
  'use strict';
  var config = window.hvacbPushConfig || {};
  var panels = document.querySelectorAll('[data-hvacb-notification-preferences]');
  if (!panels.length) return;
  var labels = {
    routine_bookings: 'Routine booking alerts',
    routine_payments: 'Routine payment alerts',
    rewards: 'Points and reward alerts',
    plans: 'Plan and visit alerts',
    team_summaries: 'Nonurgent team summaries',
    quiet_enabled: 'Quiet hours for nonurgent alerts'
  };
  function add(parent, tag, value) {
    var el = document.createElement(tag);
    if (value) el.textContent = value;
    parent.appendChild(el);
    return el;
  }
  function api(method, data) {
    return fetch(config.prefApi, {
      method: method, credentials: 'same-origin',
      headers: {'X-WP-Nonce': config.nonce, 'Content-Type': 'application/json'},
      body: data ? JSON.stringify({preferences: data}) : undefined
    }).then(function (response) {
      return response.json().then(function (payload) {
        if (!response.ok) throw new Error(payload.message || 'Request unsuccessful.');
        return payload;
      });
    });
  }
  Array.prototype.forEach.call(panels, function (panel) {
    var message = add(panel, 'p', 'Loading your preferences…');
    message.setAttribute('role', 'status');
    if (!config.nonce) {
      message.textContent = 'Sign in to manage your personal alerts.';
      return;
    }
    var form = add(panel, 'form');
    form.hidden = true;
    var inputs = {};
    Object.keys(labels).forEach(function (key) {
      if (config.audience === 'team' && (key === 'rewards' || key === 'plans')) return;
      if (config.audience === 'customer' && key === 'team_summaries') return;
      var label = add(form, 'label');
      label.style.display = 'block';
      label.style.margin = '7px 0';
      var checkbox = add(label, 'input');
      checkbox.type = 'checkbox';
      inputs[key] = checkbox;
      add(label, 'span', ' ' + labels[key]);
    });
    ['quiet_start', 'quiet_end'].forEach(function (key) {
      var label = add(form, 'label', key === 'quiet_start' ? ' Quiet from ' : ' until ');
      var input = add(label, 'input');
      input.type = 'time';
      input.required = true;
      inputs[key] = input;
    });
    add(form, 'p', 'Quiet hours use this business\'s timezone (' + (config.timezone || 'UTC') + '). Only nonessential phone alerts are muted. Your private inbox and transactional email remain available. Marketing consent is separate.');
    var button = add(form, 'button', 'Save preferences');
    button.type = 'submit';
    button.className = config.audience === 'team' ? 'button button-primary' : 'hvx-sbtn';
    api('GET').then(function (response) {
      var prefs = response.preferences || {};
      Object.keys(inputs).forEach(function (key) {
        if (inputs[key].type === 'checkbox') inputs[key].checked = !!prefs[key];
        else inputs[key].value = prefs[key] || (key === 'quiet_start' ? '22:00' : '07:00');
      });
      message.textContent = 'Control which routine updates can interrupt you.';
      form.hidden = false;
    }).catch(function () { message.textContent = 'Could not load notification choices.'; });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      button.disabled = true;
      var values = {};
      Object.keys(inputs).forEach(function (key) {
        values[key] = inputs[key].type === 'checkbox' ? (inputs[key].checked ? 1 : 0) : inputs[key].value;
      });
      api('POST', values).then(function () { message.textContent = 'Preferences saved.'; })
        .catch(function () { message.textContent = 'Could not save preferences.'; })
        .finally(function () { button.disabled = false; });
    });
  });
})();
