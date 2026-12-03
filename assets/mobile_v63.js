'use strict';
/* RS8 Inventory v6.3: responsive desktop controls and semantic disclosure. Stock remains server-owned. */
document.addEventListener('DOMContentLoaded', () => {
  document.documentElement.classList.add('rs8-js-enabled');
  const narrow = window.matchMedia('(max-width: 720px)');

  // Contextual explanations are accessible by an info icon instead of filling phone screens.
  const infoDialog = document.getElementById('rs8-info-dialog');
  const infoHeading = infoDialog?.querySelector('#rs8-info-title');
  const infoBody = infoDialog?.querySelector('[data-info-content]');
  function showInfo(title, content) {
    if (!infoDialog || !content) return;
    if(infoHeading) infoHeading.textContent=title || 'About this section';
    if(infoBody) infoBody.textContent=content;
    if(!infoDialog.open) infoDialog.showModal();
  }
  document.querySelectorAll('.card').forEach(card => {
    const heading = card.querySelector('.card-head h3') || card.querySelector(':scope > h3');
    if (!heading || card.closest('dialog')) return;
    const desc = card.querySelector('.card-head p') || card.querySelector(':scope > p.note');
    if (!desc || !desc.textContent.trim()) return;
    const title = heading.textContent.trim();
    const info = document.createElement('button');
    info.type='button'; info.className='rs8-info-trigger rs8-card-info'; info.textContent='i';
    info.setAttribute('aria-label','About '+title);
    info.dataset.infoTitle=title;
    info.dataset.infoText=desc.textContent.trim();
    desc.classList.add('rs8-mobile-explainer');
    const line=document.createElement('div');line.className='rs8-card-info-line';
    heading.parentNode.insertBefore(line,heading);line.append(heading,info);
  });
  document.addEventListener('click', event => {
    const target=event.target;
    if (!(target instanceof Element)) return;
    const trigger=target.closest('.rs8-info-trigger');
    if (trigger) showInfo(trigger.dataset.infoTitle, trigger.dataset.infoText);
    const cancel=target.closest('[data-audit-cancel]');
    if(cancel) {
      const dialog=document.getElementById('rs8-audit-cancel-dialog');
      const input=dialog?.querySelector('[data-audit-cancel-id]');
      if (dialog instanceof HTMLDialogElement && input) {
        input.value=cancel.dataset.auditCancel;
        const label=dialog.querySelector('#rs8-cancel-heading');
        if(label)label.textContent='Cancel '+(cancel.dataset.auditNumber||'audit');
        const reason=dialog.querySelector('[name=cancel_reason]');
        if(reason)reason.value='';
        dialog.showModal();
        reason?.focus({preventScroll:true});
      }
    }
  });

  // Confirm removal of a manually-added zero-stock audit line before posting.
  document.querySelectorAll('button[data-remove-audit-confirm]').forEach(button => {
    const form=button.closest('form');
    if(!form)return;
    form.addEventListener('submit',event=>{
      if(form.dataset.rs8Confirmed==='1')return;
      event.preventDefault();
      if(window.Swal?.fire){
        window.Swal.fire({title:'Remove audit item?',text:'This removes only the accidentally added count line. Warehouse quantities stay unchanged.',icon:'warning',showCancelButton:true,allowOutsideClick:false,confirmButtonText:'Remove item',confirmButtonColor:'#c42e44'}).then(answer=>{if(answer.isConfirmed){form.dataset.rs8Confirmed='1';form.requestSubmit();}});
      } else if(window.RS8EntryFeedback?.confirm){
        void window.RS8EntryFeedback.confirm('Remove this manually added item from the audit? Warehouse quantities remain unchanged.',{form,title:'Remove audit item?',confirmText:'Remove item',cancelText:'Keep item'}).then(accepted=>{if(accepted){form.dataset.rs8Confirmed='1';form.requestSubmit();}});
      }
    });
  });

  // Keep search immediately available; keep optional filters behind a single tap.
  document.querySelectorAll('.rs8-table-filters').forEach(toolbar => {
    if (toolbar.matches('.rs8-document-filter-bar,.rs8-adjustment-filter-bar')) return;
    if (!toolbar.querySelector('.rs8-filter-select')) return;
    const toggle=document.createElement('button');
    toggle.type='button'; toggle.className='rs8-filter-toggle';
    toggle.setAttribute('aria-expanded','false');
    toggle.innerHTML='<span aria-hidden="true">☷</span> Filters <span class="rs8-filter-chevron" aria-hidden="true"></span>';
    const first=toolbar.querySelector('.rs8-filter-select');
    first?.before(toggle);
    toggle.addEventListener('click',()=>{
      const open=toolbar.classList.toggle('rs8-filters-expanded');
      toggle.setAttribute('aria-expanded',String(open));
    });
  });

  // Collapse long read-only rows into glanceable cards; important actions stay visible.
  document.querySelectorAll('.table-wrap table.mobile-cards').forEach(table=>{
    if(table.closest('form')) return; // never collapse audit/receiving count inputs
    const headers=Array.from(table.querySelectorAll('thead th'), th=>th.textContent.toLowerCase().trim());
    if(headers.length < 6) return;
    table.querySelectorAll('tbody > tr').forEach(row=>{
      const cells=Array.from(row.querySelectorAll(':scope > td'));
      if(cells.length<6 || cells.some(td=>td.hasAttribute('colspan')))return;
      if(cells.some(td=>td.querySelector('input:not([type="checkbox"]):not([type="hidden"]),textarea,select')))return;
      // Important identifiers and quantities must be visible BEFORE "Show details".
      // Generic rows keep actions; Products keeps actions inside an explicit Manage disclosure.
      const core = new Set([0]);
      const tableId = table.id;
      // Match headers, not hard-coded indexes: selection and pending-stock
      // columns vary with role, workflow and status.
      const priorityHeaders = {
        'rs8-movements': ['date / time','movement','item description','qty change (pcs) / final balance'],
        'rs8-user-events': ['when','user','action'],
        'stock-table': ['item description','available to release','stock status'],
        'rs8-release-stock-review': ['verified product','checked pcs','available pcs','stock check','actions'],
        'rs8-release-lines': ['product','requested','available pcs','stock check','physically shipped','actions'],
        'rs8-inbound': ['document','official reference','status','open'],
        'rs8-outbound': ['request / dr','official reference','customer name','status','open'],
        'rs8-adjustment-table': ['select','reference / date','item description / bin','variance','status','actions'],
        'rs8-notification-list': ['select','notification','read status','action'],
        'rs8-transfer-history': ['reference','item','qty (pcs)','status','action']
      };
      const priorities = tableId==='rs8-products'
        ? ['item description','physical stock']
        : priorityHeaders[tableId] || [];
      priorities.forEach(name=>{
        const index=headers.indexOf(name);
        if(index>=0 && index<cells.length)core.add(index);
      });
      if(tableId!=='rs8-products'){
        if(cells[0]?.querySelector('input[type=checkbox]')&&cells.length>1)core.add(1);
        const highlighted=headers.findIndex(h=>/^(stock status|status|available to release|physical stock|variance|qty|total stock)$/.test(h));
        if(highlighted>=0 && highlighted<cells.length)core.add(highlighted);
        const action=headers.findIndex(h=>/^(actions?|open|manage)$/.test(h));
        if(action>=0 && action<cells.length)core.add(action);
        else if(cells[cells.length-1]?.querySelector('a.btn,button.btn'))core.add(cells.length-1);
      }
      if(core.size>=cells.length-1)return;
      let expandable=0;
      cells.forEach((cell,index)=>{if(!core.has(index)){cell.classList.add('rs8-row-detail-cell');expandable++;}});
      if(!expandable)return;
      row.classList.add('rs8-compact-row');
      const expand=document.createElement('button');
      expand.type='button';expand.className='rs8-expand-row';
      const isProduct=tableId==='rs8-products';
      expand.textContent=isProduct?'Actions & details ▾':'Show details ▾';
      expand.setAttribute('aria-expanded','false');
      expand.setAttribute('aria-label',(isProduct?'Show actions and details':'Show details')+' for '+(row.querySelector('strong,b')?.textContent||'this record'));
      expand.addEventListener('click',()=>{
        const show=row.classList.toggle('rs8-expanded');
        expand.setAttribute('aria-expanded',String(show));
        expand.textContent=show?'Hide details ▴':(isProduct?'Actions & details ▾':'Show details ▾');
      });
      if(isProduct){
        row.classList.add('rs8-product-mobile-row');
        row.classList.toggle('rs8-product-has-select',!!cells[0]?.querySelector('input[type=checkbox]'));
      }
      const lastSummaryIndex=Math.max(...core);
      const cell=cells[lastSummaryIndex] || cells[0];
      cell.appendChild(expand);
    });
  });

  // Phone-only incremental list rendering. Filtering remains authoritative; no row is deleted.
  document.querySelectorAll('.table-wrap table.mobile-cards').forEach(table=>{
    // v6.72 applies the same 50/100/200 paging on phone and desktop.
    if(table.dataset.rs8ClientPagination==='yes'||table.dataset.rs8ServerPaged==='yes')return;
    if(table.closest('form'))return;
    const rows=Array.from(table.querySelectorAll('tbody > tr')).filter(row=>!row.querySelector('td[colspan]'));
    if(rows.length<=16)return;
    let pageSize=12;
    const more=document.createElement('button');
    more.type='button';more.className='btn secondary rs8-show-more';
    table.closest('.table-wrap')?.after(more);
    function update() {
      if(!narrow.matches){rows.forEach(row=>row.classList.remove('rs8-mobile-page-hidden'));more.hidden=true;return;}
      const filtered=rows.filter(row=>!row.hidden);
      filtered.forEach((row,i)=>row.classList.toggle('rs8-mobile-page-hidden',i>=pageSize));
      rows.filter(row=>row.hidden).forEach(row=>row.classList.remove('rs8-mobile-page-hidden'));
      const remain=filtered.length-pageSize;
      more.hidden=remain<=0;
      if(remain>0)more.textContent='Show '+Math.min(12,remain)+' more ('+filtered.length+' items)';
      document.dispatchEvent(new CustomEvent('rs8:pagination-change'));
    }
    more.addEventListener('click',()=>{pageSize+=12;update();});
    document.addEventListener('rs8:filter-change',()=>{pageSize=12;update();});
    narrow.addEventListener('change',update);
    update();
  });

  // Large audits get search, filled-count progress, and a direct jump to the next empty count.
  const countForm=document.querySelector('form[data-modal-action="audit_count"]');
  if(countForm) {
    const counted=Array.from(countForm.querySelectorAll('input[name^="counted["]'));
    const filter=countForm.querySelector('[data-audit-line-search]');
    const progress=countForm.querySelector('[data-count-progress]');
    const next=countForm.querySelector('[data-next-uncounted]');
    function updateProgress(){if(progress)progress.textContent=counted.filter(i=>i.value.trim()!=='').length+' / '+counted.length+' counted';}
    function showMatching(){
      const term=(filter?.value||'').toLowerCase().trim();
      counted.forEach(input=>{
        const row=input.closest('tr');
        if(row)row.classList.toggle('rs8-audit-row-hidden',term!==''&&!row.textContent.toLowerCase().includes(term));
      });
    }
    countForm.addEventListener('input',e=>{if(e.target===filter)showMatching(); if(counted.includes(e.target))updateProgress();});
    next?.addEventListener('click',()=>{
      if(filter)filter.value='';showMatching();
      const empty=counted.find(input=>input.value.trim()==='');
      if(empty){empty.closest('tr')?.scrollIntoView({behavior:'smooth',block:'center'});empty.focus({preventScroll:true});}
      else{next.textContent='All items counted ✓';setTimeout(()=>{next.textContent='Next uncounted';},1400);}
    });
    updateProgress();
  }

  // A slim "back to top" utility floats *above* the mobile bottom nav.
  const toTop=document.createElement('button');
  toTop.className='rs8-scroll-top';toTop.type='button';
  toTop.textContent='↑';toTop.title='Back to top';toTop.setAttribute('aria-label','Back to top');
  document.body.appendChild(toTop);
  toTop.addEventListener('click',()=>window.scrollTo({top:0,behavior:'smooth'}));
  let ticking=false;
  window.addEventListener('scroll',()=>{
    if(ticking)return;ticking=true;
    requestAnimationFrame(()=>{toTop.classList.toggle('rs8-scroll-top-visible',window.scrollY>480 && narrow.matches);ticking=false;});
  },{passive:true});

  // v6.0 — Read-only instruction cards live behind the existing table "i" button on phones.
  // Desktop keeps the full explanatory card; no operational warnings or input panels are hidden.
  function helpContent(source) {
    const result=[];
    const steps=source.querySelector('.workflow-steps');
    if(steps) result.push(Array.from(steps.querySelectorAll('span')).map(x=>x.textContent.trim()).join(' → '));
    source.querySelectorAll('li').forEach(li=>{const label=li.textContent.trim();if(label)result.push('• '+label);});
    source.querySelectorAll('.list-pill').forEach(pill=>{
      const label=pill.querySelector('b')?.textContent.trim()||'';
      const description=pill.querySelector('span')?.textContent.trim()||'';
      if(label||description)result.push((label?label+': ':'')+description);
    });
    source.querySelectorAll('p.note, .info-panel').forEach(p=>{if(p.textContent.trim())result.push(p.textContent.trim());});
    if(!result.length) result.push(source.textContent.trim());
    return result.join('\n');
  }
  document.querySelectorAll('[data-rs8-info-for]').forEach(help=>{
    const key=help.dataset.rs8InfoFor;
    const destination=Array.from(document.querySelectorAll('[data-rs8-help-anchor]'))
      .find(el=>el.dataset.rs8HelpAnchor===key);
    if(!destination)return; // Never hide instructions unless there is a reachable info button.
    const helpTitle=help.dataset.rs8HelpTitle||help.querySelector('h3')?.textContent.trim()||'Important information';
    const extra=helpTitle+'\n'+helpContent(help);
    let trigger=destination.querySelector('.rs8-card-info-line .rs8-info-trigger');
    if(trigger){
      trigger.dataset.infoText=(trigger.dataset.infoText||'')+'\n\n'+extra;
      trigger.setAttribute('aria-label','About this section and '+helpTitle);
    }else{
      const head=destination.querySelector(':scope > .card-head');
      const heading=head?.querySelector('h3')||destination.querySelector(':scope > h3');
      if(!heading)return;
      trigger=document.createElement('button');
      trigger.type='button';trigger.className='rs8-info-trigger rs8-card-info rs8-help-info';
      trigger.textContent='i';trigger.setAttribute('aria-label','About '+helpTitle);
      trigger.dataset.infoTitle=helpTitle;
      trigger.dataset.infoText=helpContent(help);
      const line=document.createElement('div');line.className='rs8-card-info-line';
      heading.parentNode.insertBefore(line,heading);
      line.append(heading,trigger);
    }
    help.classList.add('rs8-info-reference');
  });

  // v6.0 — Every read-only list table gets a proper disclosure button, with
  // a direct-access section navigator on phone layouts. Forms and editable
  // inventory counting grids are excluded so required inputs are never hidden.
  const listSections=[];
  document.querySelectorAll('.main-content section.card').forEach(card=>{
    if(card.closest('dialog,[hidden]')) return;
    // Active inventory decisions must stay visible, including on mobile.
    if(card.querySelector('.rs8-pending-decision')) return;
    const table=Array.from(card.querySelectorAll('.table-wrap table')).find(candidate=>
      candidate.closest('section.card')===card && !candidate.closest('form,dialog'));
    const cardList=card.dataset.rs8CardList
      ? Array.from(card.children).find(el=>el.classList.contains(card.dataset.rs8CardList))
      : null;
    if(!table&&!cardList)return;
    let head=Array.from(card.children).find(el=>el.classList?.contains('card-head'));
    if(!head){
      const heading=Array.from(card.children).find(el=>/^H[234]$/.test(el.tagName));
      if(!heading)return;
      head=document.createElement('div');head.className='card-head rs8-disclosure-heading';
      card.insertBefore(head,heading);head.appendChild(heading);
    }
    const heading=head.querySelector('h3,h2,h4');
    if(!heading)return;
    const label=heading.textContent.trim();
    const id='rs8-section-body-'+(listSections.length+1);
    const body=document.createElement('div');
    body.className='rs8-section-body';body.id=id;
    body.setAttribute('role','region');body.setAttribute('aria-label',label);
    head.after(body);
    while(body.nextSibling)body.appendChild(body.nextSibling);
    const toggle=document.createElement('button');
    toggle.type='button';toggle.className='rs8-section-toggle';
    toggle.setAttribute('aria-controls',id);toggle.setAttribute('aria-expanded','true');
    toggle.setAttribute('aria-label','Collapse '+label);
    toggle.innerHTML='<span class="rs8-section-toggle-label">Collapse</span><svg class="rs8-section-chevron" aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>';
    head.append(toggle);
    card.classList.add('rs8-disclosure-card');
    card.closest('.grid-2,.grid-3')?.classList.add('rs8-disclosure-layout');
    if(!card.id)card.id='rs8-table-section-'+(listSections.length+1);
    const meaningfulRows=table
      ? Array.from(table.querySelectorAll('tbody > tr')).filter(row=>!row.querySelector('td.empty,td[colspan]')&&!row.classList.contains('table-empty-row'))
      : Array.from(cardList.children).filter(row=>row.matches('.rs8-cancellation-row,.rs8-v659-queue-item'));
    const recordCount=cardList?Math.max(0,Number(card.dataset.rs8RecordCount)||0):meaningfulRows.length;
    const section={card,body,toggle,label,meaningfulRows,recordCount,defaultCollapsed:card.dataset.rs8DefaultCollapsed==='true',manual:false};
    function updateDisclosure(collapsed){
      card.classList.toggle('rs8-section-collapsed',collapsed);
      body.hidden=collapsed;
      toggle.setAttribute('aria-expanded',String(!collapsed));
      toggle.setAttribute('aria-label',(collapsed?'Expand ':'Collapse ')+label);
      const labelSpan=toggle.querySelector('.rs8-section-toggle-label');
      if(labelSpan)labelSpan.textContent=collapsed?'Expand':'Collapse';
    }
    section.expand=()=>updateDisclosure(false);
    section.setCollapsed=updateDisclosure;
    toggle.addEventListener('click',()=>{section.manual=true;updateDisclosure(!body.hidden);});
    listSections.push(section);
  });
  if(listSections.length){
    const initiallyOpen=listSections.findIndex(section=>section.recordCount>0&&!section.defaultCollapsed);
    const initiallyCollapsed=(section,i)=>section.defaultCollapsed||(narrow.matches&&(initiallyOpen<0||i!==initiallyOpen));
    listSections.forEach((section,i)=>section.setCollapsed(initiallyCollapsed(section,i)));
    narrow.addEventListener('change',()=>listSections.forEach((section,i)=>{
      if(!section.manual)section.setCollapsed(initiallyCollapsed(section,i));
    }));
    // Links to named tables expand before bringing the chosen section into view.
    function expandByHash(){
      let hash;
      try { hash=decodeURIComponent(location.hash.slice(1)); } catch (_) { return; }
      if(!hash)return;
      const section=listSections.find(s=>s.card.id===hash||s.body.querySelector('#'+CSS.escape(hash)));
      if(section){section.manual=true;section.expand();return;}
      // Older workflow links used only a hash. Resolve them server-side when
      // their record is not on the current page; never bypass warehouse scope.
      const match=/^cancellation-request-([1-9]\d{0,9})$/.exec(hash);
      if(match&&document.getElementById('cancellation-requests')){
        const target=new URL(location.href);
        if(target.searchParams.get('cancellation')===match[1]){
          const queue=listSections.find(s=>s.card.id==='cancellation-requests');
          if(queue){queue.expand();queue.card.scrollIntoView({block:'start'});}
          return;
        }
        for(const key of Array.from(target.searchParams.keys()))if(key.startsWith('cq_'))target.searchParams.delete(key);
        target.searchParams.set('cancellation',match[1]);
        location.replace(target.href);
      }
    }
    if(location.hash)expandByHash();
    window.addEventListener('hashchange',expandByHash);
    document.querySelectorAll('a[href="#cancellation-requests"]').forEach(link=>{
      link.addEventListener('click',()=>listSections.find(s=>s.card.id==='cancellation-requests')?.expand());
    });
  }
  if(listSections.length>1){
    const nav=document.createElement('nav');nav.className='rs8-section-jump';
    nav.setAttribute('aria-label','Jump to a table');
    const lead=document.createElement('span');lead.className='rs8-section-jump-label';lead.textContent='Tables';
    nav.append(lead);
    listSections.forEach(section=>{
      const button=document.createElement('button');button.type='button';
      button.className='rs8-jump-chip';
      const count=section.recordCount;
      const shortLabel=({
        'Append-only physical stock movement ledger':'Stock movements',
        'User action history':'User actions',
        'Inventory by product':'Products',
        'Physical bin breakdown':'Bin stocks',
        'Registered warehouses':'Warehouses',
        'Warehouses & stock bins':'Stock bins',
        'Expected deliveries & receipts':'Deliveries',
        'Transaction cancellation / DR void approvals':'Cancellation requests',
        'Prechecked Receiving & Releasing approvals':'Receiving / Releasing',
        'Product master list':'Product list',
        'User accounts & warehouse access':'Users'
      })[section.label] || (section.label.length>27 ? section.label.slice(0,26)+'…' : section.label);
      button.textContent=shortLabel+' · '+count;
      button.setAttribute('aria-label','Show '+section.label+', '+count+' records');
      button.addEventListener('click',()=>{
        section.manual=true;section.expand();
        section.card.scrollIntoView({behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth',block:'start'});
      });
      nav.append(button);
    });
    const quick=document.querySelector('.main-content > .rs8-mobile-quick-actions');
    const pageHead=document.querySelector('.main-content > .page-header');
    if(quick)quick.after(nav);else if(pageHead)pageHead.after(nav);
  }


  // v6.2 — The same server-rendered Inventory Tools menu serves desktop and mobile.
  // No duplicated transfer launchers or links to the page we are already viewing.
  const inventoryTools=document.getElementById('rs8-inventory-tools');
  if(inventoryTools){
    const transferLaunch=inventoryTools.querySelector('[data-open-modal-action="transfer_create"]');
    const desktopLaunch=document.querySelector('.rs8-desktop-stock-actions [data-open-modal-action="transfer_create"]');
    const transferPanel=document.getElementById('rs8-transfer-panel');
    // The form still exists and is opened by app.js. Hide only its duplicated
    // inline launcher, and only if the functional tools launcher is available.
    if(transferPanel && ((transferLaunch && !transferLaunch.hidden) || (desktopLaunch && !desktopLaunch.hidden))){
      transferPanel.classList.add('rs8-inventory-transfer-inline-hidden');
    }
    inventoryTools.querySelectorAll('.rs8-inventory-tools-body > *').forEach(action=>{
      action.addEventListener('click',()=>{inventoryTools.open=false;});
    });
    document.addEventListener('click',event=>{
      if(inventoryTools.open && !inventoryTools.contains(event.target)) inventoryTools.open=false;
    });
    document.addEventListener('keydown',event=>{
      if(event.key==='Escape' && inventoryTools.open){
        inventoryTools.open=false;
        inventoryTools.querySelector('summary')?.focus({preventScroll:true});
      }
    });
  }

  // v6.73: Current Stocks now launches Transfer from the Inventory table
  // header. Avoid a duplicate transfer form card below the stock tables.
  const stockCardTransfer=document.querySelector('.rs8-stock-card-actions [data-open-modal-action="transfer_create"]');
  const stockInlineTransfer=document.getElementById('rs8-transfer-panel');
  if(stockCardTransfer && !stockCardTransfer.hidden && stockInlineTransfer){
    stockInlineTransfer.classList.add('rs8-inventory-transfer-inline-hidden');
  }

  // v6.1 — Native details cards show a prominent chevron and can be opened with
  // keyboard or tap; the readable title and record count are always visible.
  document.querySelectorAll('details.products-import-history').forEach(details=>{
    const summary=details.querySelector(':scope > summary');
    if(!summary)return;
    summary.setAttribute('aria-label',summary.querySelector('b')?.textContent.trim()+' - expand or collapse');
  });

  // v6.1 — Avoid second copies of forms/buttons on small screens. Only hide an
  // inline launch card when the real form has an active matching top action.
  document.querySelectorAll('[data-rs8-inline-action]').forEach(card=>{
    const key=card.getAttribute('data-rs8-inline-action');
    const shortcut=Array.from(document.querySelectorAll('.rs8-mobile-quick-actions [data-open-modal-action]'))
      .find(button=>button.getAttribute('data-open-modal-action')===key && !button.hidden);
    if(shortcut)card.classList.add('rs8-inline-action-duplicated');
  });

  // v6.1 — Show all-selection access on phone even though table column headers
  // become hidden in card mode. Never select records hidden by filters/pagination.
  const deleteToolbar=document.querySelector('.bulk-delete-toolbar');
  const selectShown=deleteToolbar?.querySelector('[data-toggle-select-shown]');
  const productsTable=document.getElementById('rs8-products');
  if(deleteToolbar && selectShown && productsTable){
    const boxes=Array.from(productsTable.querySelectorAll('input[data-product-select]'));
    const visible=()=>boxes.filter(box=>{
      const row=box.closest('tr');
      return row && !row.hidden && !row.classList.contains('rs8-mobile-page-hidden') && !row.classList.contains('rs8-page-hidden');
    });
    function refreshSelection(){
      const count=boxes.filter(box=>box.checked).length;
      deleteToolbar.classList.toggle('rs8-has-selection',count>0);
      const shown=visible();
      const all=shown.length>0 && shown.every(box=>box.checked);
      selectShown.textContent=all?'Unselect shown':'Select shown';
      selectShown.disabled=shown.length===0;
    }
    selectShown.addEventListener('click',()=>{
      const shown=visible();
      const select=!shown.every(box=>box.checked);
      shown.forEach(box=>{box.checked=select;});
      if(shown[0])shown[0].dispatchEvent(new Event('change',{bubbles:true}));
      refreshSelection();
    });
    productsTable.addEventListener('change',event=>{if(event.target.matches('input[data-product-select]'))refreshSelection();});
    document.addEventListener('rs8:filter-change',refreshSelection);
    document.addEventListener('rs8:pagination-change',refreshSelection);
    refreshSelection();
  }

});
