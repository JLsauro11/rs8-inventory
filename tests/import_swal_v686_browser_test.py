from pathlib import Path
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parent
asset=root.parent/'assets'
with sync_playwright() as play:
    browser=play.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1100,'height':900})
    page.set_content((root/'warehouse_validation_v685.browser.html').read_text())
    page.evaluate('''() => {let d=document.querySelector('dialog');d.removeAttribute('open');d.showModal();}''')
    page.add_style_tag(content='\n'.join((asset/name).read_text() for name in ['entry_feedback_v643.css','product_import_review_v680.css','product_import_keep_open_v684.css']))
    page.evaluate('''() => {
      window.__commits=[];window.__previewCount=0;
      const issue={row:536,name:'Allen Button 6 x 10',kind:'same_workbook',source:'Excel row 2',other:'Allen Button 6 x 10',distinct_allowed:false,
        values:{good:1069,for_packaging:0,damaged:0,beginning:1069,category:'parts'},other_values:{good:1069,for_packaging:0,damaged:0,beginning:1069,category:'parts'}};
      window.fetch=async (url,opts)=>{
        const location=opts.body.get('location_id');
        if(String(url).includes('product_import_review.php')) {
          window.__previewCount++;
          if(!location) return new Response(JSON.stringify({ok:false,message:'Please select a warehouse before continuing.',field:'location_id'}),{status:422,headers:{'content-type':'application/json'}});
          return new Response(JSON.stringify({ok:true,signature:'sig',expires:Math.ceil(Date.now()/1000)+500,rows:536,issues:[issue]}),{status:200,headers:{'content-type':'application/json'}});
        }
        if(String(url).includes('index.php')) {
          const proposed=opts.body.get('review_names[536]');
          window.__commits.push({location,name:proposed});
          if(proposed==='Allen Button 6 x 10 New') return new Response(JSON.stringify({ok:false,row:536,message:'Row 536: this name is still too similar to an existing product.'}),{status:422,headers:{'content-type':'application/json'}});
          return new Response(JSON.stringify({ok:true,redirect:'index.php?page=products&imported=123'}),{status:200,headers:{'content-type':'application/json'}});
        }
        throw Error('Unknown request');
      };
    }''')
    page.add_script_tag(content=(asset/'entry_feedback_v643.js').read_text())
    page.add_script_tag(content=(asset/'product_import_alert_v686.js').read_text())
    keep=(asset/'product_import_keep_open_v684.js').read_text().replace('window.location.assign(destination);','window.__redirected=destination;')
    page.add_script_tag(content=keep)
    page.add_script_tag(content=(asset/'product_import_review_v680.js').read_text())
    sample=Path('/mnt/data/RS8_Inventory_8_Column_Upload_Template_v6_79.xlsx')
    page.locator('input[type=file]').set_input_files(str(sample))
    page.locator('[data-import-submit]').click()
    page.locator('.rs8-feedback-dialog').wait_for(state='visible')
    assert 'Please select a warehouse before continuing.' in page.locator('.rs8-feedback-dialog').inner_text()
    assert page.locator('dialog#test-dialog').evaluate('(el)=>el.open')
    assert page.locator('input[type=file]').evaluate('(el)=>el.files[0].name')==sample.name
    assert page.locator('[data-import-warehouse-error]').is_hidden()
    assert page.locator('[data-rs8-review-message]').is_hidden()
    assert page.locator('[name=location_id]').get_attribute('aria-invalid')=='true'
    page.locator('.rs8-feedback-primary').click()
    assert page.locator('.rs8-feedback-dialog').count()==0
    assert page.locator('[name=location_id]').evaluate('(el)=>document.activeElement === el')
    print('PASS: blank warehouse gives SweetAlert-style popup, keeps native modal open and XLSX selected, no duplicate inline error')
    page.locator('[name=location_id]').select_option('3')
    page.locator('[data-import-submit]').click()
    page.locator('[data-review-row="536"]').wait_for(state='visible')
    page.locator('[data-review-row="536"] input[value="rename"]').check()
    # Empty proposed name goes through the native invalid handler.
    page.locator('[data-import-submit]').click()
    page.locator('.rs8-feedback-dialog').wait_for(state='visible')
    assert 'unique Item Description' in page.locator('.rs8-feedback-dialog').inner_text()
    assert page.locator('dialog#test-dialog').evaluate('(el)=>el.open')
    page.locator('.rs8-feedback-primary').click()
    name=page.locator('[name="review_names[536]"]')
    name.fill('Allen Button 6 x 10 New')
    page.locator('[data-import-submit]').click()
    page.locator('.rs8-feedback-dialog').wait_for(state='visible')
    assert 'still too similar' in page.locator('.rs8-feedback-dialog').inner_text()
    assert page.locator('input[type=file]').evaluate('(el)=>el.files[0].name')==sample.name
    assert page.locator('[data-rs8-review-message]').is_hidden()
    assert page.locator('[data-review-row="536"] input[value="rename"]').is_checked()
    page.locator('.rs8-feedback-primary').click()
    name.fill('Allen Button 6 x 10 Titanium')
    page.locator('[data-import-submit]').click()
    page.wait_for_function('window.__redirected === "index.php?page=products&imported=123"')
    assert page.evaluate('window.__commits')==[{'location':'3','name':'Allen Button 6 x 10 New'},{'location':'3','name':'Allen Button 6 x 10 Titanium'}]
    print('PASS: required rename and server rejection show popup, preserve review choices and file; correction confirms without re-upload')
    browser.close()
