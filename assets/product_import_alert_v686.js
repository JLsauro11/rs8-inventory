/* RS8 v6.86 - SweetAlert-style validation errors within the bulk import dialog.
 * The upload remains mounted and open; selected files, signed review choices,
 * quantities and warehouse are never reset by a validation error.
 */
(() => {
  'use strict';
  const form = document.querySelector('.rs8-direct-upload');
  if (!(form instanceof HTMLFormElement)) return;
  const dialog = form.closest('dialog');
  let activeFallback = null;
  const show = (message, focusTarget = null) => {
    const detail = String(message || '').trim() || 'Please check your entry and try again.';
    if (window.RS8EntryFeedback?.error) {
      // SweetAlert2 cannot stack above the existing native <dialog> reliably.
      // The shared feedback component renders the same styled alert in the top
      // layer and restores focus without closing or replacing the import form.
      return window.RS8EntryFeedback.error(detail, {
        title: 'Please check your entry', form, focusTarget,
        forceNested: !!dialog?.open,
      });
    }
    // Offline fallback when the optional feedback module is not available.
    // Do not use a blocking browser alert or close the upload to show a popup.
    if (activeFallback) return activeFallback;
    activeFallback = new Promise(resolve => {
      const popup = document.createElement('dialog');
      popup.className = 'rs8-feedback-dialog rs8-swal-confirm-popup';
      const inner = document.createElement('div');
      inner.className = 'rs8-feedback-inner';
      const icon = document.createElement('div'); icon.className = 'rs8-feedback-icon'; icon.textContent = '!';
      const heading = document.createElement('h2'); heading.textContent = 'Please check your entry';
      const text = document.createElement('p'); text.textContent = detail; text.className = 'rs8-feedback-details';
      const actions = document.createElement('div'); actions.className = 'rs8-feedback-actions';
      const ok = document.createElement('button'); ok.type = 'button'; ok.className = 'rs8-feedback-primary'; ok.textContent = 'OK, understood';
      actions.append(ok); inner.append(icon,heading,text,actions); popup.append(inner);
      document.body.append(popup);
      let finished = false;
      const finish = () => {
        if (finished) return;
        finished = true;
        if (popup.open) popup.close(); popup.remove();
        activeFallback = null;
        if (focusTarget?.isConnected) {
          focusTarget.scrollIntoView({block:'center',behavior:'smooth'});
          focusTarget.focus({preventScroll:true});
        }
        resolve(false);
      };
      ok.addEventListener('click',finish);
      popup.addEventListener('cancel', e => {e.preventDefault();finish();});
      popup.showModal(); ok.focus();
    });
    return activeFallback;
  };
  const invalidMessage = field => {
    if (!(field instanceof HTMLElement)) return 'Please complete the required information.';
    const name = field.getAttribute('name') || '';
    if (name === 'inventory_file') return 'Please select an Excel (.xlsx) file before continuing.';
    if (name === 'confirmed') return 'Please confirm that the product names, category, warehouse and PCS quantities have been checked.';
    if (name.startsWith('review_decisions[')) return 'Please choose a duplicate decision for every flagged Excel row.';
    if (name.startsWith('review_names[')) {
      const row = name.match(/\[(\d+)\]/)?.[1];
      return 'Please enter a unique Item Description' + (row ? ' for Excel row ' + row : '') + '.';
    }
    return 'Please complete the required information before continuing.';
  };
  // Native required-field bubbles would otherwise bypass the submit handler;
  // replace those with the same accessible, non-destructive popup.
  form.addEventListener('invalid', event => {
    event.preventDefault();
    const field = event.target;
    if (field !== form.querySelector(':invalid')) return; // one alert per attempt
    void show(invalidMessage(field), field);
  }, true);
  window.RS8ImportValidation = {show, invalidMessage};
})();
