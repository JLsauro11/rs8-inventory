'use strict';
/* v6.37: content-only Delivery Form framing or v6.36 full-page detector, steady auto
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
  /**
   * Detect the actual bright paper region, not a fixed screen rectangle.
   * The v6.35 outside-in scan mistook bright patterned desks, perforations and
   * a phone's keyboard for the page boundary. This version thresholds locally
   * smoothed lightness and follows the *connected paper*, then robustly fits
   * its four long edges. All positions are coordinates in imageData pixels.
   */
  function detectFrame(imageData){
    const w=imageData.width,h=imageData.height,d=imageData.data;
    if(w<100||h<100)return {ready:false,reason:'Point the camera at one complete document.'};
    const n=w*h,lightness=new Uint8Array(n),edges=[],core=[];
    for(let i=0,j=0;i<d.length;i+=4,j++){
      const bright=(77*d[i]+150*d[i+1]+29*d[i+2])>>8;
      const max=Math.max(d[i],d[i+1],d[i+2]),min=Math.min(d[i],d[i+1],d[i+2]);
      // Reject brightly colored mouse-pad patterns while keeping off-white paper.
      lightness[j]=Math.max(0,bright-Math.max(0,max-min-26)*.38);
    }
    const sample=(x,y)=>lightness[clamp(Math.round(y),0,h-1)*w+clamp(Math.round(x),0,w-1)];
    for(let i=0;i<24;i++){
      const x=(i+.5)*w/24,y=(i+.5)*h/24;
      edges.push(sample(x,3),sample(x,h-4),sample(3,y),sample(w-4,y));
    }
    for(let y=0;y<5;y++)for(let x=0;x<5;x++)core.push(sample(w*(.3+x*.1),h*(.3+y*.1)));
    const outside=median(edges),inside=median(core),contrast=inside-outside;
    if(contrast<22)return {ready:false,reason:'Use a darker background so the paper edges stand out. You can also capture manually.'};
    const threshold=clamp(Math.max(118,outside+Math.max(27,contrast*.56)),115,221);

    // Five-by-five box blur with an integral image. It bridges tiny black
    // perforation holes, table rules, and words without external dependencies.
    const stride=w+1,integral=new Uint32Array(stride*(h+1));
    for(let y=0;y<h;y++){
      let sum=0;
      for(let x=0;x<w;x++){
        sum+=lightness[y*w+x];
        integral[(y+1)*stride+x+1]=integral[y*stride+x+1]+sum;
      }
    }
    const mask=new Uint8Array(n);
    for(let y=2;y<h-2;y++){
      const rowAbove=(y-2)*stride,rowBelow=(y+3)*stride,base=y*w;
      for(let x=2;x<w-2;x++){
        const total=integral[rowBelow+x+3]-integral[rowAbove+x+3]
          -integral[rowBelow+x-2]+integral[rowAbove+x-2];
        mask[base+x]=total>=threshold*25?1:0;
      }
    }

    // Find the largest continuous light page that is also close to the center.
    const labels=new Int32Array(n),queue=new Int32Array(n);
    let group=0,bestId=0,bestScore=0,bestBox=null;
    for(let start=0;start<n;start++){
      if(!mask[start]||labels[start])continue;
      const id=++group;let head=0,tail=1,area=0,sumX=0,sumY=0;
      let minX=w,maxX=0,minY=h,maxY=0;
      labels[start]=id;queue[0]=start;
      while(head<tail){
        const p=queue[head++],x=p%w,y=(p/w)|0;
        area++;sumX+=x;sumY+=y;
        if(x<minX)minX=x;if(x>maxX)maxX=x;
        if(y<minY)minY=y;if(y>maxY)maxY=y;
        // In-place four-neighbor flood fill avoids allocations on every pixel
        // and prevents row wrapping, important for mobile-browser performance.
        let next=p-1;
        if(x>0&&mask[next]&&!labels[next]){labels[next]=id;queue[tail++]=next;}
        next=p+1;
        if(x<w-1&&mask[next]&&!labels[next]){labels[next]=id;queue[tail++]=next;}
        next=p-w;
        if(y>0&&mask[next]&&!labels[next]){labels[next]=id;queue[tail++]=next;}
        next=p+w;
        if(y<h-1&&mask[next]&&!labels[next]){labels[next]=id;queue[tail++]=next;}
      }
      if(area<n*.14||maxX-minX<w*.28||maxY-minY<h*.34)continue;
      const cx=sumX/area/w,cy=sumY/area/h;
      const nearCenter=Math.max(0,1-Math.hypot(cx-.5,cy-.5)*1.5);
      const score=area*(.72+.28*nearCenter);
      if(score>bestScore){bestScore=score;bestId=id;bestBox={minX,maxX,minY,maxY,area};}
    }
    if(!bestId)return {ready:false,reason:'Move the full page into view on a contrasting background. Manual capture is available.'};

    const rowLeft=new Int16Array(h).fill(w),rowRight=new Int16Array(h).fill(-1);
    const colTop=new Int16Array(w).fill(h),colBottom=new Int16Array(w).fill(-1);
    const rowCounts=new Uint16Array(h),colCounts=new Uint16Array(w);
    for(let y=bestBox.minY;y<=bestBox.maxY;y++)for(let x=bestBox.minX;x<=bestBox.maxX;x++){
      if(labels[y*w+x]!==bestId)continue;
      rowCounts[y]++;colCounts[x]++;
      if(x<rowLeft[y])rowLeft[y]=x;if(x>rowRight[y])rowRight[y]=x;
      if(y<colTop[x])colTop[x]=y;if(y>colBottom[x])colBottom[x]=y;
    }
    const bw=bestBox.maxX-bestBox.minX,bh=bestBox.maxY-bestBox.minY;
    const left=[],right=[],top=[],bottom=[];
    for(let y=Math.ceil(bestBox.minY+bh*.17);y<=bestBox.maxY-bh*.17;y+=2){
      if(rowRight[y]-rowLeft[y]<bw*.54||rowCounts[y]<(rowRight[y]-rowLeft[y])*.58)continue;
      left.push({x:rowLeft[y],y});right.push({x:rowRight[y],y});
    }
    for(let x=Math.ceil(bestBox.minX+bw*.2);x<=bestBox.maxX-bw*.2;x+=2){
      if(colBottom[x]-colTop[x]<bh*.54||colCounts[x]<(colBottom[x]-colTop[x])*.58)continue;
      top.push({x,y:colTop[x]});bottom.push({x,y:colBottom[x]});
    }
    const l=fit(left,'x',w*.065),r=fit(right,'x',w*.065);
    const t=fit(top,'y',h*.065),b=fit(bottom,'y',h*.065);
    if(!l||!r||!t||!b)return {ready:false,reason:'Paper found, but one edge is unclear. Reduce glare or use manual capture.'};
    const points=[intersect(l,t),intersect(r,t),intersect(r,b),intersect(l,b)];
    if(points.some(p=>!p||!Number.isFinite(p.x)||!Number.isFinite(p.y)))
      return {ready:false,reason:'Straighten the document and keep all four corners visible.'};
    const [tl,tr,br,bl]=points;
    const width=(dist(tl,tr)+dist(bl,br))/2,height=(dist(tl,bl)+dist(tr,br))/2;
    const ratio=width/height,coverage=quadArea(points)/n;
    const margin=Math.min(...points.map(p=>Math.min(p.x/w,1-p.x/w,p.y/h,1-p.y/h)));
    const convex=(tr.x-tl.x)*(bl.y-tl.y)-(tr.y-tl.y)*(bl.x-tl.x)>0;
    const geometryOk=convex&&ratio>.47&&ratio<1.35&&coverage>.22&&coverage<.89&&width>w*.31&&height>h*.38;
    if(!convex)return {points,ready:false,reason:'Straighten the camera above the document.'};
    if(margin<.024)return {points,ready:false,reason:'Move the camera back slightly: a corner is too close to the edge.'};
    if(!geometryOk)return {points,ready:false,reason:'Recenter the complete page, then hold the phone directly above it.'};
    const fill=bestBox.area/Math.max(1,quadArea(points));
    if(fill<.57)return {points,ready:false,reason:'The page outline is incomplete. Remove glare or use manual capture.'};

    // Sample actual page content rather than the patterned background.
    let edgeSum=0,brightness=0,count=0;
    for(let y=Math.round(h*.13);y<h*.87;y+=3){
      for(let x=Math.round(w*.13);x<w*.87;x+=3){
        if(labels[y*w+x]!==bestId)continue;
        edgeSum+=Math.abs(sample(x+1,y)-sample(x-1,y))
          +Math.abs(sample(x,y+1)-sample(x,y-1));
        brightness+=sample(x,y);count++;
      }
    }
    const focus=count?edgeSum/(2*count):0,light=count?brightness/count:inside;
    if(light<103)return {points,ready:false,reason:'Increase the light so printed text can be read.',brightness:light,focus};
    if(focus<3.3)return {points,ready:false,reason:'Hold still and tap the screen to focus. Manual capture is available.',brightness:light,focus};
    return {points,ready:true,reason:'Page detected. Hold steady for auto-capture.',brightness:light,focus};
  }
  /**
   * Content mode deliberately does NOT demand four paper corners. A typical
   * dot-matrix Delivery Form has a huge empty/signature footer; zooming in
   * enough to read the header, reference, item rows and TOTAL crops the page.
   * The user positions these fields inside the visible adjustable region.
   * Image quality below is only a camera-readiness heuristic; OCR must later
   * recognize the actual heading/reference/items/date before stock can post.
   */
  function detectContentFrame(imageData,region){
    const w=imageData.width,h=imageData.height,d=imageData.data;
    if(w<100||h<100)return {ready:false,reason:'Camera is not ready.'};
    const rect=normalizeRegion(region);
    const x0=Math.max(2,Math.floor(w*(rect.x+rect.w*.025)));
    const x1=Math.min(w-2,Math.ceil(w*(rect.x+rect.w*.975)));
    const y0=Math.max(2,Math.floor(h*(rect.y+rect.h*.025)));
    const y1=Math.min(h-2,Math.ceil(h*(rect.y+rect.h*.975)));
    if(x1-x0<70||y1-y0<60)return {ready:false,reason:'Expand the content guide.'};
    const gray=new Uint8Array(w*h);
    // 0.299R + 0.587G + 0.114B, sampled in the EXACT region that will be saved.
    for(let y=y0-2;y<y1+2;y++)for(let x=x0-2;x<x1+2;x++){
      const i=(y*w+x)*4;gray[y*w+x]=(77*d[i]+150*d[i+1]+29*d[i+2])>>8;
    }
    let sum=0,n=0;
    const hist=new Uint32Array(256);
    for(let y=y0;y<y1;y+=2)for(let x=x0;x<x1;x+=2){
      const v=gray[y*w+x];hist[v]++;sum+=v;n++;
    }
    let cumulative=0,background=200;
    for(let v=0;v<256;v++){
      cumulative+=hist[v];if(cumulative>=n*.70){background=v;break;}
    }
    const mean=sum/Math.max(n,1);
    if(mean<96||background<130)return {ready:false,reason:'Aim at the light printed document; improve lighting.',brightness:mean};
    if(mean>251)return {ready:false,reason:'Too much glare. Tilt the phone slightly or reduce direct light.',brightness:mean};
    const bandEdge=[0,0,0],bandSamples=[0,0,0];
    let edgeSum=0,strong=0,count=0;
    for(let y=y0+2;y<y1-2;y+=2){
      const band=Math.min(2,Math.floor((y-y0)/(y1-y0)*3));
      for(let x=x0+2;x<x1-2;x+=2){
        const p=y*w+x;
        // Count edges only on the bright paper neighborhood, not the dark
        // mousepad, keyboard, punched border or other surrounding objects.
        // Neighbors around tiny dark printed strokes remain mostly bright.
        const near=background-48;
        const brightNeighbors=(gray[p-2]>near)+(gray[p+2]>near)+
          (gray[p-2*w]>near)+(gray[p+2*w]>near)+
          (gray[p-w-2]>near)+(gray[p-w+2]>near)+
          (gray[p+w-2]>near)+(gray[p+w+2]>near);
        if(brightNeighbors<5)continue;
        const diff=Math.abs(gray[p+1]-gray[p-1])+Math.abs(gray[p+w]-gray[p-w]);
        edgeSum+=diff;count++;bandSamples[band]++;
        if(diff>19){strong++;bandEdge[band]++;}
      }
    }
    const focus=edgeSum/Math.max(count,1),texture=strong/Math.max(count,1);
    const rows=bandEdge.map((value,i)=>value/Math.max(1,bandSamples[i]));
    // Avoid false green on empty paper, blank footer, or the camera's glare.
    // Text must extend from the header into the lower third of the CONTENT
    // guide, where the printed Total row is supposed to sit.
    if(texture<.018||focus<3.2)return {ready:false,reason:'Text is too soft or the frame is mostly blank. Move closer and tap to focus.',brightness:mean,focus,texture,bands:rows};
    if(rows[0]<.013)return {ready:false,reason:'Place DELIVERY FORM and its reference inside the top of the guide.',brightness:mean,focus,texture,bands:rows};
    if(rows[1]<.018)return {ready:false,reason:'Include the Bill To / Ship To and item table in the middle.',brightness:mean,focus,texture,bands:rows};
    if(rows[2]<.009)return {ready:false,reason:'Put the Total line near the bottom guide; keep the signature footer outside.',brightness:mean,focus,texture,bands:rows};
    return {ready:true,reason:'Content framed. Hold steady for auto-capture.',brightness:mean,focus,texture,bands:rows};
  }
  function normalizeRegion(rect){
    const x=clamp(Number(rect?.x??.035),0,.8),y=clamp(Number(rect?.y??.04),0,.7);
    const width=clamp(Number(rect?.w??.93),.2,1-x),height=clamp(Number(rect?.h??.69),.2,1-y);
    return {x,y,w:width,h:height};
  }
  function cropContentFrame(source,region){
    const rect=normalizeRegion(region);
    const x=Math.round(rect.x*source.width),y=Math.round(rect.y*source.height);
    const width=Math.min(source.width-x,Math.round(rect.w*source.width));
    const height=Math.min(source.height-y,Math.round(rect.h*source.height));
    if(width<320||height<320)throw Error('Crop is too small to read. Expand the content guide or use a higher-resolution camera.');
    const maxScale=Math.min(1,2800/Math.max(width,height),Math.sqrt(6800000/(width*height)));
    const cropped=document.createElement('canvas');
    cropped.width=Math.max(1,Math.round(width*maxScale));
    cropped.height=Math.max(1,Math.round(height*maxScale));
    const ctx=cropped.getContext('2d');
    if(!ctx)throw Error('Cannot create a content crop on this browser.');
    ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
    ctx.drawImage(source,x,y,width,height,0,0,cropped.width,cropped.height);
    return cropped;
  }
  function sampleMotionFrame(imageData,region){
    const w=imageData.width,h=imageData.height,d=imageData.data,rect=normalizeRegion(region);
    const samples=new Uint8Array(24*16);
    for(let row=0;row<16;row++)for(let col=0;col<24;col++){
      const x=Math.min(w-1,Math.floor(w*(rect.x+rect.w*(col+.5)/24)));
      const y=Math.min(h-1,Math.floor(h*(rect.y+rect.h*(row+.5)/16)));
      const i=(y*w+x)*4;samples[row*24+col]=(77*d[i]+150*d[i+1]+29*d[i+2])>>8;
    }
    return samples;
  }
  function motionDifference(a,b){
    if(!a||!b||a.length!==b.length)return Infinity;
    let total=0;
    for(let i=0;i<a.length;i++)total+=Math.abs(a[i]-b[i]);
    return total/a.length;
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
    const modes=[...modal?.querySelectorAll('[data-rs8-camera-mode]')||[]];
    const cropControls=modal?.querySelector('[data-rs8-camera-crop-controls]');
    const topInput=modal?.querySelector('[data-rs8-crop-top]');
    const bottomInput=modal?.querySelector('[data-rs8-crop-bottom]');
    const hints=modal?.querySelector('[data-rs8-camera-hint]');
    const resetCrop=modal?.querySelector('[data-rs8-crop-reset]');
    if(!modal||!video||!overlay||!text||!shutter||!close)return null;
    // Existing transaction modals use transformed and scrolling ancestors.
    // A position:fixed child would be clipped inside them (on some mobile browsers).
    if(modal.parentElement!==document.body)document.body.appendChild(modal);
    const ctx=overlay.getContext('2d'),sampling=document.createElement('canvas');
    const sampleCtx=sampling.getContext('2d',{willReadFrequently:true});
    let stream=null,frame=0,lastCheck=0,stableFrom=0,previous=null,lastQuad=null,
      previousMotion=null,capturing=false,active=false,opening=false,openedAt=0,openEpoch=0;
    let mode='content',topPercent=1,bottomPercent=73;
    const contentRegion=()=>normalizeRegion({x:.035,y:topPercent/100,w:.93,h:(bottomPercent-topPercent)/100});
    function updateMode(value){
      mode=value==='page'?'page':'content';
      for(const button of modes){const selected=button.dataset.rs8CameraMode===mode;
        button.setAttribute('aria-pressed',String(selected));button.classList.toggle('is-active',selected);}
      if(cropControls)cropControls.hidden=mode!=='content';
      if(hints)hints.textContent=mode==='content'?
        'Frame DELIVERY FORM + INV reference at the top, all items and TOTAL at the bottom. Footer stays outside. Adjust top / bottom if needed.':
        'Full-page mode: show all four paper corners for perspective correction.';
      stableFrom=0;previous=null;lastQuad=null;previousMotion=null;
      if(progress)progress.style.width='0%';
    }
    function updateCrop(){
      topPercent=clamp(Number(topInput?.value??1),0,35);
      bottomPercent=clamp(Number(bottomInput?.value||73),55,98);
      if(bottomPercent-topPercent<32){bottomPercent=topPercent+32;if(bottomInput)bottomInput.value=String(bottomPercent);}
      stableFrom=0;previousMotion=null;
      if(progress)progress.style.width='0%';
    }
    for(const button of modes)button.addEventListener('click',()=>{if(!capturing)updateMode(button.dataset.rs8CameraMode);});
    topInput?.addEventListener('input',updateCrop);
    bottomInput?.addEventListener('input',updateCrop);
    resetCrop?.addEventListener('click',()=>{
      if(topInput)topInput.value='1';if(bottomInput)bottomInput.value='73';updateCrop();
    });
    updateMode(mode);
    const stage=modal.querySelector('.rs8-camera-stage');
    const say=message=>{text.textContent=message;};
    function stop(){
      openEpoch++;opening=false;active=false;cancelAnimationFrame(frame);frame=0;capturing=false;stableFrom=0;previous=null;lastQuad=null;previousMotion=null;
      if(stream){stream.getTracks().forEach(track=>track.stop());stream=null;}
      try{video.pause();video.srcObject=null;}catch(_){}
      modal.hidden=true;document.body.classList.remove('rs8-camera-open');
      shutter.disabled=true;shutter.textContent='Capture photo manually';progress.style.width='0%';ctx.clearRect(0,0,overlay.width,overlay.height);
    }
    function draw(result){
      const w=overlay.width=video.videoWidth||1,h=overlay.height=video.videoHeight||1;
      ctx.clearRect(0,0,w,h);
      ctx.lineWidth=Math.max(3,Math.round(w*.0035));ctx.lineJoin='round';
      ctx.strokeStyle=result?.ready?'#20e28b':'#ffca58';
      ctx.shadowColor=ctx.strokeStyle;ctx.shadowBlur=Math.max(4,w*.006);
      if(mode==='content'){
        const rect=contentRegion(),x=rect.x*w,y=rect.y*h,bw=rect.w*w,bh=rect.h*h;
        ctx.save();ctx.shadowBlur=0;ctx.fillStyle='rgba(0,7,16,.43)';
        ctx.fillRect(0,0,w,y);ctx.fillRect(0,y,x,bh);
        ctx.fillRect(x+bw,y,w-x-bw,bh);ctx.fillRect(0,y+bh,w,h-y-bh);
        ctx.restore();
        ctx.strokeRect(x,y,bw,bh);
        const len=Math.min(bw,bh)*.09;
        ctx.lineWidth=Math.max(5,Math.round(w*.006));ctx.beginPath();
        for(const [xx,yy,dx,dy] of [[x,y,1,1],[x+bw,y,-1,1],[x+bw,y+bh,-1,-1],[x,y+bh,1,-1]]){
          ctx.moveTo(xx+dx*len,yy);ctx.lineTo(xx,yy);ctx.lineTo(xx,yy+dy*len);
        }
        ctx.stroke();ctx.shadowBlur=0;
        // Labels stay inside the excluded margin when possible; the source
        // image is cropped from the rect, never from this overlay canvas.
        ctx.save();ctx.font=`600 ${Math.max(17,Math.round(w*.027))}px system-ui,sans-serif`;
        ctx.fillStyle='#f5fcff';ctx.textBaseline='top';
        const topLabel='START  ·  DELIVERY FORM + INV';
        const bottomLabel='END  ·  TOTAL (NO FOOTER)';
        const topWidth=ctx.measureText(topLabel).width,bottomWidth=ctx.measureText(bottomLabel).width;
        // Never obscure the heading or Total inside the capture area.
        if(y>=42){
          const tly=y-35;ctx.fillStyle='rgba(7,20,32,.83)';
          ctx.fillRect(x+8,tly-3,Math.min(bw-16,topWidth+16),31);
          ctx.fillStyle='#fff';ctx.fillText(topLabel,x+15,tly);
        }
        if(y+bh+35<h){
          const bly=y+bh+8;ctx.fillStyle='rgba(7,20,32,.83)';
          ctx.fillRect(x+8,bly-3,Math.min(bw-16,bottomWidth+16),31);
          ctx.fillStyle='#fff';ctx.fillText(bottomLabel,x+15,bly);
        }
        ctx.restore();return;
      }
      if(result?.points?.length===4){
        ctx.beginPath();result.points.forEach((p,i)=>i?ctx.lineTo(p.x*w,p.y*h):ctx.moveTo(p.x*w,p.y*h));ctx.closePath();ctx.stroke();
        ctx.shadowBlur=0;ctx.fillStyle=ctx.strokeStyle;
        for(const p of result.points){
          const x=p.x*w,y=p.y*h,r=Math.max(5,w*.007);
          ctx.beginPath();ctx.arc(x,y,r,0,Math.PI*2);ctx.fill();
        }
      }else{
        ctx.globalAlpha=.32;ctx.shadowBlur=0;
        const boxH=h*.79,boxW=Math.min(w*.68,boxH*.91);
        const x=(w-boxW)/2,y=(h-boxH)/2,len=Math.min(w,h)*.045;
        for(const [px,py,dx,dy] of [[x,y,1,1],[x+boxW,y,-1,1],[x+boxW,y+boxH,-1,-1],[x,y+boxH,1,-1]]){
          ctx.beginPath();ctx.moveTo(px+dx*len,py);ctx.lineTo(px,py);ctx.lineTo(px,py+dy*len);ctx.stroke();
        }
        ctx.globalAlpha=1;
      }
    }
    async function capture(manual=false){
      if(!active||capturing||(!manual&&mode==='page'&&!lastQuad))return;
      capturing=true;say(mode==='content'?'Capturing the document details only…':'Capturing and straightening the page…');shutter.disabled=true;
      try{
        const full=document.createElement('canvas');full.width=video.videoWidth;full.height=video.videoHeight;
        const c=full.getContext('2d',{willReadFrequently:true});if(!c)throw Error('The browser cannot capture this frame.');
        c.drawImage(video,0,0,full.width,full.height);
        const crop=mode==='content'?cropContentFrame(full,contentRegion()):
          (lastQuad?warpFrame(full,lastQuad):full);
        const blob=await new Promise((resolve,reject)=>crop.toBlob(b=>b?resolve(b):reject(new Error('Cannot export a readable photo.')),'image/jpeg',.93));
        if(crop!==full){crop.width=0;crop.height=0;}
        full.width=0;full.height=0;
        if(!active)return;
        const file=new File([blob],`RS8_Photo_${new Date().toISOString().replace(/[\W]+/g,'_')}.jpg`,{type:'image/jpeg',lastModified:Date.now()});
        const preflight=await root.RS8ReceiptImageQuality?.inspectImage(file);
        if(preflight?.level==='reject'){say('Image too blurry or poorly exposed. Reposition, tap to focus, and retake.');stableFrom=0;previous=null;previousMotion=null;capturing=false;shutter.disabled=false;return;}
        stop();onComplete(file);
      }catch(error){say(error?.message||'Capture failed. Try again.');capturing=false;stableFrom=0;previous=null;previousMotion=null;shutter.disabled=false;}
    }
    function analyze(time){
      if(!active)return;
      frame=requestAnimationFrame(analyze);
      if(capturing||video.readyState<2||time-lastCheck<155)return;
      lastCheck=time;
      const aspect=video.videoWidth/video.videoHeight;
      sampling.width=aspect>=1?400:Math.max(190,Math.round(380*aspect));
      sampling.height=aspect>=1?Math.max(190,Math.round(400/aspect)):380;
      sampleCtx.drawImage(video,0,0,sampling.width,sampling.height);
      let result,quad=null,motion=Infinity;
      try{
        const pixels=sampleCtx.getImageData(0,0,sampling.width,sampling.height);
        if(mode==='content'){
          const region=contentRegion();result=detectContentFrame(pixels,region);
          const signature=sampleMotionFrame(pixels,region);
          motion=motionDifference(signature,previousMotion);
          previousMotion=signature;
        }else{
          result=detectFrame(pixels);
          quad=result.points?.map(p=>({x:p.x/sampling.width,y:p.y/sampling.height}));
          motion=quad&&previous?quad.reduce((sum,p,i)=>sum+dist(p,previous[i]),0)/4:Infinity;
          previous=result.ready?quad:null;
          lastQuad=result.ready?quad:null;
        }
      }catch(error){result={ready:false,reason:'Camera frames are unavailable. Check camera permissions.'};}
      // Never mark the frame green on a moving phone, even if text is legible
      // in an individual frame. Green refers to camera quality/stability only.
      const steady=mode==='content'?(motion<9.5):(motion<.017 || !previous);
      if(result.ready&&steady){if(!stableFrom)stableFrom=time;}
      else stableFrom=0;
      const elapsed=stableFrom?time-stableFrom:0;
      progress.style.width=`${Math.round(clamp(elapsed/1150,0,1)*100)}%`;
      shutter.disabled=false;shutter.textContent=result.ready?'Capture now':'Capture photo manually';
      const aligned=result.ready&&steady;
      const info=mode==='content' ?
        (result.ready?(steady?'Content clear · hold still for auto-capture…':'Text detected · hold the phone steady…'):
          result.reason||'Fill the content guide from DELIVERY FORM to TOTAL.') :
        (result.ready?(steady?'Whole page aligned · hold steady…':'Page found · hold still…'):
          result.reason||'Show all four page corners.');
      say(info);
      draw({...result,ready:aligned});
      if(aligned&&elapsed>=1150&&time-openedAt>900)void capture();
    }
    async function open(){
      if(active||opening)return;
      if(!root.isSecureContext||!navigator.mediaDevices?.getUserMedia){
        throw Error('Live auto-capture requires HTTPS, camera permission, and a compatible browser on your Android or iOS device.');
      }
      if(!root.RS8ReceiptImageQuality?.inspectImage){
        throw Error('Image-quality inspection is unavailable. Auto-capture is disabled for safety.');
      }
      opening=true;const epoch=++openEpoch;
      try{
        await canStart();
        if(epoch!==openEpoch)return;
        modal.hidden=false;document.body.classList.add('rs8-camera-open');
        say(mode==='content'?'Allow the camera, then align from DELIVERY FORM to TOTAL inside the guide.':'Allow the camera, then show all four paper corners.');progress.style.width='0%';
        const granted=await navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:{ideal:'environment'},width:{ideal:1920},height:{ideal:2560}}});
        if(epoch!==openEpoch){granted.getTracks().forEach(track=>track.stop());return;}
        stream=granted;video.srcObject=stream;await video.play();
        if(stage&&video.videoWidth&&video.videoHeight){
          stage.style.aspectRatio=`${video.videoWidth} / ${video.videoHeight}`;
        }
        if(epoch!==openEpoch){stop();return;}
        active=true;opening=false;openedAt=performance.now();lastCheck=0;
        shutter.disabled=false;shutter.textContent='Capture photo manually';
        frame=requestAnimationFrame(analyze);
      }catch(error){stop();throw Error(error.name==='NotAllowedError'?'Camera permission denied. Allow access in browser settings.':error.message||'Cannot start the phone camera.');}
      finally{if(epoch===openEpoch)opening=false;}
    }
    close.addEventListener('click',stop);
    shutter.addEventListener('click',()=>void capture(true));
    window.addEventListener('pagehide',stop);
    document.addEventListener('visibilitychange',()=>{if(document.hidden&&active)stop();});
    window.addEventListener('keydown',event=>{if(event.key==='Escape'&&active)stop();});
    return {open,stop};
  }
  root.RS8ReceiptCamera={scanner,detectFrame,detectContentFrame,cropContentFrame,normalizeRegion,motionDifference,warpFrame,quadHomography};
  if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptCamera;
})(typeof window!=='undefined'?window:globalThis);
