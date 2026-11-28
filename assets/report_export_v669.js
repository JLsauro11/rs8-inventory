'use strict';
/** Keep report downloads in sync with on-screen search/stock-status controls.
 * Server remains responsible for warehouse authorization and query filtering. */
document.addEventListener('DOMContentLoaded',()=>{
  for(const tableId of ['stock-table','rs8-movements']){
    const toolbar=document.querySelector(`[data-filters-for="${tableId}"]`);
    const links=Array.from(document.querySelectorAll(`[data-rs8-export-table="${tableId}"]`));
    if(!toolbar||!links.length)continue;
    for(const link of links)link.dataset.rs8OriginalHref=link.getAttribute('href')||'';
    const update=()=>{
      const search=(toolbar.querySelector('[data-table-search]')?.value||'').trim().slice(0,180);
      const status=toolbar.querySelector('[data-filter-key="status"]')?.value||'';
      for(const link of links){
        const url=new URL(link.dataset.rs8OriginalHref,window.location.href);
        if(search)url.searchParams.set('search',search);else url.searchParams.delete('search');
        if(tableId==='stock-table' && status)url.searchParams.set('stock_status',status);
        else url.searchParams.delete('stock_status');
        link.setAttribute('href',url.pathname+url.search);
      }
    };
    toolbar.addEventListener('input',update);toolbar.addEventListener('change',update);
    toolbar.querySelector('[data-filter-reset]')?.addEventListener('click',()=>queueMicrotask(update));
    links.forEach(link=>link.addEventListener('click',update));
    update();
  }
});
