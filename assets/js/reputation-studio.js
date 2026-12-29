/* Reputation owner studio: invitation templates, prompt editor, and safe device simulation. No public review generation. */
(function () {
  'use strict';
  var root = document.getElementById('hvacb-studio');
  if (!root) return;
  var form = document.getElementById('hvacb-studio-form') || document.getElementById('hvacb-rep-question-form');
  var list = document.getElementById('hvacb-studio-items');
  var dirty = false, submitting = false, focused = null;
  function change() {
    dirty = true;
    var warning = root.querySelector('.hvacb-studio-unsaved');
    if (warning) warning.hidden = false;
    updateInvitation();
  }
  if (form) {
    form.addEventListener('input', change);
    form.addEventListener('change', change);
    form.addEventListener('submit', function (e) {
      var submit = e.submitter;
      if (submit && submit.value === 'restore' && !window.confirm('Restore defaults for this section? Unsaved changes will be lost.')) {
        e.preventDefault(); return;
      }
      submitting = true;
    });
    window.addEventListener('beforeunload', function (e) {
      if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; }
    });
  }
  root.querySelectorAll('.hvacb-studio-menu a, .hvacb-studio-hero a, .hvacb-studio-scope button, .hvacb-studio-scope select').forEach(function (el) {
    if (!form) return;
    el.addEventListener('click', function () { /* browser-native navigation warning handles unsaved work */ });
  });
  function rows() {return list ? Array.prototype.slice.call(list.querySelectorAll('.hvacb-studio-item')) : [];}
  function renumber() {
    if (!list || list.dataset.kind !== 'invitation') return;
    rows().forEach(function (row, i) {
      var radio = row.querySelector('input[type=radio]');
      if (radio) radio.value = String(i);
    });
    if (!list.querySelector('input[type=radio]:checked')) {
      var first = list.querySelector('input[type=radio]');
      if (first) first.checked = true;
    }
  }
  function updateInvitation() {
    var target = root.querySelector('[data-invite-preview]');
    if (!target || !list) return;
    var selected = list.querySelector('input[type=radio]:checked');
    var row = selected ? selected.closest('.hvacb-studio-item') : rows()[0];
    var field = row && row.querySelector('textarea');
    var host=target.closest('.hvacb-studio-inline-preview');
    var business=host && host.dataset.previewBusiness ? host.dataset.previewBusiness : 'Your Business';
    var service=host && host.dataset.previewService ? host.dataset.previewService : 'Example service';
    target.textContent = field ? field.value.replace(/\{\{business_name\}\}/g, business).replace(/\{\{service\}\}/g, service) : 'Choose an invitation to preview.';
  }
  if (list) {
    list.addEventListener('focusin', function (e) {
      if (e.target.matches('textarea,input[name="items[]"]')) focused = e.target;
    });
    list.addEventListener('click', function (e) {
      var remove = e.target.closest('[data-remove-item]');
      if (remove) {
        if (rows().length <= 1) return;
        remove.closest('.hvacb-studio-item').remove(); renumber(); change();
      }
    });
    var add = root.querySelector('[data-add-item]');
    if (add) add.addEventListener('click', function () {
      if (rows().length >= parseInt(list.dataset.limit || '6',10)) return;
      var div = document.createElement('div');
      div.className='hvacb-studio-item';
      var head=document.createElement('div');head.className='hvacb-studio-item-head';
      if (list.dataset.kind==='invitation') {
        var label=document.createElement('label'), radio=document.createElement('input'), strong=document.createElement('strong');
        radio.type='radio'; radio.name='active_invite'; radio.value=String(rows().length);
        strong.textContent='Use this invitation'; label.appendChild(radio); label.appendChild(strong); head.appendChild(label);
      } else {
        var strong2=document.createElement('strong');strong2.textContent='New writing prompt';head.appendChild(strong2);
      }
      var del=document.createElement('button');del.type='button';del.className='button-link-delete';del.dataset.removeItem='1';del.textContent='Remove';
      head.appendChild(del);div.appendChild(head);
      var field;
      if (list.dataset.kind==='invitation') {
        field=document.createElement('textarea');field.rows=3;field.maxLength=600;
      } else {
        field=document.createElement('input');field.type='text';field.className='large-text';field.maxLength=180;field.placeholder='What would you like to know about the experience?';
      }
      field.name='items[]';field.setAttribute('aria-label',list.dataset.kind==='invitation'?'Invitation template':'Neutral writing prompt');
      div.appendChild(field);list.appendChild(div);renumber();change();field.focus();
    });
    root.querySelectorAll('[data-insert-token]').forEach(function (button) {
      button.addEventListener('click', function () {
        var field = focused && focused.tagName === 'TEXTAREA' ? focused : list.querySelector('textarea');
        if (!field) return;
        var token=button.dataset.insertToken;
        var start=field.selectionStart, end=field.selectionEnd;
        field.value=field.value.slice(0,start)+token+field.value.slice(end);
        field.setSelectionRange(start+token.length,start+token.length);field.focus();change();
      });
    });
    updateInvitation();
  }
  var source = document.getElementById('hvacb-studio-preview-data'), cfg = null;
  try { if (source) cfg=JSON.parse(source.textContent); } catch (e) { cfg=null; }
  if (!cfg) return;
  var simulator=root.querySelector('.hvacb-studio-simulator');
  var summary=root.querySelector('[data-sim-invitation]');
  if (summary) summary.textContent=cfg.invitation;
  var prompts=root.querySelector('[data-sim-prompts]');
  (cfg.prompts||[]).forEach(function (prompt) {
    var p=document.createElement('p');p.textContent=prompt;prompts.appendChild(p);
  });
  var written=root.querySelector('#hvacb-studio-simtext'), draft=root.querySelector('#hvacb-studio-simdraft');
  function show(step) {
    root.querySelectorAll('[data-studio-step]').forEach(function (el) {el.hidden=el.dataset.studioStep!==step;});
    if (step==='draft' && written && draft) draft.value=written.value;
  }
  root.querySelectorAll('[data-studio-step-to]').forEach(function (btn) {
    btn.addEventListener('click',function () {show(btn.dataset.studioStepTo);});
  });
  root.querySelectorAll('[data-preview-device]').forEach(function (btn) {
    btn.addEventListener('click',function () {
      simulator.dataset.device=btn.dataset.previewDevice;
      root.querySelectorAll('[data-preview-device]').forEach(function (b) {
        b.classList.toggle('button-primary',b===btn);
      });
    });
  });
  show('invitation');
}());