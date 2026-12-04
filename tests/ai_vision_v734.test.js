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
 const unavailable=(message,retryAfter=0)=>Object.assign(Error(message),{kind:'unavailable',retryAfter,allowFailover:true});
 const x=await ai.extract(image,{...opts,send:async fd=>{const id=fd.get('model');calls.push(id);if(id===ids[0])throw unavailable('429',60);return {result:result(1,id)}}});
 assert.deepEqual(calls,ids.slice(0,2));assert.equal(x.model,ids[1]);assert.equal(x.parsed.rows[0].qty,110);assert.equal(x.parsed.rows[1].productId,'2');
 // Reproduce the user's counter increase: both Gemini models could respond
 // but document validation rejects their result. Never cascade on that.
 calls=[];let stopped;
 try{await ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));throw Object.assign(Error('AI did not account for every supplied page.'),{kind:'incomplete',allowFailover:false})}})}catch(e){stopped=e}
 assert.deepEqual(calls,[ids[0]]);assert.equal(stopped.scanModel,ids[0]);assert.equal(stopped.retryNext,true);
 assert.match(stopped.message,/did not account for every supplied page/);
 // Explicit next-AI retry, not automatic: second model is selected only on
 // the subsequent user action. A different upload restores priority.
 calls=[];
 const explicit=await ai.extract(image,{...opts,startAfter:stopped.scanModel,force:true,send:async fd=>{calls.push(fd.get('model'));assert.equal(fd.get('force'),'yes');return {result:result(1,fd.get('model'))}}});
 assert.equal(explicit.model,ids[1]);assert.deepEqual(calls,[ids[1]]);
 calls=[];
 const fresh=await ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));return {result:result(1,fd.get('model'))}}});
 assert.equal(fresh.model,ids[0]);assert.deepEqual(calls,[ids[0]]);
 // Known HTTP 503 may fail over, but an HTTP 200 result with bad page
 // coverage or unsupported template must stop even after a quota fallback.
 calls=[];
 await assert.rejects(()=>ai.extract(image,{...opts,send:async fd=>{const id=fd.get('model');calls.push(id);if(id===ids[0])throw unavailable('503');return {result:result(2,id)}}}),/page count does not match/);
 assert.deepEqual(calls,ids.slice(0,2));
 calls=[];
 await assert.rejects(()=>ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));return {result:{...result(),text:'Not a supported receipt'}}}}),/Scan stopped/);
 assert.deepEqual(calls,[ids[0]]);
 // Endpoint/network failure may already have consumed a call. No implicit
 // failover unless the API explicitly authorized it.
 calls=[];
 await assert.rejects(()=>ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));throw Object.assign(Error('Network error'),{kind:'unavailable',retryAfter:30})}}),/Scan stopped/);
 assert.deepEqual(calls,[ids[0]]);
 // A quarantined model is excluded even after its cooldown has elapsed.
 calls=[];
 const healthStatus=ready(ids[0],ids[1],ids[5]);healthStatus.models[4].reason='Connection test required';healthStatus.models[4].last_result='Network error';healthStatus.models[4].retry_after=0;
 const skipped=await ai.extract(image,{...opts,getStatus:async()=>healthStatus,startAfter:ids[1],send:async fd=>{calls.push(fd.get('model'));return {result:result(1,fd.get('model'))}}});
 assert.deepEqual(calls,[ids[5]]);assert.equal(skipped.model,ids[5]);
 // When a failed model passes Admin Test, it becomes eligible again;
 // auto priority is preserved. The legacy selection option cannot override it.
 calls=[];
 const restored=await ai.extract(image,{...opts,getStatus:async()=>ready(ids[4],ids[5]),send:async fd=>{const id=fd.get('model');calls.push(id);return {result:result(1,id)}}});
 assert.deepEqual(calls,[ids[4]]);assert.equal(restored.model,ids[4]);
 calls=[];
 const automatic=await ai.extract(image,{...opts,selectedModel:ids[5],send:async fd=>{const id=fd.get('model');calls.push(id);return {result:result(1,id)}}});
 assert.deepEqual(calls,[ids[0]]);assert.equal(automatic.model,ids[0]);
 await assert.rejects(()=>ai.extract(image,{...opts,force:true,getStatus:async()=>ready(ids[1]),send:async()=>({result:result(1,ids[0]),cached:true})}),/did not come from the active model/);
 calls=[];
 const completeGroq=(fd,n=2)=>Number(fd.get('page_start'))<n?{partial:true,next_page:Number(fd.get('page_start'))+1}:{result:result(n,ids[5])};
 let scanId;
 const automaticGroq=await ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[5]),force:true,openPdf:async()=>({numPages:2,renderPage:async n=>({n})}),send:async fd=>{
   const start=Number(fd.get('page_start'));calls.push(start);assert.equal(fd.get('model'),ids[5]);assert.equal(fd.get('force'),'yes');assert.equal(fd.get('page_batch_size'),'1');assert.equal(fd.get('page_'+start).n,start);assert.equal(fd.has('page_'+(start===1?2:1)),false);
   if(!scanId)scanId=fd.get('scan_id');assert.equal(fd.get('scan_id'),scanId);return completeGroq(fd);
 }});
 assert.deepEqual(calls,[1,2]);assert.equal(automaticGroq.model,ids[5]);
 // No new extraction may claim success before the final physical page.
 await assert.rejects(()=>ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[5]),openPdf:async()=>({numPages:2,renderPage:async n=>({n})}),send:async()=>({result:result(2,ids[5])})}),/before all PDF pages/);
 // Truncated JSON on page two must stop, not produce a partial draft or
 // automatically dispatch to another model (including in Auto).
 calls=[];
 await assert.rejects(()=>ai.extract(pdf,{...opts,startAfter:ids[4],openPdf:async()=>({numPages:2,renderPage:async n=>({n})}),send:async fd=>{
   calls.push(fd.get('model'));if(fd.get('page_start')==='1')return {partial:true,next_page:2};
   throw Object.assign(Error('Groq page 2 of 2: AI response was incomplete: output token limit reached.'),{kind:'incomplete',allowFailover:false});
 }}),/page 2 of 2.*output token limit/);
 assert.deepEqual(calls,[ids[5],ids[5]]);
 // Cooldown status and fallback work on all models. Never wait or
 // automatically resend to the cooling model.
 const providerQuota=(seconds=12)=>Object.assign(unavailable('Provider minute token quota exhausted',seconds),{providerMinuteQuota:true});
 const groqReader=async()=>({numPages:2,renderPage:async n=>({n})});
 const cooling=ready(ids[0],ids[5]);Object.assign(cooling.models[5],{ready:false,reason:'Provider minute token quota exhausted',health_verified:true,retry_after:15});
 assert.equal(ai.cooldownSeconds(cooling.models[5]),15);
 assert.equal(ai.modelStatus(cooling.models[5]).label,'Cooldown');assert.equal(ai.cooldownText(65),'01:05');assert.equal(ai.cooldownText(3601),'1h 00:01');
 assert.equal(ai.modelStatus({...cooling.models[5],retry_after:0}).label,'Test required');
 // The timer alone does not establish rate limiting. Preserve specific
 // error labels for all models.
 const failed=(last_result,retry_after=30)=>({ready:false,reason:'Provider cooldown',last_result,retry_after});
 assert.equal(ai.modelStatus(failed('API error 404',288)).label,'Model unavailable');
 assert.equal(ai.modelStatus(failed('API error 503',27)).label,'Provider busy');
 assert.equal(ai.modelStatus(failed('Check key / access',288)).label,'Access denied');
 assert.equal(ai.modelStatus(failed('Rate limited',42)).label,'Cooldown');
 assert.equal(ai.modelStatus(failed('Network error',20)).label,'Network error');
 assert.equal(ai.modelStatus(failed('Structured connection test failed',0)).label,'Test failed');
 assert.equal(ai.modelStatus(failed('Test output limit',0)).label,'Test output limit');
 assert.equal(ai.modelStatus(failed('API error 404',0)).label,'Model unavailable');
 assert.equal(ai.modelStatus({...failed('API error 503'),reason:'Not configured / approved'}).label,'Not configured');
 assert.equal(ai.modelStatus({...failed('Rate limited'),ready:true}).label,'Available');
 {
   assert.equal(ai.modelStatus({...failed('API error 503',0),recovery_due:true}).label,'Auto retest due');
   assert.equal(ai.modelStatus({...failed('API error 503'),recovery_in_progress:true}).label,'Retesting');
   let recoveryCalls=0;
   const recovering=ready(ids[2]);Object.assign(recovering.models[0],{recovery_due:true,last_result:'API error 503'});
   const recoverySend=async fd=>{recoveryCalls++;assert.equal(fd.get('action'),'recover');assert.equal(fd.has('model'),false);assert.equal(fd.has('document'),false);return ready(ids[0],ids[2]);};
   const passive=await ai.activeStatus('mock',{active:()=>false,read:async()=>recovering,send:recoverySend});
   assert.equal(passive,recovering);assert.equal(recoveryCalls,0);
   const autoRecovered=await ai.activeStatus('mock',{read:async()=>recovering,send:recoverySend});
   assert.equal(recoveryCalls,1);assert.equal(autoRecovered.models[0].ready,true);
   await ai.activeStatus('mock',{read:async()=>ready(...ids),send:recoverySend});assert.equal(recoveryCalls,1);
   const kept=await ai.activeStatus('mock',{read:async()=>recovering,send:async()=>{throw Error('recover unavailable')}});
   assert.equal(kept,recovering);
   calls=[];
   const afterRecovery=await ai.extract(image,{...opts,getStatus:async()=>autoRecovered,send:async fd=>{calls.push(fd.get('model'));return {result:result(1,fd.get('model'))}}});
   assert.deepEqual(calls,[ids[0]]);assert.equal(afterRecovery.model,ids[0]);
 }
 calls=[];let snapshots=0,chosenModels=[],events=[],messages=[];
 const prior=await ai.extract(pdf,{...opts,startAfter:ids[4],force:true,getStatus:async()=>cooling,openPdf:groqReader,onStatus:()=>snapshots++,onModel:id=>chosenModels.push(id),progress:m=>messages.push(m),send:async fd=>{const id=fd.get('model');calls.push(id);assert.equal(fd.get('force'),'yes');assert.equal(fd.has('page_1'),false);return {result:result(2,id)}}});
 assert.deepEqual(calls,[ids[0]]);assert.equal(prior.model,ids[0]);assert.equal(snapshots,1);assert.deepEqual(chosenModels,[ids[0]]);assert.match(messages.join(' '),/on cooldown/);
 calls=[];chosenModels=[];
 const retried=await ai.extract(pdf,{...opts,startAfter:ids[4],openPdf:groqReader,onCooldown:(id,seconds)=>events.push([id,seconds]),onModel:id=>chosenModels.push(id),send:async fd=>{const id=fd.get('model');calls.push(id);if(id===ids[5])throw providerQuota();assert.equal(fd.get('document'),pdf);assert.equal(fd.has('page_start'),false);return {result:result(2,id)}}});
 assert.deepEqual(calls,[ids[5],ids[0]]);assert.deepEqual(events,[[ids[5],12]]);assert.deepEqual(chosenModels,[ids[5],ids[0]]);assert.equal(retried.model,ids[0]);
 // If every model is unavailable, do not send anything or start a timer
 // that could unexpectedly upload a document after a later reset.
 const full=ready();Object.assign(full.models[5],{reason:'Provider minute token quota exhausted',health_verified:true,retry_after:15});
 calls=[];
 await assert.rejects(()=>ai.extract(pdf,{...opts,getStatus:async()=>full,openPdf:groqReader,send:async fd=>{calls.push(fd.get('model'));return completeGroq(fd)}}),/All AI Vision models are unavailable/);
 assert.deepEqual(calls,[]);
 calls=[];
 await assert.rejects(()=>ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[5]),openPdf:groqReader,send:async fd=>{calls.push(fd.get('model'));throw providerQuota()}}),/could not prepare a reviewable document/);
 assert.deepEqual(calls,[ids[5]]);
 // Automatic selection switches on confirmed cooldown, but a transport
 // error with no affirmative server flag must never send again.
 calls=[];
 const autoQuota=await ai.extract(pdf,{...opts,startAfter:ids[4],openPdf:groqReader,send:async fd=>{const id=fd.get('model');calls.push(id);if(id===ids[5])throw providerQuota();return {result:result(2,id)}}});
 assert.deepEqual(calls,[ids[5],ids[0]]);assert.equal(autoQuota.model,ids[0]);
 for(const err of [Object.assign(Error('Network error'),{kind:'unavailable',retryAfter:12}),Object.assign(Error('Incomplete JSON'),{kind:'incomplete',allowFailover:false})]){
   calls=[];
   await assert.rejects(()=>ai.extract(pdf,{...opts,startAfter:ids[4],openPdf:groqReader,send:async fd=>{calls.push(fd.get('model'));throw err}}),/Scan stopped/);
   assert.deepEqual(calls,[ids[5]]);
 }
 let active=true;calls=[];
 await assert.rejects(()=>ai.extract(pdf,{...opts,startAfter:ids[4],openPdf:groqReader,alive:()=>active,onCooldown:()=>{active=false},send:async fd=>{calls.push(fd.get('model'));throw providerQuota()}}),/Scan cancelled/);
 assert.deepEqual(calls,[ids[5]]);
 // Both upload directions share the same widget with no model selector.
 const markup=read('app/receipt_v611.php'),widget=read('assets/receipt_v611.js');
 assert.equal(/data-rs8-ai-model(?:[\s=\]])/.test(markup),false);
 assert.equal(/selectedAiModel|aiModelSelect|selectedModel/.test(widget),false);
 assert.equal(/data-rs8-ai-model-states/.test(markup),false);
 assert.equal(/aiModelStates|renderAiModels/.test(widget),false);
 // Mixed deployment compatibility: old receipt markup is removed by
 // new JS and independently hidden by new CSS, not on Admin AI Vision.
 const legacyCleanup=widget.split('\n').find(line=>line.includes("widget.querySelectorAll('[data-rs8-ai-model-states]"));
 assert.equal(typeof legacyCleanup,'string');
 let removed=0;
 Function('widget',legacyCleanup)({querySelectorAll:selector=>{
   assert.equal(selector,'[data-rs8-ai-model-states], .rs8-ai-model-states');
   return [{remove:()=>removed++},{remove:()=>removed++}];
 }});
 assert.equal(removed,2);
 assert.match(read('assets/ai_vision_v734.css'),/\.rs8-receipt-widget \[data-rs8-ai-model-states\],\s*\.rs8-receipt-widget \.rs8-ai-model-states\{display:none!important\}/);
 assert.match(markup,/data-rs8-vision-status/);assert.match(markup,/data-rs8-ai-recheck/);
 assert.equal(/data-rs8-ai-trial|AI testing \(temporary\)/.test(markup),false);
 assert.equal(/trialPicker|activeTrial|trialModel|TRIAL_MODELS/.test(widget),false);
 assert.equal(typeof ai.TRIAL_MODELS,'undefined');
 assert.deepEqual(ids,["gemini-3.5-flash-lite","gemini-3.1-flash-lite","gemini-3.6-flash","gemini-3-flash-preview","gemini-3.8-flash","qwen/qwen3.8-27b"]);
 const staleSelectorCleanup=widget.split('\n').find(line=>line.includes("widget.querySelectorAll('.rs8-ai-trial-picker')"));
 let removedSelector=0;
 Function('widget',staleSelectorCleanup)({querySelectorAll:selector=>{
   assert.equal(selector,'.rs8-ai-trial-picker');return [{remove:()=>removedSelector++}];
 }});
 assert.equal(removedSelector,1);
 assert.match(read('assets/ai_vision_v734.css'),/\.rs8-receipt-widget \.rs8-ai-trial-picker\{display:none!important\}/);
 for(const retired of ["gemini-2.5-flash-lite","gemini-4-hydrogen"])assert.equal(ids.includes(retired),false);
 // Both promoted models are now usable in ordinary Auto, with original
 // PDF coverage and normal quota/health guards for all users.
 for(const id of ids.slice(2,4)){
   calls=[];
   const promoted=await ai.extract(pdf,{...opts,getStatus:async()=>ready(id),openPdf:async()=>({numPages:2,renderPage:async()=>{throw Error('Gemini must receive native PDF')}}),send:async fd=>{
     calls.push(fd.get('model'));assert.equal(fd.has('trial_model'),false);assert.equal(fd.get('document'),pdf);assert.equal(fd.get('page_count'),'2');return {result:result(2,id)};
   }});
   assert.deepEqual(calls,[id]);assert.equal(promoted.model,id);assert.equal(promoted.result.page_count,2);
 }
 calls=[];
 const promotedFallback=await ai.extract(image,{...opts,send:async fd=>{
   const id=fd.get('model');calls.push(id);
   if(ids.indexOf(id)<3)throw unavailable('429',60);
   assert.equal(fd.get('force'),'yes');return {result:result(1,id)};
 }});
 assert.deepEqual(calls,ids.slice(0,4));assert.equal(promotedFallback.model,ids[3]);
 calls=[];
 const standby=await ai.extract(image,{...opts,getStatus:async()=>ready(...ids.slice(2)),send:async fd=>{const id=fd.get('model');calls.push(id);return {result:result(1,id)}}});
 assert.deepEqual(calls,[ids[2]]);assert.equal(standby.model,ids[2]);
 // A partial deployment with an old server must not dispatch a model
 // still marked as test-only. A fresh upload returns to primary priority.
 const oldStatus=ready(ids[2],ids[4]);oldStatus.models[2].trial_only=true;
 calls=[];
 const mixed=await ai.extract(image,{...opts,getStatus:async()=>oldStatus,send:async fd=>{const id=fd.get('model');calls.push(id);return {result:result(1,id)}}});
 assert.deepEqual(calls,[ids[4]]);assert.equal(mixed.model,ids[4]);
 assert.match(widget,/onCooldown:/);assert.match(widget,/onModel:/);assert.match(widget,/tickAiStatus/);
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
 // The server may conditionally normalize a Packing Slip summary label.
 // Require the actual PDF raster check, not the model label or row count.
 const corrected={...result(2),reclassified_header_pages:[2]};
 calls=[];
 const headerVerified=await ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,readIndependent:async()=>null,verifiedPackingHeaderPages:ref=>ref===corrected.reference?[2]:[]}),send:async fd=>{calls.push(fd.get('model'));return {result:corrected,proof_id:'header-proof'}}});
 assert.deepEqual(calls,[ids[0]]);assert.deepEqual(headerVerified.verifiedHeaderPages,[2]);assert.equal(headerVerified.parsed.rows.length,2);
 calls=[];
 await assert.rejects(()=>ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,readIndependent:async()=>({pageCounts:[2,0],total:2,matches:true}),verifiedPackingHeaderPages:()=>[]}),send:async fd=>{calls.push(fd.get('model'));return {result:corrected}}}),/header-only continuation could not be verified/);
 assert.deepEqual(calls,[ids[0]]);
 await assert.rejects(()=>ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,verifiedPackingHeaderPages:()=>[2]}),send:async()=>({result:{...corrected,page_counts:[1,1]}})}),/header-only continuation could not be verified/);
 await assert.rejects(()=>ai.extract(image,{...opts,send:async()=>({result:{...result(),reclassified_header_pages:[1]}})}),/header-only continuation could not be verified/);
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
 // The verbatim invoice text retains #, but the canonical server
 // reference has no marker. Both photo and upload recognize the same ID.
 const decoratedInvoice={...result(),type:'invoice',variant:'invoice',reference:'INV-RDSPD-000123',text:'#INV-RDSPD-000123\n10/20/2026\nBill To\nExample Customer\nShip To\nExample Customer\nQuantity Item Unit Price Amount\n110 Example Part A PHP1.00 PHP110.00\n200 Example Part B PHP1.00 PHP200.00\n1 of 1'};
 for(const source of ['upload','camera']){
   calls=[];
   const accepted=await ai.extract(image,{...opts,source,send:async fd=>{calls.push(fd.get('model'));assert.equal(fd.get('source'),source);return {result:decoratedInvoice}}});
   assert.deepEqual(calls,[ids[0]]);assert.equal(accepted.result.reference,'INV-RDSPD-000123');assert.equal(accepted.parsed.rows.length,2);
 }
 const imageFromMulti={...decoratedInvoice,text:decoratedInvoice.text.replace('1 of 1','1 of 2'),image_page_review:{page:1,total:2},needs_review:0};
 for(const source of ['upload','camera']){
   calls=[];
   const scanned=await ai.extract(image,{...opts,source,send:async fd=>{
     calls.push(fd.get('model'));assert.equal(fd.get('page_count'),'1');return {result:imageFromMulti,proof_id:'image-review'};
   }});
   assert.deepEqual(calls,[ids[0]]);assert.equal(scanned.result.page_count,1);
   assert.deepEqual(scanned.imagePageReview,{page:1,total:2});assert.equal(scanned.countReview,false);assert.equal(scanned.pdfCountReconciled,false);assert.equal(scanned.count.count,2);
   assert.equal(scanned.parsed.rows.length,2);assert.equal(scanned.proofId,'image-review');
 }
 await assert.rejects(()=>ai.extract(pdf,{...opts,openPdf:async()=>({numPages:1}),send:async()=>({result:imageFromMulti})}),/Invalid image printed-page metadata/);
 await assert.rejects(()=>ai.extract(image,{...opts,send:async()=>({result:{...imageFromMulti,image_page_review:{page:3,total:2}}})}),/Invalid image printed-page metadata/);
 assert.match(widget,/incompletePages=isPhoto&&!imagePageReview/);
 assert.match(widget,/pageWarning\.hidden=!incompletePages;/);
 const imageMismatch=await ai.extract(image,{...opts,send:async()=>({result:{...imageFromMulti,needs_review:1,count_mismatches:[{page:1,declared:3,extracted:2}]}})});
 assert.equal(imageMismatch.countReview,true);assert.equal(imageMismatch.countMismatches[0].declared,3);
 // Exercise the actual shared widget count-panel branch for the clean
 // eleven-row image in the reported scenario and a real discrepancy.
 const panelStart=widget.indexOf('    if(countReviewRequired()){\n      countManuallyEdited=false;');
 const panelEnd=widget.indexOf('    // Separate photo readability',panelStart);
 assert.equal(panelStart>=0&&panelEnd>panelStart,true);
 const runPanel=new Function('countReviewRequired','aiDraft','docLineCount','countReviewPanel','countAttest','countReviewDetail','countSource','sourceCount','reliableColumn','columnDraft','countManuallyEdited',widget.slice(panelStart,panelEnd));
 const input={value:''},panel={hidden:false},attest={checked:true,disabled:false},detail={},countSource={};
 runPanel(()=>false,{pdfCountReconciled:false},input,panel,attest,detail,countSource,11,false,null,false);
 assert.equal(input.value,'11');assert.equal(panel.hidden,true);assert.equal(attest.disabled,true);
 runPanel(()=>true,{countMismatches:[{page:1,declared:12,extracted:11}]},input,panel,attest,detail,countSource,11,false,null,false);
 assert.equal(input.value,'');assert.equal(panel.hidden,false);assert.equal(attest.disabled,false);assert.match(detail.textContent,/AI counted 12, extracted 11/);
 const repeat=result();repeat.rows[1]={...repeat.rows[0]};assert.equal(ai.format(repeat,products,'upload',w.RS8ReceiptTemplates).parsed.rows.length,2);
 let renders=0,destroyed=0;
 const z=await ai.extract(pdf,{...opts,openPdf:async()=>({numPages:2,renderPage:async()=>{renders++;throw Error('Native PDF must not render')},destroy:async()=>{destroyed++}}),send:async fd=>{assert.equal(fd.get('document'),pdf);assert.equal(fd.get('page_count'),'2');assert.equal(fd.has('page_1'),false);return {result:result(2),cached:true}}});
 assert.equal(renders,0);assert.equal(destroyed,1);assert.equal(z.cached,true);
 calls=[];
 const g=await ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[5]),openPdf:async()=>({numPages:4,renderPage:async n=>({n})}),send:async fd=>{const start=fd.get('page_start');calls.push(start);assert.equal(fd.get('page_'+start).n,Number(start));assert.equal(fd.has('page_'+(Number(start)+1)),false);return completeGroq(fd,4)}});
 assert.deepEqual(calls,['1','2','3','4']);assert.equal(g.result.page_count,4);
 calls=[];
 const m=await ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[0],ids[1]),openPdf:async()=>({numPages:2,readEvidence:async()=>[2,1]}),send:async fd=>{const id=fd.get('model');calls.push(id);const r=result(2,id);if(id===ids[1]){r.rows.push({name:'Example Part A',qty:1,unit:'pcs',factor:1,page:2});r.row_count=3;r.page_counts=[2,1]}return {result:r}}});
 assert.deepEqual(calls,[ids[0]]);assert.equal(m.count.count,3);assert.equal(m.independentMismatch,true);assert.equal(m.countReview,true);assert.equal(m.parsed.rows.length,2);
 // Each new upload checks shared quota availability and uses the first
 // ready model, returning to the preferred model after its quota resets.
 let available=ready(ids[1],ids[4],ids[5]);
 calls=[];
 const quotaOpts={...opts,getStatus:async()=>available,send:async fd=>{const id=fd.get('model');calls.push(id);return {result:result(1,id)}}};
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[1]);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[1]);
 available=ready(ids[4],ids[5]);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[4]);
 available=ready(ids[5]);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[5]);
 available=ready(...ids);
 assert.equal((await ai.extract(image,quotaOpts)).model,ids[0]);
 assert.deepEqual(calls,[ids[1],ids[1],ids[4],ids[5],ids[0]]);
 // A provider's 429 can race the status check; move on without a same-model
 // retry, even when a retry-after value is short.
 calls=[];
 const limited=await ai.extract(image,{...opts,send:async fd=>{
   const id=fd.get('model');calls.push(id);
   if(id===ids[0])throw unavailable('429',1);
   return {result:result(1,id)};
 }});
 assert.deepEqual(calls,ids.slice(0,2));assert.equal(limited.model,ids[1]);
 // Fully unreadable product names are not a usable extraction.
 calls=[];
 const noNames=result();noNames.rows=noNames.rows.map(row=>({...row,name:'',qty:null}));noNames.needs_review=2;
 await assert.rejects(()=>ai.extract(image,{...opts,send:async fd=>{
   const id=fd.get('model');calls.push(id);return {result:id===ids[0]?noNames:result(1,id)};
 }}),/could not read any product names/);
 assert.deepEqual(calls,[ids[0]]);
 // No cached or reviewable result is permitted when every model is down.
 let unavailableCalls=0;
 await assert.rejects(()=>ai.extract(image,{...opts,getStatus:async()=>ready(),send:async()=>{unavailableCalls++;throw Error('Must not call')}}),/unavailable/);
 assert.equal(unavailableCalls,0);
 calls=[];
 await assert.rejects(()=>ai.extract(image,{...opts,send:async fd=>{calls.push(fd.get('model'));throw unavailable('Provider unavailable')}}),/could not prepare a reviewable document/);
 assert.deepEqual(calls,ids);
 await assert.rejects(()=>ai.extract(pdf,{...opts,openPdf:async()=>({numPages:5}),send:async()=>{throw Error('Must not call')}}),/four pages/);
 await assert.rejects(()=>ai.extract(pdf,{...opts,getStatus:async()=>ready(ids[5]),openPdf:async()=>({numPages:4,renderPage:async n=>({n})}),send:async()=>({partial:true,next_page:3})}),/Groq did not confirm complete PDF page coverage/);
 // A confirmed cooldown on a later Groq page abandons its partial
 // batch and starts a fresh full-original scan, never mixes model output.
 calls=[];
 const restarted=await ai.extract(pdf,{...opts,startAfter:ids[4],openPdf:async()=>({numPages:4,renderPage:async n=>({n})}),send:async fd=>{
   const id=fd.get('model');calls.push(id);
   if(id===ids[5]){if(fd.get('page_start')==='1')return {partial:true,next_page:2};throw unavailable('Daily quota',86400);}
   assert.equal(fd.get('force'),'yes');assert.equal(fd.get('document'),pdf);assert.equal(fd.get('page_count'),'4');assert.equal(fd.has('page_start'),false);return {result:result(4,id),proof_id:'fresh'};
 }});
 assert.deepEqual(calls,[ids[5],ids[5],ids[0]]);assert.equal(restarted.model,ids[0]);assert.equal(restarted.proofId,'fresh');
 // A later non-cooldown error cannot restart after a successful page.
 calls=[];
 await assert.rejects(()=>ai.extract(pdf,{...opts,startAfter:ids[4],openPdf:async()=>({numPages:4,renderPage:async n=>({n})}),send:async fd=>{calls.push(fd.get('model'));if(fd.get('page_start')==='1')return {partial:true,next_page:2};throw unavailable('Provider unavailable',0)}}),/Scan stopped/);
 assert.deepEqual(calls,[ids[5],ids[5]]);
 // Check error propagation across the real JSON endpoint adapter.
 let apiError;
 try{await ai.request(new FormDataMock(),async()=>({ok:false,json:async()=>({ok:false,kind:'unavailable',message:'429',allow_failover:true,retry_after:5})}))}catch(e){apiError=e}
 assert.equal(apiError.allowFailover,true);assert.equal(apiError.retryAfter,5);assert.equal(apiError.providerMinuteQuota,false);
 try{await ai.request(new FormDataMock(),async()=>({ok:false,json:async()=>({ok:false,kind:'unavailable',message:'Provider minute token quota exhausted',allow_failover:true,provider_minute_quota:true,retry_after:12})}))}catch(e){apiError=e}
 assert.equal(apiError.providerMinuteQuota,true);assert.equal(apiError.retryAfter,12);
 try{await ai.request(new FormDataMock(),async()=>({ok:false,json:async()=>({ok:false,kind:'incomplete',message:'Bad rows'})}))}catch(e){apiError=e}
 assert.equal(apiError.allowFailover,false);assert.equal(apiError.kind,'incomplete');
 return 'AI Vision mocked browser regressions passed';
}
module.exports=run;
if(require.main===module)run().then(console.log).catch(e=>{console.error(e);process.exitCode=1});
