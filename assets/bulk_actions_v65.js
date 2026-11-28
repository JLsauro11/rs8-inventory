'use strict';
// v6.5 — Contextual multi-delete action bar. No inventory updates happen in JS.
// Role, CSRF, transaction history, and all-or-nothing validation remain PHP-side.
document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('rs8-multi-delete');
  const table = document.getElementById('rs8-products');
  const bar = document.querySelector('[data-rs8-bulk-bar]');
  const dialog = document.getElementById('rs8-bulk-confirm-dialog');
  if (!form || !table || !bar || !dialog) return;
  const boxes = Array.from(table.querySelectorAll('[data-product-select]'));
  const allBox = document.querySelector('[data-select-visible-products]');
  const countOutput = bar.querySelector('[data-selected-count]');
  const wordOutput = bar.querySelector('[data-selected-word]');
  const warning = bar.querySelector('[data-selection-warning]');
  const deleteButton = bar.querySelector('[data-open-bulk-delete]');
  const selectShownButton = bar.querySelector('[data-select-shown-in-bar]');
  const clearButton = bar.querySelector('[data-clear-selection]');
  const dialogCount = dialog.querySelector('[data-confirm-selected-count]');
  const dialogPreview = dialog.querySelector('[data-confirm-selected-preview]');
  const dialogDeleteButton = dialog.querySelector('[data-confirm-bulk-delete]');
  const cancelButton = dialog.querySelector('[data-cancel-bulk-delete]');
  const limit = 200;
  let returnFocus = deleteButton;
  const selected = () => boxes.filter(b => b.checked);
  const visible = () => boxes.filter(b => {
    const row = b.closest('tr');
    return row && !row.hidden && !row.classList.contains('rs8-mobile-page-hidden') && !row.classList.contains('rs8-page-hidden');
  });
  const refresh = () => {
    const count = selected().length;
    bar.hidden = count === 0;
    document.body.classList.toggle('rs8-bulk-selection-active', count > 0);
    countOutput.textContent = String(count);
    wordOutput.textContent = count === 1 ? 'product' : 'products';
    const tooMany = count > limit;
    deleteButton.disabled = !count || tooMany;
    warning.hidden = !tooMany;
    const rows = visible();
    const allSelected = rows.length > 0 && rows.every(b => b.checked);
    selectShownButton.textContent = allSelected ? 'Unselect visible' : 'Select visible';
    selectShownButton.disabled = rows.length === 0;
    if (allBox) {
      allBox.checked = allSelected;
      allBox.indeterminate = rows.some(b => b.checked) && !allSelected;
    }
  };
  const closeDialog = () => {
    if (dialog.open) dialog.close();
  };
  const showConfirmation = () => {
    const checked = selected();
    if (!checked.length || checked.length > limit) { refresh(); return; }
    returnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : deleteButton;
    dialogCount.textContent = String(checked.length);
    const names = checked.slice(0, 3).map(b => {
      const row = b.closest('tr');
      const name = b.getAttribute('aria-label')?.replace(/^Select\s+/i, '') || '';
      return name || 'Selected product';
    });
    dialogPreview.textContent = names.join(' · ') + (checked.length > names.length ? ` · and ${checked.length - names.length} more` : '');
    if (typeof dialog.showModal === 'function') {
      dialog.showModal();
      cancelButton.focus({ preventScroll:true });
    } else if(window.RS8EntryFeedback?.confirm){
      void window.RS8EntryFeedback.confirm(`Delete ${checked.length} selected products? Opening balances will be reversed if eligible.`,{form,title:'Delete selected products?',confirmText:'Delete products',cancelText:'Keep products'}).then(accepted=>{if(accepted)submitConfirmed();});
    }
  };
  const submitConfirmed = () => {
    const checked = selected();
    if (!checked.length || checked.length > limit) {closeDialog();refresh();return;}
    // Skip the legacy generic confirmation because we just used the dedicated modal.
    form.dataset.confirmed = '1';
    dialogDeleteButton.disabled = true;
    dialogDeleteButton.textContent = 'Processing...';
    form.requestSubmit();
  };
  deleteButton.addEventListener('click', showConfirmation);
  dialogDeleteButton.addEventListener('click', submitConfirmed);
  cancelButton.addEventListener('click', closeDialog);
  // Deliberate Cancel/Confirm only; backdrop taps never dismiss this dialog.
  dialog.addEventListener('close', () => {
    if (returnFocus?.isConnected) returnFocus.focus({preventScroll:true});
  });
  clearButton.addEventListener('click', () => {
    boxes.forEach(b => {b.checked=false;});
    if (allBox) {allBox.checked=false;allBox.indeterminate=false;}
    refresh();
    // Move focus to the selection checkbox instead of leaving focus in a hidden toolbar.
    visible()[0]?.focus({preventScroll:true});
  });
  selectShownButton.addEventListener('click', () => {
    const shown = visible();
    const unselect = shown.length > 0 && shown.every(b => b.checked);
    if (unselect) shown.forEach(b => {b.checked=false;});
    else {
      let remaining = Math.max(0, limit - selected().length);
      shown.forEach(b => {
        if (!b.checked && remaining > 0) {b.checked=true;remaining--;}
      });
    }
    refresh();
    if (bar.hidden) shown[0]?.focus({preventScroll:true});
  });
  table.addEventListener('change', e => {
    if (e.target?.matches?.('[data-product-select], [data-select-visible-products]')) refresh();
  });
  allBox?.addEventListener('change', refresh);
  document.addEventListener('rs8:filter-change', refresh);
  document.addEventListener('rs8:pagination-change', refresh);
  window.addEventListener('pageshow', refresh);
  refresh();
});
