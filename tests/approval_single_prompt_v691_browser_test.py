from pathlib import Path
from playwright.sync_api import sync_playwright
import json,re
root=Path(__file__).resolve().parent
html=(root/'approval_single_prompt_v691.browser.html').read_text()
html=re.sub(r'<script src="\.\./assets/[^"]+"></script>','',html)
html=html.replace("window.addEventListener('load',async()=>{","window.__runApprovalRegression=async()=>{")
html=html.replace('});\n</script>\n</body></html>', '};\n</script>\n</body></html>')
with sync_playwright() as p:
    browser=p.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page()
    errors=[]
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.set_content(html)
    for name in ['app.js','entry_feedback_v643.js','prechecked_v659.js']:
        page.add_script_tag(content=(root.parent/'assets'/name).read_text())
    page.evaluate('document.dispatchEvent(new Event("DOMContentLoaded"))')
    page.evaluate('window.__runApprovalRegression()')
    page.wait_for_function("document.querySelector('#results')?.dataset.status !== undefined",timeout=5000)
    data=json.loads(page.locator('#results').inner_text())
    assert data['passed'],data
    assert not errors,errors
    assert [(r['form'],r['confirmCount'],r['postCount']) for r in data['results']]==[
      ('receiving',1,1),('releasing',1,1),('backcompat',1,1),('legacy',1,1)],data
    assert data['rejected']=={'confirmCount':1,'postCount':0},data
    print('PASS: Browser confirms exactly one final approval for Receiving, Releasing, prechecked backward compatibility, legacy Releasing; cancel does not post.')
    browser.close()
