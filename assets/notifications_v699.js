'use strict';
/* In-app notification refresh. No permission prompts or external messaging. */
document.addEventListener('DOMContentLoaded',()=>{
  const bell=document.querySelector('[data-rs8-notification-bell]');
  if(!bell)return;
  const badge=bell.querySelector('[data-rs8-notification-count]');
  const notice=document.querySelector('[data-rs8-notification-toast]');
  let seen=null,busy=false,stopped=false,timer=null,hideTimer=null;
  const poll=async()=>{
    if(busy||stopped||document.hidden)return;
    busy=true;
    try{
      const response=await fetch('notification_api.php',{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
      if(response.status===401){stopped=true;clearInterval(timer);return;}
      if(!response.ok)return;
      const data=await response.json();if(!data.ok)return;
      const count=Number(data.unread)||0;
      badge.textContent=count>99?'99+':String(count);badge.hidden=count===0;
      bell.setAttribute('aria-label',data.ready?`Notifications, ${count} unread`:'Notifications — setup required');
      bell.title=data.ready?`${count} unread notifications`:'Notifications — database upgrade required';
      const items=Array.isArray(data.items)?data.items:[];
      const next=new Set(items.map(item=>item.key));
      if(seen!==null && notice){
        const fresh=items.filter(item=>!seen.has(item.key));
        if(fresh.length){
          notice.querySelector('[data-rs8-toast-message]').textContent=fresh.length===1?fresh[0].title:`${fresh.length} new notifications`;
          notice.hidden=false;clearTimeout(hideTimer);hideTimer=setTimeout(()=>{notice.hidden=true;},8000);
        }
      }
      seen=next;
    }catch(_error){/* Keep the last known count during a connection problem. */}
    finally{busy=false;}
  };
  notice?.querySelector('[data-rs8-toast-close]')?.addEventListener('click',()=>{notice.hidden=true;});
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll();});
  window.addEventListener('focus',poll);window.addEventListener('pagehide',()=>{clearInterval(timer);clearTimeout(hideTimer);});
  window.addEventListener('pageshow',event=>{if(event.persisted){clearInterval(timer);timer=setInterval(poll,20000);poll();}});
  poll();timer=setInterval(poll,20000);
});
