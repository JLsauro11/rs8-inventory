/* RS8 v6.80 - validated, non-destructive bulk Excel duplicate review. */
(() => {
  'use strict';
  const form = document.querySelector('.rs8-direct-upload');
  if (!(form instanceof HTMLFormElement)) return;
  const panel = form.querySelector('[data-rs8-review-panel]');
  const entries = form.querySelector('[data-rs8-review-entries]');
  const message = form.querySelector('[data-rs8-review-message]');
  const button = form.querySelector('[data-import-submit]');
  const signature = form.querySelector('[name=review_signature]');
  const expiry = form.querySelector('[name=review_expires]');
  const warehouseSelect = form.querySelector('[name=location_id]');
  const warehouseError = form.querySelector('[data-import-warehouse-error]');
  const alertError = (text, field) => window.RS8ImportValidation?.show(text, field);
  if (!panel || !entries || !button || !signature || !expiry) return;
  const clearWarehouseError = () => {
    warehouseSelect?.removeAttribute('aria-invalid');
    if (warehouseError) {warehouseError.textContent=''; warehouseError.hidden=true;}
  };
  const showWarehouseError = text => {
    // Keep only the field highlight. The error itself appears as a popup,
    // not as two duplicated red messages inside the upload form.
    if (warehouseSelect) warehouseSelect.setAttribute('aria-invalid','true');
    if (warehouseError) {warehouseError.textContent=''; warehouseError.hidden=true;}
    void alertError(text,warehouseSelect);
  };
  form.addEventListener('rs8:stock-warehouse-error',event => showWarehouseError(event.detail?.message || 'Please select a warehouse before continuing.'));

  const originalLabel = button.textContent;
  let reviewGeneration = 0;
  let pendingPreview = null;
  const setMessage = (text, error = false) => {
    message.textContent = text || '';
    message.hidden = !text;
    message.dataset.error = error ? '1' : '0';
  };
  const invalidate = () => {
    reviewGeneration++;
    if(pendingPreview){pendingPreview.abort();pendingPreview=null;}
    button.disabled=false;
    delete form.dataset.reviewReady;
    delete form.dataset.reviewStatus;
    panel.hidden = true;
    entries.replaceChildren();
    signature.value = '';
    expiry.value = '';
    button.textContent = originalLabel;
    setMessage('');
    clearWarehouseError();
  };
  form.querySelectorAll('[name=inventory_file],[name=location_id]').forEach(input => input.addEventListener('change',invalidate));
  form.addEventListener('rs8:modal-reset',invalidate);
  form.addEventListener('reset',invalidate);
  window.addEventListener('pageshow',event => { if (event.persisted) invalidate(); });
  form.addEventListener('submit',async event => {
    if (form.dataset.reviewReady === '1') return; // Normal POST, revalidated on server.
    event.preventDefault();
    event.stopImmediatePropagation(); // Do not start the old posting spinner before preview.
    if (form.dataset.reviewStatus === 'choices') {
      const options = Array.from(entries.querySelectorAll('[data-review-row]'));
      if (options.some(entry => !entry.querySelector('input[type=radio]:checked'))) {
        setMessage('');
        const firstMissing=options.find(entry => !entry.querySelector('input[type=radio]:checked'));
        void alertError('Choose a duplicate decision for every flagged row before importing.',firstMissing?.querySelector('input[type=radio]'));
        return;
      }
      if (!form.checkValidity()) {form.reportValidity();return;}
      const count = options.filter(entry => entry.querySelector('input[value=skip]:checked')).length;
      const renamed = options.filter(entry => entry.querySelector('input[value=rename]:checked')).length;
      setMessage(`${options.length} reviewed: ${count} row(s) skipped, ${renamed} given unique descriptions. All accepted rows and their starting stock will post together after server validation.`);
      form.dataset.reviewReady = '1';
      // requestSubmit synchronously inside a 'submit' handler may suppress the
      // nested submit event. Defer until this submission event has finished.
      setTimeout(() => {
        if (form.dataset.reviewReady === '1' && form.isConnected && form.closest('dialog')?.open) {
          form.requestSubmit(button);
        }
      }, 0);
      return;
    }
    if (!form.checkValidity()) {form.reportValidity();return;}
    setMessage('Scanning the workbook and comparing product names. No data is being saved.');
    button.disabled = true;
    button.textContent = 'Checking for duplicates...';
    const generation=++reviewGeneration;
    const request=new AbortController();
    pendingPreview=request;
    try {
      const response = await fetch('product_import_review.php',{
        method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'},signal:request.signal
      });
      const data = await response.json();
      if(generation!==reviewGeneration || !form.closest('dialog')?.open) return;
      if(!response.ok || !data.ok) {
        const error = new Error(data.message || 'Excel review failed. Please retry.');
        error.field = data.field || null;
        throw error;
      }
      clearWarehouseError();
      signature.value = data.signature || '';
      expiry.value = String(data.expires || '');
      const issues = Array.isArray(data.issues) ? data.issues : [];
      if(!issues.length) {
        setMessage(`Validated ${data.rows} Excel row(s). No duplicate review is needed. Starting import now.`);
        form.dataset.reviewReady = '1';
        button.disabled = false;
        button.textContent = originalLabel;
        setTimeout(() => {
          if (form.dataset.reviewReady === '1' && form.isConnected && form.closest('dialog')?.open) {
            form.requestSubmit(button);
          }
        }, 0);
        return;
      }
      entries.replaceChildren();
      const qtySummary = (info) => {
        if (!info || typeof info !== 'object') return '';
        if (info.metadata_only) return `Metadata only | Category: ${info.category || 'Not assigned'}`;
        const qty = (n) => Number(n || 0).toLocaleString('en-US');
        return `Good: ${qty(info.good)} | For Packaging: ${qty(info.for_packaging)} | Damage: ${qty(info.damaged)} | Total: ${qty(info.beginning)} PCS | Category: ${info.category || 'Not assigned'}`;
      };
      for(const item of issues) {
        const article = document.createElement('section');
        article.className='rs8-review-entry';
        article.dataset.reviewRow=String(item.row);
        const heading = document.createElement('strong');
        const exact = item.kind === 'same_workbook';
        heading.textContent = exact ? 'Exact duplicate description' :
          item.kind === 'archived_catalog' ? 'Archived product match' :
          item.kind === 'stock_recorded' ? 'Existing product already has stock activity' : 'Possible duplicate description';
        article.append(heading);
        const compare = document.createElement('div');
        compare.className='rs8-review-compare';
        const createSide = (title,name,values) => {
          const side=document.createElement('div');
          side.className='rs8-review-side';
          const label=document.createElement('span');label.className='rs8-review-side-label';label.textContent=title;
          const product=document.createElement('b');product.textContent=name || 'Unknown product';
          side.append(label,product);
          const stock=qtySummary(values);
          if(stock){const details=document.createElement('small');details.textContent=stock;side.append(details);}
          return side;
        };
        compare.append(
          createSide(`Uploaded Excel row ${item.row}`,item.name,item.values),
          createSide(item.source || 'Matching product',item.other,item.other_values)
        );
        article.append(compare);
        const note=document.createElement('p');
        note.textContent=exact
          ? 'Both rows have the same product identity. Compare their quantities and keep only one, unless these are truly different products with uniquely identified descriptions.'
          : item.kind==='similar_workbook' || item.kind==='similar_catalog'
            ? 'These names look similar. Check the actual model, variant, size and product before choosing.'
            : 'This existing record cannot be registered again with the same identity. You may skip the row; review the original record separately if it needs changes.';
        article.append(note);
        const choices = document.createElement('div');
        choices.className='rs8-review-options';
        const addChoice = (value,labelText) => {
          const label=document.createElement('label');
          const input=document.createElement('input');
          input.type='radio';input.name=`review_decisions[${item.row}]`;input.value=value;input.required=true;
          label.append(input,document.createTextNode(labelText));
          choices.append(label);
          return input;
        };
        if(item.distinct_allowed) addChoice('distinct','Not duplicate - keep as distinct product');
        addChoice('skip','Duplicate - skip this row and its stock');
        let renameInput=null;
        if(exact) {
          const renamed=addChoice('rename','Not duplicate - use a unique Item Description');
          const renameWrap=document.createElement('label');
          renameWrap.className='rs8-review-rename';
          const renameLabel=document.createElement('span');
          renameLabel.textContent='Unique Item Description for Excel row '+item.row;
          renameInput=document.createElement('input');
          renameInput.type='text';renameInput.maxLength=240;
          renameInput.name=`review_names[${item.row}]`;
          renameInput.placeholder='Enter the actual variant, model, or size';
          renameInput.autocomplete='off';
          renameInput.disabled=true;
          renameWrap.append(renameLabel,renameInput);
          choices.append(renameWrap);
          choices.addEventListener('change', () => {
            const enabled=renamed.checked;
            renameInput.disabled=!enabled;
            renameInput.required=enabled;
            if(enabled)renameInput.focus({preventScroll:true});
          });
        }
        article.append(choices);
        if(!item.distinct_allowed && !exact) {
          const warning=document.createElement('small');
          warning.textContent='This item cannot be imported as a new product with the existing name. Correct the workbook or skip this row.';
          article.append(warning);
        }
        entries.append(article);
      }
      panel.hidden=false;
      form.dataset.reviewStatus='choices';
      button.textContent='Confirm Reviewed Import';
      setMessage(`${issues.length} item(s) need verification. Compare each pair and choose Skip or Not Duplicate (with a unique description for exact matches). No stock has been posted.`);
      panel.scrollIntoView({block:'nearest',behavior:'smooth'});
    } catch (error) {
      if(generation!==reviewGeneration || error?.name==='AbortError')return;
      const errorText=error instanceof Error ? error.message : 'Excel validation failed. Please retry.';
      if(error?.field==='location_id' || errorText.startsWith('Please select a warehouse')) showWarehouseError(errorText);
      else void alertError(errorText,form.querySelector('[name=inventory_file]'));
      setMessage('');
      form.dataset.reviewStatus='';
      signature.value='';expiry.value='';
      button.textContent=originalLabel;
    } finally {
      if(pendingPreview===request)pendingPreview=null;
      // Once a real POST begins, preserve the original double-submit guard.
      if(generation===reviewGeneration && form.dataset.reviewReady !== '1') button.disabled=false;
    }
  },true);
})();
