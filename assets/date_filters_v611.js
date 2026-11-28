'use strict';
document.addEventListener('DOMContentLoaded',()=>{
 document.querySelectorAll('form[data-rs8-date-filter]').forEach(form=>{
  const mode=form.querySelector('[data-rs8-date-mode]');
  const toggle=()=>{
   const value=mode?.value||'all';
   for(const group of form.querySelectorAll('[data-rs8-mode]')){
    const shown=group.dataset.rs8Mode===value;
    group.hidden=!shown;
    group.querySelectorAll('input').forEach(input=>{input.disabled=!shown;input.required=shown;});
   }
  };
  mode?.addEventListener('change',toggle);toggle();
  form.addEventListener('submit',e=>{
   const from=form.querySelector('[name="from"]:not(:disabled)');
   const to=form.querySelector('[name="to"]:not(:disabled)');
   if(from&&to&&from.value>to.value){e.preventDefault();from.setCustomValidity('From Date must not be after To Date.');from.reportValidity();}
   else if(from)from.setCustomValidity('');
  });
 });
});
