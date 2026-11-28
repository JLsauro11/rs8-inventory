'use strict';
/* Product Category suggests the invoice unit for manual Receiving/Releasing.
 * The physical check fields intentionally stay PCS: no implicit stock conversion.
 * BOX conversions only occur after explicit document unit and PCS/Box verification.
 */
document.addEventListener('DOMContentLoaded',()=>{
  const template=document.querySelector('template[data-rs8-review-template]');
  if(!template)return;
  const units=new Map();
  template.content.querySelectorAll('select[data-rs8-match-product] option[data-category],select[name="matched_product_id[]"] option[data-category],option[data-category]').forEach(option=>{
    if(!option.value)return;
    units.set(String(option.value),{category:(option.dataset.category||'').toLowerCase(),factor:Number(option.dataset.pcsBox)||null});
  });
  if(!units.size)return;
  for(const id of ['receiving-lines','outbound-manual-lines']){
    const container=document.getElementById(id);if(!container)continue;
    function refresh(row){
      const product=row.querySelector('select[name="product_id[]"]');if(!product)return;
      let hint=row.querySelector('[data-rs8-manual-unit-hint]');
      if(!hint){hint=document.createElement('p');hint.className='note rs8-manual-category-hint';hint.dataset.rs8ManualUnitHint='';product.closest('label.field')?.insertAdjacentElement('afterend',hint);}
      const info=units.get(String(product.value));
      if(!product.value){hint.textContent='Select a product to see its suggested invoice unit.';return;}
      if(!info?.category){hint.textContent='Category unassigned: verify BOX / PCS from the document; the physical stock field is in PCS.';return;}
      const unit=info.category==='oils'?'BOX':'PCS';
      const factor=info.factor?` (${info.factor} PCS per Box saved)`:'';
      hint.textContent=`${info.category==='oils'?'Oils':'Parts'}: suggested document unit ${unit}${factor}. Confirm the actual invoice; enter physically checked quantity in PCS.`;
    }
    const init=()=>container.querySelectorAll('.item-line').forEach(refresh);
    init();
    container.addEventListener('change',event=>{if(event.target?.matches?.('select[name="product_id[]"]'))refresh(event.target.closest('.item-line'));});
    new MutationObserver(init).observe(container,{childList:true,subtree:false});
  }
});
