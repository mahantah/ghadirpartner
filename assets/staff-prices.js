(() => {
  "use strict";
  const byId = id => document.getElementById(id);
  const items = byId("items");
  if (!items) return;
  const money = n => n.toLocaleString("fa-IR") + " تومان";
  const summary = document.createElement("div");
  summary.className = "card";
  const total = document.createElement("strong");
  total.setAttribute("role", "status");
  const refresh = document.createElement("button");
  refresh.type = "button";
  refresh.className = "btnlight";
  refresh.textContent = "به‌روزرسانی قیمت‌ها";
  summary.append(total, " ", refresh);
  const cash = document.createElement("input");
  cash.type = "checkbox";
  cash.id = "staffCashInvoice";
  const label = document.createElement("label");
  label.append(cash, " تسویه کامل نقدی برای لینک ایران‌کیش");
  summary.append(document.createElement("br"),label);
  const manual = document.createElement("input");
  manual.id = "manualInvoiceAmount";
  manual.inputMode = "numeric";
  manual.dir = "ltr";
  manual.autocomplete = "off";
  manual.placeholder = "مبلغ دستی فاکتور (تومان)";
  manual.setAttribute("aria-label",manual.placeholder);
  manual.addEventListener("input", () => {
    manual.value = manual.value.replace(/[۰-۹٠-٩]/g,c=>String(c.charCodeAt(0)&15)).replace(/[٬, ]/g,"");
    update();
  });
  summary.append(document.createElement("br"),manual);
  items.after(summary);
  let customer, prices = {}, generation = 0, message = "";
  function selectedCustomer() {
    return (!byId("orderSubWrap").classList.contains("hidden") && +byId("orderSubCustomer").value) || +byId("ocust").value;
  }
  function update() {
    let sum = 0, missing = false, any = false;
    for (const row of items.querySelectorAll(".itemrow")) {
      let box = row.querySelector(".staff-price");
      if (!box) {
        box = document.createElement("div");
        box.className = "staff-price";
        box.style.cssText = "grid-column:1/-1;flex:1 0 100%;display:flex;gap:10px;align-items:center;flex-wrap:wrap";
        row.style.flexWrap = "wrap";
        const select = document.createElement("select");
        select.setAttribute("aria-label","نوع قیمت");
        select.style.cssText = "min-width:0;max-width:100%;flex:1 1 210px";
        box.append(select, document.createElement("span"));
        row.append(box);
      }
      const select = box.firstElementChild;
      box.hidden = !!manual.value;
      box.style.display = manual.value ? "none" : "flex";
      const name = row.querySelector(".iprod").value.trim();
      const qty = +row.querySelector(".iqty").value;
      const options = Object.entries(prices[name] || {}).filter(([key]) =>
        key === "serial_1_50" ? qty <= 50 : key === "serial_51_200" ? qty > 50 && qty <= 200 : true);
      const signature = JSON.stringify([generation,name,options]);
      if (box.dataset.signature !== signature) {
        const previous = box.dataset.name === name && box.dataset.customer === String(customer) ? select.value : "";
        select.replaceChildren(new Option(options.length ? "انتخاب نوع قیمت" : "نوع قیمت در دسترس نیست",""));
        for (const [key,p] of options) select.add(new Option(p.label + " · " + money(p.unit),key));
        select.value = options.some(([key]) => key===previous) ? previous : "";
        select.disabled = !options.length;
        Object.assign(box.dataset,{signature,name,customer:String(customer)});
      }
      const unit = prices[name]?.[select.value]?.unit;
      const line = unit * qty;
      box.lastElementChild.textContent = line > 0 ? "جمع ردیف " + money(line) : "";
      if (!name) continue;
      any = true;
      if (!unit || !Number.isSafeInteger(qty) || qty < 1) missing = true;
      else sum += line;
    }
    if (!items.querySelector(".itemrow")) manual.value = "";
    if (!any) cash.checked = false;
    if (manual.value) {
      const amount = Number(manual.value);
      const valid = /^[0-9]+$/.test(manual.value) && Number.isSafeInteger(amount) && amount > 0;
      total.textContent = valid ? "جمع دستی فاکتور " + money(amount) : "مبلغ را به تومان و با عدد صحیح مثبت وارد کنید";
      return valid;
    }
    total.textContent = message || (missing ? "نوع قیمت هر کالا را انتخاب کنید" : "جمع فاکتور " + money(sum));
    return any && !missing && !message;
  }
  async function load(force = false) {
    const id = selectedCustomer();
    if (!force && customer === id) return;
    if (customer !== id) { cash.checked = false; manual.value = ""; }
    customer = id;
    const token = ++generation;
    prices = {};
    message = id ? "در حال دریافت قیمت‌ها…" : "ابتدا مشتری را انتخاب کنید";
    update();
    if (!id) return;
    try {
      const response = await fetch("/api/staff-prices?customer_id=" + id,{cache:"no-store"});
      if (!response.ok) throw Error();
      const data = await response.json();
      if (generation !== token) return;
      prices = data.prices;
      message = "";
    } catch {
      if (generation !== token) return;
      message = "قیمت‌ها دریافت نشدند";
    }
    update();
  }
  refresh.onclick = () => load(true);
  new MutationObserver(update).observe(items,{childList:true});
  for (const event of ["input","change","focusin","click"]) {
    byId("neworder").addEventListener(event, () => { load(); update(); });
  }
  window.staffPriceItems = id => {
    if (manual.value) {
      if (id !== customer) { load(); throw Error("مشتری تغییر کرد. مبلغ را دوباره وارد کنید."); }
      if (!update()) throw Error(total.textContent);
      if (!window.confirm("مبلغ کل فاکتور " + money(Number(manual.value)) + " ثبت شود؟")) throw Error("ثبت لغو شد.");
      return getItems(items);
    }
    if (!cash.checked && ![...items.querySelectorAll(".staff-price select")].some(s => s.value)) {
      return getItems(items);
    }
    if (id !== customer) { load(); throw Error("مشتری تغییر کرد. قیمت را دوباره انتخاب کنید."); }
    if (!update()) throw Error(total.textContent);
    return [...items.querySelectorAll(".itemrow")].map(row => {
      const product = row.querySelector(".iprod").value.trim();
      const price_key = row.querySelector(".staff-price select").value;
      return {product, qty:+row.querySelector(".iqty").value, price_key, quoted_unit:prices[product]?.[price_key]?.unit};
    }).filter(x => x.product);
  };
  load();
})();
