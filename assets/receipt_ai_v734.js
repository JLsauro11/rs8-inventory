'use strict';
(function(root){
 const MODELS=["gemini-3.5-flash-lite","gemini-3.1-flash-lite","gemini-3.6-flash","gemini-3-flash-preview","gemini-3.8-flash","qwen/qwen3.8-27b"];
 const norm=s=>String(s||'').normalize('NFKC').toLocaleLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim().replace(/\s+/g,' ');
 const label=id=>({'gemini-3.5-flash-lite':'Gemini 3.5 Flash Lite','gemini-3.1-flash-lite':'Gemini 3.1 Flash Lite','gemini-3.8-flash':'Gemini 3.8 Flash','qwen/qwen3.8-27b':'Groq Qwen 3.8 27B','gemini-3.6-flash':'Gemini 3.6 Flash','gemini-3-flash-preview':'Gemini 3 Flash'})[id]||id;
 async function request(data,fetcher=root.fetch.bind(root)){
   const response=await fetcher('ai_vision_api.php',{method:'POST',body:data,credentials:'same-origin',cache:'no-store'});
   let value;
   try{value=await response.json();}catch(error){throw Error('AI endpoint unavailable. Check your session, hosting and upload limits.');}
   if(!response.ok||!value?.ok){
     const e=Error(value?.message||'AI Vision unavailable.');
     e.kind=value?.kind||'unavailable';e.retryAfter=Number(value?.retry_after)||0;
     // Missing flag (old server, HTML error, generic failure) is fail closed.
     e.allowFailover=value?.allow_failover===true;e.providerMinuteQuota=value?.provider_minute_quota===true;throw e;
   }
   return value;
 }
 function data(csrf,action){const fd=new FormData();fd.append('csrf',csrf);fd.append('action',action);return fd;}
 function status(csrf){return request(data(csrf,'status'));}
 // Status reads never spend quota. Visible active UIs may request one due probe.
 async function activeStatus(csrf,{active=()=>true,read=status,send=request}={}){
   const current=await read(csrf);
   if(active()&&current.models?.some(m=>m.recovery_due===true)){
     try{return await send(data(csrf,'recover'));}
     catch(_){return current;}
   }
   return current;
 }
 // Only server-confirmed retry intervals are cooldowns. Never estimate
 // availability from usage counters or promote an expired model locally.
 const cooldownSeconds=m=>m&&!m.ready&&Number.isFinite(Number(m.retry_after))&&Number(m.retry_after)>0?Math.ceil(Number(m.retry_after)):0;
 const cooldownFailure=e=>e?.kind==='unavailable'&&e.allowFailover===true&&Number.isFinite(e.retryAfter)&&e.retryAfter>0;
 function cooldownText(seconds){
   const n=Math.max(0,Math.ceil(Number(seconds)||0)),h=Math.floor(n/3600),m=Math.floor(n%3600/60),s=n%60;
   return (h?h+'h ':'')+String(m).padStart(2,'0')+':'+String(s).padStart(2,'0');
 }
 function modelStatus(m){
   if(m?.ready)return {label:'Available',tone:'ready'};
   if(m?.reason==='Not configured / approved')return {label:'Not configured',tone:'off'};
   if(m?.reason==='PHP cURL / OpenSSL required')return {label:'Setup required',tone:'off'};
   // The retry timer is a protective delay; not every delay is a rate limit.
   // Keep the actual server health reason visible even after a timer expires.
   const waiting=cooldownSeconds(m)>0, last=m?.last_result||'';
   if(last==='API error 404')return {label:'Model unavailable',tone:'off'};
   if(last==='Check key / access')return {label:'Access denied',tone:'off'};
   if(m?.recovery_in_progress)return {label:'Retesting',tone:'wait'};
   if(m?.recovery_due)return {label:'Auto retest due',tone:'wait'};
   if(last==='API error 503')return {label:'Provider busy',tone:waiting?'wait':'off'};
   if(last==='Network error')return {label:'Network error',tone:'off'};
   if(last==='Test output limit')return {label:'Test output limit',tone:'off'};
   if(last==='Structured connection test failed')return {label:'Test failed',tone:'off'};
   if(waiting&&/^API error \d+$/.test(last))return {label:last,tone:'wait'};
   if(waiting)return {label:'Cooldown',tone:'wait'};
   if(last==='Rate limited')return {label:'Retest required',tone:'off'};
   if(last==='Not tested')return {label:'Not tested',tone:'off'};
   return {label:'Test required',tone:'off'};
 }
 function format(result,products,source,templateInspector){
   if(!result||!Array.isArray(result.rows)||!result.rows.length||result.rows.length!==result.row_count||result.row_count>250||typeof result.text!=='string'||!result.text.trim())throw Error('AI returned an incomplete document.');
   const template=templateInspector?.inspect(result.text,source);
   if(!template?.allowed||template.type!==result.type)throw Error(template?.reason||'AI source transcription does not match a supported document template.');
   if((result.variant==='printed_delivery')!==(template.variant==='printed_delivery'))throw Error('Printed document type does not agree with its source transcription.');
   const extracted=root.RS8ReceiptReference?.extractReference(result.text,result.type);
   if(!extracted?.value||extracted.ambiguous||extracted.value!==result.reference)throw Error('AI official number does not match the source transcription.');
   const rows=result.rows.map((row,i)=>{
     const name=String(row.name||'').trim();
     const matches=products.filter(p=>p?.id&&p?.name&&name&&norm(p.name)===norm(name));
     const product=matches.length===1?matches[0]:null;
     const qty=Number.isSafeInteger(row.qty)&&row.qty>0&&row.qty<=999999999?row.qty:null;
     const unit=['box','pcs'].includes(row.unit)?row.unit:'';
     const factor=unit==='pcs'?1:unit==='box'&&Number.isSafeInteger(row.factor)&&row.factor>0&&row.factor<=99999?row.factor:null;
     return {sourceName:name||'',productId:product?String(product.id):'',qty,unit,factor,extractedFactor:factor,
       quantityNeedsReview:qty===null,unitNeedsReview:!!row.unit_needs_review||(result.type==='packing_slip'&&!unit),
       productNeedsReview:!product,suggestions:product||!name?[]:root.RS8ReceiptParser?.suggestProducts(name,products,5)||[],
       sourceReliability:'ai-vision-review',sourceText:'Page '+row.page+' · '+(name||'[Unreadable item '+(i+1)+']')+' · '+(qty===null?'[Verify quantity]':qty)+' '+unit};
   });
   const parsed={rows,detectedCount:rows.length,unmatched:rows.filter(r=>!r.productId).length,missingQuantities:rows.filter(r=>r.qty===null).length,missingUnits:rows.filter(r=>r.unitNeedsReview).length,mayBeIncomplete:!!result.needs_review,source:'ai-vision'};
   return {template,parsed,count:{count:result.row_count,type:result.type,basis:'AI physical product rows across '+result.page_count+' page(s)',confidence:'review'}};
 }
 async function extract(file,{csrf,source='upload',products=[],openPdf,progress=()=>{},force=false,alive=()=>true,
     send=request,getStatus=status,inspector=root.RS8ReceiptTemplates,startAfter='',onStatus=()=>{},onCooldown=()=>{},onModel=()=>{}}={}){
   if(!file||!csrf)throw Error('Missing original file or session token.');
   const pdf=file.type==='application/pdf'||/\.pdf$/i.test(file.name);
   let reader=null,number=1;
   const errors=[];
   const check=()=>{if(!alive())throw Error('Scan cancelled.');};
   try{
     const st=await getStatus(csrf);check();onStatus(st);
     if(!st.available)throw Error('All AI Vision models are unavailable. Wait for cooldown or ask Admin to test connections.');
     if(pdf){
       progress('Checking all PDF pages…');reader=await openPdf(file);check();number=reader.numPages;
       if(!Number.isSafeInteger(number)||number<1||number>4)throw Error('Upload the complete PDF (up to four pages).');
     }
     // Every new document starts at the configured priority. A user-
     // initiated Scan again after an uncertain or incomplete result can
     // automatically rotate past the previous model; no manual choice.
     const previous=MODELS.indexOf(startAfter);
     const priority=previous<0?MODELS:[...MODELS.slice(previous+1),...MODELS.slice(0,previous+1)];
     for(const model of priority){
       check();
       const state=st.models?.find(m=>m.id===model);
       if(!state?.ready||state.trial_only===true){
         const seconds=cooldownSeconds(state);
         if(seconds)progress(label(model)+' is on cooldown ('+cooldownText(seconds)+'). Skipping…');
         continue;
       }
       let receivedResponse=false;
       try{
         onModel(model);progress('Extracting document using '+label(model)+'…');
         const make=()=>{
           const fd=data(csrf,'extract');fd.append('model',model);fd.append('source',source);fd.append('page_count',String(number));fd.append('document',file,file.name);
           // The shared cache is document-based. Explicit rescans and
           // fallbacks after a provider rejection must read the original.
           if(force||errors.length)fd.append('force','yes');return fd;
         };
         let response;
         const groq=model.startsWith('qwen/');
         if(groq&&pdf){
           // Read one physical page per request, preventing a multi-page
           // JSON response from exhausting the output ceiling. A scan ID
           // isolates partial batches in the server session.
           const scanId=root.crypto?.randomUUID?.()||(Date.now().toString(36)+'-'+Math.random().toString(36).slice(2)+'-pdf');
           for(let start=1;start<=number;start++){
             check();
             const fd=make();fd.append('page_start',String(start));fd.append('page_batch_size','1');fd.append('scan_id',scanId);
             progress('Preparing PDF page '+start+' of '+number+' for Groq…');
             const blob=await reader.renderPage(start);check();fd.append('page_'+start,blob,'page-'+start+'.jpg');
             progress('Groq Vision: reading page '+start+' of '+number+'…');
             response=await send(fd);
             receivedResponse=true;check();
             if(response.result){
               // Only a complete, existing verified cache may bypass all
               // pages in Auto. A new extraction must finish every page.
               if(start!==number&&!(start===1&&!errors.length&&!force&&response.cached===true))
                 throw Error('Groq returned a result before all PDF pages were processed.');
               break;
             }
             if(start===number||!response.partial||response.next_page!==start+1)
               throw Error('Groq did not confirm complete PDF page coverage.');
           }
         }else{
           response=await send(make());receivedResponse=true;
         }
         check();
         const result=response?.result;
         if(result?.page_count!==number)throw Error('AI page count does not match the original.');
         if((force||errors.length)&&(response.cached||result.model!==model))throw Error('AI response did not come from the active model.');
         const prepared=format(result,products,source,inspector);
         const imagePageReview=result.image_page_review??null;
         if(imagePageReview&&(pdf||!Number.isSafeInteger(imagePageReview.page)||!Number.isSafeInteger(imagePageReview.total)||imagePageReview.page<1||imagePageReview.total<2||imagePageReview.total>999||imagePageReview.page>imagePageReview.total))
           throw Error('Invalid image printed-page metadata. Scan the original again.');
         let independentMismatch=false,pdfVerification=null;
         if(reader?.readIndependent){
           try{pdfVerification=await reader.readIndependent(result,products);}catch(_){}
           check();
         }
         const reclassifiedHeaders=Array.isArray(result.reclassified_header_pages)?result.reclassified_header_pages:[];
         if(reclassifiedHeaders.length){
           // Never accept an AI's changed page label alone. The local PDF
           // verifier must confirm every reclassified page's actual header
           // geometry, repeated logo and empty body. A failure stops here,
           // rather than spending requests on other models.
           const verified=reader?.verifiedPackingHeaderPages?.(result.reference)||[];
           if(!pdf||result.type!=='packing_slip'||!Array.isArray(verified)||
              reclassifiedHeaders.some(n=>!Number.isSafeInteger(n)||n<2||n>number||result.page_counts?.[n-1]!==0||!verified.includes(n)))
             throw Error('Original PDF header-only continuation could not be verified. Check all pages.');
         }
         if((pdfVerification||reader?.readEvidence)&&Array.isArray(result.page_counts)&&result.page_counts.length===number){
           let evidence=pdfVerification?.pageCounts;
           if(!evidence){try{evidence=await reader.readEvidence(result.type);}catch(_){evidence=[];}}
           evidence=Array.isArray(evidence)?evidence:[];check();
           let adjusted=result.row_count;
           for(let i=0;i<number;i++)if(Number.isSafeInteger(evidence[i])&&(pdfVerification?evidence[i]>=0:evidence[i]>0)&&evidence[i]!==result.page_counts[i]){
             adjusted+=evidence[i]-result.page_counts[i];independentMismatch=true;
           }
           if(independentMismatch&&adjusted>0&&adjusted<=250)prepared.count={...prepared.count,count:adjusted,basis:'Independent embedded PDF table row evidence (review required)'};
         }
         // Original PDF text only corroborates metadata after successful AI
         // extraction. Never modify the authenticated AI transcription.
         let packingPdfHeaders=[];
         if(result.type==='packing_slip'&&reader?.readPackingDateHeaders){
           try{packingPdfHeaders=await reader.readPackingDateHeaders();}catch(error){}
           check();
         }
         const countMismatches=Array.isArray(result.count_mismatches)?result.count_mismatches:[];
         const pdfCountReconciled=countMismatches.length>0&&pdfVerification?.matches===true&&!independentMismatch&&pdfVerification.total===result.row_count;
         // The image's printed page number does not imply a row-count disagreement.
         const countReview=independentMismatch||(countMismatches.length>0&&!pdfCountReconciled);
         if(pdfCountReconciled)prepared.count={...prepared.count,count:pdfVerification.total,basis:'Verified against original digital PDF product rows',confidence:'high'};
         const candidate={...prepared,result,cached:!!response.cached,model:result.model||model,independentMismatch,packingPdfHeaders,countReview,countMismatches,pdfCountReconciled,imagePageReview,verifiedHeaderPages:reclassifiedHeaders,proofId:response.proof_id||''};
         // One usable extraction per upload. Page coverage, template and
         // identity must pass validation; at least one product name must
         // be readable. Missing quantities, unmatched products, unknown
         // units and count discrepancies stay in the existing review flow.
         // Do not call another provider merely to improve a reviewable draft.
         if(!prepared.parsed.rows.some(row=>row.sourceName.trim()))
           throw Error('AI could not read any product names.');
         return candidate;
       }catch(e){
         check();
         const detail=label(model)+': '+(e?.message||'AI request failed.');
         // A definite cooldown permits a new full-document attempt with
         // another model, even if a previous Groq page was completed. Never
         // combine partial responses from different providers. Never replay
         // ambiguous network outcomes or invalid/incomplete JSON.
         if(cooldownFailure(e)){
           onCooldown(model,e.retryAfter);check();
           errors.push(detail);
           progress(label(model)+' is on cooldown ('+cooldownText(e.retryAfter)+'). Switching to the next available AI…');
           continue;
         }
         if(!receivedResponse&&e?.kind==='unavailable'&&e.allowFailover===true){
           errors.push(detail);continue;
         }
         const stopped=Error(detail+' Scan stopped to protect your AI quota.');
         stopped.kind=e?.kind||'incomplete';
         stopped.scanModel=model;
         stopped.retryNext=true;
         throw stopped;
       }
     }
     // No provider prepared a usable draft. Never bypass the existing
     // source/page validation or fall back silently to non-AI extraction.
     throw Error('AI Vision could not prepare a reviewable document. '+(errors.length?errors.join(' | '):'No configured model was ready.'));
   }finally{try{await reader?.destroy?.();}catch(e){}}
 }
 root.RS8ReceiptAI={MODELS,label,request,data,status,activeStatus,format,extract,cooldownSeconds,cooldownText,cooldownFailure,modelStatus};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptAI;
})(typeof window!=='undefined'?window:globalThis);
