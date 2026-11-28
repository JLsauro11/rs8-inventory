'use strict';
/* RS8 6.57 - quantity-cell first Sales Invoice OCR.
 * One visual Quantity cell = one review row. The FIRST product-title line at
 * that cell is the printed bold title; following plain subtitles are NOT SKUs.
 * Rows recovered from a product+amount baseline but with an unreadable
 * Quantity are retained with qty=null, never silently given a guessed value.
 */
(function(root){
 const norm=s=>String(s||'').normalize('NFKC').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim().replace(/\s+/g,' ');
 const positive=s=>{const v=String(s||'').replace(/,/g,'');return /^[1-9]\d{0,8}$/.test(v)?Number(v):null;};
 const stop=/^(?:sub\s*total|tax\s+total|grand\s+total|total\b|balance\b|page\s+\d+|\d+\s+of\s+\d+|signature\b|barcode\b)/i;
 const heading=/^(?:quantity|qty|quantcy|quanty|uantcy|uant(?:ity|ty))\b/i;
 const tableItem=/^(?:item|items|teem|tem|description|product)$/i;
 const junk=/^(?:invoice|invoice\s*#|bill\s*to|ship\s*to|prepared\s*by|sales\s*rep|shipping\s*method|partner|subtotal|total|tax|unit\s*price|amount|options|terms|phone)\b/i;
 const stripMoney=s=>String(s||'').replace(/\s+(?:PHP|PH[Pp]?|P\s*H\s*P|\u20b1)\s*[\d,.]+.*$/i,'').replace(/\s+\d{1,3}(?:,\d{3})*\.\d{2}(?:\s+\d{1,3}(?:,\d{3})*\.\d{2})?\s*$/,'').trim().slice(0,240);
 const parser=()=>root.RS8ReceiptParser;
 function isDescription(s,products){
   const text=stripMoney(s),words=norm(text).split(' ').filter(Boolean);
   if(!text||text.length<7||junk.test(text)||heading.test(text)||/^(?:\d|PHP|PH[Pp])/i.test(text)||words.length<2)return false;
   if(parser()?.findProduct(text,products))return true;
   return words.filter(w=>/[a-z]/.test(w)).length>=2 && !/\b(?:bill|ship|invoice|total|price|amount|sales|reference|quantity)\b/i.test(text);
 }
 function similarPrefix(a,b){
   const x=norm(a).split(' ').filter(Boolean),y=norm(b).split(' ').filter(Boolean);
   if(!x.length||!y.length)return false;
   if(x.slice(0,2).join(' ')===y.slice(0,2).join(' '))return true;
   const overlap=x.filter(t=>t.length>2&&y.includes(t)).length;
   if(overlap>=3 && overlap/Math.max(1,Math.min(x.length,y.length))>=.40)return true;
   const grams=s=>{const clean=norm(s).replace(/\s/g,'');const out=new Set();for(let i=0;i<clean.length-1;i++)out.add(clean.slice(i,i+2));return out;};
   const aSet=grams(a),bSet=grams(b),shared=[...aSet].filter(v=>bSet.has(v)).length;
   return aSet.size&&bSet.size&&2*shared/(aSet.size+bSet.size)>=.64;
 }
 // Call with FIRST printed title line and (only if wrapped) its continuation.
 // Never use the longer, repeated regular-font subtitle in place of the title.
 function selectName(lines,products){
   const usable=lines.map(stripMoney).filter(t=>isDescription(t,products));
   if(!usable.length)return {name:'Unreadable product title - verify original',product:null,suggestions:[]};
   let name=usable[0];
   const matchFirst=parser()?.findProduct(name,products);
   if(!matchFirst && usable.length>1 && !similarPrefix(name,usable[1]))name=(name+' '+usable[1]).slice(0,240);
   const product=parser()?.findProduct(name,products)||null;
   return {name,product,suggestions:product?[]:(parser()?.suggestProducts(name,products,5)||[])};
 }
 function rowFrom(title,qty,source,products,evidence){
   const info=selectName(title,products);
   return {sourceName:info.name,productId:info.product?String(info.product.id):'',
     qty,unit:'',factor:null,extractedFactor:null,quantityNeedsReview:qty===null,
     productNeedsReview:!info.product,suggestions:info.suggestions,
     sourceReliability:source,sourceText:String(evidence||title.join('\n')).slice(0,600)};
 }
 function finish(rows,source,observed,estimated){
   return {rows,unmatched:rows.filter(r=>!r.productId).length,hadTable:true,
     missingQuantities:rows.filter(r=>r.qty===null).length,detectedCount:rows.length,
     quantityCellsObserved:observed??rows.length,quantityCellsRecovered:estimated||0,
     mayBeIncomplete:!rows.length||rows.some(r=>r.qty===null),source,
     note:'Numbered rows follow the Quantity-column baselines. Names use the first bold title; repeated plain-text subtitles are not separate products. Verify every uncertain quantity and SKU.'};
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
   function push(){if(current){rows.push(rowFrom(current.title,current.qty,'invoice-quantity-text',products,current.lines.join('\n')));current=null;}}
   for(let i=first;i<raw.length && rows.length<250;i++){
     const line=raw[i];if(stop.test(line)){push();break;}
     const direct=line.match(/^([1-9][\d,]{0,11}|[1-9]\d{0,7}[a-z]{1,3}|[\u00a9\u00ae@?])\s+(.+)$/i);
     const onlyQty=/^([1-9][\d,]{0,11}|[1-9]\d{0,7}[a-z]{1,3}|[\u00a9\u00ae@?])$/i.exec(line);
     let newCell=false,quantity=null,desc='';
     if(direct && isDescription(direct[2],products)){
       newCell=true;quantity=positive(direct[1]);desc=stripMoney(direct[2]);
     }else if(onlyQty && isDescription(raw[i+1]||'',products)){
       newCell=true;quantity=positive(onlyQty[1]);desc=stripMoney(raw[++i]);
     }
     if(newCell){push();current={qty:quantity,title:[desc],lines:[line,desc]};continue;}
     if(current){
       current.lines.push(line);
       if(current.title.length===1 && isDescription(line,products) && !similarPrefix(current.title[0],line) &&
           !parser()?.findProduct(current.title[0],products))current.title.push(stripMoney(line));
     }
   }
   push();return rows.length?finish(rows,'invoice-quantity-text'):null;
 }
 function wordList(input){
   const raw=Array.isArray(input)?input:(root.RS8ReceiptSpatial?.wordsFromResult(input)||input?.words||[]);
   return raw.map(w=>{
     const b=w.bbox||w.box||{},x0=Number(b.x0??b.left??w.left??w.x0),y0=Number(b.y0??b.top??w.top??w.y0);
     const x1=Number(b.x1??w.x1??(x0+Number(b.width??w.width))),y1=Number(b.y1??w.y1??(y0+Number(b.height??w.height)));
     return {text:String(w.text||w.word||'').trim(),x0,x1,y0,y1,x:(x0+x1)/2,y:(y0+y1)/2,
       confidence:Number(w.confidence??w.conf??100)};
   }).filter(w=>w.text&&[w.x0,w.y0,w.x1,w.y1].every(Number.isFinite)&&w.x1>w.x0&&w.y1>w.y0&&w.confidence>=0);
 }
 function groupLines(words,tolerance){
   const lines=[];
   for(const w of [...words].sort((a,b)=>a.y-b.y||a.x-b.x)){
     let line=lines.find(l=>Math.abs(l.y-w.y)<=tolerance);
     if(!line){line={y:w.y,words:[]};lines.push(line);}line.words.push(w);
   }
   return lines.map(l=>({...l,left:Math.min(...l.words.map(w=>w.x0)),
     text:l.words.sort((a,b)=>a.x-b.x).map(w=>w.text).join(' ')})).sort((a,b)=>a.y-b.y);
 }
 const median=n=>{const s=[...n].sort((a,b)=>a-b);return s[Math.floor(s.length/2)]||0;};
 function parseWords(input,products,settings={}){
   const words=wordList(input);if(words.length<6)return null;
   const h0=median(words.map(w=>w.y1-w.y0))||12;
   const qtyHeaders=words.filter(w=>heading.test(norm(w.text)));
   const itemHeaders=words.filter(w=>tableItem.test(norm(w.text)));
   let header=null,item=null;
   for(const q of qtyHeaders){
     const match=itemHeaders.filter(w=>w.x>q.x && Math.abs(w.y-q.y)<Math.max(22,h0*2))
       .sort((a,b)=>Math.abs(a.y-q.y)-Math.abs(b.y-q.y))[0];
     if(match){header=q;item=match;break;}
   }
   if(!header||!item)return null;
   const h=Math.min(h0,Math.max(10,Math.max(header.y1-header.y0,item.y1-item.y0)*1.8));
   const rightHeader=words.filter(w=>w.y>header.y-Math.max(16,h*1.3)&&w.y<header.y+Math.max(16,h*1.3)&&w.x>item.x+25&&
     /^(?:options|unit|price|amount|rate)$/i.test(norm(w.text))).sort((a,b)=>a.x-b.x)[0];
   const itemRight=rightHeader?rightHeader.x0-Math.max(4,h*.4):item.x0+Math.max(240,h*25);
   const footer=words.filter(w=>w.y>header.y+h*1.5&&/^(?:subtotal|sub-total|total|tax)$/i.test(norm(w.text)));
   const endY=footer.length?Math.min(...footer.map(w=>w.y)):Infinity;
   const qtyLeft=Math.max(0,header.x0-Math.max(16,h*1.4));
   const qtyRight=(header.x1+item.x0)/2;
   const itemLeft=Math.max(qtyRight-22,header.x1-Math.max(8,h*.8));
   const isQuantityGlyph=w=>{
     const s=String(w.text||'').trim();
     return s.length<=8 && (positive(s)!==null || /^[1-9]\d{0,6}[a-z!|]{1,3}$/i.test(s) ||
       /^[\u00a9\u00ae@?sSoOlIi|!()0-9]{1,4}$/.test(s));
   };
   const qtyWords=words.filter(w=>w.y>header.y+h*.75&&w.y<endY&&w.x>=qtyLeft&&w.x<qtyRight&&isQuantityGlyph(w))
     .sort((a,b)=>a.y-b.y||a.x-b.x);
   const anchors=[];
   for(const w of qtyWords){
     const near=anchors.find(a=>Math.abs(a.y-w.y)<=Math.max(8,h*.65));
     if(near)near.words.push(w);else anchors.push({y:w.y,words:[w],inferred:false});
   }
   if(!anchors.length||anchors.length>250)return null;
   const qtySet=new Set(qtyWords.map(w=>`${w.x0}/${w.y0}/${w.text}`));
   const itemWords=words.filter(w=>w.y>header.y+h*.65&&w.y<endY&&w.x>=itemLeft&&w.x<itemRight&&(settings.preserveItemTokens||/[a-z]/i.test(w.text))&&
     !qtySet.has(`${w.x0}/${w.y0}/${w.text}`));
   const titleLines=groupLines(itemWords,Math.max(6,h*.60)).filter(l=>isDescription(l.text,products));
   const moneyWords=words.filter(w=>w.y>header.y+h*.75&&w.y<endY&&w.x>itemRight+Math.max(20,h*1.4)&&
     /(?:php|ph[p]?|\u20b1|\d+[.,]\d{2})/i.test(w.text));
   // A Quantity digit can disappear from OCR. Reconstruct *its review position*
   // ONLY if the bold title and independently printed Amount share a baseline.
   // Never invent the numeric quantity; the recovered row is mandatory review.
   let recovered=0;
   if(anchors.length>=2 && titleLines.length){
     const gaps=anchors.slice(1).map((a,i)=>a.y-anchors[i].y).filter(d=>d>Math.max(13,h*1.5));
     const ordered=gaps.sort((a,b)=>a-b);
     const pitch=ordered.length?ordered[Math.floor((ordered.length-1)/2)]:Math.max(27,h*2.9);
     const guard=Math.max(12,Math.min(pitch*.40,h*1.5));
     const candidates=titleLines.filter(l=>moneyWords.some(w=>Math.abs(w.y-l.y)<=Math.max(10,h*1.05)));
     const maybeInsert=expected=>{
       const eligible=candidates.filter(l=>Math.abs(l.y-expected)<=Math.max(10,pitch*.37) &&
         anchors.every(a=>Math.abs(a.y-l.y)>Math.max(guard,pitch*.42)) &&
         isDescription(l.text,products)).sort((a,b)=>Math.abs(a.y-expected)-Math.abs(b.y-expected));
       if(!eligible.length)return;
       anchors.push({y:eligible[0].y,words:[],inferred:true});recovered++;
     };
     // First, interior, and last missing quantity cells; each requires price
     // baseline evidence and a distinct item title, not the repeated subtitle.
     const initial=[...anchors].sort((a,b)=>a.y-b.y);
     const firstExpected=header.y+Math.max(17,h*1.85);
     if(initial[0].y-firstExpected>pitch*.75)maybeInsert(firstExpected);
     for(let i=0;i<initial.length-1;i++){
       const left=initial[i],right=initial[i+1],gap=right.y-left.y;
       const slots=Math.max(0,Math.min(8,Math.round(gap/pitch)-1));
       if(gap>pitch*1.87)for(let k=1;k<=slots;k++)maybeInsert(left.y+(gap*k)/(slots+1));
     }
     if(Number.isFinite(endY)&&endY-initial[initial.length-1].y>pitch*1.9)
       maybeInsert(initial[initial.length-1].y+pitch);
   }
   anchors.sort((a,b)=>a.y-b.y);
   if(anchors.length>250)return null;
   const rows=[];
   for(let i=0;i<anchors.length;i++){
     const anchor=anchors[i],range=Math.max(11,h*1.15);
     const same=titleLines.filter(l=>Math.abs(l.y-anchor.y)<=range)
       .sort((a,b)=>Math.abs(a.y-anchor.y)-Math.abs(b.y-anchor.y));
     const first=same[0]||null;
     const title=first?[first.text]:[];
     if(first){
       const next=titleLines.find(l=>l.y>first.y+Math.max(5,h*.45) &&
         l.y-first.y<=Math.max(16,h*1.9));
       // Only attach a real wrap, never a normal-font repeat or the following
       // row's bold title. The next line must lie before the next quantity.
       if(next && !similarPrefix(first.text,next.text) &&
         !parser()?.findProduct(first.text,products) &&
         (!anchors[i+1]||next.y<anchors[i+1].y-Math.max(7,h*.6)))title.push(next.text);
     }
     const rawValues=anchor.words.filter(w=>w.confidence>=40).map(w=>positive(w.text)).filter(Number.isInteger);
     const distinct=[...new Set(rawValues)];
     const qty=!anchor.inferred&&distinct.length===1?distinct[0]:null;
     rows.push(rowFrom(title,qty,anchor.inferred?'invoice-quantity-unreadable-cell':'invoice-quantity-column',products,
       `PRINTED QUANTITY ${i+1}: ${qty===null?'[unreadable - enter from original]':qty}\nBOLD ITEM TITLE:\n${title.join('\n')||'[unreadable - verify source]'}`));
   }
   return finish(rows,'invoice-quantity-column',anchors.length-recovered,recovered);
 }
 // A totals-only final page is normal for NetSuite PDFs. Its lack of a
 // Quantity/Item header must not invalidate already extracted product pages.
 // Be conservative: unclassified pages are surfaced for manual review.
 function isSummaryOnlyPage(text){
   const lines=String(text||'').split(/\r?\n/).map(s=>s.trim()).filter(Boolean);
   if(!lines.some(s=>/\b(?:sub\s*total|grand\s+total|tax\s+total|total)\b/i.test(s)))return false;
   return lines.every(s=>/^(?:(?:sub\s*total|grand\s+total|tax\s+total|total|balance\s+due|amount\s+due|discount|shipping|freight)\b[\s\d.,()%+\-\u20b1]*(?:PHP\s*[\d,.]+)?[\s\d.,()%+\-/]*|#?INV-[A-Z0-9-]+|(?:page\s*)?\d+\s+of\s+\d+|\d{1,2}[/-]\d{1,2}[/-]\d{2,4})$/i.test(s));
 }
 function parsePdfPages(pages,products,counter){
   const rows=[],summaryPages=[],reviewPages=[],countedPages=[];
   let count=0,observed=0,recovered=0;
   for(const [i,page] of (pages||[]).entries()){
     const words=page.words||[];
     const independent=counter?.detect(words,'invoice')||null;
     const positioned=parseWords(words,products,{preserveItemTokens:!!page.digital});
     // A page-wise text fallback is safer than reparsing the entire PDF and
     // dropping good spatial rows just because another page has no items.
     const parsed=positioned?.rows?.length?positioned:parseText(page.text,products);
     if(!parsed?.rows?.length){
       if(!independent && isSummaryOnlyPage(page.text)){summaryPages.push(i+1);continue;}
       reviewPages.push(i+1);count+=independent?.count||0;continue;
     }
     rows.push(...parsed.rows);countedPages.push(i+1);
     count+=Math.max(parsed.rows.length,independent?.count||0);
     observed+=parsed.quantityCellsObserved??parsed.rows.length;
     recovered+=parsed.quantityCellsRecovered||0;
     if(!positioned?.rows?.length||parsed.missingQuantities||parsed.unmatched||
        (independent && (independent.count!==parsed.rows.length||independent.confidence!=='high'))||!independent)reviewPages.push(i+1);
   }
   if(!rows.length)return null;
   const parsed=finish(rows,'invoice-quantity-pdf-pages',observed,recovered);
   if(reviewPages.length)parsed.mayBeIncomplete=true;
   return {parsed,count:{count,type:'invoice',basis:'Quantity cells across PDF product pages',
     confidence:reviewPages.length||count!==rows.length?'review':'high'},summaryPages,reviewPages,countedPages};
 }
 // Select the OCR pass with the largest grounded Quantity row count before
 // considering text prettiness. A clean seven-line OCR must not hide an eighth
 // physical Quantity line found by another OCR pass.
 function chooseBestScan(scans,products,counter){
   const candidates=(scans||[]).filter(s=>s?.data).map(sample=>{
     const positioned=parseWords(sample.data,products);
     const textOnly=positioned?.rows?.length?null:parseText(sample.data?.text||'',products);
     const parsed=positioned?.rows?.length?positioned:textOnly;
     const independent=counter?.detect(sample.data,'invoice')||null;
     return {name:sample.name,parsed,independent};
   }).filter(x=>x.parsed?.rows?.length&&x.parsed.rows.length<=250);
   candidates.sort((a,b)=>{
     const score=x=>{
       const rows=x.parsed.rows;
       return [rows.length,x.parsed.quantityCellsObserved??rows.length,
         -(x.parsed.quantityCellsRecovered||0),rows.filter(r=>Number.isInteger(r.qty)&&r.qty>0).length,
         rows.filter(r=>!!r.productId).length];
     };
     const aa=score(a),bb=score(b);
     for(let i=0;i<aa.length;i++)if(aa[i]!==bb[i])return bb[i]-aa[i];
     return 0;
   });
   if(!candidates.length)return null;
   const best=candidates[0],rowCount=best.parsed.rows.length;
   const independentMax=Math.max(0,...candidates.map(x=>x.independent?.count||0));
   const needsReview=!!best.parsed.missingQuantities||!!best.parsed.quantityCellsRecovered||
     (independentMax>0&&independentMax!==rowCount);
   return {name:best.name,parsed:best.parsed,
     count:{count:Math.max(rowCount,independentMax),type:'invoice',
       basis:best.parsed.quantityCellsRecovered?'Quantity cells + Item / Amount row evidence':'Quantity cells',
       confidence:needsReview?'review':'high',quantityRows:rowCount,
       note:'Each physical Quantity row receives one review number. All unreadable values must be checked.'}};
 }
 root.RS8ReceiptInvoice={parseText,parseWords,selectName,chooseBestScan,parsePdfPages,isSummaryOnlyPage};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptInvoice;
})(typeof window!=='undefined'?window:globalThis);
