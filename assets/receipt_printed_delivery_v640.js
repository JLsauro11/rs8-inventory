'use strict';
/* RS8 v6.40: strict printed Delivery Form item extraction.
 * Body text, invoice reference, addresses, money and footer text are never
 * free-form candidates for stock rows. Only explicitly quantity-anchored
 * product rows in a table-focused OCR zone may become review rows.
 * No automatic stock posting, quantity digit correction or fuzzy ID selection.
 */
(function(root){
 const count=s=>/^[1-9][0-9]{0,8}$/.test(String(s||''))?Number(s):null;
 const norm=s=>String(s||'').normalize('NFKC').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim();
 const forbidden=/^(?:DELIVERY|RECEIPT|INVOICE|DUE|TIME|DATE|TERMS|BILL|SHIP|PO|P\.?O\.?|QUANTITY|QTY|ITEM|OPTIONS|UNIT|PRICE|AMOUNT|SUBTOTAL|TOTAL|TAX|PHP|PESO|PREPARED|PARTNER|SHIPPING|SALES|DISCOUNT|PAYMENT|SIGNATURE|REMARKS|NOTES|PRINTED|CHECKED|APPROVED|RECEIVED|WALK|PICK|PAGE|PHONE|CONTACT)\b/i;
 const brand=/^(?:RS[8B]|R[S5][8B]|ULTRA|REDSPEED|NANOMOLY|NANO\s*MOLY)\b/i;
 const stop=/\b(?:SUB\s*TOTAL|GRAND\s*TOTAL|TAX\s*TOTAL|REMARKS|SIGNATURE|PRINTED\s+BY|CHECKED\s+BY|DELIVERED\s+BY)\b/i;
 function cleanDescription(raw){
   let name=String(raw||'').replace(/[“”]/g,'"').replace(/\s+/g,' ').trim();
   // Remove price/amount columns only after the first product word.
   const amount=name.search(/\s+(?:PH[A-Z]{0,5}\s*[,]?[0-9][0-9,.]*|PHP\s*[\d,.]+|₱\s*[\d,.]+|[0-9,]+\.\d{2}\s+PHP)/i);
   if(amount>0)name=name.slice(0,amount).trim();
   name=name.replace(/\s*[|;:,.~—–\-]+\s*$/,'').trim();
   // This is a known printed company brand, not an inferred product SKU.
   name=name.replace(/^RSB\b/i,'Rs8').replace(/^R58\b/i,'Rs8');
   return name.slice(0,240);
 }
 function plausible(name,products,parser,source){
   if(name.length<9||name.length>230||forbidden.test(name)||/\b(?:PHP|₱)\s*[0-9,.]+/i.test(name))return false;
   if(!/[A-Za-z]{2,}/.test(name)||norm(name).split(' ').length<2)return false;
   if(brand.test(name))return true;
   if(parser?.findProduct(name,products))return true;
   // A damaged brand is common on dot-matrix copies (e.g. RS8 -> Ast).
   // The image region is already the printed Quantity–Item table, not a
   // header or an address. Treat a product-like numeric/model phrase as an
   // UNMATCHED row for human review, never as an automatic Product Master ID.
   if(source==='focus' && norm(name).split(' ').length>=3 &&
      (/\b(?:redlak|scooter|synthetic|coolant|cleaner|spray|tire|filter|engine|chain|grease|battery|helmet|shirt|tarp|oil)\b/i.test(name)||/\b(?:v\d+|\d+(?:ml|l|mm|inch)|\d+w[- ]?\d+)\b/i.test(name)))return true;
   return false;
 }
 function parseBand(text,products,parser,source){
   const lines=String(text||'').split(/\r?\n/).map(s=>s.trim()).filter(Boolean).slice(0,800);
   const rows=[];
   const headerIndex=lines.findIndex((line,i)=>/\b(?:QUANTITY|QTY|QUANT\w*)\b/i.test(line) &&
     /\b(?:ITEM|DESCRIPTION|PRODUCT)\b/i.test([line,...lines.slice(i+1,i+3)].join(' ')));
   let begin=headerIndex>=0?headerIndex+1:0;
   for(let i=begin;i<lines.length&&rows.length<250;i++){
     let line=lines[i].replace(/^[\s»>•|]+/,'').trim();
     if(stop.test(line))break;
     // An OCR engine can place the numeric quantity on its own line.
     if(/^[1-9][0-9]{0,8}$/.test(line)&&i+1<lines.length){
       const next=lines[i+1].replace(/^[\s»>•|]+/,'').trim();
       if(plausible(cleanDescription(next),products,parser,source)){line+=' '+next;i++;}
     }
     const m=line.match(/^([1-9][0-9]{0,8})\s+(.+)$/);
     if(!m)continue;
     const qty=count(m[1]),name=cleanDescription(m[2]);
     if(!qty||!plausible(name,products,parser,source))continue;
     // Do not merge two identical quantity-anchored rows: the printed form
     // might genuinely list the same SKU twice. Subtitle text has no leading
     // quantity, so it is naturally excluded without suppressing real rows.
     const match=parser?.findProduct(name,products);
     rows.push({sourceName:name,qty,productId:match?String(match.id):'',
       suggestions:match?[]:(parser?.suggestProducts(name,products,5)||[]),
       unit:'',factor:null,extractedFactor:null,quantityNeedsReview:false,
       productNeedsReview:!match,sourceReliability:'printed-table-'+source,
       sourceText:line.slice(0,600)});
   }
   return {rows,hasHeader:headerIndex>=0};
 }
 function roughlySame(a,b){
   if(a.productId&&b.productId)return a.productId===b.productId;
   const aa=new Set(norm(a.sourceName).split(' ').filter(t=>t.length>=3)),bb=new Set(norm(b.sourceName).split(' ').filter(t=>t.length>=3));
   const common=[...aa].filter(t=>bb.has(t)).length;
   return common>=2 || (aa.size>0 && common/aa.size>=.6);
 }
 function parseRows(original,focused,products){
   const parser=root.RS8ReceiptParser;
   const focus=parseBand(focused,products,parser,'focus');
   const base=parseBand(original,products,parser,'full');
   // Do not merge arbitrary free-text lines into the product list. The focused
   // content-table crop is the primary evidence; the full OCR only crosschecks.
   const preferred=focus.rows.length?focus:base;
   const rows=preferred.rows.map(row=>({...row}));
   for(const row of rows){
     if(!focus.rows.length)row.quantityNeedsReview=true;
     const check=(preferred===focus?base:focus).rows.find(other=>roughlySame(row,other));
     if(check && check.qty!==row.qty){
       row.sourceText+=`\nOCR DISAGREEMENT: table ${row.qty} versus full-page ${check.qty}. Verify the physical Quantity cell.`;
       row.qty=null;row.quantityNeedsReview=true;row.sourceReliability='conflicting-quantity-manual-required';
     }
   }
   const noRows=!rows.length;
   return {rows,hadTable:focus.hasHeader||base.hasHeader,detectedCount:rows.length,
     unmatched:rows.filter(row=>!row.productId).length,
     missingQuantities:rows.filter(row=>row.qty===null).length,
     mayBeIncomplete:noRows||!focus.rows.length||rows.some(row=>row.qty===null),
     source:'printed-delivery-table',
     note:noRows?'No trustworthy Quantity–Item rows in the printed Delivery Form. Retake closer; header, prices and footer are not product lines.':
       `Read ${rows.length} quantity-anchored product row(s) from the Delivery Form table. Confirm the physical count, each SKU and PCS.`};
 }
 root.RS8PrintedDelivery={parseRows,parseBand,cleanDescription};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8PrintedDelivery;
})(typeof window!=='undefined'?window:globalThis);
