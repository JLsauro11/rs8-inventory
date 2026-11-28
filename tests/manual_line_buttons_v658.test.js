'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const receive = read('pages/receivings.php');
const release = read('pages/releasings.php');
const layout = read('app/layout.php');
const css = read('assets/manual_line_actions_v658.css');
const app = read('assets/app.js');
const receiptWidget = read('app/receipt_v611.php');
const manualButton = /<button(?=[^>]*\bdata-remove-line\b)(?=[^>]*\brs8-manual-remove-line\b)[^>]*>Remove line<\/button>/g;
function manualButtons(markup) {
  return [...markup.matchAll(manualButton)].map(hit => hit[0]);
}
const receivingButtons = manualButtons(receive);
const releasingButtons = manualButtons(release);
assert.equal(receivingButtons.length, 2, 'Receiving must have initial + dynamic manual Remove line controls');
assert.equal(releasingButtons.length, 2, 'Releasing must have initial + dynamic manual Remove line controls');
for (const button of [...receivingButtons, ...releasingButtons]) {
  assert.match(button, /\bclass="[^"]*\bbtn light small-btn\b[^"]*"/, 'Match upload-review button styles');
  assert.match(button, /\btype="button"/, 'Must not submit the form');
  assert.match(button, /\bdata-remove-line\b/, 'Keep click removal delegated event');
  assert.match(button, /aria-label="Remove product line"/, 'Accessible button name');
}
for (const [name, page, templateName] of [
  ['Receiving', receive, 'receiving-line-template'],
  ['Releasing', release, 'outbound-manual-line-template']
]) {
  const marker = `<template id="${templateName}">`;
  assert.equal(page.split(marker).length, 2, `${name} manual line template must exist once`);
  const template = page.split(marker)[1].split('</template>')[0];
  assert.equal(manualButtons(template).length, 1, `${name} newly added line has Remove line`);
  assert.equal(manualButtons(page.slice(0, page.indexOf(marker))).length, 1, `${name} first manual line has Remove line`);
  assert.equal((page.match(/data-add-line=/g) || []).length, 1, `${name} add-line hook preserved`);
}
assert.equal((release.match(/<button type="button" class="line-remove" data-remove-line aria-label="Remove product line">&times;<\/button>/g) || []).length, 1,
  'Releasing upload pick-bin template remains unchanged');
assert.match(app, /const remove = event\.target\.closest\('\[data-remove-line\]'\)/, 'Original remove delegation must stay');
assert.match(app, /querySelectorAll\('\.item-line'\)\.length > 1\) row\.remove\(\)/, 'Last manual row protection is retained');
assert.match(layout, /assets\/manual_line_actions_v658\.css\?v=6\.58/, 'CSS must be included with updated cache key');
assert.match(css, /#receiving-lines \.rs8-manual-remove-line/, 'Receiving manual row button aligned');
assert.match(css, /#outbound-manual-lines \.rs8-manual-remove-line/, 'Releasing manual row button aligned');
assert.match(receiptWidget, /data-rs8-remove-review>Remove line<\/button>/, 'Document upload review retains matching labeled control');
console.log('PASS: 4 manual Remove line buttons (initial + dynamic Receiving/Releasing); CSS, shared JS hook, accessible names, upload review unchanged.');
