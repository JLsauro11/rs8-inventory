'use strict';
/** RS8 v6.55. Recognize the two confirmed RS8 Sales Invoice families:
 * INV-RDSPD- and INV-RS8-. Printed Delivery Forms still require INV-RDSPD-.
 * Preserve every printed digit and the complete prefix; never infer another
 * family or invent, pad, or silently change any suffix. Shared by Receiving,
 * Releasing, Upload and Take Photo. Does not post inventory.
 */
(function (root) {
 const INVOICE_PREFIX='INV-RDSPD-'; // The fixed PRINTED DELIVERY FORM prefix.
 const SOFT_INVOICE_PREFIXES=['INV-RDSPD-','INV-RS8-'];
 function isInvoiceReference(value,{printed=false}={}){
   const candidate=clean(value).trim().toUpperCase();
   return (printed?/^INV-RDSPD-[0-9]{4,12}$/:/^INV-(?:RDSPD|RS8)-[0-9]{4,12}$/).test(candidate);
 }
 const clean=value=>String(value||'').replace(/[\u200b\u200e\u200f]/g,' ').replace(/[‐‑‒–—]/g,'-');
 const printedHeading=text=>/\bDELIVERY\s+(?:FORM|RECEIPT)\b/i.test(text);
 function extractReference(text,type){
   const input=clean(text).slice(0,60000);
   const candidates=[];
   function add(value,score,index,source){
     candidates.push({value,score,index:index||0,source});
   }
   if(type==='invoice'){
     const printed=printedHeading(input);
     // Exact observed family + exact digits. NEVER relabel an RS8 Invoice as
     // RDSPD, which would corrupt its reference and duplicate protections.
     for(const match of input.matchAll(/(?:^|[^\w])#?\s*INV\s*[-_ ]\s*(RDSPD|RS8)\s*[-_ ]\s*(\d{4,12})(?![A-Za-z0-9])/gim)){
       add('INV-'+match[1].toUpperCase()+'-'+match[2],110,match.index,'exact_invoice_reference');
     }
     if(printed){
       // Dot-matrix OCR may read INV as INW, INY, IMW or not at all.
       // Once DELIVERY FORM is established, do NOT re-OCR / guess the
       // fixed characters. Read digits only after an RDSPD family anchor.
       for(const match of input.matchAll(/(?:^|[^A-Za-z0-9])#?\s*(?:[I1lL][NM][VYW]\s*[-_ .:]?\s*)?R\s*D\s*S\s*P\s*D\s*[-_ .:]*\s*(\d{4,12})(?![A-Za-z0-9])/gim)){
         // RDSPD also appears inside some unrelated transfer/PO numbers.
         // Require an invoice-style prefix, a printed # marker, or the
         // immediately preceding Delivery Receipt No. header label.
         const nearby=input.slice(Math.max(0,(match.index||0)-150),(match.index||0)+match[0].length);
         const familyEvidence=/#|[I1lL][NM][VYW]/i.test(match[0]) ||
           /\bDELIVERY\s+RECEIPT\s+(?:NO\.?|NUMBER)\b/i.test(nearby);
         if(!familyEvidence)continue;
         add(INVOICE_PREFIX+match[1],85,match.index,'suffix_after_rdspd');
       }
       // Last-resort recovery when the prefix itself is illegible: read a
       // suffix ONLY immediately after the actual DELIVERY RECEIPT NO label.
       // Never take a date, PO, phone, quantity, total, or unrelated number.
       const lines=input.split(/\r?\n/);
       let position=0;
       for(let i=0;i<lines.length;i++){
         const line=lines[i];
         const label=line.match(/\bDELIVERY\s+RECEIPT\s+(?:NO\.?|NUMBER)\b/i);
         if(label){
           const remainder=line.slice((label.index||0)+label[0].length).trim();
           const near=[remainder,lines[i+1]||'',lines[i+2]||''];
           for(let offset=0;offset<near.length;offset++){
             const candidate=near[offset].trim();
             if(!candidate)continue;
             if(/\b(?:DUE\s+DATE|TERMS|TIME|SHIP\s+TO|BILL\s+TO|PHONE|P\.?O\.?)\b/i.test(candidate))break;
             // The suffix may be a standalone #001238 or an OCR-damaged
             // #IN?RD?PD-001238. It must be a complete, isolated token.
             const alone=candidate.match(/^#?\s*(\d{4,12})\s*$/);
             const damaged=candidate.match(/^#\s*([A-Z?][A-Z?._ -]{1,22})[-_ .:]\s*(\d{4,12})\s*$/i);
             if(alone)add(INVOICE_PREFIX+alone[1],68,position,'suffix_under_delivery_receipt_no');
             else if(damaged){
               // An unrelated legible ID such as INV-OTHER-123456 is NOT an
               // RS8 invoice. Only a prefix resembling RDSPD (<=1 OCR
               // character error) may be treated as damaged printed text.
               const compact=damaged[1].replace(/[^A-Z?]/gi,'').toUpperCase();
               const family=compact.slice(-5),expected='RDSPD';
               if(family.length===5 && [...family].filter((ch,k)=>ch!==expected[k]).length<=1)
                 add(INVOICE_PREFIX+damaged[2],68,position,'suffix_under_delivery_receipt_no');
             }
           }
         }
         position+=line.length+1;
       }
     }
     // Printed-form damaged-prefix recovery remains RDSPD-only. Soft-copy
     // INV-RS8 must contain its actual prefix: never guess from digits alone.
     // Other Invoice families remain unsupported.
   }else if(type==='packing_slip'){
     for(const match of input.matchAll(/\bIF\s*[-_]?\s*(\d{4,9})\b/gim)){
       const context=input.slice(Math.max(0,(match.index||0)-180),match.index||0);
       const hasTitle=/packing\s*slip/i.test(context);
       add('IF'+match[1],hasTitle?100:83,match.index,'packing_slip_id');
     }
     for(const match of input.matchAll(/\bpacking\s*slip\s*(?:no\.?|number|ref(?:erence)?|#|:)\s*[:#-]?\s*([A-Z]{1,5}\d{4,12})\b/gim)){
       add(match[1].toUpperCase(),84,match.index,'packing_slip_labeled');
     }
     // Unchanged conservative Packing Slip digit-confusion recovery.
     if(/\bpacking\s*slip\b/i.test(input)||/\bordered\b[^\n]{0,80}\bunits?\b[^\n]{0,80}\bshipped\b/i.test(input)){
       for(const match of input.matchAll(/\b[I1lL][Ff1lI]\s*[-_ ]?\s*([0-9OoIlL]{6,9})\b/gim)){
         const raw=match[1];const actualDigits=(raw.match(/\d/g)||[]).length;
         if(actualDigits<4 || (/^[0-9]+$/.test(raw) && /^IF/i.test(match[0])))continue;
         const digits=raw.toUpperCase().replace(/O/g,'0').replace(/[IL]/g,'1');
         add('IF'+digits,61,match.index,'packing_slip_review');
       }
     }
   }
   candidates.sort((a,b)=>b.score-a.score||a.index-b.index);
   if(!candidates.length)return {value:'',confidence:'none',ambiguous:false};
   const first=candidates[0];
   // An OCR mismatch between two readable numeric suffixes is NOT a choice
   // to make automatically, even when one prefix spelling looks more accurate.
   const conflicting=(type==='invoice')?
     candidates.some(c=>c.value!==first.value):
     candidates.some(c=>c.score===first.score&&c.value!==first.value);
   return {value:conflicting?'':first.value,
     confidence:first.score>=100?'high':'review',ambiguous:conflicting,
     source:first.source,suffix:type==='invoice'&&!conflicting?first.value.replace(/^INV-(?:RDSPD|RS8)-/,''):''};
 }
 function guessDocumentType(text){
   const lead=clean(text).slice(0,1600);
   // Low-bandwidth image sharing often removes the visible Packing Slip
   // heading and reads 'Units' as 'Unis'. The table order + Ship To is an
   // alternative structural signal; it never creates an IF number.
   const sample=clean(text).slice(0,12000);
   const orderedShipped=/\bordered\b[^\n]{0,110}\b(?:units?|unis|unts)\b[^\n]{0,110}\bshipped\b/i.test(sample);
   if(/\bpacking\s*slip\b/i.test(lead)||orderedShipped && /\bship\s*to\b|\bT[O0]\s*[-_]\s*RDSPD\b/i.test(sample))return 'packing_slip';
   if(/\b(?:sales|tax)\s+invoice\b|#?\bINV\s*[-_ ]\s*(?:RDSPD|RS8)\b/i.test(lead))return 'invoice';
   if(printedHeading(lead) && extractReference(text,'invoice').value)return 'invoice';
   return '';
 }
 root.RS8ReceiptReference={extractReference,guessDocumentType,isInvoiceReference,INVOICE_PREFIX,SOFT_INVOICE_PREFIXES};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptReference;
})(typeof window!=='undefined'?window:globalThis);
