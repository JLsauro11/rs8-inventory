'use strict';
/** v6.60: Quick Good / For Packaging / Damage per-item workflow with auto-quantity adjustment. */
(()=>{
  let splitSeed=0;
  function integer(value){const n=Number.parseInt(String(value ?? '').trim(),10);return Number.isFinite(n)?n:0;}
  function parentForm(row){return row.closest('form');}
  function qtyInput(row){return row?.querySelector('input[name="qty[]"]');}
  function rowQty(row){return integer(qtyInput(row)?.value||0);}
  function getCondition(row){return row?.querySelector('[data-rs8-condition]')?.value || 'good';}
  function getGoodMap(row){
    try{return JSON.parse(parentForm(row)?.querySelector('[data-rs8-good-bin-map]')?.textContent||'{}');}catch(_){return {};}
  }
  function getRowProductKey(row){
    const product=row?.querySelector('select[name="product_id[]"]')?.value||'';
    const source=row?.querySelector('select[name="bin_id[]"]')?.value||'';
    return `${product}|${source}`;
  }
  function makeSplitGroup(row){
    if(!row.dataset.rs8SplitGroup)row.dataset.rs8SplitGroup=`split-${Date.now()}-${++splitSeed}`;
    return row.dataset.rs8SplitGroup;
  }
  function notifyFormChange(form){
    if(!form)return;
    form.dispatchEvent(new Event('input',{bubbles:true}));
    form.dispatchEvent(new Event('change',{bubbles:true}));
  }
  function qualityBinMap(row){
    try{return JSON.parse(parentForm(row)?.querySelector('[data-rs8-quality-bin-map]')?.textContent||'{}');}catch(_){return {};}
  }
  function qualityRoute(row,type){
    const location=parentForm(row)?.querySelector('select[name="location_id"]')?.value||'';
    return qualityBinMap(row)[String(location)]?.[type]||null;
  }
  function checkedWarehouse(row){
    return parentForm(row)?.querySelector('select[name="location_id"]')?.value||'';
  }
  function qualityNotice(row,message,title='Please check your entry'){
    const form=parentForm(row);
    return window.RS8EntryFeedback?.error?.(message,{form,title,focusTarget:form?.querySelector('select[name="location_id"]')})||Promise.resolve(false);
  }
  function qualityError(row,warehouse,receiving){
    const cond=row.querySelector('[data-rs8-condition]');
    if(!cond)return 'Verify the item condition.';
    const type=cond.value;
    if(!['good','for_packaging','damaged'].includes(type))return 'Choose Good / For Packaging / Damage.';
    const select=row.querySelector('select[name="quality_bin_id[]"]');
    if(type==='good'){
      if(select?.value)return 'Good items must not use a non-sellable destination.';
      if(receiving){
        const config=getGoodMap(row)[String(warehouse||'')];
        if(!config?.ready)return 'Configure exactly one Available / MAIN bin in the selected warehouse for Good stock.';
      }
      return '';
    }
    const route=qualityRoute(row,type);
    if(!route?.ready || !route?.id)return `No unique active ${type==='for_packaging'?'FOR PACKAGING':'DAMAGED'} bin is configured for this warehouse.`;
    if(String(select?.value||'')!==String(route.id))return `Automatic ${type==='for_packaging'?'FOR PACKAGING':'DAMAGED'} bin assignment does not match the selected warehouse.`;
    const chosen=select.selectedOptions[0];
    if(chosen?.disabled || chosen?.dataset.locationId!==String(warehouse||'') || chosen?.dataset.binType!==type)return `Use a valid ${type==='for_packaging'?'For Packaging':'Damaged'} bin in the selected warehouse.`;
    return '';
  }
  function setCondition(row,type,{clearException=false}={}){
    const select=row?.querySelector('[data-rs8-condition]');
    if(!select)return;
    select.value=type;
    const targetSelect=row.querySelector('select[name="quality_bin_id[]"]');
    const reasonInput=row.querySelector('input[name="quality_note[]"]');
    if(clearException || type==='good'){
      if(targetSelect)targetSelect.value='';
      if(reasonInput)reasonInput.value='';
    }
  }
  function renderQuickButtons(row,quality){
    row.querySelectorAll('[data-rs8-quick-condition],[data-rs8-quick-split]').forEach(btn=>btn.classList.remove('is-active'));
    const good=row.querySelector('[data-rs8-quick-condition="good"]');
    if(good)good.classList.toggle('is-active',quality==='good');
    const for_packaging=row.querySelector('[data-rs8-quick-split="for_packaging"]');
    if(for_packaging)for_packaging.classList.toggle('is-active',quality==='for_packaging');
    const damaged=row.querySelector('[data-rs8-quick-split="damaged"]');
    if(damaged)damaged.classList.toggle('is-active',quality==='damaged');
  }
  function renderRow(row){
    const select=row.querySelector('[data-rs8-condition]');if(!select)return;
    const form=parentForm(row);const mode=form?.querySelector('[name="receiving_input_mode"], [name="outbound_input_mode"]');
    const receiving=!!form?.querySelector('[name="receiving_input_mode"]');
    const selectedWarehouse=form?.querySelector('select[name="location_id"]')?.value;
    const quality=select.value, exception=quality!=='good';
    const target=row.querySelector('[data-rs8-quality-target]');
    const reason=row.querySelector('[data-rs8-quality-reason]');
    const targetSelect=row.querySelector('select[name="quality_bin_id[]"]');
    const reasonInput=row.querySelector('input[name="quality_note[]"]');
    const hint=row.querySelector('[data-rs8-good-hint]');
    const splitEditor=row.querySelector('[data-rs8-split-editor]');
    if(target)target.hidden=true;if(reason)reason.hidden=true;
    if(!exception){if(targetSelect?.value)targetSelect.value='';if(reasonInput?.value)reasonInput.value='';}
    if(exception && targetSelect){
      const route=qualityRoute(row,quality);
      targetSelect.value=route?.ready&&route?.id?String(route.id):'';
      const autoLabel=row.querySelector('[data-rs8-auto-quality-label]');
      if(autoLabel)autoLabel.textContent=route?.ready?route.label:(route?.label||'Select warehouse / configure default bin');
    }else if(targetSelect?.value)targetSelect.value='';
    const good=getGoodMap(row)[String(selectedWarehouse||'')];
    if(hint){
      hint.hidden=exception;
      hint.textContent=receiving?(good?.ready?`Good → ${good.label} [Available], assigned automatically when posted.`:'Good requires a unique Available / MAIN bin in the selected warehouse.'):'Good → dispatched from the selected Available source bin when posted by an authorized user.';
    }
    if(splitEditor && exception)splitEditor.hidden=true;
    row.dataset.rs8Quality=quality;
    renderQuickButtons(row,quality);
    const problem=qualityError(row,selectedWarehouse,receiving);
    row.classList.toggle('rs8-quality-needs-attention',!!problem&&exception);
    if(targetSelect)targetSelect.setAttribute('aria-label','Destination '+quality+' bin');
    if(mode && mode.value==='upload')window.RS8SearchSelect?.refresh?.(targetSelect);
  }
  function refreshForm(form){
    if(!form)return;
    const rows=[...form.querySelectorAll('.item-line [data-rs8-condition]')].map(el=>el.closest('.item-line')).filter(Boolean);
    rows.forEach(renderRow);
    const summaries=form.querySelectorAll('[data-rs8-condition-summary]');
    summaries.forEach(summary=>{
      const counts={good:0,for_packaging:0,damaged:0};
      const panel=summary.closest('[data-rs8-receiving-panel],[data-rs8-release-panel]');
      rows.filter(row=>!panel||panel.contains(row)).forEach(row=>{
        const type=getCondition(row);const qty=rowQty(row);
        if(counts[type]!==undefined&&qty>0)counts[type]+=qty;
      });
      summary.querySelector('[data-rs8-good-count]').textContent=String(counts.good);
      summary.querySelector('[data-rs8-for_packaging-count]').textContent=String(counts.for_packaging);
      summary.querySelector('[data-rs8-damaged-count]').textContent=String(counts.damaged);
    });
  }
  function closeSplitEditor(row){
    const editor=row?.querySelector('[data-rs8-split-editor]');
    if(!editor)return;
    editor.hidden=true;
    const qty=editor.querySelector('[data-rs8-split-qty]');
    if(qty)qty.value='';
    const kind=editor.querySelector('[data-rs8-split-kind]');
    if(kind)kind.value='';
  }
  function openSplitEditor(row,type){
    const current=rowQty(row);
    if(!checkedWarehouse(row)){
      void qualityNotice(row,'Select a warehouse before allocating Good, For Packaging or Damage PCS.','Select warehouse');
      return;
    }
    if(!qualityRoute(row,type)?.ready){
      void qualityNotice(row,`Cannot auto-route ${type==='for_packaging'?'For Packaging':'Damage'}. Admin must configure an active canonical quality bin in this warehouse.`, 'Quality bin needs setup');
      return;
    }
    if(current<1){void qualityNotice(row,'Enter the checked quantity first.','Quantity not verified');qtyInput(row)?.focus();return;}
    const editor=row.querySelector('[data-rs8-split-editor]');
    if(!editor)return;
    const title=editor.querySelector('[data-rs8-split-title]');
    const kind=editor.querySelector('[data-rs8-split-kind]');
    const qty=editor.querySelector('[data-rs8-split-qty]');
    const help=editor.querySelector('[data-rs8-split-help]');
    if(kind)kind.value=type;
    if(title)title.textContent=`Add ${type==='for_packaging'?'For Packaging':'Damage'} quantity`;
    if(qty){qty.max=String(current);qty.value=String(Math.min(1,current));}
    if(help)help.textContent=`Enter how many PCS should go to ${type==='for_packaging'?'For Packaging':'Damaged'}. If you enter ${current}, this entire line will switch to ${type==='for_packaging'?'For Packaging':'Damaged'}.`;
    editor.hidden=false;
    qty?.focus({preventScroll:true});
    qty?.select?.();
  }
  function cloneExceptionRow(row,type,exceptionQty){
    const currentQty=rowQty(row);
    const remainder=currentQty-exceptionQty;
    if(exceptionQty<1||currentQty<1||exceptionQty>currentQty)return false;
    if(getCondition(row)!=='good' || exceptionQty===currentQty){
      setCondition(row,type,{clearException:true});
      closeSplitEditor(row);
      renderRow(row);
      focusExceptionFields(row);
      notifyFormChange(parentForm(row));
      refreshForm(parentForm(row));
      return true;
    }
    const clone=row.cloneNode(true);
    const group=makeSplitGroup(row);
    row.dataset.rs8SplitPrimary='yes';
    clone.dataset.rs8SplitGroup=group;
    clone.dataset.rs8SplitClone='yes';
    clone.dataset.rs8SplitPrimary='';
    const rowQtyInput=qtyInput(row);
    const cloneQtyInput=qtyInput(clone);
    if(rowQtyInput)rowQtyInput.value=String(remainder);
    if(cloneQtyInput)cloneQtyInput.value=String(exceptionQty);
    closeSplitEditor(row);
    closeSplitEditor(clone);
    setCondition(row,'good',{clearException:true});
    setCondition(clone,type,{clearException:true});
    const cloneTarget=clone.querySelector('select[name="quality_bin_id[]"]');
    const cloneNote=clone.querySelector('input[name="quality_note[]"]');
    if(cloneTarget)cloneTarget.value='';
    if(cloneNote)cloneNote.value='';
    row.after(clone);
    window.RS8SearchSelect?.mount?.(clone);
    renderRow(row);
    renderRow(clone);
    notifyFormChange(parentForm(row));
    refreshForm(parentForm(row));
    return true;
  }
  function mergeQtyBack(row){
    const group=row.dataset.rs8SplitGroup;
    if(!group)return false;
    const parent=row.parentElement;
    if(!parent)return false;
    const key=getRowProductKey(row);
    const siblings=[...parent.querySelectorAll('.item-line')].filter(candidate=>candidate!==row && candidate.dataset.rs8SplitGroup===group && getRowProductKey(candidate)===key);
    const target=siblings.find(candidate=>getCondition(candidate)==='good')||siblings[0];
    if(!target)return false;
    const targetQty=qtyInput(target);const removedQty=rowQty(row);
    if(targetQty && removedQty>0)targetQty.value=String(rowQty(target)+removedQty);
    if(target.dataset.rs8SplitPrimary==='yes' || getCondition(target)!=='good')setCondition(target,'good',{clearException:true});
    renderRow(target);
    refreshForm(parentForm(target));
    notifyFormChange(parentForm(target));
    return true;
  }
  window.RS8QualityUI={validateRow:qualityError,refresh:refreshForm};
  document.addEventListener('DOMContentLoaded',()=>{
    const forms=[...document.querySelectorAll('[data-rs8-receiving-entry],[data-rs8-releasing-entry]')].map(el=>el.closest('form')).filter(Boolean);
    forms.forEach(form=>{
      form.addEventListener('change',event=>{
        if(event.target?.matches?.('[data-rs8-condition],select[name="location_id"],select[name="quality_bin_id[]"]')){
          if(event.target?.matches?.('[data-rs8-condition]')){
            const row=event.target.closest('.item-line');
            const bin=row?.querySelector('select[name="quality_bin_id[]"]');
            if(getCondition(row)==='good' && bin)bin.value='';
          }
          refreshForm(form);
          queueMicrotask(()=>refreshForm(form));
        }
      },true);
      form.addEventListener('input',event=>{
        if(event.target?.matches?.('input[name="qty[]"],input[name="quality_note[]"]'))refreshForm(form);
      });
      form.addEventListener('click',event=>{
        const target=event.target.closest('[data-rs8-quick-condition],[data-rs8-quick-split],[data-rs8-split-apply],[data-rs8-split-cancel]');
        if(!target)return;
        const row=target.closest('.item-line');
        if(!row)return;
        event.preventDefault();
        if(target.matches('[data-rs8-quick-condition="good"]')){
          if(!checkedWarehouse(row)){void qualityNotice(row,'Select a warehouse before updating item condition.','Select warehouse');return;}
          closeSplitEditor(row);
          setCondition(row,'good',{clearException:true});
          refreshForm(form);
          notifyFormChange(form);
          return;
        }
        if(target.matches('[data-rs8-quick-split]')){
          openSplitEditor(row,target.dataset.rs8QuickSplit);
          return;
        }
        if(target.matches('[data-rs8-split-cancel]')){closeSplitEditor(row);return;}
        if(target.matches('[data-rs8-split-apply]')){
          const editor=row.querySelector('[data-rs8-split-editor]');
          const type=editor?.querySelector('[data-rs8-split-kind]')?.value||'';
          const exceptionQty=integer(editor?.querySelector('[data-rs8-split-qty]')?.value||0);
          const current=rowQty(row);
          if(!['for_packaging','damaged'].includes(type))return;
          if(exceptionQty<1){void qualityNotice(row,'Enter a valid exception quantity.');editor?.querySelector('[data-rs8-split-qty]')?.focus();return;}
          if(exceptionQty>current){void qualityNotice(row,'Exception quantity cannot be greater than the checked quantity.');editor?.querySelector('[data-rs8-split-qty]')?.focus();return;}
          cloneExceptionRow(row,type,exceptionQty);
        }
      });
      form.addEventListener('keydown',event=>{
        if(event.key==='Escape'){
          const row=event.target.closest?.('.item-line');
          if(row)closeSplitEditor(row);
        }
        if(event.key==='Enter' && event.target?.matches?.('[data-rs8-split-qty]')){
          event.preventDefault();
          event.target.closest('[data-rs8-split-editor]')?.querySelector('[data-rs8-split-apply]')?.click();
        }
      });
      form.addEventListener('rs8:before-remove-line',event=>{
        const row=event.target.closest?.('.item-line') || event.target;
        if(!(row instanceof Element))return;
        if(row.dataset.rs8SplitClone==='yes')mergeQtyBack(row);
      });
      for(const selector of ['#receiving-lines','#receiving-upload-lines','#outbound-manual-lines','#outbound-lines']){
        const area=form.querySelector(selector);if(!area)continue;
        new MutationObserver(()=>refreshForm(form)).observe(area,{childList:true});
      }
      refreshForm(form);
    });
    document.querySelectorAll('[data-rs8-review-section]').forEach(section=>{
      section.querySelectorAll('[data-rs8-condition-filter]').forEach(button=>button.addEventListener('click',()=>{
        const type=button.dataset.rs8ConditionFilter;
        section.querySelectorAll('[data-rs8-condition-filter]').forEach(other=>{const active=other===button;other.classList.toggle('is-active',active);other.setAttribute('aria-pressed',active?'true':'false');});
        section.querySelectorAll('[data-rs8-review-condition]').forEach(row=>{row.hidden=type!=='all'&&row.dataset.rs8ReviewCondition!==type;});
      }));
    });
    document.querySelectorAll('[data-rs8-approval-form]').forEach(form=>{
      const checkbox=form.querySelector('input[name="confirm_prechecked"]');
      const button=form.querySelector('button[type="submit"]');
      const stockShortage=Number.parseInt(form.closest('[data-rs8-stock-short-groups]')?.dataset.rs8StockShortGroups||'0',10)>0;
      if(checkbox&&button){
        button.disabled=stockShortage||!checkbox.checked;
        if(stockShortage)button.title='One or more release items have insufficient stock in their source bin.';
        checkbox.addEventListener('change',()=>{button.disabled=stockShortage||!checkbox.checked;form.dataset.rs8ApprovalConfirmed='';});
      }
      let awaitingConfirm=false;
      form.addEventListener('submit',event=>{
        if(stockShortage||!checkbox?.checked){event.preventDefault();return;}
        if(form.dataset.rs8ApprovalConfirmed==='yes')return;
        event.preventDefault();
        if(awaitingConfirm)return;
        awaitingConfirm=true;
        const outbound=form.dataset.rs8ApprovalForm==='outbound';
        const message=outbound
          ?'I confirm the physically checked GOOD items were handed over for dispatch. Approval DEDUCTS shipped Good PCS and transfers For Packaging / Damage units to their assigned separate bins. Continue?'
          :'Approve and POST the physically verified receiving quantities to the assigned Good / For Packaging / Damage bins?';
        const confirm=window.RS8EntryFeedback?.confirm?.(message,{form,title:outbound?'Approve physical handover?':'Approve receiving stock?',confirmText:outbound?'Approve & dispatch':'Approve & post',cancelText:'Review again'});
        Promise.resolve(confirm||false).then(accepted=>{
          awaitingConfirm=false;
          if(!accepted||!checkbox.checked)return;
          form.dataset.rs8ApprovalConfirmed='yes';
          // requestSubmit preserves normal browser validation and other submit handlers.
          try{form.requestSubmit(button);}finally{form.dataset.rs8ApprovalConfirmed='';}
        }).catch(()=>{awaitingConfirm=false;});
      });
    });
  });
})();
