(() => {
  "use strict";
  const byId = id => document.getElementById(id);
  function mount(items, order = null) {
  const editing = !!order;
  const container = editing ? items.parentElement : byId("neworder");
  const originalCustomer = editing ? Number(order.customer_id) : 0;
  const initial = new Map((order?.items || []).map(row => [row.product, row]));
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
  cash.id = editing ? "editStaffCash" : "staffCashInvoice";
  const label = document.createElement("label");
  label.append(cash, " تسویه کامل نقدی برای لینک ایران‌کیش");
  summary.append(document.createElement("br"),label);
  const manual = document.createElement("input");
  manual.id = editing ? "editManualTotal" : "manualInvoiceAmount";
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
  if (editing) {
    const saved = Number(order.approved_total || order.estimated_total || 0);
    cash.checked = !!order.staff_cash_at_creation;
    if (order.staff_manual_invoice && saved) manual.value = String(saved);
    if (saved) {
      const label = document.createElement("p");
      label.textContent = "مبلغ ثبت‌شده " + money(saved);
      summary.prepend(label);
    }
  }
  items.after(summary);
  let customer = originalCustomer, prices = {}, generation = 0, message = "";
  function selectedCustomer() {
    if (editing) return +byId("eocust").value;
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
        let previous = box.dataset.name === name && box.dataset.customer === String(customer) ? select.value : "";
        if (!message && options.length && !box.dataset.initialized) {
          const saved = initial.get(name);
          if (customer === originalCustomer && saved) previous = saved.price_key;
          box.dataset.initialized = "1";
        }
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
    container.addEventListener(event, () => { load(); update(); });
  }
  const collect = id => {
    if (manual.value) {
      if (id !== customer) { load(); throw Error("مشتری تغییر کرد. مبلغ را دوباره وارد کنید."); }
      if (!update()) throw Error(total.textContent);
      if (!window.confirm("مبلغ کل فاکتور " + money(Number(manual.value)) + " ثبت شود؟")) throw Error("ثبت لغو شد.");
      return getItems(items);
    }
    if (!order?.staff_invoice_total && !order?.staff_manual_invoice && !cash.checked && ![...items.querySelectorAll(".staff-price select")].some(s => s.value)) {
      return getItems(items);
    }
    if (id !== customer) { load(); throw Error("مشتری تغییر کرد. قیمت را دوباره انتخاب کنید."); }
    if (!update()) throw Error(total.textContent);
    if (editing && !window.confirm(total.textContent + " — ذخیره شود؟")) throw Error("ویرایش لغو شد.");
    return [...items.querySelectorAll(".itemrow")].map(row => {
      const product = row.querySelector(".iprod").value.trim();
      const price_key = row.querySelector(".staff-price select").value;
      return {product, qty:+row.querySelector(".iqty").value, price_key, quoted_unit:prices[product]?.[price_key]?.unit};
    }).filter(x => x.product);
  };
  load(true);
  if (!editing) window.staffPriceItems = collect;
  else items.invoicePayload = () => {
    if (!manual.value && message) throw Error(message);
    const rows = collect(selectedCustomer());
    const amount = Number(manual.value) || null;
    return {items: rows, staff_priced: !!amount || rows.some(row => row.price_key),
      manual_total: amount, staff_cash: cash.checked,
      prior_total: Number(order.approved_total || order.estimated_total || 0)};
  };
  }
  mount(byId("items"));
  window.mountStaffEdit = order => {
    const items = byId("editItems");
    if (!items || order.purchase_items?.length || order.payment_status !== "پرداخت نشده" || order.status !== "ثبت شده") return;
    mount(items, order);
  };
  window.staffEditPayload = () => {
    const items = byId("editItems");
    return items.invoicePayload ? items.invoicePayload() : {items:getItems(items)};
  };
})();
