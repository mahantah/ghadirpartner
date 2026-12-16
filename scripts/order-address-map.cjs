'use strict';
const fs = require('node:fs');
const crypto = require('node:crypto');
const path = require('node:path');
const assert = require('node:assert/strict');
const baseline = 'da2822b9f806b9f36eb6e4bb4377f87d11471a9cddabbb061f1523859fcb77d9';
const source = fs.readFileSync(path.join(__dirname, '../assets/order-details-v2.js'), 'utf8');
function patch(input) {
  const hash = crypto.createHash('sha256').update(input).digest('hex');
  assert.equal(hash, baseline, 'Unexpected order details asset. No upload permitted.');
  const newline = input.includes('\r\n') ? '\r\n' : '\n';
  let output = input;
  function replaceOnce(anchor, replacement) {
    assert.equal(output.split(anchor).length, 2, 'Expected one map insertion point');
    output = output.replace(anchor, () => replacement);
  }
  const start = source.indexOf('// Only the delivery snapshot');
  const end = source.indexOf('function gpOdQuickHtml(o,c){');
  assert.ok(start > 0 && end > start);
  const header = 'function gpOdQuickHtml(o,c){';
  replaceOnce(header, source.slice(start, end).replace(/\r?\n/g, newline) + header);
  const lines = source.split(/\r?\n/);
  const edits = lines.filter(line => line.includes('location.field+'));
  assert.equal(edits.length, 2);
  for (const line of edits) {
    const original = line.replace('location.address||current', 'snapshot||current').replace('location.field+', '');
    replaceOnce(original, line);
  }
  const inserts = lines.filter(line => line.includes('const location=gpOdDeliveryMap('));
  assert.equal(inserts.length, 2);
  for (const line of inserts) {
    const anchor = lines[lines.indexOf(line) - 1];
    assert.ok(anchor.includes('const snapshot='));
    replaceOnce(anchor, anchor + newline + line);
  }
  return output;
}
if (require.main === module) {
  const [before, after] = process.argv.slice(2);
  fs.writeFileSync(after, patch(fs.readFileSync(before, 'utf8')), {flag:'wx'});
}
module.exports = patch;
