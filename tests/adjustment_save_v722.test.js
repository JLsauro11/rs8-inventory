'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const src=fs.readFileSync(path.join(__dirname,'..','assets','adjustments_v67.js'),'utf8');
const context=vm.createContext({document:{addEventListener(){}}});
vm.runInContext(src,context);
const read=context.rs8ReadAdjustmentResponse;
const response=(status,body,extra={})=>({status,ok:status>=200&&status<300,type:'basic',redirected:false,json:async()=>body,...extra});
(async()=>{
  for(const redirect of ['index.php?page=adjustment&id=42','index.php?page=adjustments&batch_ids=42%2C43']){
    assert.equal((await read(response(200,{ok:true,redirect}))).redirect,redirect);
  }
  for(const [status,message] of [[422,'Product already has an open adjustment.'],[401,'Your session expired.'],[500,'Database error.']]){
    assert.equal((await read(response(status,{ok:false,message}))).message,message);
  }
  await assert.rejects(read(response(0,null,{type:'opaqueredirect'})),/redirected/);
  await assert.rejects(read(response(403,null,{json:async()=>{throw new SyntaxError('HTML');}})),/HTTP 403/);
  await assert.rejects(read(response(500,null,{json:async()=>{throw new SyntaxError('HTML');}})),/HTTP 500/);
  await assert.rejects(read(response(200,{ok:true,redirect:'https://example.com'})),/unexpected/);
  await assert.rejects(read(response(500,{ok:true,redirect:'index.php?page=adjustment&id=42'})),/unexpected/);
  assert.ok(src.includes('new URLSearchParams(payload)'));
  assert.ok(src.includes("payload.set('_rs8_adjustment_ajax','1')"));
  assert.ok(src.includes('withFile?payload:new URLSearchParams(payload)'));
  assert.ok(src.includes("form.getAttribute('action')||'index.php'"));
  assert.ok(!src.includes('fetch(form.action,'));
  console.log('PASS: adjustment response handling, safe redirect, and URL-encoded AJAX marker');
})().catch(error=>{console.error(error);process.exitCode=1;});
