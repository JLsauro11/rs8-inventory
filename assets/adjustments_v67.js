'use strict';
/* Multi-item adjustment creation and explicit batch actions. */
function rs8AdjustmentResponseError(message){
  const error=new Error(message);
  error.name='RS8AdjustmentResponseError';
  return error;
}
async function rs8ReadAdjustmentResponse(response){
  const check=' Check the adjustment list before retrying.';
  if(response.type==='opaqueredirect'||response.redirected||(response.status>=300&&response.status<400)){
    throw rs8AdjustmentResponseError('The server redirected the save request. Your session may have expired.'+check);
  }
  let result;
  try{result=await response.json();}
  catch(_){
    const status=response.status?' (HTTP '+response.status+')':'';
    const message=response.status===403?'The hosting server rejected the save request':response.status===401?'Your session may have expired':'The server returned an unreadable save response';
    throw rs8AdjustmentResponseError(message+status+'.'+check);
  }
  if(result&&result.ok===false&&typeof result.message==='string'&&result.message.trim())return result;
  if(response.ok&&result&&result.ok===true&&typeof result.redirect==='string'&&/^index\.php\?page=adjustments?(?:&[a-zA-Z0-9_=&%+.,-]*)?$/.test(result.redirect))return result;
  throw rs8AdjustmentResponseError('The server returned an unexpected save response'+(response.status?' (HTTP '+response.status+')':'')+'.'+check);
}
// Only offer batch actions appropriate to the selected status and user role.
function rs8AdjustmentBatchOptions(rows,canDirect,canApprove){
  if(!rows.length||rows.length>50)return [];
  const first=rows[0];
  if(!rows.every(x=>x.location===first.location&&x.bin===first.bin))return [];
  if(rows.every(x=>x.status==='draft'))return ['evidence',canDirect?'direct_post':'submit'];
  if(canApprove&&rows.every(x=>x.status==='pending_approval'&&x.own!=='1'))return ['approve'];
  return [];
}
document.addEventListener('DOMContentLoaded',()=>{
  const format=n=>new Intl.NumberFormat('en-PH').format(n);
  const form=document.querySelector('form.rs8-adjustment-form');
  const source=document.getElementById('rs8-adjustment-snapshots');
  const products=document.getElementById('rs8-adjustment-products');
  if(form&&source&&products){
    let stock,productData;
    try{stock=JSON.parse(source.textContent||'{}');productData=JSON.parse(products.textContent||'{}');}catch(_){return;}
    const options=Object.entries(productData.options||{}).map(([id,name])=>({id,name:String(name)}));
    const names=new Map(options.map(o=>[o.id,o.name]));
    const warehouse=form.querySelector('[name="location_id"]'),bin=form.querySelector('[name="bin_id"]');
    const trigger=form.querySelector('[data-adjust-picker]'),panel=form.querySelector('[data-adjust-picker-panel]');
    const search=form.querySelector('[data-adjust-search]'),choices=form.querySelector('[data-adjust-options]');
    const searchStatus=form.querySelector('[data-adjust-search-status]'),items=form.querySelector('[data-adjust-items]');
    const preview=form.querySelector('[data-adjust-preview]'),btn=form.querySelector('[data-adjust-create]');
    const directBtn=form.querySelector('[data-adjust-direct-post]'),createProof=form.querySelector('[data-adjust-create-proof]');
    const reason=form.querySelector('[name="reason"]'),confirm=form.querySelector('[name="confirm_count"]');
    const documentDate=form.querySelector('[name="document_date"]'),creationDate=form.querySelector('[name="creation_date"]');
    const validDate=field=>!!field&&/^\d{4}-\d{2}-\d{2}$/.test(field.value)&&field.validity.valid;
    const selected=new Map();let saving=false;
    const errorBox=form.querySelector('[data-adjust-error]');
    const el=(tag,cls,text)=>{const x=document.createElement(tag);if(cls)x.className=cls;if(text!==undefined)x.textContent=text;return x;};
    function limitBins(){
      const loc=warehouse?.value||'';
      for(const opt of bin?.options||[]){if(!opt.value)continue;const ok=!!loc&&opt.dataset.locationId===loc;opt.hidden=!ok;opt.disabled=!ok;}
      if(bin?.selectedOptions[0]?.disabled)bin.value='';
      window.RS8SearchSelect?.refresh(bin);
    }
    function showPanel(open){
      panel.hidden=!open;trigger.setAttribute('aria-expanded',String(open));
      if(open){renderOptions();search.focus({preventScroll:true});}
      else {search.value='';}
    }
    function renderOptions(focusId=null){
      const scroll=choices.scrollTop;
      const filter=search.value.trim().toLocaleLowerCase();
      const matches=options.filter(o=>o.name.toLocaleLowerCase().includes(filter));
      choices.replaceChildren();
      for(const option of matches.slice(0,100)){
        const label=el('label','rs8-adjustment-choice');
        const check=el('input');check.type='checkbox';check.value=option.id;check.checked=selected.has(option.id);
        check.disabled=!check.checked&&selected.size>=50;
        check.addEventListener('change',()=>{if(check.checked)addItem(option.id);else removeItem(option.id);renderOptions(option.id);});
        label.append(check,el('span','',option.name));choices.append(label);
      }
      choices.scrollTop=scroll;
      if(typeof focusId==='string')Array.from(choices.querySelectorAll('input')).find(x=>x.value===focusId)?.focus({preventScroll:true});
      if(!matches.length)choices.append(el('p','note','No matching products.'));
      searchStatus.textContent=matches.length>100?'Showing 100 of '+matches.length+' matches. Refine your search.':matches.length+' matching items';
    }
    function field(label,child){const wrap=el('label','field');wrap.append(el('span','',label),child);return wrap;}
    function addItem(id){
      if(!names.has(id)||selected.has(id)||selected.size>=50)return;
      const row=el('div','rs8-adjustment-item'),head=el('div','rs8-adjustment-item-head');
      const remove=el('button','rs8-adjustment-remove','Remove');remove.type='button';remove.setAttribute('aria-label','Remove '+names.get(id));
      remove.addEventListener('click',()=>{removeItem(id);if(!panel.hidden)renderOptions();});
      head.append(el('strong','',names.get(id)),remove);
      const product=el('input');product.type='hidden';product.name='product_id[]';product.value=id;
      const snapshot=el('input');snapshot.type='hidden';snapshot.name='snapshot_qty[]';
      const system=el('output','rs8-adjustment-value','—');
      const actual=el('input');actual.type='number';actual.name='actual_qty[]';actual.min='0';actual.max='999999999';actual.step='1';actual.inputMode='numeric';actual.required=true;actual.placeholder='Actual count';actual.setAttribute('aria-label','Actual count for '+names.get(id));
      const variance=el('output','rs8-adjustment-derived-type','—');
      const grid=el('div','rs8-adjustment-item-grid');
      grid.append(field('System PCS',system),field('Actual PCS',actual),field('Adjustment',variance));
      row.append(head,product,snapshot,grid);items.append(row);
      selected.set(id,{row,snapshot,system,actual,variance});actual.addEventListener('input',recalc);recalc();
    }
    function removeItem(id){const item=selected.get(id);if(item){item.row.remove();selected.delete(id);recalc();}}
    function recalc(){
      const binReady=!!warehouse?.value&&!!bin?.value&&!bin.selectedOptions[0]?.disabled;
      let shorts=0,overs=0,zero=0,waiting=0;
      for(const [id,line] of selected){
        const amount=binReady?Number(stock[id+':'+bin.value]??0):null;
        line.system.textContent=amount===null?'—':format(amount);
        line.snapshot.value=amount===null?'':String(amount);
        const raw=line.actual.value.trim();
        const valid=amount!==null&&Number.isSafeInteger(amount)&&amount>=0&&/^\d{1,9}$/.test(raw)&&Number(raw)<=999999999;
        const delta=valid?Number(raw)-amount:null;
        const direction=delta===null?'':delta>0?'over':delta<0?'short':'none';
        line.variance.dataset.direction=direction;
        line.variance.textContent=delta===null?'—':delta===0?'0 · No variance':(delta>0?'+':'')+format(delta)+' · '+(delta>0?'OVER / IN':'SHORT / OUT');
        if(delta===null)waiting++;else if(delta>0)overs++;else if(delta<0)shorts++;else zero++;
      }
      trigger.querySelector('span').textContent=selected.size===0?'Select items...':selected.size===1?names.get(selected.keys().next().value):selected.size+' items selected';
      const datesValid=validDate(documentDate)&&validDate(creationDate);
      const ready=binReady&&datesValid&&selected.size>0&&!waiting&&!zero&&reason.value.trim().length>=10&&confirm.checked;
      const file=createProof?.files?.[0];
      const fileValid=!file||(file.size>0&&file.size<=10485760);
      btn.disabled=saving||!ready||!fileValid;
      if(directBtn)directBtn.disabled=saving||!ready||!file||!fileValid;
      const message=!binReady?'Select a warehouse and storage bin.':!datesValid?'Enter valid Document Date and Creation Date.':!selected.size?'Select one or more products (up to 50).':waiting?'Enter a valid actual count for every selected item.':zero?'Remove items with no variance before creating drafts.':reason.value.trim().length<10?'Enter a reason of at least 10 characters.':!confirm.checked?'Confirm that all physical counts were verified.':!fileValid?'Supporting document must be no larger than 10 MB.':directBtn&&file?'Ready to create drafts or post directly.':'Ready to create drafts. Stock remains unchanged.';
      preview.replaceChildren(el('strong','',selected.size+' selected · '+shorts+' Short · '+overs+' Over'),el('span','',message));
    }
    function clearCounts(){for(const line of selected.values())line.actual.value='';confirm.checked=false;recalc();}
    trigger.addEventListener('click',()=>showPanel(panel.hidden));form.querySelector('[data-adjust-picker-done]').addEventListener('click',()=>{showPanel(false);trigger.focus();});
    search.addEventListener('input',renderOptions);
    panel.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();e.stopPropagation();showPanel(false);trigger.focus();}if(e.key==='Enter'&&e.target===search)e.preventDefault();});
    warehouse?.addEventListener('change',()=>{limitBins();clearCounts();});bin?.addEventListener('change',clearCounts);
    reason.addEventListener('input',recalc);confirm.addEventListener('change',recalc);createProof?.addEventListener('change',recalc);
    for(const date of [documentDate,creationDate]){date?.addEventListener('input',recalc);date?.addEventListener('change',recalc);}
    function reset(){selected.clear();items.replaceChildren();errorBox.hidden=true;errorBox.textContent='';showPanel(false);limitBins();if(productData.initial!==null&&productData.initial!==undefined)addItem(String(productData.initial));recalc();}
    form.addEventListener('reset',()=>requestAnimationFrame(reset));
    form.addEventListener('rs8:modal-reset',()=>requestAnimationFrame(reset));
    form.addEventListener('submit',async event=>{
      event.preventDefault();recalc();
      const direct=!!directBtn&&event.submitter===directBtn;
      const activeButton=direct?directBtn:btn;
      if(activeButton.disabled||!form.reportValidity())return;
      const dialog=form.closest('dialog');
      saving=true;errorBox.hidden=true;errorBox.textContent='';recalc();
      const label=activeButton.textContent;let navigating=false;
      const closeButtons=[...(dialog?.querySelectorAll('[data-close-dialog]')||[])];
      const previousDisabled=closeButtons.map(control=>control.disabled);
      closeButtons.forEach(control=>control.disabled=true);
      const blockCancel=event=>event.preventDefault();
      dialog?.addEventListener('cancel',blockCancel);
      try{
        if(direct){
          if(!window.RS8EntryFeedback?.confirm)throw rs8AdjustmentResponseError('Confirmation is unavailable. Reload the page and try again.');
          const accepted=await window.RS8EntryFeedback.confirm('Post all '+selected.size+' verified adjustments directly as Admin? Current Stocks and Movement History will update immediately. If any validation fails, nothing will be posted.',{form,title:'Create & Post adjustments?',confirmText:'Create & Post',cancelText:'Cancel'});
          if(!accepted)return;
        }
        const payload=new FormData(form);
        payload.set('adjustment_operation',direct?'direct_post':'draft');
        if(direct)payload.set('confirm_direct_post','yes');
        payload.set('_rs8_adjustment_ajax','1');
        const withFile=!!createProof?.files?.length;
        if(!withFile)payload.delete('proof');
        const data=withFile?payload:new URLSearchParams(payload);
        activeButton.textContent=direct?'Posting adjustments…':'Saving drafts…';
        // The hidden input named action shadows the native form.action property.
        const endpoint=form.getAttribute('action')||'index.php';
        const response=await fetch(endpoint,{method:'POST',body:data,credentials:'same-origin',redirect:'manual',headers:{'Accept':'application/json'}});
        const result=await rs8ReadAdjustmentResponse(response);
        if(result.ok===true){
          window.location.assign(result.redirect);navigating=true;return;
        }
        errorBox.textContent=result.message;
      }catch(error){
        errorBox.textContent=error?.name==='RS8AdjustmentResponseError'?error.message:'The connection was interrupted while saving. Check the adjustment list before retrying.';
      }
      finally{if(!navigating){saving=false;activeButton.textContent=label;closeButtons.forEach((control,i)=>control.disabled=previousDisabled[i]);dialog?.removeEventListener('cancel',blockCancel);recalc();if(errorBox.textContent)errorBox.hidden=false;}}
    });
    reset();
  }
  const batch=document.getElementById('rs8-adjustment-batch-form');
  if(!batch)return;
  const checks=[...document.querySelectorAll('[data-adjust-batch-item]')];
  const operation=batch.querySelector('[name="batch_operation"]'),evidence=batch.querySelector('[data-adjust-batch-evidence]');
  const proof=batch.querySelector('[name="proof"]'),verified=batch.querySelector('[name="confirm_batch_evidence"]');
  const note=batch.querySelector('[data-adjust-batch-note]'),noteInput=batch.querySelector('[name="approval_note"]'),reviewed=batch.querySelector('[name="confirm_batch_review"]');
  const controls=batch.querySelector('[data-adjust-batch-controls]');
  const btn=batch.querySelector('[data-adjust-batch-submit]'),message=batch.querySelector('[data-adjust-batch-message]'),count=batch.querySelector('[data-adjust-batch-count]');
  const actionOptions=new Map(Array.from(operation.options,option=>[option.value,option.cloneNode(true)]));
  const canDirect=actionOptions.has('direct_post'),canApprove=actionOptions.has('approve');
  function sync(){
    const picked=checks.filter(x=>x.checked);
    const allowed=rs8AdjustmentBatchOptions(picked.map(x=>x.dataset),canDirect,canApprove);
    const values=['',...allowed.filter(value=>actionOptions.has(value))];
    const previous=operation.value;
    if(Array.from(operation.options,x=>x.value).join('|')!==values.join('|')){
      operation.replaceChildren(...values.map(value=>actionOptions.get(value).cloneNode(true)));
      operation.value=values.includes(previous)?previous:'';
      if(operation.value!==previous){delete batch.dataset.confirmed;reviewed.checked=false;verified.checked=false;}
    }
    operation.disabled=!allowed.length;
    const op=operation.value;
    count.textContent=picked.length+' selected';controls.hidden=!picked.length;
    evidence.hidden=!picked.length||op!=='evidence';proof.disabled=evidence.hidden;proof.required=!evidence.hidden;verified.disabled=evidence.hidden;verified.required=!evidence.hidden;
    note.hidden=!picked.length||!['approve','direct_post'].includes(op);noteInput.disabled=note.hidden;reviewed.disabled=note.hidden;reviewed.required=!note.hidden;
    const sameBin=picked.every(x=>x.dataset.location===picked[0]?.dataset.location&&x.dataset.bin===picked[0]?.dataset.bin);
    const required=op==='approve'?'pending_approval':'draft';
    const error=!picked.length?'Select adjustment records in the list.':picked.length>50?'Select no more than 50 records.':!sameBin?'Select records from the same warehouse and storage bin.':!picked.every(x=>x.dataset.status===picked[0].dataset.status)?'Select records with the same status.':!allowed.length?(picked[0].dataset.status==='pending_approval'?'Pending records require an independent authorized reviewer.':'No batch action is available for these records.'):!op?'Choose a batch action.':picked.some(x=>x.dataset.status!==required)?'All selected records must be '+(required==='draft'?'Draft':'Awaiting approval')+'.':op==='approve'&&picked.some(x=>x.dataset.own==='1')?'Independent approval required. Remove your own requests.':(['submit','approve','direct_post'].includes(op))&&picked.some(x=>Number(x.dataset.evidence)<1)?'Attach supporting evidence to every selected draft first.':['approve','direct_post'].includes(op)&&!reviewed.checked?'Confirm review of every selected count and its evidence.':op==='evidence'&&(!proof.files.length||!verified.checked)?'Choose a count sheet and confirm it covers every selected record.':'';
    btn.disabled=!!error;
    message.textContent=error||(op==='direct_post'?'Admin direct posting: all selected drafts will update stock together.':op==='approve'?'All selected adjustments will be validated and posted together.':op==='submit'?'Submit all selected drafts together. No stock changes yet.':'Attach this count sheet to every selected draft.');
    batch.dataset.confirm=op==='direct_post'?'Directly POST all '+picked.length+' selected drafts as Admin? Current Stocks and Movement History will update. If any validation fails, the entire batch is rolled back.':op==='approve'?'Approve and POST all '+picked.length+' selected adjustments? If any validation fails, the entire batch is rolled back.':op==='submit'?'Submit all '+picked.length+' selected adjustments for independent approval?':'Attach the same verified count sheet to all '+picked.length+' selected draft records?';
  }
  checks.forEach(x=>x.addEventListener('change',()=>{delete batch.dataset.confirmed;reviewed.checked=false;verified.checked=false;sync();}));
  operation.addEventListener('change',()=>{delete batch.dataset.confirmed;reviewed.checked=false;verified.checked=false;sync();});
  batch.addEventListener('input',sync);batch.addEventListener('change',sync);
  batch.querySelector('[data-adjust-batch-clear]').addEventListener('click',()=>{checks.forEach(x=>x.checked=false);operation.value='';reviewed.checked=false;verified.checked=false;sync();});
  batch.addEventListener('submit',e=>{sync();if(btn.disabled)e.preventDefault();});
  const initial=checks.filter(x=>x.checked);
  sync();
  if(initial.length&&initial.every(x=>x.dataset.status==='draft')&&!operation.disabled){
    const preferred=initial.every(x=>Number(x.dataset.evidence)>0)?(canDirect?'direct_post':'submit'):'evidence';
    if(Array.from(operation.options).some(option=>option.value===preferred))operation.value=preferred;
  }
  window.addEventListener('pageshow',sync);sync();
});
