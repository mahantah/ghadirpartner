const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const escape = text => String(text).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
class Element {
  constructor(tag) { this.tag = tag; this.children = []; this.textContent = ''; this.listeners = {}; }
  append(...nodes) { this.children.push(...nodes); }
  replaceChildren(...nodes) { this.children = nodes; this.textContent = ''; }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  setAttribute() {}
  removeAttribute() {}
  get outerHTML() { return `<${this.tag}>${escape(this.textContent)}${this.children.map(node => node.outerHTML).join('')}</${this.tag}>`; }
}
const context = {window: {}, document: {createElement: tag => new Element(tag)}, console, URLSearchParams};
vm.createContext(context);
const followup = fs.readFileSync('assets/order-followup.js', 'utf8');
vm.runInContext(followup.slice(0, followup.indexOf('  /** Keep the main order row')) + 'window.gpOrderFollowup={settlementHtml};})();', context);
const render = context.window.gpOrderFollowup.settlementHtml;
assert.match(render({id: 9, wallet_payment: {paid: 230, reserved: 0}}), /پرداخت ثبت‌شده از کیف پول/);
const reserved = render({id: 9, wallet_payment: {paid: 0, reserved: 200}});
assert.match(reserved, /رزرو کیف پول/);
assert.doesNotMatch(reserved, /پرداخت ثبت‌شده از کیف پول/);
assert.doesNotMatch(render({id: 9}), /کیف پول/);
let receiptSource = fs.readFileSync('assets/warehouse-operations.js', 'utf8');
receiptSource = receiptSource.slice(receiptSource.indexOf('  class WarehouseReceipts'), receiptSource.indexOf('  function installReceipts'));
vm.runInContext(`const number = value => String(value); const create = (tag,text) => {const node=document.createElement(tag);node.textContent=text||'';return node;}; ${receiptSource}; window.TestReceipts=WarehouseReceipts;`, context);
(async () => {
  const supplier = '<img src=x onerror=alert(1)>';
  const report = new context.window.TestReceipts(async () => ({serials: ['S1'], serial_details: [{serial: 'S1', suppliers: [supplier]}]}));
  const row = report.model('2026-12-01', {product: 'A', quantity: 1, suppliers: [supplier]});
  assert.match(row.outerHTML, /&lt;img/);
  assert.doesNotMatch(row.outerHTML, /<img/);
  row.open = true;
  await row.listeners.toggle();
  assert.match(row.outerHTML, /S1/);
  assert.match(row.outerHTML, /&lt;img/);
  assert.doesNotMatch(row.outerHTML, /<img/);
  console.log('PASS: wallet payment versus reservation, supplier summary/lazy serials, escaped names');
})().catch(error => { console.error(error); process.exitCode = 1; });
