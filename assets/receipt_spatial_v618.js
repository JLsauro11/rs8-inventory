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
 /** v7.32: Item | Shipped | Units image OCR. Read physical column
  * positions; count the first row as well as all following rows. A missing
  * numeric cell never authorizes guessing from another row or a SKU name.
  */
 function shippedFirstGeometry(input){
   const orig=Array.isArray(input)?input:wordsFromResult(input);
   const words=orig.map(w=>{
     const b=w.bbox||w.box||w;
     const x0=Number(b.x0??b.left),y0=Number(b.y0??b.top);
     const x1=Number(b.x1??(x0+Number(b.width))),y1=Number(b.y1??(y0+Number(b.height)));
     return {t:String(w.text||w.word||'').trim(),x0,x1,y0,y1,x:(x0+x1)/2,y:(y0+y1)/2,confidence:Number(w.confidence??w.conf??100)};
   }).filter(w=>w.t&&[w.x0,w.x1,w.y0,w.y1].every(Number.isFinite)&&w.x1>w.x0&&w.y1>w.y0);
   if(words.length<3)return null;
   const heights=words.map(w=>w.y1-w.y0).sort((a,b)=>a-b),h=heights[Math.floor(heights.length/2)]||10;
   let header=null;
   for(const ship of words.filter(w=>norm(w.t)==='shipped')){
     const near=words.filter(w=>Math.abs(w.y-ship.y)<=Math.max(3,h*.8));
     const unit=near.find(w=>/^(?:units?|unis|unts)$/.test(norm(w.t))&&w.x>ship.x);
     const item=near.find(w=>/^(?:items?|description)$/.test(norm(w.t))&&w.x<ship.x)||
       (input?.rs8PackingContext===true?near.filter(w=>w.x<ship.x-Math.max(h*4,ship.x1-ship.x0)&&/[a-z]/i.test(w.t)).sort((a,b)=>a.x-b.x)[0]:null);
     if(unit&&item&&!near.some(w=>norm(w.t)==='ordered')){
       header={ship,unit,item};break;
     }
   }
   if(!header)return null;
   const {ship,unit,item}=header;
   const split=(ship.x1+unit.x0)/2,shipLeft=ship.x0-Math.max(h*3, (ship.x1-ship.x0)*.65);
   const unitRight=unit.x1+Math.max(h*9,unit.x1-unit.x0);
   const bodyTop=Math.max(ship.y1,unit.y1,Math.min(item.y1,ship.y1+h*.5))+Math.max(1,h*.12);
   return {words,h,ship,unit,item,split,shipLeft,unitRight,bodyTop};
 }
 function shippedFirstOcr(input,products=[]){
   const geometry=shippedFirstGeometry(input);
   if(!geometry)return null;
   const {words,h,ship,unit,item,split,shipLeft,unitRight}=geometry;
   const zone=w=>w.x>=split&&w.x<=unitRight?'unit':w.x>=shipLeft&&w.x<split?'ship':w.x<shipLeft?'item':'other';
   const below=words.filter(w=>w.y>Math.max(ship.y,unit.y,Math.min(item.y,ship.y+h*.4))+Math.max(2,h*.4));
   const foot=below.filter(w=>zone(w)==='item'&&/^(?:subtotal|total|signature|prepared|received)$/i.test(w.t));
   const end=foot.length?Math.min(...foot.map(w=>w.y)):Infinity;
   const table=below.filter(w=>w.y<end);
   const numPattern=/^(?:[1-9]\d{0,8}|[1-9]\d{0,2}(?:,\d{3}){1,2})$/;
   const unitPattern=/^(?:bx|box(?:es)?|pc|pcs|pieces?|ea|each)(?:\s*\(\s*[1-9]\d{0,4}\s*\))?$/i;
   const nums=table.filter(w=>zone(w)==='ship'&&(numPattern.test(w.t)||/^[sSoO0lIi|?]{1,4}$/.test(w.t)));
   // OCR commonly confuses a small printed pc with pe/pec. Treat it as
   // physical row evidence, NOT as a confirmed unit or a new quantity.
   const units=table.filter(w=>zone(w)==='unit'&&(unitPattern.test(w.t)||/^(?:pe|pec|pce|p[ec]s?)$/i.test(w.t)));
   const anchors=[],tol=Math.max(2,h*.65);
   for(const w of [...nums,...units].sort((a,b)=>a.y-b.y||a.x-b.x)){
     let row=anchors.find(a=>Math.abs(a.y-w.y)<=tol);
     if(!row){row={y:w.y,nums:[],units:[],recovered:false};anchors.push(row);}
     (zone(w)==='ship'?row.nums:row.units).push(w);
   }
   const lines=[];
   for(const w of table.filter(w=>zone(w)==='item').sort((a,b)=>a.y-b.y||a.x-b.x)){
     let line=lines.find(l=>Math.abs(l.y-w.y)<=Math.max(2,h*.55));
     if(!line){line={y:w.y,words:[]};lines.push(line);}line.words.push(w);
   }
   for(const l of lines)l.name=l.words.sort((a,b)=>a.x-b.x).map(w=>w.t).join(' ').trim();
   const plausible=s=>s.length>=6&&/[a-z]{2}/i.test(s)&&! /^(?:packing\s+slip|ship\s+(?:to|from)|page\s+\d|\d+\s+of\s+\d+|subtotal|total|signature|prepared\s+by|received\s+by|philippines|(?:rs8|redspeed)\s+moto\s+corp)\b/i.test(s);
   const descriptions=lines.filter(l=>plausible(l.name));
   // Only retain a number/unit without its mate when there is independent
   // description evidence on its physical row. Ignore stray footer digits.
   const nearestName=a=>descriptions.some(l=>Math.abs(l.y-a.y)<=Math.max(4,h*1.35));
   const rows=anchors.filter(a=>(a.nums.length&&a.units.length)||nearestName(a));
   // Two consecutive identical printed description lines are strong evidence
   // of a missing row, even if both right-hand cells vanished in OCR.
   // Add the row with blank quantity/unit; never invent the missing values.
   for(let i=0;i<descriptions.length-1;i++){
     const first=descriptions[i],second=descriptions[i+1],gap=second.y-first.y;
     if(norm(first.name)!==norm(second.name)||gap<h*.65||gap>h*2.8)continue;
     if(!rows.some(a=>Math.abs(a.y-first.y)<=Math.max(4,h*1.15)||Math.abs(a.y-second.y)<=tol))
       rows.push({y:first.y,nums:[],units:[],recovered:true});
     i++;
   }
   rows.sort((a,b)=>a.y-b.y);
   if(!rows.length||rows.length>250)return null;
   const parser=root.RS8ReceiptParser;
   const result=rows.map((a,i)=>{
     const previous=rows[i-1],next=rows[i+1];
     // Use a narrow title band followed by the subtitle, never a preceding
     // row's subtitle or the next row's title.
     const low=Math.max(previous?previous.y+h*.95:-Infinity,a.y-h*.95);
     const high=Math.min(next?next.y-h*.75:Infinity,a.y+h*2.8);
     const names=descriptions.filter(l=>l.y>=low&&l.y<high).map(l=>l.name);
     const keys=[...new Set(names.map(norm))];
     const repeat=names.find((n,k)=>names.slice(k+1).some(m=>norm(m)===norm(n)));
     const exact=products.filter(p=>p?.id&&p?.name&&keys.includes(norm(p.name)));
     let name=repeat||names[0]||'Unreadable product description - verify original';
     let match=null;
     // Match exact unique identity only. A conflicting similar variant is not
     // silently selected; leave its row available for operator review.
     if(exact.length===1&&(!repeat||norm(exact[0].name)===norm(repeat))){name=exact[0].name;match=exact[0];}
     const q=a.nums.length===1&&a.nums[0].confidence>=40&&numPattern.test(a.nums[0].t)?numeric(a.nums[0].t):null;
     const unitText=a.units.length===1?a.units[0].t:'';
     const isBox=/^(?:bx|box)/i.test(unitText),isPcs=/^(?:pc|pcs|pieces?|ea|each)$/i.test(unitText);
     const unitName=isBox?'box':isPcs?'pcs':'';
     const packText=table.filter(w=>zone(w)==='unit'&&Math.abs(w.y-a.y)<=tol).sort((a,b)=>a.x-b.x).map(w=>w.t).join(' ');
     const factorMatch=packText.match(/^(?:bx|box(?:es)?)\s*\(\s*([1-9]\d{0,4})\s*\)$/i);
     const factor=isPcs?1:isBox&&factorMatch?numeric(factorMatch[1]):null;
     return {productId:match?String(match.id):'',sourceName:name,qty:q,unit:unitName,factor,extractedFactor:factor,
       quantityNeedsReview:q===null,unitNeedsReview:!unitName,productNeedsReview:!match,sourceReliability:'ocr-shipped-first-review',
       suggestions:match?[]:(parser?.suggestProducts(name,products,5)||[]),
       sourceText:('ORIGINAL ITEM:\n'+names.join('\n')+'\nSHIPPED: '+(q===null?'[verify original]':q)+'\nUNITS: '+(packText||'[verify original]')).slice(0,600)};
   });
   return {rows:result,unmatched:result.filter(r=>!r.productId).length,hadTable:true,detectedCount:result.length,
     missingQuantities:result.filter(r=>r.qty===null).length,missingUnits:result.filter(r=>!r.unit||!r.factor).length,
     recoveredRows:rows.filter(r=>r.recovered).length,mayBeIncomplete:result.some(r=>r.qty===null||!r.unit||!r.factor),
     source:'ocr-shipped-first',note:'Read Shipped and Units by column; missing cells require verification.'};
 }
 function chooseShippedFirstScan(scans,products){
   const candidates=(scans||[]).map(s=>({name:s.name,parsed:shippedFirstOcr(s.data,products)})).filter(s=>s.parsed?.rows?.length);
   candidates.sort((a,b)=>b.parsed.rows.length-a.parsed.rows.length||
     a.parsed.missingQuantities-b.parsed.missingQuantities||a.parsed.missingUnits-b.parsed.missingUnits||a.parsed.unmatched-b.parsed.unmatched);
   if(!candidates.length)return null;
   const best=candidates[0],rows=best.parsed.rows.map(r=>({...r}));
   // Cross-check matching full row sequences. Conflicting readable quantities
   // are not resolved by OCR score. Missing values may be recovered only from
   // an independently readable cell with the identical complete row sequence.
   for(const candidate of candidates.slice(1)){
     const other=candidate.parsed.rows;
     const key=r=>norm(r.sourceName);
     const same=other.length===rows.length&&rows.every((r,i)=>key(r)===key(other[i]));
     // A shorter reading can be a strict, uniquely identified subsequence
     // of the fuller one (for example, its first item was missed). Never
     // align by index if a row is missing or an SKU is repeated.
     const keys=rows.map(key),otherKeys=other.map(key);
     let indices=same?rows.map((_,i)=>i):otherKeys.map(k=>keys.indexOf(k));
     if(!same&&(other.length>=rows.length||new Set(keys).size!==keys.length||
        new Set(otherKeys).size!==otherKeys.length||indices.some((n,i)=>n<0||(i&&n<=indices[i-1]))||
        other.some(r=>!r.productId)||rows.some(r=>!r.productId)))continue;
     for(let k=0;k<indices.length;k++){
       const r=rows[indices[k]],o=other[k];
       if(r.qty!==null&&o.qty!==null&&r.qty!==o.qty){r.qty=null;r.quantityNeedsReview=true;r.quantityConflict=true;}
       else if(!r.quantityConflict&&r.qty===null&&o.qty!==null){r.qty=o.qty;r.quantityNeedsReview=false;}
       if(r.unit&&o.unit&&r.unit!==o.unit){r.unit='';r.factor=null;r.extractedFactor=null;r.unitConflict=true;}
       else if(!r.unitConflict&&!r.unit&&o.unit){r.unit=o.unit;r.factor=o.factor;r.extractedFactor=o.extractedFactor;}
       if(r.unit==='box'&&o.unit==='box'&&r.factor&&o.factor&&r.factor!==o.factor){r.factor=null;r.extractedFactor=null;r.unitConflict=true;}
       r.unitNeedsReview=!r.unit;
     }
   }
   const missingQuantities=rows.filter(r=>r.qty===null).length,missingUnits=rows.filter(r=>!r.unit||!r.factor).length;
   const parsed={...best.parsed,rows,missingQuantities,missingUnits,mayBeIncomplete:!!(missingQuantities||missingUnits)};
   return {name:best.name,parsed,count:{count:rows.length,type:'packing_slip',basis:'Shipped / Units and repeated Item row evidence',confidence:parsed.mayBeIncomplete?'review':'high'}};
 }
 function parseWords(input,products){
   const shippedFirst=shippedFirstOcr(input,products);
   if(shippedFirst)return shippedFirst;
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

 /** v7.29: digital Packing Slip Item | Shipped | Units variant.
  * Numeric anchors are independent of descriptions. Never use an Ordered cell,
  * a product-name digit or a repeated description as a shipped quantity.
  * Raw PDF.js cells keep separate baselines even when the page visually overlaps.
  */
 function packingPdfHeader(page){
   const words=(page.words||[]).map(w=>({t:norm(w.text),x0:Number(w.bbox?.x0),x1:Number(w.bbox?.x1),y:(Number(w.bbox?.y0)+Number(w.bbox?.y1))/2,h:Number(w.bbox?.y1)-Number(w.bbox?.y0)}))
     .filter(w=>w.t&&[w.x0,w.x1,w.y,w.h].every(Number.isFinite)&&w.h>0&&w.x1>w.x0);
   for(const shipped of words.filter(w=>w.t==='shipped')){
     const near=words.filter(w=>Math.abs(w.y-shipped.y)<=Math.max(3,shipped.h*.6));
     const units=near.find(w=>w.t==='units'),item=near.find(w=>w.t==='item'||w.t==='items');
     if(!units||!item||item.x0>=Math.min(shipped.x0,units.x0))continue;
     const ordered=near.find(w=>w.t==='ordered');
     if(shipped.x0<units.x0&&!ordered)return {kind:'shipped_first',item,shipped,units};
     if(ordered&&ordered.x0<units.x0&&units.x0<shipped.x0)return {kind:'ordered_first',item,shipped,units};
   }
   return null;
 }
 const pdfExact=s=>String(s||'').normalize('NFKC').toLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim().replace(/\s+/g,' ');
 function pdfShippedFirst(page,header,products){
   const parser=root.RS8ReceiptParser;
   if(!parser||!page.digital||!page.cells?.length)return null;
   const {item,shipped,units}=header;
   const body=page.cells.map(c=>({t:String(c.text||'').trim(),x0:Number(c.x0),x1:Number(c.x1),y:Number(c.y),h:Number(c.h)}))
     .filter(c=>c.t&&[c.x0,c.x1,c.y,c.h].every(Number.isFinite)&&c.h>0&&c.x1>c.x0&&c.y>shipped.y+Math.max(4,shipped.h*.55));
   const boundary=(shipped.x1+units.x0)/2;
   const shipLeft=shipped.x0-Math.max(26,shipped.h*4);
   const unitRight=units.x1+Math.max(36,units.h*6);
   const zone=c=>c.x0>=boundary-1&&c.x0<unitRight?'unit':c.x0>=shipLeft&&c.x1<=boundary+1?'ship':c.x1<shipLeft?'name':'other';
   const shipCells=body.filter(c=>zone(c)==='ship'&&/^(?:\d{1,9}|\d{1,3}(?:,\d{3}){1,2})$/.test(c.t));
   const unitCells=body.filter(c=>zone(c)==='unit'&&/^(?:bx|box(?:es)?|pcs?|pieces?|ea|each)(?:\s*\(\s*\d{1,5}\s*\))?$/i.test(c.t));
   const anchors=[];
   const tol=Math.max(1.5,shipped.h*.45);
   for(const cell of [...shipCells,...unitCells].sort((a,b)=>a.y-b.y||a.x0-b.x0)){
     let anchor=anchors.find(a=>Math.abs(a.y-cell.y)<=tol);
     if(!anchor){anchor={y:cell.y,ships:[],units:[]};anchors.push(anchor);}
     (zone(cell)==='ship'?anchor.ships:anchor.units).push(cell);
   }
   if(!anchors.length||anchors.length>250)return null;
   const results=[];
   const ignored=/^(?:packing\s+slip|ship\s+(?:from|to)|prepared\s+by|received\s+by|signature|subtotal|total|phone|date|page\s+\d|philippines\b|(?:rs8|redspeed)\s+moto\s+corp\b|(?:brgy|barangay)\b)/i;
   function nameCandidates(row,next){
     // Use the following subtitle band only up to the midpoint before the next
     // row's title. Do not absorb another product or the page footer.
     const upper=Math.min(next?next.y-Math.max(3,shipped.h*.55):Infinity,row.y+Math.max(19,shipped.h*2.5));
     const region=body.filter(c=>zone(c)==='name'&&c.y>=row.y-Math.max(2,shipped.h*.35)&&c.y<upper);
     const groups=[];
     for(const c of region.sort((a,b)=>a.y-b.y||a.x0-b.x0)){
       let g=groups.find(x=>Math.abs(x.y-c.y)<=.12);
       if(!g){g={y:c.y,cells:[]};groups.push(g);}g.cells.push(c);
     }
     const names=[];
     for(const g of groups){
       const cells=g.cells.sort((a,b)=>a.x0-b.x0);
       // Independently emitted strings that overlap on the same baseline must
       // not be concatenated into a fabricated product description.
       const overlap=cells.some((c,i)=>i>0&&c.x0<cells[i-1].x1-1);
       const texts=overlap?cells.map(c=>c.t):[cells.map(c=>c.t).join(' ')];
       for(const value of texts){
         const name=value.replace(/\s+/g,' ').trim();
         if(name.length>=5&&/[A-Za-z]{2}/.test(name)&&!ignored.test(name)&&!/^\d+\s+of\s+\d+$/i.test(name))names.push(name);
       }
     }
     return names;
   }
   for(let i=0;i<anchors.length;i++){
     const row=anchors[i],names=nameCandidates(row,anchors[i+1]);
     const repeats=names.filter((n,index)=>names.findIndex(x=>pdfExact(x)===pdfExact(n))!==index);
     const exact=names.map(name=>({name,matches:products.filter(p=>p?.id&&p?.name&&pdfExact(p.name)===pdfExact(name))})).filter(x=>x.matches.length===1);
     const repeatedNames=[...new Set(repeats.map(pdfExact))];
     const exactIds=[...new Set(exact.map(x=>String(x.matches[0].id)))];
     let sourceName='',match=null;
     if(repeatedNames.length===1){
       sourceName=repeats[0];
       const matches=products.filter(p=>p?.id&&p?.name&&pdfExact(p.name)===pdfExact(sourceName));
       if(matches.length===1&&exactIds.every(id=>id===String(matches[0].id)))match=matches[0];
     }else if(!repeatedNames.length&&exactIds.length===1){
       sourceName=exact[0].name;match=exact[0].matches[0];
     }else if(names.length===1)sourceName=names[0];
     else sourceName=names.at(-1)||'Unreadable product name — printed row '+(i+1);
     // Even when an exact match was found, a conflicting repeated identity
     // requires the operator to select the product manually.
     if(exactIds.length>1||repeatedNames.length>1)match=null;
     const q= row.ships.length===1?numeric(row.ships[0].t):null;
     const unitText=row.units.length===1?row.units[0].t:'';
     const isBox=/^(?:bx|box)/i.test(unitText);
     const isPcs=/^(?:pcs?|pieces?|ea|each)$/i.test(unitText);
     const factorText=body.filter(c=>zone(c)==='unit'&&Math.abs(c.y-row.y)<=tol).sort((a,b)=>a.x0-b.x0).map(c=>c.t).join(' ');
     const factorMatch=factorText.match(/^(?:bx|box(?:es)?)\s*\(\s*([1-9]\d{0,4})\s*\)$/i);
     const factor=isPcs?1:isBox&&factorMatch?numeric(factorMatch[1]):null;
     const unit=isPcs?'pcs':isBox?'box':'';
     results.push({productId:match?String(match.id):'',sourceName,qty:q,unit,factor,extractedFactor:factor,
       productNeedsReview:!match,quantityNeedsReview:q===null,sourceReliability:'pdf-shipped-first-review',
       suggestions:match?[]:parser.suggestProducts(sourceName,products,5),
       sourceText:('ORIGINAL ITEM:\n'+names.join('\n')+'\nSHIPPED: '+(q===null?'[unreadable — verify original]':q)+'\nUNITS: '+(factorText||'[unreadable]')).slice(0,600)});
   }
   return {rows:results,count:anchors.length,uncertain:results.some(r=>!r.productId||r.qty===null||!r.unit||!r.factor)};
 }
 /** v7.31: recognize an extra header-only continuation without ever
  * treating an unreadable/unknown product page as empty. All non-footer
  * cells must be repeated header cells from an earlier product page.
  * The PDF reader additionally compares the rendered header and empty body.
  */
 function packingHeaderOnlyCandidates(pages){
   if(!Array.isArray(pages)||pages.length<2)return [];
   const headers=pages.map(packingPdfHeader);
   const candidates=[];
   const cells=page=>(page.cells||[]).map(c=>({...c,text:String(c.text||'').normalize('NFKC').trim().replace(/\s+/g,' ')})).filter(c=>c.text);
   const valid=c=>[c.x0,c.x1,c.y,c.h].every(Number.isFinite)&&c.x1>c.x0&&c.h>0;
   const marker=/^(?:page\s+)?(\d{1,2})\s+of\s+(\d{1,2})$/i;
   for(let i=1;i<pages.length;i++){
     const page=pages[i];
     if(!page.digital||headers[i]||headers.slice(i+1).some(Boolean))continue; // trailing repeated headers only
     const ref=root.RS8ReceiptReference?.extractReference(page.text,'packing_slip');
     if(!ref?.value||ref.ambiguous||ref.confidence!=='high'||!/\bpacking\s+slip\b/i.test(page.text||''))continue;
     const all=cells(page);
     if(!all.length||!all.every(valid))continue;
     // PDF.js may split the footer into multiple adjacent text cells.
     const bottom=all.filter(c=>c.y>(page.height||0)*.85);
     if(!Number.isFinite(page.height)||!Number.isFinite(page.width)||page.height<=0||page.width<=0||!bottom.length)continue;
     if(bottom.some(c=>Math.abs(c.y-bottom[0].y)>1))continue;
     const mark=bottom.slice().sort((a,b)=>a.x0-b.x0).map(c=>c.text).join(' ').match(marker);
     if(!mark||Number(mark[1])!==i+1||Number(mark[2])!==pages.length)continue;
     const repeated=all.filter(c=>!bottom.includes(c));
     if(!repeated.length)continue;
     const headerBottom=Math.ceil(Math.max(...repeated.map(c=>c.y+c.h)));
     if(headerBottom>=page.height*.70)continue;
     const footer={x0:Math.floor(Math.min(...bottom.map(c=>c.x0))-3),x1:Math.ceil(Math.max(...bottom.map(c=>c.x1))+3),y0:Math.floor(Math.min(...bottom.map(c=>c.y-c.h))-3),y1:Math.ceil(Math.max(...bottom.map(c=>c.y+c.h*.5))+3)};
     for(let k=0;k<i;k++){
       const source=pages[k],header=headers[k];
       if(!header||!source.digital||source.width!==page.width||source.height!==page.height||headerBottom>=header.item.y-3)continue;
       const sourceRef=root.RS8ReceiptReference?.extractReference(source.text,'packing_slip');
       if(sourceRef?.ambiguous||sourceRef?.value!==ref.value)continue;
       const original=cells(source).filter(c=>valid(c)&&c.y+c.h<=headerBottom+1&&c.y<header.item.y);
       // Match each candidate cell one-to-one. No address, reference,
       // quantity, or other cell may be silently discarded.
       const available=original.slice();
       if(repeated.length!==available.length)continue;
       let ok=true;
       for(const c of repeated){
         const n=available.findIndex(a=>a.text===c.text&&Math.abs(a.x0-c.x0)<=1&&Math.abs(a.x1-c.x1)<=1&&Math.abs(a.y-c.y)<=1&&Math.abs(a.h-c.h)<=1);
         if(n<0){ok=false;break;}available.splice(n,1);
       }
       if(ok){candidates.push({index:i,source:k,headerBottom,footer});break;}
     }
   }
   return candidates;
 }
 function packingHeaderOnlyRaster(source,page,width,height,candidate){
   // Compare the *rendered* repeated header (including its logo); require
   // the rest of the page to be white except its verified page-number box.
   // A raster-only product table must not be skipped.
   if(!source||!page||source.length!==width*height*4||page.length!==source.length||!candidate)return false;
   const {headerBottom,footer}=candidate;
   if(headerBottom<1||headerBottom>=height||footer.y0<headerBottom||footer.y1>height||footer.x0<0||footer.x1>width)return false;
   for(let y=0;y<height;y++)for(let x=0;x<width;x++){
     const at=(y*width+x)*4;
     if(y<headerBottom){
       if(Math.abs(source[at]-page[at])>8||Math.abs(source[at+1]-page[at+1])>8||Math.abs(source[at+2]-page[at+2])>8||page[at+3]!==255)return false;
     }else if(!(x>=footer.x0&&x<footer.x1&&y>=footer.y0&&y<footer.y1)){
       if(page[at]<248||page[at+1]<248||page[at+2]<248||page[at+3]!==255)return false;
     }
   }
   return true;
 }
 function parsePdfPages(pages,products,counter){
   if(!Array.isArray(pages)||!pages.length)return null;
   const headers=pages.map(packingPdfHeader);
   const newLayout=headers.some(h=>h?.kind==='shipped_first')||pages.some(p=>/\bitem\s+shipped\s+units\b/i.test(p.text||''));
   if(!newLayout&&pages.length===1)return null; // unchanged legacy single-page path
   // Check printed page numbers whenever present; do not accept a lone
   // continuation or repeated page as a complete document.
   const seen=new Set();
   for(let i=0;i<pages.length;i++){
     const marks=[...String(pages[i].text||'').matchAll(/^\s*(?:page\s+)?(\d{1,2})\s+of\s+(\d{1,2})\s*$/gim)];
     for(const m of marks){
       if(Number(m[1])!==i+1||Number(m[2])!==pages.length||seen.has(Number(m[1])))throw new Error('Packing Slip page numbers do not match the attached PDF. Upload the complete original in order.');
       seen.add(Number(m[1]));
     }
   }
   const rows=[],countedPages=[],reviewPages=[],pageCounts=[],headerOnlyPages=[];
   const headerOnly=new Set(packingHeaderOnlyCandidates(pages).filter(c=>pages[c.index].headerOnlyVerified===true).map(c=>c.index));
   const references=new Set();
   for(let i=0;i<pages.length;i++){
     const page=pages[i],header=headers[i],pageNumber=i+1;
     const reference=root.RS8ReceiptReference?.extractReference(page.text,'packing_slip');
     if(reference?.ambiguous)throw new Error('Conflicting Packing Slip references on PDF page '+pageNumber+'.');
     if(reference?.value)references.add(reference.value);
     if(references.size>1)throw new Error('Different Packing Slip references found in the PDF. Upload one original document at a time.');
     if(headerOnly.has(i)){
       headerOnlyPages.push(pageNumber);pageCounts.push(0);continue;
     }
     let parsed=null,count=0,uncertain=false;
     if(header?.kind==='shipped_first'){
       const result=pdfShippedFirst(page,header,products);
       if(!result?.rows.length)throw new Error('Packing Slip page '+pageNumber+' has no readable Shipped/Units rows. Use the original digital PDF.');
       parsed=result.rows;count=result.count;uncertain=result.uncertain;
     }else{
       // Existing Ordered | Units | Shipped parser remains intact. Invoke it
       // per page so the printed "1 of N" footer cannot terminate all pages.
       if(newLayout&&header?.kind!=='ordered_first')throw new Error('Packing Slip table could not be identified on PDF page '+pageNumber+'. Verify all pages of the original.');
       const old=root.RS8ReceiptParser?.getRows(page.text,products,'packing_slip');
       if(!old?.rows?.length)throw new Error('No readable Packing Slip rows on PDF page '+pageNumber+'. Verify the complete original.');
       const independent=counter?.detect(page.words||[],'packing_slip');
       parsed=old.rows;count=independent?.count||parsed.length;uncertain=!!old.mayBeIncomplete||!independent||independent.confidence!=='high'||count!==parsed.length||!!old.unmatched;
     }
     rows.push(...parsed);pageCounts.push(count);countedPages.push(pageNumber);
     if(uncertain||!page.digital)reviewPages.push(pageNumber);
   }
   const count=pageCounts.reduce((sum,n)=>sum+n,0);
   if(!count||count>250||rows.length>250)throw new Error('Packing Slip exceeds the supported 250 item-line limit.');
   return {parsed:{rows,unmatched:rows.filter(r=>!r.productId).length,missingQuantities:rows.filter(r=>r.qty===null).length,
       hadTable:true,detectedCount:rows.length,mayBeIncomplete:reviewPages.length>0,source:'packing-pdf-pages'},
     count:{count,type:'packing_slip',basis:'Shipped / Units rows across all PDF pages',confidence:reviewPages.length?'review':'high'},countedPages,reviewPages,pageCounts,headerOnlyPages};
 }

 root.RS8ReceiptSpatial={parseWords,wordsFromResult,parsePdfPages,packingHeaderOnlyCandidates,packingHeaderOnlyRaster,shippedFirstOcr,shippedFirstGeometry,chooseShippedFirstScan};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptSpatial;
})(typeof window!=='undefined'?window:globalThis);
