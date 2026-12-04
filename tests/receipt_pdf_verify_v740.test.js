'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
async function run(read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8')){
 const w={};
 for(const p of ['assets/receipt_reference_v617.js','assets/receipt_parser_v617.js','assets/receipt_invoice_v657.js','assets/receipt_spatial_v618.js','assets/receipt_count_v619.js','assets/receipt_pdf_verify_v740.js'])Function('window',read(p))(w);
 const verify=w.RS8ReceiptPdfVerify.compare,spatial=w.RS8ReceiptSpatial;
 // Synthetic names and reference with the reported layout's actual relative
 // baseline geometry; the header-only continuation must pass raster checks.
 const ref='IF123456',names=Array.from({length:10},(_,i)=>'Example Spring Model '+(i+1)),qty=[110,110,1190,550,550,1656,1430,1430,220,33],products=names.map((name,i)=>({name,id:i+1}));
 const common=[['Packing Slip',376.11,69.6,156.91,28],[ref,376.11,101.8,68.53,16],['Example Company',40.8,118.65,80,9],['TO-RS8-123456',376.11,118.65,64,9],['11/12/2026',376.11,134.1,48,9],['Example address',40.8,134.1,80,9]];
 const spans=[...common,['1 of 2',36,742.4,21,8],['Ship From',40.8,196.2,40,8],['Ship To',310.8,196.2,29,8],['Item',40.8,270.1,19,8],['Shipped',474.32,270.1,32,8],['Units',516,270.1,21,8]];
 for(let i=0;i<names.length;i++){const y=290.15+i*28.95,q=qty[i].toLocaleString('en-US');spans.push([names[i],40.8,y+2.25,154,9],[names[i],40.8,y+13.5,147,9],[q,506.3-q.length*5,y,q.length*5,9],['pc',516,y,10,9]);}
 function page(s){
   const cells=s.map(([text,x0,y,width,h])=>({text,x0,x1:x0+width,y,h}));
   const words=cells.flatMap(c=>[...c.text.matchAll(/\S+/g)].map(m=>({text:m[0],confidence:100,bbox:{x0:c.x0+(c.x1-c.x0)*m.index/c.text.length,x1:c.x0+(c.x1-c.x0)*(m.index+m[0].length)/c.text.length,y0:c.y-c.h/2,y1:c.y+c.h/2}})));
   const lines=new Map();for(const c of cells){const y=Math.round(c.y/4)*4;if(!lines.has(y))lines.set(y,[]);lines.get(y).push(c);}
   return {text:[...lines].sort((a,b)=>a[0]-b[0]).map(([,v])=>v.sort((a,b)=>a.x0-b.x0).map(c=>c.text).join(' ')).join('\n'),cells,words,digital:true,width:612,height:792};
 }
 const pages=[page(spans),page([...common,['2 of 2',36,742.4,21,8]])];
 const candidate=spatial.packingHeaderOnlyCandidates(pages)[0];assert.equal(candidate.index,1);
 const pixels=new Uint8ClampedArray(612*792*4).fill(255);
 pages[1].headerOnlyVerified=spatial.packingHeaderOnlyRaster(pixels,pixels,612,792,candidate);
 const result={type:'packing_slip',reference:ref,page_count:2,row_count:10,page_counts:[10,0],rows:names.map((name,i)=>({name,qty:qty[i],unit:'pcs',factor:1,page:1})),count_mismatches:[{page:1,declared:9,extracted:10}]};
 assert.deepEqual(verify(pages,result,products),{pageCounts:[10,0],total:10,matches:true});
 assert.equal(result.rows.reduce((sum,row)=>sum+row.qty,0),7279);
 const wrong=(fn)=>({...result,rows:result.rows.map((row,i)=>i===0?fn(row):row)});
 for(const v of [wrong(r=>({...r,qty:111})),wrong(r=>({...r,name:names[1]})),wrong(r=>({...r,unit:'box',factor:1})),wrong(r=>({...r,name:names[1],qty:110})),wrong(r=>({...r,qty:null}))])
   assert.equal(verify(pages,v,products).matches,false);
 const missing={...result,row_count:9,page_counts:[9,0],rows:result.rows.slice(1)};
 assert.deepEqual(verify(pages,missing,products),{pageCounts:[10,0],total:10,matches:false});
 assert.equal(verify(pages,{...result,reference:'IF654321'},products),null);
 assert.equal(verify([pages[0],{...pages[1],digital:false}],result,products),null);
 assert.equal(verify([pages[0],{...pages[1],headerOnlyVerified:false}],result,products),null);
 assert.equal(verify([pages[0],{...pages[1],text:pages[1].text.replace('2 of 2','1 of 2')}],result,products),null);
 assert.equal(verify(pages,{...result,page_counts:[9,1]},products),null);
 const unexpected=pixels.slice();unexpected[(400*612+300)*4]=0;
 assert.equal(spatial.packingHeaderOnlyRaster(pixels,unexpected,612,792,candidate),false);
 // Invoice: independent Quantity column, no use of prices or line totals.
 const invoiceRef='INV-RS8-123456',invoiceNames=['Example Alpha Part','Example Beta Part'],invoiceProducts=invoiceNames.map((name,i)=>({name,id:i+1}));
 const inv=page([['Sales Invoice',370,70,130,20],[invoiceRef,370,102,115,12],['Quantity',41,270,36,9],['Item',110,270,20,9],['Options',365,270,30,9],['Amount',520,270,34,9],['5',53,291,5,9],[invoiceNames[0],110,293,105,9],['PHP 125.00',520,291,50,9],['8',53,320,5,9],[invoiceNames[1],110,322,105,9],['PHP 200.00',520,320,50,9],['Subtotal',410,363,36,9],['PHP 325.00',520,363,50,9],['1 of 1',36,742,21,8]]);
 const ir={type:'invoice',reference:invoiceRef,page_count:1,row_count:2,page_counts:[2],rows:invoiceNames.map((name,i)=>({name,qty:[5,8][i],page:1,unit:''})),count_mismatches:[{page:1,declared:1,extracted:2}]};
 assert.deepEqual(verify([inv],ir,invoiceProducts),{pageCounts:[2],total:2,matches:true});
 const wrongInv={...ir,rows:ir.rows.map((r,i)=>i===0?{...r,qty:125}:r)};
 assert.equal(verify([inv],wrongInv,invoiceProducts).matches,false);
 return 'PASS independent digital packing/invoice row verification, zero-page validation, exact matching and mismatch guards';
}
module.exports=run;
if(require.main===module)run().then(console.log).catch(e=>{console.error(e);process.exitCode=1});
