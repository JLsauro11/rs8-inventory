'use strict';
/* v6.17: photo-resilient, conservative, table-aware OCR review. Never post inventory or auto-accept
 * a fuzzy product match. Shipping quantities must be identified, not guessed.
 */
(function(root){
 const norm=value=>String(value||'').normalize('NFKC').toLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim().replace(/\s+/g,' ');
 const count=value=>{const n=String(value||'').replace(/,/g,'').trim();return /^[1-9]\d{0,8}$/.test(n)?Number(n):null;};
 const canonical=value=>norm(String(value||'').replace(/\bsynt\.?\b/gi,'synthetic').replace(/\bperf\.?\b/gi,'performance').replace(/\blitres?\b|\bliters?\b|\bltrs?\b/gi,'l').replace(/\b(\d+)\s+l\b/gi,'$1l').replace(/\b(\d+)\s+ml\b/gi,'$1ml').replace(/\bx\s*(\d+)\s*'?s\b/gi,'x$1').replace(/\bcvt\b/gi,'cvt'));
 const informative=value=>canonical(value).split(' ').filter(t=>t && !['rs8','redspeed','the','of','and','for','with','new','pcs','piece'].includes(t));
 const unique=arr=>[...new Set(arr)];
 function grams(value){const s=' '+canonical(value).replace(/\s/g,'')+' ';const g=new Set();for(let i=0;i<s.length-1;i++)g.add(s.slice(i,i+2));return g;}
 function similarity(a,b){
   const left=informative(a),right=informative(b);if(!left.length||!right.length)return 0;
   const aa=new Set(left),bb=new Set(right);
   const intersect=unique(left).reduce((total,token)=>total+(bb.has(token)?(/\d/.test(token)?2:1):0),0);
   const union=unique([...left,...right]).reduce((total,token)=>total+(/\d/.test(token)?2:1),0);
   const tokenScore=union?intersect/union:0;
   const ga=grams(a),gb=grams(b),common=[...ga].filter(g=>gb.has(g)).length;
   const charScore=(ga.size+gb.size)?2*common/(ga.size+gb.size):0;
   let score=tokenScore*.66+charScore*.34;
   const units=arr=>unique(canonical(arr).match(/\b\d+(?:ml|l)\b/g)||[]);
   const u1=units(a),u2=units(b);
   if(u1.length&&u2.length&&!u1.some(x=>u2.includes(x)))score=Math.min(score,.43);
   const grade=arr=>unique((String(arr).toLowerCase().match(/\b\d{1,2}w[-\s]?\d{2}\b/g)||[]).map(x=>x.replace(/[^0-9w]/g,'')));
   const g1=grade(a),g2=grade(b);
   if(g1.length&&g2.length&&!g1.some(x=>g2.includes(x)))score=Math.min(score,.44);
   return Math.max(0,Math.min(1,score));
 }
 function suggestProducts(value,products,limit=3){
   const query=String(value||'').trim();if(query.length<5)return [];
   return products.filter(p=>p?.id&&p?.name).map(p=>({id:String(p.id),name:p.name,score:similarity(query,p.name)}))
     .filter(p=>p.score>=.43).sort((a,b)=>b.score-a.score||a.name.localeCompare(b.name)).slice(0,Math.max(1,Math.min(5,limit)))
     .map(p=>({...p,score:Math.round(p.score*100)}));
 }
 function findProduct(value,products){
   const phrase=canonical(value);
   return [...products].filter(p=>p?.id&&p?.name).sort((a,b)=>canonical(b.name).length-canonical(a.name).length)
     .find(p=>{const key=canonical(p.name);return key.length>=9 && (' '+phrase+' ').includes(' '+key+' ');})||null;
 }
 const exclude=/^(?:packing\s+slip|sales\s+invoice|prepared\s+by|ship\s+to|bill\s+to|redspeed\s+motorworx|santiago\s+ecommerce|santiago\s+e-commerce|terms\b|shipping\s+method|ordered\b|shipped\b|quantity\b|units\b|date\b|phone\b|total\b|tax\b|amount\b|po\s*#|partner\b|payment\b|unit\s+price|reference\b|subtotal\b|thank\s+you|signature\b|page\s+\d|item\s+ordered|item\s+description|\d+\s+of\s+\d+)\b/i;
 const cellOnly=/^(?:\s*(?:ordered|shipped|units|qty|quantity)\s*[:#]?\s*)?(?:[\d,|:\s]+|(?:bx|box|pcs|pieces?|ea)\s*(?:\(\s*\d+\s*\))?)+$/i;
 function candidate(s,tableMode=false){
   const v=String(s||'').trim();if(!v||exclude.test(v)||v.length<7||v.length>280||cellOnly.test(v))return false;
   const tokens=norm(v).split(' ').filter(Boolean),letters=tokens.filter(t=>/\p{L}/u.test(t)).length;
   if(tokens.length<2||letters<2)return false;
   if(tokens.length<4&&!tableMode)return false;
   if(/^\d[\d,]*\s*(?:bx\s*\(\s*\d+\s*\)|pcs|pieces)(?:\s+[\d,]+)?$/i.test(v))return false;
   if(/^[\d\s.,()#\-]+$/.test(v))return false;
   return tableMode||/\d|\b(?:oil|synthetic|scooter|spray|cleaner|degreaser|coolant|tire|filter|engine|helmet|shirt|product|item|fluid)\b/i.test(v);
 }
 function rowUnits(text){
   const m=String(text).match(/\b(?:bx|box(?:es)?)\s*(?:\(\s*|of\s+)([1-9]\d{0,4})\s*\)?/i);
   if(m)return {unit:'box',factor:count(m[1])};
   return /\b(?:pcs?|pieces?|ea|each)\b/i.test(text)?{unit:'pcs',factor:1}:{unit:'',factor:null};
 }
 function shippedCount(raw,type,units,productName){
   const text=String(raw||'');
   if(type==='packing_slip'){
     // Strongest evidence: a labeled SHIPPED number, even if ORDERED differs.
     const explicit=[...text.matchAll(/\bshipped\s*[:#\-|]?\s*([1-9][\d,]*)\b/gi)];
     if(explicit.length===1)return count(explicit[0][1]);
     if(explicit.length>1 && unique(explicit.map(m=>m[1])).length===1)return count(explicit[0][1]);
     if(explicit.length>1)return null;
     // The printed packing slip uses Item | Ordered | Units | Shipped.
     // Only trust a trailing quantity if we can locate a Unit cell and both
     // an Ordered number BEFORE and a Shipped number AFTER that unit cell.
     const unitPattern=/(?:\b(?:bx|box(?:es)?)\s*(?:\(\s*[1-9]\d{0,4}\s*\)|of\s+[1-9]\d{0,4})|\b(?:pcs?|pieces?|ea|each)\b)/gi;
     const hits=[...text.matchAll(unitPattern)];
     const candidates=[];
     for(const hit of hits){
       const before=text.slice(0,hit.index),after=text.slice(hit.index+hit[0].length);
       // Digits belonging to item descriptions do not count as Ordered:
       // accept a standalone numeric cell separated by whitespace from unit.
       const ordered=before.match(/(?:^|[\s|])([1-9][\d,]*)\s*$/);
       const shipped=after.match(/^\s*(?:[|:]\s*)?([1-9][\d,]*)(?![\w])/);
       if(ordered&&shipped)candidates.push({ordered:count(ordered[1]),shipped:count(shipped[1])});
     }
     if(candidates.length===1)return candidates[0].shipped;
     if(candidates.length>1 && unique(candidates.map(c=>c.shipped)).length===1)return candidates[0].shipped;
     return null; // Never fall back to Ordered, document name digits or prior row.
   }
   const explicit=text.match(/\b(?:invoice\s+)?(?:qty|quantity)\s*[:#]?\s*([1-9][\d,]*)\b/i);
   if(explicit)return count(explicit[1]);
   const name=canonical(productName),whole=canonical(text),idx=name?whole.indexOf(name):-1;
   if(idx>=0){const before=whole.slice(0,idx),m=before.match(/\b([1-9][\d,]*)\s*$/);if(m)return count(m[1]);}
   const leading=text.match(/^\s*([1-9][\d,]*)\s+[A-Za-z]/);return leading?count(leading[1]):null;
 }
 function getRowsLegacy(text,products,type){
   const src=String(text||'').split(/\r?\n/).map(s=>s.trim()).filter(Boolean).slice(0,1800);
   let start=src.findIndex(v=>/\bitem\b/i.test(v)&&/\b(?:ordered|shipped|quantity|description)\b/i.test(v));
   if(start<0){
     // OCR sometimes places column titles on separate lines instead of one.
     for(let i=0;i<Math.min(src.length,150);i++){
       if(!/^item(?:s| description)?\b/i.test(src[i]))continue;
       const next=src.slice(i,i+5),heading=next.join(' ').toLowerCase();
       if(/\bordered\b/.test(heading)&&/\bshipped\b/.test(heading)){
         start=i+next.findIndex(line=>/\bshipped\b/i.test(line));break;
       }
       if(/\bquantity\b/.test(heading)&&/\bitem\b/.test(heading)){
         start=i+next.findIndex(line=>/\bquantity\b/i.test(line));break;
       }
     }
   }
   const firstKnown=src.findIndex((v,i)=>findProduct(src.slice(i,i+3).join(' '),products)!==null);
   const lines=src.slice(start>=0?start+1:Math.max(0,firstKnown-1));
   const chunks=[];let current=null;
   function push(){if(current){chunks.push(current);current=null;}}
   for(let i=0;i<lines.length&&chunks.length<250;i++){
     const line=lines[i];
     if(start>=0 && /^(?:subtotal\b|total\b|prepared\s+by\b|signed\s+by\b|\d+\s+of\s+\d+\b)/i.test(line))break;
     if(!candidate(line,start>=0)){
       if(current)current.meta.push(line);
       continue;
     }
     const window=lines.slice(i,i+3).join(' '),lookahead=findProduct(window,products),direct=findProduct(line,products);
     const currentMatch=lookahead && !direct && canonical(lookahead.name).startsWith(canonical(line).split(' ').slice(0,4).join(' '));
     const match=direct|| (currentMatch?lookahead:null);
     if(match){
       // A repeated printed name is often a subtitle: merge it if the current
       // item has no additional Shipped cell yet, not if both are real rows.
       if(current&&current.productId===String(match.id)){
         const existing=current.meta.join(' '),existingQty=shippedCount(existing,type,rowUnits(existing),current.sourceName);
         const nextQty=shippedCount(line,type,rowUnits(line),match.name);
         if(nextQty===null && existingQty!==null){current.meta.push(line);continue;}
       }
       push();current={sourceName:match.name,productId:String(match.id),meta:[line],key:'p:'+match.id};
       continue;
     }
     const reduced=line.replace(/\s+[\d,]+\s+(?:bx|box)\s*\(\s*\d+\s*\)(?:\s+[\d,]+)?\s*$/i,'').replace(/^\s*\d{1,7}\s+(?=[A-Za-z])/,'').trim();
     // Keep unknown lines, including short product names. Do not silently skip.
     if(current&&!current.productId && shippedCount(current.meta.join(' '),type,rowUnits(current.meta.join(' ')),current.sourceName)===null &&
        !/\b(?:bx|box|pcs?)\b/i.test(line) && (norm(line).split(' ').length<=3) && !/^\b(?:rs8|ultra|redspeed)\b/i.test(line)){
       current.sourceName=(current.sourceName+' '+reduced).slice(0,240);current.meta.push(line);continue;
     }
     if(current && (canonical(current.sourceName).includes(canonical(reduced))||canonical(reduced).includes(canonical(current.sourceName)))){
       current.meta.push(line);continue;
     }
     push();current={sourceName:reduced||line,productId:'',meta:[line],key:'u:'+canonical(reduced||line)};
   }
   push();
   const merged=[];const byKey=new Map();
   for(const chunk of chunks){
     const prev=byKey.get(chunk.key);
     if(!prev){byKey.set(chunk.key,chunk);merged.push(chunk);continue;}
     const a=prev.meta.join(' '),b=chunk.meta.join(' ');
     const aq=shippedCount(a,type,rowUnits(a),prev.sourceName),bq=shippedCount(b,type,rowUnits(b),chunk.sourceName);
     if(aq!==null&&bq!==null){merged.push(chunk);byKey.set(chunk.key,chunk);continue;}
     prev.meta.push(...chunk.meta);
   }
   const rows=merged.slice(0,250).map(chunk=>{
     const joined=chunk.meta.join(' '),unit=rowUnits(joined),qty=shippedCount(joined,type,unit,chunk.sourceName);
     return {productId:chunk.productId,sourceName:chunk.sourceName,qty,unit:unit.unit,factor:unit.factor,extractedFactor:unit.factor,
       suggestions:chunk.productId?[]:suggestProducts(chunk.sourceName,products),quantityNeedsReview:qty===null,sourceText:joined.slice(0,600)};
   });
   return {rows,unmatched:rows.filter(r=>!r.productId).length,hadTable:start>=0,
     missingQuantities:rows.filter(r=>r.qty===null).length,detectedCount:rows.length,
     mayBeIncomplete:!rows.length||start<0||rows.some(r=>r.qty===null),
     note:'OCR cannot prove a row was not missed. Compare the detected count with the original document before applying.'};
 }

 // The OCR often prints each product TWICE (bold title + subtitle) while the
 // quantities appear only on the first line. A product row is anchored to its
 // ordered/unit/SHIPPED cells, NOT to how many product-name lines OCR returned.
 // Do not infer a Shipped value from Ordered or from a suspected 50/"so" typo.
 function explicitPackingHeader(line){return /\bordered\b/i.test(line)&&/\bshipped\b/i.test(line);}
 function tryCellRow(text){
   const raw=String(text||'').trim();
   const units=/\b(?:bx|box(?:es)?|pcs?|pieces?|ea|each)\b\s*(?:\(\s*([\dOoIlLaA]{1,5})\s*\)?|of\s+([1-9]\d{0,4})|([\dOoIlLaA]{1,5})\))?/gi;
   for(const m of raw.matchAll(units)){
     const before=raw.slice(0,m.index),after=raw.slice(m.index+m[0].length);
     const ordered=before.match(/(?:^|[\s|:])([1-9][\d,]*|[sS][oO])\s*$/);
     if(!ordered)continue;
     const shipped=after.match(/^\s*(?:[|:]\s*)?(?:shipped\s*[:#-]?\s*)?([1-9][\d,]*|[sS][oO])\s*$/i);
     const unitName=/^\s*(?:bx|box)/i.test(m[0])?'box':'pcs';
     const factorSource=m[1]||m[2]||m[3]||'';
     const factor=unitName==='pcs'?1:count(factorSource);
     const prefix=before.slice(0,ordered.index).replace(/\b(?:ordered|qty|quantity)\s*[:#-]?\s*$/i,'').trim();
     // A real Item + Ordered + Units row must stay visible when Shipped OCR
     // is unreadable. Quantity remains NULL: never substitute Ordered.
     const quantity=shipped?count(shipped[1]):null;
     return {prefix,ordered:count(ordered[1]),qty:quantity,unit:unitName,
       factor,ambiguousShipped:quantity===null,sourceText:raw};
   }
   return null;
 }
 function assembleCellLines(source){
   const results=[];
   for(let i=0;i<source.length;i++){
     // Distinct OCR blocks for numeric columns, e.g. name\n100\nbx (12)\n90.
     if(i+2<source.length && /^(?:[1-9][\d,]*|[sS][oO])$/.test(source[i])&&
       /^(?:bx|box(?:es)?|pcs?|pieces?|ea|each)\b/i.test(source[i+1])&&
       /^(?:[1-9][\d,]*|[sS][oO])$/.test(source[i+2])){
       results.push(source[i]+' '+source[i+1]+' '+source[i+2]);i+=2;continue;
     }
     results.push(source[i]);
   }
   return results;
 }
 function choosePackingMatch(block,products){
   let evidence=block.description+' '+block.meta.join(' ');
   evidence=evidence.replace(/\b(\d{2,4})m[!I](?=\W|$)/gi,'$1ml');
   // In some low-resolution slips OCR reads "1 Liter" as just "1" immediately
   // before the Ordered cell. Keep this as REVIEW evidence, never as stock data.
   if(/\b\d{1,2}w[-\s]?\d{2}\s+1\s*$/i.test(block.description) && !/\b\d{2,4}ml\b/i.test(evidence))evidence+=' 1 liter';
   const list=suggestProducts(evidence,products,5);
   const direct=findProduct(evidence,products);
   if(direct)return {product:direct,suggestions:list,ambiguous:false};
   if(!list.length)return {product:null,suggestions:[],ambiguous:true};
   const top=list[0],next=list[1];
   const product=products.find(p=>String(p.id)===top.id);
   const topSize=canonical(product?.name||'').match(/\b\d+(?:ml|l)\b/g)||[];
   const recognizedSizes=canonical(evidence).match(/\b\d+(?:ml|l)\b/g)||[];
   const conflicting=!!(recognizedSizes.length && topSize.length && !topSize.some(size=>recognizedSizes.includes(size)));
   // Fuzzy matches are recommendations ONLY. Never assign a Master Product ID
   // from OCR similarity without the operator explicitly choosing the item.
   // This prevents a visually similar 800ml SKU being mistaken for 1 Liter.
   return {product:null,suggestions:conflicting?[]:list,ambiguous:true};
 }
 /** Explicit Shipped-first text layout. Only an actual number followed
  * by its unit is a valid numeric cell. Never read RPM/model digits as qty.
  */
 function parseShippedFirstText(text,products){
   const raw=String(text||'').split(/\r?\n/).map(s=>s.trim()).filter(Boolean);
   let start=-1;
   for(let i=0;i<raw.length;i++){
     if(/^item(?:s| description)?\b/i.test(raw[i])){
       for(let n=1;n<=3&&i+n<=raw.length;n++){
         if(/^item(?:s| description)?\s+shipped\s+(?:units?|unis|unts)$/i.test(raw.slice(i,i+n).join(' '))){start=i+n;break;}
       }
     }
     if(start>=0)break;
   }
   if(start<0)return null;
   const rows=[];
   const suffix=/^(.+?)\s+([1-9][\d,]*|[sSoO?]+)\s+(pc|pcs|pieces?|ea|each|bx|box(?:es)?)(?:\s*\(\s*([1-9]\d{0,4})\s*\))?$/i;
   for(let i=start;i<raw.length;i++){
     const line=raw[i];
     if(/^(?:\d+\s+of\s+\d+|subtotal|total\b|signature|prepared\s+by|received\s+by)/i.test(line))break;
     const m=line.match(suffix);
     if(!m||!candidate(m[1],true))continue;
     const sourceName=m[1].trim();
     const match=products.filter(p=>p?.id&&p?.name&&norm(p.name)===norm(sourceName));
     const product=match.length===1?match[0]:null;
     const unit=/^(?:bx|box)/i.test(m[3])?'box':'pcs',factor=unit==='pcs'?1:count(m[4]);
     const qty=/^(?:[1-9]\d{0,8}|[1-9]\d{0,2}(?:,\d{3}){1,2})$/.test(m[2])?count(m[2]):null;
     rows.push({productId:product?String(product.id):'',sourceName,qty,unit,factor,extractedFactor:factor,
       quantityNeedsReview:qty===null,productNeedsReview:!product,suggestions:product?[]:suggestProducts(sourceName,products,5),sourceText:line,sourceReliability:'text-shipped-first-review'});
   }
   return {rows,unmatched:rows.filter(r=>!r.productId).length,hadTable:true,detectedCount:rows.length,
     missingQuantities:rows.filter(r=>r.qty===null).length,mayBeIncomplete:!rows.length||rows.some(r=>r.qty===null||!r.factor),source:'text-shipped-first'};
 }
 function parsePackingSlip(text,products){
   const shippedFirst=parseShippedFirstText(text,products);
   if(shippedFirst)return shippedFirst;
   const raw=String(text||'').split(/\r?\n/).map(s=>s.trim()).filter(Boolean).slice(0,1800);
   let start=raw.findIndex(explicitPackingHeader);
   if(start<0){
     for(let i=0;i<raw.length-3;i++){
       if(!/^item(?:s| description)?\b/i.test(raw[i])&&!/^['‘’]?\s*item\b/i.test(raw[i]))continue;
       const next=raw.slice(i,i+5),joined=next.join(' ');
       if(/\bordered\b/i.test(joined)&&/\bshipped\b/i.test(joined)){
         start=i+next.findIndex(x=>/\bshipped\b/i.test(x));break;
       }
     }
   }
   const input=assembleCellLines(raw.slice(start>=0?start+1:0));
   const chunks=[];let current=null,anchored=0;
   const hasTable=start>=0;
   function push(){if(current && current.lines.length)chunks.push(current);current=null;}
   for(let i=0;i<input.length;i++){
     const line=input[i];
     if(hasTable && /^(?:\d+\s+of\s+\d+|subtotal|total|signed\s+by|prepared\s+by|jessa\b|je\s+isla\b|signature\b)/i.test(line))break;
     if(hasTable && explicitPackingHeader(line))continue;
     const cells=tryCellRow(line);
     if(cells){
       anchored++;
       if(current && !cells.prefix){
         if(!current.cells){current.cells=cells;current.lines.push(line);continue;}
         // A new row can be printed as: ITEM NAME, then its numeric cells on
         // a later line. The name is currently in the previous row's meta;
         // move the last product-name block to the NEW row, not the old one.
         let tail=-1;
         for(let j=0;j<current.meta.length;j++){
           if(candidate(current.meta[j],true) && current.meta[j].length>=14)tail=j;
         }
         if(tail>=0){
           const moved=current.meta.splice(tail);
           current.lines.splice(current.lines.length-moved.length,moved.length);
           push();current={description:moved[0],meta:moved.slice(1),lines:[...moved,line],cells};continue;
         }
       }
       push();current={description:cells.prefix,meta:[],lines:[line],cells};continue;
     }
     // Avoid turning printed subtitles into extra rows.
     if(!current){
       if(candidate(line,hasTable))current={description:line,meta:[],lines:[line],cells:null};
       continue;
     }
     if(/^(?:signature\b|jessa\b|je\s+isla\b|\d+\s+of\s+\d+)$/i.test(line))break;
     // A very short wrapped word (e.g. "Liter" / "800ml") belongs to the row.
     if(line.length<=4&&!/[0-9]/.test(line)){current.lines.push(line);continue;}
     if(candidate(line,true)||/^\d{2,4}m[l!I](?=\W|$)/i.test(line)||/^lit(?:er|re)s?\b/i.test(line)){
       current.lines.push(line);
       if(line!==current.description)current.meta.push(line);
     }
   }
   push();
   // A Packing Slip product is a distinct physical Item/Ordered/Units/Shipped
   // table row. An unanchored OCR phrase is not proof of a product: signature,
   // handwritten dates, footer and barcode noise otherwise create ghost SKUs.
   // If no table row is readable, return an explicit empty REVIEW result rather
   // than falling back to the free-form parser and manufacturing product cards.
   if(!anchored && !hasTable)return null;
   const rows=[];
   for(const chunk of chunks){
     if(!chunk.cells)continue; // Never make a product from unanchored OCR garbage.
     const m=choosePackingMatch(chunk,products);
     const cell=chunk.cells||{};
     const unit=cell.unit||rowUnits(chunk.lines.join(' ')).unit;
     const factor=cell.factor||null;
     const bestName=m.product?.name||chunk.description||chunk.meta.find(line=>candidate(line,true))||'';
     rows.push({productId:m.product?String(m.product.id):'',sourceName:bestName,
       qty:cell.qty??null,unit,factor,extractedFactor:factor,
       suggestions:m.product?[]:m.suggestions,
       quantityNeedsReview:cell.qty==null,sourceText:chunk.lines.join('\n').slice(0,600),
       productNeedsReview:!m.product,sourceReliability:cell.ambiguousShipped?'uncertain-shipped':'review-required'});
   }
   return {rows,unmatched:rows.filter(r=>!r.productId).length,hadTable:hasTable,
     missingQuantities:rows.filter(r=>r.qty===null).length,detectedCount:rows.length,
     mayBeIncomplete:!rows.length||rows.some(r=>r.qty===null)||!hasTable,
     note:'OCR row anchored to the Shipped cell; verify each printed row, size, and shipment quantity against the source.'};
 }
 function getRows(text,products,type){
   // Sales Invoice: only a distinct printed Quantity cell starts a row.
   // Bold titles and the repeated subtitle are descriptions, not SKUs.
   if(type==='invoice' && root.RS8ReceiptInvoice){
     const anchored=root.RS8ReceiptInvoice.parseText(text,products);
     if(anchored?.rows?.length)return anchored;
   }
   if(type==='packing_slip'){
     const specialized=parsePackingSlip(text,products);
     // Even when OCR damages the heading, do not generate Packing Slip product
     // cards from unrelated free-form text. Without reliable table anchors,
     // require operator review/retake instead of inventing extra SKUs.
     return specialized || {rows:[],unmatched:0,hadTable:false,detectedCount:0,
       missingQuantities:0,mayBeIncomplete:true,
       note:'No reliable Packing Slip Units/Shipped rows found. Check the original or re-scan.'};
   }
   return getRowsLegacy(text,products,type);
 }

 root.RS8ReceiptParser={getRows,findProduct,suggestProducts,shippedCount,rowUnits};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptParser;
})(typeof window!=='undefined'?window:globalThis);
