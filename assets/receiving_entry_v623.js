'use strict';
/* RS8 v6.27 - two exclusive Receiving entry methods. The upload confirmation
 * checkbox validates/prepares Upload-only rows in receipt_v611.js; the create
 * button is never enabled for incomplete or stale data. No stock posts here.
 */
document.addEventListener('DOMContentLoaded',()=>{
  const root=document.querySelector('[data-rs8-receiving-entry]');
  if(!root)return;
  const form=root.closest('form');if(!form)return;
  const modeField=root.querySelector('[data-rs8-receiving-mode]');
  const panels={upload:root.querySelector('[data-rs8-receiving-panel="upload"]'),manual:root.querySelector('[data-rs8-receiving-panel="manual"]')};
  const tabs=Array.from(root.querySelectorAll('[data-rs8-mode-tab]'));
  const manualLines=root.querySelector('#receiving-lines');
  const uploadLines=root.querySelector('#receiving-upload-lines');
  // Receiving Upload has one visible product review: the OCR verification cards.
  // Keep the cloned stock-condition lines submitted, but never show them again.
  function keepUploadPayloadHidden(){
    if(!uploadLines)return;
    uploadLines.hidden=true;
    uploadLines.setAttribute('aria-hidden','true');
  }
  keepUploadPayloadHidden();
  const template=root.querySelector('#receiving-line-template');
  const receipt=panels.upload?.querySelector('[data-rs8-receipt-widget]');
  const file=receipt?.querySelector('[data-rs8-receipt-file]');
  const verified=receipt?.querySelector('[data-rs8-receipt-verified]');
  const pagesVerified=receipt?.querySelector('[data-rs8-pages-verified]');
  const confirmed=receipt?.querySelector('[data-rs8-review-confirm]');
  const audit=receipt?.querySelector('[data-rs8-receipt-audit]');
  const docCount=receipt?.querySelector('[data-rs8-document-line-count]');
  const feedback=root.querySelector('[data-rs8-upload-lines-feedback]');
  const resetButtons=Array.from(root.querySelectorAll('[data-rs8-reset-entry]'));
  const manualConfirmation=root.querySelector('[data-rs8-manual-confirm]');
  const location=form.querySelector('select[name="location_id"]');
  const lockMessage=root.querySelector('[data-rs8-mode-lock-message]');
  const submitButtons=Array.from(root.querySelectorAll('.rs8-receiving-submit'));
  const hasDraft=!!form.querySelector('[name="receipt_draft_id"]');
  // Disabled transaction buttons remain a safety control. A separate button
  // lets the operator see every blocker immediately in one centered popup.
  const checkButtons={};
  for(const [mode,panel] of Object.entries(panels)){
    const notice=panel?.querySelector('[data-rs8-submit-readiness]');
    if(!notice)continue;
    const button=document.createElement('button');
    button.type='button';button.className='rs8-entry-view-checks';button.hidden=true;
    button.textContent='View all required fixes';
    notice.insertAdjacentElement('afterend',button);checkButtons[mode]=button;
    button.addEventListener('click',()=>{
      const reasons=mode==='upload'?uploadBlockers():manualBlockers();
      if(reasons.length)void window.RS8EntryFeedback?.error(reasons,{form,title:'Receiving: required fixes'});
    });
  }
  const validInteger=value=>/^[1-9][0-9]*$/.test(String(value??'').trim()) && Number(value)<=999999999;
  const replacementMode=root.dataset.rs8ReplacementMode||'';
  let lockedMode=replacementMode||(hasDraft?'upload':null);
  let clearing=false;

  function setFieldsEnabled(panel,enabled){
    panel?.querySelectorAll('input,select,textarea,button').forEach(el=>{el.disabled=!enabled;});
  }
  function setPostedLinesEnabled(container,enabled){
    container?.querySelectorAll('select[name="product_id[]"],input[name="qty[]"]').forEach(el=>{el.disabled=!enabled;});
  }
  function resetManualLines(){
    const block=template?.content.querySelector('.item-line');
    if(block&&manualLines)manualLines.replaceChildren(block.cloneNode(true));
  }
  function manualReady(){
    const ref=panels.manual?.querySelector('[name="manual_ref"]')?.value.trim()||'';
    const date=panels.manual?.querySelector('[name="manual_document_date"]')?.value||'';
    const validDate=/^\d{4}-\d{2}-\d{2}$/.test(date)&&!Number.isNaN(Date.parse(date));
    const rows=Array.from(manualLines?.querySelectorAll('.item-line')||[]);
    return !hasDraft && !!location?.value && manualConfirmation?.checked===true && ref.length>=3 &&
      validDate && rows.length>0 && rows.length<=250 && rows.every(row=>{
        const product=row.querySelector('select[name="product_id[]"]');
        const qty=row.querySelector('input[name="qty[]"]');
        return product?.value && validInteger(qty?.value) && !window.RS8QualityUI?.validateRow(row,location?.value,true);
      });
  }
  function uploadBlockers(){
    const reasons=[];
    if(!location?.value)reasons.push('Select a warehouse / location.');
    if(!(panels.upload?.querySelector('[name="supplier"]')?.value||'').trim())reasons.push('Enter the Supplier Name.');
    if(!file?.files?.length&&!hasDraft)reasons.push('Upload an Invoice or Packing Slip.');
    if(!['invoice','packing_slip'].includes(receipt?.querySelector('[data-rs8-receipt-type]')?.value||''))reasons.push('Scan a recognizable document type.');
    if((receipt?.querySelector('[data-rs8-receipt-ref]')?.value.trim()||'').length<3)reasons.push('Verify the document reference.');
    const date=receipt?.querySelector('[data-rs8-upload-document-date]')?.value||'';
    if(!/^\d{4}-\d{2}-\d{2}$/.test(date)||Number.isNaN(Date.parse(date)))reasons.push('Scan a valid document date.');
    const rows=Array.from(receipt?.querySelectorAll('[data-rs8-review-row]')||[]);
    if(!rows.length)reasons.push('Scan the product lines.');
    else if(rows.length>250||Number(docCount?.value)!==rows.length)reasons.push('Reconcile the product-line count.');
    if(rows.some(row=>row.dataset.invalid!=='no'))reasons.push('Resolve the product match, quantity, or BOX/PCS values.');
    if(receipt?.querySelector('[data-rs8-reconciliation]')?.classList.contains('is-unresolved'))reasons.push('Complete the document-line verification.');
    const pageWarning=receipt?.querySelector('[data-rs8-page-warning]');
    if(pageWarning&&!pageWarning.hidden)reasons.push('Attach all required document pages.');
    const error=receipt?.querySelector('[data-rs8-receipt-status]');
    if(error&&!error.hidden&&error.classList.contains('rs8-receipt-error'))reasons.push('Resolve the scan error.');
    if(!confirmed?.checked || verified?.value!=='yes' || pagesVerified?.value!=='yes')reasons.push('Check the final verification checkbox.');
    let records=[];
    try{records=JSON.parse(audit?.value||'');}catch(_){records=[];}
    const posted=Array.from(uploadLines?.querySelectorAll('.item-line')||[]);
    if(rows.length&&(!Array.isArray(records)||records.length<rows.length||records.length>rows.length*3||posted.length!==records.length||
       posted.some(row=>!row.querySelector('select[name="product_id[]"]')?.value ||
       !validInteger(row.querySelector('input[name="qty[]"]')?.value) ||
       !!window.RS8QualityUI?.validateRow(row,location?.value,true))))reasons.push('Complete the verified quantities and Good / For Packaging / Damaged destinations.');
    return [...new Set(reasons)];
  }
  function manualBlockers(){
    const reasons=[];
    if(!location?.value)reasons.push('Select a warehouse / location.');
    if(!(panels.manual?.querySelector('[name="supplier"]')?.value||'').trim())reasons.push('Enter the Supplier Name.');
    if(hasDraft)reasons.push('Resume an approved product request using Document Upload.');
    const ref=panels.manual?.querySelector('[name="manual_ref"]')?.value.trim()||'';
    if(ref.length<3)reasons.push('Enter the document reference.');
    const date=panels.manual?.querySelector('[name="manual_document_date"]')?.value||'';
    if(!/^\d{4}-\d{2}-\d{2}$/.test(date)||Number.isNaN(Date.parse(date)))reasons.push('Enter a valid document date.');
    const rows=Array.from(manualLines?.querySelectorAll('.item-line')||[]);
    if(!rows.length||rows.length>250||rows.some(row=>!row.querySelector('select[name="product_id[]"]')?.value ||
       !validInteger(row.querySelector('input[name="qty[]"]')?.value)))reasons.push('Select all products and enter valid PCS quantities.');
    if(rows.some(row=>!!window.RS8QualityUI?.validateRow(row,location?.value,true)))reasons.push('Verify the Good default bin and the automatic For Packaging / Damaged bin for the selected warehouse.');
    if(!manualConfirmation?.checked)reasons.push('Check the manual verification checkbox.');
    return reasons;
  }
  function updateSubmit(){
    const mode=modeField.value;
    const reasons=mode==='upload'?uploadBlockers():manualBlockers();
    const ready=reasons.length===0;
    for(const button of submitButtons){
      const active=!!button.closest(`[data-rs8-receiving-panel="${mode}"]`);
      button.disabled=!(active&&ready);
      button.setAttribute('aria-disabled',button.disabled?'true':'false');
      button.title=button.disabled?reasons.join(' '):'';
    }
    const feedback=root.querySelector(`[data-rs8-receiving-panel="${mode}"] [data-rs8-submit-readiness]`);
    if(checkButtons[mode])checkButtons[mode].hidden=ready;
    if(feedback){
      feedback.hidden=ready;
      feedback.textContent=ready?'':'Before creating: '+reasons.slice(0,2).join(' ')+(reasons.length>2?` (${reasons.length-2} other checks pending)`:'');
      feedback.classList.toggle('is-ready',ready);
    }
    setPostedLinesEnabled(uploadLines,mode==='upload'&&verified?.value==='yes');
    setPostedLinesEnabled(manualLines,mode==='manual');
    return ready;
  }
  function updateTabs(){
    for(const tab of tabs){
      const tabMode=tab.dataset.rs8ModeTab;
      const active=tabMode===modeField.value;
      tab.setAttribute('aria-selected',active?'true':'false');
      tab.tabIndex=active?0:-1;
      const blocked=!!lockedMode&&tabMode!==lockedMode;
      tab.disabled=blocked;
      tab.setAttribute('aria-disabled',blocked?'true':'false');
      tab.title=blocked?(replacementMode?'Use the original entry method for this replacement.':'Reset the current unsaved entry to switch methods.'):'';
    }
    if(lockMessage){
      lockMessage.hidden=!lockedMode||hasDraft;
      lockMessage.textContent=replacementMode?'Replacement uses the original entry method. The other method is unavailable.':!lockedMode||hasDraft?'':lockedMode==='upload'?
        'Upload entry in progress. Reset Entry to use Single Manual Input.':
        'Manual entry in progress. Reset Entry to use Document Upload.';
    }
  }
  function toggleMode(mode){
    if(!panels[mode]||(lockedMode&&mode!==lockedMode))return false;
    modeField.value=mode;
    for(const [key,panel] of Object.entries(panels)){
      const active=key===mode;
      panel.hidden=!active;
      setFieldsEnabled(panel,active);
    }
    updateTabs();
    updateSubmit();
    root.dispatchEvent(new CustomEvent('rs8:receiving-mode-change',{detail:{mode}}));
    return true;
  }
  function lock(mode){
    if(clearing||hasDraft||lockedMode)return;
    lockedMode=mode;updateTabs();updateSubmit();
  }
  root.addEventListener('change',event=>{
    const element=event.target;
    if(!(element instanceof Element))return;
    if(element.closest('[data-rs8-receiving-panel="upload"]')){
      if(element.matches('input[type="file"]')&&element.files?.length)lock('upload');
      else if(element.matches('select,input,textarea')&&String(element.value||'').trim())lock('upload');
    }
    if(element.closest('[data-rs8-receiving-panel="manual"]')){
      if(element.matches('select,input,textarea')&&String(element.value||'').trim())lock('manual');
      // Any change to the manually entered data needs a fresh confirmation.
      if(element!==manualConfirmation && manualConfirmation?.checked)manualConfirmation.checked=false;
    }
    updateSubmit();
  });
  root.addEventListener('input',event=>{
    const element=event.target;
    if(!(element instanceof Element))return;
    if(element.closest('[data-rs8-receiving-panel="manual"]')){
      if(String(element.value||'').trim())lock('manual');
      if(element!==manualConfirmation&&manualConfirmation?.checked)manualConfirmation.checked=false;
    }
    if(element.closest('[data-rs8-receiving-panel="upload"]') &&
      element.matches('textarea,input:not([type="hidden"]):not([type="file"])') && String(element.value||'').trim())lock('upload');
    updateSubmit();
  });
  root.addEventListener('click',event=>{
    const target=event.target;
    if(!(target instanceof Element))return;
    if(target.closest('[data-rs8-receiving-panel="manual"] [data-add-line]')){
      lock('manual');if(manualConfirmation)manualConfirmation.checked=false;
    }
    if(target.closest('[data-rs8-receiving-panel="manual"] [data-remove-line]')){
      if(manualConfirmation)manualConfirmation.checked=false;
    }
    if(target.closest('[data-rs8-receiving-panel="upload"] [data-rs8-add-review-line]'))lock('upload');
    // Other scripts may add or remove lines in their click handlers.
    queueMicrotask(updateSubmit);
  });
  tabs.forEach(tab=>{
    tab.addEventListener('click',()=>toggleMode(tab.dataset.rs8ModeTab));
    tab.addEventListener('keydown',event=>{
      if(!['ArrowLeft','ArrowRight'].includes(event.key))return;
      event.preventDefault();
      const target=tabs.find(item=>item.dataset.rs8ModeTab!==tab.dataset.rs8ModeTab&&!item.disabled);
      if(target&&toggleMode(target.dataset.rs8ModeTab))target.focus();
    });
  });
  root.addEventListener('rs8:receipt-invalidated',()=>{
    if(feedback){feedback.hidden=true;feedback.textContent='';}
    // Invalidated OCR rows must not be submitted or become visible.
    keepUploadPayloadHidden();
    setPostedLinesEnabled(uploadLines,false);
    updateSubmit();
  });
  root.addEventListener('rs8:receipt-status-changed',updateSubmit);
  root.addEventListener('rs8:receipt-applied',event=>{
    if(modeField.value!=='upload')return;
    lock('upload');
    // OCR has already checked the products and their Good/For Packaging/Damaged split.
    // Preserve the generated form fields for the backend, not a second UI step.
    keepUploadPayloadHidden();
    if(feedback){
      const n=Number(event.detail?.lines)||0;
      feedback.textContent=`${n} scanned product line${n===1?'':'s'} verified. Quality destinations are assigned automatically. Complete the entry to post stock (Admin/Supervisor) or submit for approval (Admin Officer).`;
      feedback.hidden=false;
    }
    window.RS8QualityUI?.refresh?.(form);
    updateSubmit();
  });
  // React to async OCR DOM updates and dynamic manual rows without polling.
  if(typeof MutationObserver==='function'){
    const observer=new MutationObserver(updateSubmit);
    if(manualLines)observer.observe(manualLines,{childList:true,subtree:false});
    if(uploadLines)observer.observe(uploadLines,{childList:true,subtree:false});
  }
  location?.addEventListener('change',()=>{
    if(manualConfirmation?.checked)manualConfirmation.checked=false;
    // Upload verification is revoked by a warehouse change (different source).
    if(verified?.value==='yes')receipt?.dispatchEvent(new CustomEvent('rs8:receipt-warehouse-changed'));
    updateSubmit();
  });
  function clearUnsavedEntry(){
    if(hasDraft)return; // an approved server-side Product Request is not disposable
    clearing=true;
    receipt?.dispatchEvent(new CustomEvent('rs8:receipt-clear'));
    form.reset();form.noValidate=false;
    form.querySelectorAll('[name="receipt_intake_payload"],[name="receipt_direction"]').forEach(el=>el.remove());
    const action=form.querySelector('[name="action"]');if(action)action.value='receiving_create';
    uploadLines?.replaceChildren();resetManualLines();
    keepUploadPayloadHidden();
    if(audit)audit.value='';if(verified)verified.value='';
    if(manualConfirmation)manualConfirmation.checked=false;
    if(feedback){feedback.hidden=true;feedback.textContent='';}
    lockedMode=replacementMode||null;clearing=false;
    toggleMode(replacementMode||'upload');
    updateSubmit();
  }
  resetButtons.forEach(button=>button.addEventListener('click',()=>{
    void window.RS8EntryConfirm?.confirmReset('receiving').then(approved=>{if(approved)clearUnsavedEntry();});
  }));
  form.addEventListener('rs8:modal-close',clearUnsavedEntry);
  form.addEventListener('submit',event=>{
    // Disabled buttons are UX; the validator below is still authoritative for
    // Enter-key submits and scripts that dispatch a submit event.
    if(!updateSubmit()){
      event.preventDefault();
      const reasons=modeField.value==='upload'?uploadBlockers():manualBlockers();
      if(window.RS8EntryFeedback?.error){
        void window.RS8EntryFeedback.error(reasons,{form,title:'Cannot create receiving entry'});
      }else if(modeField.value==='upload'){
        const status=receipt?.querySelector('[data-rs8-receipt-status]');
        if(status){status.hidden=false;status.classList.add('rs8-receipt-error');
          status.textContent=reasons.join(' ');}
      }
      return;
    }
    if(modeField.value==='manual'){
      setPostedLinesEnabled(uploadLines,false);setPostedLinesEnabled(manualLines,true);
    }else{
      setPostedLinesEnabled(manualLines,false);setPostedLinesEnabled(uploadLines,true);
    }
  },true);
  toggleMode(replacementMode||'upload');
});
