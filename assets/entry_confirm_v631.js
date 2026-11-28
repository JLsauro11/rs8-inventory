'use strict';
/* Single confirmation surface for transaction form resets; no window.confirm. */
(function(root){
 async function confirmReset(kind){
   const label=kind==='release'?'release request':'receiving entry';
   const detail=`Reset this ${label}? All unsaved files, scanned items, verification and manual input will be cleared. Saved transactions are unaffected.`;
   if(root.Swal?.fire){
     const result=await root.Swal.fire({
       icon:'warning',titleText:'Reset entry?',text:detail,showCancelButton:true,
       confirmButtonText:'Yes, reset entry',cancelButtonText:'Keep editing',reverseButtons:true,
       confirmButtonColor:'#d62d40',cancelButtonColor:'#64748b',allowOutsideClick:false,
       customClass:{popup:'rs8-swal-confirm-popup',title:'rs8-swal-confirm-title'}
     });
     return result.isConfirmed===true;
   }
   // An accessible, native <dialog> fallback instead of Chrome's confirmation.
   if(typeof document==='undefined'||typeof HTMLDialogElement==='undefined')return false;
   return new Promise(resolve=>{
     const dialog=document.createElement('dialog');dialog.className='rs8-entry-reset-dialog';
     const heading=document.createElement('h3');heading.textContent='Reset entry?';
     const body=document.createElement('p');body.textContent=detail;
     const actions=document.createElement('div');actions.className='rs8-entry-reset-dialog-actions';
     const cancel=document.createElement('button');cancel.type='button';cancel.className='btn light';cancel.textContent='Keep editing';
     const accept=document.createElement('button');accept.type='button';accept.className='btn primary';accept.textContent='Yes, reset entry';
     actions.append(cancel,accept);dialog.append(heading,body,actions);document.body.append(dialog);
     let completed=false;
     function end(result){if(completed)return;completed=true;dialog.close();dialog.remove();resolve(result);}
     cancel.addEventListener('click',()=>end(false));accept.addEventListener('click',()=>end(true));
     dialog.addEventListener('cancel',event=>{event.preventDefault();end(false);});
     dialog.showModal();cancel.focus();
   });
 }
 root.RS8EntryConfirm={confirmReset};
})(typeof window!=='undefined'?window:globalThis);
