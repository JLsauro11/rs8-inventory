/* RS8 v6.81: duplicate verification for SINGLE manual Product & Beginning Stock.
 * Browser decisions are advisory. PHP re-validates the signed entry in the
 * catalog transaction and rejects exact duplicates and changed stock fields.
 */
(() => {
  'use strict';
  const form = document.querySelector('form[data-modal-action="product_save"]');
  if (!(form instanceof HTMLFormElement)) return;
  const panel = form.querySelector('[data-manual-review-panel]');
  const message = form.querySelector('[data-manual-review-message]');
  const candidate = form.querySelector('[data-manual-review-candidate]');
  const details = form.querySelector('[data-manual-review-detail]');
  const choices = form.querySelector('[data-manual-review-choices]');
  const signature = form.querySelector('[name="manual_review_signature"]');
  const expires = form.querySelector('[name="manual_review_expires"]');
  const decision = form.querySelector('[name="manual_review_choice"]');
  const button = form.querySelector('button[type="submit"]');
  if (!panel || !message || !candidate || !details || !choices || !signature || !expires || !decision || !button) return;

  const originalLabel = '+ Add Product & Beginning Stock';
  let reviewGeneration=0;
  let pendingPreview=null;
  const modalStillOpen=()=>!form.__rs8OpenModal || form.dataset.rs8ModalOpen==='1';
  const isNew = () => String(form.querySelector('[name="id"]')?.value || '0') === '0' && (form.querySelector('[name="entry_mode"]')?.value || 'new') === 'new';
  const notify = (value, isError=false) => {
    message.textContent=value || '';
    message.dataset.error=isError?'1':'0';
    message.hidden=!value;
  };
  const invalidate = () => {
    reviewGeneration++;
    if(pendingPreview){pendingPreview.abort();pendingPreview=null;}
    button.disabled=false;
    delete form.dataset.manualReviewReady;
    delete form.dataset.manualReviewState;
    signature.value='';expires.value='';decision.value='';
    panel.hidden=true;
    choices.replaceChildren();
    candidate.textContent='';details.textContent='';
    notify('');
    if(isNew())button.textContent=originalLabel;
  };
  const choiceControl = (value,labelText) => {
    const label = document.createElement('label');
    const input = document.createElement('input');
    input.type='radio';input.name='manual_review_decision';input.value=value;
    label.append(input,document.createTextNode(labelText));
    choices.append(label);
  };
  form.addEventListener('reset',invalidate);
  form.addEventListener('rs8:modal-reset',invalidate);
  form.addEventListener('input',event => {
    if(!panel.contains(event.target)) invalidate();
  });
  form.addEventListener('change',event => {
    if(!panel.contains(event.target)) invalidate();
  });
  window.addEventListener('pageshow',event => {if(event.persisted)invalidate();});

  form.addEventListener('submit',async event => {
    if(!isNew()) return; // Existing-product opening and metadata-only Edit have their own server validation.
    if(form.dataset.manualReviewReady==='1')return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if(!form.checkValidity()) {form.reportValidity();return;}

    if(form.dataset.manualReviewState==='choices') {
      const selected=choices.querySelector('input[name="manual_review_decision"]:checked');
      if(!selected) {
        notify('Choose Distinct Product or Duplicate before continuing.',true);
        panel.scrollIntoView({block:'nearest',behavior:'smooth'});
        return;
      }
      if(selected.value==='duplicate') {
        // Intentionally do NOT POST: no Product Master or beginning stock changes.
        form.reset();
        notify('Duplicate confirmed. No product or beginning stock was saved. Enter another product or close the form.');
        form.querySelector('[name="name"]')?.focus({preventScroll:true});
        return;
      }
      if(selected.value!=='distinct') {
        notify('Invalid duplicate decision. Please validate again.',true);return;
      }
      decision.value='distinct';
      form.dataset.manualReviewReady='1';
      button.textContent='Save verified distinct product';
      // Defer resubmission until the current submit event finishes. Native
      // form submission suppresses recursive requestSubmit in the same event.
      const generation=reviewGeneration;
      window.setTimeout(() => {if(generation===reviewGeneration&&modalStillOpen())form.requestSubmit(button);}, 0);
      return;
    }
    button.disabled=true;
    button.textContent='Checking for duplicates...';
    notify('Checking Product Master for exact matches and possible misspellings. No stock is being saved.');
    const generation=++reviewGeneration;
    const request=new AbortController();
    pendingPreview=request;
    try {
      const response=await fetch('product_manual_review.php',{
        method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'},signal:request.signal
      });
      const result=await response.json();
      if(generation!==reviewGeneration||!modalStillOpen())return;
      if(!response.ok || !result.ok)throw new Error(result.message || 'Manual product verification failed.');
      signature.value=result.signature || '';
      expires.value=String(result.expires || '');
      if(!result.issue) {
        decision.value='no_conflict';
        form.dataset.manualReviewReady='1';
        button.disabled=false;
        button.textContent='Saving verified product...';
        // The preview may resolve before the browser finishes the original
        // submit event; schedule a fresh, validated submit on the next task.
        const generation=reviewGeneration;
      window.setTimeout(() => {if(generation===reviewGeneration&&modalStillOpen())form.requestSubmit(button);}, 0);
        return;
      }
      const item=result.issue;
      candidate.textContent=String(item.other || 'Existing product');
      const isSimilar=item.kind==='possible_duplicate';
      details.textContent=isSimilar
        ? 'The entered description is similar to this existing product. Compare the full size, variant, model and spelling. Choose whether they represent different physical products.'
        : item.kind==='archived'
          ? 'This exact product identity is archived. Reactivate or edit that existing record instead of creating it again.'
          : 'An existing product has the same normalized Item Description. The unique Product Master identity cannot be created twice.';
      choices.replaceChildren();
      if(item.distinct_allowed)choiceControl('distinct','Distinct Product — create a new item with its own beginning stock');
      choiceControl('duplicate','Duplicate — do not create a product or post starting stock');
      panel.hidden=false;
      form.dataset.manualReviewState='choices';
      button.textContent=isSimilar?'Confirm duplicate decision':'Keep existing product';
      notify(isSimilar
        ? 'Review this possible duplicate. Nothing has been posted. Exact matches cannot be approved as distinct.'
        : 'Exact or archived identity found. A duplicate cannot be saved. You can choose Duplicate to cancel this entry.',
        !isSimilar);
      panel.scrollIntoView({block:'nearest',behavior:'smooth'});
    } catch(error) {
      if(generation!==reviewGeneration||error?.name==='AbortError')return;
      invalidate();
      notify(error instanceof Error?error.message:'Manual product validation failed. Please retry.',true);
    } finally {
      if(pendingPreview===request)pendingPreview=null;
      if(generation===reviewGeneration)button.disabled=false;
    }
  },true);
})();
