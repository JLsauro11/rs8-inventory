'use strict';
/* v6.31 - all password inputs (including modal forms and the login screen).
 * Show/hide affects only rendering; password values and browser autocomplete stay intact.
 */
(function(){
  const visibleIcon='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
  const hiddenIcon='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M9.9 5.2c.7-.1 1.4-.2 2.1-.2 6.5 0 10 7 10 7-.8 1.6-2 3.1-3.5 4.3M6.1 6.1C3.4 7.9 2 12 2 12s3.5 7 10 7c1.4 0 2.6-.3 3.8-.8M10 10a3 3 0 0 0 4 4"/></svg>';
  function prepare(input){
    if(!(input instanceof HTMLInputElement)||input.dataset.rs8EyeAdded==='yes')return;
    input.dataset.rs8EyeAdded='yes';
    const wrapper=document.createElement('span');wrapper.className='rs8-password-wrap';
    input.parentNode.insertBefore(wrapper,input);wrapper.appendChild(input);
    const button=document.createElement('button');button.type='button';button.className='rs8-password-eye';
    button.setAttribute('aria-label','Show password');button.setAttribute('aria-pressed','false');button.title='Show password';
    button.innerHTML=hiddenIcon;
    button.addEventListener('click',()=>{
      const reveal=input.type==='password';
      input.type=reveal?'text':'password';
      button.setAttribute('aria-label',reveal?'Hide password':'Show password');
      button.setAttribute('aria-pressed',reveal?'true':'false');
      button.title=reveal?'Hide password':'Show password';button.innerHTML=reveal?visibleIcon:hiddenIcon;
    });
    wrapper.appendChild(button);
  }
  function scan(node){
    if(!node||node.nodeType!==1)return;
    if(node.matches?.('input[type="password"]'))prepare(node);
    node.querySelectorAll?.('input[type="password"]').forEach(prepare);
  }
  document.addEventListener('DOMContentLoaded',()=>{
    scan(document.body);
    if(typeof MutationObserver==='function'){
      new MutationObserver(records=>{
        for(const record of records)for(const node of record.addedNodes)scan(node);
      }).observe(document.body,{childList:true,subtree:true});
    }
  });
})();
