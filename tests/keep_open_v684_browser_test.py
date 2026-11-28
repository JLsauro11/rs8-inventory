from pathlib import Path
from playwright.sync_api import sync_playwright
root = Path(__file__).resolve().parent
with sync_playwright() as play:
  browser=play.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox','--allow-file-access-from-files'])
  page=browser.new_page(viewport={'width':1200,'height':900},accept_downloads=True)
  mock_script = '''
  window.__commits=[];
  const issue={row:536,name:'Allen Button 6 x 10',kind:'same_workbook',source:'Excel row 2',other:'Allen Button 6 x 10',distinct_allowed:false,
    values:{good:1069,for_packaging:0,damaged:0,beginning:1069,category:'parts'},other_values:{good:1069,for_packaging:0,damaged:0,beginning:1069,category:'parts'}};
  window.fetch=async (url, options) => {
    if(String(url).includes('product_import_review.php')) return new Response(JSON.stringify({ok:true,signature:'abc123',expires:Math.round(Date.now()/1000)+500,issues:[issue],rows:535}),{status:200,headers:{'Content-Type':'application/json'}});
    if(String(url).includes('index.php')) {
      const data=options.body;
      const proposed=data.get('review_names[536]') || '';
      window.__commits.push({proposed,action:data.get('action'),file:data.get('inventory_file').name,chosen:data.get('review_decisions[536]'),headers:options.headers});
      if(proposed==='Allen Button 6 x 10 Original') return new Response(JSON.stringify({ok:false,message:'Row 536: proposed name "Allen Button 6 x 10 Original" is too similar to Excel row 2 ("Allen Button 6 x 10"). Enter a more specific size, model, or variant.',row:536}),{status:422,headers:{'Content-Type':'application/json; charset=utf-8'}});
      return new Response(JSON.stringify({ok:true,redirect:'index.php?page=products&imported=923'}),{status:200,headers:{'Content-Type':'application/json; charset=utf-8'}});
    }
    throw Error('Unexpected fetch ' + url);
  };
  '''
  markup=(root/'keep_open_v684.browser.html').read_text()
  import re
  markup=re.sub(r'<script[^>]*src="[^"]+"[^>]*></script>','',markup)
  markup=re.sub(r'<link[^>]+>', '',markup)
  page.set_content(markup)
  page.evaluate("(()=>{" + mock_script + ";return true;})()")
  page.evaluate('document.querySelector("form").action="https://example.test/index.php"')
  keep_script=(root.parent/'assets/product_import_keep_open_v684.js').read_text()
  assert 'window.location.assign(destination);' in keep_script
  # Only stub the final navigation in the test harness; all validation and
  # asynchronous requests use the exact production code.
  keep_script=keep_script.replace('window.location.assign(destination);','window.__redirected=destination;')
  page.add_script_tag(content=keep_script)
  page.add_script_tag(content=(root.parent/'assets/product_import_review_v680.js').read_text())

  # Real file selected, not just a fake field value.
  sample=Path('/mnt/data/RS8_Inventory_8_Column_Upload_Template_v6_79.xlsx')
  page.locator('input[type=file]').set_input_files(str(sample))
  page.locator('[data-import-submit]').click()
  page.locator('[data-review-row="536"] input[value="rename"]').check()
  field=page.locator('[name="review_names[536]"]')
  field.fill('Allen Button 6 x 10')
  page.locator('[data-import-submit]').click()
  page.locator('.rs8-review-inline-error').wait_for()
  assert page.evaluate('window.__commits.length')==0, 'unchanged description must fail inline before POST'
  assert page.locator('#review-dialog').evaluate('(el)=>el.open'), 'modal must stay open'
  assert page.locator('input[type=file]').evaluate('(el)=>el.files[0].name')==sample.name, 'selected Excel must persist'
  assert page.locator('[name="review_decisions[536]"]:checked').input_value()=='rename'
  print('PASS: exact original name highlighted inside open modal without losing file')
  field.fill('Allen Button 6 x 10 Original')
  page.locator('[data-import-submit]').click()
  page.wait_for_function('window.__commits.length === 1')
  page.locator('.rs8-review-inline-error').wait_for()
  assert 'too similar' in page.locator('.rs8-review-inline-error').inner_text()
  assert page.locator('#review-dialog').evaluate('(el)=>el.open')
  assert page.locator('input[type=file]').evaluate('(el)=>el.files[0].name')==sample.name
  assert not page.locator('[data-import-submit]').is_disabled()
  assert page.locator('[data-import-submit]').inner_text()=='Confirm Reviewed Import'
  print('PASS: server 422 error stays inline with all choices, no reload or stuck spinner')
  field.fill('Allen Button 6 x 10 - Stainless Steel')
  assert page.locator('.rs8-review-inline-error').count()==0, 'typing clears outdated row error'
  page.locator('[data-import-submit]').click()
  page.wait_for_function('window.__commits.length === 2')
  page.wait_for_function('window.__redirected === "index.php?page=products&imported=923"')
  print('PASS: corrected unique name confirmed and navigates only after positive server ACK')
  browser.close()

