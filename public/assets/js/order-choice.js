'use strict';
document.querySelectorAll('[data-checkout-choices]').forEach(form => {
  const panel = form.querySelector('[data-checkout-total]');
  const total = panel && panel.querySelector('output');
  if (!total) return;
  const refresh = () => {
    const selected = form.querySelector('input[name="method"]:checked');
    if (!selected) { panel.hidden = true; return; }
    total.value = selected.dataset.total;
    panel.hidden = false;
  };
  form.addEventListener('change', refresh);
  refresh();
});
