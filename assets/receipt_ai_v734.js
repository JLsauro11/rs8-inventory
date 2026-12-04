'use strict';
(function(root){
 const MODELS=['gemini-3.5-flash-lite','gemini-3.1-flash-lite','gemini-3.8-flash','qwen/qwen3.8-27b'];
 const norm=s=>String(s||'').normalize('NFKC').toLocaleLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim().replace(/\s+/g,' ');
 const label=id=>({'gemini-3.5-flash-lite':'Gemini 3.5 Flash Lite','gemini-3.1-flash-lite':'Gemini 3.1 Flash Lite','gemini-3.8-flash':'Gemini 3.8 Flash','qwen/qwen3.8-27b':'Groq Qwen 3.8 27B'})[id]||id;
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
 const shortWait=n=>Number.isFinite(n)&&n>0&&n<=65;
 const groqMinuteWait=m=>!!(m?.id?.startsWith('qwen/')&&m.health_verified===true&&m.reason==='Provider minute token quota exhausted'&&shortWait(m.retry_after));
 const manualEligible=m=>m?.ready===true||groqMinuteWait(m);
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
     send=request,getStatus=status,inspector=root.RS8ReceiptTemplates,wait=ms=>new Promise(r=>setTimeout(r,ms)),startAfter='',selectedModel=''}={}){
   if(!file||!csrf)throw Error('Missing original file or session token.');
   if(selectedModel&&!MODELS.includes(selectedModel))throw Error('Unknown AI model selection.');
   const pdf=file.type==='application/pdf'||/\.pdf$/i.test(file.name);
   let reader=null,number=1;
   const errors=[];
   const check=()=>{if(!alive())throw Error('Scan cancelled.');};
   try{
     const st=await getStatus(csrf);check();
     if(selectedModel){
       const selected=st.models?.find(m=>m.id===selectedModel);
       if(!manualEligible(selected))throw Error(label(selectedModel)+' is unavailable: '+(selected?.reason||'Not configured or ready')+'. Select another AI or check status.');
     }else if(!st.available)throw Error('All AI Vision models are unavailable. Ask Admin to check AI Vision configuration or retry after quota reset.');
     if(pdf){
       progress('Checking all PDF pages…');reader=await openPdf(file);check();number=reader.numPages;
       if(!Number.isSafeInteger(number)||number<1||number>4)throw Error('Upload the complete PDF (up to four pages).');
     }
     // Only an explicit retry can start after a previously rejected model.
     // Each NEW document always begins at the configured priority order.
     const previous=MODELS.indexOf(startAfter);
     // Explicit testing is single-model only, even for a known provider rejection.
     const priority=selectedModel?[selectedModel]:(previous<0?MODELS:[...MODELS.slice(previous+1),...MODELS.slice(0,previous+1)]);
     for(const model of priority){
       check();
       const state=st.models?.find(m=>m.id===model);
       if(selectedModel?!manualEligible(state):!state?.ready)continue;
       let receivedResponse=false;
       try{
         progress('Extracting document using '+label(model)+'…');
         const make=()=>{
           const fd=data(csrf,'extract');fd.append('model',model);fd.append('source',source);fd.append('page_count',String(number));fd.append('document',file,file.name);
           // The shared cache is document-based, not model-based. Explicit
           // selection must really test that provider rather than reuse another model's result.
           if(force||errors.length||selectedModel)fd.append('force','yes');return fd;
         };
         let response;
         const groq=model.startsWith('qwen/');
         // Wait only for a provider-reported exhausted minute with a known
         // reset. Auto continues skipping blocked models.
         let waitedForProvider=false;
         const waitForProvider=async seconds=>{
           waitedForProvider=true;
           progress('Groq: waiting '+seconds+' seconds for the provider token reset. No AI request was sent for this attempt.');
           await wait((seconds+1)*1000);check();
         };
         if(groq&&selectedModel&&groqMinuteWait(state))await waitForProvider(state.retry_after);
         const sendGroq=async(fd,continuation=false)=>{
           try{return await send(fd);}catch(e){
             const safeProvider=e?.kind==='unavailable'&&e.allowFailover===true&&e.providerMinuteQuota===true&&shortWait(e.retryAfter);
             // First-batch wait is allowed only for an explicitly selected
             // Groq and a confirmed provider-header pre-request limit. Never replay an
             // uncertain transport, provider rejection, or invalid AI result.
             if(safeProvider&&!waitedForProvider&&(selectedModel||continuation)){
               await waitForProvider(e.retryAfter);return send(fd);
             }
             // Preserve the existing bounded continuation-only provider quota retry.
             if(continuation&&!e.providerMinuteQuota&&e?.kind==='unavailable'&&e.allowFailover===true&&shortWait(e.retryAfter)){
               progress('Groq minute limit; retrying the continuation after '+e.retryAfter+' seconds…');await wait((e.retryAfter+1)*1000);check();return send(fd);
             }
             throw e;
           }
         };
         if(groq&&pdf){
           // Read one physical page per request, preventing a multi-page
           // JSON response from exhausting the output ceiling. A scan ID
           // isolates partial batches in the server session.
           const scanId=root.crypto?.randomUUID?.()||(Date.now().toString(36)+'-'+Math.random().toString(36).slice(2)+'-pdf');
           for(let start=1;start<=number;start++){
             check();if(start>1)waitedForProvider=false;
             const fd=make();fd.append('page_start',String(start));fd.append('page_batch_size','1');fd.append('scan_id',scanId);
             progress('Preparing PDF page '+start+' of '+number+' for Groq…');
             const blob=await reader.renderPage(start);check();fd.append('page_'+start,blob,'page-'+start+'.jpg');
             progress('Groq Vision: reading page '+start+' of '+number+'…');
             response=await sendGroq(fd,start>1);
             receivedResponse=true;check();
             if(response.result){
               // Only a complete, existing verified cache may bypass all
               // pages in Auto. A new extraction must finish every page.
               if(start!==number&&!(start===1&&!selectedModel&&response.cached===true))
                 throw Error('Groq returned a result before all PDF pages were processed.');
               break;
             }
             if(start===number||!response.partial||response.next_page!==start+1)
               throw Error('Groq did not confirm complete PDF page coverage.');
           }
         }else{
           response=await (groq?sendGroq(make()):send(make()));receivedResponse=true;
         }
         check();
         const result=response?.result;
         if(result?.page_count!==number)throw Error('AI page count does not match the original.');
         if(selectedModel&&(response.cached||result.model!==selectedModel))throw Error('AI response did not come from the selected model.');
         const prepared=format(result,products,source,inspector);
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
         const countReview=independentMismatch||(countMismatches.length>0&&!pdfCountReconciled);
         if(pdfCountReconciled)prepared.count={...prepared.count,count:pdfVerification.total,basis:'Verified against original digital PDF product rows',confidence:'high'};
         const candidate={...prepared,result,cached:!!response.cached,model:result.model||model,independentMismatch,packingPdfHeaders,countReview,countMismatches,pdfCountReconciled,verifiedHeaderPages:reclassifiedHeaders,proofId:response.proof_id||''};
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
         // Do not automatically submit an already answered document to
         // another provider. Server-side validation errors also arrive here
         // as HTTP 422; a network/endpoint error has an uncertain outcome.
         if(!selectedModel&&!receivedResponse&&e?.kind==='unavailable'&&e.allowFailover===true){
           errors.push(detail);continue;
         }
         const stopped=Error(detail+' Scan stopped to protect your AI quota.');
         stopped.kind=e?.kind||'incomplete';
         stopped.scanModel=model;
         stopped.retryNext=!selectedModel;
         throw stopped;
       }
     }
     // No provider prepared a usable draft. Never bypass the existing
     // source/page validation or fall back silently to non-AI extraction.
     throw Error('AI Vision could not prepare a reviewable document. '+(errors.length?errors.join(' | '):'No configured model was ready.'));
   }finally{try{await reader?.destroy?.();}catch(e){}}
 }
 root.RS8ReceiptAI={MODELS,label,request,data,status,format,extract,groqMinuteWait,manualEligible};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptAI;
})(typeof window!=='undefined'?window:globalThis);
