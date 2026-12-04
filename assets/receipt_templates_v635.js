'use strict';
/* v6.35. Template evidence is determined from OCR of the ORIGINAL file.
 * The browser does not accept arbitrary text edits as proof of a different template.
 * The server still validates type, reference, attachment and verified quantities.
 */
(function(root){
  const clean=text=>String(text||'').normalize('NFKC').replace(/[\u200b\u200e\u200f]/g,' ')
    .replace(/[‐‑‒–—]/g,'-').replace(/\s+/g,' ').toUpperCase().slice(0,60000);
  function inspect(rawText,source){
    const t=clean(rawText),photo=source==='camera';
    const reference=root.RS8ReceiptReference;
    const invoice=reference?.extractReference(rawText,'invoice')||{value:''};
    const packing=reference?.extractReference(rawText,'packing_slip')||{value:''};
    const delivery=/(?:\bDELIVERY\s+FORM\b|\bDELIVERY\s+RECEIPT\s+(?:NO|NUMBER)\b)/.test(t);
    // Conflicting numeric suffixes are never resolved by prefix spelling.
    if(invoice.ambiguous)return {allowed:false,type:'',variant:'',reason:'Conflicting Invoice references (prefix or digits) were detected. Scan a single complete original; never guess its official number.'};
    // Explicitly readable foreign INV families are NOT a damaged RS8 source.
    // Keep the existing manual-reference fallback for an unreadable header,
    // but never approve a fully printed INV-OTHER / INV-XXXX number.
    const foreignInvoiceFamily=[...t.matchAll(/(?:^|[^A-Z0-9])INV\s*[-_ ]\s*([A-Z0-9]{2,18})\s*[-_ ]\s*[0-9]{4,12}(?![A-Z0-9])/g)]
      .some(match=>!['RDSPD','RS8'].includes(match[1]));
    if(foreignInvoiceFamily)return {allowed:false,type:'',variant:'',reason:'Unsupported Invoice number family. Only the original INV-RDSPD- or INV-RS8- Sales Invoice references are accepted.'};
    const invNumber=!!invoice.value;
    const packingId=!!packing.value;
    const invoiceHeading=/\b(?:SALES\s+)?INVOICE\b/.test(t);
    const packingHeading=/\bPACKING\s+SLIP\b/.test(t);
    const invoiceColumns=/(?:\bQUANTITY\b|\bQTY\b|\bQUANT\w*\b)/.test(t) && /\bITEM\b/.test(t);
    const priceColumns=/(?:\bUNIT\s+PRICE\b|\bAMOUNT\b|\bSUBTOTAL\b)/.test(t);
    // Small PDF screenshots can mangle Quantity/Amount headers while still
    // retaining the official INV number, Terms/Options and numerous RS8 rows.
    const repeatedStockBrands=(t.match(/\b(?:RS[8B]|REDSPEED|ULTRA|NANOMOLY)\b/g)||[]).length>=2;
    // Template structure survives Messenger compression better than the
    // exact 'Quantity / Item / Amount' heading characters. Require the
    // official INV-RDSPD or INV-RS8 reference, recognizable product rows, numeric
    // quantities AND the original Invoice's financial/header features.
    // This is not a generic 'any image with a number' acceptance path.
    const rowLines=String(rawText||'').split(/\r?\n/);
    const qtySkuLines=rowLines.filter(line=>/^\s*[1-9]\d{0,3}\s+[^\n]{0,32}\b(?:RS[8B]|REDSPEED|ULTRA|NANOMOLY)\b/i.test(line)).length;
    const moneyEvidence=(t.match(/\bPHP|PH[PFR][0-9Oo,.]|\b(?:UNIT\s*PRICE|AMOUNT|SUBTOTAL)\b/g)||[]).length>=2;
    const invoiceHeaderEvidence=/\b(?:PREPARED|PREPARED\s*BY|OPTIONS|TERMS|BILL\s*TO|SHIP\s*TO|SALES\s*REP)\b/.test(t);
    const compressedInvoiceLayout=invNumber&&qtySkuLines>=2&&repeatedStockBrands&&moneyEvidence&&invoiceHeaderEvidence;
    const degradedSoftLayout=/\bTERMS\b/.test(t) && /\bOPTIONS\b/.test(t) && repeatedStockBrands;
    const invoiceLayout=invoiceColumns || (priceColumns && /\b(?:OPTIONS|PREPARED|TERMS|ITEM)\b/.test(t)) || degradedSoftLayout || compressedInvoiceLayout;
    // 'Units' is sometimes OCR'd as 'Unis'/'Unts' after JPEG messaging.
    // A Packing Slip is only accepted with its distinctive Ordered-Units-
    // Shipped table together with a Ship To section or a supported TO header; it
    // cannot fall back to generic quantity rows or another document family.
    const packingColumns=(/\bORDERED\b/.test(t) && /\bSHIPPED\b/.test(t) && /\b(?:UNITS?|UNIS|UNTS)\b/.test(t)) || /\bITEM(?:S| DESCRIPTION)?\s+SHIPPED\s+(?:UNITS?|UNIS|UNTS)\b/.test(t);
    const packingTransfer=/\bT[O0]\s*[-:_ ]?\s*R\s*(?:D\s*S\s*P\s*D|S\s*[8B])\b/.test(t);
    const packingStructure=packingColumns && (/\bSHIP\s*TO\b/.test(t)||packingTransfer);
    const packingLayout=(packingHeading && (packingColumns || /\bSHIP\s*TO\b/.test(t))) ||
      (packingStructure && (packingId || repeatedStockBrands && packingTransfer));
    const compressedPackingLayout=packingStructure&&repeatedStockBrands&&
      (packingId || packingTransfer);
    const invoiceSoft= (invNumber || invoiceHeading) && invoiceLayout &&
      (invoiceHeading || /\b(?:BILL\s*TO|SHIP\s*TO|TERMS|PREPARED|PARTNER|OPTIONS|PHP)\b/.test(t));
    // Printed Delivery Forms have their own heading but are INVOICE-origin
    // source documents ONLY when they show the INV-RDSPD reference.
    // INV-RS8 is supported on Sales Invoice soft copies / photos, not as
    // a guess for the different printed Delivery Form family.
    const printed=photo && delivery && invoice.value.startsWith('INV-RDSPD-') &&
      (invoiceLayout || /\b(?:BILL\s*TO|SHIP\s*TO|SUBTOTAL)\b/.test(t));
    const ambiguous=!!(invNumber && packingId && !delivery);
    if(ambiguous)return {allowed:false,type:'',variant:'',reason:'Both Invoice and Packing Slip reference patterns were found. Scan one complete original at a time.'};
    if(printed)return {allowed:true,type:'invoice',variant:'printed_delivery',label:'Printed Delivery Form (Invoice)',confidence:invoice.confidence};
    if(invoiceSoft && !delivery)return {allowed:true,type:'invoice',variant:'digital_invoice',label:'Sales Invoice',confidence:invoice.confidence};
    if((packingLayout || compressedPackingLayout) && !delivery && (!invNumber || packingId))return {allowed:true,type:'packing_slip',variant:'digital_packing',label:'Packing Slip',confidence:packing.confidence};
    const reason=delivery && !photo ?
      'Printed Delivery Forms are accepted only through Take photo. Choose a Sales Invoice or Packing Slip soft copy for Upload.' :
      delivery && invNumber && !invoice.value.startsWith('INV-RDSPD-') ?
      'Printed Delivery Form must have INV-RDSPD- as its official number. INV-RS8- is accepted on Sales Invoice documents, not as a printed Delivery Form replacement.' :
      delivery && !invNumber ?
      'The printed Delivery Form numeric suffix was not readable. The prefix INV-RDSPD- is fixed; retake with the DELIVERY RECEIPT NO. and complete trailing digits sharp inside the content guide.' :
      'Unrecognized document layout. Only the RS8 Sales Invoice or Packing Slip template is accepted for Upload; Take photo also accepts the matching printed Delivery Form.';
    return {allowed:false,type:'',variant:'',reason};
  }
  root.RS8ReceiptTemplates={inspect};
  if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptTemplates;
})(typeof window!=='undefined'?window:globalThis);
