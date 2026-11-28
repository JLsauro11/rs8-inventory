"""v6.97 active highlight regression: Transfer modal open/close is one active step.
Uses the packaged HTML fixture with no database, API, or stock actions.
"""
from pathlib import Path
import ast
from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parent.parent
source = ast.parse((root/'tests/stock_resolution_v696_browser_test.py').read_text())
html = next(n.value.value for n in source.body if isinstance(n,ast.Assign) and
            any(isinstance(t,ast.Name) and t.id=='html' for t in n.targets)
            and isinstance(n.value,ast.Constant))
html=html.replace('</main></body>', '<button id="header-transfer" type="button" data-open-modal-action="transfer_create">Transfer Stock</button></main></body>')
swal_stub = """
window.Swal = {
  fire(cfg) {
    const box=document.createElement('div');
    box.className='rs8-swal-form-popup';
    box.setAttribute('role','dialog');
    box.appendChild(cfg.html);
    const close=document.createElement('button');
    close.type='button'; close.className='test-close'; close.textContent='Close transfer';
    box.appendChild(close);
    document.body.appendChild(box);
    cfg.didOpen?.();
    return new Promise(resolve=>{
      close.addEventListener('click',()=>{
        cfg.willClose?.();
        box.remove();
        resolve({isDismissed:true});
      });
    });
  }
};
"""

with sync_playwright() as p:
  browser=p.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
  for mode in ('fallback','sweetalert'):
    page=browser.new_page(viewport={'width':1280,'height':900})
    errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.set_content(html)
    for name in ['app.css','mobile_v63.css','stock_resolution_v696.css']:
      page.add_style_tag(content='\n'.join(line for line in (root/'assets'/name).read_text().splitlines() if not line.lstrip().startswith('@import')))
    if mode=='sweetalert': page.evaluate(swal_stub)
    for name in ['app.js','mobile_v63.js','stock_resolution_v696.js']:
      page.add_script_tag(content=(root/'assets'/name).read_text())
    page.evaluate('document.dispatchEvent(new Event("DOMContentLoaded"))')
    def assert_active(expected):
      selected=page.locator('[data-rs8-stock-step].is-active')
      assert selected.count()==1,(mode,selected.count())
      assert selected.first.get_attribute('data-rs8-stock-step')==expected,(mode,expected,selected.first.get_attribute('data-rs8-stock-step'))
      assert selected.first.get_attribute('aria-current')=='step'
      assert page.locator('[data-rs8-stock-step]:not(.is-active)[aria-current="step"]').count()==0
    def isopen():
      return page.locator('form[data-modal-action="transfer_create"]').get_attribute('data-rs8-modal-open')=='1'
    def close():
      if mode=='sweetalert':page.locator('.rs8-swal-form-popup .test-close').click()
      else:page.locator('.rs8-fallback-dialog .rs8-fallback-head button').click()
      page.wait_for_function('!document.querySelector("form[data-modal-action=transfer_create]").hasAttribute("data-rs8-modal-open")')
      assert_active('bin')
    assert_active('bin')
    page.locator('[data-rs8-stock-step="transfer"]').click()
    assert isopen()
    assert_active('transfer')
    assert page.locator('[data-rs8-stock-product-card] .rs8-section-body').is_hidden()
    close()
    # A separate launcher above the stock table must sync the same guided action.
    page.locator('#header-transfer').click()
    assert isopen()
    assert_active('transfer')
    close()
    # Other modal event types should not mark Transfer as selected.
    page.evaluate("document.dispatchEvent(new CustomEvent('rs8:modal-open',{detail:{action:'receiving_create'}}))")
    assert_active('bin')
    assert not errors,(mode,errors)
    page.close()
  browser.close()
print('PASS v6.97: only Transfer highlighted while its dialog is open; guide & header launches; SweetAlert and fallback close revert to Stock by Bin; no stock calls.')
