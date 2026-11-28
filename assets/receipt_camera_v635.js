'use strict';
/* v6.35: camera-based paper detector, live quadrilateral guide, steady auto
 * shutter and local perspective rectification. Never submits stock by itself.
 * Green means geometric/lighting stability, NOT a valid invoice or correct OCR.
 * This module deliberately has no remote dependencies; the receipt workflow
 * separately gates scanning on its initialized OCR engine.
 */
(function(root){
  const clamp=(n,min,max)=>Math.max(min,Math.min(max,n));
  function median(list){if(!list.length)return 0;const sorted=[...list].sort((a,b)=>a-b);return sorted[Math.floor(sorted.length/2)];}
  function fit(points,mode,limit){
    if(points.length<5)return null;
    function regression(list){
      let a=0,b=0,aa=0,ab=0;
      for(const p of list){const x=mode==='x'?p.y:p.x,y=mode==='x'?p.x:p.y;a+=x;b+=y;aa+=x*x;ab+=x*y;}
      const n=list.length,den=n*aa-a*a;
      if(Math.abs(den)<.001)return null;
      const slope=(n*ab-a*b)/den,intercept=(b-slope*a)/n;
      return {slope,intercept};
    }
    let line=regression(points);if(!line)return null;
    let residual=points.map(p=>Math.abs((mode==='x'?p.x:p.y)-(line.slope*(mode==='x'?p.y:p.x)+line.intercept)));
    const threshold=Math.max(4,Math.min(limit,median(residual)*2.7+2));
    const inliers=points.filter((p,i)=>residual[i]<=threshold);
    if(inliers.length<5 || inliers.length<points.length*.65)return null;
    line=regression(inliers);return line?{...line,count:inliers.length}:null;
  }
  function intersect(vert,horiz){
    const denominator=1-horiz.slope*vert.slope;
    if(Math.abs(denominator)<.08)return null;
    const y=(horiz.slope*vert.intercept+horiz.intercept)/denominator;
    return {x:vert.slope*y+vert.intercept,y};
  }
  function dist(a,b){return Math.hypot(a.x-b.x,a.y-b.y);}
  function quadArea(p){
    return Math.abs(p.reduce((sum,point,i)=>{const other=p[(i+1)%p.length];return sum+point.x*other.y-other.x*point.y;},0)/2);
  }
  /** Returns {points,ready,reason,brightness,focus} or a non-green result.
   * The paper must be brighter than its immediate surroundings; using a
   * contrasting surface avoids false green alignment on a white tabletop.
   */
  function detectFrame(imageData){
    const w=imageData.width,h=imageData.height,d=imageData.data;
    if(w<100||h<100)return {ready:false,reason:'Move the document into view.'};
    const lum=new Uint8Array(w*h),edgeValues=[],core=[];
    let index=0;
    for(let i=0;i<d.length;i+=4)lum[index++]=(77*d[i]+150*d[i+1]+29*d[i+2])>>8;
    const sample=(x,y)=>lum[clamp(Math.round(y),0,h-1)*w+clamp(Math.round(x),0,w-1)];
    const border=[];
    for(let i=0;i<24;i++){
      const x=Math.round((i+.5)*w/24),y=Math.round((i+.5)*h/24);
      border.push(sample(x,2),sample(x,h-3),sample(2,y),sample(w-3,y));
    }
    for(let i=0;i<25;i++)core.push(sample(w*(.25+.5*(i%5)/4),h*(.25+.5*Math.floor(i/5)/4)));
    const outside=median(border),inside=median(core),contrast=inside-outside;
    if(contrast<24)return {ready:false,reason:'Place the page on a darker, contrasting surface.'};
    const threshold=clamp(outside+Math.max(20,contrast*.38),80,242);
    const bright=(x,y)=>{
      // Ignore a single glint/noise pixel, use a 5px local run.
      return sample(x,y)>threshold && sample(x+2,y)>threshold && sample(x-2,y)>threshold;
    };
    const left=[],right=[],top=[],bottom=[];
    const ys=Array.from({length:19},(_,i)=>Math.round(h*(.095+i*.045)));
    for(const y of ys){
      let lx=-1,rx=-1;
      for(let x=Math.round(w*.02);x<w*.59;x+=2){if(bright(x,y)){lx=x;break;}}
      for(let x=Math.round(w*.98);x>w*.41;x-=2){if(bright(x,y)){rx=x;break;}}
      if(lx<0||rx<0||rx-lx<w*.28 || lx>w*.4 || rx<w*.6)continue;
      if(lx>w*.015)left.push({x:lx,y});
      if(rx<w*.985)right.push({x:rx,y});
    }
    const xs=Array.from({length:19},(_,i)=>Math.round(w*(.095+i*.045)));
    for(const x of xs){
      let ty=-1,by=-1;
      for(let y=Math.round(h*.02);y<h*.59;y+=2){if(bright(x,y)){ty=y;break;}}
      for(let y=Math.round(h*.98);y>h*.41;y-=2){if(bright(x,y)){by=y;break;}}
      if(ty<0||by<0||by-ty<h*.28 || ty>h*.4 || by<h*.6)continue;
      if(ty>h*.015)top.push({x,y:ty});
      if(by<h*.985)bottom.push({x,y:by});
    }
    const l=fit(left,'x',w*.055),r=fit(right,'x',w*.055),t=fit(top,'y',h*.055),b=fit(bottom,'y',h*.055);
    if(!l||!r||!t||!b)return {ready:false,reason:'Show all four edges. Move back and center the paper.'};
    const points=[intersect(l,t),intersect(r,t),intersect(r,b),intersect(l,b)];
    if(points.some(p=>!p || !Number.isFinite(p.x)||!Number.isFinite(p.y)))return {ready:false,reason:'Keep the entire page in frame.'};
    const [tl,tr,br,bl]=points;
    const width=(dist(tl,tr)+dist(bl,br))/2,height=(dist(tl,bl)+dist(tr,br))/2;
    const ratio=width/height,coverage=quadArea(points)/(w*h);
    const margin=Math.min(...points.map(p=>Math.min(p.x/w,1-p.x/w,p.y/h,1-p.y/h)));
    const cornersOk=points.every(p=>p.x>=w*.025&&p.x<=w*.975&&p.y>=h*.025&&p.y<=h*.975);
    const shapeOk=ratio>.50&&ratio<1.35&&coverage>.27&&coverage<.87 && width>w*.34 && height>h*.37;
    const crossed=((tr.x-tl.x)*(bl.y-tl.y)-(tr.y-tl.y)*(bl.x-tl.x))>0;
    if(!crossed)return {points,ready:false,reason:'Straighten the camera above the document.'};
    if(!cornersOk||margin<.04)return {points,ready:false,reason:'Move the phone back until every corner has space.'};
    if(!shapeOk)return {points,ready:false,reason:'Fill the guide with one portrait document, without cropping.'};
    let edgeSum=0,examined=0,brightness=0;
    for(let y=Math.round(h*.2);y<h*.8;y+=4)for(let x=Math.round(w*.2);x<w*.8;x+=4){
      const p={x,y};const insidePolygon=(p.x>=Math.max(0,tl.x+(bl.x-tl.x)*(y-tl.y)/Math.max(1,bl.y-tl.y)+8) &&
          p.x<=Math.min(w,tr.x+(br.x-tr.x)*(y-tr.y)/Math.max(1,br.y-tr.y)-8));
      if(!insidePolygon)continue;
      edgeSum+=Math.abs(sample(x+1,y)-sample(x-1,y))+Math.abs(sample(x,y+1)-sample(x,y-1));
      brightness+=sample(x,y);examined++;
    }
    const focus=examined?edgeSum/(2*examined):0,light=examined?brightness/examined:inside;
    if(light<105)return {points,ready:false,reason:'More even light is needed on the printed text.',brightness:light,focus};
    if(focus<4)return {points,ready:false,reason:'Tap your screen to focus and hold still.',brightness:light,focus};
    return {points,ready:true,reason:'Aligned. Hold steady for auto-capture.',brightness:light,focus};
  }
  // Exact projective square-to-quadrilateral mapping. This corrects
  // trapezoid/perspective skew instead of merely blending the four edges.
  function quadHomography(points){
    const [tl,tr,br,bl]=points;
    const dx1=tr.x-br.x,dx2=bl.x-br.x,dx3=tl.x-tr.x+br.x-bl.x;
    const dy1=tr.y-br.y,dy2=bl.y-br.y,dy3=tl.y-tr.y+br.y-bl.y;
    let g=0,h=0;
    if(Math.abs(dx3)+Math.abs(dy3)>0.001){
      const determinant=dx1*dy2-dx2*dy1;
      if(Math.abs(determinant)<0.001)throw Error('Page corners are distorted. Straighten the camera and retry.');
      g=(dx3*dy2-dx2*dy3)/determinant;
      h=(dx1*dy3-dx3*dy1)/determinant;
    }
    return {a:tr.x-tl.x+g*tr.x,b:bl.x-tl.x+h*bl.x,c:tl.x,
      d:tr.y-tl.y+g*tr.y,e:bl.y-tl.y+h*bl.y,f:tl.y,g,h};
  }
  function warpFrame(source,points){
    const [tl,tr,br,bl]=points.map(p=>({x:p.x*source.width,y:p.y*source.height}));
    const targetWidth=(dist(tl,tr)+dist(bl,br))/2,targetHeight=(dist(tl,bl)+dist(tr,br))/2;
    const maxScale=Math.min(1,2500/Math.max(targetWidth,targetHeight),Math.sqrt(5000000/(targetWidth*targetHeight)));
    const w=Math.max(450,Math.round(targetWidth*maxScale)),h=Math.max(450,Math.round(targetHeight*maxScale));
    const context=source.getContext('2d',{willReadFrequently:true});
    const input=context.getImageData(0,0,source.width,source.height);
    const canvas=document.createElement('canvas');canvas.width=w;canvas.height=h;
    const output=canvas.getContext('2d').createImageData(w,h);
    const src=input.data,dst=output.data,srcW=source.width,srcH=source.height;
    const mat=quadHomography([tl,tr,br,bl]);
    // Resample from the original camera frame (not the low-res guide canvas).
    // Bilinear color sampling preserves thin printed numbers better than nearest.
    for(let y=0;y<h;y++){
      const v=(y+.5)/h,rowX=mat.b*v+mat.c,rowY=mat.e*v+mat.f,rowG=mat.h*v+1;
      for(let x=0;x<w;x++){
        const u=(x+.5)/w,div=mat.g*u+rowG;
        if(Math.abs(div)<0.001)throw Error('Invalid page perspective. Straighten the camera and retry.');
        const px=clamp((mat.a*u+rowX)/div,0,srcW-1.001),py=clamp((mat.d*u+rowY)/div,0,srcH-1.001);
        const x0=Math.floor(px),y0=Math.floor(py),dx=px-x0,dy=py-y0;
        const offset=(y*w+x)*4,base=(y0*srcW+x0)*4,below=base+srcW*4;
        for(let c=0;c<3;c++){
          const a=src[base+c]*(1-dx)+src[base+4+c]*dx;
          const b=src[below+c]*(1-dx)+src[below+4+c]*dx;
          dst[offset+c]=a*(1-dy)+b*dy;
        }
        dst[offset+3]=255;
      }
    }
    canvas.getContext('2d').putImageData(output,0,0);
    return canvas;
  }
  function scanner(widget,onComplete,canStart){
    const modal=widget.querySelector('[data-rs8-document-scanner]');
    const video=modal?.querySelector('video'),overlay=modal?.querySelector('canvas');
    const text=modal?.querySelector('[data-rs8-camera-message]');
    const progress=modal?.querySelector('[data-rs8-camera-progress]');
    const shutter=modal?.querySelector('[data-rs8-camera-shutter]');
    const close=modal?.querySelector('[data-rs8-camera-close]');
    if(!modal||!video||!overlay||!text||!shutter||!close)return null;
    const ctx=overlay.getContext('2d'),sampling=document.createElement('canvas');
    const sampleCtx=sampling.getContext('2d',{willReadFrequently:true});
    let stream=null,frame=0,lastCheck=0,stableFrom=0,previous=null,lastQuad=null,capturing=false,active=false,opening=false,openedAt=0,openEpoch=0;
    const say=message=>{text.textContent=message;};
    function stop(){
      openEpoch++;opening=false;active=false;cancelAnimationFrame(frame);frame=0;capturing=false;stableFrom=0;previous=null;lastQuad=null;
      if(stream){stream.getTracks().forEach(track=>track.stop());stream=null;}
      try{video.pause();video.srcObject=null;}catch(_){}
      modal.hidden=true;document.body.classList.remove('rs8-camera-open');
      shutter.disabled=true;progress.style.width='0%';ctx.clearRect(0,0,overlay.width,overlay.height);
    }
    function draw(result){
      const w=overlay.width=video.videoWidth||1,h=overlay.height=video.videoHeight||1;
      ctx.clearRect(0,0,w,h);
      ctx.lineWidth=Math.max(3,Math.round(w*.003));ctx.lineJoin='round';
      ctx.strokeStyle=result?.ready?'#20e28b':'#ffcc55';
      ctx.shadowColor=ctx.strokeStyle;ctx.shadowBlur=Math.max(6,w*.01);
      if(result?.points?.length===4){
        ctx.beginPath();result.points.forEach((p,i)=>i?ctx.lineTo(p.x*w,p.y*h):ctx.moveTo(p.x*w,p.y*h));ctx.closePath();ctx.stroke();
        ctx.shadowBlur=0;ctx.fillStyle=ctx.strokeStyle;
        for(const p of result.points){ctx.fillRect(p.x*w-6,p.y*h-6,12,12);}
      } else {
        const insetX=w*.13,insetY=h*.10;
        ctx.setLineDash([w*.025,w*.014]);ctx.strokeRect(insetX,insetY,w-2*insetX,h-2*insetY);ctx.setLineDash([]);
      }
    }
    async function capture(){
      if(!active||capturing||!lastQuad)return;
      capturing=true;say('Capturing and straightening the page…');shutter.disabled=true;
      try{
        const full=document.createElement('canvas');full.width=video.videoWidth;full.height=video.videoHeight;
        const c=full.getContext('2d',{willReadFrequently:true});if(!c)throw Error('The browser cannot capture this frame.');
        c.drawImage(video,0,0,full.width,full.height);
        const crop=warpFrame(full,lastQuad);full.width=0;full.height=0;
        const blob=await new Promise((resolve,reject)=>crop.toBlob(b=>b?resolve(b):reject(new Error('Cannot export a readable photo.')),'image/jpeg',.93));
        crop.width=0;crop.height=0;
        if(!active)return;
        const file=new File([blob],`RS8_Photo_${new Date().toISOString().replace(/[\W]+/g,'_')}.jpg`,{type:'image/jpeg',lastModified:Date.now()});
        const preflight=await root.RS8ReceiptImageQuality?.inspectImage(file);
        if(preflight?.level==='reject'){say('Image too blurry or poorly exposed. Reposition, tap to focus, and retake.');stableFrom=0;previous=null;capturing=false;return;}
        stop();onComplete(file);
      }catch(error){say(error?.message||'Capture failed. Try again.');capturing=false;stableFrom=0;previous=null;}
    }
    function analyze(time){
      if(!active)return;
      frame=requestAnimationFrame(analyze);
      if(capturing||video.readyState<2||time-lastCheck<135)return;
      lastCheck=time;
      const aspect=video.videoWidth/video.videoHeight;
      sampling.width=aspect>=1?400:Math.max(180,Math.round(360*aspect));
      sampling.height=aspect>=1?Math.max(180,Math.round(400/aspect)):360;
      sampleCtx.drawImage(video,0,0,sampling.width,sampling.height);
      let result;
      try{result=detectFrame(sampleCtx.getImageData(0,0,sampling.width,sampling.height));}
      catch(error){result={ready:false,reason:'Camera frames are unavailable. Check browser camera permissions.'};}
      const quad=result.points?.map(p=>({x:p.x/sampling.width,y:p.y/sampling.height}));
      const motion=quad&&previous?quad.reduce((sum,p,i)=>sum+dist(p,previous[i]),0)/4:Infinity;
      if(result.ready && (motion<.017 || !previous)){
        if(!stableFrom)stableFrom=time;
      }else stableFrom=0;
      previous=result.ready?quad:null;lastQuad=result.ready?quad:null;
      const elapsed=stableFrom?time-stableFrom:0;
      progress.style.width=`${Math.round(clamp(elapsed/1100,0,1)*100)}%`;
      shutter.disabled=!result.ready;
      say(result.ready?(elapsed>150?'Green alignment · capturing automatically…':'Green alignment · hold steady…'):(result.reason||'Center the page and keep the edges visible.'));
      draw(result);
      if(result.ready&&elapsed>=1100&&time-openedAt>700)void capture();
    }
    async function open(){
      if(active||opening)return;
      if(!root.isSecureContext||!navigator.mediaDevices?.getUserMedia){
        throw Error('Live auto-capture requires HTTPS and a browser that supports camera access. Open RS8 in Chrome/Safari on your phone.');
      }
      if(!root.RS8ReceiptImageQuality?.inspectImage){
        throw Error('Image-quality inspection is unavailable. Auto-capture is disabled for safety.');
      }
      opening=true;const epoch=++openEpoch;
      try{
        await canStart();
        if(epoch!==openEpoch)return;
        modal.hidden=false;document.body.classList.add('rs8-camera-open');
        say('Allow the camera, then place the full paper on a dark background.');progress.style.width='0%';
        const granted=await navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:{ideal:'environment'},width:{ideal:1920},height:{ideal:2560}}});
        if(epoch!==openEpoch){granted.getTracks().forEach(track=>track.stop());return;}
        stream=granted;video.srcObject=stream;await video.play();
        if(epoch!==openEpoch){stop();return;}
        active=true;opening=false;openedAt=performance.now();lastCheck=0;frame=requestAnimationFrame(analyze);
      }catch(error){stop();throw Error(error.name==='NotAllowedError'?'Camera permission denied. Allow access in browser settings.':error.message||'Cannot start the phone camera.');}
      finally{if(epoch===openEpoch)opening=false;}
    }
    close.addEventListener('click',stop);
    shutter.addEventListener('click',()=>{if(lastQuad)void capture();});
    window.addEventListener('pagehide',stop);
    document.addEventListener('visibilitychange',()=>{if(document.hidden&&active)stop();});
    window.addEventListener('keydown',event=>{if(event.key==='Escape'&&active)stop();});
    return {open,stop};
  }
  root.RS8ReceiptCamera={scanner,detectFrame,warpFrame,quadHomography};
  if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptCamera;
})(typeof window!=='undefined'?window:globalThis);
