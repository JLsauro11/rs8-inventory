'use strict';
/* RS8 6.56. Dependency-free, accessible search for large native selects.
 * The ORIGINAL <select> remains the only submitted form value, including CSRF,
 * warehouse scoping, disabled options, and existing change event handlers.
 */
(function(root){
  const MIN_OPTIONS=8,MAX_RESULTS=75;
  const mounted=new WeakMap();let counter=0,active=null;
  const norm=s=>String(s||'').normalize('NFKC').toLocaleLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim().replace(/\s+/g,' ');
  function eligible(select){
    if(!(select instanceof HTMLSelectElement)||select.multiple||select.size>1||select.dataset.rs8NoSearch!==undefined||select.getAttribute('aria-readonly')==='true')return false;
    if(select.closest('template'))return false;
    // OCR product and PCS are locked; quality-bin destination remains editable
    // and should support search when a warehouse has many bins.
    if(select.closest('[data-rs8-upload-verified-lines]') && select.name!=='quality_bin_id[]')return false;
    const options=Array.from(select.options).filter(o=>o.value);
    return options.length>=MIN_OPTIONS||select.hasAttribute('data-rs8-review-product')||/^(?:product_id(?:\[\])?|product)$/.test(select.name);
  }
  function usable(option){
    return !option.disabled&&!option.hidden&&!option.closest('optgroup[disabled]') &&
      !(option.parentElement?.hidden) && option.closest('select')?.disabled!==true;
  }
  function currentlySelected(select){
    const option=select.selectedOptions[0];
    return option&&option.value?option.textContent.trim():(option?.textContent?.trim()||'Select an option');
  }
  function display(view){
    const {select,trigger,valueText}=view;
    valueText.textContent=currentlySelected(select);
    trigger.classList.toggle('is-placeholder',!select.value);
    trigger.disabled=select.disabled;
    trigger.setAttribute('aria-required',select.required?'true':'false');
    if(view.open)render(view);
  }
  function optionsFor(select,filter){
    const options=Array.from(select.options).filter(usable);
    if(!filter)return options;
    const target=norm(filter);
    return options.filter(o=>norm(o.textContent).includes(target) || norm(o.value).includes(target));
  }
  function render(view){
    const {select,search,list,summary}=view,filtered=optionsFor(select,search.value);
    const showing=filtered.slice(0,MAX_RESULTS);
    list.replaceChildren();
    for(const opt of showing){
      const item=document.createElement('button');item.type='button';
      item.className='rs8-lookup-option';item.setAttribute('role','option');
      item.dataset.value=opt.value;item.setAttribute('aria-selected',opt.value===select.value?'true':'false');
      item.textContent=opt.textContent.trim();
      if(opt.value===select.value)item.classList.add('is-selected');
      item.addEventListener('click',()=>choose(view,opt.value));
      list.appendChild(item);
    }
    if(!showing.length){
      const empty=document.createElement('p');empty.className='rs8-lookup-empty';
      empty.textContent='No matching entries. Try a different search.';list.appendChild(empty);
    }
    const count=filtered.length;
    summary.textContent=count>MAX_RESULTS?`${MAX_RESULTS} of ${count} results - type to narrow down`:`${count} matching option${count===1?'':'s'}`;
  }
  function position(view){
    if(!view.open)return;
    const {trigger,panel}=view;
    if(!trigger.isConnected){close(view);return;}
    const rect=trigger.getBoundingClientRect();
    const viewportHeight=root.visualViewport?.height||root.innerHeight;
    const viewportOffset=root.visualViewport?.offsetTop||0;
    const spaceBelow=viewportHeight+viewportOffset-rect.bottom-12;
    const maxHeight=Math.min(340,Math.max(180,viewportHeight-36));
    const height=Math.min(maxHeight,Math.max(180,viewportHeight*.48));
    const above=spaceBelow<height*.70 && rect.top>spaceBelow+80;
    const width=Math.min(Math.max(230,rect.width),root.innerWidth-16);
    const left=Math.min(Math.max(8,rect.left),root.innerWidth-width-8);
    panel.style.setProperty('width',`${width}px`);
    panel.style.setProperty('max-height',`${height}px`);
    panel.style.setProperty('left',`${left}px`);
    panel.style.setProperty('top',`${above?Math.max(viewportOffset+8,rect.top-height-5):Math.min(viewportOffset+viewportHeight-height-8,rect.bottom+5)}px`);
  }
  function close(view,returnFocus=false){
    if(!view?.open)return;
    view.open=false;
    view.trigger.setAttribute('aria-expanded','false');
    if(view.nativePopover&&view.panel.matches(':popover-open'))view.panel.hidePopover();
    view.panel.hidden=true;
    view.panel.removeAttribute('data-rs8-fallback');
    if(active===view)active=null;
    if(returnFocus)view.trigger.focus({preventScroll:true});
  }
  function open(view){
    if(view.select.disabled)return;
    if(active&&active!==view)close(active);
    active=view;view.open=true;
    // The select's options may have been modified by warehouse filtering or JS.
    display(view);view.search.value='';render(view);
    view.panel.hidden=false;
    view.trigger.setAttribute('aria-expanded','true');
    view.nativePopover=false;
    if(typeof view.panel.showPopover==='function'){
      try{view.panel.showPopover();view.nativePopover=true;}catch(e){view.panel.dataset.rs8Fallback='1';}
    }else view.panel.dataset.rs8Fallback='1';
    position(view);
    view.search.focus({preventScroll:true});
  }
  function choose(view,value){
    const found=Array.from(view.select.options).find(o=>o.value===value&&usable(o));
    if(!found)return;
    if(view.select.value!==value){
      view.select.value=value;
      view.select.dispatchEvent(new Event('input',{bubbles:true}));
      view.select.dispatchEvent(new Event('change',{bubbles:true}));
    }
    display(view);close(view,true);
  }
  function mountOne(select){
    if(!eligible(select)||mounted.has(select))return;
    const id=`rs8-lookup-${++counter}`,parent=select.parentNode;
    const wrapper=document.createElement('div');wrapper.className='rs8-lookup';
    const trigger=document.createElement('button');trigger.type='button';
    trigger.className='rs8-lookup-trigger';trigger.setAttribute('aria-haspopup','listbox');
    trigger.setAttribute('aria-expanded','false');trigger.setAttribute('aria-controls',id+'-choices');
    const fieldLabel=select.closest('label.field')?.querySelector('span')?.textContent?.trim()||select.getAttribute('aria-label')||'Select option';
    trigger.setAttribute('aria-label',`Choose ${fieldLabel}`);
    const valueText=document.createElement('span');valueText.className='rs8-lookup-value';
    const arrow=document.createElement('span');arrow.className='rs8-lookup-arrow';arrow.setAttribute('aria-hidden','true');arrow.textContent='\u2304';
    trigger.append(valueText,arrow);
    const panel=document.createElement('div');panel.className='rs8-lookup-panel';panel.hidden=true;
    panel.setAttribute('popover','manual');panel.id=id+'-panel';
    const search=document.createElement('input');search.type='search';search.className='rs8-lookup-search';
    search.placeholder='Search by name or code...';search.autocomplete='off';search.spellcheck=false;
    search.setAttribute('aria-label',`Search ${fieldLabel}`);
    search.setAttribute('aria-controls',id+'-choices');
    const summary=document.createElement('div');summary.className='rs8-lookup-summary';summary.setAttribute('role','status');
    const list=document.createElement('div');list.className='rs8-lookup-options';list.id=id+'-choices';list.setAttribute('role','listbox');
    panel.append(search,summary,list);
    // Keep an actual HTML select in the form, with its name/values/required and
    // original option data intact. Do NOT move it outside the form.
    parent.insertBefore(wrapper,select);wrapper.append(trigger,select,panel);
    select.classList.add('rs8-lookup-native');select.tabIndex=-1;
    select.dataset.rs8SearchEnhanced='1';
    const view={select,wrapper,trigger,valueText,panel,search,summary,list,open:false,nativePopover:false};
    mounted.set(select,view);
    trigger.addEventListener('click',()=>view.open?close(view):open(view));
    search.addEventListener('input',()=>render(view));
    search.addEventListener('keydown',event=>{
      if(event.key==='Escape'){event.preventDefault();close(view,true);return;}
      if(event.key==='ArrowDown'||event.key==='Enter'){
        const first=list.querySelector('button[role=option]');
        if(first){event.preventDefault();first.focus();if(event.key==='Enter'&&list.querySelectorAll('button[role=option]').length===1)first.click();}
      }
    });
    list.addEventListener('keydown',event=>{
      const buttons=Array.from(list.querySelectorAll('button[role=option]'));
      const index=buttons.indexOf(document.activeElement);
      if(event.key==='Escape'){event.preventDefault();close(view,true);}
      else if(event.key==='ArrowDown'||event.key==='ArrowUp'){
        event.preventDefault();buttons[Math.max(0,Math.min(buttons.length-1,index+(event.key==='ArrowDown'?1:-1)))]?.focus();
      }else if(event.key==='Home'){event.preventDefault();buttons[0]?.focus();}
      else if(event.key==='End'){event.preventDefault();buttons.at(-1)?.focus();}
    });
    panel.addEventListener('toggle',event=>{if(event.newState==='closed'&&view.open){close(view);}});
    select.addEventListener('change',()=>display(view));
    select.addEventListener('invalid',()=>{if(!select.disabled)open(view);});
    select.form?.addEventListener('reset',()=>root.queueMicrotask(()=>display(view)));
    new MutationObserver(()=>display(view)).observe(select,{attributes:true,attributeFilter:['disabled','required'],childList:true});
    display(view);
  }
  function mount(container=document){
    if(!container||!container.querySelectorAll)return;
    if(container.matches?.('select'))mountOne(container);
    container.querySelectorAll('select').forEach(mountOne);
  }
  function refresh(select){
    const view=mounted.get(select);if(view)display(view);else mount(select);
  }
  document.addEventListener('click',event=>{
    if(active && !active.wrapper.contains(event.target) && !active.panel.contains(event.target))close(active);
  },true);
  document.addEventListener('keydown',event=>{if(event.key==='Escape'&&active){event.preventDefault();close(active,true);}},true);
  // Closing (rather than mispositioning) after modal/table scrolling is less
  // confusing on small phones and prevents picking an item from another row.
  document.addEventListener('scroll',event=>{
    if(active && !active.panel.contains(event.target) && !active.list.contains(event.target))close(active);
  },true);
  root.addEventListener('resize',()=>{if(active)position(active);});
  root.visualViewport?.addEventListener('resize',()=>{if(active)position(active);});
  function start(){
    mount(document);
    new MutationObserver(entries=>{
      for(const entry of entries)for(const node of entry.addedNodes){
        if(node.nodeType!==1)continue;
        // A select can begin with one placeholder and gain many products/bins
        // without the select node itself being replaced. Enhance it on demand.
        const parentSelect=node.closest?.('select')||entry.target.closest?.('select');
        if(parentSelect)mountOne(parentSelect);
        mount(node);
      }
      if(active&&!active.trigger.isConnected)close(active);
    }).observe(document.body,{childList:true,subtree:true});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start,{once:true});else start();
  root.RS8SearchSelect={mount,refresh};
})(window);
