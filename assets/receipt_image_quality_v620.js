'use strict';
/* v6.87: universal, content-aware document preflight for Invoice and Packing Slip.
 * This module checks image usability, not the number of items, the template or
 * the success of OCR. Those remain separate mandatory checks in receipt_v611.
 * Sparse pages, light paper and one-line receipts are not rejected as blur.
 * No document content is transmitted to a new service by these checks.
 */
(function(global){
  function measurePixels(imageData){
    const width=imageData.width,height=imageData.height,data=imageData.data;
    if(width<3||height<3||!data||data.length<width*height*4)throw new Error('Image pixels are unavailable.');
    const lum=new Uint8Array(width*height);
    const cols=8,rows=10,tiles=cols*rows;
    const tileN=new Uint32Array(tiles),tileDark=new Uint32Array(tiles);
    const tileSum=new Float64Array(tiles),tileSq=new Float64Array(tiles);
    const tileEdgeN=new Uint32Array(tiles),tileEdgeStrong=new Uint32Array(tiles);
    const tileEdgeHist=Array.from({length:tiles},()=>new Uint32Array(256));
    let sum=0,sumSq=0,dark=0,subtle=0;
    for(let y=0;y<height;y++)for(let x=0;x<width;x++){
      const i=y*width+x,j=i*4,a=data[j+3]/255;
      const v=Math.round((0.2126*data[j]+0.7152*data[j+1]+0.0722*data[j+2])*a+255*(1-a));
      lum[i]=v;sum+=v;sumSq+=v*v;if(v<205)dark++;if(v<247)subtle++;
      const tile=Math.min(rows-1,Math.floor(y*rows/height))*cols+Math.min(cols-1,Math.floor(x*cols/width));
      tileN[tile]++;tileSum[tile]+=v;tileSq[tile]+=v*v;if(v<205)tileDark[tile]++;
    }
    const mean=sum/lum.length,contrast=Math.sqrt(Math.max(0,sumSq/lum.length-mean*mean));
    let examined=0,sharp=0;const histogram=new Uint32Array(256);
    for(let y=1;y<height-1;y++)for(let x=1;x<width-1;x++){
      const i=y*width+x;
      const v=Math.max(Math.abs(lum[i+1]-lum[i-1])/2,Math.abs(lum[i+width]-lum[i-width])/2);
      const q=Math.min(255,Math.round(v));histogram[q]++;examined++;if(v>=12)sharp++;
      const tile=Math.min(rows-1,Math.floor(y*rows/height))*cols+Math.min(cols-1,Math.floor(x*cols/width));
      tileEdgeN[tile]++;tileEdgeHist[tile][q]++;if(v>=12)tileEdgeStrong[tile]++;
    }
    function percentile(hist,n,p){
      if(!n)return 0;
      let cumulative=0;const target=Math.ceil(n*p);
      for(let i=0;i<hist.length;i++){cumulative+=hist[i];if(cumulative>=target)return i;}
      return 0;
    }
    const active=[];
    for(let i=0;i<tiles;i++){
      const n=tileN[i];if(!n)continue;
      const tileMean=tileSum[i]/n;
      const tileContrast=Math.sqrt(Math.max(0,tileSq[i]/n-tileMean*tileMean));
      const ink=tileDark[i]/n;
      // Ignore pure paper tiles and full dark backdrops; inspect printed areas
      // on any supported Invoice/Packing Slip irrespective of page whitespace.
      if(ink>=0.008&&ink<=0.72&&tileContrast>=9&&tileMean>75){
        active.push({contrast:tileContrast,edgeP90:percentile(tileEdgeHist[i],tileEdgeN[i],.90),
          edgeFraction:tileEdgeN[i]?tileEdgeStrong[i]/tileEdgeN[i]:0});
      }
    }
    active.sort((a,b)=>a.edgeP90-b.edgeP90);
    const median=active.length?active[Math.floor(active.length/2)]:null;
    return {mean,contrast,edgeP95:percentile(histogram,examined,.95),
      edgeFraction:examined?sharp/examined:0,darkFraction:dark/lum.length,
      subtleFraction:subtle/lum.length,
      contentTiles:active.length,
      contentEdgeP90:median?median.edgeP90:0,
      contentEdgeFraction:median?median.edgeFraction:0,
      contentContrast:median?median.contrast:0};
  }
  function evaluate(metrics,width,height){
    if(!Number.isFinite(width)||!Number.isFinite(height)||width<1||height<1)
      return {level:'reject',headline:'Image cannot be read',messages:['Upload a valid image file.']};
    const problems=[],advice=[];
    // Keep this hard size limit aligned with the existing PHP upload check.
    if(Math.min(width,height)<320||width*height<100000)
      problems.push('Image dimensions are too small to verify the original document and its table.');
    // Only confidently blank/fully dark frames are blocked BEFORE OCR.
    // In particular, low whole-page edge/contrast scores are NOT a blur veto:
    // the original may contain only a single small item row and large white gaps.
    const subtle=Number(metrics.subtleFraction||0);
    const blank=(metrics.contrast<1.1&&metrics.edgeFraction<0.001)||
      (metrics.contrast<3.5&&metrics.darkFraction<0.0015&&subtle<0.0005);
    const washed=metrics.mean>254&&metrics.darkFraction<0.0008&&subtle<0.0003;
    const dark=metrics.mean<55;
    if(blank||washed)problems.push('The image appears blank or contains no visible document detail.');
    if(dark)problems.push('The image is almost entirely dark and cannot be inspected.');
    if(problems.length)return {
      level:'reject',headline:'Cannot read uploaded image',
      messages:[...problems,'Upload the original document with its heading, reference, date, and all item lines visible.'],
      metrics:{...metrics,width,height}};
    if(Math.min(width,height)<900)
      advice.push(`Original resolution is ${width} × ${height} px; verify small quantities and reference digits after OCR.`);
    // Printed-area statistics are preferred to whole-page averages. A blurred
    // photo is allowed into OCR but never directly into stock: the existing
    // document-family, reference and every item/quantity check still apply.
    const areaEdges=metrics.contentTiles>0?metrics.contentEdgeP90:metrics.edgeP95;
    const lowDetail=areaEdges<12&&(metrics.contentTiles>0||metrics.edgeP95<10);
    if(lowDetail)advice.push('Fine print may be soft. OCR will be attempted; compare text, reference and quantities with the original.');
    if((metrics.contentTiles===0&&metrics.contrast<16)||
       (metrics.contentTiles>0&&metrics.contentContrast<14&&metrics.contrast<19))
      advice.push('Light text or uneven contrast may need manual verification.');
    if(metrics.contentTiles===0)
      advice.push('No distinct print regions were detected in the preview; OCR must still confirm the document.');
    return {level:advice.length?'review':'pass',
      headline:advice.length?'Image accepted for OCR · verify details':'Image accepted for OCR',
      messages:advice.length?advice:[
        'Proceeding to document recognition. The official reference, template, item rows and quantities still require verification.'],
      metrics:{...metrics,width,height}};
  }
  async function inspectImage(file){
    let image=null,objectUrl='';
    try{
      const mime=String(file?.type||'').toLowerCase();
      const ext=String(file?.name||'').toLowerCase();
      // Some valid phone uploads have no MIME until the server checks bytes.
      if(!file||!( /^image\/(?:jpeg|png|webp)$/.test(mime) ||
          (!mime&&/\.(?:jpe?g|png|webp)$/.test(ext))))
        throw new Error('Unsupported document format. Upload PDF, JPG, PNG, or WebP.');
      if(typeof global.createImageBitmap==='function'){
        try{image=await global.createImageBitmap(file);}catch(error){image=null;}
      }
      if(!image){
        objectUrl=global.URL.createObjectURL(file);image=new Image();
        await new Promise((resolve,reject)=>{
          image.onload=resolve;image.onerror=()=>reject(new Error('Image could not be decoded.'));
          image.src=objectUrl;
          if(image.complete&&image.naturalWidth)resolve();
        });
      }
      const width=image.naturalWidth||image.width,height=image.naturalHeight||image.height;
      if(width<=0||height<=0||width*height>400000000)throw new Error('Image dimensions are invalid.');
      // Keep enough pixels for print edges. A 320px full-page thumbnail can
      // erase thin text on a mostly-empty, tall Packing Slip or sparse Invoice.
      const scale=Math.min(1,1200/Math.max(width,height));
      const canvas=document.createElement('canvas');
      canvas.width=Math.max(3,Math.round(width*scale));canvas.height=Math.max(3,Math.round(height*scale));
      try{
        const ctx=canvas.getContext('2d',{willReadFrequently:true});
        if(!ctx)throw new Error('Image checking is unavailable in this browser.');
        ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);
        ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
        ctx.drawImage(image,0,0,canvas.width,canvas.height);
        return evaluate(measurePixels(ctx.getImageData(0,0,canvas.width,canvas.height)),width,height);
      }finally{canvas.width=0;canvas.height=0;}
    }finally{
      if(image&&typeof image.close==='function')image.close();
      if(objectUrl)global.URL.revokeObjectURL(objectUrl);
    }
  }
  function evaluateOcr(data){
    const text=String(data?.text||''),confidence=Number(data?.confidence);
    // OCR confidence is advisory: embedded PDF text and engine builds may not
    // supply confidence. Unsupported/missing document proof is rejected later.
    const tokens=(text.match(/[A-Za-z0-9]{2,}/g)||[]).length;
    if(tokens<4)return {level:'review',message:'OCR read very little document text. Check image orientation and rescan if the official template/reference cannot be verified.'};
    if(Number.isFinite(confidence)&&confidence>=0&&confidence<40)
      return {level:'review',message:'Low OCR confidence. Compare every reference, product name and quantity against the original.'};
    return {level:'pass',message:''};
  }
  global.RS8ReceiptImageQuality={measurePixels,evaluate,inspectImage,evaluateOcr};
  if(typeof module==='object'&&module.exports)module.exports=global.RS8ReceiptImageQuality;
})(typeof window!=='undefined'?window:globalThis);
