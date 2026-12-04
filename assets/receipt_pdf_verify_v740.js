'use strict';
/* Digital PDF corroboration only. No AI request, OCR, quantity correction,
 * inventory authorization or replacement of operator verification. */
(function(root){
 const integer=n=>Number.isSafeInteger(n)&&n>0&&n<=999999999;
 const normalize=s=>String(s||'').normalize('NFKC').toLowerCase().replace(/[‐‑‒–—]/g,'-').replace(/\s*([/-])\s*/g,'$1').replace(/\s+/g,' ').trim();
 const unit=s=>/^(?:pc|pcs|piece|pieces|ea|each)$/i.test(s)?'pcs':/^(?:box|boxes|bx)$/i.test(s)?'box':'';
 function signature(row,type,source){
   const name=normalize(source?row.sourceName:row.name);
   if(name.length<3||/^(?:unreadable|unknown)\b/.test(name)||!integer(row.qty))return null;
   if(type==='invoice')return JSON.stringify([name,row.qty]);
   const u=unit(row.unit||''),f=u==='pcs'?1:row.factor;
   if(!u||!integer(f)||f>99999||(!source&&row.unit_needs_review))return null;
   return JSON.stringify([name,row.qty,u,f]);
 }
 function validSourceIdentity(pages,type,reference){
   const refs=new Set();
   for(const [i,p] of pages.entries()){
     if(!p?.digital||!p.cells?.length||!p.words?.length)return false;
     const v=root.RS8ReceiptReference?.extractReference(p.text,type);
     if(v?.ambiguous||(v?.value&&v.value!==reference))return false;
     if(v?.value)refs.add(v.value);
     for(const m of String(p.text||'').matchAll(/^\s*(?:page\s+)?(\d{1,2})\s+of\s+(\d{1,2})\s*$/gim))
       if(Number(m[1])!==i+1||Number(m[2])!==pages.length)return false;
   }
   return refs.size===1&&refs.has(reference);
 }
 function compare(pages,result,products=[]){
   if(!Array.isArray(pages)||!pages.length||pages.length!==result?.page_count||!['packing_slip','invoice'].includes(result.type)
       ||!validSourceIdentity(pages,result.type,result.reference))return null;
   const type=result.type,counts=[],sourceRows=[];
   if(type==='packing_slip'){
     // Reuse actual positioned Shipped/Units rows and the verified header-only
     // continuation rule, rather than the image-OCR row-count heuristic.
     let parsed;
     try{parsed=root.RS8ReceiptSpatial?.parsePdfPages(pages,products,root.RS8ReceiptColumnCount);}catch(_){return null;}
     if(parsed){
       if(parsed.count?.confidence!=='high'||parsed.reviewPages?.length||parsed.pageCounts?.length!==pages.length)return null;
       let offset=0;
       for(const n of parsed.pageCounts){
         if(!Number.isSafeInteger(n)||n<0)return null;
         counts.push(n);sourceRows.push(parsed.parsed.rows.slice(offset,offset+n));offset+=n;
       }
       if(offset!==parsed.parsed.rows.length)return null;
     }else if(pages.length===1){
       const p=pages[0],count=root.RS8ReceiptColumnCount?.detect(p.words,type);
       const old=root.RS8ReceiptParser?.getRows(p.text,products,type);
       if(count?.confidence!=='high'||!old?.rows?.length||old.mayBeIncomplete||old.unmatched||count.count!==old.rows.length)return null;
       counts.push(count.count);sourceRows.push(old.rows);
     }else return null;
   }else{
     for(const p of pages){
       const count=root.RS8ReceiptColumnCount?.detect(p.words,type);
       const parsed=root.RS8ReceiptInvoice?.parseWords(p.words,products,{preserveItemTokens:true,pdfCells:p.cells});
       if(!parsed?.rows?.length){
         if(!count&&p.noImageContent===true&&root.RS8ReceiptInvoice?.isSummaryOnlyPage(p.text)){counts.push(0);sourceRows.push([]);continue;}
         return null;
       }
       if(count?.confidence!=='high'||count.count!==parsed.rows.length||parsed.quantityCellsRecovered||parsed.missingQuantities||parsed.unmatched)return null;
       counts.push(count.count);sourceRows.push(parsed.rows);
     }
   }
   const total=counts.reduce((a,b)=>a+b,0);
   if(total<1||total>250||!Array.isArray(result.rows)||result.rows.length!==result.row_count||!Array.isArray(result.page_counts)||result.page_counts.length!==pages.length)return null;
   const aiByPage=pages.map(()=>[]);
   for(const row of result.rows){
     if(!Number.isSafeInteger(row.page)||row.page<1||row.page>pages.length)return null;
     aiByPage[row.page-1].push(row);
   }
   if(aiByPage.some((rows,i)=>rows.length!==result.page_counts[i]))return null;
   let matches=true;
   for(let i=0;i<pages.length;i++){
     const a=sourceRows[i].map(r=>signature(r,type,true)),b=aiByPage[i].map(r=>signature(r,type,false));
     if(a.length!==counts[i]||a.some(v=>v===null))return null;
     if(a.length!==b.length||b.some(v=>v===null)||JSON.stringify(a.sort())!==JSON.stringify(b.sort()))matches=false;
   }
   return {pageCounts:counts,total,matches};
 }
 root.RS8ReceiptPdfVerify={compare};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptPdfVerify;
})(typeof window!=='undefined'?window:globalThis);
