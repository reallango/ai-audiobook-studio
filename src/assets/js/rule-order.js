// Drag and drop to order rules (table[data-reorder]). Drag a row by its grip; the new order is saved as soon as it is
// dropped. Pointer events, so it works with a mouse and on touch screens. On the grip, the arrow keys move the rule too.
(() => {
  'use strict';
  const table = document.querySelector('table[data-reorder]');
  if (!table) return;
  const body = table.tBodies[0];
  const rows = () => [...body.querySelectorAll('tr[data-rule-id]')];
  const order = () => rows().map(r => r.dataset.ruleId).join(',');

  const status = document.createElement('p');
  status.className = 'quiet rule-order-status';
  status.setAttribute('aria-live', 'polite');
  table.closest('.table-box')?.after(status);

  async function save() {
    status.textContent = 'Saving the order…';
    const form = new URLSearchParams({_token: table.dataset.token, action: 'reorder_rules', layer: table.dataset.layer, ref: table.dataset.ref, ids: order(), ajax: '1'});
    try {
      const response = await fetch(table.dataset.reorder, {method: 'POST', credentials: 'same-origin', body: form});
      const result = await response.json().catch(() => ({ok: false}));
      if (!response.ok || !result.ok) throw new Error(result.message || 'The order could not be saved.');
      status.textContent = 'Order saved. Higher in the list wins when two rules match at the same place.';
    } catch (error) {
      status.textContent = (error.message || 'The order could not be saved.') + ' Reloading…';
      setTimeout(() => location.reload(), 1500);                              // show the order that is really saved
    }
  }

  let drag = null;                                                           // {row, before, pointerId, handle}

  body.addEventListener('pointerdown', event => {
    const handle = event.target.closest('[data-drag]');
    if (!handle || event.button > 0) return;
    const row = handle.closest('tr[data-rule-id]');
    if (!row) return;
    event.preventDefault();
    handle.setPointerCapture(event.pointerId);
    drag = {row, before: order(), pointerId: event.pointerId, handle};
    row.classList.add('is-dragging');
    table.classList.add('is-sorting');
  });

  body.addEventListener('pointermove', event => {
    if (!drag || event.pointerId !== drag.pointerId) return;
    // scroll the page when dragging near its top or bottom edge
    if (event.clientY < 70) window.scrollBy(0, -14);
    else if (event.clientY > window.innerHeight - 70) window.scrollBy(0, 14);
    const box = table.getBoundingClientRect();
    const under = document.elementFromPoint(box.left + box.width / 2, event.clientY)?.closest('tr[data-rule-id]');
    if (!under || under === drag.row || under.parentElement !== body) return;
    const r = under.getBoundingClientRect();
    body.insertBefore(drag.row, event.clientY < r.top + r.height / 2 ? under : under.nextSibling);
  });

  function finish(event) {
    if (!drag || event.pointerId !== drag.pointerId) return;
    const {row, before, handle} = drag;
    drag = null;
    row.classList.remove('is-dragging');
    table.classList.remove('is-sorting');
    if (handle.hasPointerCapture(event.pointerId)) handle.releasePointerCapture(event.pointerId);
    if (order() !== before) save();
  }
  body.addEventListener('pointerup', finish);
  body.addEventListener('pointercancel', finish);

  // keyboard: arrow keys on a grip move that rule one place; the order is saved a moment after the last key
  let pending = 0;
  body.addEventListener('keydown', event => {
    const handle = event.target.closest('[data-drag]');
    if (!handle || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return;
    event.preventDefault();
    const row = handle.closest('tr[data-rule-id]');
    const list = rows();
    const i = list.indexOf(row);
    const j = event.key === 'ArrowUp' ? i - 1 : i + 1;
    if (j < 0 || j >= list.length) return;
    body.insertBefore(row, event.key === 'ArrowUp' ? list[j] : list[j].nextSibling);
    handle.focus();
    clearTimeout(pending);
    pending = setTimeout(save, 600);
  });
})();
