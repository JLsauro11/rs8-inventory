'use strict';
document.addEventListener('DOMContentLoaded',()=>{
 const settings=document.querySelector('[data-rs8-ai-admin]');
 const usage=document.querySelector('[data-rs8-ai-usage]');
 if(!settings||!usage||!window.RS8ReceiptAI)return;
 const form=settings.querySelector('[data-ai-settings]');
 const message=settings.querySelector('[data-ai-message]');
 const tbody=usage.querySelector('[data-ai-models]');
 const limitInputs=settings.querySelector('[data-ai-limit-inputs]');
 const api=window.RS8ReceiptAI;
 const csrf=form.elements.csrf.value;
 let busy=false;
 function notify(text,error=false){message.textContent=text;message.style.color=error?'#b42318':'';}
 function td(tr,text){const c=document.createElement('td');c.textContent=text;tr.append(c);return c;}
 function displayUsage(value,m,metric,unknown=0){
   const cap=m[metric],source=m.limit_sources?.[metric]||'Reference only';
   return Number(value).toLocaleString()+(unknown?' + '+unknown+' unreported':'')+(cap?' / '+Number(cap).toLocaleString()+' ('+source+')':' / not supplied');
 }
 function quotaSummary(m){
   const now=Math.floor(Date.now()/1000),details=[];
   for(const metric of ['rpd','tpm']){
     const q=m.provider_quota?.[metric];
     if(!q)continue;
     if(Number.isFinite(q.remaining)&&q.reset_at>now)details.push(metric.toUpperCase()+' provider remaining '+q.remaining.toLocaleString()+' · reset '+Math.max(1,q.reset_at-now)+'s');
     else details.push(metric.toUpperCase()+' last reported limit; remaining not current');
   }
   return details.length?' · '+details.join(' · '):'';
 }
 function render(s,updateForm=false){
   if(updateForm){
     form.elements.approved.checked=s.approved;
     if(limitInputs){
       limitInputs.replaceChildren();
       for(const m of s.models){
         const row=document.createElement('tr');td(row,m.label);
         for(const metric of ['rpm','rpd','tpm','tpd']){
           const cell=td(row,''),input=document.createElement('input');
           input.type='number';input.min='1';input.max='1000000000';input.step='1';
           input.name='quota_limits['+m.id+']['+metric+']';input.value=m.dashboard_limits?.[metric]??'';
           input.placeholder='Unknown';input.setAttribute('aria-label',m.label+' '+metric.toUpperCase());
           cell.append(input);
         }
         limitInputs.append(row);
       }
     }
     for(const p of ['gemini','groq']){
       form.elements[p+'_enabled'].checked=!!s.providers[p].enabled;
       settings.querySelector('[data-ai-key-state="'+p+'"]').textContent=s.providers[p].configured?'API key saved securely':'No key configured';
       form.elements[p+'_key'].value='';form.elements[p+'_remove'].checked=false;
     }
   }
   tbody.replaceChildren();
   for(const [index,m] of s.models.entries()){
     const row=document.createElement('tr'),u=m.usage;
     td(row,(index+1)+'. '+m.label);
     td(row,displayUsage(u.requests_day,m,'rpd'));
     td(row,displayUsage(u.requests_minute,m,'rpm'));
     td(row,displayUsage(u.tokens_day,m,'tpd',u.unreported_day));
     td(row,displayUsage(u.tokens_minute,m,'tpm',u.unreported_minute));
     td(row,(m.ready?'Available':'Skipped')+' · '+m.last_result+(!m.ready?' · '+m.reason:'')+(m.retry_after?' · retry in '+m.retry_after+'s':'')+quotaSummary(m));
     const cell=td(row,''),button=document.createElement('button');
     button.type='button';button.className='btn secondary';button.textContent='Test';
     // Unhealthy models must still be testable after the quota/cooldown guard.
     button.disabled=!m.test_ready;
     button.title=m.test_ready?'Run connection and JSON test (uses one request)':(m.test_reason||'Connection test unavailable');
     button.addEventListener('click',()=>run(async()=>{
       const fd=api.data(csrf,'test');fd.append('model',m.id);
       const s=await api.request(fd);render(s);notify(m.label+' connection and JSON test passed.');
     }));
     cell.append(button);tbody.append(row);
   }
 }
 async function run(fn){
   if(busy)return;busy=true;
   const buttons=[...settings.querySelectorAll('button'),...usage.querySelectorAll('button')],previous=buttons.map(b=>b.disabled);
   buttons.forEach(b=>b.disabled=true);
   try{await fn();}catch(e){notify(e.message||'AI request failed.',true);try{render(await api.status(csrf));}catch(_){}}
   finally{busy=false;buttons.forEach((b,i)=>{if(b.isConnected)b.disabled=previous[i];});}
 }
 form.addEventListener('submit',e=>{e.preventDefault();const fd=new FormData(form);
   run(async()=>{const s=await api.request(fd);render(s,true);form.elements.admin_password.value='';notify('AI configuration saved. Test each enabled model before live use.');});
 });
 usage.querySelector('[data-ai-refresh]').addEventListener('click',()=>run(async()=>{render(await api.status(csrf));notify('AI usage refreshed.');}));
 usage.querySelector('[data-ai-clear-cache]').addEventListener('click',()=>run(async()=>{
   const confirmed=window.Swal?await window.Swal.fire({icon:'warning',title:'Clear AI extraction cache?',text:'Inventory and source documents will not be deleted.',showCancelButton:true,confirmButtonText:'Clear cache'}):null;
   if(!confirmed?.isConfirmed)return;
   render(await api.request(api.data(csrf,'clear_cache')));notify('AI extraction cache cleared.');
 }));
 run(async()=>render(await api.status(csrf),true));
});
