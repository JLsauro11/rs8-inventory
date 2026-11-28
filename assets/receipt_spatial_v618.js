'use strict';
/** Positional OCR for packing slips. A row is anchored by a Units-column cell;
 * Shipped is read ONLY from the distinct Shipped column, never Ordered.
 * All fuzzy names and ambiguous digits require operator verification.
 */
(function(root){
 const norm=v=>String(v||'').normalize('NFKC').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim().replace(/\s+/g,' ');
 const numeric=v=>/^[1-9]\d{0,7}$/.test(String(v||'').replace(/,/g,''))?Number(String(v).replace(/,/g,'')):null;
 function wordsFromResult(data){
   if(Array.isArray(data?.words)&&data.words.length)return data.words;
   if(Array.isArray(data?.blocks)){
     const out=[];
     for(const b of data.blocks)for(const p of b.paragraphs||[])for(const l of p.lines||[])out.push(...(l.words||[]));
     return out;
   }
   return [];
 }
 function parseWords(input,products){
   const orig=Array.isArray(input)?input:wordsFromResult(input);
   const words=orig.map(w=>{
     const box=w.bbox||w.box||{};
     const x0=Number(box.x0??box.left??w.left),x1=Number(box.x1??(Number(box.left)+Number(box.width))),
       y0=Number(box.y0??box.top??w.top),y1=Number(box.y1??(Number(box.top)+Number(box.height)));
     return {t:String(w.text||w.word||'').trim(),x0,x1,y0,y1,x:(x0+x1)/2,y:(y0+y1)/2,
       confidence:Number(w.confidence??w.conf??100)};
   }).filter(w=>w.t&&Number.isFinite(w.x)&&Number.isFinite(w.y)&&w.x1>w.x0&&w.y1>w.y0&&w.confidence>=0);
   if(words.length<10)return null;
   const heights=words.map(w=>w.y1-w.y0).sort((a,b)=>a-b),h=heights[Math.floor(heights.length/2)]||18;
   const headers={};
   for(const name of ['ordered','units','shipped']){
     headers[name]=words.filter(w=>norm(w.t)===name).sort((a,b)=>b.confidence-a.confidence)[0];
   }
   if(!headers.ordered||!headers.units||!headers.shipped)return null;
   const hdr=headers.ordered.y;
   if(Math.abs(headers.units.y-hdr)>Math.max(22,h*1.8)||Math.abs(headers.shipped.y-hdr)>Math.max(22,h*1.8))return null;
   if(!(headers.ordered.x0<headers.units.x0&&headers.units.x0<headers.shipped.x0))return null;
   const orderedStart=headers.ordered.x0-12,unitsStart=headers.units.x0-25,shipStart=headers.shipped.x0-30;
   const zone=w=>w.x<orderedStart?'item':w.x<unitsStart?'ordered':w.x<shipStart?'units':'shipped';
   const table=words.filter(w=>w.y>hdr+h*.65);
   const unitsWords=table.filter(w=>zone(w)==='units'&&/^(?:bx|box|boxes|pc|pcs|pieces|ea|each)$/i.test(w.t))
     .sort((a,b)=>a.y-b.y||a.x-b.x);
   const anchors=[];
   for(const w of unitsWords){
     if(anchors.length&&Math.abs(w.y-anchors[anchors.length-1].y)<Math.max(9,h*.9))continue;
     anchors.push(w);
   }
   if(!anchors.length||anchors.length>250)return null;
   const parser=root.RS8ReceiptParser;
   if(!parser)return null;
   const results=[];
   function linesFrom(region){
     const lineWords=[];
     for(const w of [...region].sort((a,b)=>a.y-b.y||a.x-b.x)){
       let line=lineWords.find(l=>Math.abs(l.y-w.y)<Math.max(9,h*.63));
       if(!line){line={y:w.y,items:[]};lineWords.push(line);}line.items.push(w);
     }
     return lineWords.sort((a,b)=>a.y-b.y).map(line=>line.items.sort((a,b)=>a.x-b.x).map(w=>w.t).join(' ').trim()).filter(Boolean);
   }
   function nameFromLines(lines){
     const meaningful=lines.filter(s=>/[a-zA-Z]/.test(s)&&s.length>=3&&!/^(?:subtotal|total|received|prepared|signature)/i.test(s));
     if(!meaningful.length)return '';
     const candidates=[];
     for(let i=0;i<meaningful.length;i++){
       const line=meaningful[i];if(line.length<6)continue;candidates.push(line);
       const next=meaningful[i+1]||'';
       if(next.length<=28&&/^(?:(?:\d+\s*)?lit(?:er|re)s?|\d+(?:ml|m[lI!]|l)|x\s*\d+\s*'?s)$/i.test(next))candidates.push(line+' '+next);
     }
     return candidates.map(name=>{
       const exact=parser.findProduct(name,products);
       const suggested=parser.suggestProducts(name,products,1)[0];
       const size=/\b\d+(?:ml|l)\b|\b\d+\s+lit(?:er|re)\b/i.test(name)?12:0;
       const score=(exact?150:0)+(suggested?.score||0)+size+Math.min(18,name.length/16);
       return {name,score};
     }).sort((a,b)=>b.score-a.score)[0].name;
   }
   for(let i=0;i<anchors.length;i++){
     const anchor=anchors[i],next=anchors[i+1];
     // A large empty page can put the signature hundreds of pixels after
     // the last product. Bound its description to the physical item band.
     const minY=anchor.y-Math.max(20,h*1.4);
     const maxY=Math.min(next?next.y-Math.max(10,h*.65):Infinity,
       anchor.y+Math.max(64,h*6));
     const itemLines=linesFrom(table.filter(w=>zone(w)==='item'&&w.y>=minY&&w.y<maxY));
     const sourceName=nameFromLines(itemLines)||`Unreadable product name — printed row ${i+1}`;
     const close=table.filter(w=>Math.abs(w.y-anchor.y)<=Math.max(22,h*1.5));
     const unitText=close.filter(w=>zone(w)==='units').sort((a,b)=>a.x-b.x).map(w=>w.t).join(' ');
     const isBox=/^(?:bx|box|boxes)$/i.test(anchor.t);
     const factorMatch=unitText.match(/(?:bx|box(?:es)?)\s*\(?\s*([1-9]\d{0,4})\s*\)?/i);
     const factor=isBox?(factorMatch?numeric(factorMatch[1]):null):1;
     const shipWords=close.filter(w=>zone(w)==='shipped'&&w.confidence>=45);
     const quantities=[...new Set(shipWords.map(w=>numeric(w.t)).filter(Number.isInteger))];
     const qty=quantities.length===1?quantities[0]:null;
     const orderedWords=close.filter(w=>zone(w)==='ordered');
     const orderText=orderedWords.map(w=>w.t).join(' ');
     const match=parser.findProduct(sourceName,products);
     const suggestions=match?[]:parser.suggestProducts(sourceName,products,5);
     results.push({productId:match?String(match.id):'',sourceName,qty,unit:isBox?'box':'pcs',factor,extractedFactor:factor,
       quantityNeedsReview:qty===null,sourceReliability:'spatial-column-review',productNeedsReview:!match,suggestions,
       sourceText:`ORIGINAL ITEM:\n${itemLines.join('\n')}\nORDERED (not used): ${orderText||'[not read]'}\nUNITS: ${unitText||'[not read]'}\nSHIPPED: ${qty===null?'[unreadable — verify original]':qty}`.slice(0,600)});
   }
   return {rows:results,unmatched:results.filter(r=>!r.productId).length,hadTable:true,detectedCount:results.length,
     missingQuantities:results.filter(r=>r.qty===null).length,mayBeIncomplete:results.some(r=>r.qty===null),
     source:'spatial-column',note:'Source columns were read by position. Verify every name, shipped quantity and package size manually.'};
 }
 root.RS8ReceiptSpatial={parseWords,wordsFromResult};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptSpatial;
})(typeof window!=='undefined'?window:globalThis);
