'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
class FormDataMock{constructor(){this.fields=new Map()}append(k,v){this.fields.set(k,v)}get(k){return this.fields.get(k)}has(k){return this.fields.has(k)}}
async function run(read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8')){
 const w={};
 for(const p of ['assets/receipt_reference_v617.js','assets/receipt_templates_v635.js','assets/receipt_parser_v617.js','assets/receipt_ai_v734.js'])Function('window','FormData',read(p))(w,FormDataMock);
 const ai=w.RS8ReceiptAI,ids=ai.MODELS,products=[{id:1,name:'Example Part A'},{id:2,name:'Example Part B'}],image={name:'packing.jpg',type:'image/jpeg'},pdf={name:'packing.pdf',type:'application/pdf'};
 function result(n=1,id=ids[0]){
   const rows=[{name:'Example Part A',qty:110,unit:'pcs',factor:1,page:1},{name:'Example Part B',qty:200,unit:'pcs',factor:1,page:1}];
   let text='Packing Slip\nIF005227\nTO-RS8-000123\n11/12/2026\nShip To\nExample OPC Warehouse\nItem Shipped Units\nExample Part A 110 pc\nExample Part B 200 pc\n1 of '+n;
   for(let i=2;i<=n;i++)text+='\nPacking Slip\nIF005227\n'+i+' of '+n;
   return {type:'packing_slip',variant:'packing_slip',reference:'IF005227',rows,text,row_count:2,page_count:n,page_counts:[2,...Array(n-1).fill(0)],needs_review:0,model:id};
 }
 const ready=(...models)=>({available:models.length>0,models:ids.map(id=>({id,ready:models.includes(id)}))}),opts={csrf:'mock',products,getStatus:async()=>ready(...ids),wait:async()=>{}};
 let calls=[];
 const x=await ai.extract(image,{...opts,send:async fd=>{const id=fd.get('model');calls.push(id);if(id===ids[0]){const e=Error('429');e.retryAfter=60;throw e}if(id===ids[1])return {result:result(2,id)};return {result:result(1,id)}}});
 assert.deepEqual(calls,ids.slice(0,3));assert.equal(x.model,ids[2]);assert.equal(x.parsed.rows[0].qty,110);assert.equal(x.parsed.rows[1].productId,'2');
 // A reviewable count discrepancy must not spend another model request.
 calls=[];
 const conflicting=result();conflicting.count_mismatches=[{page:1,declared:3,extracted:2}];conflicting.needs_review=1;
 const recovered=await ai.extract(image,{...opts,getStatus:async()=>ready(ids[0],ids[1]),send:async fd=>{
   calls.push(fd.get('model'));return {result:fd.get('model')===ids[0]?conflicting:result(1,ids[1]),proof_id:fd.get('model')===ids[0]?'first':'second'};
 }});
 assert.deepEqual(calls,[ids[0]]);assert.equal(recovered.countReview,true);assert.equal(recovered.proofId,'first');
 const review=await ai.extract(image,{...opts,getStatus:async()=>ready(ids[0]),send:async()=>({result:conflicting,proof_id:'recount'})});
 assert.equal(review.countReview,true);assert.equal(review.parsed.rows.length,2);assert.equal(review.countMismatches[0].declared,3);assert.equal(review.proofId,'recount');
 // PDF source evidence can reconcile the AI's self-reported count, but
 // neither an image nor a mere equal total can clear the recount.
 calls=[];let weakCalls=0;
 const digitalConflict=result(2);digitalConflict.count_mismatches=[{page:1,declared:1,extracted:2}];digitalConflict.needs_review=1;
 const pdfOk=await ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,readIndependent:async()=>({pageCounts:[2,0],total:2,matches:true}),readEvidence:async()=>{weakCalls++;return [1,null]}}),send:async fd=>{calls.push(fd.get('model'));return {result:digitalConflict,proof_id:'pdf-proof'}}});
 assert.deepEqual(calls,[ids[0]]);assert.equal(weakCalls,0);assert.equal(pdfOk.countReview,false);assert.equal(pdfOk.pdfCountReconciled,true);assert.equal(pdfOk.count.count,2);assert.equal(pdfOk.proofId,'pdf-proof');
 const pdfWrong=await ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,readIndependent:async()=>({pageCounts:[2,0],total:2,matches:false})}),send:async()=>({result:digitalConflict})});
 assert.equal(pdfWrong.countReview,true);assert.equal(pdfWrong.pdfCountReconciled,false);
 const pdfUnknown=await ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,readIndependent:async()=>null,readEvidence:async()=>[2,null]}),send:async()=>({result:digitalConflict})});
 assert.equal(pdfUnknown.countReview,true);
 const missingRow=await ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,readIndependent:async()=>({pageCounts:[3,0],total:3,matches:false})}),send:async()=>({result:digitalConflict})});
 assert.equal(missingRow.countReview,true);assert.equal(missingRow.count.count,3);
 const unresolved=result();unresolved.rows[0].qty=null;unresolved.rows[0].name='Unknown Part';unresolved.needs_review=1;
 calls=[];
 const y=await ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));return {result:unresolved}}});
 assert.deepEqual(calls,[ids[0]]);
 assert.equal(y.parsed.rows[0].qty,null);assert.equal(y.parsed.rows[0].productId,'');assert.equal(y.parsed.rows[0].quantityNeedsReview,true);
 const unitUnknown=result();unitUnknown.rows[0].unit='';unitUnknown.rows[0].factor=null;unitUnknown.rows[0].unit_needs_review=true;unitUnknown.needs_review=1;
 calls=[];
 const unitReview=await ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));return {result:unitUnknown}}});
 assert.deepEqual(calls,[ids[0]]);
 assert.equal(unitReview.parsed.rows[0].productId,'1');assert.equal(unitReview.parsed.rows[0].qty,110);
 assert.equal(unitReview.parsed.rows[0].unit,'');assert.equal(unitReview.parsed.rows[0].unitNeedsReview,true);assert.equal(unitReview.parsed.missingUnits,1);
 const invoiceUnknown={...unitUnknown,type:'invoice',variant:'invoice',reference:'INV-RS8-123456',text:'Sales Invoice\nINV-RS8-123456\n11/12/2026\nQuantity Item\n110 Example Part A\n200 Example Part B'};
 const inv=ai.format(invoiceUnknown,products,'upload',{inspect:()=>({allowed:true,type:'invoice',variant:'invoice'})});
 assert.equal(inv.parsed.rows[0].unitNeedsReview,true);
 const invoiceNoUnit={...invoiceUnknown,rows:invoiceUnknown.rows.map((r,i)=>i===0?{...r,unit_needs_review:false}:r)};
 assert.equal(ai.format(invoiceNoUnit,products,'upload',{inspect:()=>({allowed:true,type:'invoice',variant:'invoice'})}).parsed.rows[0].unitNeedsReview,false);
 const repeat=result();repeat.rows[1]={...repeat.rows[0]};assert.equal(ai.format(repeat,products,'upload',w.RS8ReceiptTemplates).parsed.rows.length,2);
 let renders=0,destroyed=0;
 const z=await ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,renderPage:async()=>{renders++;throw Error('Native PDF must not render')},destroy:async()=>{destroyed++}}),send:async fd=>{assert.equal(fd.get('document'),pdf);assert.equal(fd.get('page_count'),'2');assert.equal(fd.has('page_1'),false);return {result:result(2),cached:true}}});
 assert.equal(renders,0);assert.equal(destroyed,1);assert.equal(z.cached,true);
 calls=[];let attempt=0;
 const g=await ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[3]),openPdf:async()=>({numPages:4,renderPage:async n=>({n})}),send:async fd=>{const start=fd.get('page_start');calls.push(start);assert.equal(fd.get('page_'+start).n,Number(start));assert.equal(fd.get('page_'+(Number(start)+1)).n,Number(start)+1);if(start==='1')return {partial:true,next_page:3};if(!attempt++){const e=Error('TPM');e.retryAfter=1;throw e}return {result:result(4,ids[3])}}});
 assert.deepEqual(calls,['1','3','3']);assert.equal(g.result.page_count,4);
 calls=[];
 const m=await ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[0],ids[1]),openPdf:async()=>({numPages:2,readEvidence:async()=>[2,1]}),send:async fd=>{const id=fd.get('model');calls.push(id);const r=result(2,id);if(id===ids[1]){r.rows.push({name:'Example Part A',qty:1,unit:'pcs',factor:1,page:2});r.row_count=3;r.page_counts=[2,1]}return {result:r}}});
 assert.deepEqual(calls,[ids[0]]);assert.equal(m.count.count,3);assert.equal(m.independentMismatch,true);assert.equal(m.countReview,true);assert.equal(m.parsed.rows.length,2);
 // Each new upload checks shared quota availability and uses the first
 // ready model, returning to the preferred model after its quota resets.
 let available=ready(ids[1],ids[2],ids[3]);
 calls=[];
 const quotaOpts={...opts,getStatus:async()=>available,send:async fd=>{const id=fd.get('model');calls.push(id);return {result:result(1,id)}}};
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[1]);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[1]);
 available=ready(ids[2],ids[3]);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[2]);
 available=ready(ids[3]);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[3]);
 available=ready(...ids);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[0]);
 assert.deepEqual(calls,[ids[1],ids[1],ids[2],ids[3],ids[0]]);
 // A provider's 429 can race the status check; move on without a same-model
 // retry, even when a retry-after value is short.
 calls=[];
 const limited=await ai.extract(image,{...opts,send:async fd=>{
   const id=fd.get('model');calls.push(id);
   if(id===ids[0]){const e=Error('429');e.retryAfter=1;throw e}
   return {result:result(1,id)};
 }});
 assert.deepEqual(calls,ids.slice(0,2));assert.equal(limited.model,ids[1]);
 // Fully unreadable product names are not a usable extraction.
 calls=[];
 const noNames=result();noNames.rows=noNames.rows.map(row=>({...row,name:'',qty:null}));noNames.needs_review=2;
 const recoveredNames=await ai.extract(image,{...opts,send:async fd=>{
   const id=fd.get('model');calls.push(id);return {result:id===ids[0]?noNames:result(1,id)};
 }});
 assert.deepEqual(calls,ids.slice(0,2));assert.equal(recoveredNames.model,ids[1]);
 // No cached or reviewable result is permitted when every model is down.
 let unavailableCalls=0;
 await assert.rejects(()=>ai.extract(image,{...opts,getStatus:async()=>ready(),send:async()=>{unavailableCalls++;throw Error('Must not call')}}),/unavailable/);
 assert.equal(unavailableCalls,0);
 calls=[];
 await assert.rejects(()=>ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));throw Error('Provider unavailable')}}),/could not prepare a reviewable document/);
 assert.deepEqual(calls,ids);
 await assert.rejects(()=>ai.extract(pdf,{...opts,openPdf:async()=>({numPages:5}),send:async()=>{throw Error('Must not call')}}),/four pages/);
 await assert.rejects(()=>ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[3]),openPdf:async()=>({numPages:4,renderPage:async n=>({n})}),send:async()=>({partial:true,next_page:3})}),/could not prepare a reviewable document/);
 return 'AI Vision mocked browser regressions passed';
}
module.exports=run;
if(require.main===module)run().then(console.log).catch(e=>{console.error(e);process.exitCode=1});
