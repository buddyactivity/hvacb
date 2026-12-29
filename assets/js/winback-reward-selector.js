(function () {
  function init() {
    var card = document.querySelector('.hvacb-growth-card--winback');
    if (!card) return;
    var kind = card.querySelector('.hvacb-winback-kind');
    if (!kind) return;
    function update() {
      card.querySelectorAll('[data-hvacb-winback-kind]').forEach(function (section) {
        var active = section.getAttribute('data-hvacb-winback-kind') === kind.value;
        section.hidden = !active;
        section.querySelectorAll('input, select').forEach(function (field) {
          field.disabled = !active;
        });
      });
    }
    // Reuse this selector's visibility/disabled behavior for both referral sides.
    document.querySelectorAll('[data-hvacb-referral-side]').forEach(function (picker) {
      var select = picker.querySelector('[data-hvacb-referral-select]');
      if (!select) return;
      function updateReferral() {
        picker.querySelectorAll('[data-hvacb-referral-kind]').forEach(function (part) {
          var active = part.getAttribute('data-hvacb-referral-kind') === select.value;
          part.hidden = !active;
          part.querySelectorAll('input, select').forEach(function (field) {
            field.disabled = !active;
          });
        });
        var expiry = picker.querySelector('[data-hvacb-referral-voucher-days]');
        if (expiry) {
          expiry.hidden = select.value === 'points';
          expiry.querySelectorAll('input').forEach(function (field) {
            field.disabled = expiry.hidden;
          });
        }
      }
      select.addEventListener('change', updateReferral);
      updateReferral();
    });
    kind.addEventListener('change', update);
    update();
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
