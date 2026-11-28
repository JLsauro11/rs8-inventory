'use strict';
/** v6.63: Only the compact buttons/badges appear; allocation state remains hidden.
 * Buttons are +/- 1 PCS; the quantity is a badge attached to each condition.
 * Bin routing is derived from warehouse+condition, never chosen at random.
 * Server re-derives the same destination and rejects client tampering. */
(()=>{
  const types=['for_packaging','damaged'];
  const whole=n=>/^(0|[1-9][0-9]*)$/.test(String(n??'').trim())&&Number(n)<=999999999?Number(n):null;
  const formFor=row=>row.closest('form');
  const warehouseFor=row=>formFor(row)?.querySelector('select[name="location_id"]')?.value||'';
  function getBinMap(row){
    try{return JSON.parse(formFor(row)?.querySelector('[data-rs8-quality-bin-map]')?.textContent||'{}');}catch(_){return {};}
  }
  function defaultBin(row,type){return getBinMap(row)[String(warehouseFor(row))]?.[type]||null;}
  function get(row,type,what){return row.querySelector(`[data-rs8-review-exception-${what}="${type}"]`);}
  function count(row,type){
    const section=row.querySelector(`[data-rs8-review-exception="${type}"]`);
    if(!section)return 0;
    return whole(section.dataset.rs8Count||'0');
  }
  function totalFromReview(row){
    const source=row.querySelector('[data-rs8-review-source-qty]')?.value||'';
    const unit=row.querySelector('[data-rs8-review-unit]')?.value||'';
    const factor=unit==='pcs'?1:whole(row.querySelector('[data-rs8-review-factor]')?.value||'');
    const quantity=whole(source);
    const total=quantity&&factor&&['box','pcs'].includes(unit)?quantity*factor:null;
    return total && Number.isSafeInteger(total) && total<=999999999?total:null;
  }
  function split(total,for_packaging,damaged){
    if(!Number.isSafeInteger(total)||total<1||total>999999999)return {good:0,for_packaging,damaged,error:'Verify invoice quantity, BOX/PCS and PCS per Box first.'};
    if(!Number.isSafeInteger(for_packaging)||for_packaging<0||!Number.isSafeInteger(damaged)||damaged<0)return {good:0,for_packaging,damaged,error:'Enter a non-negative whole PCS quantity.'};
    if(for_packaging+damaged>total)return {good:0,for_packaging,damaged,error:'For Packaging + Damage cannot exceed the original verified PCS.'};
    return {good:total-for_packaging-damaged,for_packaging,damaged,error:''};
  }
  function setCount(row,type,value){
    const section=row.querySelector(`[data-rs8-review-exception="${type}"]`);
    if(!section)return;
    const qty=Math.max(0,value);
    section.hidden=true; // Allocation state is invisible; the badge is the only count UI.
    section.dataset.rs8Count=String(qty);
    if(qty===0){
      const bin=get(row,type,'bin');if(bin)bin.value='';
      const note=get(row,type,'note');if(note)note.value=''; // Legacy-compatible optional note, not shown.
    }
  }
  function readRouting(row,type){
    const route=defaultBin(row,type);
    const bin=get(row,type,'bin');
    const label=row.querySelector(`[data-rs8-review-auto-bin-label="${type}"]`);
    const configured=!!route?.ready && Number.isInteger(Number(route?.id)) && Number(route.id)>0;
    if(bin)bin.value=configured?String(route.id):'';
    if(label)label.textContent=configured?route.label:(route?.label||'No unique bin configured');
    return configured;
  }
  function summary(row,total=totalFromReview(row)){
    const root=row.querySelector('[data-rs8-review-quality]');
    if(!root)return {good:total,for_packaging:0,damaged:0,error:''};
    const state=split(total,count(row,'for_packaging'),count(row,'damaged'));
    const hasWarehouse=!!warehouseFor(row);
    const hint=root.querySelector('[data-rs8-review-warehouse-hint]');
    if(hint){hint.hidden=hasWarehouse;hint.textContent=hasWarehouse?'':'Select a warehouse before using Good, For Packaging or Damage.';}
    root.classList.toggle('is-warehouse-pending',!hasWarehouse);
    const good=root.querySelector('[data-rs8-quality-good]');
    if(good)good.textContent=Number.isSafeInteger(total)&&total>0?String(Math.max(0,state.good)):'—';
    for(const type of types){
      const output=root.querySelector(`[data-rs8-quality-${type}]`);
      if(output)output.textContent=String(state[type]??0);
      const detail=root.querySelector(`[data-rs8-review-exception="${type}"]`);
      if(detail){
        detail.hidden=true;
        detail.dataset.rs8Count=String(state[type]||0);
      }
      readRouting(row,type);
      const stepper=root.querySelector(`[data-rs8-quality-stepper="${type}"]`);
      if(stepper)stepper.classList.toggle('is-active',state[type]>0);
    }
    let error=state.error;
    if(!error && (state.for_packaging||state.damaged)){
      if(!hasWarehouse)error='Select the warehouse before assigning For Packaging or Damage.';
      else for(const type of types){
        if(!state[type])continue;
        if(!defaultBin(row,type)?.ready){
          error=`No unique active ${type==='for_packaging'?'FOR PACKAGING':'DAMAGED'} bin is configured for this warehouse. Ask Admin to configure the default bin.`;
          break;
        }
      }
    }
    const message=root.querySelector('[data-rs8-review-quality-error]');
    if(message){message.hidden=!error;message.textContent=error;}
    root.classList.toggle('is-invalid',!!error&&(state.for_packaging>0||state.damaged>0));
    return {...state,error};
  }
  function mount(row){summary(row);}
  function allocations(row,total=totalFromReview(row)){
    const state=summary(row,total);
    if(state.error || !warehouseFor(row))return null;
    const list=[];
    if(state.good>0)list.push({condition:'good',qty:state.good,bin:'',note:''});
    for(const type of types)if(state[type]>0)list.push({condition:type,qty:state[type],bin:get(row,type,'bin')?.value||'',note:''});
    return list;
  }
  function notify(message,row,title='Please check your entry'){
    const form=formFor(row);
    return window.RS8EntryFeedback?.error?.(message,{form,title,focusTarget:form?.querySelector('select[name="location_id"]')})||Promise.resolve(false);
  }
  function bind(widget,changed){
    const list=widget.querySelector('[data-rs8-review-rows]');
    if(!list)return;
    list.addEventListener('click',event=>{
      const action=event.target.closest('[data-rs8-review-adjust-quality],[data-rs8-review-reset-quality]');
      if(!action)return;
      const row=action.closest('[data-rs8-review-row]');
      if(!row)return;
      event.preventDefault();
      if(!warehouseFor(row)){
        void notify('Select a warehouse first. Good, For Packaging and Damage are routed only to bins in that warehouse.',row,'Select warehouse');
        return;
      }
      if(action.matches('[data-rs8-review-reset-quality]')){
        types.forEach(type=>setCount(row,type,0));
      }else{
        const type=action.dataset.rs8ReviewAdjustQuality;
        if(!types.includes(type))return;
        const change=Number(action.dataset.rs8Delta);
        if(change!==1 && change!==-1)return;
        const total=totalFromReview(row);
        if(!total){
          void notify('Verify invoice quantity, BOX / PCS and PCS per Box first.',row,'Quantity not verified');
          return;
        }
        const existing=count(row,type);
        if(change>0 && !defaultBin(row,type)?.ready){
          void notify(`Cannot auto-route ${type==='for_packaging'?'For Packaging':'Damage'}. This warehouse needs an active ${type==='for_packaging'?'FOR PACKAGING':'DAMAGED'} bin, or exactly one active bin of that condition. Ask Admin to configure it.`,row,'Quality bin needs setup');
          return;
        }
        if(change>0 && count(row,'for_packaging')+count(row,'damaged')>=total){
          void notify('All verified PCS are already assigned. Use − on For Packaging or Damage before adding more.',row,'No unallocated PCS');
          return;
        }
        if(change<0 && existing===0)return;
        setCount(row,type,existing+change);
      }
      summary(row);
      changed(row);
    });
    widget.closest('form')?.addEventListener('change',event=>{
      if(!event.target.matches('select[name="location_id"]'))return;
      // Warehouse can also be dispatched synthetically after Apply. Do not
      // re-run refreshRow() here: it invalidates the just-verified OCR payload.
      queueMicrotask(()=>list.querySelectorAll('[data-rs8-review-row]').forEach(row=>summary(row)));
    });
  }
  window.RS8ReceiptQuality={split,summary,mount,allocations,bind,totalFromReview};
})();
