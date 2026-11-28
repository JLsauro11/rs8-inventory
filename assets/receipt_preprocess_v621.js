'use strict';
/* RS8 v6.21: non-destructive, in-browser document enhancement.
 * Mirrors the successful high-contrast Packing Slip treatment: lighting
 * flattening, controlled contrast, 3x interpolation and gentle unsharp mask.
 * Only temporary canvas pixels are enhanced. The ORIGINAL File in the form
 * is never rewritten, and remains the uploaded transaction evidence.
 */
(function(root){
  const clamp=v=>v<0?0:(v>255?255:Math.round(v));
  function canvas(width,height){
    const element=document.createElement('canvas');
    element.width=width;element.height=height;
    return element;
  }
  async function imageSource(blobOrCanvas){
    if(blobOrCanvas && typeof blobOrCanvas.getContext==='function')return {source:blobOrCanvas,release:()=>{}};
    if(!(blobOrCanvas instanceof Blob))throw new Error('Photo preprocessing needs a valid image.');
    if(typeof root.createImageBitmap==='function'){
      try{
        const bitmap=await root.createImageBitmap(blobOrCanvas);
        if(bitmap?.width&&bitmap?.height)return {source:bitmap,release:()=>bitmap.close?.()};
        bitmap?.close?.();
      }catch(error){ /* Browser supports the API but cannot decode this file. */ }
    }
    const url=root.URL.createObjectURL(blobOrCanvas),img=new Image();
    img.src=url;
    try{await new Promise((resolve,reject)=>{img.onload=resolve;img.onerror=()=>reject(new Error('Cannot decode image.'));});
      return {source:img,release:()=>root.URL.revokeObjectURL(url)};
    }catch(error){root.URL.revokeObjectURL(url);throw error;}
  }
  async function enhance(blobOrCanvas){
    const {source,release}=await imageSource(blobOrCanvas);
    let base=null,gray=null,illumination=null,soft=null,result=null;
    try{
      const srcW=source.naturalWidth||source.width,srcH=source.naturalHeight||source.height;
      if(!srcW||!srcH||srcW*srcH>450000000)throw new Error('Invalid image dimensions.');
      // Avoid enormous canvas allocation for modern high-resolution cameras.
      const down=Math.min(1,2800/Math.max(srcW,srcH),Math.sqrt(6000000/(srcW*srcH)));
      const width=Math.max(1,Math.round(srcW*down)),height=Math.max(1,Math.round(srcH*down));
      const scale=Math.min(3,Math.max(1,2400/Math.max(width,height)),Math.sqrt(6700000/(width*height)));
      const outW=Math.max(1,Math.round(width*scale)),outH=Math.max(1,Math.round(height*scale));
      base=canvas(width,height);const bctx=base.getContext('2d',{willReadFrequently:true});
      if(!bctx)throw new Error('Photo enhancement requires Canvas 2D.');
      bctx.fillStyle='#fff';bctx.fillRect(0,0,width,height);
      bctx.imageSmoothingEnabled=true;bctx.imageSmoothingQuality='high';
      bctx.drawImage(source,0,0,width,height);
      const pixels=bctx.getImageData(0,0,width,height),raw=pixels.data;
      for(let i=0;i<raw.length;i+=4){
        const alpha=raw[i+3]/255;
        const luminance=(0.299*raw[i]+0.587*raw[i+1]+0.114*raw[i+2])*alpha+255*(1-alpha);
        const value=clamp(luminance);raw[i]=value;raw[i+1]=value;raw[i+2]=value;raw[i+3]=255;
      }
      gray=canvas(width,height);const gctx=gray.getContext('2d',{willReadFrequently:true});
      gctx.putImageData(pixels,0,0);
      // A blurred luminance map approximates the illumination removal used by
      // the manually enhanced, successfully scanned IF004991 image.
      illumination=canvas(width,height);const ictx=illumination.getContext('2d',{willReadFrequently:true});
      ictx.fillStyle='#fff';ictx.fillRect(0,0,width,height);
      if('filter' in ictx)ictx.filter=`blur(${Math.max(8,Math.round(18*down))}px)`;
      ictx.drawImage(gray,0,0);
      const light=ictx.getImageData(0,0,width,height).data;
      for(let i=0;i<raw.length;i+=4){
        const flattened=raw[i]*244/Math.max(light[i],90);
        const value=clamp(flattened*1.18-19);
        raw[i]=value;raw[i+1]=value;raw[i+2]=value;
      }
      gctx.putImageData(pixels,0,0);
      result=canvas(outW,outH);const ctx=result.getContext('2d',{willReadFrequently:true});
      ctx.fillStyle='#fff';ctx.fillRect(0,0,outW,outH);
      ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
      ctx.drawImage(gray,0,0,outW,outH);
      // Very small unsharp pass; stronger sharpening can distort OCR digits.
      soft=canvas(outW,outH);const sctx=soft.getContext('2d',{willReadFrequently:true});
      if('filter' in sctx)sctx.filter='blur(0.8px)';
      sctx.drawImage(result,0,0);
      const sharp=ctx.getImageData(0,0,outW,outH),blur=sctx.getImageData(0,0,outW,outH).data;
      for(let i=0;i<sharp.data.length;i+=4){
        const value=clamp(sharp.data[i]*1.55-blur[i]*0.55);
        sharp.data[i]=value;sharp.data[i+1]=value;sharp.data[i+2]=value;
      }
      ctx.putImageData(sharp,0,0);
      return {canvas:result,originalWidth:srcW,originalHeight:srcH,enhancedWidth:outW,enhancedHeight:outH};
    }catch(error){if(result){result.width=0;result.height=0;}throw error;}
    finally{
      for(const c of [base,gray,illumination,soft])if(c){c.width=0;c.height=0;}
      release();
    }
  }
  function scoreScan(data,parser,spatial,counter,reference,products,documentType,invoice){
    const text=String(data?.text||'');
    const type=reference?.guessDocumentType(text)||documentType;
    const rows=parser?.getRows(text,products,type)||{rows:[]};
    const positioned=type==='packing_slip'?spatial?.parseWords(data,products)||null:
      type==='invoice'?invoice?.parseWords(data,products)||null:null;
    // Select a position-based parse only when it truly has better row evidence.
    function rowScore(r){return (r.productId?8:r.suggestions?.length?2:0)+(r.qty?6:0)+
      (r.unit?2:0)+(r.factor?2:0)-(r.quantityNeedsReview?3:0);}
    const candidates=[{source:'text',result:rows}];
    if(positioned?.rows?.length)candidates.push({source:'position',result:positioned});
    let best=candidates[0],bestRows=-Infinity;
    for(const candidate of candidates){
      const list=candidate.result.rows||[];
      const total=list.reduce((score,row)=>score+rowScore(row),0);
      const keys=list.map(row=>row.productId?`p${row.productId}`:String(row.sourceName||'').toLowerCase().replace(/[^a-z0-9]/g,''));
      const duplicateCount=keys.length-new Set(keys).size;
      // Identical SKUs may be legitimate separate invoice Quantity rows.
      const anchoredInvoice=type==='invoice' && /^invoice-quantity/.test(candidate.result.source||'');
      const result=total-(anchoredInvoice?0:duplicateCount*10);
      if(result>bestRows){bestRows=result;best=candidate;}
    }
    const ref=reference?.extractReference(text,type);
    const count=counter?.detect(data,type)||null;
    const list=best.result.rows||[];
    const missing=list.filter(r=>!r.qty||r.quantityNeedsReview).length;
    const unmatched=list.filter(r=>!r.productId).length;
    const confidence=Number(data?.confidence);
    const score=bestRows+(ref?.value?14:0)+(count?.count===list.length?8:0)+
      (count?.confidence==='high'?3:0)+(type==='packing_slip'&&text.toLowerCase().includes('shipped')?3:0)+
      (Number.isFinite(confidence)?Math.max(0,Math.min(100,confidence))*0.045:0)-
      (list.length===0?30:0);
    return {text,type,score,source:best.source,parsed:best.result,positioned,count,reference:ref?.value||'',
      lineCount:list.length,missing,unmatched};
  }
  function selectBest(samples,deps){
    const entries=samples.filter(sample=>sample?.data && typeof sample.data.text==='string')
      .map(sample=>({...sample,...scoreScan(sample.data,deps.parser,deps.spatial,deps.counter,deps.reference,deps.products,deps.documentType,deps.invoice)}));
    if(!entries.length)throw new Error('OCR did not return readable data.');
    // Prefer enhanced on a true tie: that is the image treatment the operator
    // already verified as successful, but never override a better original scan.
    entries.sort((a,b)=>b.score-a.score||(b.name==='enhanced'?1:0)-(a.name==='enhanced'?1:0));
    return {best:entries[0],alternatives:entries};
  }
  root.RS8ReceiptPreprocess={enhance,scoreScan,selectBest};
  if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptPreprocess;
})(typeof window!=='undefined'?window:globalThis);
