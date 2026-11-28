'use strict';
/* RS8 6.56: Invoice line extraction is anchored to printed QUANTITY cells,
 * not repeated bold titles/subtitles. All output remains an unverified draft.
 */
(function(root){
 const norm=s=>String(s||'').normalize('NFKC').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim().replace(/\s+/g,' ');
 const positive=s=>{const v=String(s||'').replace(/,/g,'');return /^[1-9]\d{0,8}$/.test(v)?Number(v):null;};
 const stop=/^(?:sub\s*total|tax\s+total|grand\s+total|total\b|balance\b|page\s+\d+|\d+\s+of\s+\d+|signature\b|barcode\b)/i;
 const heading=/^(?:quantity|qty|quantcy|quanty|uantcy|uant(?:ity|ty))\b/i;
 const tableItem=/^(?:item|items|teem|tem|description|product)$/i;
 const junk=/^(?:invoice|invoice\s*#|bill\s*to|ship\s*to|prepared\s*by|sales\s*rep|shipping\s*method|partner|subtotal|total|tax|unit\s*price|amount|options|terms|phone)\b/i;
 const stripMoney=s=>String(s||'').replace(/\s+(?:PHP|PH[Pp]?|P\s*H\s*P|\u20b1)\s*[\d,.]+.*$/i,'').replace(/\s+\d{1,3}(?:,\d{3})*\.\d{2}(?:\s+\d{1,3}(?:,\d{3})*\.\d{2})?\s*$/,'').trim().slice(0,240);
 function isDescription(s,parser,products){
   const text=stripMoney(s),words=norm(text).split(' ').filter(Boolean);
   if(!text||text.length<7||junk.test(text)||heading.test(text)||/^(?:\d|PHP|PH[Pp])/i.test(text)||words.length<2)return false;
   if(parser?.findProduct(text,products))return true;
   return words.filter(w=>/[a-z]/.test(w)).length>=2 && !/\b(?:bill|ship|invoice|total|price|amount|sales|reference|quantity)\b/i.test(text);
 }
 function selectName(lines,products){
   const parser=root.RS8ReceiptParser;
   const candidates=lines.map(stripMoney).filter(x=>isDescription(x,parser,products));
   if(!candidates.length)return {name:'Unreadable product name - verify original',product:null,suggestions:[]};
   // Wrapped names are joined, but repeated bold title and regular subtitle
   // are not additional product rows. Never auto-assign fuzzy suggestions.
   const combos=[...candidates];
   for(let i=0;i<candidates.length-1;i++){
     const first=norm(candidates[i]),second=norm(candidates[i+1]);
     if(first!==second && !first.startsWith(second) && !second.startsWith(first))combos.push((candidates[i]+' '+candidates[i+1]).slice(0,240));
   }
   let name=candidates[0],product=null;
   for(const candidate of combos){
     const match=parser?.findProduct(candidate,products);
     if(match){name=candidate;product=match;break;}
   }
   // Unmatched OCR names remain unverified; they are never silently mapped.
   if(!product)name=candidates.slice().sort((a,b)=>b.length-a.length)[0];
   return {name,product,suggestions:product?[]:(parser?.suggestProducts(name,products,5)||[])};
 }
 function rowFrom(descriptionLines,qty,source,products,sourceText){
   const info=selectName(descriptionLines,products);
   return {sourceName:info.name,productId:info.product?String(info.product.id):'',
     qty,unit:'',factor:null,extractedFactor:null,quantityNeedsReview:qty===null,
     productNeedsReview:!info.product,suggestions:info.suggestions,
     sourceReliability:source,sourceText:String(sourceText||descriptionLines.join('\n')).slice(0,600)};
 }
 function finish(rows,source){
   return {rows,unmatched:rows.filter(r=>!r.productId).length,hadTable:true,
     missingQuantities:rows.filter(r=>r.qty===null).length,detectedCount:rows.length,
     mayBeIncomplete:rows.length===0||rows.some(r=>r.qty===null),source,
     note:'Only quantity-anchored invoice rows are drafted. Check the printed line count, names, and quantities before posting.'};
 }
 function parseText(text,products){
   const raw=String(text||'').split(/\r?\n/).map(s=>s.trim()).filter(Boolean).slice(0,1800);
   let start=-1;
   for(let i=0;i<raw.length;i++){
     if(heading.test(raw[i]) && /\b(?:item|teem|tem|description|product)\b/i.test(raw.slice(i,i+3).join(' '))){start=i;break;}
     if(/\b(?:quantity|qty|quantcy|uantcy)\b/i.test(raw[i]) && /\b(?:item|teem|tem)\b/i.test(raw[i])){start=i;break;}
   }
   if(start<0)return null;
   let first=start+1;
   while(first<raw.length && first<start+6 && /^(?:item|options|unit\s*price|amount|price|description)\b/i.test(raw[first]))first++;
   const rows=[];let current=null;
   function push(){if(current){rows.push(rowFrom(current.description,current.qty,'invoice-quantity-text',products,current.lines.join('\n')));current=null;}}
   for(let i=first;i<raw.length&&rows.length<250;i++){
     const line=raw[i];
     if(stop.test(line)){
       push();
       // A second PDF page may have another Quantity-Item header. Continue
       // only from that header, never scan arbitrary totals as product rows.
       const following=raw.findIndex((candidate,j)=>j>i && heading.test(candidate) &&
         /\b(?:item|teem|tem|description|product)\b/i.test(raw.slice(j,j+3).join(' ')));
       if(following<0)break;
       i=following;continue;
     }
     if(heading.test(line)&&/\b(?:item|teem|tem|description|product)\b/i.test(line)){push();continue;}
     const direct=line.match(/^([1-9][\d,]{0,11})\s+(.+)$/);
     const onlyQty=/^([1-9][\d,]{0,11})$/.exec(line);
     let quantity=null,desc='';
     if(direct && positive(direct[1]) && isDescription(direct[2],root.RS8ReceiptParser,products)){
       quantity=positive(direct[1]);desc=stripMoney(direct[2]);
     }else if(onlyQty && positive(onlyQty[1])){
       const next=raw[i+1]||'';
       if(isDescription(next,root.RS8ReceiptParser,products) && !/^\d/.test(next)){
         quantity=positive(onlyQty[1]);desc=stripMoney(next);i++;
       }
     }
     if(quantity!==null){push();current={qty:quantity,description:[desc],lines:[line, ...(onlyQty?[desc]:[])]};continue;}
     if(current){
       // Subtitle, wrapped model, or OCR noise belongs to the current row.
       // A text line without its own Quantity cell never becomes a new SKU.
       current.lines.push(line);
       if(isDescription(line,root.RS8ReceiptParser,products))current.description.push(stripMoney(line));
     }
   }
   push();
   return rows.length?finish(rows,'invoice-quantity-text'):null;
 }
 function wordList(input){
   // Use raw OCR words: the independent counter omits confidence-zero words,
   // but those words still mark unreadable physical rows to be reviewed.
   const parsed=Array.isArray(input)?input:(root.RS8ReceiptSpatial?.wordsFromResult(input)||input?.words||[]);
   return parsed.map(w=>{
     const b=w.bbox||w.box||{},x0=Number(b.x0??b.left??w.left??w.x0),
       y0=Number(b.y0??b.top??w.top??w.y0);
     const x1=Number(b.x1??w.x1??(x0+Number(b.width??w.width))),
       y1=Number(b.y1??w.y1??(y0+Number(b.height??w.height)));
     return {text:String(w.text||w.word||'').trim(),x0,x1,y0,y1,x:(x0+x1)/2,y:(y0+y1)/2,
       confidence:Number(w.confidence??w.conf??100)};
   }).filter(w=>w.text&&[w.x0,w.y0,w.x1,w.y1].every(Number.isFinite)&&w.x1>w.x0&&w.y1>w.y0&&w.confidence>=0);
 }
 function parseWords(input,products){
   const words=wordList(input);if(words.length<12)return null;
   const hs=words.map(w=>w.y1-w.y0).sort((a,b)=>a-b);let h=hs[Math.floor(hs.length/2)]||12;
   const qtyHeaders=words.filter(w=>heading.test(norm(w.text)));
   const itemHeaders=words.filter(w=>tableItem.test(norm(w.text)));
   let header=null,item=null;
   for(const q of qtyHeaders){
     const match=itemHeaders.filter(w=>w.x>q.x && Math.abs(w.y-q.y)<Math.max(22,h*2)).sort((a,b)=>Math.abs(a.y-q.y)-Math.abs(b.y-q.y))[0];
     if(match){header=q;item=match;break;}
   }
   if(!header||!item)return null;
   // OCR bounding boxes on soft-copy screenshots can be unusually tall.
   // Calibrate to actual table-heading glyph height, not page-wide median.
   h=Math.min(h,Math.max(10,Math.max(header.y1-header.y0,item.y1-item.y0)*1.8));
   const rightHeader=words.filter(w=>w.y>header.y-Math.max(16,h*1.3)&&w.y<header.y+Math.max(16,h*1.3)&&w.x>item.x+25&&
     /^(?:options|unit|price|amount|rate)$/i.test(norm(w.text))).sort((a,b)=>a.x-b.x)[0];
   const itemRight=rightHeader?rightHeader.x0-Math.max(4,h*.4):item.x0+Math.max(240,h*25);
   const footer=words.filter(w=>w.y>header.y+h*1.5&&/^(?:subtotal|sub-total|total|tax)$/i.test(norm(w.text)));
   const endY=footer.length?Math.min(...footer.map(w=>w.y)):Infinity;
   const qtyLeft=Math.max(0,header.x0-Math.max(16,h*1.4));
   const qtyRight=(header.x1+item.x0)/2;
   // OCR can read '20' as '20st', or a gift quantity '6' as '(c)'.
   // These still mark a physical row but the number stays NULL for review.
   const possibleQuantity=w=>positive(w.text)!==null||/^[1-9]\d{0,6}[a-z]{1,3}$/i.test(w.text)||/^[\u00a9\u00ae@?]$/.test(w.text);
   const qtyWords=words.filter(w=>w.y>header.y+h*.75 && w.y<endY && w.x>=qtyLeft && w.x<qtyRight &&
     possibleQuantity(w)).sort((a,b)=>a.y-b.y||a.x-b.x);
   const anchors=[];
   for(const w of qtyWords){
     const existing=anchors.find(a=>Math.abs(a.y-w.y)<=Math.max(8,h*.65));
     if(existing)existing.words.push(w);else anchors.push({y:w.y,words:[w]});
   }
   if(!anchors.length||anchors.length>250)return null;
   const itemLeft=Math.max(qtyRight-22,header.x1-Math.max(8,h*.8));
   const quantityCells=new Set(qtyWords.map(w=>`${w.x0}/${w.y0}/${w.text}`));
   const descriptionWords=words.filter(w=>w.y>header.y+h*.65 && w.y<endY && w.x>=itemLeft && w.x<itemRight && /[a-z]/i.test(w.text) &&
     !quantityCells.has(`${w.x0}/${w.y0}/${w.text}`));
   const rows=[];
   for(let i=0;i<anchors.length;i++){
     const anchor=anchors[i],next=anchors[i+1];
     // The bold title can sit above the Quantity baseline; the subtitle may
     // span another OCR line. Split between the NEXT quantity anchors only.
     const margin=Math.max(13,h*1.30);
     const bottom=next?next.y-margin:endY;
     const part=descriptionWords.filter(w=>w.y>=anchor.y-margin&&w.y<bottom);
     const grouped=[];
     for(const w of part.sort((a,b)=>a.y-b.y||a.x-b.x)){
       let line=grouped.find(l=>Math.abs(l.y-w.y)<Math.max(7,h*.62));
       if(!line){line={y:w.y,items:[]};grouped.push(line);}line.items.push(w);
     }
     const desc=grouped.sort((a,b)=>a.y-b.y).map(g=>g.items.sort((a,b)=>a.x-b.x).map(w=>w.text).join(' '));
     const numeric=new Set(anchor.words.filter(w=>w.confidence>=40).map(w=>positive(w.text)));
     const qty=numeric.size===1?[...numeric][0]:null;
     if(!desc.length && qty===null)continue; // Unrelated glyph, no product-cell evidence.
     rows.push(rowFrom(desc,qty,'invoice-quantity-column',products,
       `QUANTITY: ${qty===null?'[ambiguous]':qty}\nITEM:\n${desc.join('\n')}`));
   }
   return finish(rows,'invoice-quantity-column');
 }
 root.RS8ReceiptInvoice={parseText,parseWords,selectName};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptInvoice;
})(typeof window!=='undefined'?window:globalThis);
