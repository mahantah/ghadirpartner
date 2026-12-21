"use strict";
const fs = require("node:fs");
const path = require("node:path");

function stage(html, php) {
  function replace(text, anchor, replacement) {
    if (text.split(anchor).length !== 2) throw Error("Unexpected staff entry point: " + anchor);
    return text.replace(anchor, () => replacement);
  }
  const start = html.indexOf("async function createOrder(){");
  if(start < 0) throw Error("Staff order form missing");
  const end = html.indexOf("$('omsg').className",start);
  if(end < start) throw Error("Order result missing");
  let form = html.slice(start,end);
  form = replace(form,"let items=getItems();","let items=window.staffPriceItems(customer_id);");
  form = replace(form,"JSON.stringify({customer_id,items,","JSON.stringify({staff_priced:items.some(x=>x.price_key)||!!document.getElementById('manualInvoiceAmount').value,manual_total:Number(document.getElementById('manualInvoiceAmount').value)||null,staff_cash:document.getElementById('staffCashInvoice').checked,customer_id,items,");
  html = html.slice(0,start) + form + html.slice(end);
  html = replace(html,"$('items').innerHTML='';addItem();$('onotes').value=''", "document.getElementById('manualInvoiceAmount').value='';document.getElementById('staffCashInvoice').checked=false;$('items').innerHTML='';addItem();$('onotes').value=''");
  html = replace(html,'<script defer src="/assets/order-intake.js?v=1"></script>',
    '<script defer src="/assets/order-intake.js?v=1"></script>\n<script defer src="/assets/staff-prices.js?v=1"></script>');
  const anchor = "require __DIR__.'/lib/order-intake-route.php';";
  php = replace(php,anchor,anchor+"\nrequire __DIR__.'/lib/staff-prices-route.php';");
  const route = /if\s*\(\s*\$p\s*===\s*['"]\/api\/orders\/add['"](?:\s*&&\s*\$m\s*===\s*['"]POST['"])?\s*\)\s*\{[^{}]*?\bdb\(\s*true\s*,\s*(?:static\s+)?function\s*\([^)]*&\$\w+\s*\)/g;
  const matches = Array.from(php.matchAll(route));
  if(matches.length!==1 || matches[0].index<php.indexOf(anchor)) throw Error("Staff transaction not found");
  php = replace(php,matches[0][0],matches[0][0].replace(/\bdb\(/,"staffPricedOrderDb("));
  html = html.replace(/order-followup\.js\?v=[^"]+"/,'order-followup.js?v=invoice1"');
  return {html,php};
}
module.exports = stage;
if (require.main === module) {
  const [src,out] = process.argv.slice(2);
  if (!src || !out || fs.existsSync(out)) throw Error("Use a new private staging directory");
  const read = name => fs.readFileSync(path.join(src,name),"utf8");
  const result = stage(read("app.html"), read("index.php"));
  fs.mkdirSync(out,{mode:0o700});
  fs.writeFileSync(path.join(out,"app.html"), result.html);
  fs.writeFileSync(path.join(out,"index.php"), result.php);
  for(const name of [
    "lib/staff-prices.php","lib/staff-prices-route.php","assets/staff-prices.js",
    "lib/invoice-link.php","lib/invoice-link-route.php","lib/invoice-message.php",
    "lib/order-followup-route.php","lib/irankish-wallet.php","lib/portal-messages.php","assets/order-followup.js",
  ]) {
    const baseline = require("node:child_process").spawnSync("git",["show","f41252f:"+name],{cwd:path.join(__dirname,".."),encoding:"utf8"});
    const normalize = s => s.replaceAll("\r\n","\n");
    if (["app.html","index.php","lib/irankish-wallet.php","lib/portal-messages.php","lib/order-followup-route.php","assets/order-followup.js"].includes(name) && baseline.status !== 0) throw Error("Missing baseline");
    if (baseline.status === 0) {
      if (normalize(read(name)) !== normalize(baseline.stdout)) throw Error("Review upstream changes: "+name);
    } else if (fs.existsSync(path.join(src,name))) throw Error("Unexpected existing file: "+name);
    fs.mkdirSync(path.dirname(path.join(out,name)),{recursive:true});
    fs.copyFileSync(path.join(__dirname,"..",name),path.join(out,name));
  }
}
