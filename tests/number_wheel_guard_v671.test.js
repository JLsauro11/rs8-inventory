'use strict';
/** Regression coverage: quantity inputs must not change on mouse-wheel scroll. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(root, 'assets/number_wheel_guard_v671.js'), 'utf8');
const layout = fs.readFileSync(path.join(root, 'app/layout.php'), 'utf8');
assert.match(layout, /assets\/number_wheel_guard_v671\.js\?v=6\.71/,
  'The guard must be included in every normal application page.');

function load(pageName) {
  const listeners = [];
  const doc = {
    activeElement: null,
    querySelector(selector) {
      assert.equal(selector, 'main[data-rs8-page]');
      return pageName ? { dataset: { rs8Page: pageName } } : null;
    },
    addEventListener(type, fn, options) { listeners.push({ type, fn, options }); },
  };
  vm.runInNewContext(source, { document: doc });
  return { doc, listeners };
}

for (const pageName of ['receivings', 'receiving', 'releasings', 'releasing']) {
  const { doc, listeners } = load(pageName);
  assert.equal(listeners.length, 1, `${pageName}: one delegated handler`);
  assert.equal(listeners[0].type, 'wheel');
  assert.equal(listeners[0].options.capture, true, `${pageName}: blur during event capture`);
  assert.equal(listeners[0].options.passive, true, `${pageName}: do not interrupt native scrolling`);

  let blurCount = 0;
  // Simulate a dynamically inserted number input inside a relocated SweetAlert.
  const quantity = {
    tagName: 'INPUT', type: 'number', value: '12',
    blur() { blurCount++; doc.activeElement = null; },
  };
  doc.activeElement = quantity;
  listeners[0].fn({ target: { tagName: 'DIV' } });
  assert.equal(quantity.value, '12', `${pageName}: quantity unchanged`);
  assert.equal(blurCount, 1, `${pageName}: wheel unfocuses the number input`);

  doc.activeElement = { tagName: 'INPUT', type: 'text', blur() { throw Error('Not a number'); } };
  listeners[0].fn({});
  doc.activeElement = null;
  listeners[0].fn({});
  assert.equal(blurCount, 1, `${pageName}: other inputs unaffected`);
}
for (const page of [null, 'inventory', 'products', 'adjustments']) {
  assert.equal(load(page).listeners.length, 0, `${page}: no Receiving/Releasing-only behavior`);
}
console.log('PASS: v6.71 keeps Receiving and Releasing quantity stable during mouse-wheel scroll.');
