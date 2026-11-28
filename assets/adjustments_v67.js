'use strict';
/* RS8 v6.7: only the server owns the count snapshot and authorized stock movement. */
document.addEventListener('DOMContentLoaded',()=>{
  const form=document.querySelector('form.rs8-adjustment-form');
  const source=document.getElementById('rs8-adjustment-snapshots');
  if(!form || !source)return;
  let stock={};
  try{stock=JSON.parse(source.textContent||'{}');}catch(e){stock={};}
  const warehouse=form.querySelector('[name="location_id"]');
  const bin=form.querySelector('[name="bin_id"]');
  const product=form.querySelector('[name="product_id"]');
  const type=form.querySelector('[data-adjust-type]');
  const actual=form.querySelector('[name="actual_qty"]');
  const sys=form.querySelector('[data-adjust-system]');
  const preview=form.querySelector('[data-adjust-preview]');
  const btn=form.querySelector('button[type="submit"],button:not([type])');
  function limitBins(){
    const loc=warehouse?.value||'';
    for(const opt of bin?.options||[]){
      if(!opt.value)continue;
      const okay=!!loc && opt.dataset.locationId===loc;
      opt.disabled=!okay;opt.hidden=!okay;
    }
    if(bin?.selectedOptions?.[0]?.disabled)bin.value='';
  }
  function recalc(){
    const key=(product?.value||'')+':'+(bin?.value||'');
    const selected=Boolean(product?.value && bin?.value);
    const amount=selected?(Number(stock[key]??0)):null;
    if(sys)sys.value=selected?new Intl.NumberFormat('en-PH').format(amount):'—';
    const raw=actual?.value.trim()||'';
    const valid=/^\d{1,9}$/.test(raw) && Number(raw)<=999999999;
    if(!preview)return;
    preview.classList.remove('rs8-adjustment-preview-short','rs8-adjustment-preview-over');
    if(type)type.textContent='Waiting for verified actual count';
    if(btn)btn.disabled=false;
    if(!selected){preview.innerHTML='<strong>Adjustment preview</strong><span>Select an Item Description and warehouse bin.</span>';return;}
    if(!valid){preview.innerHTML='<strong>Adjustment preview</strong><span>Enter the verified actual quantity (whole number).</span>';return;}
    const delta=Number(raw)-amount;
    const direction=delta>0?'over':delta<0?'short':'none';
    if(type){
      type.textContent=direction==='over'?'OVER — Inventory IN':direction==='short'?'SHORT — Inventory OUT':'NO VARIANCE — no adjustment';
      type.dataset.direction=direction;
    }
    if(btn)btn.disabled=delta===0;
    let notice='';
    if(delta===0)notice='System and actual counts match. No adjustment draft is necessary.';
    else {
      preview.classList.add(delta<0?'rs8-adjustment-preview-short':'rs8-adjustment-preview-over');
      notice=(delta<0?'Inventory OUT ':'Inventory IN +')+new Intl.NumberFormat('en-PH').format(Math.abs(delta))+' units. Stock will change ONLY after independent approval.';
    }
    const qty=(delta>0?'+':'')+new Intl.NumberFormat('en-PH').format(delta);
    preview.replaceChildren();
    const strong=document.createElement('strong');strong.textContent='Calculated variance: '+qty;
    const span=document.createElement('span');span.textContent=notice;
    preview.append(strong,span);
  }
  warehouse?.addEventListener('change',()=>{limitBins();recalc();});
  for(const x of [bin,product,actual]) x?.addEventListener('change',recalc);
  actual?.addEventListener('input',recalc);
  form.addEventListener('reset',()=>requestAnimationFrame(()=>{limitBins();recalc();}));
  limitBins();recalc();
});
