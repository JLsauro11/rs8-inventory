/* RS8 v6.84 - Keep reviewed Excel import inside the same modal on errors.
 * Final posting runs through the existing authenticated/locked server action.
 * Only a confirmed server success navigates away; retryable validation errors
 * preserve the file, signed review and all selected duplicate decisions.
 */
(() => {
  'use strict';
  const form = document.querySelector('.rs8-direct-upload');
  if (!(form instanceof HTMLFormElement)) return;
  const dialog = form.closest('dialog');
  const submit = form.querySelector('[data-import-submit]');
  const status = form.querySelector('[data-rs8-review-message]');
  const entries = form.querySelector('[data-rs8-review-entries]');
  const working = form.querySelector('[data-import-working]');
  const alertError = (text, field) => window.RS8ImportValidation?.show(text,field);
  if (!dialog || !submit || !status || !entries) return;
  let posting = false;
  let commitController = null;
  const closeControls = Array.from(dialog.querySelectorAll('[data-close-dialog]'));
  // Escape must not dismiss a dialog while the server may be committing stock.
  dialog.addEventListener('cancel', event => { if (posting) event.preventDefault(); });
  const setStatus = (message, isError) => {
    status.textContent = message;
    status.hidden = !message;
    status.dataset.error = isError ? '1' : '0';
  };
  const normalize = value => String(value || '').normalize('NFKC').toLocaleLowerCase('en-US')
    .replace(/[^\p{L}\p{N}]+/gu, '');
  const clearEntry = entry => {
    if (!entry) return;
    entry.classList.remove('rs8-import-invalid-row');
    entry.querySelector('[data-rs8-inline-error]')?.remove();
    entry.querySelectorAll('[aria-invalid="true"]').forEach(field => field.removeAttribute('aria-invalid'));
  };
  const rowEntry = row => Array.from(entries.querySelectorAll('[data-review-row]'))
    .find(entry => entry.dataset.reviewRow === String(row));
  const rowFailure = (message, row, inputToFocus) => {
    setStatus('', false);
    const entry = rowEntry(row);
    if (!entry) { void alertError(message,entries); return; }
    clearEntry(entry);
    entry.classList.add('rs8-import-invalid-row');
    const error = document.createElement('p');
    error.dataset.rs8InlineError = '1';
    error.className = 'rs8-review-inline-error';
    error.setAttribute('role', 'alert');
    error.textContent = message;
    const field = inputToFocus || entry.querySelector('.rs8-review-rename input:not(:disabled)');
    if (field) {
      field.setAttribute('aria-invalid', 'true');
      const wrap = field.closest('.rs8-review-rename');
      (wrap || entry).append(error);
    } else entry.append(error);
    // Preserve row highlighting for correction after the SweetAlert-style popup.
    void alertError(message,field || entry);
  };
  const localErrors = () => {
    for (const entry of entries.querySelectorAll('[data-review-row]')) {
      const option = entry.querySelector('input[type="radio"]:checked');
      if (!option) {
        rowFailure('Choose a duplicate decision for Excel row ' + entry.dataset.reviewRow + '.', entry.dataset.reviewRow);
        return true;
      }
      if (option.value !== 'rename') continue;
      const nameInput = entry.querySelector('.rs8-review-rename input');
      const proposed = nameInput?.value.trim() || '';
      const originals = Array.from(entry.querySelectorAll('.rs8-review-side b')).map(side => side.textContent);
      if (!proposed || originals.some(value => normalize(value) === normalize(proposed))) {
        rowFailure('Excel row ' + entry.dataset.reviewRow + ': enter a genuinely different, specific Item Description. The original and matching descriptions cannot be reused.', entry.dataset.reviewRow, nameInput);
        return true;
      }
    }
    return false;
  };
  const setWorking = busy => {
    submit.disabled = busy;
    submit.textContent = busy ? 'Checking & importing...' : 'Confirm Reviewed Import';
    if (working) working.hidden = !busy;
    closeControls.forEach(button => { button.disabled = busy; });
  };
  const beginCommit = async () => {
    if (posting) return;
    if (localErrors()) return;
    if (!form.checkValidity()) { form.reportValidity(); return; }
    posting = true;
    setWorking(true);
    setStatus('Checking all reviewed products and quantities. No stock is posted if validation fails.', false);
    const controller = new AbortController();
    commitController = controller;
    let successful = false;
    try {
      const response = await fetch(form.getAttribute('action') || 'index.php', {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: {'Accept':'application/json', 'X-RS8-Bulk-Ajax':'1'},
        signal: controller.signal,
      });
      // Never interpret a redirect or an HTML error page as a confirmed import.
      const type = response.headers.get('content-type') || '';
      if (!type.toLowerCase().includes('application/json')) {
        throw new Error('The server did not confirm whether the import succeeded. Check Recent Excel Import History before retrying; your review is still here.');
      }
      const data = await response.json();
      if (controller !== commitController) return;
      if (!response.ok || !data || data.ok !== true) {
        const reason = typeof data?.message === 'string' && data.message.trim()
          ? data.message : 'The import was not accepted. Correct the highlighted details and try again.';
        const explicitRow = Number(data?.row);
        const match = reason.match(/\bRow\s+(\d+)\s*:/i);
        const row = Number.isSafeInteger(explicitRow) && explicitRow > 0 ? explicitRow : match ? Number(match[1]) : null;
        if (row) rowFailure(reason, row);
        else {
          setStatus('', false);
          if (data.field==='location_id' || reason.startsWith('Please select a warehouse')) {
            form.dispatchEvent(new CustomEvent('rs8:stock-warehouse-error',{detail:{message:reason}}));
          } else void alertError(reason,form.querySelector('[name=inventory_file]'));
        }
        return;
      }
      const destination = String(data.redirect || '');
      if (!/^index\.php\?page=products(?:&|$)/.test(destination)) {
        throw new Error('Import response did not contain a valid confirmation page. Check Recent Excel Import History before retrying.');
      }
      successful = true;
      setStatus('Import confirmed by the server. Opening your saved Product Master records.', false);
      window.location.assign(destination);
    } catch (error) {
      if (error?.name === 'AbortError') return;
      setStatus('', false);
      void alertError(error instanceof Error ? error.message : 'The server response could not be verified. Check Recent Excel Import History before retrying.');
    } finally {
      if (controller === commitController) commitController = null;
      if (!successful && form.isConnected) {
        posting = false;
        setWorking(false);
      }
    }
  };
  // This listener is loaded BEFORE the original preview listener. The original
  // preview and choice rendering still run when reviewReady is not set.
  form.addEventListener('submit', event => {
    if (form.dataset.reviewReady !== '1') return;
    event.preventDefault();
    event.stopImmediatePropagation();
    void beginCommit();
  }, true);
  entries.addEventListener('input', event => {
    const entry = event.target.closest('[data-review-row]');
    if (!entry) return;
    clearEntry(entry);
    if (status.dataset.error === '1') setStatus('Review updated. Confirm again to validate the entire import.', false);
  });
  entries.addEventListener('change', event => {
    const entry = event.target.closest('[data-review-row]');
    if (!entry) return;
    clearEntry(entry);
    if (status.dataset.error === '1') setStatus('Review updated. Confirm again to validate the entire import.', false);
  });
  form.addEventListener('rs8:modal-reset', () => {
    // The generic modal reset is only triggered by an explicit close/cancel;
    // never reset on a validation error returned by the server.
    if (commitController) commitController.abort();
    commitController = null; posting = false;
    setWorking(false);
    entries.querySelectorAll('[data-review-row]').forEach(clearEntry);
  });
})();
