const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const vm = require("node:vm");

const source = fs.readFileSync(path.join(__dirname, "../assets/order-return-exchange-v2.js"), "utf8");

function setup({allowed = true, status = "تحویل شد", legacy = false} = {}) {
  const calls = [];
  const notifications = [];
  const controls = [];
  const error = {};
  const button = {};
  const cancel = {addEventListener() {}};
  const form = {
    isConnected: true,
    values: {warehouse: "2", reason: "  درخواست مشتری ", serial: ["SENT"]},
    addEventListener(type, handler) { this[type] = handler; },
    querySelector(selector) {
      return {"[data-close-return]": cancel, '[role="alert"]': error, 'button[type="submit"]': button}[selector];
    },
  };
  const menu = {
    append(control) { controls.push(control); },
    querySelector() { return legacy || controls[0] || null; },
    insertAdjacentHTML() {},
  };
  let html = "";
  let failure;
  let closed = 0;
  let refreshed = 0;
  const window = {toggleOrderMenu() {}};
  vm.runInNewContext(source, {
    window,
    ORD: [{id: 42, number: "42", status}],
    has: role => allowed && role === "prep",
    document: {
      querySelectorAll: () => [menu],
      createElement: () => ({
        setAttribute() {},
        addEventListener(type, handler) { this[type] = handler; },
      }),
      getElementById: () => form,
    },
    req: async (url, opts) => {
      calls.push([url, opts && JSON.parse(opts.body)]);
      if (opts) {
        if (failure) throw Error(failure);
        return {};
      }
      return {rows: [
        {id: 1, serial: "SENT", product: "Device", order_id: 42, warehouse_id: 0},
        {id: 2, serial: "RETURNED", order_id: 0, warehouse_id: 1},
        {id: 3, serial: "RESERVED", order_id: 42, warehouse_id: 1},
        {id: 4, serial: "ANOTHER", order_id: 43, warehouse_id: 0},
        {id: 0, serial: "MISSING", order_id: 42, warehouse_id: 0, missing_inventory: true},
      ]};
    },
    esc: String,
    modal: content => { html = content; },
    closeOrderMenus() {},
    closeModal: () => { closed += 1; },
    refresh: async () => { refreshed += 1; },
    confirm: () => true,
    toast: message => notifications.push(message),
    FormData: class {
      constructor(currentForm) { this.values = currentForm.values; }
      get(key) { return this.values[key]; }
      getAll(key) { return this.values[key]; }
    },
  });
  window.toggleOrderMenu({}, 42);
  window.toggleOrderMenu({}, 42);
  return {
    calls, controls, form, error, button, notifications,
    html: () => html, closed: () => closed, refreshed: () => refreshed,
    fail: message => { failure = message; },
  };
}

test("the return menu respects warehouse permission and shipment status and avoids duplicates", () => {
  assert.equal(setup().controls.length, 1);
  assert.equal(setup({status: "ارسال شد"}).controls.length, 1);
  assert.equal(setup({status: "آماده ارسال"}).controls.length, 0);
  assert.equal(setup({allowed: false}).controls.length, 0);
  assert.equal(setup({legacy: true}).controls.length, 0);
});

test("only dispatched serials still linked to the order are available for return", async () => {
  const page = setup();
  await page.controls[0].click();
  assert.equal(page.calls[0][0], "/api/order/serial-meta?id=42");
  assert.match(page.html(), /value="SENT"/);
  assert.doesNotMatch(page.html(), /RETURNED|RESERVED|ANOTHER|MISSING/);
  const event = {preventDefault() {}};
  page.form.values.serial = [];
  await page.form.submit(event);
  assert.equal(page.calls.length, 1);
  assert.equal(page.error.hidden, false);
  page.form.values.serial = ["SENT"];
  page.fail("conflict");
  await page.form.submit(event);
  assert.equal(page.error.textContent, "conflict");
  assert.equal(page.button.disabled, false);
  assert.equal(page.closed(), 0);
  page.fail(null);
  await page.form.submit(event);
  assert.deepEqual(page.calls.at(-1), ["/api/order/return", {
    id: 42, warehouse_id: 2, reason: "درخواست مشتری", serials: ["SENT"],
  }]);
  assert.equal(page.closed(), 1);
  assert.equal(page.refreshed(), 1);
  assert.match(page.notifications.at(-1), /مرجوعی و ورود به انبار ثبت شد/);
});
