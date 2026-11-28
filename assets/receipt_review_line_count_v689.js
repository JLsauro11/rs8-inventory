'use strict';
/* v6.89 - Shared Receiving/Releasing OCR review row-count synchronization.
 * The original document still requires operator verification and PHP-side
 * reconciliation; a button click does not itself approve a transaction.
 */
(function(root){
  const parse=value=>{
    const s=String(value??'').trim();
    if(!s)return null;
    if(!/^[1-9]\d{0,2}$/.test(s))return NaN;
    const n=Number(s);
    return n<=250?n:NaN;
  };
  function adjust(previousValue,beforeRows,afterRows,action){
    const original=String(previousValue??'').trim();
    if(!Number.isInteger(beforeRows)||!Number.isInteger(afterRows)||
       beforeRows<0||afterRows<0||afterRows>250)return original;
    const expected=parse(original);
    if(Number.isNaN(expected))return original; // Do not silently fix invalid manual input.
    if(action==='remove'&&afterRows<beforeRows){
      if(expected===null)return afterRows?String(afterRows):'';
      // If the manually confirmed source count is already BELOW the OCR-card
      // count, removing one extra OCR card must not decrement that source count
      // to zero or turn one printed row into zero.
      if(expected<beforeRows)return original;
      const next=expected-(beforeRows-afterRows);
      return next>0?String(next):''; // Empty is never a valid posted receipt.
    }
    if(action==='add'&&afterRows>beforeRows){
      if(expected===null)return String(afterRows);
      // If there is already a missing source row, filling it should close that
      // gap; do not inflate the original printed count again.
      if(expected===beforeRows)return String(afterRows);
      return original;
    }
    return original;
  }
  const api=Object.freeze({adjust});
  if(root)root.RS8ReceiptReviewLineCount=api;
  if(typeof module==='object'&&module.exports)module.exports=api;
})(typeof window!=='undefined'?window:null);
