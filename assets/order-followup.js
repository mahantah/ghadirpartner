(() => {
  "use strict";
  const endpoint = "/api/order-followup";
  const requestsSection = "requests";
  const money = value => Number(value).toLocaleString("fa-IR") + " تومان";
  const ascii = value => value.replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15));
  const requestId = () => crypto.randomUUID().replaceAll("-", "");
  let amendmentToOpen = null;
  const element = (name, text) => {
    const node = document.createElement(name);
    if (text) node.textContent = text;
    return node;
  };
  function settlementHtml(order, fallback = "") {
    const progress = order.settlement_progress;
    const review = order.order_edit_review;
    const pending = review && !(review.checked?.settlement && review.checked?.shipping);
    const online = order.online_payment_label ? element("small", order.online_payment_label).outerHTML : "";
    const receipt = order.online_payment_receipt;
    const result = receipt ? element("small", receipt.status +
      " · کد پیگیری " + receipt.reference + " · " + money(receipt.amount)).outerHTML : "";
    const editBadge = online + result + (pending
      ? '<span class="badge pay-check">ویرایش شده · نیاز به بررسی</span>'
      : review ? '<span class="badge">ویرایش شده · بررسی شد</span>' : "");
    const selector = `data-settlement-order="${Number(order.id) || 0}"`;
    const pendingCredit = ["اعتباری · در انتظار تأیید", "ترکیبی با اعتبار · در انتظار تأیید"];
    if (progress?.awaiting_approval === true && pendingCredit.includes(progress.label)) {
      return `<span class="gp-settlement-display" ${selector}><span class="badge pay-check">${progress.label}</span>${editBadge}</span>`;
    }
    const labels = ["پرداخت بخشی", "تسویه کامل", "بخش اعتباری تسویه شد"];
    if (!progress || !labels.includes(progress.label)) return `<span ${selector}>${fallback}${editBadge}</span>`;
    const status = progress.settled ? "pay-paid" : "pay-deposit";
    return `<span class="gp-settlement-display" ${selector}>
      <span class="badge ${status}">${progress.label}</span>
      <small>واریزی تأییدشده ${money(progress.paid)}</small>
      <small>ماندهٔ اعتباری ${money(progress.outstanding)}</small>${editBadge}
    </span>`;
  }

  /** Keep the main order row compact even when a revised invoice is available. */
  function orderItemsHtml(order) {
    if (!order.invoice_amendment?.items?.length) return null;
    const list = element("div");
    list.className = "gp-compact-models";
    for (const item of order.invoice_amendment.items) {
      list.append(element("span", item.product + " × " + Number(item.qty).toLocaleString("fa-IR")));
    }
    return list.outerHTML;
  }

  /** Show proposed rows alongside the order snapshot used for dispatch and payment. */
  function amendmentHtml(order) {
    const invoice = order.invoice_amendment;
    if (!invoice?.items?.length) return "";
    const summary = element("div");
    summary.className = "gp-order-amendment-summary";
    summary.append(element("strong", invoice.label));
    const items = element("ul");
    for (const item of invoice.items) {
      items.append(element("li", item.product + " · " + Number(item.qty).toLocaleString("fa-IR") +
        " عدد × " + money(item.unit_price)));
    }
    summary.append(items, element("small", "مبلغ اصلاحیه " + money(invoice.total)));
    return summary.outerHTML;
  }

  /** Render the revised invoice before the operational rows and serial allocations. */
  function invoiceItemsHtml(order, registeredItems) {
    const revision = order.invoice_amendment;
    if (!revision?.items?.length) return registeredItems;
    const card = element("section");
    card.className = "od2-card gp-drawer-revision";
    card.append(element("h4", revision.label));
    const table = element("table");
    const head = table.createTHead().insertRow();
    for (const label of ["مدل دستگاه", "تعداد", "قیمت واحد", "مبلغ ردیف"]) {
      const cell = element("th", label);
      cell.scope = "col";
      head.append(cell);
    }
    const body = table.createTBody();
    for (const item of revision.items) {
      const row = body.insertRow();
      for (const value of [item.product, Number(item.qty).toLocaleString("fa-IR"),
        money(item.unit_price), money(item.line_total ?? item.qty * item.unit_price)]) {
        row.insertCell().textContent = value;
      }
    }
    const host = group(card, "od2-table-wrap");
    host.append(table);
    card.append(element("p", "جمع اصلاحیه " + money(revision.total)));
    const original = element("details");
    original.append(element("summary", "اقلام اولیه و سریال‌های ثبت‌شده"));
    return card.outerHTML + original.outerHTML.replace("</details>", registeredItems + "</details>");
  }

  /** Show revised quantities in the status dialog while retaining native serial controls. */
  function statusItemsHtml(order, registeredItems) {
    const revision = order.invoice_amendment;
    if (!revision?.items?.length || revision.items_applied) return registeredItems;
    const summary = element("section");
    summary.className = "card";
    const count = revision.items.reduce((sum, item) => sum + Number(item.qty), 0);
    summary.append(element("strong", revision.label + " · تعداد کل " + count.toLocaleString("fa-IR")));
    const items = element("ul");
    for (const item of revision.items) {
      items.append(element("li", item.product + " · " + Number(item.qty).toLocaleString("fa-IR") + " عدد"));
    }
    summary.append(items);
    const registered = element("details");
    registered.append(element("summary", "اقلام ثبت‌شده برای آماده‌سازی و مدیریت سریال‌ها"));
    return summary.outerHTML + registered.outerHTML.replace("</details>", registeredItems + "</details>");
  }

  function updateSettlement(summary) {
    const id = Number(summary.order_id);
    if (!Number.isSafeInteger(id) || id < 1 || !Object.hasOwn(summary, "settlement_progress")) return;
    const order = typeof ORD !== "undefined" ? ORD.find(item => Number(item.id) === id) : null;
    if (order) order.settlement_progress = summary.settlement_progress;
    const shown = {id, settlement_progress: summary.settlement_progress, order_edit_review: order?.order_edit_review,
      online_payment_label: order?.online_payment_label, online_payment_receipt: order?.online_payment_receipt};
    for (const node of document.querySelectorAll(`[data-settlement-order="${id}"]`)) {
      node.outerHTML = settlementHtml(shown, order && typeof detailPayBadge === "function" ? detailPayBadge(order.payment_status) : "");
    }
    if (order && typeof renderActiveCore === "function") renderActiveCore();
  }

  async function request(path, payload) {
    const options = {cache: "no-store"};
    if (payload) Object.assign(options, {
      method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify(payload),
    });
    const response = await fetch(path, options);
    const body = await response.text();
    if (!response.ok) throw new Error(body.length < 320 && !body.includes("<") ? body : "عملیات انجام نشد.");
    return JSON.parse(body);
  }
  function button(text, action) {
    const node = element("button", text);
    node.type = "button";
    node.className = "btn2";
    node.addEventListener("click", async () => {
      node.disabled = true;
      try { await action(); } finally { node.disabled = false; }
    });
    return node;
  }
  function field(form, label, value = "", isAmount = false) {
    const wrapper = element("label");
    wrapper.className = "gp-followup-field";
    wrapper.append(element("span", label));
    const input = element(isAmount ? "input" : "textarea");
    input.value = String(value);
    if (isAmount) input.inputMode = "numeric";
    else input.maxLength = 500;
    if (isAmount && /تومان/.test(label)) input.setAttribute("data-gp-amount", "");
    wrapper.append(input);
    form.append(wrapper);
    if (isAmount && /تومان/.test(label)) window.gpAutomationForms?.formatCurrency(input);
    return input;
  }
  function section(parent, title) {
    const panel = element("section");
    panel.className = "od2-card gp-followup-card";
    panel.append(element("h4", title));
    parent.append(panel);
    return panel;
  }
  /** Load an authorized document once for both the tile and its full-size view. */
  async function proofFile(id, proof) {
    const query = new URLSearchParams({order_id: id, token: proof.proof_token});
    const {mime, data} = await request(endpoint + "/document?" + query);
    if (!["application/pdf", "image/jpeg", "image/png"].includes(mime)) throw new Error("نوع فایل قابل نمایش نیست.");
    return {mime, url: "data:" + mime + ";base64," + data};
  }

  /** Open the image without expanding the surrounding order form. */
  function openProofImage(url, label, opener) {
    const dialog = element("dialog");
    dialog.className = "gp-followup-proof-dialog";
    dialog.dir = "rtl";
    dialog.setAttribute("aria-label", label);
    const close = element("button", "بستن");
    close.type = "button";
    close.className = "btn2";
    close.addEventListener("click", () => dialog.close());
    const image = element("img");
    image.alt = label;
    image.src = url;
    dialog.append(close, image);
    dialog.addEventListener("click", event => { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener("close", () => {
      dialog.remove();
      if (opener.isConnected) opener.focus();
    }, {once: true});
    document.body.append(dialog);
    dialog.showModal();
  }
  function group(parent, className) {
    const node = element("div");
    node.className = className;
    parent.append(node);
    return node;
  }
  function enteredAmount(input, minimum = 1) {
    const value = ascii(input.value).replace(/[٬,\s]/g, "");
    const amount = Number(value);
    if (!/^[0-9]+$/.test(value) || !Number.isSafeInteger(amount) || amount < minimum) {
      throw new Error("مبلغ معتبر به تومان وارد کنید.");
    }
    return amount;
  }

  /** Make required-field errors visible even inside a collapsed item editor. */
  function invalidField(input, message) {
    for (let block = input.parentElement; block; block = block.parentElement) {
      if (block.tagName === "DETAILS") block.open = true;
    }
    window.gpAutomationForms?.fieldError(input, message);
    input.focus();
    const error = new Error(message);
    error.inline = Boolean(window.gpAutomationForms);
    throw error;
  }

  /** Read a mandatory selection or description. */
  function requiredValue(input, message) {
    if (!input.value.trim()) invalidField(input, message);
    return input.value;
  }

  /** Validate a committed numeric input at its point of entry. */
  function submittedAmount(input, minimum, message = "مبلغ معتبر به تومان وارد کنید.") {
    try { return enteredAmount(input, minimum); }
    catch { return invalidField(input, input.value.trim() ? message : "این کادر را تکمیل کنید."); }
  }
  function showProof(card, proof, label, seen, safe, message, loadProof) {
    const row = group(card, "gp-followup-proof");
    const load = () => loadProof(proof);
    const tile = button(proof.proof_mime === "application/pdf" ? "PDF" : "▧", safe(message, async () => {
      const {mime, url} = await load();
      if (mime === "application/pdf") {
        const link = element("a");
        link.download = "receipt.pdf";
        link.href = url;
        link.click();
      } else {
        const image = element("img");
        image.src = url;
        await image.decode();
        openProofImage(url, label, tile);
      }
      seen.add(proof.proof_token);
    }));
    tile.className = "gp-followup-proof-thumb";
    tile.setAttribute("aria-label", label);
    row.append(tile);
    if (proof.note) row.append(element("p", proof.note));
    if (proof.proof_mime === "application/pdf") return;
    const thumbnail = async () => {
      try {
        const {mime, url} = await load();
        if (mime === "application/pdf") {
          tile.textContent = "PDF";
          return;
        }
        const image = element("img");
        image.alt = "";
        image.src = url;
        await image.decode();
        tile.replaceChildren(image);
      } catch {
        // Keep the tile actionable so users can retry a failed thumbnail request.
      }
    };
    if (typeof IntersectionObserver !== "function") {
      void thumbnail();
      return;
    }
    const observer = new IntersectionObserver(entries => {
      if (!entries.some(entry => entry.isIntersecting)) return;
      observer.disconnect();
      void thumbnail();
    });
    observer.observe(tile);
  }
  function receiptCard(card, {proofs, review, initialToken, safe, creditStatus, update, loadProof}) {
    const status = review.status ?? "pending";
    const labels = {pending: "در انتظار بررسی", approved: "تأییدشده", rejected: "ردشده"};
    const badge = element("span", labels[status]);
    badge.className = "gp-followup-state";
    badge.dataset.state = status;
    card.append(badge);
    if (review.review_note) card.append(element("p", review.review_note));
    if (review.source === "wallet") {
      card.append(element("p", "پرداخت از کیف پول · " + money(review.amount)));
      return;
    }
    const seen = new Set();
    const gallery = element("div");
    gallery.className = "gp-followup-proof-gallery";
    for (const [index, proof] of proofs.entries()) {
      const suffix = proofs.length > 1 ? " " + (index + 1).toLocaleString("fa-IR") : "";
      showProof(gallery, proof, "نمایش فیش" + suffix, seen, safe, creditStatus, loadProof);
    }
    if (status === "rejected") {
      card.append(gallery);
      return;
    }
    const fields = group(card, "gp-followup-fields");
    const amount = field(fields, "مبلغ (تومان)", status === "approved" ? review.amount : review.claimed_amount ?? "", true);
    const note = field(fields, "توضیحات بررسی");
    card.append(gallery);
    const actions = group(card, "gp-followup-actions");
    const run = action => safe(creditStatus, async () => {
      if (action === "approve" && (!proofs.length || seen.size !== proofs.length)) {
        throw new Error("برای تأیید، ابتدا پیش‌نمایش همهٔ مدارک را باز کنید. برای PDF، فایل را باز یا دانلود کنید.");
      }
      if (action !== "approve") requiredValue(note, "دلیل رد یا اصلاح فیش را بنویسید.");
      const payload = {amount: action === "reject" ? 0 : submittedAmount(amount, 1), note: note.value,
        seen: proofs.length > 0 && seen.size === proofs.length, previous_amount: review.amount};
      if (initialToken) payload.token = initialToken;
      else payload.request_id = review.id;
      await update(initialToken ? action + "_order_receipt" : action, payload);
    });
    if (status === "pending") {
      const approve = button("✓ تأیید فیش", run("approve"));
      approve.classList.add("gp-followup-approve");
      actions.append(approve);
      const reject = button("رد فیش", run("reject"));
      reject.classList.add("gp-followup-reject");
      actions.append(reject);
    } else {
      actions.append(button("اصلاح مبلغ فیش", run("adjust")));
    }
  }
  const purchaseTypes = {serial: "سریال آزاد", panel: "ثبت در پنل", agent: "عامل فروش"};
  const settlementParts = {cash_amount: "نقد", check_amount: "چک", credit_amount: "اعتبار", wallet_amount: "کیف پول"};

  /** Calculate the line sum of a saved order snapshot. */
  function amendmentSubtotal(items) {
    return items.reduce((sum, item) => sum + item.quantity * item.unit, 0);
  }

  function choice(parent, label, values, selected) {
    const wrapper = element("label");
    wrapper.className = "gp-followup-field";
    const input = element("select");
    wrapper.append(element("span", label), input);
    input.append(new Option("انتخاب کنید", ""));
    for (const [value, caption] of Object.entries(values)) input.append(new Option(caption, value));
    input.value = selected ?? "";
    parent.append(wrapper);
    return input;
  }

  function mountAmendment(requests, data, send, safe, onChange) {
    if (!data.can_propose_amendment && !data.amendment) return;
    const panel = section(requests, "اصلاحیهٔ سفارش مشتری");
    const message = element("p");
    message.setAttribute("role", "status");
    message.dataset.amendmentStatus = "";
    panel.append(message);
    const pending = data.amendment;
    const inline = requests.classList.contains?.("gp-preorder-edit");
    const current = data.amendment_current;
    const originalAdjustment = current?.invoice_adjustment ?? (current ? current.total - amendmentSubtotal(current.items) : 0);
    if (pending) {
      const status = {pending: "در انتظار پاسخ مشتری", accepted: "تأیید مشتری ثبت شد", rejected: "مشتری اصلاحیه را رد کرد"}[pending.status];
      panel.append(element("p", "نسخهٔ " + pending.version.toLocaleString("fa-IR") + " · " + status));
      panel.append(element("p", pending.reason));
      if (!inline) {
        panel.append(element("p", "مبلغ قبلی " + money(pending.previous_total) + " · مبلغ پیشنهادی " + money(pending.total)));
        panel.append(element("p", "فاکتور " + pending.invoice + " · ارسال " + pending.shipping + (pending.address ? " · " + pending.address : "")));
        const lines = element("ul");
        for (const row of pending.items) {
          lines.append(element("li", row.product + " · " + purchaseTypes[row.type] + " · " + row.quantity.toLocaleString("fa-IR") +
            " عدد × " + money(row.unit)));
        }
        panel.append(lines);
      }
      const subtotal = amendmentSubtotal(pending.items);
      if (subtotal !== pending.total) {
        const adjustment = pending.adjustment ?? originalAdjustment;
        const mismatch = subtotal + adjustment !== pending.total;
        panel.append(element("p", "جمع اقلام " + money(subtotal) + (mismatch
          ? " · اختلاف با مبلغ ثبت‌شده " + money(pending.total - subtotal)
          : " · تعدیل فاکتور " + money(adjustment))));
      }
      panel.append(element("p", Object.entries(settlementParts).map(([key, label]) =>
        label + " " + money(pending.settlement[key])).join(" · ")));
      if (pending.status === "accepted") {
        for (const [part, role, label] of [["finance", "finance", "مابه‌التفاوت و تسویه"], ["shipping", "sales", "تغییر ارسال"]]) {
          const done = Boolean(pending.checked?.[part]);
          const note = element("p", label + (done ? " · رسیدگی شد" : " · در انتظار رسیدگی"));
          panel.append(note);
          if (!done && has(role)) {
            const check = button("ثبت رسیدگی " + label, safe(message, async () => {
              await send("check_amendment_" + part, {amendment_id: pending.id});
              note.textContent = label + " · رسیدگی شد";
              check.remove();
              await updateAlerts();
            }));
            panel.append(check);
          }
        }
        if (!pending.checked?.finance || !pending.checked?.shipping) return;
      }
    }
    if (data.can_propose_amendment && has("finance") && !(data.agent_settlement_review && data.can_return)) {
      const authorization = element("details");
      authorization.append(element("summary", "مجوز ترکیب چک و اعتبار برای این سفارش"));
      const fields = group(authorization, "gp-followup-fields");
      const configured = data.amendment_mixed_terms ?? data.amendment_current.settlement;
      const editable = Object.entries(settlementParts).filter(([key]) => key !== "wallet_amount").map(([key, label]) =>
        [key, field(fields, label + " (تومان)", configured[key], true)]);
      authorization.append(element("p", "مبالغ تأییدشده فقط برای اصلاحیهٔ همین سفارش قابل استفاده‌اند."));
      authorization.append(button("ثبت مجوز ترکیب چک و اعتبار", safe(message, async () => {
        const settlement = Object.fromEntries(editable.map(([key, input]) => [key, submittedAmount(input, 0)]));
        const response = await send("approve_amendment_mixed_terms", {
          basis: data.amendment_basis, settlement: {...settlement, wallet_amount: 0},
        });
        panel.remove();
        mountAmendment(requests, response, send, safe, onChange);
        const refreshed = requests.querySelector("[data-amendment-status]");
        if (refreshed) refreshed.textContent = "مجوز مالی ثبت شد. اکنون می‌توانید اصلاحیه را تنظیم کنید.";
      })));
      panel.append(authorization);
    }
    if (!has("sales") || !data.can_propose_amendment) return;
    const editor = element("details");
    editor.append(element("summary", pending?.status === "pending" ? "ویرایش نسخهٔ پیشنهادی" : "ویرایش اقلام و سفارش"));
    editor.dataset.orderAmendmentEditor = "";
    editor.open = Boolean(data.can_approve) || requests.classList.contains?.("gp-preorder-edit");
    panel.append(editor);
    const original = ["pending", "accepted"].includes(pending?.status) ? pending : current;
    const terms = data.amendment_mixed_terms;
    const settlement = terms ?? original.settlement;
    const rows = inline ? orderComparisonTable(editor) : group(editor, "gp-amendment-items");
    const preview = group(editor, "gp-amendment-invoice");
    preview.append(element("h4", "پیش‌نمایش فاکتور پیشنهادی"));
    const invoiceItems = element("ul");
    const invoiceTotal = element("p");
    invoiceTotal.setAttribute("aria-live", "polite");
    preview.append(invoiceItems, invoiceTotal);
    const items = new Map();
    const add = (row, originalIndex) => {
      const before = data.amendment_current.items[originalIndex];
      const item = element(inline ? "tr" : "details");
      if (!inline) item.className = "gp-amendment-item";
      const summary = element("summary");
      const name = element("strong");
      const caption = element("small");
      summary.append(name, caption);
      rows.append(item);
      const line = element("div");
      line.className = "gp-followup-fields gp-amendment-item-fields";
      if (!inline) item.append(summary, line);
      const models = new Set(data.amendment_models ?? []);
      const options = Object.fromEntries(Array.from(models, model => [model, model]));
      if (before?.product && !models.has(before.product)) {
        options[before.product] = before.product + " (مدل فعلی سفارش)";
      }
      const product = choice(line, "مدل دستگاه", options, row.product);
      const quantity = field(line, "تعداد جدید", row.quantity ?? 1, true);
      const unit = field(line, "قیمت واحد جدید (تومان)", row.unit ?? 0, true);
      const type = choice(line, "نوع خرید", purchaseTypes, row.type);
      const comparison = element("p");
      comparison.className = "gp-amendment-comparison";
      line.prepend(comparison);
      const shownAmount = (input, minimum, format) => {
        try { return format(enteredAmount(input, minimum)); }
        catch { return "—"; }
      };
      const count = value => value.toLocaleString("fa-IR") + " عدد";
      const updateSummary = () => {
        name.textContent = product.value || row.product || "قلم جدید";
        const previousCount = before ? count(before.quantity) : "—";
        const previousUnit = before ? money(before.unit) : "—";
        const values = [
          "تعداد: " + previousCount + " ← " + shownAmount(quantity, 1, count),
          "قیمت واحد: " + previousUnit + " ← " + shownAmount(unit, 0, money),
        ];
        caption.textContent = values.join(" · ");
        comparison.textContent = "فعلی و پیشنهادی: " + caption.textContent;
      };
      item.addEventListener("input", () => {
        updateSummary();
        updateInvoice();
      });
      updateSummary();
      const read = () => {
        const model = requiredValue(product, "مدل دستگاه را انتخاب کنید.");
        return {product: model, quantity: submittedAmount(quantity, 1, "تعداد معتبر وارد کنید."),
          unit: submittedAmount(unit, 0), type: requiredValue(type, "نوع خرید را انتخاب کنید."),
          original_index: originalIndex, switch: model === before?.product ? before.switch : ""};
      };
      items.set(item, {read, product, quantity, unit});
      const remove = button("حذف قلم", () => {
        const next = item.nextElementSibling ?? item.previousElementSibling;
        items.delete(item);
        item.remove();
        updateInvoice();
        (next?.querySelector(inline ? "select" : "summary") ?? addItem).focus();
      });
      if (inline) {
        const model = item.insertCell();
        model.append(product.parentElement);
        const options = element("details");
        options.append(element("summary", "نوع خرید و حذف"), type.parentElement, remove);
        model.append(options);
        item.insertCell().textContent = before ? count(before.quantity) : "—";
        item.insertCell().append(quantity.parentElement);
        item.insertCell().textContent = before ? money(before.unit) : "—";
        item.insertCell().append(unit.parentElement);
      } else line.append(remove);
      return item;
    };
    const addItem = button("افزودن قلم", () => {
      const item = add({}, null);
      if (!inline) item.open = true;
      item.querySelector("select").focus();
      updateInvoice();
    });
    original.items.forEach((row, index) => add(row, !original.items_applied && Object.hasOwn(row, "original_index") ? row.original_index : index));
    preview.before(addItem);
    const termsEditor = element("details");
    termsEditor.className = "gp-amendment-terms";
    termsEditor.append(element("summary", "فاکتور، ارسال و مبالغ تسویه"));
    editor.append(termsEditor);
    const fields = group(termsEditor, "gp-followup-fields");
    const invoice = choice(fields, "نوع فاکتور", {"رسمی": "رسمی", "غیررسمی": "غیررسمی"}, original.invoice);
    const shipping = field(fields, "روش ارسال", original.shipping);
    const address = field(fields, "نشانی ارسال", original.address);
    const adjustment = field(fields, "تخفیف یا تعدیل فاکتور (تومان، منفی برای تخفیف)",
      original.adjustment ?? originalAdjustment, true);
    adjustment.inputMode = "text";
    const parts = Object.entries(settlementParts).map(([key, label]) =>
      [key, field(fields, label + " (تومان)", settlement[key], true)]);
    const cash = parts.find(([key]) => key === "cash_amount")[1];
    const otherParts = parts.filter(([key]) => key !== "cash_amount").map(([, input]) => input);
    const cashOnly = !terms && settlement.cash_amount === original.total &&
      otherParts.every(input => Number(input.value) === 0);
    const validAmount = (input, minimum) => {
      try { return enteredAmount(input, minimum); }
      catch { return null; }
    };
    /** Calculate the proposal from complete lines and the explicit invoice adjustment. */
    function updateInvoice() {
      let itemTotal = 0;
      let complete = items.size > 0;
      invoiceItems.replaceChildren();
      for (const {product, quantity, unit} of items.values()) {
        const qty = validAmount(quantity, 1);
        const price = validAmount(unit, 0);
        const lineTotal = qty === null || price === null ? NaN : qty * price;
        if (!product.value || !Number.isSafeInteger(lineTotal) || !Number.isSafeInteger(itemTotal + lineTotal)) {
          complete = false;
          continue;
        }
        itemTotal += lineTotal;
        const line = element("li");
        line.append(element("strong", product.value),
          element("span", qty.toLocaleString("fa-IR") + " عدد × " + money(price)),
          element("span", money(lineTotal)));
        invoiceItems.append(line);
      }
      if (!complete) {
        invoiceTotal.textContent = "مدل، تعداد و قیمت همه اقلام را تکمیل کنید.";
        return null;
      }
      const entered = ascii(adjustment.value).replace(/[٬,\s]/g, "").replace(/^−/, "-");
      const difference = Number(entered);
      const total = itemTotal + difference;
      if (!/^-?[0-9]+$/.test(entered) || !Number.isSafeInteger(difference) ||
          !Number.isSafeInteger(total) || total < 0) {
        invoiceTotal.textContent = "مبلغ تعدیل فاکتور را بررسی کنید.";
        return null;
      }
      if (cashOnly && otherParts.every(input => validAmount(input, 0) === 0)) cash.value = String(total);
      invoiceTotal.textContent = "جمع اقلام " + money(itemTotal) + " · مبلغ نهایی پیشنهادی " + money(total);
      return {total, adjustment: difference};
    }
    adjustment.addEventListener("input", updateInvoice);
    updateInvoice();
    const note = field(editor, "توضیح اصلاحیه برای مشتری");
    let retry = null;
    const saveStatus = element("p");
    saveStatus.setAttribute("role", "status");
    editor.append(button("ارسال اصلاحیه به اپ مشتری", safe(saveStatus, async () => {
      saveStatus.textContent = "";
      const invoiceItems = Array.from(items.values(), item => item.read());
      if (!invoiceItems.length) throw new Error("حداقل یک قلم اضافه کنید.");
      const invoiceType = requiredValue(invoice, "نوع فاکتور را انتخاب کنید.");
      if (current.shipping) requiredValue(shipping, "روش ارسال را وارد کنید.");
      requiredValue(note, "توضیح اصلاحیه را وارد کنید.");
      const invoiceAmounts = updateInvoice();
      if (!invoiceAmounts) invalidField(adjustment, invoiceTotal.textContent);
      const proposal = {
        invoice: invoiceType, shipping: shipping.value, address: address.value, ...invoiceAmounts,
        settlement: Object.fromEntries(parts.map(([key, input]) => [key, submittedAmount(input, 0)])),
        items: invoiceItems,
      };
      if (Object.values(proposal.settlement).reduce((sum, amount) => sum + amount, 0) !== proposal.total) {
        termsEditor.open = true;
        throw new Error("مبالغ تسویه را با مبلغ نهایی پیشنهادی برابر کنید.");
      }
      const signature = JSON.stringify([proposal, note.value]);
      if (retry?.signature !== signature) retry = {signature, key: requestId()};
      const response = await send("propose_amendment", {
        request_id: retry.key, basis: data.amendment_basis, note: note.value, proposal,
      });
      panel.remove();
      mountAmendment(requests, response, send, safe, onChange);
      if (typeof refresh === "function") await refresh();
      onChange?.();
      await updateAlerts();
    })), saveStatus);
  }

  const allowed = () => typeof has === "function" && (has("finance") || has("sales"));

  /** Return the drawer tab only for staff who can follow up on orders.
   * @returns {[string, string] | null}
   */
  function requestsTab() {
    return allowed() ? [requestsSection, "درخواست‌ها و تغییرات"] : null;
  }

  function invoiceLink(panel, id) {
    const card = section(panel, "پرداخت فاکتور با ایران‌کیش");
    const status = element("p", "برای فاکتور نقدی پرداخت‌نشده، مبلغ و روش تسویه را در ویرایش سفارش بررسی کنید.");
    status.setAttribute("role", "status");
    const link = element("input");
    link.readOnly = true;
    link.dir = "ltr";
    link.setAttribute("aria-label", "لینک پرداخت ایران‌کیش");
    link.setAttribute('style', 'width:100%');
    const copy = button("کپی لینک پرداخت", async () => {
      try {
        await navigator.clipboard.writeText(link.value);
        copy.textContent = "لینک کپی شد";
      } catch {
        link.focus();
        link.select();
        copy.textContent = "لینک را دستی کپی کنید";
      }
    });
    const send = button("ارسال درخواست پرداخت به اپ مشتری", async () => {
      const url = link.value;
      if (!url || !window.confirm("درخواست پرداخت همین فاکتور به مرکز پیام مشتری ارسال شود؟")) return;
      try {
        const response = await request(endpoint + "/invoice-link", {
          order_id:Number(id), send_attempt:new URL(url).searchParams.get("id"),
        });
        if (link.value === url && response.sent) {
          send.hidden = true;
          status.textContent += response.duplicate ? " · قبلاً ارسال شده" : " · به مرکز پیام مشتری ارسال شد";
        }
      } catch (error) {
        if (link.value === url) status.textContent = error.message;
      }
    });
    let expiry;
    const hide = () => {
      if (expiry) clearTimeout(expiry);
      link.value = "";
      link.hidden = copy.hidden = send.hidden = true;
    };
    hide();
    function paid(receipt) {
      hide();
      create.hidden = recheck.hidden = true;
      status.replaceChildren(element("strong", "پرداخت موفق ایران‌کیش"));
      status.firstElementChild && status.firstElementChild.setAttribute("style","color:#047857");
      if (!receipt) return;
      const digits = value => String(value).replace(/[0-9]/g,d => "۰۱۲۳۴۵۶۷۸۹"[Number(d)]);
      const reference = element("bdi",digits(receipt.reference));
      reference.setAttribute("dir","ltr");
      const date = receipt.at && typeof jalaliDateTime === "function" ? jalaliDateTime(receipt.at) : receipt.at;
      status.append(element("br"),element("span","مبلغ پرداخت‌شده " + money(receipt.amount)),
        element("br"),element("span","شماره پیگیری "),reference);
      if (date) status.append(element("br"),element("span","زمان تأیید " + digits(date)));
    }
    const create = button("دریافت لینک پرداخت", async () => {
      hide();
      check.disabled = recheck.disabled = true;
      status.textContent = "در حال بررسی فاکتور…";
      try {
        const result = await request(endpoint + "/invoice-link", {order_id: Number(id)});
        if (result.paid) {
          paid(result.receipt);
          return;
        }
        const remaining = Number.isInteger(result.valid_for) ? result.valid_for * 1000 : result.expires * 1000 - Date.now();
        if (!/^\/partners\/api\/orders\/irankish\/launch\?id=[a-f0-9]{20}$/.test(result.path)
            || !Number.isSafeInteger(result.amount) || result.amount <= 0 || !(remaining > 0))
          throw new Error("لینک معتبر دریافت نشد.");
        link.value = location.origin + result.path;
        status.textContent = "مبلغ قابل پرداخت " + money(result.amount) + " — معتبر تا " +
          new Date(result.expires * 1000).toLocaleTimeString("fa-IR");
        copy.textContent = "کپی لینک پرداخت";
        link.hidden = copy.hidden = send.hidden = false;
        expiry = setTimeout(() => {
          hide();
          status.textContent = "مهلت لینک تمام شد. دوباره وضعیت فاکتور را بررسی کنید.";
        }, remaining);
      } catch (error) {
        status.textContent = error.message;
      } finally { check.disabled = recheck.disabled = false; }
    });
    const check = button("بررسی فاکتور بدون صدور لینک", async () => {
      create.disabled = recheck.disabled = true;
      status.textContent = "در حال بررسی مبلغ و وضعیت فاکتور…";
      try {
        const info = await request(endpoint + "/invoice-link", {order_id:Number(id), check_only:true});
        if (info.paid) return paid(info.receipt);
        create.hidden = false;
        if (!info.eligible) hide();
        status.textContent = info.eligible ? "مبلغ قابل پرداخت " + money(info.amount) + " است. لینکی صادر نشد."
          : info.reason || "بررسی فاکتور انجام نشد.";
      } catch (error) {
        status.textContent = error.message;
      } finally { create.disabled = recheck.disabled = false; }
    });
    const recheck = button("استعلام مستقیم از ایران‌کیش", async () => {
      hide();
      check.disabled = create.disabled = true;
      status.textContent = "در حال استعلام پرداخت از ایران‌کیش…";
      try {
        const info = await request(endpoint + "/invoice-link", {order_id:Number(id), recheck:true});
        if (info.paid) return paid(info.receipt);
        status.textContent = info.reason || "تأیید پرداخت دریافت نشد.";
      } catch (error) {
        status.textContent = error.message;
      } finally { check.disabled = create.disabled = false; }
    });
    card.append(status, check, recheck, create, link, copy, send);
    // Fetch once on opening the payment tab. A check never creates a bank request.
    if (typeof MutationObserver !== "undefined" && panel.dataset.od2Panel === "payment") {
      const observer = new MutationObserver(inspect);
      function inspect() {
        if (panel.hidden || !panel.isConnected) return;
        observer.disconnect();
        if (!create.disabled && !check.disabled) check.click();
      }
      observer.observe(panel, {attributes:true,attributeFilter:["hidden"]});
      inspect();
    }
  }
  async function mount(root, id, activeSection) {
    window.gpOrderShippingReceipts?.mount(root, id);
    const overviewPanel = root?.querySelector('[data-od2-panel="overview"]');
    if (overviewPanel && !root.classList.contains?.("gp-preorder-detail") &&
        !overviewPanel.querySelector(".gp-order-amendment-summary") && typeof ORD !== "undefined") {
      const order = ORD.find(item => Number(item.id) === Number(id));
      if (order?.invoice_amendment) overviewPanel.insertAdjacentHTML("beforeend", amendmentHtml(order));
    }
    if (!root || !allowed() || root.querySelector("[data-order-followup-mounted]")) return;
    const overview = root.querySelector('[data-od2-panel="overview"]');
    const inline = root.classList.contains?.("gp-preorder-detail");
    const requests = root.querySelector(`[data-od2-panel="${requestsSection}"]`) || overview || element("div");
    const payment = root.querySelector('[data-od2-panel="payment"]') || requests;
    if (!overview) {
      requests.className = "gp-followup-legacy";
      const heading = root.querySelector(".detail-head");
      if (heading) heading.after(requests);
      else root.prepend(requests);
    }
    const correction = section(requests, "درخواست مشتری");
    correction.dataset.orderFollowupMounted = "";
    if (!inline && payment !== requests) invoiceLink(payment, id);
    const credit = has("finance") ? section(payment, "بررسی فیش‌ها") : null;
    if (credit) credit.tabIndex = -1;
    if (credit && overview && !inline) payment.prepend(credit);
    const status = element("p");
    const paymentStatus = credit ? element("p") : null;
    if (paymentStatus) {
      paymentStatus.setAttribute("role", "status");
      credit.append(paymentStatus);
    }
    status.setAttribute("role", "status");
    status.textContent = "در حال دریافت وضعیت سفارش…";
    if (paymentStatus) paymentStatus.textContent = status.textContent;
    correction.append(status);
    function safe(target, action) {
      return async () => {
        try { await action(); } catch (error) {
          if (error.inline) return;
          target.textContent = error.message;
          if (target === status && paymentStatus?.textContent) paymentStatus.textContent = error.message;
        }
      };
    }
    await safe(status, async () => {
      const data = await request(endpoint + "?order_id=" + id);
      if (!root.contains(correction)) return;
      status.textContent = "";
      if (paymentStatus) paymentStatus.textContent = "";
      const send = (action, fields) => request(endpoint, {order_id: id, action, ...fields});
      const review = data.correction;
      const agentReview = data.agent_settlement_review;
      const canApprove = has("sales") && data.can_approve && data.amendment?.status !== "pending";
      const canReturn = data.can_return && review?.status !== "requested" &&
        (has("sales") || (agentReview && has("finance")));
      if (!review && !agentReview && !canReturn && !canApprove) {
        correction.hidden = Boolean(data.order_edit_review || data.can_propose_amendment || data.amendment);
        status.textContent = "درخواستی برای این سفارش ثبت نشده است.";
      }
      if (data.order_edit_review) {
        const edit = section(requests, "بازبینی تغییرات سفارش");
        const record = data.order_edit_review;
        const editedAt = typeof jalaliDateTime === "function" ? jalaliDateTime(record.edited_at) : record.edited_at;
        edit.append(element("p", "ویرایش در مرحلهٔ «" + (record.stage || "ثبت سفارش") + "» · " + editedAt));
        edit.append(element("p", "موارد تغییرکرده: " + record.changed.join("، ")));
        for (const [part, label, role] of [
          ["settlement", "نحوه تسویه", "finance"],
          ["shipping", "نحوه ارسال", "sales"],
        ]) {
          const reviewed = Boolean(record.checked?.[part]);
          const note = element("p", label + (reviewed ? " بررسی شد" : " نیاز به بررسی دارد"));
          edit.append(note);
          if (reviewed || !has(role)) continue;
          const control = button("تأیید بررسی " + label, async () => {
            control.disabled = true;
            try {
              const result = await send("confirm_edited_" + part, {version: record.version});
              const order = typeof ORD !== "undefined" ? ORD.find(item => Number(item.id) === Number(id)) : null;
              if (order) order.order_edit_review = result.order_edit_review;
              if (typeof renderActiveCore === "function") renderActiveCore();
              control.remove();
              note.textContent = label + " بررسی شد";
              await updateAlerts();
            } catch (error) {
              control.disabled = false;
              note.textContent = error.message;
            }
          });
          edit.append(control);
        }
      }
      const editing = inline ? group(requests, "gp-preorder-edit") : requests;
      if (inline) editing.hidden = true;
      const reloadQueueOrder = () => {
        if (!inline || !root.contains(correction)) return;
        delete root.dataset.orderId;
        renderPreorders();
      };
      mountAmendment(editing, data, send, safe, reloadQueueOrder);
      if (amendmentToOpen === Number(id)) {
        amendmentToOpen = null;
        const editor = requests.querySelector("[data-order-amendment-editor]");
        if (editor) {
          editor.open = true;
          editor.querySelector("summary").focus();
        } else if (!data.amendment) {
          correction.hidden = false;
          status.textContent = "فرم اصلاحیه برای این سفارش در دسترس نیست.";
        }
      }
      let agentStep;
      let agentAmounts;
      let agentReturnForm;
      const approve = async () => {
        await request("/api/customer-order/approve", {id: Number(id), total: data.estimated_total});
        agentReturnForm?.remove();
        if (!inline && typeof window.closeOrderDetails === "function") window.closeOrderDetails();
        if (typeof refresh === "function") await refresh();
        renderPreorders();
        if (typeof toast === "function") toast("سفارش تأیید شد و به سفارش‌ها منتقل شد.");
      };
      const decisions = inline ? root.querySelector(".gp-preorder-decisions") : null;
      if (decisions && has("admin") && typeof window.adminCancelOrder === "function") {
        const cancel = button("لغو سفارش", safe(status, async () => {
          await window.adminCancelOrder(Number(id));
          renderPreorders();
        }));
        cancel.className = "danger";
        decisions.append(cancel);
      }
      const approveButton = (target, label) => {
        const control = button(inline ? "تأیید سفارش" : label, safe(status, approve));
        if (decisions) {
          control.dataset.gpQueueApprove = "";
          decisions.prepend(control);
        } else target.append(control);
      };
      if (agentReview) {
        correction.querySelector("h4").textContent = "تسویهٔ عامل فروش";
        correction.classList.add("gp-agent-settlement");
        agentStep = group(correction, "gp-agent-step");
        agentAmounts = group(correction, "gp-agent-amounts");
        renderAgentStep(data);
        if (agentReview.reason) correction.append(element("p", "درخواست مشتری: " + agentReview.reason));
        if (review?.reason) correction.append(element("p", "توضیح ارسالی به مشتری: " + review.reason));
      } else {
        if (canApprove) {
          correction.querySelector("h4").textContent = "تصمیم درباره سفارش";
          approveButton(correction, "تأیید کل سفارش");
        }
        if (review?.reason) correction.append(element("p", review.reason));
        if (review?.status === "requested") {
          correction.append(element("p", "در انتظار اصلاح و ارسال مجدد از طرف مشتری."));
        }
        if (has("sales") && review?.status === "resubmitted") {
          correction.append(element("p", "مشتری سفارش را دوباره ارسال کرده است."));
          const acknowledge = button("اعلان بررسی شد", safe(status, async () => {
            await send("ack_revision", {version: review.version});
            acknowledge.remove();
            status.textContent = "اعلان بررسی شد.";
            await updateAlerts();
          }));
          correction.append(acknowledge);
        }
      }

      function renderAgentStep(summary) {
        if (!agentStep) return;
        if (decisions) decisions.querySelector("[data-gp-queue-approve]")?.remove();
        agentStep.replaceChildren();
        agentAmounts.replaceChildren();
        for (const [part, label] of Object.entries(settlementParts)) {
          const amount = (summary.correction?.settlement_amounts ?? summary.agent_settlement_amounts)?.[part] ?? 0;
          if (!amount) continue;
          const item = group(agentAmounts, "gp-agent-amount");
          item.append(element("span", label), element("strong", money(amount)));
        }
        const updateStep = (state, title, text) => {
          agentStep.dataset.state = state;
          agentStep.append(element("strong", title), element("p", text));
        };
        if (summary.agent_cash_pending) {
          const remaining = summary.initial_payment?.cash_remaining;
          updateStep("pending", "در انتظار تأیید واریز", remaining
            ? money(remaining) + " از واریز سفارش هنوز تأیید نشده است."
            : "امور مالی باید واریز سفارش را بررسی و تأیید کند.");
          if (credit) {
            agentStep.append(button("بررسی واریز", () => {
              root.querySelector('[data-od2-tab="payment"]')?.click();
              if (inline) payment.open = true;
              credit.focus();
            }));
          }
        } else if (summary.agent_final_review) {
          updateStep("ready", "آمادهٔ تأیید نهایی", "مشتری سفارش را دوباره ارسال کرده است.");
          if (has("sales") && summary.amendment?.status !== "pending") {
            approveButton(agentStep, "تأیید نهایی سفارش");
          }
        } else if (summary.correction?.status === "requested") {
          updateStep("pending", "در انتظار ارسال مشتری", "شرایط تسویه برای مشتری ارسال شد.");
        } else if (summary.can_return) {
          updateStep("pending", "در انتظار تصمیم شرکت", "اقلام و شرایط تسویه را بررسی کنید.");
          if (canApprove) approveButton(agentStep, "تأیید کل سفارش");
        } else if (summary.correction?.status === "resubmitted") {
          updateStep("ready", "شرایط تسویه ثبت شده است", "");
        } else {
          updateStep("ready", "شرایط تسویه", "وضعیت سفارش را در همین صفحه بررسی کنید.");
        }
      }

      if (canReturn) {
        const form = element("details");
        if (agentReview) agentReturnForm = form;
        const caption = agentReview
          ? (review?.status === "resubmitted" ? "تغییر شرایط تسویه" : "بررسی شرایط و ارسال")
          : "ارسال درخواست اصلاح به مشتری";
        form.append(element("summary", caption));
        (inline ? editing : correction).append(form);
        const fields = group(form, "gp-followup-fields");
        let approvedTerms = data.amendment_mixed_terms;
        const amounts = agentReview ? Object.entries(settlementParts)
          .map(([key, label]) => [key, field(fields, label + " (تومان)", (approvedTerms ?? data.agent_settlement_amounts)?.[key] ?? 0, true)]) : [];
        const reason = has("sales") ? field(form, agentReview ? "توضیح برای مشتری" : "علت بازگشت سفارش") : null;
        const key = requestId();
        const actions = group(form, "gp-followup-actions");
        const formStatus = element("p");
        formStatus.setAttribute("role", "status");
        form.append(formStatus);
        const getAmounts = (submit = false) => Object.fromEntries(amounts.map(([part, input]) =>
          [part, submit ? submittedAmount(input, 0) : enteredAmount(input, 0)]));
        const needApproval = terms => terms.check_amount > 0 && terms.credit_amount > 0 &&
          !Object.keys(settlementParts).every(part => terms[part] === approvedTerms?.[part]);
        const label = agentReview ? "ارسال شرایط به مشتری" : "بازگشت به مشتری";
        if (has("sales")) {
          actions.append(button(label, safe(formStatus, async () => {
            const payload = {request_id: key, note: requiredValue(reason, "دلیل اصلاح سفارش را وارد کنید.")};
            if (agentReview) {
              payload.settlement_amounts = getAmounts(true);
              if (needApproval(payload.settlement_amounts)) {
                throw new Error("برای ترکیب چک و اعتبار، ابتدا مجوز مالی همین مبالغ را ثبت کنید.");
              }
            }
            const result = await send("return", payload);
            if (agentReview) {
              form.remove();
              renderAgentStep(result);
            } else {
              form.remove();
              status.textContent = "درخواست اصلاح ارسال شد. در انتظار ارسال مجدد مشتری.";
            }
            if (typeof refresh === "function") await refresh();
            reloadQueueOrder();
            await updateAlerts();
          })));
        }
        if (agentReview && has("finance")) {
          let basis = data.amendment_basis;
          const approval = button("ثبت مجوز چک و اعتبار", safe(formStatus, async () => {
            const result = await send("approve_amendment_mixed_terms", {basis, settlement: getAmounts(true)});
            basis = result.amendment_basis;
            approvedTerms = result.amendment_mixed_terms;
            formStatus.textContent = "مجوز مالی این مبالغ ثبت شد.";
            approval.hidden = true;
          }));
          const showApproval = () => {
            try { approval.hidden = !needApproval(getAmounts()); }
            catch { approval.hidden = true; }
          };
          fields.addEventListener("input", showApproval);
          actions.prepend(approval);
          showApproval();
        }
      }
      if (decisions && editing.childElementCount) {
        if (!editing.querySelector("[data-order-amendment-editor]")) {
          const correctionForm = editing.querySelector("details");
          if (correctionForm) correctionForm.open = true;
        }
        const edit = button(has("sales") ? "اصلاح سفارش" : "بررسی شرایط", () => {
          editing.hidden = !editing.hidden;
          if (overview && editing.querySelector("[data-order-amendment-editor]")) {
            overview.hidden = !editing.hidden;
          }
          edit.setAttribute("aria-expanded", String(!editing.hidden));
        });
        edit.classList.add("gp-preorder-edit-button");
        edit.setAttribute("aria-expanded", "false");
        decisions.append(edit);
      }
      if (!overview && activeSection === requestsSection) requests.scrollIntoView({block: "nearest"});
      if (!credit) return;
      const content = group(credit, "gp-followup-list");
      const creditStatus = paymentStatus;
      const update = async (action, payload) => {
        const result = await send(action, payload);
        showPayments(result);
        renderAgentStep(result);
        updateSettlement(result);
        creditStatus.textContent = "نتیجه ثبت شد.";
        await updateAlerts();
      };
      const proofFiles = new Map();
      const loadProof = proof => {
        const token = proof.proof_token;
        if (!proofFiles.has(token)) proofFiles.set(token, proofFile(id, proof).catch(error => {
          proofFiles.delete(token);
          throw error;
        }));
        return proofFiles.get(token);
      };
      const showPayments = summary => {
        const receipts = summary.proofs ?? [];
        const repayments = summary.repayments ?? [];
        content.replaceChildren();
        const initial = summary.initial_payment;
        if (initial?.cash_required > 0) {
          const totals = group(content, "gp-agent-amounts");
          for (const [label, value] of [
            ["سهم واریز", initial.cash_required],
            ["تأییدشده", initial.cash_confirmed],
            ["ماندهٔ تأییدنشده", initial.cash_remaining],
          ]) {
            const item = group(totals, "gp-agent-amount");
            item.append(element("span", label), element("strong", money(value)));
          }
          if (initial.cash_remaining > 0 && !receipts.some(proof => proof.kind === "cash")) {
            content.append(element("p", "فیش واریز در این سفارش موجود نیست. برای بررسی، رسید همان واریز را از مشتری بگیرید."));
          }
        }
        const refund = summary.cancellation;
        if (refund?.destination === "refund") {
          const block = section(content, "بازگشت وجه سفارش");
          block.append(element("p", money(refund.amount) + " · " +
            (refund.status === "completed" ? "واریز شد" : "در انتظار واریز")));
          if (refund.status === "pending") {
            const reference = field(group(block, "gp-followup-fields"), "مرجع واریز");
            group(block, "gp-followup-actions").append(button("ثبت بازگشت وجه", safe(creditStatus, () =>
              update("complete_refund", {reference: reference.value}))));
          } else if (refund.reference) {
            block.append(element("p", refund.reference));
          }
        }
        if (receipts.length) {
          const documents = section(content, "مدارک پرداخت هنگام سفارش");
          for (const [index, proof] of receipts.entries()) {
            if (proof.kind === "check") {
              const block = section(documents, "چک " + (index + 1).toLocaleString("fa-IR"));
              showProof(block, proof, "نمایش چک", new Set(), safe, creditStatus, loadProof);
              continue;
            }
            const block = section(documents, "فیش سفارش " + (index + 1).toLocaleString("fa-IR"));
            const review = proof.review ?? {};
            receiptCard(block, {proofs: [proof], review, initialToken: proof.proof_token, safe, creditStatus, update, loadProof});
          }
        }
        if (summary.credit_amount > 0 || repayments.length) {
          const repaymentsSection = section(content, "بازپرداخت اعتبار");
          repaymentsSection.append(element("p", "ماندهٔ اعتباری سفارش " + money(summary.outstanding)));
          for (const [index, item] of repayments.entries()) {
            const block = section(repaymentsSection, "فیش بازپرداخت " + (index + 1).toLocaleString("fa-IR"));
            receiptCard(block, {proofs: item.proofs ?? [], review: item, safe, creditStatus, update, loadProof});
          }
          if (summary.outstanding > 0 && (!summary.initial_payment || summary.can_submit)) {
            const manual = section(repaymentsSection, "ثبت دستی تسویهٔ تأییدشده");
            const fields = group(manual, "gp-followup-fields");
            const amount = field(fields, "مبلغ (تومان)", "", true);
            const note = field(fields, "توضیحات تسویه");
            const key = requestId();
            group(manual, "gp-followup-actions").append(button("ثبت تسویه", safe(creditStatus, () =>
              update("manual", {request_id: key, amount: submittedAmount(amount, 1), note: note.value}))));
          }
        }
        if (!content.children.length) content.append(element("p", "هنوز فیشی برای این سفارش ثبت نشده است."));
      };
      showPayments(data);
      if (overview && (data.proofs?.length || data.repayments?.length || data.credit_amount > 0)) {
        const actions = root.querySelector(".od2-header-actions");
        if (actions) {
          const jump = element("button", "بررسی فیش‌ها");
          jump.type = "button";
          jump.className = "btn2";
          jump.dataset.od2Jump = "payment";
          actions.prepend(jump);
        }
      }
      if (!overview && activeSection === "payment") credit.scrollIntoView({block: "nearest"});
    })();
  }
  const shell = document.getElementById("app");
  const trigger = document.getElementById("gpOrderAlerts");
  const badge = document.getElementById("gpOrderAlertsCount");
  const dialog = document.getElementById("gpOrderAlertsDialog");
  const list = document.getElementById("gpOrderAlertsList");
  const message = document.getElementById("gpOrderAlertsStatus");
  let incoming = null;

  async function openAlert(entry) {
    const id = Number(entry.order_id);
    if (!Number.isSafeInteger(id) || id < 1) return;
    if (typeof ORD !== "undefined" && !ORD.some(order => Number(order.id) === id)) {
      if (typeof refresh === "function") await refresh();
      if (!ORD.some(order => Number(order.id) === id)) throw new Error("این سفارش در فهرست قابل دسترسی نیست.");
    }
    if (typeof window.openOrderDetails !== "function") throw new Error("جزئیات سفارش در دسترس نیست.");
    dialog.close();
    try {
      await window.openOrderDetails(id, "payment");
      if (entry.kind === "irankish_paid") {
        await request(endpoint + "/invoice-link", {order_id:id, ack_paid:true});
        await updateAlerts();
      }
    }
    catch (error) { dialog.showModal(); throw error; }
  }

  async function updateAlerts() {
    if (!shell || !trigger || !badge || !dialog || !list || !message) return;
    const visible = !shell.classList.contains("hidden") && typeof has === "function" && has("finance");
    trigger.hidden = !visible;
    if (!visible) {
      if (dialog.open) dialog.close();
      badge.hidden = true;
      list.replaceChildren();
      message.textContent = "";
      return;
    }
    if (incoming) return incoming;
    const session = typeof ME === "undefined" ? null : ME;
    incoming = (async () => {
      try {
        const result = await request(endpoint + "/alerts?scope=payments");
        if (typeof ME !== "undefined" && ME !== session) return;
        const entries = result.items ?? [];
        const count = Number(result.count) || 0;
        badge.textContent = count.toLocaleString("fa-IR");
        badge.hidden = count === 0;
        trigger.setAttribute("aria-label", count ? `اعلان‌های سفارش، ${badge.textContent} مورد` : "اعلان‌های سفارش");
        message.textContent = entries.length ? "" : "اعلان تازه‌ای برای بررسی وجود ندارد.";
        list.replaceChildren(...entries.map(entry => {
          const label = {irankish_paid: "پرداخت موفق ایران‌کیش", credit_proof: "فیش واریز اعتباری", refund: "بازگشت وجه"}[entry.kind] ?? "اعلان مالی";
          const row = element("li");
          row.append(button(label + " · " + entry.number, async () => {
            try { await openAlert(entry); } catch (error) { message.textContent = error.message; }
          }));
          return row;
        }));
      } catch (error) {
        if (typeof ME === "undefined" || session === ME) message.textContent = error.message;
      }
    })();
    try { await incoming; } finally { incoming = null; }
  }

  if (shell && trigger && dialog) {
    trigger.addEventListener("click", () => {
      if (!dialog.open) dialog.showModal();
      updateAlerts();
    });
    dialog.addEventListener("click", event => { if (event.target === dialog) dialog.close(); });
    new MutationObserver(() => updateAlerts()).observe(shell, {attributes: true, attributeFilter: ["class"]});
    updateAlerts();
  }
  const preorderStatus = {
    "در انتظار تأیید": "در انتظار بررسی",
    "نیازمند اصلاح": "در انتظار اصلاح مشتری",
  };
  const approvalQueueLabel = "سفارشات در انتظار تأیید";

  /** Identify live customer preorders without moving staff-entered orders. */
  function isPreorder(order) {
    return !order.deleted && order.status !== "لغو شد" && Number(order.customer_id) > 0 &&
      ["", "customer"].includes(order.source ?? "") && Object.hasOwn(preorderStatus, order.approval_status);
  }

  let selectedOrder = null;
  const queueId = "gpPreorders";

  /** Use the same column order for the comparison and editable invoice. */
  function orderComparisonTable(parent) {
    const host = group(parent, "gp-preorder-table-wrap");
    const table = element("table");
    const head = table.createTHead().insertRow();
    for (const label of ["مدل دستگاه", "تعداد فعلی", "تعداد پیشنهادی", "قیمت واحد فعلی", "قیمت واحد پیشنهادی"]) {
      const cell = element("th", label);
      cell.scope = "col";
      head.append(cell);
    }
    host.append(table);
    return table.createTBody();
  }

  /** Render a read-only selection and reuse the order editor for approval and corrections. */
  function showQueueOrder(detail, order) {
    detail.replaceChildren();
    detail.dataset.orderId = order ? String(order.id) : "";
    if (!order) {
      detail.append(element("p", "سفارشی برای نمایش وجود ندارد."));
      return;
    }
    const header = group(detail, "gp-preorder-heading");
    const heading = element("h3", "سفارش " + (order.number || order.id));
    heading.tabIndex = -1;
    header.append(heading, element("p", order.customer_name));
    const overview = group(detail, "gp-preorder-summary");
    overview.dataset.od2Panel = "overview";
    const invoice = order.invoice_amendment;
    const fields = [invoice?.invoice || order.invoice_type, invoice?.shipping || order.shipping_type].filter(Boolean);
    if (fields.length) overview.append(element("p", fields.join(" · ")));
    const items = order.purchase_items?.length ? order.purchase_items : order.items ?? [];
    if (items.length) {
      overview.append(element("h4", "اقلام سفارش"));
      const body = orderComparisonTable(overview);
      const seen = new Set();
      const appendLine = (before, after) => {
        const row = body.insertRow();
        const price = line => line ? money(line.unit_price ?? line.price ?? 0) : "—";
        const quantity = line => line ? Number(line.qty).toLocaleString("fa-IR") : "—";
        const name = after?.product ?? before?.product ?? before?.name;
        for (const label of [name, quantity(before), quantity(after), price(before), price(after)]) {
          row.insertCell().textContent = label;
        }
      };
      (invoice?.items ?? items).forEach((after, position) => {
        const index = Object.hasOwn(after, "original_index") ? after.original_index : position;
        if (index !== null) seen.add(index);
        appendLine(items[index], after);
      });
      items.forEach((before, index) => { if (!seen.has(index)) appendLine(before, null); });
    }
    const baseTotal = Number(order.approved_total || order.estimated_total || 0);
    const totals = group(overview, "gp-preorder-totals");
    totals.append(element("span", "جمع فعلی " + money(baseTotal)),
      element("strong", "جمع پیشنهادی " + money(invoice?.total ?? baseTotal)));
    group(detail, "gp-preorder-decisions");
    const requests = group(detail, "gp-preorder-requests");
    requests.dataset.od2Panel = requestsSection;
    if (has("finance")) {
      const payment = element("details");
      payment.dataset.od2Panel = "payment";
      payment.append(element("summary", "پرداخت و مدارک"));
      detail.append(payment);
    }
    if (window.gpOrderShippingReceipts) {
      const shipping = element("details");
      shipping.append(element("summary", "رسیدهای ارسال"));
      const receipts = group(shipping, "gp-preorder-receipts");
      receipts.dataset.od2Panel = "shipping";
      detail.append(shipping);
    }
    mount(detail, order.id, requestsSection);
  }

  /** Refresh the separate menu page from the same order snapshot as the Orders list. */
  function renderPreorders() {
    const ordersPage = document.getElementById("orders");
    const orderGroup = document.querySelector(".topnav #gpOrders");
    const orderNav = orderGroup?.querySelector(".nav-submenu") ?? document.querySelector('.topnav [data-tab="orders"]');
    if (!ordersPage || !orderNav) return;
    let control = document.getElementById("gpPreordersButton");
    let panel = document.getElementById(queueId);
    if (!allowed()) {
      control?.remove();
      panel?.remove();
      selectedOrder = null;
      return;
    }
    if (!control) {
      control = button("", async () => {
        if (!allowed()) return;
        show(queueId);
        renderPreorders();
        if (typeof setSidebar === "function") setSidebar(false);
        try { if (typeof refresh === "function") await refresh(); }
        catch (error) { panel.querySelector("[role='status']").textContent = error.message; }
      });
      control.id = "gpPreordersButton";
      control.dataset.tab = queueId;
      control.setAttribute("aria-controls", queueId);
      const icon = element("span", "⌛");
      icon.className = "gp-menu-icon";
      icon.setAttribute("aria-hidden", "true");
      const label = element("span", approvalQueueLabel);
      label.className = "gp-menu-text";
      control.append(icon, label);
    }
    if (orderGroup && orderNav.parentElement === orderGroup) {
      const preceding = orderNav.querySelector('[data-tab="neworder"]') ?? orderNav.querySelector('[data-tab="orders"]');
      if (preceding && preceding.nextElementSibling !== control) preceding.after(control);
      else if (control.parentElement !== orderNav) orderNav.append(control);
    } else if (control.previousElementSibling !== orderNav) orderNav.after(control);
    if (!panel) {
      panel = element("section");
      panel.id = queueId;
      panel.className = "tab hidden";
      const header = group(panel, "gp-preorder-toolbar");
      header.append(element("h2", approvalQueueLabel));
      const search = element("input");
      search.type = "search";
      search.placeholder = "شماره سفارش یا نام مشتری";
      search.setAttribute("aria-label", "جست‌وجوی سفارش");
      search.addEventListener("input", renderPreorders);
      header.append(search);
      const message = element("p");
      message.setAttribute("role", "status");
      panel.append(message);
      const layout = group(panel, "gp-preorder-layout");
      group(layout, "gp-preorder-list");
      group(layout, "gp-preorder-detail");
      ordersPage.after(panel);
    }
    const orders = typeof ORD === "undefined" ? [] : ORD.filter(isPreorder).reverse();
    control.querySelector(".gp-menu-text").textContent = "در انتظار تأیید (" + orders.length.toLocaleString("fa-IR") + ")";
    if (panel.classList.contains("hidden")) return;
    const query = ascii(panel.querySelector("input").value.trim()).toLowerCase();
    const visible = orders.filter(order => ascii([order.number, order.customer_name].join(" ")).toLowerCase().includes(query));
    if (!visible.some(order => Number(order.id) === selectedOrder)) {
      selectedOrder = visible.length ? Number(visible[0].id) : null;
    }
    const list = panel.querySelector(".gp-preorder-list");
    const detail = panel.querySelector(".gp-preorder-detail");
    list.replaceChildren();
    for (const order of visible) {
      const pick = button("", () => {
        selectedOrder = Number(order.id);
        renderPreorders();
        detail.querySelector("h3")?.focus();
      });
      pick.className = "gp-preorder-row";
      pick.setAttribute("aria-pressed", String(Number(order.id) === selectedOrder));
      const customer = [order.number, order.customer_name].filter(Boolean).join(" · ");
      const amendment = Object.values(order.amendments ?? {}).at(-1);
      let stage = preorderStatus[order.approval_status];
      if (amendment?.status === "pending") stage = "در انتظار پاسخ مشتری به اصلاحیه";
      else if (order.customer_correction?.status === "resubmitted" && order.approval_status === "در انتظار تأیید") {
        stage = "ارسال مجدد مشتری · در انتظار بررسی";
      }
      pick.append(element("strong", customer), element("span", stage));
      const count = (order.invoice_amendment?.items ?? order.purchase_items ?? order.items ?? []).length;
      const total = order.invoice_amendment?.total ?? order.estimated_total;
      pick.append(element("small", count.toLocaleString("fa-IR") + " قلم · " + money(total ?? 0)));
      list.append(pick);
    }
    if (detail.dataset.orderId !== (selectedOrder === null ? "" : String(selectedOrder))) {
      showQueueOrder(detail, visible.find(order => Number(order.id) === selectedOrder));
    }
  }

  if (typeof window.canViewTab === "function") {
    const canView = window.canViewTab;
    window.canViewTab = function (tab) {
      return tab === queueId ? allowed() : canView.apply(this, arguments);
    };
  }
  const legacyEdit = window.openOrderEdit;
  if (typeof legacyEdit === "function") {
    window.openOrderEdit = async function (id) {
      const order = typeof ORD === "undefined" ? null : ORD.find(item => Number(item.id) === Number(id));
      const customerPurchase = Number(order?.customer_id) > 0 && order?.purchase_items?.length > 0 &&
        ["", "customer"].includes(order.source ?? "customer");
      const separatePrices = order?.items?.some(item => item.purchase_lines?.length > 1);
      if (!(customerPurchase || separatePrices) || !has("sales") || typeof window.openOrderDetails !== "function") {
        return legacyEdit.call(this, id);
      }
      amendmentToOpen = Number(id);
      try {
        await window.openOrderDetails(id, requestsSection);
      } catch (error) {
        amendmentToOpen = null;
        window.alert(error.message);
      }
    };
  }
  window.gpOrderFollowup = {mount, requestsTab, updateAlerts, settlementHtml, orderItemsHtml, invoiceItemsHtml, statusItemsHtml, renderPreorders,
    showInOrderList: order => !isPreorder(order)};
})();
