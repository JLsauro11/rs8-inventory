'use strict';
// RS8 Inventory UI — progressive enhancement. Server-side permissions, CSRF and stock
// movement checks remain the authority; no inventory is edited in client-side state.
document.addEventListener('DOMContentLoaded', () => {
  const sidebar = document.getElementById('sidebar');
  const toggles = Array.from(document.querySelectorAll('[data-toggle-nav]'));
  let lastNavToggle = toggles[0] || null;
  const backdrop = document.querySelector('[data-close-nav]');
  function setNav(open) {
    sidebar?.classList.toggle('visible', !!open);
    backdrop?.classList.toggle('visible', !!open);
    toggles.forEach(toggle => toggle.setAttribute('aria-expanded', open ? 'true' : 'false'));
    document.body.classList.toggle('sidebar-is-open', !!open);
    sidebar?.setAttribute('aria-hidden', open || window.matchMedia('(min-width:921px)').matches ? 'false':'true');
    if (open) sidebar?.querySelector('.nav-link')?.focus({preventScroll:true});
    else if (document.activeElement && sidebar?.contains(document.activeElement)) lastNavToggle?.focus({preventScroll:true});
  }
  toggles.forEach(toggle => toggle.addEventListener('click', () => {lastNavToggle=toggle; setNav(!sidebar?.classList.contains('visible'));}));
  backdrop?.addEventListener('click', () => setNav(false));
  sidebar?.querySelectorAll('.nav-link').forEach(link => link.addEventListener('click', () => setNav(false)));
  window.addEventListener('resize', () => { if (window.innerWidth > 920 && sidebar?.classList.contains('visible')) setNav(false); });
  if (window.innerWidth <= 920) sidebar?.setAttribute('aria-hidden','true');
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape') setNav(false);
  });

  // Keep tables readable on narrow screens: labels turn ordinary list rows into cards.
  // Physical counting grids stay in a horizontally scrollable table inside their dialogs.
  document.querySelectorAll('.table-wrap table').forEach(table => {
    if (table.classList.contains('no-card-table')) return;
    const labels = Array.from(table.querySelectorAll('thead th'), th => th.textContent.trim());
    table.querySelectorAll('tbody tr').forEach(row => {
      row.querySelectorAll(':scope > td').forEach((cell, index) => {
        cell.dataset.label = labels[index] || (index === labels.length - 1 ? 'Action' : 'Details');
        if (cell.querySelector('input, select, textarea')) cell.classList.add('has-form-input');
      });
    });
    table.classList.add('mobile-cards');
  });

  // Filter physical bins inside the new releasing request by its selected
  // warehouse, including cloned multi-item rows. No data from other warehouses
  // is posted by accident; PHP enforces the same rule on the server.
  function filterOutboundBins(form) {
    if (!form) return;
    const location = form.querySelector('select[name="location_id"]');
    if (!location) return;
    form.querySelectorAll('select[data-scoped-bin-select]').forEach(select => {
      Array.from(select.options).forEach(option => {
        const matches = !option.value || (!!location.value && option.dataset.locationId === location.value);
        option.disabled = !matches;
        option.hidden = !matches;
      });
      if (select.selectedOptions[0]?.disabled) select.value = '';
      window.RS8SearchSelect?.refresh(select);
    });
  }
  document.addEventListener('change', event => {
    if (event.target?.matches?.('select[name="location_id"]')) filterOutboundBins(event.target.form);
  });
  // New product/dispatch/return lines retain the server-provided field naming.
  document.addEventListener('click', event => {
    if (!(event.target instanceof Element)) return;
    const add = event.target.closest('[data-add-line]');
    if (add) {
      const target = document.getElementById(add.dataset.addLine);
      const template = document.getElementById(add.dataset.template);
      if (target && template instanceof HTMLTemplateElement) {target.appendChild(template.content.cloneNode(true));filterOutboundBins(target.closest('form'));}
    }
    const remove = event.target.closest('[data-remove-line]');
    if (remove) {
      const row = remove.closest('.item-line');
      if (row) {
        const approved=row.dispatchEvent(new CustomEvent('rs8:before-remove-line',{bubbles:true,cancelable:true,detail:{trigger:remove}}));
        if (!approved) return;
        if (row.parentElement.querySelectorAll('.item-line').length > 1) row.remove();
      }
    }
  });

  document.querySelectorAll('[data-live-search]').forEach(input => {
    input.addEventListener('input', () => {
      const value = input.value.trim().toLowerCase();
      const table = document.getElementById(input.dataset.liveSearch);
      if (!table) return;
      table.querySelectorAll('tbody tr').forEach(row => {
        row.hidden = !row.textContent.toLowerCase().includes(value);
      });
    });
  });


  // v5.6: fixed-filter table controls; never affect server warehouse access scoping.
  const rs8TableFilters = new Map();
  document.querySelectorAll('[data-filters-for]').forEach(toolbar => {
    const id=toolbar.dataset.filtersFor;
    const table=document.getElementById(id);
    if (!table) return;
    rs8TableFilters.set(id, {toolbar,table});
    const apply=() => {
      const needle=(toolbar.querySelector('[data-table-search]')?.value||'').trim().toLocaleLowerCase();
      const filters=Array.from(toolbar.querySelectorAll('select[data-filter-key]'));
      const from=toolbar.querySelector('[data-filter-date-from]')?.value||'';
      const to=toolbar.querySelector('[data-filter-date-to]')?.value||'';
      const dateBasis=toolbar.querySelector('[data-filter-date-basis]')?.value||'created';
      let total=0, visible=0;
      table.querySelectorAll('tbody tr').forEach(row => {
        if (row.classList.contains('table-empty-row') || row.querySelector('td.empty')) return;
        total++;
        const rowDate=(row.getAttribute('data-filter-date-'+dateBasis)||'').slice(0,10);
        const dateMatch=(!from&&!to) || (!!rowDate&&(!from||rowDate>=from)&&(!to||rowDate<=to));
        const matched=(!needle || row.textContent.toLocaleLowerCase().includes(needle)) && dateMatch &&
          filters.every(select => !select.value || row.getAttribute('data-filter-'+select.dataset.filterKey)===select.value);
        row.hidden=!matched;
        if (matched) visible++;
        else row.querySelectorAll('[data-product-select]').forEach(cb => {cb.checked=false;});
      });
      const count=toolbar.querySelector('[data-filter-count]');
      if (count) count.textContent=visible+' of '+total+' records';
      document.dispatchEvent(new CustomEvent('rs8:filter-change'));
    };
    toolbar.addEventListener('input',apply);
    toolbar.addEventListener('change',apply);
    toolbar.querySelector('[data-filter-reset]')?.addEventListener('click', () => {
      toolbar.querySelectorAll('input, select').forEach(el=>{el.value='';});
      const dateBasis=toolbar.querySelector('[data-filter-date-basis]');
      if (dateBasis) dateBasis.selectedIndex=0;
      apply();
    });
    apply();
  });

  // Bulk-select only visible product rows, never accidentally hidden filter matches.
  const selection=document.getElementById('rs8-multi-delete');
  if (selection) {
    const items=Array.from(document.querySelectorAll('#rs8-products input[data-product-select]'));
    const allBox=document.querySelector('[data-select-visible-products]');
    const count=document.querySelector('[data-selected-count]');
    const button=document.querySelector('[data-delete-selected]');
    const refresh=()=>{
      const chosen=items.filter(i=>i.checked).length;
      if(count) count.textContent=String(chosen);
      if(button) button.disabled=chosen===0;
      const visible=items.filter(i=>!i.closest('tr')?.hidden && !i.closest('tr')?.classList.contains('rs8-mobile-page-hidden') && !i.closest('tr')?.classList.contains('rs8-page-hidden'));
      if(allBox) {
        allBox.checked=visible.length>0 && visible.every(i=>i.checked);
        allBox.indeterminate=visible.some(i=>i.checked) && !allBox.checked;
      }
    };
    allBox?.addEventListener('change',()=>{
      items.filter(i=>!i.closest('tr')?.hidden && !i.closest('tr')?.classList.contains('rs8-mobile-page-hidden') && !i.closest('tr')?.classList.contains('rs8-page-hidden')).forEach(i=>{i.checked=allBox.checked;});
      refresh();
    });
    items.forEach(i=>i.addEventListener('change',refresh));
    document.addEventListener('rs8:filter-change', refresh);
    document.addEventListener('rs8:pagination-change', refresh);
    refresh();
  }

  // Native accessible modal for one-step Excel upload; SweetAlert remains optional.
  document.querySelectorAll('[data-open-dialog]').forEach(trigger=>{
    trigger.addEventListener('click',()=>{
      const dialog=document.getElementById(trigger.dataset.openDialog);
      if (!(dialog instanceof HTMLDialogElement)) return;
      dialog.showModal();
      dialog.querySelector('select,input:not([type=hidden])')?.focus({preventScroll:true});
    });
  });
  document.querySelectorAll('dialog [data-close-dialog]').forEach(button => button.addEventListener('click',()=>button.closest('dialog')?.close()));
  // Backdrop clicks do not close any dialog (shared v6.10 policy).
  document.querySelectorAll('.rs8-direct-upload').forEach(form=>{
    const submit=form.querySelector('[data-import-submit]');
    const message=form.querySelector('[data-import-working]');
    const originalText=submit?.textContent ?? '';
    function restore(){
      delete form.dataset.submitting;
      if(submit){submit.disabled=false;submit.textContent=originalText;}
      if(message)message.hidden=true;
      const dialog=form.closest('dialog');
      dialog?.querySelectorAll('[data-close-dialog]').forEach(control=>control.disabled=false);
    }
    form.addEventListener('submit',event=>{
      if(form.dataset.submitting==='1'){event.preventDefault();return;}
      if(!form.checkValidity())return;
      form.dataset.submitting='1';
      // A truthful processing state, not a fake percentage progress bar.
      if(message)message.hidden=false;
      if(submit){submit.disabled=true;submit.textContent='Processing Excel…';}
      form.closest('dialog')?.querySelectorAll('[data-close-dialog]').forEach(control=>control.disabled=true);
    });
    // Back-forward cache or a cancelled navigation must not leave the form locked.
    window.addEventListener('pageshow',restore);
    form.addEventListener('rs8:modal-reset',restore);
    form.closest('dialog')?.addEventListener('cancel',event=>{
      if(form.dataset.submitting==='1')event.preventDefault();
    });
  });

  // Edit remains metadata-only. The create modal can register a new
  // identity or post the first count of an existing identity at another warehouse.
  function setProductInitialMode(form,isEdit) {
    if (!form || form.dataset.modalAction!=='product_save') return;
    const mode=form.querySelector('[data-product-entry-mode]');
    const modePicker=form.querySelector('[data-product-mode-picker]');
    const existingPicker=form.querySelector('[data-product-existing-picker]');
    const metadata=form.querySelector('[data-product-metadata-fields]');
    if(modePicker)modePicker.hidden=!!isEdit;
    if(mode){
      mode.disabled=!!isEdit;
      if(isEdit)mode.value='new';
    }
    const useExisting=!isEdit && mode?.value==='existing';
    if(existingPicker){
      existingPicker.hidden=!useExisting;
      existingPicker.querySelectorAll('input,select,textarea').forEach(el=>{el.disabled=!useExisting;});
    }
    if(metadata){
      metadata.hidden=useExisting;
      metadata.querySelectorAll('input,select,textarea').forEach(el=>{el.disabled=useExisting;});
    }
    const panel=form.querySelector('[data-new-stock-fields]');
    const skuNote=form.querySelector('[data-auto-sku-note]');
    if (panel){
      panel.hidden=!!isEdit;
      panel.querySelectorAll('input,select,textarea').forEach(el=>{el.disabled=!!isEdit;});
    }
    if (skuNote) skuNote.hidden=!!isEdit||useExisting;
    const existingBegbal=form.querySelector('[data-existing-begbal-fields]');
    const begbalLink=form.querySelector('[data-existing-begbal-link]');
    const itemId=String(form.querySelector('[name="id"]')?.value||'');
    const validEdit=!!isEdit && /^[1-9]\d*$/.test(itemId);
    if(existingBegbal)existingBegbal.hidden=!validEdit;
    if(begbalLink){
      if(validEdit)begbalLink.href='index.php?page=products&begbal_product_id='+encodeURIComponent(itemId)+'#rs8-begbal-date';
      else begbalLink.removeAttribute('href');
    }
    const submit=form.querySelector('button[type=submit]');
    if (submit) submit.textContent=isEdit?'Save Product Changes':useExisting?'Save Beginning Balance':'Add Product & Beginning Stock';
  }

  function bindProductEntryMode(form){
    const mode=form.querySelector('[data-product-entry-mode]');
    if(!mode)return;
    const isEdit=()=>/^[1-9]\d*$/.test(String(form.querySelector('[name="id"]')?.value||''));
    const reconfirm=()=>{const checkbox=form.querySelector('[name="confirmed"]');if(checkbox)checkbox.checked=false;};
    mode.addEventListener('change',()=>{reconfirm();setProductInitialMode(form,isEdit());});
    form.querySelector('[name="existing_product_id"]')?.addEventListener('change',reconfirm);
    form.querySelector('[name="location_id"]')?.addEventListener('change',reconfirm);
    form.addEventListener('reset',()=>queueMicrotask(()=>setProductInitialMode(form,isEdit())));
    setProductInitialMode(form,isEdit());
  }

  // Accessible non-browser fallback if SweetAlert2 CDN is temporarily unreachable.
  // Fallback also uses a modal dialog, never window.alert or window.confirm.
  function fallbackDialog(title, content, isConfirm = false) {
    return new Promise(resolve => {
      const box = document.createElement('dialog');
      box.className = 'rs8-fallback-dialog';
      box.setAttribute('closedby', 'closerequest');
      const head = document.createElement('div');
      head.className = 'rs8-fallback-head';
      const heading = document.createElement('h2');
      heading.textContent = title;
      const close = document.createElement('button');
      close.type = 'button'; close.className = 'rs8-fallback-close'; close.textContent = '\u00d7';
      close.setAttribute('aria-label', 'Close dialog'); close.title = 'Close';
      head.append(heading, close);
      const body = document.createElement('div');
      body.className = 'rs8-fallback-body';
      if (content instanceof Node) body.appendChild(content);
      else { const message = document.createElement('p'); message.textContent = String(content); body.appendChild(message); }
      box.append(head, body);
      const actions = document.createElement('div');
      actions.className = 'rs8-fallback-actions';
      if (isConfirm) {
        const cancel = document.createElement('button');
        cancel.type = 'button'; cancel.className = 'btn secondary'; cancel.textContent = 'Cancel';
        const yes = document.createElement('button');
        yes.type = 'button'; yes.className = 'btn primary'; yes.textContent = 'Yes, continue';
        actions.append(cancel, yes);
        yes.addEventListener('click', () => {box.dataset.accepted = '1';box.close();});
        cancel.addEventListener('click', () => box.close());
      }
      if (isConfirm) box.append(actions);
      close.addEventListener('click', () => box.close());
      box.addEventListener('close', () => {
        resolve(box.dataset.accepted === '1');
        box.remove();
      }, {once:true});
      document.body.appendChild(box);
      if (typeof box.showModal === 'function') box.showModal();
      else box.setAttribute('open','');
    });
  }

  // Location dropdown applies to the WHOLE system on the server after POST.
  document.querySelectorAll('select[data-auto-submit]').forEach(select => {
    select.addEventListener('change', () => select.form?.requestSubmit());
  });
  // Show warehouse checkboxes only for non-admin user roles.
  function updateLocationRole(form) {
    const role = form.querySelector('[data-location-role-select]');
    const box = form.querySelector('[data-location-role-container]');
    if (role && box) {
      box.hidden = role.value === 'admin';
      box.querySelectorAll('input[name="location_ids[]"]').forEach(c => { c.disabled = role.value === 'admin'; });
    }
  }
  document.querySelectorAll('form [data-location-role-select]').forEach(role => {
    role.addEventListener('change', () => updateLocationRole(role.form));
    updateLocationRole(role.form);
  });
  // Every create/edit/count document form becomes a SweetAlert2 dialog on the client.
  // Native HTML forms are MOVED, not recreated: file attachments, CSRF and array fields survive.
  const forms = new Map();
  document.querySelectorAll('form[data-modal-form]:not([data-rs8-approval-form])').forEach(form => {
    const anchor = document.createComment('RS8 original form placement');
    form.parentNode.insertBefore(anchor, form);
    form.hidden = true;
    const originalSubmit = Array.from(form.querySelectorAll('button')).find(button => button.type === 'submit');
    const actionLabel = form.dataset.modalAction === 'outbound_create' ? 'Create release request →' : (originalSubmit?.textContent.trim() || 'Open form');
    const openButton = document.createElement('button');
    openButton.type = 'button';
    const buttonClasses = (originalSubmit?.className || 'btn primary').split(/\s+/).filter(c => c !== 'block');
    openButton.className = Array.from(new Set(buttonClasses.concat(['rs8-modal-trigger']))).join(' ');
    openButton.textContent = actionLabel;
    openButton.setAttribute('aria-haspopup', 'dialog');
    anchor.parentNode.insertBefore(openButton, anchor);
    form.dataset.originalSubmitLabel = actionLabel;
    if(form.dataset.modalAction==='product_save')bindProductEntryMode(form);
    const formAction = form.dataset.modalAction || form.querySelector('[name="action"]')?.value;
    if (formAction) { forms.set(formAction, form); openButton.dataset.forModalAction=formAction; }

    let open = false;
    function restore() {
      if (!open) return;
      open = false;
      delete form.dataset.rs8ModalOpen;
      document.dispatchEvent(new CustomEvent('rs8:modal-closed',{detail:{action:formAction}}));
      // Specific Receiving/Releasing handlers also clear in-memory OCR, async
      // scan generations and dynamically added line items, not just fields.
      if(formAction==='receiving_create'||formAction==='outbound_create')form.dispatchEvent(new CustomEvent('rs8:modal-close'));
      form.dispatchEvent(new CustomEvent('rs8:modal-reset'));
      form.reset();
      // A dedicated replacement is never recycled into an ordinary new entry.
      const replacementContext=form.querySelector('[name="replacement_context_id"]');
      // Clear the original ID when abandoning a legacy replacement upload.
      if(!replacementContext&&!form.querySelector('[name="receipt_draft_id"]')){
        const original=form.querySelector('[name="replacement_record_id"]');
        if(original){original.defaultValue='';original.value='';original.closest('details')?.removeAttribute('open');}
      }
      // Server-approved OCR drafts are restored from their immutable resume
      // payload instead of losing existing approved document information.
      if(form.querySelector('[name="receipt_draft_id"]'))form.dispatchEvent(new CustomEvent('rs8:restore-approved-draft'));
      form.noValidate=false;
      delete form.dataset.confirmed;
      if(formAction==='product_save') {
        const id=form.querySelector('[name="id"]'); if(id) id.value='0';
        setProductInitialMode(form,false);
      }
      updateLocationRole(form);
      anchor.parentNode?.insertBefore(form, anchor.nextSibling);
      form.hidden = true;
      form.classList.remove('rs8-dialog-form');
      if(replacementContext){
        const target=new URL(window.location.href);
        target.searchParams.delete('replace_record');
        window.location.replace(target.toString());
      }
    }
    function showDialog(overrideTitle) {
      if (open) return;
      open = true;
      form.dataset.rs8ModalOpen='1';
      document.dispatchEvent(new CustomEvent('rs8:modal-open',{detail:{action:formAction}}));
      form.hidden = false;
      form.classList.add('rs8-dialog-form');
      const title = overrideTitle || (form.querySelector('[name="replacement_context_id"]')?'Create corrected replacement':form.dataset.modalTitle) || 'Complete form';
      if (window.Swal?.fire) {
        window.Swal.fire({
          titleText: title,
          html: form,
          width: form.dataset.modalWide === '1' ? 'min(94vw, 1100px)' : 'min(94vw, 690px)',
          showConfirmButton: false,
          showCloseButton: true,
          showCancelButton: false,
          padding: '1.45rem',
          allowOutsideClick: false,
          customClass: { popup: 'rs8-swal-form-popup', title: 'rs8-swal-form-title', htmlContainer: 'rs8-swal-form-content' },
          didOpen: () => {
            const focusField = Array.from(form.querySelectorAll('input:not([type=hidden]):not([readonly]), select, textarea')).find(el=>!el.disabled && !el.closest('[hidden],[aria-hidden="true"]'));
            focusField?.focus({preventScroll: true});
          },
          willClose: restore
        }).then(restore);
      } else {
        fallbackDialog(title, form).then(restore);
      }
    }
    openButton.addEventListener('click', () => {
      if (form.dataset.modalAction === 'product_save') {
        form.reset();
        const id=form.querySelector('[name="id"]'); if (id) id.value='0';
        const name=form.elements.namedItem('name');if(name)name.value='';
        const pkg=form.elements.namedItem('pcs_per_box');if(pkg)pkg.value='';
        const threshold=form.elements.namedItem('reorder_level');if(threshold)threshold.value='0';
        setProductInitialMode(form,false);
      }
      showDialog();
    });
    filterOutboundBins(form);
    form.__rs8OpenModal = showDialog;
  });

  // Quick actions are accessible before long product/transaction tables on phones.
  document.querySelectorAll('[data-open-modal-action]').forEach(trigger => {
    const linkedForm = forms.get(trigger.dataset.openModalAction);
    if (!linkedForm?.__rs8OpenModal) { trigger.hidden = true; return; }
    trigger.addEventListener('click', event => {
      event.preventDefault();
      linkedForm.__rs8OpenModal();
    });
  });

  // Quick edit buttons prefill their target form, then open that form in a popup.
  document.addEventListener('click', event => {
    if (!(event.target instanceof Element)) return;
    const edit = event.target.closest('[data-edit-form]');
    if (!edit) return;
    event.preventDefault();
    const form = forms.get(edit.dataset.editForm);
    if (!form) return;
    let data;
    try { data = JSON.parse(edit.dataset.record || '{}'); }
    catch { return; }
    form.reset();
    Object.entries(data).forEach(([name,value]) => {
      if (name === 'location_ids' && Array.isArray(value)) {
        const ids = new Set(value.map(String));
        form.querySelectorAll('input[name="location_ids[]"]').forEach(box => { box.checked = ids.has(box.value); });
        return;
      }
      const field = form.elements.namedItem(name);
      if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement) field.value = String(value ?? '');
    });
    updateLocationRole(form);
    const submit = Array.from(form.querySelectorAll('button')).find(b => b.type === 'submit');
    if (submit) submit.textContent = 'Save changes →';
    if(form.dataset.modalAction==='product_save') setProductInitialMode(form,true);
    form.__rs8OpenModal?.(edit.dataset.editTitle || 'Edit record');
  });
  // Existing bookmarks with product edit query still open the modal automatically.
  const params = new URLSearchParams(window.location.search);
  const replacement = params.get('replace_record');
  if(replacement && /^\d+$/.test(replacement) && !document.querySelector('[data-flash]')){
    const action = params.get('page')==='receivings'?'receiving_create':params.get('page')==='releasings'?'outbound_create':'';
    const form=forms.get(action);
    const field=form?.querySelector('[name="replacement_context_id"]');
    if(field && field.value===replacement) requestAnimationFrame(()=>form.__rs8OpenModal?.('Create corrected replacement'));
  }
  const preselected = params.get('edit');
  if (preselected && params.get('page') === 'products' && !document.querySelector('[data-flash]')) {
    const form = forms.get('product_save');
    if (form?.querySelector('[name="id"]')?.value === preselected) form.__rs8OpenModal?.('Edit product');
  }

  async function confirmAction(message, confirmText = 'Yes, continue') {
    if (window.Swal?.fire) {
      const answer = await window.Swal.fire({
        icon:'question', titleText:'Please confirm', text:message,
        showCancelButton:true, confirmButtonText: confirmText,
        cancelButtonText:'Cancel', reverseButtons:true, allowOutsideClick:false,
        confirmButtonColor:'#dc3444', cancelButtonColor:'#64748b',
        customClass:{popup:'rs8-swal-confirm-popup', title:'rs8-swal-confirm-title'}
      });
      return !!answer.isConfirmed;
    }
    return fallbackDialog('Please confirm', message, true);
  }
  document.addEventListener('submit', event => {
    if (!(event.target instanceof HTMLFormElement)) return;
    const form = event.target;
    // Prechecked Receiving/Releasing already use RS8EntryFeedback.confirm.
    // Never show a second generic approval dialog for the same stock movement.
    if (form.hasAttribute('data-rs8-approval-form')) return;
    if (!form.dataset.confirm || form.dataset.confirmed === '1') return;
    event.preventDefault();
    const submitter = event.submitter;
    const label = submitter?.textContent.trim() || 'Confirm';
    confirmAction(form.dataset.confirm, label).then(accepted => {
      if (!accepted) return;
      form.dataset.confirmed = '1';
      if (submitter && submitter.form === form) form.requestSubmit(submitter);
      else form.requestSubmit();
    });
  }, true);

  // Redirect-based flashes are presented as SweetAlert2 notices, not browser alert().
  const flashes = Array.from(document.querySelectorAll('[data-flash]'));
  if (flashes.length && window.Swal?.fire) {
    flashes.forEach(node => node.hidden = true);
    const message = flashes[flashes.length - 1];
    const type = message.dataset.flash;
    const content = message.textContent.trim();
    window.Swal.fire({
      icon: type === 'error' ? 'error' : type === 'warning' ? 'warning' : 'success',
      titleText: type === 'error' ? 'Action unsuccessful' : 'Saved successfully',
      text: content,
      toast: type === 'success',
      position: type === 'success' ? 'top-end' : 'center',
      showConfirmButton: type !== 'success',
      timer: type === 'success' ? 3300 : undefined,
      timerProgressBar: type === 'success',
      allowOutsideClick:false,
      customClass: {popup:type === 'success' ? 'rs8-swal-confirm-popup rs8-swal-toast-popup' : 'rs8-swal-confirm-popup', title:type === 'success' ? 'rs8-swal-toast-title' : 'rs8-swal-confirm-title'}
    });
  }
  // Report core UI health; the shared page no longer waits for this marker.
  document.documentElement.dataset.rs8CoreReady = '1';
});
