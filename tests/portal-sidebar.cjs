const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

const root = process.argv[2];
const readAsset = (name) => fs.readFileSync(root + "/assets/" + name, "utf8");
const id = "gpPortalReportsMenu";
const sales = {};
const reports = {};
const customers = {};
const settings = {};
const unrelated = {};
const discarded = [];
const destinations = {
  gpNavDump: {
    appendChild(element) {
      nav.children.splice(nav.children.indexOf(element), 1);
      discarded.push(element);
    },
  },
};
const nav = {
  children: [reports, customers, settings, unrelated],
  querySelector(selector) {
    if (selector === ':scope > [data-tab="salesReports"]') return this.children.includes(sales) ? sales : null;
    if (selector === ":scope > #" + id) return this.children.includes(reports) ? reports : null;
    return null;
  },
  querySelectorAll() { return []; },
  appendChild(element) {
    this.children.splice(this.children.indexOf(element), 1);
    this.children.push(element);
  },
};
const document = {
  readyState: "complete",
  head: { appendChild() {} },
  createElement() { return {}; },
  getElementById: (key) => ({ gpCustomers: customers, gpSystem: settings, ...destinations })[key],
  querySelector: (selector) => selector === ".topnav" ? nav : null,
};
const window = { applyPermissionVisibility() {} };
const delayed = [];
vm.runInNewContext(readAsset("menu-live-v4.js"), {
  document, window, setTimeout: (callback) => delayed.push(callback),
});
for (const refresh of [window.applyPermissionVisibility, ...delayed]) refresh();
assert.deepEqual(nav.children, [customers, reports, settings]);
assert.deepEqual(discarded, [unrelated]);
for (const name of ["ui-v53435-menu2.js", "nav-restructure-v1.js"]) {
  assert.match(readAsset(name), /nav\.querySelector\(':scope > #gpPortalReportsMenu'\) \|\| nav\.querySelector\(':scope > \[data-tab="salesReports"\]'\)/);
}
const sidebar = readAsset("portal-phase-two-navigation.js");
assert.match(sidebar, /reportMenu\.append\(sales\)/);
assert.doesNotMatch(sidebar, /gpCustomerPortalMenu/);
assert.match(sidebar, /panelId === "gpPortalMessages" \? settingsMenu : customerMenu/);
assert.doesNotMatch(sidebar, /portalAdminView|data-portal-admin-view/);
assert.doesNotMatch(sidebar, /حساب‌های پرتال|قیمت و موجودی پرتال|طرح‌ها و آفرهای پرتال|بازیابی رمز پرتال|پیامک هما/);
assert.match(readAsset("ui-v53435-menu2.js"), /label\(b, 'مرکز پیامک', 'sms'\)/);
for (const page of ["gpPortalActivityPage", "gpPortalWalletPage", "gpCustomerReportPage", "gpPortalMessagesPage", "gpMembershipPage"]) {
  assert.ok(sidebar.includes(page), page);
}
const shell = fs.readFileSync(root + "/app.html", "utf8");
const walletPanels = shell.match(/<details\b[^>]*\bid="gpPortalWallet"[^>]*>[\s\S]*?<\/details>/g) ?? [];
assert.equal(walletPanels.length, 1, "only one wallet can receive navigation and report events");
assert.match(walletPanels[0], /name="customer_search"/);
assert.match(walletPanels[0], /data-wallet-refunds/);
assert.match(shell, /gpPortalWalletPage:\['finance'\]/);
console.log("Customers, general reports and settings survive sidebar permission refreshes.");
