/* HVACB > Storefront admin: reorderable product lists, add/remove rows, client-logo picker. */
(function () {
  'use strict';
  var cfg = window.hvacbSF || {};

  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text) e.textContent = text; return e; }

  document.addEventListener('click', function (e) {
    var t = e.target;
    var li = t.closest && t.closest('.hvacb-ids li');
    if (li) {
      if (t.classList.contains('hvacb-del')) { li.remove(); }
      else if (t.classList.contains('hvacb-up') && li.previousElementSibling) { li.parentNode.insertBefore(li, li.previousElementSibling); }
      else if (t.classList.contains('hvacb-down') && li.nextElementSibling) { li.parentNode.insertBefore(li.nextElementSibling, li); }
      return;
    }
    if (t.classList.contains('hvacb-add-btn')) {
      var sec = t.closest('.hvacb-sec'), sel = sec.querySelector('.hvacb-add select'), id = sel.value;
      if (!id) return;
      var list = sec.querySelector('.hvacb-ids');
      if (list.querySelector('li[data-id="' + id + '"]')) return;
      var key = sec.getAttribute('data-key');
      var row = el('li'); row.setAttribute('data-id', id);
      row.appendChild(el('span', 'hvacb-id-name', sel.options[sel.selectedIndex].text));
      var h = el('input'); h.type = 'hidden'; h.name = 'merch[sections][' + key + '][ids][]'; h.value = id; row.appendChild(h);
      if (key === 'featured') {
        var lab = el('label', 'hvacb-hero'), r = el('input'); r.type = 'radio'; r.name = 'merch[hero]'; r.value = id;
        lab.appendChild(r); lab.appendChild(document.createTextNode(' Best Seller')); row.appendChild(lab);
      }
      var tools = el('span', 'hvacb-id-tools');
      [['hvacb-up', '↑', cfg.up], ['hvacb-down', '↓', cfg.down], ['hvacb-del', '×', cfg.remove]].forEach(function (b) {
        var btn = el('button', b[0] === 'hvacb-del' ? 'button-link-delete ' + b[0] : 'button-link ' + b[0], b[1]);
        btn.type = 'button'; btn.setAttribute('aria-label', b[2] || ''); tools.appendChild(btn);
      });
      row.appendChild(tools); list.appendChild(row); sel.value = '';
      return;
    }
    if (t.classList.contains('hvacb-del') && t.closest('#hvacb-logos')) { t.closest('li').remove(); reindex(); }
  });

  // ---- client logos (WordPress media library) ----
  var logos = document.getElementById('hvacb-logos');
  function reindex() {
    if (!logos) return;
    Array.prototype.forEach.call(logos.children, function (li, i) {
      li.querySelectorAll('input').forEach(function (inp) { inp.name = inp.name.replace(/logos\[\d+\]/, 'logos[' + i + ']'); });
    });
  }
  var addBtn = document.getElementById('hvacb-add-logos');
  if (addBtn && window.wp && wp.media) {
    var frame;
    addBtn.addEventListener('click', function () {
      if (!frame) {
        frame = wp.media({ title: cfg.pickLogo, button: { text: cfg.useLogo }, library: { type: 'image' }, multiple: true });
        frame.on('select', function () {
          frame.state().get('selection').each(function (a) {
            if (logos.children.length >= (cfg.maxLogos || 24)) return;
            var d = a.toJSON(), i = logos.children.length, li = el('li');
            var box = el('span', 'hvacb-logo-img'), img = el('img'); img.src = (d.sizes && d.sizes.thumbnail ? d.sizes.thumbnail.url : d.url); img.alt = ''; box.appendChild(img); li.appendChild(box);
            var id = el('input'); id.type = 'hidden'; id.name = 'logos[' + i + '][id]'; id.value = d.id; li.appendChild(id);
            var nm = el('input'); nm.type = 'text'; nm.name = 'logos[' + i + '][name]'; nm.maxLength = 60; nm.placeholder = cfg.clientName || ''; nm.value = (d.title || '').slice(0, 60); li.appendChild(nm);
            var del = el('button', 'button-link-delete hvacb-del', '×'); del.type = 'button'; li.appendChild(del);
            logos.appendChild(li);
          });
        });
      }
      frame.open();
    });
  }
})();
