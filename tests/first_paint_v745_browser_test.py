"""Slow-load regression for shared modal/page rendering using the actual app assets.
Run: python tests/first_paint_v745_browser_test.py (Chromium + Playwright required).
This is an isolated browser fixture, not a live database or Hostinger test.
"""
from pathlib import Path
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from threading import Event, Thread
from playwright.sync_api import sync_playwright
import re
import shutil

root = Path(__file__).resolve().parent.parent
layout = (root / 'app/layout.php').read_text()
boot = re.search(r'<!-- RS8_FIRST_PAINT_BEGIN -->(.*?)<!-- RS8_FIRST_PAINT_END -->', layout, re.S).group(1)
core = (root / 'assets/app.js').read_text()
paging = (root / 'assets/table_paging_v672.js').read_text()
css = '\n'.join(line for line in (root / 'assets/app.css').read_text().splitlines() if not line.lstrip().startswith('@import'))
css += '\n.rs8-page-hidden{display:none!important}'
actions = ['product_save','receiving_create','outbound_create','return_create','audit_create','adjustment_create','transfer_create','user_create','bin_create','account_profile']
forms = ''.join(
    f'<section class="card" id="card-{action}"><h3>{action}</h3><form data-modal-form data-modal-action="{action}" data-modal-title="{action}" class="stack-form"><input name="id" type="hidden" value="0"><label>Test field<input name="name"></label><button type="submit" class="btn primary">Open {action}</button></form></section>'
    for action in actions
)
rows = ''.join(f'<tr><td>Item {i}</td><td>1</td></tr>' for i in range(60))
html = ('<!doctype html><html><head><meta charset="utf-8">'+boot+'<style>'+css+'</style></head><body>'
        '<div class="app-shell"><aside id="sidebar" class="sidebar"><a class="nav-link" href="/">Overview</a></aside>'
        '<div class="content-shell"><header class="topbar">RS8 Inventory</header><main class="main-content">'
        '<div class="page-header"><h1>Inventory module</h1></div>'
        '<div class="rs8-ui-status" role="status" aria-live="polite">Interactive controls could not initialize. Reload this page before creating or editing records.</div>'
        + forms + '<section class="card"><form data-modal-form data-rs8-approval-form="receiving" id="approval"><button type="submit">Approval</button></form></section>'
        '<section class="card" id="list"><div class="table-wrap"><table id="products"><thead><tr><th>Item</th><th>Qty</th></tr></thead><tbody>'
        + rows + '</tbody></table></div></section></main></div></div>'
        '<script src="/core.js" defer></script><script src="/paging.js" defer></script></body></html>')
release = Event()
failure = Event()

class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path == '/core.js':
            release.wait(20)
            if failure.is_set():
                self.send_error(404)
                return
            body, mime = core, 'text/javascript'
        elif self.path == '/paging.js':
            body, mime = paging, 'text/javascript'
        else:
            body, mime = html, 'text/html'
        self.send_response(200)
        self.send_header('Content-Type', mime+'; charset=utf-8')
        self.send_header('Cache-Control','no-store')
        self.end_headers()
        self.wfile.write(body.encode())
    def log_message(self,*args):
        pass

server = ThreadingHTTPServer(('127.0.0.1',0),Handler)
Thread(target=server.serve_forever,daemon=True).start()
url = f'http://127.0.0.1:{server.server_port}/'
try:
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True,executable_path=shutil.which('chromium') or None,args=['--no-sandbox'])
        page = browser.new_page(viewport={'width':1649,'height':928})
        errors = []
        page.on('pageerror',lambda error: errors.append(str(error)))
        page.goto(url,wait_until='commit')
        page.locator('#list').wait_for(state='visible')
        assert not page.locator('.rs8-ui-status').is_visible()
        assert page.locator('#sidebar').is_visible()
        assert page.locator('.page-header h1').is_visible()
        for action in actions:
            assert page.locator(f'form[data-modal-action="{action}"]').evaluate("(el)=>getComputedStyle(el).display") == 'none', action
        assert page.locator('#list').is_visible(), 'The table must paint before the core script finishes'
        release.set()
        page.wait_for_function("document.documentElement.dataset.rs8CoreReady === '1'")
        assert not page.locator('.rs8-ui-status').is_visible()
        assert page.locator('#list').is_visible()
        assert page.locator('#products tbody tr:visible').count()==50
        assert page.locator('#approval').is_visible()
        for action in actions:
            trigger=page.locator(f'[data-for-modal-action="{action}"]')
            assert trigger.is_visible(), action
            trigger.click()
            dialog=page.locator('dialog.rs8-fallback-dialog[open]')
            assert dialog.is_visible()
            assert dialog.locator(f'form[data-modal-action="{action}"]').is_visible()
            dialog.get_by_role('button',name='Close',exact=True).click()
            assert not page.locator(f'form[data-modal-action="{action}"]').is_visible()
        assert not errors, errors

        # Mobile uses the same critical guard and core modal initialization.
        page.set_viewport_size({'width':390,'height':844})
        release.clear()
        page.goto(url,wait_until='commit')
        page.locator('#list').wait_for(state='visible')
        assert not page.locator('.rs8-ui-status').is_visible()
        assert not page.locator('form[data-modal-action="product_save"]').is_visible()
        release.set()
        page.wait_for_function("document.documentElement.dataset.rs8CoreReady === '1'")
        assert page.locator('[data-for-modal-action="product_save"]').is_visible()
        assert not page.locator('.rs8-ui-status').is_visible()
        page.close()

        # A missing core script is not allowed to expose raw forms or trap
        # the readable module behind a loading state.
        failure.set()
        failed=browser.new_page()
        failed.goto(url,wait_until='domcontentloaded')
        failed.wait_for_function("document.documentElement.classList.contains('rs8-ui-failed')")
        assert failed.locator('#list').is_visible()
        assert not failed.locator('form[data-modal-action="product_save"]').is_visible()
        assert 'Reload this page' in failed.locator('.rs8-ui-status').inner_text()
        failed.close()

        # JavaScript-disabled clients preserve the existing server-rendered
        # fallback; the head script never adds the boot class in this case.
        nojs=browser.new_context(java_script_enabled=False)
        plain=nojs.new_page()
        plain.goto(url)
        assert plain.locator('form[data-modal-action="product_save"]').is_visible()
        assert not plain.locator('.rs8-ui-status').is_visible()
        nojs.close()
        browser.close()
    print('PASS: slow first paint, all shared modal types, pagination, mobile, missing-script and no-JS fallback.')
finally:
    release.set()
    server.shutdown()
    server.server_close()
