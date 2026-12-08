'use strict';
/* Releasing entry UI has two exclusive input methods.
 * v6.67 prechecked Admin/Supervisor entries dispatch directly upon verified handover; Admin Officer entries wait for approval.
 * Historical requests retain request -> approval -> pick -> DR -> dispatch -> POD.
 */
document.addEventListener('DOMContentLoaded',()=>{
  const root=document.querySelector('[data-rs8-releasing-entry]');
  if(!root)return;
  const form=root.closest('form');if(!form)return;
  const modeField=root.querySelector('[data-rs8-release-mode]');
  const panels={upload:root.querySelector('[data-rs8-release-panel="upload"]'),manual:root.querySelector('[data-rs8-release-panel="manual"]')};
  const tabs=Array.from(root.querySelectorAll('[data-rs8-release-tab]'));
  const receipt=panels.upload.querySelector('[data-rs8-receipt-widget]');
  const uploadLines=panels.upload.querySelector('#outbound-lines');
  const manualLines=panels.manual.querySelector('#outbound-manual-lines');
  // OCR allocations are submitted without displaying duplicate product cards.
  const manualTemplate=root.querySelector('#outbound-manual-line-template');
  const verified=receipt?.querySelector('[data-rs8-receipt-verified]');
  const pagesVerified=receipt?.querySelector('[data-rs8-pages-verified]');
  const confirmed=receipt?.querySelector('[data-rs8-review-confirm]');
  const file=receipt?.querySelector('[data-rs8-receipt-file]');
  const count=receipt?.querySelector('[data-rs8-document-line-count]');
  const audit=receipt?.querySelector('[data-rs8-receipt-audit]');
  const manualConfirmed=panels.manual.querySelector('[data-rs8-release-manual-confirm]');
  const location=form.querySelector('[name="location_id"]');
  const customer=()=>panels[modeField.value]?.querySelector('[name="customer"]');
  const notes=Array.from(root.querySelectorAll('textarea[name="notes"]'));
  const buttons=Array.from(root.querySelectorAll('.rs8-release-submit'));
  const hint=root.querySelector('[data-rs8-release-lock-message]');
  const hasDraft=!!form.querySelector('[name="receipt_draft_id"]');
  const checkButtons={};
  for(const [mode,panel] of Object.entries(panels)){
    const notice=panel?.querySelector('[data-rs8-release-readiness]');
    if(!notice)continue;
    const button=document.createElement('button');
    button.type='button';button.className='rs8-entry-view-checks';button.hidden=true;
    button.textContent='View all required fixes';
    notice.insertAdjacentElement('afterend',button);checkButtons[mode]=button;
    button.addEventListener('click',()=>{
      const reasons=blockers();
      if(reasons.length)void window.RS8EntryFeedback?.error(reasons,{form,title:'Releasing: required fixes'});
    });
  }
  const replacementMode=root.dataset.rs8ReplacementMode||'';
  let locked=replacementMode||(hasDraft?'upload':null),clearing=false;
  const integer=v=>/^[1-9][0-9]*$/.test(String(v??'').trim())&&Number(v)<=999999999;
  const unique=arr=>Array.from(new Set(arr));
  const lineInputs=container=>Array.from(container?.querySelectorAll(':scope > .item-line')||[]);
  const validLine=row=>{
    const pid=row.querySelector('select[name="product_id[]"]');
    const qty=row.querySelector('input[name="qty[]"]');
    const bin=row.querySelector('select[name="bin_id[]"]');
    if(!pid?.value||!integer(qty?.value)||!bin?.value||!location?.value)return false;
    const selected=bin.selectedOptions[0];
    return selected?.dataset.locationId===location.value&&!selected.disabled&&!window.RS8QualityUI?.validateRow(row,location?.value,false);
  };
  function enablePanel(panel,enabled){
    panel?.querySelectorAll('input,textarea,select,button').forEach(el=>{el.disabled=!enabled;});
  }
  function lockedFields(container,enabled){
    container?.querySelectorAll('select[name="product_id[]"],input[name="qty[]"],select[name="bin_id[]"]').forEach(el=>{el.disabled=!enabled;});
  }
  function blockers(){
    const errors=[];
    if(!location?.value)errors.push('Select a warehouse.');
    if(!(customer()?.value||'').trim())errors.push(modeField.value==='upload'?'Scan a readable Ship To customer name.':'Enter the Customer Name.');
    if(modeField.value==='manual' && (panels.manual?.querySelector('input[name="manual_ref"]')?.value.trim()||'').length<3)errors.push('Enter the Document / PO / DR Reference.');
    const isUpload=modeField.value==='upload';
    const current=lineInputs(isUpload?uploadLines:manualLines);
    if(!current.length)errors.push(isUpload?'Verify all scanned items before releasing.':'Add at least one product.');
    if(current.length && !current.some(row=>row.querySelector('[data-rs8-condition]')?.value==='good'))errors.push('Include at least one Good line to release; non-sellable-only moves belong in Stock Transfers.');
    else if(current.length>(isUpload?750:250)||current.some(row=>!validLine(row)))errors.push(isUpload?'Review each scanned product and quantity. The configured warehouse Available bin must be valid.':'Verify product, PCS, source pick bin, condition and automatic For Packaging / Damage bin.');
    if(isUpload){
      if(!file?.files?.length&&!hasDraft)errors.push('Upload the Invoice or Packing Slip.');
      const docDate=receipt?.querySelector('[data-rs8-upload-document-date]')?.value||'';
      if(!hasDraft&&!/^20\d{2}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/.test(docDate))errors.push('Verify the original Invoice or Packing Slip Document Date.');
      if(verified?.value!=='yes'||pagesVerified?.value!=='yes'||!confirmed?.checked)errors.push('Verify and apply all scanned items.');
      const rows=Array.from(receipt?.querySelectorAll('[data-rs8-review-row]')||[]);
      if(!rows.length||Number(count?.value)!==rows.length||rows.some(row=>row.dataset.invalid!=='no'))errors.push('Resolve all scanned product, quantity and completeness checks.');
      const pageWarning=receipt?.querySelector('[data-rs8-page-warning]');
      if(pageWarning&&!pageWarning.hidden)errors.push('Attach all document pages.');
      const status=receipt?.querySelector('[data-rs8-receipt-status]');
      if(status&&!status.hidden&&status.classList.contains('rs8-receipt-error'))errors.push('Resolve the document scan error.');
      let details=[];try{details=JSON.parse(audit?.value||'');}catch(_){details=[];}
      const posted=lineInputs(uploadLines);
      if(!details.length||details.length<rows.length||details.length>rows.length*3||details.length!==posted.length)errors.push('Apply reviewed Good, For Packaging and Damage allocations to release lines.');
    }else{
      if(hasDraft)errors.push('Resume the approved Product Request through Document Upload.');
      if(!manualConfirmed?.checked)errors.push('Check the manual verification checkbox.');
    }
    return unique(errors);
  }
  function update(){
    const reasons=blockers(),ready=reasons.length===0;
    buttons.forEach(button=>{
      const active=!!button.closest(`[data-rs8-release-panel="${modeField.value}"]`);
      button.disabled=!(active&&ready);
      button.setAttribute('aria-disabled',button.disabled?'true':'false');
      button.title=button.disabled?reasons.join(' '):'';
    });
    const label=panels[modeField.value]?.querySelector('[data-rs8-release-readiness]');
    if(checkButtons[modeField.value])checkButtons[modeField.value].hidden=ready;
    if(label){label.hidden=ready;label.textContent=ready?'':'Before submitting: '+reasons.slice(0,2).join(' ')+(reasons.length>2?` (${reasons.length-2} other checks pending)`:'');}
    lockedFields(uploadLines,modeField.value==='upload'&&verified?.value==='yes');
    lockedFields(manualLines,modeField.value==='manual');
    return ready;
  }
  function updateTabs(){
    tabs.forEach(tab=>{
      const chosen=tab.dataset.rs8ReleaseTab===modeField.value;
      tab.setAttribute('aria-selected',chosen?'true':'false');
      tab.tabIndex=chosen?0:-1;
      tab.disabled=!!locked&&tab.dataset.rs8ReleaseTab!==locked;
    });
    if(hint){hint.hidden=!locked||hasDraft;hint.textContent=replacementMode?'Replacement uses the original entry method. The other method is unavailable.':!locked||hasDraft?'':
      locked==='upload'?'Document upload in progress. Reset Entry to use Single Manual Input.':
      'Manual entry in progress. Reset Entry to upload a document.';}
  }
  function showMode(mode){
    if(!panels[mode]||(locked&&mode!==locked))return false;
    modeField.value=mode;
    Object.entries(panels).forEach(([key,panel])=>{
      const active=key===mode;panel.hidden=!active;enablePanel(panel,active);
    });
    updateTabs();update();return true;
  }
  function lock(mode){if(!locked&&!clearing){locked=mode;updateTabs();}}
  function resetManual(){
    const blank=manualTemplate?.content.querySelector('.item-line');
    if(blank)manualLines.replaceChildren(blank.cloneNode(true));
  }
  function clear(){
    if(hasDraft)return;
    clearing=true;
    receipt?.dispatchEvent(new CustomEvent('rs8:receipt-clear'));
    form.reset();
    form.querySelectorAll('[name="receipt_intake_payload"],[name="receipt_direction"]').forEach(el=>el.remove());
    uploadLines.replaceChildren(); resetManual();
    if(manualConfirmed)manualConfirmed.checked=false;
    if(audit)audit.value='';if(verified)verified.value='';
    uploadLines.hidden=true;uploadLines.setAttribute('aria-hidden','true');
    locked=replacementMode||null;clearing=false;showMode(replacementMode||'upload');update();
  }
  tabs.forEach(tab=>tab.addEventListener('click',()=>showMode(tab.dataset.rs8ReleaseTab)));
  root.addEventListener('change',e=>{
    const target=e.target;
    if(!(target instanceof Element))return;
    if(target.closest('[data-rs8-release-panel="upload"]')){
      if(target.matches('input[type="file"]')&&target.files?.length)lock('upload');
      else if(target.matches('select,input,textarea')&&String(target.value||'').trim())lock('upload');
    }
    if(target.closest('[data-rs8-release-panel="manual"]')){
      if(target.matches('select,input,textarea')&&String(target.value||'').trim())lock('manual');
      if(target!==manualConfirmed&&manualConfirmed?.checked)manualConfirmed.checked=false;
    }
    update();
  });
  root.addEventListener('input',e=>{
    const target=e.target;
    if(!(target instanceof Element))return;
    if(target.closest('[data-rs8-release-panel="manual"]')){
      if(String(target.value||'').trim())lock('manual');
      if(target!==manualConfirmed&&manualConfirmed?.checked)manualConfirmed.checked=false;
    }
    update();
  });
  root.addEventListener('click',e=>{
    const target=e.target;if(!(target instanceof Element))return;
    if(target.closest('[data-rs8-release-panel="manual"] [data-add-line],[data-rs8-release-panel="manual"] [data-remove-line]')){
      lock('manual'); if(manualConfirmed)manualConfirmed.checked=false;
    }
    queueMicrotask(update);
  });
  root.addEventListener('rs8:receipt-applied',()=>{
    lock('upload');uploadLines.hidden=true;uploadLines.setAttribute('aria-hidden','true');
    uploadLines.querySelectorAll('select[name="product_id[]"]').forEach(el=>{el.tabIndex=-1;el.style.pointerEvents='none';el.setAttribute('aria-readonly','true');});
    uploadLines.querySelectorAll('input[name="qty[]"]').forEach(el=>{el.readOnly=true;});
    // The scanned source bin was resolved from the warehouse configuration.
    // Do not synthesize a warehouse-change event here: it invalidates verification.
    update();
  });
  root.addEventListener('rs8:receipt-invalidated',()=>{uploadLines.hidden=true;uploadLines.setAttribute('aria-hidden','true');update();});
  root.addEventListener('rs8:receipt-status-changed',update);
  if(typeof MutationObserver==='function'){
    const observer=new MutationObserver(update);
    observer.observe(manualLines,{childList:true});observer.observe(uploadLines,{childList:true});
  }
  location?.addEventListener('change',()=>{
    // Changing warehouse invalidates the scanned verification and source bin;
    // the next OCR confirmation assigns the new warehouse default automatically.
    uploadLines.querySelectorAll('select[name="bin_id[]"]').forEach(select=>{select.value='';});
    manualLines.querySelectorAll('select[name="bin_id[]"]').forEach(select=>{
      if(select.selectedOptions[0]?.dataset.locationId!==location.value)select.value='';
    });
    if(manualConfirmed?.checked)manualConfirmed.checked=false;
    update();
  });
  root.querySelectorAll('input[name="customer"]').forEach(input=>input.addEventListener('input',update));
  root.querySelectorAll('[data-rs8-release-reset]').forEach(button=>button.addEventListener('click',()=>{
    void window.RS8EntryConfirm?.confirmReset('release').then(approved=>{if(approved)clear();});
  }));
  form.addEventListener('rs8:modal-close',clear);
  form.addEventListener('submit',e=>{
    if(!update()){
      e.preventDefault();
      const reasons=blockers();
      if(window.RS8EntryFeedback?.error){
        void window.RS8EntryFeedback.error(reasons,{form,title:'Cannot create release request'});
      }else{
        const notice=panels[modeField.value]?.querySelector('[data-rs8-release-readiness]');
        notice?.scrollIntoView({block:'nearest'});
      }
      return;
    }
    lockedFields(uploadLines,modeField.value==='upload');
    lockedFields(manualLines,modeField.value==='manual');
  },true);
  showMode(replacementMode||'upload');
});
