'use strict';
const assert=require('node:assert/strict');
require('../assets/receipt_parser_v617.js');
const spatial=require('../assets/receipt_spatial_v618.js');
const names=['Rs8 Center Spring 1000rpm Beat Fi','Rs8 Center Spring 1200rpm Beat Fi','Rs8 Center Spring 1200rpm Pcx/Adv','Rs8 Center Spring 1000rpm Mio','Rs8 Center Spring 1500rpm Mio','Rs8 Center Spring 1000rpm N-Max / Aerox / M3','Rs8 Center Spring 1200rpm N-Max / Aerox / M3','Rs8 Center Spring 1500rpm N-Max / Aerox / M3','Rs8 Center Spring 1800rpm N-Max / Aerox / M3','Rs8 Center Spring 1200rpm Xmax'];
const quantities=[110,110,1190,550,550,1656,1430,1430,220,33];
const products=names.map((name,i)=>({name,id:i+1}));
const header=[['Item',46.67,309.33,24.33,12.67,95.9],['Shipped',556.33,310.33,37.67,10,87.8],['Units',605.67,310.67,24.67,7.67,87.8]];
// Actual local Tesseract OCR of separate source-image strips, with Item
// words grouped by OCR line; coordinates mapped back to the original image.
const itemBoxes=[
[48.2,336.8,180,11,87],[48.4,349.8,171.2,11,77.4],
[48.2,370.8,180,11,77.3],[48.4,383.8,171.2,11,88.8],
[48.2,403.8,187,11,86.9],[48.4,417.8,178,11,87.9],
[48.2,437.8,163.8,11,88.1],[48.4,451.8,156.8,11,91.1],
[48.2,471.8,163.8,11,62.6],[48.4,484.8,156.8,11,87.7],
[48.2,505.8,245.2,11,88.5],[48.4,518.8,234,11,87.4],
[48.2,539.8,245,11,86.6],[48.4,552.8,234,11,85.5],
[48.2,573.8,245.2,11,84.5],[48.4,586.8,234,11,89.5],
[48.2,607.8,245.2,11,80.8],[48.4,620.8,234,11,90.6],
[48.2,641.8,174.2,11,91],[48.4,654.8,165.6,11,88.9]];
const shipped=[['110',576.8,333.8,16.8,8.6,96.6],['110',577,367.8,16.6,8.4,96.9],['1,190',568,401.8,25.4,9.8,96.5],['550',576,435.8,17.6,8.6,96.7],['550',576,469.8,17.6,8.6,96.9],['1,656',568,503.8,25.4,9.8,96.7],['1,430',568,537.8,25.4,9.8,96.8],['1,430',568,570.8,25.6,9.6,96.1],['220',576,604.8,17.4,8.6,96.6],['33',581.8,638.8,11.6,8.6,97]];
const units=[['pe',605.8,335.8,10.6,8.8,68.9],['pc',605.8,369.8,10.8,8.8,82.8],['pe',605.8,403.8,10.6,9,63.7],['pe',605.8,437.8,10.6,9,74],['pc',605.8,471.8,10.6,8.8,63.4],['pec',605.8,505.8,10.6,8.8,60.9],['pe',605.8,539.8,10.6,9,67.6],['pe',605.8,572.8,10.4,9,75.9],['pc',605.8,606.8,10.6,9.2,66.7],['pc',605.8,640.8,10.6,8.8,86.1]];
const makeWord=([text,x,y,w,h,confidence])=>({text,bbox:{x0:x,y0:y,x1:x+w,y1:y+h},confidence});
const lines=itemBoxes.map((b,i)=>[names[Math.floor(i/2)],...b]);
const full={rs8PackingContext:true,words:[...header,...lines,...shipped,...units].map(makeWord)};
const detected=spatial.shippedFirstOcr(full,products);
assert.equal(detected.rows.length,10);
assert.deepEqual(detected.rows.map(r=>r.qty),quantities);
assert.deepEqual(detected.rows.map(r=>r.sourceName),names);
assert.equal(detected.rows.reduce((n,r)=>n+r.qty,0),7279);
assert.equal(detected.rows[0].unit,'','pe is not automatically treated as PCS');
assert.equal(detected.rows[0].unitNeedsReview,true);
assert.equal(detected.rows[1].unit,'pcs');
const missing={...full,words:[...header,...lines.slice(2),...shipped.slice(1),...units.slice(1)].map(makeWord)};
assert.equal(spatial.shippedFirstOcr(missing,products).rows.length,9);
const recovered=spatial.chooseShippedFirstScan([{name:'whole-page',data:missing},{name:'independent-columns',data:full}],products);
assert.equal(recovered.parsed.rows.length,10);
assert.deepEqual(recovered.parsed.rows.map(r=>r.qty),quantities);
const damaged={...full,words:[['Kem',44,299,25,29,43],...header.slice(1),...lines,...shipped,...units].map(makeWord)};
assert.equal(spatial.shippedFirstOcr(damaged,products).rows.length,10);
const conflicting={...missing,words:[...header,...lines.slice(2),['111',...shipped[1].slice(1)],...shipped.slice(2),...units.slice(1)].map(makeWord)};
const disputed=spatial.chooseShippedFirstScan([{name:'missing-first',data:conflicting},{name:'columns',data:full}],products);
assert.equal(disputed.parsed.rows[0].qty,110);
assert.equal(disputed.parsed.rows[1].qty,null);
assert.equal(disputed.parsed.rows[1].quantityNeedsReview,true);
const noNumbers={...full,words:[...header,...lines,...units].map(makeWord)};
assert.equal(spatial.shippedFirstOcr(noNumbers,products).rows.length,10);
assert.ok(spatial.shippedFirstOcr(noNumbers,products).rows.every(r=>r.qty===null));
console.log('PASS actual local OCR line/cell evidence: 10 items / 7,279 PCS, first-row recovery, damaged header, ambiguity and shorter-scan alignment');
