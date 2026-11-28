'use strict';
/* v6.97: Fix Stock active step stays synced with Transfer modal lifecycle.
   Existing stock movement forms and server validation remain untouched. */
document.addEventListener('DOMContentLoaded', () => {
  const guide=document.querySelector('[data-rs8-stock-resolution]');
  if (!guide) return;
  const inventory=guide.dataset.rs8ResolutionPage==='inventory';
  const steps=Array.from(guide.querySelectorAll('[data-rs8-stock-step]'));
  const reduceMotion=window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
  const productCard=document.querySelector('[data-rs8-stock-product-card]');
  const binCard=document.querySelector('[data-rs8-stock-bin-card]');
  const transferForm=inventory?document.querySelector('form[data-modal-form][data-modal-action="transfer_create"]'):null;
  const transferLauncher=guide.querySelector('[data-rs8-stock-step="transfer"][data-open-modal-action="transfer_create"]');
  const transferIsOpen=()=>transferForm?.dataset.rs8ModalOpen==='1';
  function setActive(action){
    steps.forEach(step=>{
      const selected=step.dataset.rs8StockStep===action;
      step.classList.toggle('is-active',selected);
      if(selected)step.setAttribute('aria-current','step');
      else step.removeAttribute('aria-current');
    });
  }
  function ensureSection(card, expanded){
    if(!card) return;
    const toggle=card.querySelector(':scope > .card-head .rs8-section-toggle');
    if(!toggle) return;
    if((toggle.getAttribute('aria-expanded')==='true')!==expanded)toggle.click();
  }
  function showBin(scroll){
    if(!inventory)return;
    ensureSection(productCard,false);
    ensureSection(binCard,true);
    setActive('bin');
    if(scroll && binCard){
      binCard.scrollIntoView({behavior:reduceMotion?'auto':'smooth',block:'start'});
      if(window.history?.replaceState && /^https?:$/.test(window.location.protocol)){
        const target=new URL(window.location.href);
        target.searchParams.delete('resolve_action');
        target.hash='stock-by-bin';
        window.history.replaceState(null,'',target.pathname+target.search+target.hash);
      }
    }
  }
  // A restored/deep-linked modal can open before the guide finishes initializing.
  // The form's own open flag is authoritative, whether opened by this guide or by
  // the inventory table header, and whether SweetAlert or the native fallback runs.
  if(inventory && transferForm && typeof MutationObserver==='function'){
    new MutationObserver(()=>setActive(transferIsOpen()?'transfer':'bin'))
      .observe(transferForm,{attributes:true,attributeFilter:['data-rs8-modal-open']});
  }
  // Mark the selected action immediately, before the modal popup animates in.
  // No stock action or form data is changed by this click feedback.
  if(inventory && transferLauncher){
    transferLauncher.addEventListener('click',()=>{
      if(!transferLauncher.hidden && transferForm)setActive('transfer');
    });
  }
  // Catch the separate Transfer Stock button in the Current Stocks table header.
  if(inventory){
    document.addEventListener('click',event=>{
      const launcher=event.target?.closest?.('[data-open-modal-action="transfer_create"]');
      if(launcher && !launcher.hidden && transferIsOpen())setActive('transfer');
    });
  }
  // Default is the real Stock by Bin table, never Inventory by product.
  if(inventory){
    ensureSection(productCard,false);
    ensureSection(binCard,true);
    guide.querySelector('[data-rs8-stock-step="bin"]')?.addEventListener('click',event=>{
      event.preventDefault();
      showBin(true);
    });
    if(window.location.hash==='#stock-by-bin'){
      // Mobile disclosure enhancement runs before this script and may change its scroll target.
      requestAnimationFrame(()=>showBin(true));
    }
  }
  if(inventory && transferIsOpen())setActive('transfer');
  document.addEventListener('rs8:modal-open',event=>{
    if(!inventory || event.detail?.action!=='transfer_create')return;
    setActive('transfer');
  });
  document.addEventListener('rs8:modal-closed',event=>{
    if(!inventory || event.detail?.action!=='transfer_create')return;
    // The user closed (or cancelled) Transfer: return to the default Stock by Bin step.
    setActive('bin');
    if(window.location.search.includes('resolve_action=transfer')){
      const u=new URL(window.location.href);
      u.searchParams.delete('resolve_action');
      window.history.replaceState(null,'',u.pathname+u.search+'#rs8-stock-resolution');
    }
    ensureSection(productCard,false);
    ensureSection(binCard,true);
  });
  // Deep link from Receiving/Adjustment to the Transfer action opens the existing
  // transfer modal without fabricating quantity, physical count or source bin.
  if(inventory && new URLSearchParams(window.location.search).get('resolve_action')==='transfer'){
    const transfer=guide.querySelector('[data-rs8-stock-step="transfer"][data-open-modal-action="transfer_create"]');
    if(transfer && !transfer.hidden){
      requestAnimationFrame(()=>transfer.click());
    }
  }
});
