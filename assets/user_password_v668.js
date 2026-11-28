'use strict';
/* v6.68: Explicit per-account password reset in Users & Access.
   No password leaves the form until a CSRF-protected Admin POST. */
document.addEventListener('DOMContentLoaded',()=>{
  const form=document.querySelector('form[data-modal-action="user_password"]');
  if(!form)return;
  const id=form.querySelector('select[name="id"]');
  const pwd=form.querySelector('input[name="new_password"]');
  const confirm=form.querySelector('input[name="confirm_password"]');
  const acknowledge=form.querySelector('input[name="confirm_admin_reset"]');
  if(!id||!pwd||!confirm||!acknowledge)return;
  document.addEventListener('click',event=>{
    const trigger=event.target.closest('[data-rs8-user-reset]');
    if(!trigger)return;
    event.preventDefault();
    form.reset();
    id.value=trigger.dataset.userId||'';
    if(!id.value)return;
    pwd.type='password';confirm.type='password';
    const toggle=form.querySelector('[data-rs8-show-password]');
    if(toggle)toggle.textContent='Show password';
    form.__rs8OpenModal?.('Reset password · '+(trigger.dataset.userName||'Employee'));
  });
  form.querySelector('[data-rs8-generate-password]')?.addEventListener('click',()=>{
    if(!globalThis.crypto?.getRandomValues){
      pwd.setCustomValidity('Secure password generation needs an HTTPS browser. Enter a strong password manually.');
      pwd.reportValidity();pwd.setCustomValidity('');return;
    }
    const lower='abcdefghjkmnpqrstuvwxyz',upper='ABCDEFGHJKMNPQRSTUVWXYZ',
          digit='23456789',symbol='!@#$%&*?';
    const groups=[lower,upper,digit,symbol];const alphabet=groups.join('');
    const rand=max=>{
      const boundary=Math.floor(4294967296/max)*max;
      const arr=new Uint32Array(1);let n;
      do{crypto.getRandomValues(arr);n=arr[0];}while(n>=boundary);
      return n%max;
    };
    const chars=groups.map(group=>group[rand(group.length)]);
    while(chars.length<16)chars.push(alphabet[rand(alphabet.length)]);
    for(let i=chars.length-1;i>0;i--){const j=rand(i+1);[chars[i],chars[j]]=[chars[j],chars[i]];}
    pwd.value=chars.join('');confirm.value=pwd.value;acknowledge.checked=false;
    pwd.type='text';confirm.type='text';
    const toggle=form.querySelector('[data-rs8-show-password]');if(toggle)toggle.textContent='Hide password';
    pwd.focus();pwd.select();
  });
  form.querySelector('[data-rs8-show-password]')?.addEventListener('click',event=>{
    const exposed=pwd.type==='password';
    pwd.type=confirm.type=exposed?'text':'password';
    event.currentTarget.textContent=exposed?'Hide password':'Show password';
  });
  form.addEventListener('rs8:modal-reset',()=>{
    pwd.type='password';confirm.type='password';
    pwd.setCustomValidity('');confirm.setCustomValidity('');
    const toggle=form.querySelector('[data-rs8-show-password]');
    if(toggle)toggle.textContent='Show password';
  });
  form.addEventListener('submit',event=>{
    if(pwd.value!==confirm.value){
      event.preventDefault();confirm.setCustomValidity('The two passwords must match.');
      confirm.reportValidity();return;
    }
    confirm.setCustomValidity('');
  });
  confirm.addEventListener('input',()=>confirm.setCustomValidity(''));
});
