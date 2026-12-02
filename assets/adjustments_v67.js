'use strict';
/* v7.16: multi-item adjustment creation and explicit batch actions. */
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
    const reason=form.querySelector('[name="reason"]'),confirm=form.querySelector('[name="confirm_count"]');
    const selected=new Map();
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
    function renderOptions(){
      const filter=search.value.trim().toLocaleLowerCase();
      const matches=options.filter(o=>o.name.toLocaleLowerCase().includes(filter));
      choices.replaceChildren();
      for(const option of matches.slice(0,100)){
        const label=el('label','rs8-adjustment-choice');
        const check=el('input');check.type='checkbox';check.value=option.id;check.checked=selected.has(option.id);
        check.disabled=!check.checked&&selected.size>=50;
        check.addEventListener('change',()=>{if(check.checked)addItem(option.id);else removeItem(option.id);renderOptions();});
        label.append(check,el('span','',option.name));choices.append(label);
      }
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
      const ready=binReady&&selected.size>0&&!waiting&&!zero&&reason.value.trim().length>=10&&confirm.checked;
      btn.disabled=!ready;
      const message=!binReady?'Select a warehouse and storage bin.':!selected.size?'Select one or more products (up to 50).':waiting?'Enter a valid actual count for every selected item.':zero?'Remove items with no variance before creating drafts.':reason.value.trim().length<10?'Enter a reason of at least 10 characters.':!confirm.checked?'Confirm that all physical counts were verified.':'Ready to create drafts. Stock remains unchanged.';
      preview.replaceChildren(el('strong','',selected.size+' selected · '+shorts+' Short · '+overs+' Over'),el('span','',message));
    }
    function clearCounts(){for(const line of selected.values())line.actual.value='';confirm.checked=false;recalc();}
    trigger.addEventListener('click',()=>showPanel(panel.hidden));form.querySelector('[data-adjust-picker-done]').addEventListener('click',()=>{showPanel(false);trigger.focus();});
    search.addEventListener('input',renderOptions);
    panel.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();e.stopPropagation();showPanel(false);trigger.focus();}if(e.key==='Enter'&&e.target===search)e.preventDefault();});
    warehouse?.addEventListener('change',()=>{limitBins();clearCounts();});bin?.addEventListener('change',clearCounts);
    reason.addEventListener('input',recalc);confirm.addEventListener('change',recalc);
    function reset(){selected.clear();items.replaceChildren();showPanel(false);limitBins();if(productData.initial!==null)addItem(String(productData.initial));recalc();}
    form.addEventListener('reset',()=>requestAnimationFrame(reset));
    form.addEventListener('rs8:modal-reset',()=>requestAnimationFrame(reset));
    form.addEventListener('submit',event=>{recalc();if(btn.disabled)event.preventDefault();});
    reset();
  }
  const batch=document.getElementById('rs8-adjustment-batch-form');
  if(!batch)return;
  const checks=[...document.querySelectorAll('[data-adjust-batch-item]')];
  const operation=batch.querySelector('[name="batch_operation"]'),evidence=batch.querySelector('[data-adjust-batch-evidence]');
  const proof=batch.querySelector('[name="proof"]'),verified=batch.querySelector('[name="confirm_batch_evidence"]');
  const note=batch.querySelector('[data-adjust-batch-note]'),noteInput=batch.querySelector('[name="approval_note"]');
  const btn=batch.querySelector('[data-adjust-batch-submit]'),message=batch.querySelector('[data-adjust-batch-message]'),count=batch.querySelector('[data-adjust-batch-count]');
  function sync(){
    const picked=checks.filter(x=>x.checked),op=operation.value;
    count.textContent=picked.length+' selected';evidence.hidden=op!=='evidence';proof.disabled=op!=='evidence';proof.required=op==='evidence';verified.disabled=op!=='evidence';verified.required=op==='evidence';note.hidden=op!=='approve';noteInput.disabled=op!=='approve';
    const sameBin=picked.every(x=>x.dataset.location===picked[0]?.dataset.location&&x.dataset.bin===picked[0]?.dataset.bin);
    const required=op==='approve'?'pending_approval':'draft';
    const error=!picked.length?'Select adjustment records in the list.':picked.length>50?'Select no more than 50 records.':!sameBin?'Select records from the same warehouse and storage bin.':!op?'Choose a batch action.':picked.some(x=>x.dataset.status!==required)?'All selected records must be '+(required==='draft'?'Draft':'Awaiting approval')+'.':op==='approve'&&picked.some(x=>x.dataset.own==='1')?'Independent approval required. Remove your own requests.':op==='submit'&&picked.some(x=>Number(x.dataset.evidence)<1)?'Attach supporting evidence to every selected draft first.':op==='evidence'&&(!proof.files.length||!verified.checked)?'Choose a count sheet and confirm it covers every selected record.':'';
    btn.disabled=!!error;
    message.textContent=error||(op==='approve'?'All selected adjustments will be validated and posted together.':op==='submit'?'Submit all selected drafts together. No stock changes yet.':'Attach this count sheet to every selected draft.');
    batch.dataset.confirm=op==='approve'?'Approve and POST all '+picked.length+' selected adjustments? If any validation fails, the entire batch is rolled back.':op==='submit'?'Submit all '+picked.length+' selected adjustments for independent approval?':'Attach the same verified count sheet to all '+picked.length+' selected draft records?';
  }
  checks.forEach(x=>x.addEventListener('change',sync));
  batch.addEventListener('input',sync);batch.addEventListener('change',sync);
  batch.querySelector('[data-adjust-batch-clear]').addEventListener('click',()=>{checks.forEach(x=>x.checked=false);sync();});
  batch.addEventListener('submit',e=>{sync();if(btn.disabled)e.preventDefault();});
  window.addEventListener('pageshow',sync);sync();
});
