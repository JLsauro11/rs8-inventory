'use strict';
/* Receipt-assisted encoding. OCR drafts data, but no inventory is posted by JS.
 * All sources, packaging, quantities and receipts are independently revalidated by PHP.
 */
document.addEventListener('DOMContentLoaded', () => {
 const normalize=v=>String(v||'').normalize('NFKC').toLocaleLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim().replace(/\s+/g,' ');
 const integer=v=>{let str=String(v??'').trim().replace(/,/g,'');return /^[1-9]\d*$/.test(str)&&Number(str)<=999999999?Number(str):null;};
 function loadScript(url){return new Promise((resolve,reject)=>{
   const old=document.querySelector(`script[data-rs8-lib="${url}"]`);
   if(old){
     if(old.dataset.loaded==='yes'){resolve();return;}
     if(old.dataset.failed==='yes')old.remove();
     else{
       old.addEventListener('load',resolve,{once:true});
       old.addEventListener('error',()=>reject(new Error('Document engine library failed to load. Retry when online.')),{once:true});
       return;
     }
   }
   const el=document.createElement('script');el.src=url;el.async=true;el.dataset.rs8Lib=url;
   el.onload=()=>{el.dataset.loaded='yes';resolve();};el.onerror=()=>{el.dataset.failed='yes';el.remove();reject(new Error('Document OCR engine is unavailable. Upload and Take photo are blocked until it is restored.'));};
   document.head.appendChild(el);
 });}
 async function pdfText(file,status,products,selectedType){
   const url='https://cdn.jsdelivr.net/npm/pdfjs-dist@3.11.174/build/pdf.min.js';
   await loadScript(url);const pdfjs=window.pdfjsLib;
   if(!pdfjs)throw new Error('PDF reader is unavailable.');
   pdfjs.GlobalWorkerOptions.workerSrc='https://cdn.jsdelivr.net/npm/pdfjs-dist@3.11.174/build/pdf.worker.min.js';
   const pdf=await pdfjs.getDocument({data:new Uint8Array(await file.arrayBuffer())}).promise;
   if(pdf.numPages>4)throw new Error('Multi-page PDF exceeds four pages. Split it into smaller receipts for verification.');
   let text='';let usedOcr=false;const pageWords=[],pages=[],readabilityWarnings=[];
   for(let pageNo=1;pageNo<=pdf.numPages;pageNo++){
     status(`Reading PDF page ${pageNo} of ${pdf.numPages}…`);
     const page=await pdf.getPage(pageNo);const content=await page.getTextContent();
     const lines=new Map();
     for(const item of content.items||[]){if(!item.str?.trim())continue;
       const key=Math.round((item.transform?.[5]??0)/4)*4;
       if(!lines.has(key))lines.set(key,[]);lines.get(key).push({x:item.transform?.[4]??0,str:item.str});}
     const sorted=Array.from(lines).sort((a,b)=>b[0]-a[0]).map(([,items])=>items.sort((a,b)=>a.x-b.x).map(x=>x.str).join(' '));
     const pageText=sorted.join('\n');
     if(pageText.trim().length>=80||window.RS8ReceiptInvoice?.isSummaryOnlyPage(pageText)){
       text+=pageText+'\n';
       // Keep PDF text bounding boxes so Quantity/Units/Shipped can be counted
       // as document table cells instead of relying on OCR row names.
       const viewport=page.getViewport({scale:1});const height=viewport.height;
       const positioned=[],cells=[];
       for(const cell of content.items||[]){
         const raw=String(cell.str||'');if(!raw.trim())continue;
         const x=Number(cell.transform?.[4]??0),y=height-Number(cell.transform?.[5]??0);
         const w=Math.max(1,Number(cell.width??raw.length*7));
         const fontH=Math.max(7,Math.abs(Number(cell.transform?.[3]??cell.height??12)));
         cells.push({text:raw,x0:x,x1:x+w,y,h:fontH});
         for(const match of raw.matchAll(/\S+/g)){
           const start=match.index/Math.max(1,raw.length),end=(match.index+match[0].length)/Math.max(1,raw.length);
           positioned.push({text:match[0],confidence:100,bbox:{x0:x+w*start,x1:x+w*end,y0:y-fontH/2,y1:y+fontH/2}});
         }
       }
       pageWords.push(positioned);pages.push({text:pageText,words:positioned,cells,digital:true,width:viewport.width,height});continue;
     }
     usedOcr=true;
     await ensureOcr();
     const viewport=page.getViewport({scale:1.8});const canvas=document.createElement('canvas');
     canvas.width=Math.ceil(viewport.width);canvas.height=Math.ceil(viewport.height);
     await page.render({canvasContext:canvas.getContext('2d'),viewport}).promise;
     const scanned=(await recognize(canvas)).data;
     let chosen=scanned,enhanced=null;
     const processor=window.RS8ReceiptPreprocess;
     if(processor){
       try{
         status(`Enhancing scanned PDF page ${pageNo} before comparing OCR results…`);
         enhanced=await processor.enhance(canvas);
         const second=(await recognize(enhanced.canvas)).data;
         const compared=processor.selectBest([{name:'original',data:scanned},{name:'enhanced',data:second}],{
           parser:window.RS8ReceiptParser,spatial:window.RS8ReceiptSpatial,
           counter:window.RS8ReceiptColumnCount,reference:window.RS8ReceiptReference,
           products,documentType:selectedType||'invoice'});
         chosen=compared.best.data;
         readabilityWarnings.push(`Page ${pageNo}: compared original and enhanced OCR; selected ${compared.best.name} reading (manual review still required).`);
       }catch(error){readabilityWarnings.push(`Page ${pageNo}: enhanced scan unavailable; original OCR retained. ${error.message}`);}
       finally{if(enhanced?.canvas){enhanced.canvas.width=0;enhanced.canvas.height=0;}}
     }
     const result=window.RS8ReceiptImageQuality?.evaluateOcr(chosen);
     if(result?.level==='review')readabilityWarnings.push(`Page ${pageNo}: ${result.message}`);
     text+=chosen.text+'\n';const positioned=window.RS8ReceiptColumnCount?.asWords(chosen)||[];pageWords.push(positioned);pages.push({text:chosen.text,words:positioned,digital:false});
     canvas.width=0;canvas.height=0;
   }
   // Verify candidates against actual PDF pixels. Keep uncertain pages
   // unclassified, so the original missing-table validation still applies.
   const spatial=window.RS8ReceiptSpatial;
   const emptyCandidates=spatial?.packingHeaderOnlyCandidates?.(pages)||[];
   async function raster(pageIndex){
     const source=await pdf.getPage(pageIndex+1),viewport=source.getViewport({scale:1});
     const canvas=document.createElement('canvas');
     canvas.width=Math.ceil(viewport.width);canvas.height=Math.ceil(viewport.height);
     const context=canvas.getContext('2d',{willReadFrequently:true});
     try{
       if(!context||canvas.width<1||canvas.height<1||canvas.width*canvas.height>4000000)throw new Error('PDF page dimensions cannot be verified.');
       await source.render({canvasContext:context,viewport,background:'#ffffff'}).promise;
       return {width:canvas.width,height:canvas.height,data:context.getImageData(0,0,canvas.width,canvas.height).data};
     }finally{canvas.width=0;canvas.height=0;}
   }
   for(const candidate of emptyCandidates){
     status('Verifying header-only PDF page '+(candidate.index+1)+' of '+pdf.numPages+'…');
     try{
       const original=await raster(candidate.source),extra=await raster(candidate.index);
       pages[candidate.index].headerOnlyVerified=original.width===extra.width&&original.height===extra.height&&spatial.packingHeaderOnlyRaster(original.data,extra.data,extra.width,extra.height,candidate);
     }catch(error){pages[candidate.index].headerOnlyVerified=false;}
   }
   if(usedOcr)status('Scanned PDF pages were processed using OCR. Carefully verify all values.');
   return {text,pageWords,pages,readabilityWarnings};
 }
 async function ensureOcr(){
   if(!window.Tesseract)await loadScript('https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js');
   if(!window.Tesseract)throw new Error('OCR is unavailable in this browser.');
 }
 // A fully initialized, functioning OCR worker is required before a new
 // source may be selected. Language files and engine initialization can fail
 // despite a browser reporting that the internet is online.
 let workerPromise=null,workerInstance=null,workerProgress=null;
 async function ensureVisionReady(){
   if(navigator.onLine===false)throw new Error('Device is offline. Upload and Take photo require a working document OCR engine.');
   if(workerInstance)return workerInstance;
   if(!workerPromise)workerPromise=(async()=>{
     await ensureOcr();
     if(typeof window.Tesseract?.createWorker!=='function')throw new Error('OCR engine is not supported in this browser.');
     const worker=await window.Tesseract.createWorker('eng',1,{logger:entry=>{if(workerProgress)workerProgress(entry);}});
     try{
       // Health-check actual recognition, not merely the presence of JS files.
       const probe=document.createElement('canvas');probe.width=220;probe.height=76;
       const cx=probe.getContext('2d');cx.fillStyle='white';cx.fillRect(0,0,220,76);
       cx.fillStyle='#111';cx.font='bold 34px Arial';cx.fillText('RS8 2026',8,52);
       const proof=await worker.recognize(probe);probe.width=0;probe.height=0;
       if(!proof?.data || typeof proof.data.text!=='string')throw Error('OCR initialization did not return valid recognition data.');
       workerInstance=worker;return worker;
     }catch(error){await worker.terminate().catch(()=>{});throw error;}
   })().catch(error=>{workerPromise=null;workerInstance=null;throw error;});
   return workerPromise;
 }
   let recognitionQueue=Promise.resolve();
   async function recognize(image,progress,psm){
     const run=async()=>{
       const worker=await ensureVisionReady();workerProgress=typeof progress==='function'?progress:null;
       let changed=false;
       try{
         if(psm){await worker.setParameters({tessedit_pageseg_mode:String(psm)});changed=true;}
         const result=await worker.recognize(image);
         if(!result?.data || typeof result.data.text!=='string')throw Error('OCR returned invalid results. Retake or retry.');
         return result;
       }finally{
         if(changed)await worker.setParameters({tessedit_pageseg_mode:'6'}).catch(()=>{});
         workerProgress=null;
       }
     };
     const task=recognitionQueue.then(run,run);
     recognitionQueue=task.then(()=>{},()=>{});
     return task;
   }
 window.addEventListener('pagehide',()=>{if(workerInstance)void workerInstance.terminate().catch(()=>{});workerInstance=null;workerPromise=null;});
 for(const widget of document.querySelectorAll('[data-rs8-receipt-widget]')) {
  const form=widget.closest('form'), direction=widget.dataset.rs8ReceiptDirection;
  if(!form)continue;
  const file=widget.querySelector('[data-rs8-receipt-file]');
  const chooseFile=widget.querySelector('[data-rs8-choose-file]'),openCamera=widget.querySelector('[data-rs8-open-camera]');
  const visionStatus=widget.querySelector('[data-rs8-vision-status]');
  let sourceMethod='upload',templateApproved=false,detectedTemplate=null,scanner=null;
  function setVisionStatus(state,message){
    if(visionStatus){
      visionStatus.dataset.state=state;
      visionStatus.hidden=state!=='error';
      visionStatus.textContent=state==='error'?message:'';
    }
  }
  async function checkVision(){
    setVisionStatus('checking','Starting and testing document OCR…');
    chooseFile.disabled=true;openCamera.disabled=true;
    try{
      await ensureVisionReady();
      setVisionStatus('ready','Document OCR engine ready · automatic scan and review enabled.');
    }catch(error){
      setVisionStatus('error',error.message||'Document OCR not available.');
      throw error;
    }finally{chooseFile.disabled=false;openCamera.disabled=false;}
  }
  window.addEventListener('offline',()=>{scanner?.stop();templateApproved=false;invalidate();setVisionStatus('error','Offline: Upload / Take photo and scanned verification are disabled.');});
  window.addEventListener('online',()=>{setVisionStatus('idle','Connection restored. OCR will be rechecked on the next action.');});
  const docType=widget.querySelector('[data-rs8-receipt-type]'),ref=widget.querySelector('[data-rs8-receipt-ref]');
  const statusEl=widget.querySelector('[data-rs8-receipt-status]');
  const ocr=widget.querySelector('[data-rs8-ocr-text]');
  const ocrSnapshot=widget.querySelector('[data-rs8-ocr-snapshot]');
  // This input belongs to the normal Receiving/Releasing form, not only the
  // product-request draft flow. No OCR text is invented; save only actual scan text.
  const syncReviewedOcr=()=>{if(ocrSnapshot)ocrSnapshot.value=(ocr?.value||'').slice(0,60000);};
  const section=widget.querySelector('[data-rs8-receipt-review]'),items=widget.querySelector('[data-rs8-review-rows]');
  const tmpl=widget.querySelector('[data-rs8-review-template]');
  const confirmed=widget.querySelector('[data-rs8-review-confirm]');
  const draftConfirmed=widget.querySelector('[data-rs8-draft-confirm]');
  const transactionAttestation=widget.querySelector('[data-rs8-transaction-attestation]');
  const applied=widget.querySelector('[data-rs8-receipt-applied]');
  const verified=widget.querySelector('[data-rs8-receipt-verified]');
  const audit=widget.querySelector('[data-rs8-receipt-audit]');
  const refHint=widget.querySelector('[data-rs8-ref-hint]');
  const uploadDate=widget.querySelector('[data-rs8-upload-document-date]');
  const uploadDateHint=widget.querySelector('[data-rs8-upload-date-hint]');
  const uploadDateDisplay=widget.querySelector('[data-rs8-upload-document-date-display]');
  const manualTimePanel=widget.querySelector('[data-rs8-time-confirm]');
  const manualTimeInput=widget.querySelector('[data-rs8-time-date]');
  const manualTimeAttest=widget.querySelector('[data-rs8-time-attest]');
  const documentDateSource=widget.querySelector('[data-rs8-date-source]');
  const docTypeDisplay=widget.querySelector('[data-rs8-receipt-type-display]');
  const docTypeHint=widget.querySelector('[data-rs8-type-hint]');
  let typeScanAttempted=false,dateScanAttempted=false;
  function renderDocumentType(){
    const labels={invoice:'Sales Invoice',packing_slip:'Packing Slip'};
    const valid=!!labels[docType.value];
    if(ref)ref.placeholder=docType.value==='packing_slip'?'e.g. IF004991':
      (detectedTemplate?.variant==='printed_delivery'?'e.g. INV-RDSPD-003041':
        (ref.value.trim().toUpperCase().startsWith('INV-RS8-')?'e.g. INV-RS8-12345678901':'e.g. INV-RDSPD-003041 or INV-RS8-12345678901'));
    if(docTypeDisplay){docTypeDisplay.textContent=valid?(detectedTemplate?.variant==='printed_delivery'?'Printed Delivery Form (Invoice)':labels[docType.value]):(typeScanAttempted?'Detection failed — re-scan':'Waiting for document scan');docTypeDisplay.classList.toggle('is-pending',!valid);}
    if(docTypeHint){docTypeHint.textContent=valid?(detectedTemplate?.variant==='printed_delivery'?'Printed Delivery Form: INV-RDSPD- is fixed. Verify only the unique numeric suffix against the original.':(docType.value==='invoice'?'RS8 Sales Invoice: keep the exact printed INV-RDSPD- or INV-RS8- prefix, and verify every suffix digit.':'Automatically recognized from scanned document. Not editable.')):'Type will be detected from the document layout and official number.';docTypeHint.classList.toggle('is-review',!valid);}
  }
  const dateForInput=iso=>/^20\d{2}-\d{2}-\d{2}$/.test(iso||'')?iso.slice(5,7)+'/'+iso.slice(8,10)+'/'+iso.slice(0,4):'';
  function renderDocumentDate(){
    const valid=/^20\d{2}-\d{2}-\d{2}$/.test(uploadDate?.value||'');
    // Unlock the SINGLE document-date field only after a recognized OCR scan
    // fails to read its date. A new scan and resumed approved drafts stay locked.
    const failedDate=!!(manualTimePanel&&!manualTimePanel.hidden &&
      templateApproved && !stagedDocument && docType.value);
    if(manualTimeInput){
      manualTimeInput.hidden=!failedDate;
      manualTimeInput.disabled=!failedDate;
      manualTimeInput.setAttribute('aria-required',String(failedDate));
    }
    if(uploadDateDisplay){
      const iso=uploadDate?.value||'';
      uploadDateDisplay.hidden=failedDate;
      uploadDateDisplay.textContent=valid?`${iso.slice(5,7)}/${iso.slice(8,10)}/${iso.slice(0,4)}`:(dateScanAttempted?'Detection failed — re-scan':'Waiting for document scan');
      uploadDateDisplay.classList.toggle('is-pending',!valid);
    }
  }
  function fillDocumentDate(text){
    if(!uploadDate || !window.RS8ReceiptDate)return;
    dateScanAttempted=!!text.trim();
    if(!docType.value){
      uploadDate.value='';if(manualTimePanel)manualTimePanel.hidden=true;
      renderDocumentDate();return;
    }
    const found=window.RS8ReceiptDate.extractDocumentDate(text,docType.value,ref.value,{focusedHeader:detectedTemplate?.variant==='printed_delivery'?'':softHeaderDateEvidence});
    const printed=detectedTemplate?.variant==='printed_delivery'&&sourceMethod==='camera';
    const fallbackAllowed=!found.value&&templateApproved&&!stagedDocument&&
      (docType.value==='invoice'||docType.value==='packing_slip');
    if(manualTimePanel){
      manualTimePanel.hidden=!fallbackAllowed;
      const heading=manualTimePanel.querySelector('.rs8-time-confirm-title strong');
      const tagline=manualTimePanel.querySelector('.rs8-time-confirm-title>span');
      const hint=manualTimePanel.querySelector('.rs8-time-confirm-help');
      const attestText=manualTimePanel.querySelector('.rs8-time-attest-text');
      if(heading)heading.textContent=printed?'TIME date unreadable by OCR':'Document date unreadable by OCR';
      if(tagline)tagline.textContent='Enter the date from the original document above';
      if(hint)hint.textContent=printed?'Read the exact date beside TIME on the printed Delivery Form. Do not copy DUE DATE.':
        'Read the issue/document date immediately below the official reference on the original '+(docType.value==='packing_slip'?'Packing Slip, directly below TO-RS8 or TO-RDSPD.':'Sales Invoice.');
      if(attestText)attestText.textContent=printed?'I personally verified this date beside TIME on the original, not DUE DATE.':
        'I personally verified this document date against the original source.';
    }
    const confirmedDate=fallbackAllowed&&manualTimeAttest?.checked?
      window.RS8ReceiptDate.isoDate(String(manualTimeInput?.value||'')):'';
    uploadDate.value=found.value||confirmedDate||'';
    if(documentDateSource)documentDateSource.value=confirmedDate?(printed?'manual_time':'manual_document'):'ocr';
    renderDocumentDate();
    if(uploadDateHint){
      uploadDateHint.textContent=found.value?
        `Detected ${found.value} from the ${found.source || (docType.value==='invoice'?'Invoice header':'Packing Slip header')}. Compare with the original.`:
        confirmedDate?`Document date ${confirmedDate} was confirmed from the original by the operator (not read by OCR).`:
        printed?'OCR could not read the printed TIME date. Enter it above and confirm from the original. Never use DUE DATE.':
        'OCR could not read the document date. Enter the exact date above and verify it against the original source.';
      uploadDateHint.classList.toggle('is-review',!found.value||found.confidence!=='high');
    }
    if(!uploadDate.value)invalidate();
  }
  for(const control of [manualTimeInput,manualTimeAttest])control?.addEventListener('change',()=>{
    if(control===manualTimeInput){
      const valid=window.RS8ReceiptDate?.isoDate(manualTimeInput.value);
      if(valid)manualTimeInput.value=dateForInput(valid);
    }
    confirmed.checked=false;invalidate();
    if(ocr.value.trim()&&templateApproved&&docType.value){
      fillDocumentDate(ocr.value+'\n'+referenceSupplement);
      if(documentDateSource?.value.startsWith('manual_')&&uploadDate?.value&&items.querySelector('[data-rs8-review-row]'))
        status('Date confirmed from the original document. Review and match every detected item and quantity before submitting.');
    }
  });
  const nameDisplay=widget.querySelector('[data-rs8-file-name]');
  const uploadTile=widget.querySelector('[data-rs8-choose-file]');
  const qualityPanel=widget.querySelector('[data-rs8-image-quality]');
  const qualityTitle=widget.querySelector('[data-rs8-quality-title]');
  const qualityDetail=widget.querySelector('[data-rs8-quality-detail]');
  const qualityStats=widget.querySelector('[data-rs8-quality-stats]');
  const comparisonPanel=widget.querySelector('[data-rs8-ocr-comparison]');
  const comparisonTitle=widget.querySelector('[data-rs8-ocr-comparison-title]');
  const comparisonDetails=widget.querySelector('[data-rs8-ocr-comparison-details]');
  function showComparison(title,details){
    if(!comparisonPanel)return;
    comparisonPanel.hidden=!title;
    if(comparisonTitle)comparisonTitle.textContent=title||'';
    if(comparisonDetails)comparisonDetails.textContent=details||'';
  }
  let imageQualityBlocked=false,photoPreflight=null;
  const imageQuality=window.RS8ReceiptImageQuality;
  function showQuality(result){
    if(!qualityPanel)return;
    if(!result){qualityPanel.hidden=true;qualityPanel.dataset.level='';return;}
    qualityPanel.hidden=false;qualityPanel.dataset.level=result.level||'review';
    if(qualityTitle)qualityTitle.textContent=result.headline||'Document quality check';
    if(qualityDetail)qualityDetail.textContent=(result.messages||[]).join(' ');
    if(qualityStats)qualityStats.textContent=result.metrics?
      `${result.metrics.width} x ${result.metrics.height} pixels | Focus and contrast pre-check`:'';
  }
  const recognizedDetails=widget.querySelector('[data-rs8-text-details]');
  const docLineCount=widget.querySelector('[data-rs8-document-line-count]');
  const countSource=widget.querySelector('[data-rs8-count-source]');
  const reconcileStatus=widget.querySelector('[data-rs8-reconcile-status]');
  const jumpUnverified=widget.querySelector('[data-rs8-next-unverified]');
  let lastUnverifiedJump=-1;
  const unresolvedRows=()=>Array.from(items.querySelectorAll('[data-rs8-review-row]'))
    .filter(row=>row.dataset.invalid==='yes'||!row.querySelector('[data-rs8-review-product]')?.value);
  jumpUnverified?.addEventListener('click',()=>{
    const outstanding=unresolvedRows();if(!outstanding.length)return;
    lastUnverifiedJump=(lastUnverifiedJump+1)%outstanding.length;
    const row=outstanding[lastUnverifiedJump];
    row.scrollIntoView({behavior:'smooth',block:'center'});
    const product=row.querySelector('[data-rs8-review-product]');
    const qty=row.querySelector('[data-rs8-review-source-qty]');
    const unit=row.querySelector('[data-rs8-review-unit]');
    const factor=row.querySelector('[data-rs8-review-factor]');
    const target=!product?.value?product:!qty?.value?qty:!unit?.value?unit:
      (unit?.value==='box'&&!factor?.value?factor:unit);
    window.setTimeout(()=>target?.focus({preventScroll:true}),100);
    row.classList.remove('rs8-unverified-jump');void row.offsetWidth;
    row.classList.add('rs8-unverified-jump');
  });
  const reconcileLabel=widget.querySelector('[data-rs8-count-label]');
  const reconcilePanel=widget.querySelector('[data-rs8-reconciliation]');
  const pageWarning=widget.querySelector('[data-rs8-page-warning]');
  let detectedRowCount=0,referenceSupplement='',qualityNotice='',incompletePages=false;
  let spatialDraft=null,spatialSignature='',columnDraft=null,columnSignature='',invoiceDraft=null,invoiceSignature='',countManuallyEdited=false;
  let printedTableText='',printedTableSignature='',softHeaderDateEvidence='';
  let shipToWords=[],shipToSignature='',printedCustomerEdited=false,settingCustomer=false;
  const customerField=form.querySelector('[data-rs8-customer-upload]');
  customerField?.addEventListener('input',()=>{
    // Only photographed printed Delivery Forms expose a correction field;
    // real-world print/photo OCR often drops a few letters from the recipient.
    if(settingCustomer || customerField.readOnly)return;
    printedCustomerEdited=true;
    customerField.dataset.rs8ShiptoValid=customerField.value.trim()?'yes':'no';
    invalidate();
  });
  function fillShipToCustomer(){
    if(direction!=='outbound')return;
    const input=customerField;
    if(!input)return;
    const printed=detectedTemplate?.variant==='printed_delivery';
    input.readOnly=!printed;
    const found=window.RS8ReceiptShipTo?.extract(ocr.value,ocr.value===shipToSignature?shipToWords:[],docType.value)||{value:''};
    if(!printed || !printedCustomerEdited)input.value=found.value||'';
    input.dataset.rs8ShiptoValid=input.value.trim()?'yes':'no';
    const hint=form.querySelector('[data-rs8-customer-hint]');
    if(hint){
      hint.textContent=printed?
        'Printed Delivery Form: OCR may distort the Ship To name. Check it against the physical document and correct it here before verifying.' :
        (found.value?'Detected from the first line beneath Ship To. Verify the name against the document.':
        (ocr.value.trim()?'Ship To customer name was not recognized. Re-scan a clearer complete document.':'Customer Name will come from the first line under Ship To.'));
      hint.classList.toggle('is-error',!printed&&!!ocr.value.trim()&&!found.value);
    }
    settingCustomer=true;input.dispatchEvent(new Event('input',{bubbles:true}));settingCustomer=false;
  }
  const refHelpers=window.RS8ReceiptReference;
  function invoiceReferenceValid(value){
    // Soft Invoice: either OBSERVED family. Printed Delivery Form: RDSPD only.
    return refHelpers?.isInvoiceReference?.(value,{printed:detectedTemplate?.variant==='printed_delivery'}) || false;
  }
  function invoiceReferenceRule(){
    return detectedTemplate?.variant==='printed_delivery'?
      'Printed Delivery Form requires INV-RDSPD- and the exact 4-12 printed digits.':
      'Sales Invoice requires the exact printed INV-RDSPD- or INV-RS8- prefix and its complete 4-12 digit suffix.';
  }
  let referenceEdited=false,scanSequence=0;
  const requestArea=widget.querySelector('[data-rs8-request-area]');
  const resumeNode=document.getElementById('rs8-intake-resume');
  let resume=null;
  if(resumeNode){try{const candidate=JSON.parse(resumeNode.textContent);if(candidate.direction===direction)resume=candidate;}catch(error){statusEl.textContent='Saved draft could not be restored. Reload or contact Admin.';}}
  const stagedDocument=!!resume;
  const legacyUndatedOutboundDraft=stagedDocument&&direction==='outbound'&&!resume.form?.expected_date;
  ref.addEventListener('input',()=>{
    referenceEdited=true;
    // Only the numeric suffix varies on printed Delivery Forms. Staff may
    // paste/type the digits alone; never alter a digit or accept another prefix.
    if(detectedTemplate?.variant==='printed_delivery' && /^[0-9]{4,12}$/.test(ref.value.trim())){
      ref.value='INV-RDSPD-'+ref.value.trim();
    }
    const valid=docType.value!=='invoice'||invoiceReferenceValid(ref.value);
    refHint.textContent=valid?'Manually edited: compare the full official prefix and every digit with the original.':invoiceReferenceRule();
    refHint.classList.toggle('rs8-reference-review',!valid);
    if(ocr.value.trim())fillDocumentDate(ocr.value+'\n'+referenceSupplement);
    invalidate();
  });
  function detectDocumentType(text){
    if(!refHelpers)return '';
    const invoice=refHelpers.extractReference(text,'invoice');
    const packing=refHelpers.extractReference(text,'packing_slip');
    // Mixed documents or conflicting IDs must not silently default to Invoice.
    if((invoice?.value&&packing?.value)||invoice?.ambiguous||packing?.ambiguous)return '';
    return refHelpers.guessDocumentType(text)||(packing?.value?'packing_slip':invoice?.value?'invoice':'');
  }
  function fillDocumentReference(text){
    if(!refHelpers)return;
    const inferredType=detectDocumentType(text)||((templateApproved&&!stagedDocument)?detectedTemplate?.type||'':'');
    typeScanAttempted=!!text.trim();
    const changed=docType.value!==inferredType;
    docType.value=inferredType;
    renderDocumentType();
    if(changed){
      invalidate();confirmed.checked=false;
      if(uploadDate)uploadDate.value='';
      renderDocumentDate();
      for(const row of items.children)refreshRow(row);
    }
    if(!inferredType){
      refHint.textContent='Document Type could not be detected reliably. Re-scan the Invoice or Packing Slip; OCR-based Apply is blocked.';
      refHint.classList.add('rs8-reference-review');
      if(!referenceEdited)ref.value='';
      return;
    }
    const result=refHelpers.extractReference(text,inferredType);
    if(result.ambiguous){refHint.textContent='Conflicting numeric suffixes detected. Never guess; retake a clear photo of the printed reference.';refHint.classList.add('rs8-reference-review');if(!referenceEdited)ref.value='';return;}
    if(!result.value){refHint.textContent=inferredType==='invoice'?'Invoice prefix or full suffix unreadable. Re-scan or verify the complete number (including INV-RDSPD- or INV-RS8-) against the original.':'Reference was not reliably detected. Check or correct the official number against the original.';refHint.classList.add('rs8-reference-review');if(!referenceEdited)ref.value='';return;}
    if(!referenceEdited || !ref.value.trim()){
      ref.value=result.value;referenceEdited=false;refHint.classList.toggle('rs8-reference-review',result.confidence!=='high');
      refHint.textContent=inferredType==='invoice'?`Detected ${result.value} (suffix ${result.suffix}). Verify the exact prefix and all digits against the original before submitting.`:'Auto-filled: '+result.value+' · verify against the source before submitting.';
      renderDocumentType();
    }else refHint.textContent='OCR found '+result.value+' · kept your corrected reference. Double-check both.';
  }

  // v6.26: Upload verified lines belong only to Upload method. Manual Input has
  // its own separate visible lines and can never receive copied OCR products.
  const lines=document.getElementById(direction==='receiving'?'receiving-upload-lines':'outbound-lines');
  const lineTemplate=document.getElementById(direction==='receiving'?'receiving-line-template':'outbound-line-template');
  const status=(message,isError=false)=>{
    statusEl.hidden=false;statusEl.textContent=message;statusEl.classList.toggle('rs8-receipt-error',!!isError);
    // Keep the original error state for readiness checks and screen readers,
    // but present user-facing errors immediately rather than far down the form.
    const promoted=!!isError&&!!window.RS8EntryFeedback?.error;
    statusEl.classList.toggle('rs8-feedback-promoted',promoted);
    // A newly raised scan/validation error after confirmation invalidates it.
    if(isError && verified.value==='yes')invalidate();
    widget.dispatchEvent(new CustomEvent('rs8:receipt-status-changed',{bubbles:true,detail:{error:!!isError}}));
    if(promoted)void window.RS8EntryFeedback.error(message,{form,title:'Please check your entry'});
  };
  const pagesVerified=widget.querySelector('[data-rs8-pages-verified]');
  const metadata=widget.querySelector('[data-rs8-document-metadata]');
  const scanAgain=widget.querySelector('[data-rs8-scan]');
  function invalidate(){
    verified.value='';audit.value='';if(pagesVerified)pagesVerified.value='';applied.hidden=true;
    // Draft verification is independent from final stock-transaction verification.
    if(draftConfirmed)draftConfirmed.checked=false;
    if(confirmed.checked)confirmed.checked=false;
    // Previously applied items become stale after ANY source/quantity/match change.
    // Do not leave an old verified payload or success notice in the Upload route.
    {
      lines?.replaceChildren();
      widget.dispatchEvent(new CustomEvent('rs8:receipt-invalidated',{bubbles:true}));
    }
  }
  // Reset is more than form.reset(): clear dynamic OCR rows, file inputs and all
  // in-memory scan data; invalidate pending async scans so old results stay gone.
  function clearReceipt(){
    if(stagedDocument)return; // an approved request remains on the server
    scanSequence++;
    file.value='';sourceMethod='upload';templateApproved=false;detectedTemplate=null;printedCustomerEdited=false;
    const nameDisplay=widget.querySelector('[data-rs8-file-name]');
    if(nameDisplay)nameDisplay.textContent='Invoice / Packing Slip · Max 10 MB';
    const uploadTile=widget.querySelector('[data-rs8-choose-file]');
    uploadTile?.classList.remove('is-selected');
    if(scanAgain){scanAgain.hidden=true;scanAgain.disabled=false;}
    if(metadata)metadata.hidden=true;
    if(section)section.hidden=true;
    items.replaceChildren();
    refreshAutomaticBinFeedback();
    if(lines)lines.replaceChildren();
    if(requestArea)requestArea.hidden=true;
    ocr.value='';syncReviewedOcr();ref.value='';docType.value='';
    if(uploadDate)uploadDate.value='';
    typeScanAttempted=false;dateScanAttempted=false;
    referenceEdited=false;referenceSupplement='';qualityNotice='';
    incompletePages=false;imageQualityBlocked=false;photoPreflight=null;
    spatialDraft=null;spatialSignature='';columnDraft=null;columnSignature='';invoiceDraft=null;invoiceSignature='';printedTableText='';printedTableSignature='';shipToWords=[];shipToSignature='';
    if(manualTimePanel)manualTimePanel.hidden=true;
    if(manualTimeInput)manualTimeInput.value='';if(manualTimeAttest)manualTimeAttest.checked=false;
    if(documentDateSource)documentDateSource.value='ocr';
    detectedRowCount=0;countManuallyEdited=false;
    if(docLineCount)docLineCount.value='';
    if(countSource){countSource.textContent='';countSource.hidden=true;}
    if(reconcileLabel)reconcileLabel.textContent='0 scanned';
    if(reconcileStatus)reconcileStatus.textContent='';
    if(reconcilePanel)reconcilePanel.classList.remove('is-complete','is-unresolved');
    if(pageWarning){pageWarning.hidden=true;pageWarning.textContent='';}
    confirmed.checked=false;
    if(refHint){refHint.textContent='Auto-detected after upload or photo. Confirm against the original.';refHint.classList.remove('rs8-reference-review');}
    if(uploadDateHint){uploadDateHint.textContent='Detected automatically from the source document.';uploadDateHint.classList.remove('is-review');}
    renderDocumentType();renderDocumentDate();
    fillShipToCustomer();
    showQuality(null);showComparison(null,'');
    if(recognizedDetails)recognizedDetails.open=false;
    const scanDetails=widget.querySelector('[data-rs8-scan-details]');if(scanDetails)scanDetails.open=false;
    if(statusEl){statusEl.hidden=true;statusEl.textContent='';statusEl.classList.remove('rs8-receipt-error');}
    invalidate();
  }
  widget.addEventListener('rs8:receipt-clear',()=>scanner?.stop());
  widget.addEventListener('rs8:receipt-clear',clearReceipt);
  widget.addEventListener('rs8:receipt-warehouse-changed',()=>{
    if(direction==='receiving')invalidate();
  });
  function updateRequestButton(){
    if(!requestArea)return;
    const unrecognized=Array.from(items.querySelectorAll('[data-rs8-review-row]')).filter(r=>!r.querySelector('[data-rs8-review-product]').value);
    requestArea.hidden=!!resume||!unrecognized.length;
    // Never force an unmatched product through the normal stock-transaction check.
    if(transactionAttestation)transactionAttestation.hidden=!resume && !!unrecognized.length;
    if(unrecognized.length && widget.dataset.rs8IntakeAvailable==='yes'){
      const withSuggestions=unrecognized.filter(r=>!r.querySelector('[data-rs8-match-suggestions]')?.hidden).length;
      requestArea.querySelector('p').textContent=withSuggestions?
        `${withSuggestions} item(s) need matching. Choose an existing product if available.`:
        'Unmatched items. Search Product Master or request a new product.';
    }
    if(unrecognized.length && widget.dataset.rs8IntakeAvailable!=='yes') {
      requestArea.hidden=false;requestArea.querySelector('p').textContent='New product requests require the Admin v6.15 upgrade.';
      requestArea.querySelector('button').disabled=true;
    }
  }
  const options=Array.from(tmpl.content.querySelector('[data-rs8-review-product]').options).filter(o=>o.value).map(o=>({id:o.value,name:o.textContent,key:normalize(o.textContent)}));
  function reconcile(){
    const rows=Array.from(items.querySelectorAll('[data-rs8-review-row]'));
    const actual=rows.length,expected=integer(docLineCount?.value);
    const invalid=rows.filter(row=>row.dataset.invalid==='yes').length;
    const unmatched=rows.filter(row=>!row.querySelector('[data-rs8-review-product]').value).length;
    const pending=unresolvedRows();
    if(jumpUnverified){jumpUnverified.hidden=!pending.length;jumpUnverified.textContent=pending.length?`Find next item to verify (${pending.length}) ↓`:'Find next item to verify ↓';}
    if(!pending.length)lastUnverifiedJump=-1;
    if(reconcileLabel)reconcileLabel.textContent=`${actual} scanned`;
    if(!reconcileStatus)return false;
    reconcilePanel?.classList.remove('is-complete','is-unresolved');
    if(!expected||expected>250){
      reconcileStatus.textContent='Confirm total product lines.';
    }else if(expected>actual){
      reconcileStatus.textContent=`${expected-actual} missing line(s). Add the missing items.`;
    }else if(expected<actual){
      reconcileStatus.textContent=`${actual-expected} extra line(s). Check for duplicates.`;
    }else if(unmatched){
      reconcileStatus.textContent=`${unmatched} product(s) need matching.`;
    }else if(invalid){
      reconcileStatus.textContent=`${invalid} item(s) need quantity or unit verification.`;
    }else{
      reconcileStatus.textContent='All lines accounted for.';
      reconcilePanel?.classList.add('is-complete');
      return true;
    }
    reconcilePanel?.classList.add('is-unresolved');
    return expected===actual && expected>0 && !invalid && !unmatched;
  }
  function renderSuggestions(row){
    const panel=row.querySelector('[data-rs8-match-suggestions]');
    const list=row.querySelector('[data-rs8-suggestion-list]');
    const select=row.querySelector('[data-rs8-review-product]');
    if(!panel||!list)return;
    list.replaceChildren();
    const sourceName=row.querySelector('[data-rs8-source-name]')?.value.trim()||'';
    const candidates=!select.value?window.RS8ReceiptParser?.suggestProducts(sourceName,options,3)||[]:[];
    panel.hidden=!candidates.length;
    for(const option of candidates){
      const button=document.createElement('button');button.type='button';button.className='rs8-match-suggestion';
      button.textContent=`${option.name} (${option.score}% similarity)`;
      button.addEventListener('click',()=>{
        const matched=Array.from(select.options).some(o=>o.value===String(option.id));
        if(!matched)return;
        select.value=String(option.id);
        const saved=integer(select.selectedOptions[0]?.dataset.pcsBox);
        row.querySelector('[data-rs8-review-factor]').value=saved?String(saved):'';
        select.dispatchEvent(new Event('change',{bubbles:true}));
        renderSuggestions(row);
        window.RS8SearchSelect?.refresh(select);
        status('Suggested existing product selected. Verify its exact variant, unit size and original description before applying.');
      });
      list.appendChild(button);
    }
  }
  // Document row counter stays aligned with explicit Add / Remove review
  // actions, for BOTH Receiving and Releasing through this shared widget.
  // Keep a pre-existing missing-row discrepancy instead of blindly equating
  // the count to current cards; all edits invalidate previously applied stock.
  function syncCountAfterReviewAction(action,beforeRows){
    const afterRows=items.querySelectorAll('[data-rs8-review-row]').length;
    if(!docLineCount)return;
    const previous=docLineCount.value;
    const adjusted=window.RS8ReceiptReviewLineCount?.adjust(previous,beforeRows,afterRows,action);
    if(typeof adjusted==='string' && adjusted!==previous){
      docLineCount.value=adjusted;
      countManuallyEdited=true;
      if(countSource){
        countSource.hidden=false;
        countSource.textContent=(action==='remove'?'Removed an extra review line. ':'Added a review line. ')+
          'Product-line total updated. Confirm the printed product rows against the original document.';
      }
    }
  }
  function statusAfterReviewAction(){
    const total=items.querySelectorAll('[data-rs8-review-row]').length;
    const outstanding=unresolvedRows().length;
    status(`${total} product line(s) remaining in review${outstanding?' · '+outstanding+' to verify':''}. Compare every line with the original document.`,false);
  }
  docLineCount?.addEventListener('input',()=>{
    countManuallyEdited=true;
    if(countSource)countSource.textContent='Manual count. Compare against original.';
    invalidate();confirmed.checked=false;reconcile();
  });
  ocr?.addEventListener('input',()=>{spatialDraft=null;spatialSignature='';columnDraft=null;columnSignature='';invoiceDraft=null;invoiceSignature='';printedTableText='';printedTableSignature='';invalidate();confirmed.checked=false;});
  function findProduct(line){const str=normalize(line);return options.filter(p=>str.includes(p.key)).sort((a,b)=>b.key.length-a.key.length)[0]||null;}
  // Both OCR flows use one item review. Releasing uses a warehouse-configured,
  // deterministic source bin; there is NO second pick field on scanned items.
  // The PHP write transaction re-derives and checks this bin independently.
  function automaticReleaseBin(){
    if(direction!=='outbound')return '';
    const warehouse=form.querySelector('select[name="location_id"]')?.value||'';
    let map={};
    try{map=JSON.parse(form.querySelector('[data-rs8-good-bin-map]')?.textContent||'{}');}catch(_){return '';}
    const chosen=map[String(warehouse)];
    return chosen?.ready&&Number.isSafeInteger(Number(chosen.id))&&Number(chosen.id)>0?String(chosen.id):'';
  }
  function validAutomaticSourceBin(){return direction!=='outbound'||!!automaticReleaseBin();}
  // A source-bin configuration issue belongs to the releasing workflow, not
  // an individual product's OCR match / PCS result. Keep the shared result
  // strip identical in Receiving and Releasing, including while unmatched.
  const sourceBinFeedback=widget.querySelector('[data-rs8-source-bin-feedback]');
  function refreshAutomaticBinFeedback(){
    if(!sourceBinFeedback)return;
    const warehouse=form.querySelector('select[name="location_id"]')?.value||'';
    const hasReviewItems=!!items.querySelector('[data-rs8-review-row]');
    sourceBinFeedback.hidden=!warehouse||!hasReviewItems;
    if(sourceBinFeedback.hidden){
      sourceBinFeedback.textContent='';
      sourceBinFeedback.classList.remove('is-warning','is-ready');
      return;
    }
    const bin=automaticReleaseBin();
    sourceBinFeedback.classList.toggle('is-warning',!bin);
    sourceBinFeedback.classList.toggle('is-ready',!!bin);
    if(!bin){
      sourceBinFeedback.textContent='Scanned Releasing needs a configured source bin for this warehouse. Ask Admin to assign an active MAIN bin (or keep exactly one active Available bin). No stock will be deducted until this is resolved.';
      return;
    }
    let map={};
    try{map=JSON.parse(form.querySelector('[data-rs8-good-bin-map]')?.textContent||'{}');}catch(_){/* Server rechecks the saved bin. */}
    const binLabel=String(map[String(warehouse)]?.label||'MAIN / Available');
    sourceBinFeedback.textContent=`Automatic Releasing source: ${binLabel}. Confirm the physical items were picked from this bin; the server will recheck stock when posting.`;
  }
  function refreshRow(row){
    invalidate();
    const option=row.querySelector('[data-rs8-review-product]').selectedOptions[0];
    const saved=integer(option?.dataset.pcsBox);
    const choice=row.querySelector('[data-rs8-review-unit]').value;
    const factorField=row.querySelector('[data-rs8-review-factor]');
    const factor=integer(factorField.value);
    const qty=integer(row.querySelector('[data-rs8-review-source-qty]').value);
    const result=row.querySelector('[data-rs8-review-total]');const note=row.querySelector('[data-rs8-review-note]');
    const mapping=row.querySelector('[data-rs8-review-mapping]');
    const unrecognized=row.querySelector('[data-rs8-unknown-warning]');
    if(unrecognized)unrecognized.hidden=!!option?.value;
    updateRequestButton();
    factorField.disabled=choice==='pcs';
    if(choice==='box' && saved && !factor){factorField.value=String(saved);}
    if(choice==='pcs'){mapping.hidden=true;}
    else mapping.hidden=!(choice==='box' && !saved && !!option?.value);
    const currentFactor=integer(factorField.value);
    const slipFactor=integer(row.dataset.extractedFactor);
    const mismatch=choice==='box' && ((saved && currentFactor!==saved) || (docType.value==='packing_slip'&&slipFactor&&currentFactor!==slipFactor));
    const finalFactor=choice==='pcs'?1:currentFactor;
    const total=qty && finalFactor?qty*finalFactor:null;
    const quality=window.RS8ReceiptQuality?.summary?.(row,total)||{error:''};
    if(!option?.value){result.textContent='Select product';note.textContent='Match exact Item Description';}
    else if(!qty){result.textContent='Enter quantity';note.textContent=docType.value==='packing_slip'?'Use Shipped (ignore Ordered)':'Enter Invoice Quantity';}
    else if(!choice){result.textContent='Unit not verified';note.textContent='Confirm BOX or PCS';}
    else if(choice==='box'&&!currentFactor){result.textContent='PCS/Box required';note.textContent='Enter verified box contents';}
    else if(mismatch){result.textContent='Packaging mismatch';note.textContent='Document unit disagrees with saved mapping. Admin review needed.';}
    else if(total>999999999){result.textContent='Quantity too large';note.textContent='Check source numbers';}
    else {result.textContent=`${total.toLocaleString('en-US')} PCS`;
      const categoryNote=row.querySelector('[data-rs8-review-unit]')?.dataset?.rs8UnitOrigin==='category'?' · Suggested by Category; confirm invoice':'';
      note.textContent=(choice==='box'?`${qty} box(es) × ${finalFactor} PCS`:`${qty} individual pieces`)+categoryNote;
    }
    // Matching / conversion status must never be replaced by a warehouse warning.
    // A missing source bin is separately shown once for Releasing and still
    // blocks verification; it does not masquerade as an invalid OCR item.
    row.dataset.invalid=(!option?.value||!qty||!choice||!total||total>999999999||!!mismatch||!!quality.error)?'yes':'no';
    result.closest?.('.rs8-review-result')?.classList.toggle('rs8-unit-unverified',!!option?.value && !!qty && !choice);
    row.classList?.toggle('rs8-unverified-row',row.dataset.invalid==='yes');
    renderSuggestions(row);reconcile();refreshAutomaticBinFeedback();
  }
  function addRow(values={}){
    const fragment=tmpl.content.cloneNode(true);const row=fragment.querySelector('[data-rs8-review-row]');
    const select=row.querySelector('[data-rs8-review-product]');
    if(values.productId)select.value=String(values.productId);
    const sourceInput=row.querySelector('[data-rs8-source-name]');
    sourceInput.value=values.sourceName||select.selectedOptions[0]?.textContent||'';
    row.dataset.sourceName=sourceInput.value;
    const qWarning=row.querySelector('[data-rs8-qty-source-warning]');
    if(qWarning)qWarning.hidden=!values.quantityNeedsReview;
    row.dataset.sourceCountConfidence=values.quantityNeedsReview?'manual-review':'parsed';
    row.querySelector('[data-rs8-review-source-qty]').value=values.qty||'';
    const unitControl=row.querySelector('[data-rs8-review-unit]');
    // OCR-proven BOX/PCS takes priority. Product Category is only a suggested
    // document unit; a user can always override it after checking the invoice.
    const category=select.selectedOptions[0]?.dataset.category||'';
    unitControl.value=values.unitNeedsReview?'':(values.unit||(category==='oils'?'box':category==='parts'?'pcs':''));
    unitControl.dataset.rs8UnitOrigin=values.unitNeedsReview?'review':(values.unit?'document':(unitControl.value?'category':'unverified'));
    if(values.extractedFactor)row.dataset.extractedFactor=String(values.extractedFactor);
    const saved=integer(select.selectedOptions[0]?.dataset.pcsBox);
    if(values.factor||saved)row.querySelector('[data-rs8-review-factor]').value=String(values.factor||saved);
    sourceInput.addEventListener('input',()=>{row.dataset.sourceName=sourceInput.value;invalidate();renderSuggestions(row);reconcile();});
    select.addEventListener('change',()=>{
      const current=integer(select.selectedOptions[0]?.dataset.pcsBox);
      const suggested=select.selectedOptions[0]?.dataset.category==='oils'?'box':
        select.selectedOptions[0]?.dataset.category==='parts'?'pcs':'';
      // Product change updates the suggestion only when the operator has not
      // explicitly verified/overridden the original document's unit.
      if(unitControl.dataset.rs8UnitOrigin!=='manual' && unitControl.dataset.rs8UnitOrigin!=='document' && unitControl.dataset.rs8UnitOrigin!=='review'){
        unitControl.value=suggested;
        unitControl.dataset.rs8UnitOrigin=suggested?'category':'unverified';
      }
      row.querySelector('[data-rs8-review-factor]').value=current?String(current):'';
      if(!row.dataset.sourceName.trim() && select.value){sourceInput.value=select.selectedOptions[0]?.textContent||'';row.dataset.sourceName=sourceInput.value;}
      refreshRow(row);
    });
    unitControl.addEventListener('change',()=>{
      unitControl.dataset.rs8UnitOrigin='manual';refreshRow(row);
    });
    row.querySelectorAll('[data-rs8-review-source-qty],[data-rs8-review-factor]').forEach(field=>field.addEventListener('change',()=>refreshRow(row)));
    row.querySelectorAll('[data-rs8-review-source-qty],[data-rs8-review-factor]').forEach(field=>field.addEventListener('input',()=>{
      if(field.matches('[data-rs8-review-source-qty]') && qWarning &&
         row.dataset.sourceCountConfidence==='manual-review' && integer(field.value)){
        // Original OCR quantity was unreadable; the operator entered a new value.
        // The final checkbox is the confirmation, so remove the stale warning.
        qWarning.hidden=true;
        row.dataset.sourceCountConfidence='manual-confirmed';
      }
      refreshRow(row);
    }));
    row.querySelector('[data-rs8-remove-review]').addEventListener('click',async()=>{
      const accepted=await window.RS8EntryFeedback?.confirm?.('Remove this review line only if it is NOT a separate product row on the original document. The product-line total will update automatically; verify the remaining printed rows before confirming.',{form,title:'Remove scanned item?',confirmText:'Remove line',cancelText:'Keep item'});
      if(!accepted || !row.isConnected)return;
      const beforeRows=items.querySelectorAll('[data-rs8-review-row]').length;
      row.remove();enumerate();syncCountAfterReviewAction('remove',beforeRows);
      invalidate();confirmed.checked=false;updateRequestButton();reconcile();refreshAutomaticBinFeedback();statusAfterReviewAction();
    });
    row.querySelector('[data-rs8-save-mapping]')?.addEventListener('click',async event=>{
      const pid=select.value,pcs=integer(row.querySelector('[data-rs8-review-factor]').value);
      if(!pid||!pcs){status('Choose a valid product and PCS per Box before saving.',true);return;}
      const itemName=select.selectedOptions[0]?.textContent||'this product';
      const accepted=await window.RS8EntryFeedback?.confirm?.(`Save ${pcs} PCS per box for ${itemName} in Product Master? This will apply to future receipts.`,{form,title:'Save packaging mapping?',confirmText:'Save PCS/Box',cancelText:'Review again'});
      if(!accepted)return;
      const button=event.currentTarget;button.disabled=true;
      const payload=new FormData();payload.set('csrf',form.querySelector('[name=csrf]')?.value||'');payload.set('action','packaging_quick_add');payload.set('id',pid);payload.set('pcs_per_box',String(pcs));
      try {const response=await fetch('packaging_api.php',{method:'POST',body:payload,credentials:'same-origin'});const result=await response.json();if(!response.ok||!result.ok)throw Error(result.message||'Cannot save mapping.');
        for(const control of widget.querySelectorAll('[data-rs8-review-product]')) {const choice=Array.from(control.options).find(o=>o.value===pid);if(choice)choice.dataset.pcsBox=String(pcs);}
        const source=Array.from(tmpl.content.querySelector('[data-rs8-review-product]').options).find(o=>o.value===pid);if(source)source.dataset.pcsBox=String(pcs);
        status('Saved: '+result.message);items.querySelectorAll('[data-rs8-review-row]').forEach(refreshRow);
      } catch(error){status(error.message,true);} finally {button.disabled=false;}
    });
    items.appendChild(fragment);window.RS8SearchSelect?.mount(row);window.RS8ReceiptQuality?.mount?.(row);enumerate();refreshRow(row);updateRequestButton();reconcile();section.hidden=false;return row;
  }
  window.RS8ReceiptQuality?.bind?.(widget,refreshRow);
  function enumerate(){items.querySelectorAll('[data-rs8-line-no]').forEach((el,i)=>el.textContent=`Item ${i+1}`);}
  function parseText(){
    if(!templateApproved&&!stagedDocument){status('Scan an accepted original document before reviewing OCR rows.',true);return;}
    const isPhoto=!!(file.files?.[0] && !(file.files[0].type==='application/pdf'||/\.pdf$/i.test(file.files[0].name)));
    const pageCount=[...ocr.value.matchAll(/(?:\bpage\s*)?([1-9]\d?)\s+of\s+([2-9]\d?)\b/gi)];
    incompletePages=isPhoto && pageCount.some(m=>Number(m[1])<Number(m[2]));
    if(pageWarning){
      pageWarning.hidden=!incompletePages;
      pageWarning.textContent=incompletePages?'Missing document page. Upload the complete multi-page PDF to continue.':'';
    }
    if(ocr.value.trim()){if(metadata)metadata.hidden=false;fillDocumentReference(ocr.value+"\n"+referenceSupplement);fillDocumentDate(ocr.value+"\n"+referenceSupplement);}
    fillShipToCustomer();
    const parser=window.RS8ReceiptParser;
    const printedCamera=detectedTemplate?.variant==='printed_delivery'&&sourceMethod==='camera';
    const parsed=printedCamera && window.RS8PrintedDelivery?
      window.RS8PrintedDelivery.parseRows(ocr.value,printedTableSignature===ocr.value?printedTableText:'',options):
      (spatialDraft&&spatialSignature===ocr.value&&docType.value==='packing_slip')?spatialDraft:
      (invoiceDraft&&invoiceSignature===ocr.value&&docType.value==='invoice')?invoiceDraft:
      (parser?parser.getRows(ocr.value,options,docType.value):{rows:[],unmatched:0,mayBeIncomplete:true});
    const rows=parsed.rows;
    detectedRowCount=rows.length;
    // Use the physical table's Units/Shipped cells for Packing Slips and its
    // Quantity cells for Invoices. This is the NUMBER of rows, not the sum of
    // 100/50 etc. A weak scan is only a suggested count, never proof of completeness.
    const reliableColumn=columnDraft && columnSignature===ocr.value && columnDraft.type===docType.value;
    const sourceCount=printedCamera ? rows.length : (reliableColumn ? columnDraft.count : rows.length);
    // Never treat bold titles/subtitles as independent invoiced items. A count
    // mismatch blocks final verification through the existing reconciliation.
    if(docType.value==='invoice' && !printedCamera && reliableColumn && columnDraft.count!==rows.length){
      showComparison('Invoice Quantity-column mismatch - review required',
        `The printed Quantity column indicates ${columnDraft.count} row(s), but OCR prepared ${rows.length} review card(s). `+
        'Check the original and remove duplicate subtitles or add missing quantity-anchored lines. Stock posting is blocked until counts match.');
    }
    if(docLineCount && !countManuallyEdited)docLineCount.value=sourceCount?String(sourceCount):'';
    if(countSource && !countManuallyEdited){
      countSource.textContent=printedCamera?
        'Counted only Quantity–Item table rows in the printed Delivery Form. Compare this count with the actual paper.':
        reliableColumn?`Auto-counted from ${columnDraft.basis}${columnDraft.confidence==='high'?'.':' (review count).'}`:
        parsed.source?.startsWith('invoice-quantity')?'Counted distinct printed Quantity-Item rows; verify every entry against the original.':
        'Estimated count. Confirm against the original.';
    }
    // Separate photo readability from OCR accuracy. A human-readable image can
    // still produce damaged OCR product names or incomplete table columns.
    if(isPhoto && photoPreflight && !imageQualityBlocked){
      const issues=[];
      if(sourceCount && sourceCount!==rows.length)issues.push(`${sourceCount} table-anchored rows versus ${rows.length} OCR review rows`);
      if(parsed.unmatched)issues.push(`${parsed.unmatched} product name(s) need a verified master match`);
      if(parsed.missingQuantities)issues.push(`${parsed.missingQuantities} quantity value(s) need manual verification`);
      if(!ref.value.trim()||(docType.value==='invoice'&&!invoiceReferenceValid(ref.value)))issues.push('Official Invoice prefix or numeric suffix not confirmed');
      if(issues.length){
        showQuality({level:'review',headline:'Photo usable; OCR values still need review',
          messages:[...photoPreflight.messages,`OCR check: ${issues.join('; ')}. Please compare with the original before applying.`],
          metrics:photoPreflight.metrics});
      }else showQuality(photoPreflight);
    }
    items.replaceChildren();
    rows.forEach(addRow);
    if(printedCamera){
      showComparison('Printed Delivery Form · Quantity–Item table only',
        `${rows.length} table-anchored product row(s) retained. The receipt header, customer details, prices, Total and footer were excluded as products. Confirm each SKU and quantity from the paper.`);
    }
    if(!rows.length&&!printedCamera)addRow({sourceName:''});
    confirmed.checked=false;invalidate();updateRequestButton();reconcile();
    if(printedCamera&&!rows.length){
      if(docLineCount&&!countManuallyEdited)docLineCount.value='';
      status('No reliable Quantity–Item rows were found on the printed Delivery Form. Retake with the product table larger and sharper. No header/footer noise was added as products.',true);
      return;
    }
    if(parsed.unmatched){
      const suggested=rows.filter(r=>!r.productId&&r.suggestions?.length).length;
      const entirelyUnknown=parsed.unmatched-suggested;
      status(`${rows.length} items scanned · ${parsed.unmatched} to match · ${parsed.missingQuantities||0} quantity to verify`,false);
    }else status(`${rows.length} items scanned${parsed.missingQuantities?` · ${parsed.missingQuantities} quantity to verify`:''}. Review items below.`);
  }
  // Use the same OCR contrast regardless of OS, User-Agent or Canvas filter
  // support. Safari, Chrome, Firefox and Android WebViews do not implement
  // ctx.filter consistently. Keep source pixels unchanged for evidence.
  function applyPortableReceiptContrast(ctx,width,height,strength=1.38,bias=0){
    // Keep temporary ImageData under ~2.4 MB so low-memory phones/tablets
    // do not allocate another full-size copy of a 4MP OCR table crop.
    const stripe=Math.max(1,Math.min(height,Math.floor(600000/width)));
    for(let y=0;y<height;y+=stripe){
      const pixels=ctx.getImageData(0,y,width,Math.min(stripe,height-y));
      const data=pixels.data;
      for(let k=0;k<data.length;k+=4){
        const gray=(data[k]*77+data[k+1]*150+data[k+2]*29)>>8;
        const value=Math.max(0,Math.min(255,Math.round((gray-128)*strength+128+bias)));
        data[k]=value;data[k+1]=value;data[k+2]=value;data[k+3]=255;
      }
      ctx.putImageData(pixels,0,y);
    }
  }
  // Some current Android/iOS browsers expose createImageBitmap but still fail
  // to decode specific JPEGs. Retry using the standard HTML image decoder.
  async function openReceiptPhoto(blob){
    if(typeof createImageBitmap==='function'){
      try{
        const bitmap=await createImageBitmap(blob);
        if(bitmap?.width && bitmap?.height)
          return {source:bitmap,release:()=>bitmap.close?.()};
        bitmap?.close?.();
      }catch(error){ /* Try the platform's normal image decoder below. */ }
    }
    const url=URL.createObjectURL(blob),image=new Image();
    try{
      await new Promise((resolve,reject)=>{
        image.onload=()=>image.naturalWidth?resolve():reject(Error('Empty image'));
        image.onerror=()=>reject(Error('Image decode failed'));
        image.src=url;
        if(image.complete&&image.naturalWidth)resolve();
      });
      return {source:image,release:()=>URL.revokeObjectURL(url)};
    }catch(error){URL.revokeObjectURL(url);throw error;}
  }
  // Focused OCR of the actual CAMERA source, not the small screen preview.
  // Printed dot-matrix headers are often only a few pixels tall in a full
  // page scan. We resample the reference/date corner separately, preserve
  // unedited OCR evidence, and do not invent any missing date or digits.
  async function scanPhotoHeader(selected,{printed=false,docKind='invoice'}={}){
    let opened=null,source=null;
    try{
      opened=await openReceiptPhoto(selected);source=opened.source;
      const w=source.naturalWidth||source.width,h=source.naturalHeight||source.height;
      if(!w||!h)return '';
      const readings=[];
      async function readRegion(rect,psm,style='contrast'){
        const x=Math.max(0,Math.round(rect.x*w)),y=Math.max(0,Math.round(rect.y*h));
        const clipW=Math.min(w-x,Math.round(rect.w*w)),clipH=Math.min(h-y,Math.round(rect.h*h));
        if(clipW<55||clipH<35)return '';
        const scale=Math.min(4,Math.max(1,1500/clipW),Math.sqrt(2700000/(clipW*clipH)));
        const canvas=document.createElement('canvas');
        canvas.width=Math.max(1,Math.round(clipW*scale));
        canvas.height=Math.max(1,Math.round(clipH*scale));
        try{
          const ctx=canvas.getContext('2d');if(!ctx)return '';
          ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);
          ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
          ctx.drawImage(source,x,y,clipW,clipH,0,0,canvas.width,canvas.height);
          if(style!=='natural'){
            // Deterministic header pixels across iOS, Android and desktop.
            // A failure to enhance must not discard the source crop.
            try{applyPortableReceiptContrast(ctx,canvas.width,canvas.height,1.38,12);}
            catch(error){ /* Keep the readable unfiltered crop for OCR. */ }
          }
          const result=await recognize(canvas,null,psm);
          return String(result?.data?.text||'');
        }finally{canvas.width=0;canvas.height=0;}
      }
      if(printed){
        // Original Content Only crop includes DELIVERY FORM and the right header.
        // Keep enough vertical space to include both TIME and its date.
        readings.push(await readRegion({x:.43,y:0,w:.56,h:.42},6));
        let combined=readings.join('\n');
        // A second narrower pass is only needed for a missing official number.
        if(!refHelpers?.extractReference('DELIVERY FORM\n'+combined,'invoice')?.value){
          readings.push(await readRegion({x:.57,y:.045,w:.42,h:.21},6));
          combined=readings.join('\n');
        }
        // The date MUST be tied to the TIME/issue-date label. A DUE DATE is
        // never used as fallback. Cropping to the right reduces table noise.
        const foundRef=refHelpers?.extractReference('DELIVERY FORM\n'+combined,'invoice')?.value||'';
        if(!window.RS8ReceiptDate?.extractDocumentDate('DELIVERY FORM\n'+combined,'invoice',foundRef)?.value){
          readings.push(await readRegion({x:.52,y:.12,w:.47,h:.32},6));
          combined=readings.join('\n');
          // Content-only original coordinates: TIME is the lower of two
          // date rows in the upper-right header. This tight ROI intentionally
          // excludes the higher DUE DATE row. A single validated date is
          // accepted ONLY from this area, with an OCR-recognized TIME/IME label
          // in the broad header; otherwise a human must confirm the original.
          const timeAnchor=/\b(?:T[I1L]ME|[I1L]ME|TME)\b/i.test(combined);
          if(timeAnchor && !window.RS8ReceiptDate?.extractDocumentDate('DELIVERY FORM\n'+combined,'invoice',foundRef)?.value){
            const timeStrip=await readRegion({x:.75,y:.205,w:.235,h:.095},7);
            const possible=String(timeStrip||'').match(/(?:20\d{2}[-\/.]\d{1,2}[-\/.]\d{1,2}|\d{1,2}[-\/.]\d{1,2}[-\/.]20\d{2})/g)||[];
            const valid=[...new Set(possible.map(v=>window.RS8ReceiptDate?.isoDate(v)).filter(Boolean))];
            if(valid.length===1){
              // Synthesize only a field LABEL for the known TIME region,
              // never digits. The captured date is exactly OCR-observed.
              const d=valid[0];readings.push('TIME '+d.slice(5,7)+'/'+d.slice(8,10)+'/'+d.slice(0,4));
            }
          }
        }
      }else{
        // On low-resolution Messaging copies, whole-image OCR may lose both
        // the Packing Slip heading AND IF code. Inspect the actual upper-right
        // template region first when type is unknown; never default to Invoice.
        let headerKind=docKind;
        if(!headerKind){
          const typeHeader=await readRegion({x:.53,y:.025,w:.46,h:.34},6);
          readings.push(typeHeader);
          if(/\b(?:PACKING\s*SLIP|IF\s*0*\d{4,9}|T[O0]\s*[-_]\s*RDSPD)\b/i.test(typeHeader))headerKind='packing_slip';
          else if(/INV\s*[-_ ]\s*(?:RDSPD|RS8)/i.test(typeHeader))headerKind='invoice';
          // Unknown remains unresolved until the independent template check.
        }
        // Packing title may be above y=.085; include it and the IF/TO/date
        // trio. Invoice has two dates and a different header location.
        const primary=headerKind==='packing_slip'?
          {x:.53,y:.025,w:.46,h:.34}:{x:.59,y:.105,w:.40,h:.195};
        if(!readings.length||headerKind!=='packing_slip')readings.push(await readRegion(primary,6));
        if(headerKind==='packing_slip'){
          // The IF digits in this narrow horizontal strip are significantly
          // more reliable than a full-page read. Never remove or pad digits.
          const first=refHelpers?.extractReference(readings.join('\n'),'packing_slip');
          if(!first?.value || first.confidence!=='high'){
            readings.push(await readRegion({x:.585,y:.138,w:.35,h:.046},7,'natural'));
          }
        }
        const headerRef=refHelpers?.extractReference(readings.join('\n'),headerKind)?.value||'';
        let observed=window.RS8ReceiptDate?.extractDocumentDate(readings.join('\n'),headerKind,headerRef);
        if(!observed?.value && headerKind==='packing_slip'){
          // Tight upper-right pass isolates TO-RS8 / TO-RDSPD and the date just
          // underneath. It prevents the separate Date/Phone row from being
          // mistaken for the header date. It also handles small printed text.
          readings.push(await readRegion({x:.57,y:.165,w:.40,h:.12},6));
          const combined=readings.join('\n');
          const combinedRef=refHelpers?.extractReference(combined,headerKind)?.value||headerRef;
          observed=window.RS8ReceiptDate?.extractDocumentDate(combined,headerKind,combinedRef);
          const transferMarker=combined.match(/(?:^|[^A-Z0-9])(T[O0]\s*[-:_ ]?\s*R\s*(?:D\s*S\s*P\s*D|S\s*[8B]))/i);
          if(!observed?.value && transferMarker){
            // The paper position is known from the supported TO heading. Read
            // ONLY its date row at greater scale, without including the
            // separate Date/Phone table. Numbers are never invented.
            const strip=await readRegion({x:.59,y:.208,w:.35,h:.066},7,'natural');
            const matches=String(strip||'').match(/(?:20\d{2}\s*[-\/.]\s*\d{1,2}\s*[-\/.]\s*\d{1,2}|\d{1,2}\s*[-\/.]\s*\d{1,2}\s*[-\/.]\s*20\d{2})/g)||[];
            const unique=[...new Set(matches.map(v=>window.RS8ReceiptDate?.isoDate(v)).filter(Boolean))];
            if(unique.length===1){
              // The TO label was independently OCR-observed in this header;
              // only the label is repeated for spatial association, NEVER
              // a date that the OCR did not actually recognize.
              // Preserve the observed TO family; only the label is repeated,
              // never digits inferred from a filename or a due-date field.
              const marker=/R\s*D\s*S\s*P\s*D/i.test(transferMarker[1])?'TO-RDSPD':'TO-RS8';
              readings.push(marker+'\n'+unique[0]);
            }
          }
        }
        if(!observed?.value && headerKind==='invoice'){
          // Bounded first-date-row retry; exclude the second (due) date.
          // This region is meaningful ONLY with a verified INV reference.
          const issue=await readRegion({x:.79,y:.17,w:.205,h:.036},7,'natural');
          const candidate=String(issue||'').match(/(?:20\d{2}\s*[-\/.]\s*\d{1,2}\s*[-\/.]\s*\d{1,2}|\d{1,2}\s*[-\/.]\s*\d{1,2}\s*[-\/.]\s*20\d{2})/g)||[];
          const unique=[...new Set(candidate.map(v=>window.RS8ReceiptDate?.isoDate(v)).filter(Boolean))];
          if(headerRef && unique.length===1)readings.push(headerRef+'\n'+unique[0]);
          else readings.push(await readRegion({x:.40,y:.06,w:.59,h:.30},6));
        }else if(!observed?.value && !headerKind){
          readings.push(await readRegion({x:.40,y:.06,w:.59,h:.30},6));
        }
        if(!headerKind){
          // Unknown layout: read the IF strip, not just the broad area.
          // Other template checks still decide whether this is supported.
          readings.push(await readRegion({x:.60,y:.125,w:.26,h:.075},7,'natural'));
        }
      }
      return readings.filter(Boolean).join('\n');
    }catch(error){return '';}finally{opened?.release();}
  }
  // A second, high-resolution pass captures word coordinates, not just OCR
  // reading order. This is essential for Item | Ordered | Units | Shipped.
  // We still NEVER infer Shipped from Ordered, even when numbers happen to match.
  // Re-read the actual source pixels of each detected Shipped-first column.
  // Remove other columns/header from OCR's segmentation context. Coordinates
  // are transformed back to the same table canvas, not aligned by row index.
  async function scanPackingColumns(source,w,h,top,clipH,tableWidth,tableHeight,data){
    const spatial=window.RS8ReceiptSpatial;
    if(!spatial?.shippedFirstGeometry)return null;
    const context={...data,rs8PackingContext:true};
    const g=spatial.shippedFirstGeometry(context);
    if(!g)return null;
    const sx=tableWidth/w,sy=tableHeight/clipH;
    const x=v=>Math.max(0,Math.min(w,Math.round(v/sx)));
    const y0=Math.max(top,Math.min(h,Math.floor(top+g.bodyTop/sy)));
    const sh=h-y0;
    if(sh<8)return null;
    const makeWord=(t,b,confidence)=>({text:t,bbox:b,confidence});
    const convert=w=>makeWord(w.t,{x0:w.x0,x1:w.x1,y0:w.y0,y1:w.y1},w.confidence);
    const header=g.words.filter(word=>word.y<g.bodyTop).map(convert);
    async function readStrip(left,right,region){
      const x0=x(left),x1=x(right),sw=x1-x0;
      if(sw<5)return null;
      const scale=Math.min(5,2400/sw,3600/sh,Math.sqrt(4000000/(sw*sh)));
      const c=document.createElement('canvas');
      c.width=Math.max(1,Math.round(sw*scale));c.height=Math.max(1,Math.round(sh*scale));
      try{
        const cx=c.getContext('2d');if(!cx)return null;
        cx.fillStyle='#fff';cx.fillRect(0,0,c.width,c.height);
        cx.imageSmoothingEnabled=true;cx.imageSmoothingQuality='high';
        cx.drawImage(source,x0,y0,sw,sh,0,0,c.width,c.height);
        // Keep normal antialiasing and use a separate OCR reading; do not
        // restrict characters in a way that could turn damaged text into digits.
        try{applyPortableReceiptContrast(cx,c.width,c.height,1.35);}catch(error){}
        const out=(await recognize(c,null,6))?.data;
        const raw=spatial.wordsFromResult(out);
        const rx=c.width/sw,ry=c.height/sh;
        const mapped=raw.map(word=>{
          const b=word.bbox||word.box||{},left=Number(b.x0??b.left),topWord=Number(b.y0??b.top),
            right=Number(b.x1??(left+Number(b.width))),bottom=Number(b.y1??(topWord+Number(b.height)));
          if(![left,topWord,right,bottom].every(Number.isFinite)||right<=left||bottom<=topWord)return null;
          return makeWord(String(word.text||word.word||'').trim(),{
            x0:(x0+left/rx)*sx,x1:(x0+right/rx)*sx,
            y0:(y0-top+topWord/ry)*sy,y1:(y0-top+bottom/ry)*sy},Number(word.confidence??word.conf??100));
        }).filter(Boolean).filter(word=>word.text&&region((word.bbox.x0+word.bbox.x1)/2));
        return mapped.length?mapped:null;
      }catch(error){return null;}finally{c.width=0;c.height=0;}
    }
    const itemRegion=v=>v<g.shipLeft,shipRegion=v=>v>=g.shipLeft&&v<g.split,unitRegion=v=>v>=g.split&&v<=g.unitRight;
    // Left edge is based on the printed Item header, with a generous margin.
    const regions=[
      [Math.max(0,g.item.x0-g.h*4),g.shipLeft,itemRegion],
      [g.shipLeft,g.split,shipRegion],
      [g.split,g.unitRight,unitRegion]
    ];
    const merged=header.slice();let independent=0;
    for(const [left,right,region] of regions){
      const focused=await readStrip(left,right,region);
      if(focused){merged.push(...focused);independent++;}
      else merged.push(...g.words.filter(word=>word.y>=g.bodyTop&&region(word.x)).map(convert));
    }
    if(!independent)return null;
    return {text:data.text,words:merged,rs8PackingContext:true,rs8IndependentColumns:independent};
  }
  async function scanPhotoTable(selected,documentKind='invoice'){
    let opened=null,source=null;
    try{opened=await openReceiptPhoto(selected);source=opened.source;
      const w=source.naturalWidth||source.width,h=source.naturalHeight||source.height;
      if(!w||!h)return null;
      // One-item Packing Slips can print their Item table far above 28% of the
      // page; using the Invoice crop silently cuts off their only product row.
      // Keep the scanned ORIGINAL file unchanged; this is temporary OCR canvas.
      const isPacking=documentKind==='packing_slip';
      const top=Math.round(h*(isPacking?.16:.28));
      const bottom=Math.round(h*(isPacking?1:.88));
      const clipH=bottom-top;
      if(clipH<20)return null;
      // Keep the same scale on both axes, including 4K mobile camera photos.
      // The previous independent width/height caps could stretch the table
      // horizontally or vertically and lose small Quantity digits.
      const scale=Math.min(4,2300/w,2900/clipH,Math.sqrt(5000000/(w*clipH)));
      const canvas=document.createElement('canvas');
      canvas.width=Math.max(1,Math.round(w*scale));
      canvas.height=Math.max(1,Math.round(clipH*scale));
      const ctx=canvas.getContext('2d');if(!ctx)return null;
      ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);
      // Apply consistent per-pixel contrast after drawing on all browsers.
      ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
      ctx.drawImage(source,0,top,w,clipH,0,0,canvas.width,canvas.height);
      try{applyPortableReceiptContrast(ctx,canvas.width,canvas.height,1.70);}catch(error){ /* OCR the source crop instead. */ }
      // Reuse the verified worker; creating a second Tesseract worker for
      // table crops can exhaust memory on low-end mobile browsers.
      const result=await recognize(canvas,null,6);
      let data=result?.data||null;
      if(isPacking&&data){
        data={...data,rs8PackingContext:true};
        // A damaged Item/Shipped header on one segmentation pass must not
        // suppress the independent column scan. Retry the same whole crop.
        if(!window.RS8ReceiptSpatial?.shippedFirstGeometry(data)){
          try{const sparse=(await recognize(canvas,null,11))?.data;
            if(sparse){const candidate={...sparse,rs8PackingContext:true};
              if(window.RS8ReceiptSpatial?.shippedFirstGeometry(candidate))data=candidate;}
          }catch(error){}
        }
        const columns=await scanPackingColumns(source,w,h,top,clipH,canvas.width,canvas.height,data);
        if(columns)data.rs8FocusedColumns=columns;
      }
      canvas.width=0;canvas.height=0;
      return data;
    }catch(error){return null;}finally{opened?.release();}
  }
  // Printed Delivery Forms: scan ONLY the physical Quantity–Item band. A
  // full-image OCR pass may read addresses, prices and header snippets as rows.
  // The original uploaded photo remains unchanged as transaction evidence.
  async function scanPrintedItemBand(selected){
    let opened=null,source=null;
    try{opened=await openReceiptPhoto(selected);source=opened.source;
      const w=source.naturalWidth||source.width,h=source.naturalHeight||source.height;
      if(w<300||h<150)return '';
      // The content-only camera keeps DELIVERY FORM at the top and TOTAL at
      // the bottom. Its product table lies across the lower half; the crop
      // keeps the quantity column, all item names and both price columns.
      const sx=Math.round(w*.025),sy=Math.round(h*.43),sw=Math.round(w*.955),sh=Math.round(h*.46);
      const scale=Math.min(3,Math.max(1,2400/sw),Math.sqrt(4700000/(sw*sh)));
      const canvas=document.createElement('canvas');canvas.width=Math.round(sw*scale);canvas.height=Math.round(sh*scale);
      try{const ctx=canvas.getContext('2d');if(!ctx)return '';
        ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);
        // Apply consistent per-pixel contrast after drawing on all browsers.
        ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
        ctx.drawImage(source,sx,sy,sw,sh,0,0,canvas.width,canvas.height);
        try{applyPortableReceiptContrast(ctx,canvas.width,canvas.height,1.35);}catch(error){ /* OCR the source crop instead. */ }
        const result=await recognize(canvas,null,6);
        return String(result?.data?.text||'');
      }finally{canvas.width=0;canvas.height=0;}
    }catch(error){return '';}finally{opened?.release();}
  }
  // Support compressed low-bandwidth soft copies: the ordinary OCR
  // sometimes renders 'Quantity Item' as 'uantcy tem' or 'Units' as 'Unis'.
  // This scan is used ONLY as proof of source-template table layout, not as
  // inventory item/quantity data. Approved rows still come from verified
  // extraction and require human review before any stock transaction.
  async function scanSoftTableEvidence(selected,kind){
    let opened=null,source=null;
    try{opened=await openReceiptPhoto(selected);source=opened.source;
      const w=source.naturalWidth||source.width,h=source.naturalHeight||source.height;
      if(w<260||h<250)return '';
      // On these two approved soft-copy families the item table occupies the
      // middle of the page; avoid large logos and irrelevant footers.
      const r=kind==='packing_slip'?{x:.015,y:.40,w:.97,h:.38}:{x:.035,y:.38,w:.93,h:.52};
      const x=Math.round(r.x*w),y=Math.round(r.y*h);
      const sw=Math.min(w-x,Math.round(r.w*w)),sh=Math.min(h-y,Math.round(r.h*h));
      const scale=Math.min(3,Math.max(1,2100/sw),Math.sqrt(4600000/(sw*sh)));
      const c=document.createElement('canvas');c.width=Math.round(sw*scale);c.height=Math.round(sh*scale);
      try{const cx=c.getContext('2d');if(!cx)return '';
        cx.fillStyle='#fff';cx.fillRect(0,0,c.width,c.height);
        // Apply consistent per-pixel contrast after drawing on all browsers.
        cx.imageSmoothingEnabled=true;cx.imageSmoothingQuality='high';
        cx.drawImage(source,x,y,sw,sh,0,0,c.width,c.height);
        try{applyPortableReceiptContrast(cx,c.width,c.height,1.35);}catch(error){ /* OCR the source crop instead. */ }
        return String((await recognize(c,null,6))?.data?.text||'').slice(0,11000);
      }finally{c.width=0;c.height=0;}
    }catch(error){return '';}finally{opened?.release();}
  }
  function scanQuality(result){
    return (result?.rows||[]).reduce((score,r)=>score+(r.productId?3:(r.suggestions?.length?1.5:0))+
      (r.qty?3:0)+(r.factor?1:0)+(r.unit?0.5:0),0);
  }
  // Quantity-based scan selection is shared and regression-testable.
  function chooseInvoiceScan(scans,products){
    return window.RS8ReceiptInvoice?.chooseBestScan(scans,products,window.RS8ReceiptColumnCount)||null;
  }
  async function scanReceipt(){
    if(!file.files?.[0]){status('Choose an invoice or packing slip file first.',true);return;}
    templateApproved=false;detectedTemplate=null;photoPreflight=null;qualityNotice='';
    const selected=file.files[0],sequence=++scanSequence;
    if(selected.size>10485760){status('Maximum document size is 10 MB.',true);return;}
    const button=widget.querySelector('[data-rs8-scan]');button.disabled=true;
    try{
      await checkVision();
      if(sequence!==scanSequence||file.files?.[0]!==selected)return;
      referenceSupplement='';softHeaderDateEvidence='';
      let text='';spatialDraft=null;spatialSignature='';columnDraft=null;columnSignature='';invoiceDraft=null;invoiceSignature='';shipToWords=[];shipToSignature='';showComparison(null,'');
      imageQualityBlocked=false;
      const isPdf=selected.type==='application/pdf'||/\.pdf$/i.test(selected.name);
      if(!isPdf){
        showQuality({level:'review',headline:'Checking photo readability',messages:['Checking focus, lighting and image detail before OCR.']});
        if(imageQuality){
          const photoCheck=await imageQuality.inspectImage(selected);
          if(sequence!==scanSequence||file.files?.[0]!==selected)return;
          photoPreflight=photoCheck;imageQualityBlocked=photoCheck.level==='reject';
          showQuality(photoCheck);
          if(imageQualityBlocked)throw new Error('The uploaded image is blank, unreadable or too small. Replace it with a complete document before OCR or stock verification.');
          if(photoCheck.level==='review')qualityNotice='Photo quality needs additional verification: '+photoCheck.messages.join(' ');
        }else showQuality({level:'review',headline:'Image quality unavailable',messages:['The quality pre-check is not supported. Review the uploaded original carefully.']});
      }else showQuality({level:'pass',headline:'PDF selected',messages:['Checking PDF text and table evidence. Scanned PDF pages can still need OCR review.']});
      if(selected.type==='application/pdf'||/\.pdf$/i.test(selected.name)){
        const pdf=await pdfText(selected,(message,error)=>{if(sequence===scanSequence)status(message,error);},options,docType.value);text=pdf.text;
        shipToWords=(pdf.pageWords||[]).flat();
        if(pdf.readabilityWarnings?.length){
          showQuality({level:'review',headline:'Scanned PDF pages need OCR review',messages:pdf.readabilityWarnings});
          qualityNotice=pdf.readabilityWarnings.join(' ');
        }
        const counter=window.RS8ReceiptColumnCount;
        const inferred=detectDocumentType(text);
        const counts=pdf.pageWords.map(words=>counter?.detect(words,inferred)).filter(Boolean);
        const pdfInvoice=inferred==='invoice' && window.RS8ReceiptInvoice?.parsePdfPages(pdf.pages,options,counter);
        const pdfPacking=inferred==='packing_slip' && window.RS8ReceiptSpatial?.parsePdfPages(pdf.pages,options,counter);
        if(pdfPacking){
          spatialDraft=pdfPacking.parsed;columnDraft=pdfPacking.count;
          qualityNotice=`Packing Slip: ${pdfPacking.count.count} product line(s) on ${pdfPacking.countedPages.length} product page(s) (${pdfPacking.pageCounts.join(' + ')} across all pages).`;
          if(pdfPacking.headerOnlyPages?.length)qualityNotice+=` Verified header-only page(s) ${pdfPacking.headerOnlyPages.join(', ')} contain no item rows; excluded from product count.`;
          if(pdfPacking.reviewPages.length)qualityNotice+=` Review page(s) ${pdfPacking.reviewPages.join(', ')} for unmatched products or incomplete cells.`;
          const review=pdfPacking.reviewPages.length>0||pdf.readabilityWarnings.length>0;
          showQuality({level:review?'review':'pass',headline:review?'Packing Slip pages need verification':'Packing Slip product pages identified',messages:[...pdf.readabilityWarnings,qualityNotice,'Verify every printed item, Shipped quantity and Units against the original before confirming.']});
        }else if(pdfInvoice){
          invoiceDraft=pdfInvoice.parsed;columnDraft=pdfInvoice.count;
          qualityNotice=`Detected ${invoiceDraft.rows.length} product line(s) on PDF page(s) ${pdfInvoice.countedPages.join(', ')}.`;
          if(invoiceDraft.overlapRows)qualityNotice+=` ${invoiceDraft.overlapRows} row(s) checked using separate overlapping PDF text cells.`;
          if(pdfInvoice.summaryPages.length)qualityNotice+=` Totals-only page(s) ${pdfInvoice.summaryPages.join(', ')} excluded from item count.`;
          if(pdfInvoice.reviewPages.length){
            qualityNotice+=` Check PDF page(s) ${pdfInvoice.reviewPages.join(', ')} against the original; add any missing lines or correct unreadable values before confirming.`;
          }
          const pdfNeedsReview=pdfInvoice.reviewPages.length>0||pdf.readabilityWarnings.length>0;
          showQuality({level:pdfNeedsReview?'review':'pass',headline:pdfNeedsReview?'PDF product pages need verification':'PDF product pages identified',messages:[...pdf.readabilityWarnings,qualityNotice,'Verify every product and quantity against the original before confirming.']});
        }else if(counts.length){
          const independentCount=counts.reduce((sum,c)=>sum+c.count,0);
          columnDraft={count:independentCount,type:inferred,
            basis:inferred==='packing_slip'?'Units / Shipped':'Quantity',
            confidence:counts.length===pdf.pageWords.length && counts.every(c=>c.confidence==='high')?'high':'review'};
          qualityNotice=`Table row count identified on ${counts.length} of ${pdf.pageWords.length} PDF page(s); verify all printed lines.`;
        }
      }
      else {status('Recognizing the original photo… OCR language files may need to load.');await ensureOcr();
        if(sequence!==scanSequence||file.files?.[0]!==selected)return;
        const original=(await recognize(selected,state=>{if(state.status==='recognizing text' && sequence===scanSequence)status(`Original OCR: ${Math.round((state.progress||0)*100)}%`);})).data;
        if(sequence!==scanSequence||file.files?.[0]!==selected)return;
        let chosen=original,analysis=null,enhancedScan=null;
        const invoiceScans=[{name:'original',data:original}];
        const processor=window.RS8ReceiptPreprocess;
        const counter=window.RS8ReceiptColumnCount,parser=window.RS8ReceiptParser,spatial=window.RS8ReceiptSpatial;
        if(processor){
          try{
            status('Automatically enhancing the photo (contrast, sharpening and upscaling)…');
            enhancedScan=await processor.enhance(selected);
            if(sequence!==scanSequence)return;
            status('Running enhanced OCR and comparing document rows…');
            const enhanced=(await recognize(enhancedScan.canvas,state=>{if(state.status==='recognizing text' && sequence===scanSequence)status(`Enhanced OCR: ${Math.round((state.progress||0)*100)}%`);})).data;
            if(sequence!==scanSequence)return;
            invoiceScans.push({name:'enhanced',data:enhanced});
            analysis=processor.selectBest([{name:'original',data:original},{name:'enhanced',data:enhanced}],{
              parser,spatial,counter,invoice:window.RS8ReceiptInvoice,reference:refHelpers,products:options,documentType:docType.value});
            chosen=analysis.best.data;
            const winner=analysis.best;
            const other=analysis.alternatives.find(candidate=>candidate!==winner);
            showComparison(`Automatic enhancement: ${winner.name==='enhanced'?'enhanced':'original'} OCR selected`,
              `Compared original and ${enhancedScan.enhancedWidth} × ${enhancedScan.enhancedHeight} enhanced image. `+
              `Selected ${winner.lineCount} candidate row(s), ${winner.unmatched} unmatched and ${winner.missing} needing quantity verification. `+
              `Other scan: ${other?.lineCount||0} row(s). Original upload is retained unchanged; verify all quantities and pages.`);
            if(!winner.reference&&other?.reference)referenceSupplement=other.reference;
            qualityNotice=`Compared original versus enhanced OCR; ${winner.name} scan selected. All values require verification.`;
          }catch(error){
            chosen=original;
            showComparison('Original OCR used',`Enhanced scan was unavailable (${error.message}). The original file is preserved; review or retry.`);
            qualityNotice='Enhanced OCR unavailable; using original OCR with manual verification.';
          }finally{if(enhancedScan?.canvas){enhancedScan.canvas.width=0;enhancedScan.canvas.height=0;}}
        }else{
          showComparison('Original OCR used','Automatic enhancement unavailable in this browser. Check the original document carefully.');
        }
        text=String(chosen?.text||'');
        // Use both independently recognized HEADER readings as template
        // evidence; choose item rows from the better OCR only. A shadow may
        // hide 'DELIVERY FORM' in the enhanced reading but not the original.
        const evidence=String(original?.text||'').slice(0,3500);
        if(evidence && evidence!==text.slice(0,3500))referenceSupplement+='\n'+evidence;
        shipToWords=window.RS8ReceiptColumnCount?.asWords(chosen)||[];
        const readability=imageQuality?.evaluateOcr(chosen);
        if(readability?.level==='review'){
          const originalWarning=qualityPanel?.dataset.level==='review';
          showQuality({level:'review',headline:'OCR readability requires review',
            messages:[...(originalWarning?[qualityDetail.textContent]:[]),readability.message],metrics:null});
          qualityNotice=(qualityNotice+' '+readability.message).trim();
        }
        const initialEvidence=text+'\n'+referenceSupplement;
        const printedCamera=sourceMethod==='camera'&&/\bDELIVERY\s+(?:FORM|RECEIPT)\b/i.test(initialEvidence);
        const detectedType=printedCamera?'invoice':detectDocumentType(initialEvidence);
        const firstColumnCount=counter?.detect(chosen,detectedType)||null;
        if(firstColumnCount)columnDraft=firstColumnCount;
        if(detectedType==='invoice' && !printedCamera && window.RS8ReceiptInvoice){
          let bestInvoice=chooseInvoiceScan(invoiceScans,options);
          if(bestInvoice){invoiceDraft=bestInvoice.parsed;columnDraft=bestInvoice.count;}
          const needsTableCrop=selected.size<160000 || !invoiceDraft ||
            !!invoiceDraft.missingQuantities || !!invoiceDraft.unmatched ||
            (columnDraft?.count||0)>(invoiceDraft?.rows?.length||0);
          if(needsTableCrop){
            status('Checking the Quantity column and first (bold) Item titles in a high-resolution table scan…');
            const cropData=await scanPhotoTable(selected,'invoice');
            if(sequence!==scanSequence||file.files?.[0]!==selected)return;
            if(cropData){
              const cropBest=chooseInvoiceScan([...invoiceScans,{name:'focused-table',data:cropData}],options);
              if(cropBest){bestInvoice=cropBest;invoiceDraft=cropBest.parsed;columnDraft=cropBest.count;}
            }
          }
          if(bestInvoice){
            const tally=bestInvoice.parsed.rows.length,review=bestInvoice.parsed.missingQuantities||0;
            showComparison(`Invoice Quantity rows: ${tally} review item(s)`,
              `Checked ${invoiceScans.length}${needsTableCrop?' + focused table':''} OCR reading(s); `+
              `using ${bestInvoice.name}. ${bestInvoice.parsed.quantityCellsRecovered||0} missing Quantity glyph position(s) `+
              `were recovered from matching Item / Amount baselines with blank quantities. `+
              `${review} quantity value(s) need verification. Only the first (bold) product title is used, not its repeated subtitle.`);
          }
        }
        const initialRef=refHelpers?.extractReference(initialEvidence,detectedType)?.value||'';
        const initialDate=window.RS8ReceiptDate?.extractDocumentDate(initialEvidence,detectedType,initialRef);
        // Every soft-copy photo gets an extra HEADER-only reading: small date
        // text is frequently dropped in the main two whole-image OCR passes.
        // Printed Delivery Forms keep their existing TIME-specific rule.
        const needsHeader=!initialRef || !initialDate?.value || !printedCamera;
        if(needsHeader){
          status(printedCamera?'Reading printed invoice number and TIME date from the header close-up…':
            detectedType==='packing_slip'?'Reading the Packing Slip date below TO-RS8 / TO-RDSPD…':'Reading the first date below the Invoice number…');
          const header=await scanPhotoHeader(selected,{printed:printedCamera,docKind:detectedType});
          if(!printedCamera)softHeaderDateEvidence=header;
          referenceSupplement+='\n'+header;
        }
        if(sequence!==scanSequence)return;
        if(printedCamera){
          status('Reading only the printed Quantity–Item table, excluding the header and footer…');
          printedTableText=await scanPrintedItemBand(selected);
          if(sequence!==scanSequence)return;
          qualityNotice+=' Printed Delivery Form item extraction uses a dedicated table crop.';
        }
        const isPacking=detectedType==='packing_slip';
        if(isPacking&&parser&&spatial){
          const basic=parser.getRows(text,options,'packing_slip');
          const mainSpatial=spatial.parseWords(chosen,options);
          let best=mainSpatial;
          const packingScans=invoiceScans.map(s=>({...s,data:s.data?{...s.data,rs8PackingContext:true}:null}));
          let alternate=spatial.chooseShippedFirstScan?.(packingScans,options)||null;
          const needCrop=!!alternate || basic.source==='text-shipped-first' || !best || best.rows.length<basic.rows.length ||
            best.missingQuantities>0 || best.unmatched>0 ||
            (selected.size<150000 && !(best.rows.length>=3 && best.missingQuantities===0 && best.unmatched===0));
          if(needCrop){
            status('Checking the Packing Slip table columns for additional rows or quantities…');
            const cropped=await scanPhotoTable(selected,'packing_slip');
            if(sequence!==scanSequence||file.files?.[0]!==selected)return;
            packingScans.push({name:'focused-table',data:cropped});
            if(cropped?.rs8FocusedColumns)packingScans.push({name:'independent-columns',data:cropped.rs8FocusedColumns});
            alternate=spatial.chooseShippedFirstScan?.(packingScans,options)||null;
            const hiRes=spatial.parseWords(cropped,options);
            const hiResColumn=counter?.detect(cropped,'packing_slip')||null;
            if(hiResColumn && (!columnDraft || hiResColumn.count>columnDraft.count ||
               (hiResColumn.count===columnDraft.count && hiResColumn.confidence==='high')))columnDraft=hiResColumn;
            if(hiRes && (!best || (hiRes.rows.length>=best.rows.length && scanQuality(hiRes)>scanQuality(best))))best=hiRes;
          }
          if(alternate){
            spatialDraft=alternate.parsed;columnDraft=alternate.count;
            // A longer explicit text pass is independent evidence of a missing
            // row. Keep its count visible; require reconciliation before posting.
            if(basic.source==='text-shipped-first'&&basic.rows.length>columnDraft.count)columnDraft={...columnDraft,count:basic.rows.length,confidence:'review'};
            qualityNotice+=' Shipped-first table checked across original, enhanced, focused table and independent column OCR readings. Verify every item and Shipped quantity.';
            showComparison('Packing Slip: '+spatialDraft.rows.length+' item row(s)', 'Selected '+alternate.name+' table reading; '+spatialDraft.missingQuantities+' quantity value(s) need verification. First and last rows included in the table scan.');
          }else if(best && best.rows.length>=basic.rows.length && scanQuality(best)>scanQuality(basic)){
            spatialDraft=best;
            qualityNotice+=' Enhanced table column alignment selected; double-check original data.';
          }
        }
      }
      if(sequence!==scanSequence||file.files?.[0]!==selected)return;
      if(!text.trim()){
        imageQualityBlocked=!isPdf;
        showQuality({level:'reject',headline:'No readable text from scan',messages:['Retake or replace the image. An image with visible text is needed before OCR review.']});
        throw new Error('No readable text was found in the document.');
      }
      let templateEvidence=text+'\n'+referenceSupplement+(sourceMethod==='camera'?'\n'+printedTableText:'');
      let template=window.RS8ReceiptTemplates?.inspect(templateEvidence,sourceMethod);
      if(!template?.allowed && !isPdf && sourceMethod==='upload' &&
         !/\bDELIVERY\s+(?:FORM|RECEIPT)\b/i.test(templateEvidence)){
        // One bounded retry with actual table pixels. This is intentionally
        // not a blanket bypass of an unsupported image or missing reference.
        status('Checking the original RS8 item-table layout at higher resolution…');
        const kind=detectDocumentType(templateEvidence)||
          (/\b(?:ORDERED|SHIPPED|PACKING\s*SLIP|T[O0]\s*-\s*RDSPD)\b/i.test(templateEvidence)?'packing_slip':'invoice');
        const tableProof=await scanSoftTableEvidence(selected,kind);
        if(sequence!==scanSequence||file.files?.[0]!==selected)return;
        if(tableProof){
          templateEvidence+='\n'+tableProof;
          template=window.RS8ReceiptTemplates?.inspect(templateEvidence,sourceMethod);
          if(template?.allowed)qualityNotice+=' Low-bandwidth JPEG: document table checked using focused source pixels.';
        }
      }
      if(!template?.allowed){
        imageQualityBlocked=true;templateApproved=false;detectedTemplate=null;
        showQuality({level:'reject',headline:'Unsupported document template',messages:[template?.reason||'Document format validation is unavailable.']});
        throw new Error(template?.reason||'Document format validation is unavailable.');
      }
      const independentlyDetected=detectDocumentType(templateEvidence);
      if(independentlyDetected && independentlyDetected!==template.type){
        throw new Error('Document heading and reference do not agree. Re-scan a single original with a clear official number.');
      }
      // Preserve warnings even after OCR switches between original/enhanced scans.
      if(photoPreflight?.level==='review')qualityNotice=(
        'Image pre-check requires manual review: '+photoPreflight.messages.join(' ')+' '+qualityNotice).trim();
      // An unidentified whole-page OCR is acceptable ONLY if the template
      // inspector independently confirmed its distinctive source structure.
      // A missing/unreadable official number still blocks Save/Apply.

      templateApproved=true;detectedTemplate=template;
      ocr.value=text.slice(0,60000);syncReviewedOcr();shipToSignature=ocr.value;
      if(detectedTemplate.variant==='printed_delivery'&&sourceMethod==='camera')printedTableSignature=ocr.value;
      if(spatialDraft)spatialSignature=ocr.value;
      if(invoiceDraft)invoiceSignature=ocr.value;
      if(columnDraft)columnSignature=ocr.value;
      fillDocumentReference(templateEvidence);
      fillDocumentDate(ocr.value+'\n'+referenceSupplement);
      parseText();
      if(!uploadDate?.value){
        status(detectedTemplate.variant==='printed_delivery'?
          'Printed Delivery Form recognized. The TIME date was not readable. Enter it in the unlocked Document date field and verify the printed original (never DUE DATE).':
          'Document recognized, but OCR could not read its date. Enter the date in the unlocked Document date field and verify the original.',false);
      }
    }catch(e){
      if(sequence!==scanSequence)return;
      templateApproved=false;invalidate();typeScanAttempted=true;dateScanAttempted=true;
      docType.value='';if(uploadDate)uploadDate.value='';
      if(manualTimePanel)manualTimePanel.hidden=true;
      renderDocumentType();renderDocumentDate();fillShipToCustomer();
      status(`${e.message} Scan a readable PDF, JPG, PNG, or WebP document before using scanned items.`,true);
      if(recognizedDetails)recognizedDetails.open=!!ocr.value.trim();
      section.hidden=true;
    }
    finally{if(sequence===scanSequence)button.disabled=false;}
  }
  renderDocumentType();renderDocumentDate();
  if(metadata)metadata.hidden=!stagedDocument;
  widget.querySelector('[data-rs8-scan]').addEventListener('click',scanReceipt);
  widget.querySelector('[data-rs8-parse]').addEventListener('click',parseText);
  widget.querySelector('[data-rs8-add-review-line]').addEventListener('click',()=>{
    const beforeRows=items.querySelectorAll('[data-rs8-review-row]').length;
    addRow();syncCountAfterReviewAction('add',beforeRows);
    invalidate();confirmed.checked=false;updateRequestButton();reconcile();statusAfterReviewAction();
  });
  file.addEventListener('change',()=>{
    scanSequence++;invalidate();confirmed.checked=false;items.replaceChildren();detectedRowCount=0;reconcile();section.hidden=true;
    referenceSupplement='';qualityNotice='';incompletePages=false;spatialDraft=null;spatialSignature='';columnDraft=null;columnSignature='';printedTableText='';printedTableSignature='';countManuallyEdited=false;
    if(manualTimePanel)manualTimePanel.hidden=true;
    if(manualTimeInput)manualTimeInput.value='';if(manualTimeAttest)manualTimeAttest.checked=false;
    if(documentDateSource)documentDateSource.value='ocr';
    imageQualityBlocked=false;photoPreflight=null;showQuality(null);showComparison(null,'');
    if(docLineCount)docLineCount.value='';if(countSource)countSource.textContent='The scan will count product rows using the document table columns.';
    if(pageWarning)pageWarning.hidden=true;referenceEdited=false;ref.value='';refHint.classList.remove('rs8-reference-review');refHint.textContent='';
    typeScanAttempted=false;dateScanAttempted=false;docType.value='';renderDocumentType();
    typeScanAttempted=false;dateScanAttempted=false;
    if(uploadDate){uploadDate.value='';renderDocumentDate();if(uploadDateHint){uploadDateHint.classList.remove('is-review');uploadDateHint.textContent='Waiting to read the document date in the header...';}}
    templateApproved=false;detectedTemplate=null;printedCustomerEdited=false;
    ocr.value='';syncReviewedOcr();shipToWords=[];shipToSignature='';fillShipToCustomer();
    const selected=file.files?.[0];nameDisplay.textContent=selected?`${selected.name} · ${(selected.size/1048576).toFixed(2)} MB`:'Invoice / Packing Slip · Max 10 MB';
    if(metadata)metadata.hidden=!selected&&!stagedDocument;
    if(scanAgain)scanAgain.hidden=!selected;
    uploadTile.classList.toggle('is-selected',!!selected);
    if(selected){status('Document selected. Scanning for its reference and item lines…');void scanReceipt();}
  });
  chooseFile?.addEventListener('click',()=>{
    // File pickers require a fresh browser user gesture. OCR initialization can
    // take several seconds, so on first use request a SECOND tap rather than
    // trying to open a system file picker after user activation has expired.
    if(navigator.onLine===false){status('Device is offline. Upload requires a working OCR engine.',true);return;}
    if(workerInstance){sourceMethod='upload';file.click();return;}
    void checkVision().then(()=>status('OCR ready. Tap Upload soft copy again to select your document.'))
      .catch(error=>status(error.message||'Document OCR unavailable. Cannot select file.',true));
  });
  scanner=window.RS8ReceiptCamera?.scanner(widget,photo=>{
    try{
      const dt=new DataTransfer();dt.items.add(photo);sourceMethod='camera';
      file.files=dt.files;file.dispatchEvent(new Event('change',{bubbles:true}));
    }catch(error){status('The browser cannot attach the captured photo. Update your mobile browser or choose Upload soft copy.',true);}
  },checkVision);
  openCamera?.addEventListener('click',async()=>{
    if(!scanner){status('Guided camera scanner is unavailable. Reload the page with a supported phone browser.',true);return;}
    try{await scanner.open();}catch(error){status(error.message||'Camera cannot start.',true);}
  });
  // Both upload workflows apply verified OCR allocations on confirmation.
  function verifyItemsForTransaction(){
    if(!form.querySelector('select[name="location_id"]')?.value){
      status('Select the warehouse / location before verifying these document items.',true);
      form.querySelector('select[name="location_id"]')?.focus();return;
    }
    if(navigator.onLine===false || !workerInstance){status('Document OCR engine is offline or unavailable. Scanned verification is disabled.',true);return;}
    if(!templateApproved&&!stagedDocument){status('Unsupported or unverified document template. Re-scan the original before applying.',true);return;}
    if(imageQualityBlocked){status('This photo failed the readability check. Upload a clearer original before applying scanned items.',true);qualityPanel?.scrollIntoView({block:'nearest'});return;}
    if(incompletePages){status('Document is incomplete: the photo appears to be one of multiple pages. Upload ALL pages as one PDF first.',true);return;}
    if(!file.files?.[0]&&!stagedDocument){status('Attach the original invoice or packing slip before applying.',true);return;}
    if(!docType.value){status('Document Type was not detected. Re-scan a clear original Invoice or Packing Slip before applying.',true);docTypeDisplay?.scrollIntoView({block:'nearest'});return;}
    if(!ref.value.trim()||ref.value.trim().length<3){status('Provide the invoice or packing slip official document reference.',true);ref.focus();return;}
    if(docType.value==='invoice'&&!invoiceReferenceValid(ref.value)){status(invoiceReferenceRule()+' Verify the original before applying.',true);ref.focus();return;}
    if(docType.value==='packing_slip'&&!/^IF[0-9]{4,9}$/.test(ref.value.trim().toUpperCase())){status('Packing Slip reference must be IF followed by the exact printed digits (above TO-RS8 or TO-RDSPD). Verify the original.',true);ref.focus();return;}
    if(uploadDate && !uploadDate.value && !legacyUndatedOutboundDraft){status('Document date is missing. For a printed Delivery Form, confirm the actual TIME date on the original, or retake; DUE DATE is never a substitute.',true);uploadDateDisplay?.scrollIntoView({block:'nearest'});return;}
    if(documentDateSource?.value.startsWith('manual_') && !stagedDocument &&
       !(manualTimeAttest?.checked&&manualTimeInput?.value===uploadDate.value&&
         (documentDateSource.value==='manual_document'||(documentDateSource.value==='manual_time'&&detectedTemplate?.variant==='printed_delivery'&&sourceMethod==='camera')))){
      status('Manual document date confirmation is incomplete. Verify the original date and tick its confirmation checkbox.',true);return;
    }
    const rows=Array.from(items.querySelectorAll('[data-rs8-review-row]'));
    // Every edit already recalculates its row. refreshRow() here would discard
    // the just-checked confirmation and create a stale-verification loophole.
    if(!reconcile()){
      status('Document completeness failed. Enter the original product-line count, add missing rows, remove confirmed duplicates and resolve quantities/product matches before Apply.',true);
      docLineCount?.focus();return;
    }
    if(!rows.length||rows.length>250||rows.some(r=>r.dataset.invalid==='yes')){status('Complete every item, BOX/PCS selection, and verified PCS/Box. Fix all mismatch warnings.',true);return;}
    if(direction==='outbound'&&!validAutomaticSourceBin()){
      refreshAutomaticBinFeedback();
      status('Releasing source bin is not configured for the selected warehouse. Ask Admin to configure MAIN (or exactly one active Available bin) before confirming this scanned release.',true);
      sourceBinFeedback?.scrollIntoView?.({block:'nearest'});
      return;
    }
    if(!confirmed.checked){status('Confirm all items, quantities and pages before applying.',true);return;}
    const assignedSourceBin=direction==='outbound'?automaticReleaseBin():'';
    const lineNodes=[];const auditRows=[];
    for(const [sourceIndex,row] of rows.entries()){
      const pid=row.querySelector('[data-rs8-review-product]').value;
      const qty=integer(row.querySelector('[data-rs8-review-source-qty]').value);
      const unit=row.querySelector('[data-rs8-review-unit]').value;
      const factor=unit==='pcs'?1:integer(row.querySelector('[data-rs8-review-factor]').value);
      const pcs=qty*factor;
      const allocations=window.RS8ReceiptQuality?.allocations ? window.RS8ReceiptQuality.allocations(row,pcs) : [{condition:'good',qty:pcs,bin:'',note:''}];
      if(!allocations?.length){status(`Item ${sourceIndex+1}: verify For Packaging / Damage PCS and the selected warehouse's configured quality bin.`,true);return;}
      for(const allocation of allocations){
        const clone=lineTemplate.content.cloneNode(true);const line=clone.querySelector('.item-line');
        line.querySelector('select[name="product_id[]"]').value=pid;
        line.querySelector('input[name="qty[]"]').value=String(allocation.qty);
        if(direction==='outbound')line.querySelector('select[name="bin_id[]"]').value=assignedSourceBin;
        const cond=line.querySelector('[data-rs8-condition]');if(cond)cond.value=allocation.condition;
        const bin=line.querySelector('select[name="quality_bin_id[]"]');if(bin)bin.value=allocation.bin;
        const note=line.querySelector('input[name="quality_note[]"]');if(note)note.value=allocation.note;
        line.dataset.rs8ReceiptAllocation='verified';
        line.dataset.rs8ReceiptAllocationCondition=allocation.condition;
        // Hidden payload carries the canonical source bin; OCR owns product and PCS.
        if(direction!=='receiving'){
          const qualityDisplay=document.createElement('div');
          qualityDisplay.className='rs8-v661-applied-quality';
          qualityDisplay.textContent=`${allocation.qty.toLocaleString('en-US')} PCS → ${allocation.condition==='good'?'Good':(allocation.condition==='for_packaging'?'For Packaging':'Damage')}${allocation.condition!=='good'?' · '+(line.querySelector('select[name="quality_bin_id[]"]')?.selectedOptions[0]?.textContent||''):''}`;
          line.appendChild(qualityDisplay);
        }
        auditRows.push({product_id:pid,source_line:sourceIndex+1,source_qty:qty,unit,pcs_per_box:factor,
          source_total_pcs:pcs,allocated_pcs:allocation.qty,condition:allocation.condition,total_pcs:allocation.qty,
          extracted_factor:docType.value==='packing_slip' && unit==='box'?(integer(row.dataset.extractedFactor)||factor):factor});
        lineNodes.push(line);
      }
    }
    lines.replaceChildren(...lineNodes);
    // Update the hidden allocation bin options directly. A synthetic warehouse
    // change would invalidate the just-verified OCR payload.
    const selectedWarehouse=form.querySelector('select[name="location_id"]')?.value||'';
    lines.querySelectorAll('select[data-scoped-bin-select]').forEach(select=>{
      Array.from(select.options).forEach(option=>{
        const allowed=!option.value||!!selectedWarehouse&&option.dataset.locationId===selectedWarehouse;
        option.disabled=!allowed;option.hidden=!allowed;
      });
    });
    syncReviewedOcr();
    if(direction==='outbound'&&!stagedDocument&&!ocrSnapshot?.value.trim()){
      status('The original scan text is missing. Scan again before submitting Releasing.',true);return false;
    }
    audit.value=JSON.stringify(auditRows);verified.value='yes';if(pagesVerified)pagesVerified.value='yes';applied.hidden=false;
    widget.dispatchEvent(new CustomEvent('rs8:receipt-applied',{bubbles:true,detail:{lines:rows.length}}));
    status(`${rows.length} invoice items verified and assigned to ${lineNodes.length} stock-condition line(s). Ready for approval submission.`);
    return true;
  }
  if(direction==='outbound')form.querySelector('select[name="location_id"]')?.addEventListener('change',()=>{
    items.querySelectorAll('[data-rs8-review-row]').forEach(row=>refreshRow(row));
    refreshAutomaticBinFeedback();
  });
  confirmed.addEventListener('change',()=>{
    if(!confirmed.checked){invalidate();return;}
    if(verifyItemsForTransaction()!==true){
      confirmed.checked=false;
      invalidate();
    }
  });
  widget.querySelector('[data-rs8-save-draft]')?.addEventListener('click',async ()=>{
    if(navigator.onLine===false||!workerInstance||!templateApproved){status('A working OCR scan of an accepted document template is required before saving a new-product request.',true);return;}
    if(imageQualityBlocked){status('This photo failed the readability check. Replace it with a clearer document before saving the request.',true);return;}
    if(incompletePages){status('Upload the complete multi-page document as one PDF before requesting new products.',true);return;}
    if(!draftConfirmed?.checked){status('Confirm the original item descriptions, quantities and all document pages in the New Product Request confirmation first. A Product Master match is NOT needed for this draft.',true);draftConfirmed?.focus();return;}
    if(widget.dataset.rs8IntakeAvailable!=='yes'){status('Ask Admin to install the v6.15 Product Verification migration first.',true);return;}
    if(!file.files?.[0]){status('Upload the original source document before requesting a new product.',true);return;}
    const selectedLocation=form.querySelector('[name="location_id"]')?.value||'';
    if(!selectedLocation){status('Select the warehouse where this pending transaction belongs.',true);return;}
    const rows=Array.from(items.querySelectorAll('[data-rs8-review-row]'));
    const expected=integer(docLineCount?.value);
    if(!rows.length||rows.length>250||!expected||expected>250||expected!==rows.length){
      status('Request New Product needs the confirmed total number of product lines on the original document. Add any missed rows before saving this draft.',true);docLineCount?.focus();return;
    }
    if(!docType.value){status('Document Type is missing. Re-scan a clear original before requesting a new product.',true);return;}
    if(docType.value==='invoice'&&!invoiceReferenceValid(ref.value)){status('New-product request blocked: '+invoiceReferenceRule(),true);ref.focus();return;}
    if(docType.value==='packing_slip'&&!/^IF[0-9]{4,9}$/.test(ref.value.trim().toUpperCase())){status('New-product request blocked: enter the exact Packing Slip IF number from the original before saving.',true);ref.focus();return;}
    if(uploadDate && !uploadDate.value && !legacyUndatedOutboundDraft){status('Document date is missing. Enter it in the unlocked Date field and verify the original, or retake a clearer scan.',true);return;}
    if(documentDateSource?.value.startsWith('manual_') &&
       !(manualTimeAttest?.checked&&manualTimeInput?.value===uploadDate.value&&
         (documentDateSource.value==='manual_document'||(documentDateSource.value==='manual_time'&&detectedTemplate?.variant==='printed_delivery'&&sourceMethod==='camera')))){
      status('Verify the exact document date against the original and check the manual date confirmation before saving the request.',true);return;
    }
    const records=[];
    for(const row of rows){
      const name=row.querySelector('[data-rs8-source-name]')?.value.trim()||'';
      if(name.length<3||name.length>240){status('Every scanned document line needs its original item description before saving a request.',true);row.querySelector('[data-rs8-source-name]')?.focus();return;}
      const unit=row.querySelector('[data-rs8-review-unit]').value;
      const qty=integer(row.querySelector('[data-rs8-review-source-qty]').value);
      const factor=integer(row.querySelector('[data-rs8-review-factor]').value);
      records.push({source_name:name,product_id:row.querySelector('[data-rs8-review-product]').value,source_qty:qty||'',unit,pcs_per_box:unit==='pcs'?1:(factor||'')});
    }
    if(!records.some(record=>!record.product_id)){status('Every row has a Product Master match. Use Apply Verified PCS, not Request New Product.',true);return;}
    const action=form.querySelector('input[name="action"]');
    if(!action){status('The transaction form is incomplete. Reload and retry.',true);return;}
    // The confirmation is asynchronous. Prevent a rapid double tap from
    // queueing two form.submit() calls for the same pending request.
    const requestButton=widget.querySelector('[data-rs8-save-draft]');
    if(requestButton?.dataset.rs8Saving==='1')return;
    if(requestButton){requestButton.dataset.rs8Saving='1';requestButton.disabled=true;}
    if(records.some(record=>!record.product_id)){
      const question='Save this scanned document and unmatched items as a PENDING new-product request? Supervisor reviews first and Admin approval is needed before the transaction resumes. No stock will change.';
      let accepted=false;
      try{
        accepted=!!await window.RS8EntryFeedback?.confirm?.(question,{form,title:'Save pending product request?',confirmText:'Save pending draft',cancelText:'Go back'});
      }catch(error){
        status(error?.message||'Could not confirm the pending request. Please retry.',true);
      }
      if(!accepted){if(requestButton){delete requestButton.dataset.rs8Saving;requestButton.disabled=false;}return;}
    }
    const payload=document.createElement('input');payload.type='hidden';payload.name='receipt_intake_payload';payload.value=JSON.stringify(records);form.appendChild(payload);
    let snap=form.querySelector('[name="receipt_ocr_snapshot"]');
    if(!snap){snap=document.createElement('input');snap.type='hidden';snap.name='receipt_ocr_snapshot';form.appendChild(snap);}
    snap.value=ocr.value.slice(0,60000);
    const dir=document.createElement('input');dir.type='hidden';dir.name='receipt_direction';dir.value=direction;form.appendChild(dir);
    if(pagesVerified)pagesVerified.value='yes';
    action.value='product_intake_submit';form.noValidate=true;form.submit();
  });
  if(resume){
    // Restore server-approved values after a modal closes without saving.
    // Draft data is never deleted; only unsaved edits are discarded.
    const restoreApprovedDraft=()=>{
    templateApproved=true;
    for(const [name,value] of Object.entries(resume.form||{})){
      const element=form.elements.namedItem(name);if(element&&'value' in element)element.value=String(value??'');
    }
    const warehouse=form.querySelector('select[name="location_id"]');
    if(warehouse){warehouse.value=String(resume.warehouse);warehouse.dispatchEvent(new Event('change',{bubbles:true}));}
    typeScanAttempted=true;dateScanAttempted=true;docType.value=resume.document?.type||'';renderDocumentType();ref.value=resume.document?.ref||'';
    ref.readOnly=true;
    if(documentDateSource)documentDateSource.value=String(resume.form?.receipt_date_source||'ocr');
    if(uploadDate){uploadDate.value=String(resume.form?.expected_date||'');renderDocumentDate();if(uploadDateHint)uploadDateHint.textContent=legacyUndatedOutboundDraft?'This earlier approved releasing draft did not save an issue date; no date has been assumed.':'Verified document date retained from the saved approved request (read-only).';if(legacyUndatedOutboundDraft&&uploadDateDisplay){uploadDateDisplay.textContent='Not recorded in legacy approved request';uploadDateDisplay.classList.remove('is-pending');}}
    ocr.value=resume.document?.ocr||'';syncReviewedOcr();shipToWords=[];shipToSignature='';fillShipToCustomer();
    nameDisplay.textContent=`Saved original document for approved request #${resume.id} (already secured on server)`;
    uploadTile.classList.add('is-selected');
    refHint.textContent='Approved original reference (read-only). Verify the source document; contact Admin if incorrect.';
    items.replaceChildren();
    detectedRowCount=resume.lines?.length||0;
    for(const line of resume.lines||[])addRow(line);
    if(docLineCount)docLineCount.value=String(resume.form?.receipt_document_line_count||'');
    if(metadata)metadata.hidden=false;
    reconcile();
    confirmed.checked=false;invalidate();
    status(`Restored ${resume.lines?.length||0} reviewed document line(s) from request #${resume.id}. Recheck every quantity and packaging detail, then tick the verification checkbox. The source upload is already saved.`);
    section.hidden=false;updateRequestButton();
    };
    restoreApprovedDraft();
    form.addEventListener('rs8:restore-approved-draft',restoreApprovedDraft);
  }
  form.addEventListener('submit',e=>{
    if(direction==='receiving'&&form.querySelector('[name="receiving_input_mode"]')?.value==='manual')return;
    if(!file.files?.[0]&&!stagedDocument)return; // existing manual entry works without receipt evidence
    if(!stagedDocument && (navigator.onLine===false || !workerInstance || !templateApproved)){e.preventDefault();status('Cannot submit: OCR is unavailable, offline, or the document template was not accepted.',true);return;}
    if(!docType.value || (uploadDate&&!uploadDate.value&&!legacyUndatedOutboundDraft)){e.preventDefault();status('Required document type/date is missing. If only the date failed OCR, enter and confirm it from the original.',true);return;}
    if(docType.value==='invoice'&&!invoiceReferenceValid(ref.value)){e.preventDefault();status('Invalid Invoice reference. '+invoiceReferenceRule(),true);ref.focus();return;}
    if(docType.value==='packing_slip'&&!/^IF[0-9]{4,9}$/.test(ref.value.trim().toUpperCase())){e.preventDefault();status('Invalid Packing Slip reference. Enter IF followed by the digits on the original document.',true);ref.focus();return;}
    if(verified.value!=='yes'){
      e.preventDefault();status('Before creating a receipt-based transaction, verify every scanned item and tick the confirmation checkbox.',true);
      section.hidden=false;
    }
  });
 }
});
