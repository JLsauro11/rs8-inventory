'use strict';
document.addEventListener('DOMContentLoaded',()=>{
 const settings=document.querySelector('[data-rs8-ai-admin]');
 const usage=document.querySelector('[data-rs8-ai-usage]');
 if(!settings||!usage||!window.RS8ReceiptAI)return;
 const form=settings.querySelector('[data-ai-settings]');
 const message=settings.querySelector('[data-ai-message]');
 const tbody=usage.querySelector('[data-ai-models]');
 const limitInputs=settings.querySelector('[data-ai-limit-inputs]');
 const technical=usage.querySelector('[data-ai-technical-models]');
 const api=window.RS8ReceiptAI;
 const csrf=form.elements.csrf.value;
 let busy=false,lastRefresh=0;
 function notify(text,error=false){message.textContent=text;message.style.color=error?'#b42318':'';}
 function td(tr,text){const c=document.createElement('td');c.textContent=text;tr.append(c);return c;}
 function displayUsage(value,m,metric,unknown=0){
   const cap=m[metric],source=m.limit_sources?.[metric]||'Reference only';
   const marker=unknown?'†':'';
   return Number(value).toLocaleString()+marker+' / '+(cap?Number(cap).toLocaleString()+(source==='Reference only'?'*':''):'—');
 }
 function statusCell(row,m){
   const state=api.modelStatus(m),cell=td(row,''),pill=document.createElement('span');
   pill.className='rs8-ai-state rs8-ai-state-'+state.tone; pill.textContent=state.label;
   pill.title=[m.last_result,m.reason,m.recovery_pending?'Automatic retest after cooldown':''].filter(Boolean).join(' · ');
   cell.append(pill);
   const seconds=api.cooldownSeconds(m);
   if(seconds){
     const wait=document.createElement('small');wait.className='rs8-ai-retry';
     wait.dataset.aiDeadline=String(Date.now()+seconds*1000);
     wait.textContent=api.cooldownText(seconds);
     cell.append(wait);
   }
 }
 function renderTechnical(s){
   if(!technical)return;
   technical.replaceChildren();
   for(const m of s.models){
     const item=document.createElement('div');item.className='rs8-ai-technical-model';
     const name=document.createElement('strong');name.textContent=m.label;item.append(name);
     const line=document.createElement('p');line.className='note';
     line.textContent=[m.last_result,m.reason,m.retry_after?'Retry in '+m.retry_after+'s':''].filter(Boolean).join(' · ')+quotaSummary(m);
     item.append(line);
     const limits=document.createElement('p');limits.className='note';
     limits.textContent=['rpd','rpm','tpd','tpm'].map(metric=>metric.toUpperCase()+': '+(m[metric]?Number(m[metric]).toLocaleString()+' ('+(m.limit_sources?.[metric]||'Reference only')+')':'not supplied')).join(' · ');
     item.append(limits);
     const unknown=m.usage.unreported_day||0;
     if(unknown){const p=document.createElement('p');p.className='note';p.textContent=unknown+' daily attempt(s) without reported token usage; '+(m.usage.unreported_minute||0)+' in the last minute.';item.append(p);}
     technical.append(item);
   }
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
   lastRefresh=Date.now();tbody.replaceChildren();
   renderTechnical(s);
   for(const [index,m] of s.models.entries()){
     const row=document.createElement('tr'),u=m.usage;
     td(row,m.trial_only?m.label+' (Test only)':(index+1)+'. '+m.label);
     td(row,displayUsage(u.requests_day,m,'rpd'));
     td(row,displayUsage(u.requests_minute,m,'rpm'));
     td(row,displayUsage(u.tokens_day,m,'tpd',u.unreported_day));
     td(row,displayUsage(u.tokens_minute,m,'tpm',u.unreported_minute));
     statusCell(row,m);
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
 // Visible active pages may request a due-only probe after countdown.
 // Hidden tabs never initiate provider calls.
 setInterval(()=>{
   if(document.hidden)return;
   const now=Date.now();let expired=false;
   for(const node of tbody.querySelectorAll('[data-ai-deadline]')){
     const seconds=Math.max(0,Math.ceil((Number(node.dataset.aiDeadline)-now)/1000));
     node.textContent=seconds?api.cooldownText(seconds):'Checking…';
     if(!seconds)expired=true;
   }
   const age=now-lastRefresh;
   if(!busy&&navigator.onLine!==false&&(age>=15000||(expired&&age>=1000))){
     lastRefresh=now;void run(async()=>render(await api.activeStatus(csrf,{active:()=>!document.hidden&&navigator.onLine!==false})));
   }
 },1000);
 run(async()=>render(await api.activeStatus(csrf,{active:()=>!document.hidden&&navigator.onLine!==false}),true));
});
