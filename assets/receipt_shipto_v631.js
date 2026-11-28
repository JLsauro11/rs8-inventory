'use strict';
/* v6.31: conservative Ship To recipient extraction. The recipient is the FIRST
 * name immediately below the Ship To heading (not Bill To, address, PO, or date).
 * Coordinates are preferred on two-column invoices; text is a fallback only.
 */
(function(root){
 const clean=s=>String(s||'').normalize('NFKC').replace(/[\u200b\u200e\u200f]/g,'').replace(/\s+/g,' ').trim();
 const key=s=>clean(s).toLowerCase().replace(/[^a-z0-9]/g,'');
 const acceptable=s=>{
   const v=clean(s);
   if(v.length<3||v.length>180||!/[a-z]/i.test(v))return false;
   if(/^(?:ship\s*to|bill\s*to|date|phone|address|quantity|item|terms|ordered|prepared\s*by|shipping|partner|warehouse|invoice|packing\s*slip|philippines|total|subtotal)$/i.test(v))return false;
   if(/\b(?:street|st\.|avenue|barangay|district|zip|postal|ph(ilippines)?|date|phone)\b/i.test(v))return false;
   if(/^\d/.test(v)||/\b20\d{2}\b/.test(v))return false;
   return true;
 };
 function trimDuplicated(v){
   let result=clean(v);
   const parts=result.split(/\s+/);
   if(parts.length>=4&&parts.length%2===0){
     const half=parts.length/2;
     if(parts.slice(0,half).join(' ').toLowerCase()===parts.slice(half).join(' ').toLowerCase())result=parts.slice(half).join(' ');
   }
   return result;
 }
 function fromText(source){
   const lines=String(source||'').replace(/\r/g,'').split('\n').filter(x=>clean(x));
   for(let i=0;i<Math.min(lines.length,110);i++){
     const heading=clean(lines[i]);
     const billAndShip=/\bbill\s*to\b/i.test(heading);
     const match=heading.match(/\bship\s*t[o0]\b/i);
     if(!match)continue;
     const after=clean(heading.slice(match.index+match[0].length));
     // Accept inline recipient only when not followed by a different section.
     if(after&&!/^(?:bill\s*to|date|phone|terms)$/i.test(after)){
       const candidate=trimDuplicated(after.replace(/^[:\s-]+/,''));
       if(acceptable(candidate))return {value:candidate,confidence:'review',source:'ship-to-inline'};
     }
     for(let j=i+1;j<Math.min(i+4,lines.length);j++){
       const row=clean(lines[j]);
       if(/^(?:bill\s*to|ship\s*to|date|phone|terms|prepared\s*by|quantity|item)\b/i.test(row))break;
       const columns=lines[j].split(/\s{3,}|\s*\|\s*/).map(clean).filter(Boolean);
       const candidate=trimDuplicated(columns.length>1?columns[columns.length-1]:row);
       // When Bill To and Ship To share a row, do not concatenate different
       // recipients if OCR removed the table's column spacing.
       if(billAndShip&&columns.length===1&&candidate===row&&row.split(/\s+/).length>=4)
         return {value:'',confidence:'none',source:'ambiguous-bill-and-ship-text'};
       if(acceptable(candidate))return {value:candidate,confidence:'review',source:'ship-to-text'};
     }
   }
   return {value:'',confidence:'none',source:'ship-to-not-found'};
 }
 function fromWords(input){
   const words=(root.RS8ReceiptColumnCount?.asWords?.(input)||input||[]).map(w=>{
     const b=w.bbox||w;const x0=Number(w.x0??b.x0),x1=Number(w.x1??b.x1);
     const y0=Number(w.y0??b.y0),y1=Number(w.y1??b.y1);
     return {text:clean(w.text),x0,x1,y0,y1,x:(x0+x1)/2,y:(y0+y1)/2,confidence:Number(w.confidence??100)};
   }).filter(w=>w.text&&[w.x0,w.x1,w.y0,w.y1].every(Number.isFinite)&&w.x1>w.x0&&w.y1>w.y0);
   if(words.length<6)return {value:'',confidence:'none',source:'not-enough-positioned-text'};
   const heights=words.map(w=>w.y1-w.y0).sort((a,b)=>a-b),h=heights[Math.floor(heights.length/2)]||12;
   const candidates=[];
   for(const w of words){
     if(key(w.text)!=='ship'&&key(w.text)!=='shipto')continue;
     let end=w;
     if(key(w.text)==='ship'){
       const next=words.filter(x=>/^(?:to|t0)$/i.test(key(x.text))&&x.x0>=w.x1-2&&x.x0-w.x1<Math.max(35,h*5)&&Math.abs(x.y-w.y)<Math.max(7,h*.65)).sort((a,b)=>a.x0-b.x0)[0];
       if(!next)continue;end=next;
     }
     const below=words.filter(x=>x.y>w.y+Math.max(4,h*.5)&&x.y-w.y<Math.max(48,h*4.8)&&x.x0>=w.x0-Math.max(16,h*1.3)&&x.x0<w.x0+Math.max(230,h*29));
     if(!below.length)continue;
     const closest=Math.min(...below.map(x=>x.y));
     const row=below.filter(x=>Math.abs(x.y-closest)<Math.max(6,h*.65)).sort((a,b)=>a.x0-b.x0);
     const name=trimDuplicated(row.map(x=>x.text).join(' '));
     if(acceptable(name))candidates.push({value:name,confidence:'high',source:'ship-to-positioned',anchorY:w.y,anchorX:w.x});
   }
   if(candidates.length){
     candidates.sort((a,b)=>a.anchorY-b.anchorY||b.anchorX-a.anchorX);
     // If the document contains conflicting Ship To names, refuse to guess.
     const names=[...new Set(candidates.map(c=>key(c.value)))];
     if(names.length>1)return {value:'',confidence:'none',source:'ambiguous-ship-to'};
     return {...candidates[0],anchorY:undefined,anchorX:undefined};
   }
   return {value:'',confidence:'none',source:'ship-to-not-positioned'};
 }
 function extract(source,words,type){
   const positioned=fromWords(words);
   if(positioned.value)return positioned;
   if(positioned.source==='ambiguous-ship-to')return positioned;
   const text=fromText(source);
   return text.value?text:{value:'',confidence:'none',source:positioned.source==='ambiguous-ship-to'?'ambiguous-ship-to':text.source};
 }
 root.RS8ReceiptShipTo={extract,fromText,fromWords};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptShipTo;
})(typeof window!=='undefined'?window:globalThis);
