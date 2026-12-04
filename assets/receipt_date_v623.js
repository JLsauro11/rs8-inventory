'use strict';
/* Conservative document-date detection: never substitute a due/expiry date. */
(function(root){
  function isoDate(value){
    const text=String(value||'').replace(/\s*([-\/.])\s*/g,'$1').trim();
    let y,m,d,match;
    if((match=text.match(/^(20\d{2})[-\/.](\d{1,2})[-\/.](\d{1,2})$/))){
      [,y,m,d]=match;
    }else if((match=text.match(/^(\d{1,2})[-\/.](\d{1,2})[-\/.](20\d{2})$/))){
      [,m,d,y]=match;
    }else return '';
    y=Number(y);m=Number(m);d=Number(d);
    const date=new Date(Date.UTC(y,m-1,d));
    if(date.getUTCFullYear()!==y||date.getUTCMonth()!==m-1||date.getUTCDate()!==d)return '';
    return `${y}-${String(m).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
  }
  const DATE_PATTERN=/(?:20\d{2}\s*[-\/.]\s*\d{1,2}\s*[-\/.]\s*\d{1,2}|\d{1,2}\s*[-\/.]\s*\d{1,2}\s*[-\/.]\s*20\d{2})/g;
  function datesInLine(line){
    return Array.from(line.matchAll(DATE_PATTERN)).map(m=>({date:isoDate(m[0]),index:m.index||0})).filter(x=>x.date);
  }
  // v6.64: Official Packing Slips use TO-RDSPD or TO-RS8 in the header;
  // IF... is the independent official Packing Slip reference. Never derive
  // dates from a different document family or invent unreadable digits.
  // Reconstruct embedded header lines from actual PDF text coordinates.
  function packingPdfHeaderLines(words){
    const sorted=(words||[]).filter(w=>w?.text?.trim()&&Number.isFinite(w.bbox?.x0)&&Number.isFinite(w.bbox?.y0)&&Number.isFinite(w.bbox?.y1))
      .map(w=>({text:w.text.trim(),x:w.bbox.x0,y:(w.bbox.y0+w.bbox.y1)/2})).sort((a,b)=>a.y-b.y||a.x-b.x);
    const rows=[];
    for(const w of sorted){
      let row=rows[rows.length-1];
      if(!row||Math.abs(w.y-row.y)>2){row={y:w.y,words:[]};rows.push(row);}
      row.words.push(w);
    }
    const lines=rows.map(r=>r.words.sort((a,b)=>a.x-b.x).map(w=>w.text).join(' '));
    const table=lines.findIndex(l=>/^(?:ITEM|DESCRIPTION|ORDERED|SHIPPED|QUANTITY|SUBTOTAL|TOTAL)\b/i.test(l));
    const header=lines.slice(0,table<0?90:Math.min(90,table)).join('\n');
    return /\bIF\s*[-_]?\s*\d{4,9}(?![A-Z0-9])/i.test(header)?header:'';
  }
  function extractPackingSlipDate(source,reference,options){
    const none=(source,ambiguous=false)=>({value:'',confidence:'none',source,ambiguous});
    const full=String(source||'').replace(/[\u200b\u200e\u200f]/g,' ').replace(/[‐‑‒–—]/g,'-').slice(0,60000);
    const focused=String(options?.focusedHeader||'').replace(/[\u200b\u200e\u200f]/g,' ').replace(/[‐‑‒–—]/g,'-').slice(0,12000);
    const ref=String(reference||'').toUpperCase().replace(/\s/g,'');
    const pdfHeaders=(Array.isArray(options?.packingPdfHeaders)?options.packingPdfHeaders:[]).slice(0,4)
      .filter(v=>typeof v==='string'&&v.trim()).map(v=>v.replace(/[\u200b\u200e\u200f]/g,' ').replace(/[‐‑‒–—]/g,'-').slice(0,12000));
    const combined=[full,focused,...pdfHeaders].join('\n');
    // This is a Packing Slip-specific parser: require a recognized Packing
    // Slip heading OR a valid IF-family reference before using the TO marker.
    const packingEvidence=/\bPACKING\s*SLIP\b/i.test(combined) || /^IF\d{4,9}$/.test(ref);
    if(!packingEvidence)return none('Packing Slip heading or official IF reference was not verified');
    // Do not let an obviously conflicting, fully readable IF number silently
    // accompany an operator-typed reference. Suspect OCR is review-only.
    const readableIF=[...combined.matchAll(/\bIF\s*[-_]?\s*(\d{4,9})(?![A-Z0-9])/gi)].map(x=>'IF'+x[1]);
    if(new Set(readableIF).size>1||(/^IF\d{4,9}$/.test(ref)&&readableIF.some(v=>v!==ref)))
      return none('OCR reference and entered Packing Slip IF number disagree; check the original',true);
    // OCR can separate letters or read the printed 8 as B. Restrict this
    // anchor to the two known RS8 Packing Slip transfer-number families.
    const toPattern=/(?:^|[^A-Z0-9])T\s*[O0]\s*[-:_ ]?\s*R\s*(?:D\s*S\s*P\s*D|S\s*[8B])(?:\s*[-:_]\s*[A-Z0-9]{3,12})?/i;
    // Accept a complete SO number only in the verified IF header, not an
    // arbitrary date or sales order in the body. Existing TO rules unchanged.
    const soPattern=/(?:^|[^A-Z0-9])SO\s*-\s*[A-Z0-9]{2,16}\s*-\s*\d{3,12}(?![A-Z0-9-])/i;
    const stop=/\b(?:DUE\s+DATE|SHIP\s+TO|BILL\s+TO|ITEM|ORDERED|SHIPPED|SUBTOTAL|TOTAL|QUANTITY|PHONE)\b|^DATE\b/i;
    function matchingIF(value){
      return [...value.matchAll(/\bIF\s*[-_]?\s*(\d{4,9})(?![A-Z0-9])/gi)].some(m=>!ref||'IF'+m[1]===ref);
    }
    function read(source,label){
      const lines=source.split(/\r?\n/).map(v=>v.trim()).filter(Boolean);
      const dates=[];
      // Only the actual TOP HEADER. Never follow an unrelated transfer code
      // in an item table or footer (or use the independent Date/Phone row).
      const limit=Math.min(lines.length,label==='focused header'?65:90);
      let pastShipTo=false;
      for(let i=0;i<limit;i++){
        const line=lines[i];
        if(/^(?:ITEM\b|ORDERED\b|SHIPPED\b|SUBTOTAL\b|TOTAL\b|QUANTITY\b)/i.test(line))break;
        if(/\b(?:SHIP\s+TO|BILL\s+TO)\b/i.test(line))pastShipTo=true;
        const transfer=line.match(toPattern),sales=line.match(soPattern);
        const marker=transfer||sales;
        if(!marker)continue;
        if(!transfer&&(pastShipTo||!matchingIF(lines.slice(Math.max(0,i-3),i).concat(line.slice(0,marker.index||0)).join('\n'))))continue;
        for(let j=i;j<=Math.min(i+2,limit-1);j++){
          if(j>i&&(stop.test(lines[j])||toPattern.test(lines[j])||soPattern.test(lines[j])||matchingIF(lines[j])))break;
          const tail=j===i?lines[j].slice((marker.index||0)+marker[0].length):lines[j];
          if(/\b(?:DUE|EXPIRY|PAYMENT|DELIVERY|SHIP(?:PED|PING)?)\s+DATE\b/i.test(tail))break;
          const tokens=datesInLine(tail);
          if(tokens.length>1)return [{ambiguous:true}];
          if(tokens.length===1){
            dates.push({value:tokens[0].date,label,anchor:transfer?'TO-RS8 / TO-RDSPD':'SO sales-order reference',confidence:j<=i+1?'high':'review'});
            break;
          }
          // Do not skip an invalid/damaged first date in favor of a later date.
          if(!transfer&&/\d[\w\s]*[/.]\s*[\w]+[/.]\s*[\w]+/.test(tail))break;
        }
      }
      return dates;
    }
    const found=read(full,'AI source transcription').concat(focused.trim()?read(focused,'focused header'):[],...pdfHeaders.map(v=>read(v,'original PDF text')));
    if(found.some(x=>x.ambiguous))return none('Conflicting dates on one Packing Slip transfer line; confirm the original',true);
    const headerDates=[...new Set(found.map(x=>x.value))];
    if(headerDates.length>1)return none('Conflicting Packing Slip transfer / sales-order header dates; confirm the original',true);

    // Packing Slips also print a separate Date / Phone table near the top.
    // This is a *labeled* supporting date, never a random date from an item
    // line, phone number, invoice due date or the document filename.
    // It lets a real Packing Slip recover when small TO text becomes unreadable.
    function readDateRow(source,label){
      const lines=source.split(/\r?\n/).map(v=>v.trim()).filter(Boolean);
      const limit=Math.min(lines.length,95),results=[];
      for(let i=0;i<limit;i++){
        if(/^(?:ITEM|ORDERED|SHIPPED|QUANTITY|SUBTOTAL|TOTAL)\b/i.test(lines[i]))break;
        if(!/^DATE\b/i.test(lines[i]))continue;
        let matches=datesInLine(lines[i]);
        if(matches.length>1)return [{ambiguous:true}];
        if(!matches.length){
          for(let j=i+1;j<=Math.min(i+2,limit-1);j++){
            if(/^(?:ITEM|ORDERED|SHIPPED|PHONE|SUBTOTAL|TOTAL|SHIP\s+TO|PACKING\s+SLIP)\b/i.test(lines[j]))break;
            matches=datesInLine(lines[j]);
            if(matches.length)break;
          }
        }
        if(matches.length>1)return [{ambiguous:true}];
        if(matches.length===1)results.push({value:matches[0].date,label});
      }
      return results;
    }
    const labeled=readDateRow(full,'AI source transcription').concat(focused.trim()?readDateRow(focused,'focused header'):[],...pdfHeaders.map(v=>readDateRow(v,'original PDF text')));
    if(labeled.some(x=>x.ambiguous))return none('Conflicting dates on the Packing Slip Date row; confirm the original',true);
    const tableDates=[...new Set(labeled.map(x=>x.value))];
    if(tableDates.length>1)return none('Conflicting Packing Slip Date-row readings; confirm the original',true);
    if(headerDates.length===1){
      if(tableDates.length===1&&tableDates[0]!==headerDates[0])
        return none('Packing Slip TO header date and Date row disagree; confirm the original',true);
      const picked=found.find(x=>x.value===headerDates[0]&&x.confidence==='high')||found[0];
      return {value:headerDates[0],confidence:picked.confidence,ambiguous:false,
        source:'Packing Slip date directly below '+picked.anchor+' ('+picked.label+')'};
    }
    if(tableDates.length===1){
      // Do not claim high confidence without an observed TO anchor. The user
      // still verifies this exact labeled date against the original.
      return {value:tableDates[0],confidence:'review',ambiguous:false,
        source:'Packing Slip labeled Date / Phone row ('+labeled[0].label+')'};
    }
    return none('Packing Slip transfer / sales-order header date and labeled Date row were unreadable; manually confirm from the original');
  }
  function extractDocumentDate(source,type,reference,options){
    if(type==='packing_slip')return extractPackingSlipDate(source,reference,options);
    const focused=typeof options?.focusedHeader==='string'?options.focusedHeader.trim():'';
    if(focused && (type==='invoice'||type==='packing_slip')){
      const fromHeader=extractDocumentDate(focused,type,reference);
      if(fromHeader.value){
        const fromFull=extractDocumentDate(source,type,reference);
        if(fromFull.value && fromFull.value!==fromHeader.value)return {value:'',confidence:'none',ambiguous:true,source:'Full-document and focused header dates disagree; verify the original'};
        if(fromFull.ambiguous)return fromFull;
        return {...fromHeader,source:'Focused header OCR: '+fromHeader.source};
      }
      if(fromHeader.ambiguous)return fromHeader;
    }
    const text=String(source||'').replace(/[\u200b\u200e\u200f]/g,' ').replace(/[‐‑‒–—]/g,'-').slice(0,60000);
    const lines=text.split(/\r?\n/).map(s=>s.trim()).filter(Boolean);
    const isInvoice=type==='invoice';
    const printed=isInvoice && /\bDELIVERY\s+(?:FORM|RECEIPT)\b/i.test(text.slice(0,3000));
    const normalize=value=>String(value||'').toUpperCase().replace(/[^A-Z0-9]/g,'')
      .replace(/^I[NM][VYW]RDSPD/,'INVRDSPD');
    const refKey=normalize(reference);
    let anchor=-1;
    for(let i=0;i<Math.min(lines.length,120);i++){
      const key=normalize(lines[i]);
      if(refKey.length>=5&&key.includes(refKey)){anchor=i;break;}
      if(!refKey){
        if(isInvoice&&/\bIN[VY]\s*[-_ ]?\s*(?:RDSPD|RS8)\s*[-_ ]\s*\d{4,12}\b/i.test(lines[i])){anchor=i;break;}
        if(!isInvoice&&/\bIF\s*[-_ ]?\s*\d{4,9}\b/i.test(lines[i])){anchor=i;break;}
      }
    }
    // Printed Delivery Forms print a DUE DATE above the separate TIME field.
    // Never infer the issue date from the due date, even if they happen to
    // match in an example. Only an explicit TIME (OCR: IME / TME) anchor or
    // explicit issue-date field can verify this field.
    if(printed){
      // A focused header OCR reading is appended AFTER the main document OCR.
      // The old 20-line window after the FIRST reference never inspected that
      // supplemental scan, even when it successfully read TIME 05/06/2026.
      // Search all OCR passes, accept only dates explicitly attached to TIME,
      // and reject contradictory dates. DUE DATE is never a substitute.
      const timePattern=/\b(?:T[I1L]ME|[I1L]ME|TME)\b/i;
      const foundDates=[];
      for(let i=0;i<Math.min(lines.length,1500);i++){
        const line=lines[i];
        const timeAt=line.search(timePattern);
        const issuedAt=line.search(/\b(?:DATE\s+(?:ISSUED|OF\s*ISSUE|PRINTED)|ISSUE\s+DATE)\b/i);
        if(timeAt<0 && issuedAt<0)continue;
        const from=Math.max(0,timeAt>=0?timeAt:issuedAt);
        const inline=datesInLine(line.slice(from));
        if(inline.length===1){foundDates.push(inline[0].date);continue;}
        if(inline.length>1)continue;
        for(let j=i+1;j<=Math.min(i+2,lines.length-1);j++){
          if(/\b(?:DUE|EXPIRY|PAYMENT)\s*DATE\b/i.test(lines[j]))break;
          if(timePattern.test(lines[j])||/\b(?:DATE|TERMS)\b/i.test(lines[j]))break;
          const dates=datesInLine(lines[j]);
          if(dates.length===1){foundDates.push(dates[0].date);break;}
          if(dates.length>1)break;
        }
      }
      const unique=[...new Set(foundDates)];
      if(unique.length>1)return {value:'',confidence:'none',source:'Conflicting TIME date readings; verify the original',ambiguous:true};
      if(unique.length===1)return {value:unique[0],confidence:'review',source:'printed form TIME / issue-date field in original or focused OCR',ambiguous:false};
      return {value:'',confidence:'none',source:'Printed Delivery Form TIME/issue date not readable; DUE DATE cannot substitute',ambiguous:false};
    }
    // Soft-copy dates come from the document HEADER, not the first arbitrary
    // calendar date anywhere in OCR text. Multiple OCR passes may be appended;
    // inspect EVERY official reference anchor rather than stopping at the first
    // (possibly incomplete) full-page reading.
    const normalizeLine=value=>normalize(value).replace(/(?:1F|LF)(?=\d{4,12})/g,'IF');
    const anchorKey=normalizeLine(reference);
    const anchors=[];
    for(let i=0;i<lines.length;i++){
      const key=normalizeLine(lines[i]);
      if(anchorKey.length>=5 && key.includes(anchorKey)){anchors.push(i);continue;}
      if(!anchorKey && (isInvoice?/INV(?:RDSPD|RS8)\d{4,12}/:/IF\d{4,12}/).test(key))anchors.push(i);
    }
    if(!anchors.length)return {value:'',confidence:'none',source:'Official reference not found in the OCR date evidence',ambiguous:false};

    function looksDamagedInvoiceDate(line){
      // OCR can convert the FIRST issue date into '1Or202026' while reading
      // the later due-date as a valid 2/19/2026. Never skip the damaged first
      // date-looking row and silently substitute the later one.
      const token=String(line||'').trim().replace(/\s+/g,'');
      const digitCount=(token.match(/\d/g)||[]).length;
      return token.length>=6 && token.length<=18 && digitCount>=5 &&
        /(?:[/.\-]|20\d{2})/.test(token) && !isoDate(token) &&
        !/\b(?:INV|IF|RDSPD|RS8)\b/i.test(token);
    }
    function readHeader(anchorIndex){
      const limit=Math.min(lines.length,anchorIndex+(isInvoice?16:24));
      for(let j=anchorIndex;j<limit;j++){
        const line=lines[j];
        // The second invoice date is its payment/due date. Do NOT substitute
        // it for the first date if the issue-date row was not recognized.
        if(/\b(?:DUE|EXPIRY|PAYMENT)\s*(?:DATE)?\b/i.test(line))break;
        if(j>anchorIndex && /\b(?:BILL\s+TO|SHIP\s+TO|PREPARED\s+BY|TERMS|QUANTITY|UNIT\s+PRICE|SUBTOTAL|TOTAL|ORDERED|SHIPPED)\b/i.test(line))break;
        let values=datesInLine(line);
        if(j===anchorIndex){
          // Avoid unrelated text BEFORE the invoice/packing reference on a
          // single flattened PDF row. Dates after the reference count.
          const key=normalizeLine(line);
          const at=anchorKey?key.indexOf(anchorKey):-1;
          if(at>=0 && at+anchorKey.length<key.length){
            const label=String(reference||'').replace(/[.*+?^${}()|[\]\\]/g,'\\$&');
            const rawRef=line.search(new RegExp(label,'i'));
            if(rawRef>=0)values=datesInLine(line.slice(rawRef+String(reference).length));
          }
        }
        if(!values.length){
          if(isInvoice && j>anchorIndex && looksDamagedInvoiceDate(line))return null;
          continue;
        }
        return {value:values[0].date,confidence:j<=anchorIndex+4?'high':'review',
          source:(isInvoice?'Sales Invoice':'Packing Slip')+' first date below official reference',ambiguous:false};
      }
      return null;
    }
    const detected=anchors.map(readHeader).filter(Boolean);
    const unique=[...new Set(detected.map(d=>d.value))];
    if(unique.length>1)return {value:'',confidence:'none',ambiguous:true,
      source:'Conflicting dates under repeated official references; check the original'};
    if(unique.length===1){
      const date=detected.find(d=>d.value===unique[0]);
      // On Packing Slips, the separate Date table row should agree with the
      // IF header date when both are readable; it is not a new reference.
      if(!isInvoice){
        const tableDates=[];
        const start=anchors[0],stop=Math.min(lines.length,start+55);
        for(let j=start+1;j<stop;j++){
          if(/\b(?:ITEM|ORDERED|SHIPPED)\b/i.test(lines[j]))break;
          if(!/^\s*DATE\b/i.test(lines[j]))continue;
          const same=datesInLine(lines[j]);
          if(same.length===1)tableDates.push(same[0].date);
          else if(!same.length&&j+1<stop){const next=datesInLine(lines[j+1]);if(next.length===1)tableDates.push(next[0].date);}
        }
        if(tableDates.some(d=>d!==date.value))return {value:'',confidence:'none',ambiguous:true,source:'Packing Slip header date and Date row disagree'};
      }
      return date;
    }
    // Some Packing Slip OCR readings skip the tiny date below IF004991 but
    // clearly read the printed Date row near the top of the same document.
    if(!isInvoice){
      const candidates=[];
      const start=anchors[0],stop=Math.min(lines.length,start+55);
      for(let j=start+1;j<stop;j++){
        if(/\b(?:ITEM|ORDERED|SHIPPED)\b/i.test(lines[j]))break;
        if(!/^\s*DATE\b/i.test(lines[j]))continue;
        const same=datesInLine(lines[j]);
        if(same.length===1)candidates.push(same[0].date);
        else if(!same.length&&j+1<stop){const next=datesInLine(lines[j+1]);if(next.length===1)candidates.push(next[0].date);}
      }
      const dedup=[...new Set(candidates)];
      if(dedup.length>1)return {value:'',confidence:'none',source:'Conflicting Packing Slip Date rows',ambiguous:true};
      if(dedup.length===1)return {value:dedup[0],confidence:'review',source:'Packing Slip Date row confirmed under IF header',ambiguous:false};
    }
    return {value:'',confidence:'none',source:'Date directly below official reference was not readable',ambiguous:false};
  }
  root.RS8ReceiptDate={extractDocumentDate,isoDate,packingPdfHeaderLines};
  if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptDate;
})(typeof window!=='undefined'?window:globalThis);
