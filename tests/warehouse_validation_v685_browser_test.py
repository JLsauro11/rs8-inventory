from pathlib import Path
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parent
with sync_playwright() as play:
    browser=play.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':950,'height':900})
    page.set_content((root/'warehouse_validation_v685.browser.html').read_text())
    page.evaluate("() => {let d=document.querySelector('dialog');d.removeAttribute('open');d.showModal();}")
    page.add_style_tag(content=(root.parent/'assets/entry_feedback_v643.css').read_text()+'\n'+(root.parent/'assets/product_import_review_v680.css').read_text()+'\n'+(root.parent/'assets/product_import_keep_open_v684.css').read_text())
    page.evaluate('''() => {
        window.__previews=[];
        window.__commits=[];
        const issue={row:536,name:'Allen Button 6 x 10',kind:'same_workbook',source:'Excel row 2',other:'Allen Button 6 x 10',distinct_allowed:false,
          values:{good:1069,for_packaging:0,damaged:0,beginning:1069,category:'parts'},other_values:{good:1069,for_packaging:0,damaged:0,beginning:1069,category:'parts'}};
        window.fetch=async (url,opts) => {
          const location=opts.body.get('location_id');
          if(String(url).includes('product_import_review.php')) {
            window.__previews.push(location);
            if(!location && !window.__packagingOnly)
              return new Response(JSON.stringify({ok:false,message:'Please select a warehouse before continuing.',field:'location_id'}),{status:422,headers:{'content-type':'application/json'}});
            return new Response(JSON.stringify({ok:true,signature:'sig',expires:Math.ceil(Date.now()/1000)+500,rows:536,issues:window.__packagingOnly?[]:[issue]}),{status:200,headers:{'content-type':'application/json'}});
          }
          if(String(url).includes('index.php')) {
            window.__commits.push(location);
            return new Response(JSON.stringify({ok:true,redirect:'index.php?page=products&imported=123'}),{status:200,headers:{'content-type':'application/json'}});
          }
          throw Error('Unknown request '+url);
        };
    }''')
    page.add_script_tag(content=(root.parent/'assets/entry_feedback_v643.js').read_text())
    page.add_script_tag(content=(root.parent/'assets/product_import_alert_v686.js').read_text())
    js=(root.parent/'assets/product_import_keep_open_v684.js').read_text().replace('window.location.assign(destination);','window.__redirected=destination;')
    page.add_script_tag(content=js)
    page.add_script_tag(content=(root.parent/'assets/product_import_review_v680.js').read_text())
    sample=Path('/mnt/data/RS8_Inventory_8_Column_Upload_Template_v6_79.xlsx')
    page.locator('input[type=file]').set_input_files(str(sample))
    page.locator('[data-import-submit]').click()
    page.locator('.rs8-feedback-dialog').wait_for(state='visible')
    assert 'Please select a warehouse' in page.locator('.rs8-feedback-dialog').inner_text()
    assert page.locator('[data-import-warehouse-error]').is_hidden()
    assert page.locator('[name=location_id]').get_attribute('aria-invalid') == 'true'
    assert page.locator('dialog#test-dialog').evaluate('(el)=>el.open')
    assert page.locator('input[type=file]').evaluate('(el)=>el.files[0].name')==sample.name
    assert page.locator('[data-import-submit]').is_enabled()
    assert not page.locator('[data-rs8-review-panel]').is_visible()
    print('PASS: missing stock warehouse shows SweetAlert-style message without losing Excel or closing the dialog')
    page.locator('.rs8-feedback-primary').click()
    page.locator('[name=location_id]').select_option('3')
    assert page.locator('[data-import-warehouse-error]').is_hidden()
    page.locator('[data-import-submit]').click()
    page.locator('[data-review-row="536"]').wait_for(state='visible')
    assert page.locator('[data-import-warehouse-error]').is_hidden()
    assert page.evaluate('window.__previews')==['','3']
    print('PASS: selecting authorized warehouse clears error highlight and continues duplicate review')
    # New packaging-only file with no physical stock can be previewed without warehouse.
    page.locator('[name=location_id]').select_option('')
    page.evaluate('window.__packagingOnly=true')
    page.locator('[data-import-submit]').click()
    page.wait_for_function('window.__redirected === "index.php?page=products&imported=123"')
    assert page.evaluate('window.__commits')==['']
    assert page.locator('[data-import-warehouse-error]').is_hidden()
    print('PASS: metadata-only Excel preview and post keep warehouse optional')
    # Assert the stock badges on a separate static page (no pending import navigation).
    badge_page=browser.new_page()
    badge_page.set_content('<html><body></body></html>')
    import re
    css=(root.parent/'assets/app.css').read_text()
    pill_rules=''.join(re.findall(r'\.pill(?:\.[a-z]+)?\{[^}]+\}',css))
    assert all('.pill.'+name+'{' in pill_rules for name in ['success','warning','danger','neutral'])
    badge_page.add_style_tag(content=pill_rules)
    badge_page.evaluate('''() => {
      const row=document.createElement('div');row.id='status-colors';
      row.innerHTML='<span class="pill success">Healthy</span><span class="pill warning">Low Stock</span><span class="pill danger">Out Of Stock</span><span class="pill neutral">Inactive</span>';
      document.body.append(row);
    }''')
    colors=badge_page.locator('#status-colors span').evaluate_all('(xs)=>xs.map(x=>getComputedStyle(x).backgroundColor)')
    assert colors==['rgb(229, 247, 238)','rgb(255, 243, 222)','rgb(252, 232, 235)','rgb(234, 240, 246)'],colors
    print('PASS: four inventory status styles render distinct green/yellow/red/gray backgrounds')
    browser.close()
