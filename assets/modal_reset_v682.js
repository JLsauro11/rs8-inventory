/* v6.82 - reset unsaved inputs on EVERY native modal dismissal.
 * Modal state, not server records, is discarded. This covers X, Cancel, Esc,
 * and explicit close(). Successful form POSTs still follow normal navigation.
 */
'use strict';
document.addEventListener('DOMContentLoaded', () => {
  // Capture handles dialogs already on the page and dialogs created later.
  document.addEventListener('close', event => {
    const dialog=event.target;
    if(!(dialog instanceof HTMLDialogElement) || dialog.classList.contains('rs8-fallback-dialog')) return;
    {
      dialog.querySelectorAll('form').forEach(form => {
        form.dispatchEvent(new CustomEvent('rs8:modal-reset'));
        form.reset(); // Native reset clears file inputs and restores initial selects.
        form.noValidate = false;
        delete form.dataset.confirmed;
        delete form.dataset.rs8Confirmed;
        // The generic add-line widget can create extra manual rows. Retain
        // the initial line; receiving/releasing use their specialized clear.
        form.querySelectorAll('[data-add-line]').forEach(add => {
          const target = document.getElementById(add.dataset.addLine);
          if (!target || !form.contains(target)) return;
          const children = Array.from(target.querySelectorAll(':scope > .item-line'));
          children.slice(1).forEach(line => line.remove());
        });
      });
      // Some dialogs contain stand-alone controls outside a <form>.
      dialog.querySelectorAll('input,select,textarea').forEach(field => {
        if (field.form) return;
        if (field instanceof HTMLInputElement) {
          if (field.type === 'checkbox' || field.type === 'radio') field.checked = field.defaultChecked;
          else if (field.type !== 'hidden') field.value = field.defaultValue;
        } else if (field instanceof HTMLTextAreaElement) field.value = field.defaultValue;
        else if (field instanceof HTMLSelectElement) {
          const option = Array.from(field.options).find(el => el.defaultSelected);
          field.selectedIndex = option ? Array.from(field.options).indexOf(option) : (field.options.length ? 0 : -1);
        }
      });
      dialog.querySelectorAll('details[open][data-reset-disclosure]').forEach(el => {el.open=false;});
    }
  }, true);
});
