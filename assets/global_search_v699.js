'use strict';
/* SQL-paged search submits on Enter/Search, or after a short typing pause.
 * The server always re-applies warehouse/date filters and starts at page one. */
document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('[data-rs8-global-search]').forEach(form=>{
    const input=form.querySelector('input[type="search"]');if(!input)return;
    let timer=null;const previous=input.value;let composing=false;
    const storageKey='rs8-global-search-focus';
    try{if(sessionStorage.getItem(storageKey)===input.name){sessionStorage.removeItem(storageKey);input.focus({preventScroll:true});input.setSelectionRange(input.value.length,input.value.length);if(input.name==='event_search')form.scrollIntoView({block:'center'});}}catch(_e){}
    const schedule=()=>{
      clearTimeout(timer);if(composing||input.value.trim()===previous.trim())return;
      timer=setTimeout(()=>{
        if(document.activeElement!==input)return;
        try{sessionStorage.setItem(storageKey,input.name);}catch(_e){}
        form.requestSubmit();
      },1100);
    };
    input.addEventListener('input',schedule);input.addEventListener('compositionstart',()=>{composing=true;clearTimeout(timer);});
    input.addEventListener('compositionend',()=>{composing=false;schedule();});
    input.addEventListener('blur',()=>clearTimeout(timer));form.addEventListener('submit',()=>clearTimeout(timer));
  });
});
