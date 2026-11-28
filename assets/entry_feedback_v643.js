'use strict';
/* RS8 v6.44 — single-action entry errors with automatic focus/navigation.
 * SweetAlert2 already hosts the entire Receiving/Releasing form. Firing a
 * second Swal.fire() there DESTROYS the first popup, restoring the form and
 * losing the user's scroll/scan context. In that case show a modal, styled
 * like SweetAlert2, in the browser top layer without changing the form.
 * Outside a hosted form, use the project's existing SweetAlert2 instance.
 * No server-side validation, inventory or draft action is modified here.
 */
(function(root){
  if(typeof document==='undefined')return;
  let active=null;
  let serial=0;
  const unique=values=>Array.from(new Set(values.map(value=>String(value??'').trim()).filter(Boolean)));
  const messagesFrom=values=>unique(Array.isArray(values)?values:[values]);
  const available=element=>element instanceof HTMLElement && element.isConnected &&
    !element.matches('[disabled]') && !element.closest('[hidden]');
  function lookup(form,what){
    if(!(form instanceof HTMLElement))return null;
    const text=what.toLowerCase();
    const selectors=[];
    if(/warehouse|location/.test(text))selectors.push('[name="location_id"]');
    if(/supplier/.test(text))selectors.push('[name="supplier"]');
    if(/customer|ship to/.test(text))selectors.push('[name="customer"]');
    if(/time date|document date|issue.date|due date/.test(text))selectors.push('[data-rs8-time-date]','[name="manual_document_date"]','[data-rs8-upload-document-date-display]');
    if(/reference|invoice number|suffix/.test(text))selectors.push('[data-rs8-receipt-ref]','[name="manual_ref"]');
    if(/total.*line|line count|product.line count/.test(text))selectors.push('[data-rs8-document-line-count]');
    if(/confirm|checkbox|verified|verification/.test(text))selectors.push('[data-rs8-draft-confirm]','[data-rs8-review-confirm]','[data-rs8-manual-confirm]');
    if(/product|item|quantity|box|pcs|matching/.test(text))selectors.push('[data-rs8-review-row]','[name="product_id[]"]');
    if(/photo|camera|scan|document|ocr/.test(text))selectors.push('[data-rs8-receipt-widget]','[data-rs8-open-camera]');
    for(const selector of selectors){
      for(const element of form.querySelectorAll(selector))if(available(element))return element;
    }
    return null;
  }
  function goTo(element){
    if(!available(element))return;
    element.scrollIntoView?.({block:'center',behavior:'smooth'});
    if(typeof element.focus==='function'){
      try{element.focus({preventScroll:true});}catch(_){element.focus();}
    }
  }
  function content(messages){
    const wrap=document.createElement('div');
    wrap.className='rs8-feedback-details';
    const list=document.createElement('ul');
    list.className='rs8-feedback-list';
    for(const item of messages){const li=document.createElement('li');li.textContent=item;list.appendChild(li);}
    wrap.appendChild(list);
    return wrap;
  }
  function nativeOverlay(messages,options,target){
    if(active)return active.promise;
    let resolvePromise;
    const promise=new Promise(resolve=>{resolvePromise=resolve;});
    const record={promise};active=record;
    const dialog=document.createElement('dialog');
    dialog.className='rs8-feedback-dialog rs8-swal-confirm-popup';
    dialog.setAttribute('aria-modal','true');
    dialog.setAttribute('role',options.confirm?'dialog':'alertdialog');
    dialog.setAttribute('aria-labelledby',`rs8-feedback-title-${++serial}`);
    dialog.setAttribute('aria-describedby',`rs8-feedback-desc-${serial}`);
    dialog.setAttribute('closedby','closerequest');
    const inner=document.createElement('div');inner.className='rs8-feedback-inner';
    const icon=document.createElement('div');icon.className='rs8-feedback-icon';icon.setAttribute('aria-hidden','true');icon.textContent=options.confirm?'?':'!';
    const heading=document.createElement('h2');heading.id=`rs8-feedback-title-${serial}`;heading.textContent=options.title||'Please check your entry';
    const description=document.createElement('div');description.id=`rs8-feedback-desc-${serial}`;description.appendChild(content(messages));
    const actions=document.createElement('div');actions.className='rs8-feedback-actions';
    const ok=document.createElement('button');ok.type='button';ok.className='rs8-feedback-primary';
    ok.textContent=options.confirm?(options.confirmText||'Yes, continue'):'OK, understood';
    const cancel=document.createElement('button');cancel.type='button';cancel.className='rs8-feedback-secondary';
    cancel.textContent=options.cancelText||'Cancel';
    // Errors have ONE acknowledgment action; it also navigates to the first field.
    // Confirmation dialogs still offer their separate Cancel/Confirm decisions.
    if(options.confirm){actions.append(cancel,ok);}else{actions.append(ok);}
    inner.append(icon,heading,description,actions);dialog.appendChild(inner);
    const prior=document.activeElement;
    let closed=false;
    function finish(result,navigate=false){
      if(closed)return;closed=true;
      document.removeEventListener('keydown',protectEscape,true);
      if(dialog.open)dialog.close();dialog.remove();
      if(active===record)active=null;
      if(navigate)goTo(target);
      else if(available(prior))try{prior.focus({preventScroll:true});}catch(_){prior.focus();}
      resolvePromise(result);
    }
    // Prevent the *underlying* SweetAlert2 form from closing on Escape.
    function protectEscape(event){
      if(event.key==='Escape' && active===record){event.preventDefault();event.stopImmediatePropagation();finish(false);}
    }
    ok.addEventListener('click',()=>finish(true,!options.confirm&&available(target)));
    cancel.addEventListener('click',()=>finish(false));
    dialog.addEventListener('cancel',event=>{event.preventDefault();finish(false);});
    dialog.addEventListener('click',event=>{if(event.target===dialog){event.preventDefault();event.stopPropagation();}});
    document.body.appendChild(dialog);
    document.addEventListener('keydown',protectEscape,true);
    try{dialog.showModal();ok.focus();}
    catch(_){ // Very old webviews: keep a usable fixed non-dismissable fallback.
      dialog.setAttribute('open','');dialog.classList.add('rs8-feedback-fallback');ok.focus();
    }
    return promise;
  }
  function show(input,opts={}){
    const messages=messagesFrom(input);
    if(!messages.length)return Promise.resolve(false);
    if(active)return active.promise;
    const options={...opts,confirm:!!opts.confirm};
    const form=options.form instanceof HTMLElement?options.form:null;
    const target=available(options.focusTarget)?options.focusTarget:lookup(form,messages[0]);
    const formPopup=document.querySelector('.swal2-popup.rs8-swal-form-popup .rs8-dialog-form');
    // A second real Swal.fire() replaces/destroys the entire first popup.
    // The top-layer dialog deliberately protects the current form and upload.
    if(formPopup || !root.Swal?.fire || options.forceNested){
      return nativeOverlay(messages,options,target);
    }
    const config={
      icon:options.confirm?'question':'error',
      titleText:options.title||(options.confirm?'Please confirm':'Please check your entry'),
      html:content(messages),
      allowOutsideClick:false,allowEscapeKey:true,
      showCancelButton:options.confirm,
      confirmButtonText:options.confirm?(options.confirmText||'Yes, continue'):'OK, understood',
      cancelButtonText:options.cancelText||'Cancel',
      reverseButtons:!!options.confirm,
      confirmButtonColor:options.confirm?'#dc3444':'#c93649',cancelButtonColor:'#64748b',
      customClass:{popup:'rs8-swal-confirm-popup rs8-feedback-swal',title:'rs8-swal-confirm-title'}
    };
    return root.Swal.fire(config).then(answer=>{
      if(!options.confirm&&answer.isConfirmed)goTo(target);
      return !!answer.isConfirmed;
    });
  }
  root.RS8EntryFeedback={
    error:(messages,options={})=>show(messages,{...options,confirm:false}),
    confirm:(message,options={})=>show(message,{...options,confirm:true}),
    focusField:(form,message)=>lookup(form,String(message??''))
  };
})(typeof window!=='undefined'?window:globalThis);
