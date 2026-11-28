'use strict';
/* Regression: universal photo quality gate, independent of receipt family. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const root=path.resolve(__dirname,'..');
const context={window:{},Uint8Array,Uint32Array,Float64Array};
vm.runInNewContext(fs.readFileSync(path.join(root,'assets/receipt_image_quality_v620.js'),'utf8'),context);
const checker=context.window.RS8ReceiptImageQuality;
function image(w,h,draw){
  const data=new Uint8ClampedArray(w*h*4);data.fill(255);
  if(draw)draw(data,(x,y,value)=>{
    if(x<0||x>=w||y<0||y>=h)return;
    const i=(y*w+x)*4;data[i]=data[i+1]=data[i+2]=value;data[i+3]=255;
  });
  return {width:w,height:h,data};
}
function test(img){return checker.evaluate(checker.measurePixels(img),img.width,img.height);}
// True blank / unreadable uploads still cannot start a scan.
assert.equal(test(image(900,1400)).level,'reject');
assert.equal(test(image(900,1400,(data,set)=>{
  for(let y=0;y<1400;y++)for(let x=0;x<900;x++)set(x,y,12);
})).level,'reject');
assert.equal(test(image(160,180,(data,set)=>{for(let y=10;y<40;y++)for(let x=10;x<120;x++)set(x,y,0);})).level,'reject');
// Sparse one-product Packing Slip: only a header, one row, signature and barcode.
const sparse=image(800,1400,(data,set)=>{
  for(let y=125;y<220;y+=14)for(let x=80;x<640;x+=16)for(let k=0;k<7;k++)set(x+k,y,35);
  for(let y=385;y<430;y+=14)for(let x=90;x<620;x+=12)for(let k=0;k<6;k++)set(x+k,y,55);
  for(let x=90;x<210;x+=5)for(let y=1310;y<1360;y++)set(x,y,0);
});
const sparseResult=test(sparse);
assert.notEqual(sparseResult.level,'reject','A large white page with one printed item must reach OCR');
assert.ok(sparseResult.metrics.contentTiles>0,'Content-aware tile inspection must detect print regions');
// Invoice: many smaller rows, shaded table bands, footer barcode.
const invoice=image(700,900,(data,set)=>{
  for(let y=170;y<740;y+=52){
    for(let x=24;x<674;x++)if(y<470)set(x,y,224);
    for(let x=58;x<600;x+=13)for(let k=0;k<8;k++)set(x+k,y+12,35);
  }
  for(let x=30;x<200;x+=5)for(let y=850;y<882;y++)set(x,y,0);
});
assert.notEqual(test(invoice).level,'reject','Invoice with visible item rows must reach OCR');
// A faint or softened (but structured) image goes to OCR review, never a
// preflight false rejection. The independent template/ref/rows still gate save.
const faint=image(900,1400,(data,set)=>{
  for(let y=170;y<490;y+=14)for(let x=50;x<750;x+=13)for(let k=0;k<7;k++)set(x+k,y,237);
});
assert.notEqual(test(faint).level,'reject','Faint text needs OCR/manual verification, not an early rejection');
const scanner=fs.readFileSync(path.join(root,'assets/receipt_v611.js'),'utf8');
const layout=fs.readFileSync(path.join(root,'app/layout.php'),'utf8');
const templates=fs.readFileSync(path.join(root,'assets/receipt_templates_v635.js'),'utf8');
assert.match(scanner,/imageQuality\.inspectImage\(selected\)/,'Upload route must still use preflight');
assert.match(scanner,/template\?\.allowed/,'Official document template check must remain mandatory');
assert.match(scanner,/RS8ReceiptImageQuality/,'Shared gate must still apply to both document types');
assert.match(layout,/receipt_image_quality_v620\.js\?v=6\.87/,'New script must bypass old browser cache');
assert.match(templates,/INV-RDSPD-/,'RDSPD Invoice family must remain');
assert.match(templates,/packingHeading/,'Packing Slip family must remain');
console.log('PASS: universal sparse Packing Slip / Invoice upload gate; blank, dark, tiny uploads blocked; OCR/template protections retained.');
