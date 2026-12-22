const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const vm = require("node:vm");

const source = fs.readFileSync(path.join(__dirname, "../assets/order-followup.js"), "utf8");

test("the staff Edit button routes app purchases to amendments and keeps manual orders in the native editor", async () => {
  const calls = [];
  const window = {
    openOrderEdit: id => calls.push(["legacy", id]),
    openOrderDetails: (id, section) => calls.push(["details", id, section]),
  };
  const orders = [
    {id: 1, items: []},
    {id: 2, customer_id: 10, source: "customer", purchase_items: [{price_key: "sales_agent"}]},
    {id: 3, items: [{purchase_lines: [{}, {}]}]},
  ];
  vm.runInNewContext(source, {
    window, ORD: orders, has: role => role === "sales", document: {getElementById: () => null},
  });
  for (const {id} of orders) await window.openOrderEdit(id);
  assert.deepEqual(calls, [["legacy", 1], ["details", 2, "requests"], ["details", 3, "requests"]]);
});

class Element {
  constructor(tag) {
    this.tag = tag;
    this.children = [];
    this.dataset = {};
    this.classList = {add() {}};
    this.textContent = "";
  }

  append(...children) { this.children.push(...children); }
  prepend(...children) { this.children.unshift(...children); }
  replaceChildren(...children) { this.children = children; }
  setAttribute() {}
  addEventListener(type, handler) { this[type] = handler; }
  contains(node) { return this === node || this.children.some(child => child.contains(node)); }
  find(predicate) { return predicate(this) ? this : this.children.map(child => child.find(predicate)).find(Boolean); }
  querySelector(selector) { return this.find(child => child.tag === selector) ?? null; }
}

test("the requests tab offers the appropriate agent action without moving payment documents", async () => {
  for (const [finance, pending] of [[true, true], [false, true], [false, false]]) {
    const root = new Element("main");
    const overview = new Element('[data-od2-panel="overview"]');
    const payment = new Element('[data-od2-panel="payment"]');
    const requests = new Element('[data-od2-panel="requests"]');
    root.append(overview, payment, requests);
    const window = {};
    const summary = {
      agent_settlement_review: {reason: "درخواست تغییر به چک"},
      agent_final_review: true,
      agent_cash_pending: pending,
      initial_payment: finance ? {cash_required: 300, cash_confirmed: 0, cash_remaining: 300} : null,
      correction: {status: "resubmitted", settlement_amounts: {cash_amount: 300}},
    };
    vm.runInNewContext(source, {
      window,
      has: role => role === "sales" || (role === "finance" && finance),
      document: {getElementById: () => null, createElement: tag => new Element(tag)},
      fetch: async () => ({ok: true, text: async () => JSON.stringify(summary)}),
    });
    await window.gpOrderFollowup.mount(root, 1, "requests");
    assert.equal(overview.children.length, 0);
    assert.equal(Boolean(payment.find(node => node.textContent === "بررسی فیش‌ها")), finance);
    assert(requests.find(node => node.textContent === "درخواست مشتری: درخواست تغییر به چک"));
    const hasButton = name => Boolean(requests.find(node => node.tag === "button" && node.textContent === name));
    assert.equal(hasButton("بررسی واریز"), finance && pending);
    assert.equal(hasButton("تأیید نهایی سفارش"), !pending);
    if (pending) {
      const message = finance ? "۳۰۰ تومان از واریز سفارش هنوز تأیید نشده است." : "امور مالی باید واریز سفارش را بررسی و تأیید کند.";
      assert(requests.find(node => node.textContent === message));
    }
  }
});

test("only admins can open the existing cancellation flow from a pending order", async () => {
  for (const admin of [false, true]) {
    const calls = [];
    const root = new Element("main");
    root.classList.contains = name => name === "gp-preorder-detail";
    const overview = new Element('[data-od2-panel="overview"]');
    const requests = new Element('[data-od2-panel="requests"]');
    const decisions = new Element(".gp-preorder-decisions");
    root.append(overview, requests, decisions);
    const window = {adminCancelOrder: async id => { calls.push(id); }};
    vm.runInNewContext(source, {
      window,
      has: role => role === "sales" || (role === "admin" && admin),
      document: {getElementById: () => null, createElement: tag => new Element(tag)},
      fetch: async () => ({ok: true, text: async () => "{}"}),
    });
    await window.gpOrderFollowup.mount(root, "42", "requests");
    const cancel = decisions.find(node => node.tag === "button" && node.textContent === "لغو سفارش");
    assert.equal(Boolean(cancel), admin);
    if (cancel) await cancel.click();
    assert.deepEqual(calls, admin ? [42] : []);
  }
});

test("invoice link posts only the selected order, copies the public URL and expires", async () => {
  const root = new Element("main");
  const payment = new Element('[data-od2-panel="payment"]');
  root.append(new Element('[data-od2-panel="overview"]'), payment, new Element('[data-od2-panel="requests"]'));
  const window = {};
  let expire, copied, body, paid = false;
  const path = "/partners/api/orders/irankish/launch?id=" + "a".repeat(20);
  vm.runInNewContext(source, {
    window, has: role => role === "finance", location: {origin: "https://example.test"},
    document: {getElementById: () => null, createElement: tag => new Element(tag)},
    navigator: {clipboard: {writeText: async value => {copied = value;}}},
    setTimeout(fn) {expire = fn; return 1;}, clearTimeout() {},
    fetch: async (url, options) => {
      if (!url.endsWith("/invoice-link")) return {ok:true, text: async () => "{}"};
      body = JSON.parse(options.body);
      if ((body.recheck || body.check_only) && paid) return {ok:true, text:async () => JSON.stringify({
        paid:true, receipt:{amount:250,reference:"000123",at:"2026-12-21 12:00:00"}
      })};
      if (body.check_only) return {ok:true, text: async () => JSON.stringify({eligible:false,reason:"fixture reason"})};
      return {ok:true, text: async () => JSON.stringify({amount:250, path, expires: Date.now()/1000 + 600})};
    },
  });
  await window.gpOrderFollowup.mount(root, 74, "payment");
  const copy = payment.find(n => n.textContent === "کپی لینک پرداخت");
  assert(copy.hidden);
  await payment.find(n => n.textContent === "بررسی فاکتور بدون صدور لینک").click();
  assert.deepEqual(body,{order_id:74,check_only:true});
  assert(payment.find(n => n.textContent === "fixture reason"));
  assert(copy.hidden);
  await payment.find(n => n.textContent === "دریافت لینک پرداخت").click();
  assert.deepEqual(body, {order_id:74});
  assert(!copy.hidden);
  await copy.click();
  assert.equal(copied, "https://example.test" + path);
  expire();
  assert(copy.hidden);
  paid = true;
  await payment.find(n => n.textContent === "استعلام مستقیم از ایران‌کیش").click();
  assert.deepEqual(body,{order_id:74,recheck:true});
  assert(payment.find(n => n.textContent === "پرداخت موفق ایران‌کیش"));
  assert(payment.find(n => n.textContent === "۰۰۰۱۲۳"));
  assert(payment.find(n => n.textContent === "دریافت لینک پرداخت").hidden);
});
