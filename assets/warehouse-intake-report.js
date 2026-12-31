(() => {
  "use strict";
  const reportId = "gpWarehouseReceipts";
  const number = value => Number(value).toLocaleString("fa-IR");
  const create = (tag, text) => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
  };

  function operationLabel(tag) {
    const labels = {return:"مرجوعی",exchange_in:"تعویض · ورود دستگاه قبلی",exchange_out:"تعویض · خروج جایگزین",
      later_return:"بعداً مرجوع شده",later_exchange:"بعداً تعویض شده"};
    const box = create("span");
    box.style.cssText = "display:block;white-space:normal;overflow-wrap:anywhere;margin-block:5px;font-size:12px;line-height:1.9";
    const pill = create("b", labels[tag.kind] + (tag.qty ? " · " + number(tag.qty) + " دستگاه" : ""));
    pill.style.cssText = "display:inline-block;border-radius:10px;padding:1px 8px;" +
      (tag.kind.includes("exchange") ? "background:#ccfbf1;color:#115e59" : "background:#fef3c7;color:#92400e");
    box.append(pill);
    if (tag.order !== undefined) {
      box.append(" سفارش ", create("bdi",tag.order || "ثبت نشده"));
    }
    box.append(create("span"," — " + (tag.note || "بدون توضیح")));
    return box;
  }
  window.gpExitOperationLabels = tags => (tags || []).map(tag => operationLabel(tag).outerHTML).join("");

  class WarehouseReceipts {
    /** Use the authenticated automation client for the receipt summary and deferred serial lists. */
    constructor(request, list, status) {
      this.request = request;
      this.list = list;
      this.status = status;
    }

    /** Fetch the daily summary when the report opens. */
    async load() {
      const seq = this.seq = (this.seq || 0) + 1;
      const term = this.search.value.trim();
      this.loading = true;
      this.list.setAttribute("aria-busy", "true");
      this.status.textContent = "در حال دریافت رسیدها…";
      try {
        const {days} = await this.request("/api/warehouse/receipts?" + new URLSearchParams({q:term}));
        if (seq !== this.seq) return;
        const fragment = document.createDocumentFragment();
        for (const {day, models} of days) {
          const section = create("section");
          section.className = "gp-receipt-day";
          section.append(create("h3", jalaliDate(day + " 12:00:00") || day));
          const headings=create("div");
          headings.className="gpReceiptColumns";
          headings.append(create("span","مدل دستگاه"),create("span","تعداد"),create("span","تأمین‌کننده"));
          section.append(headings);
          for (const model of models) section.append(this.model(day, model));
          fragment.append(section);
        }
        this.list.replaceChildren(fragment);
        this.status.textContent = days.length ? "" : term ? "رسیدی با این مشخصات پیدا نشد." : "برای انبار عمده رسیدی ثبت نشده است.";
      } catch (error) {
        if (seq === this.seq) this.status.textContent = error.message;
      } finally {
        if (seq !== this.seq) return;
        this.loading = false;
        this.list.removeAttribute("aria-busy");
      }
    }

    /** Load serials on expansion to keep the report summary small. */
    model(day, {product, quantity, suppliers = [], operations = []}) {
      const row = create("details");
      const summary = create("summary");
      summary.append(create("span", product), create("strong", number(quantity) + " دستگاه"));
      summary.append(create("small", (suppliers.length ? suppliers.join("، ") : "ثبت نشده")));
      for (const tag of operations) summary.firstElementChild.append(operationLabel(tag));
      const body = create("div");
      row.append(summary, body);
      let loaded = false;
      let loading = false;
      row.addEventListener("toggle", async () => {
        if (!row.open || loaded || loading) return;
        loading = true;
        body.setAttribute("aria-busy", "true");
        body.textContent = "در حال دریافت سریال‌ها…";
        try {
          const query = new URLSearchParams({day, model: product});
          const {serials, serial_details = []} = await this.request("/api/warehouse/receipts?" + query);
          const list = create("ul");
          list.className = "gp-receipt-serials";
          for (const [index, serial] of serials.entries()) {
            const item = create("li");
            const code = create("b", serial); code.dir = "ltr";
            const details = serial_details[index];
            const names = details?.serial === serial ? details.suppliers : [];
            item.append(code, create("small", " · تأمین‌کننده: " + (names.length ? names.join("، ") : "ثبت نشده")));
            if (details?.serial === serial && details.operation) item.append(operationLabel(details.operation));
            list.append(item);
          }
          body.replaceChildren(serials.length ? list : create("p", "سریالی برای این رسید ثبت نشده است."));
          loaded = true;
        } catch (error) {
          body.textContent = error.message;
        } finally {
          loading = false;
          body.removeAttribute("aria-busy");
        }
      });
      return row;
    }
  }

  function installReceipts() {
    const menu = document.getElementById("gpReportsItems");
    const sales = menu?.querySelector('[data-tab="salesReports"]');
    const page = document.getElementById("salesReports");
    if (!sales || !page) return;
    const exitLink = document.querySelector('.topnav [data-tab="reports"]');
    if (exitLink) sales.after(exitLink);
    const link = create("button");
    link.type = "button";
    link.dataset.tab = reportId;
    const icon = sales.querySelector(".gp-menu-icon");
    if (icon) link.append(icon.cloneNode(true));
    link.append(create("span", "گزارش رسید انبار"));
    sales.after(link);
    const section = create("section");
    section.id = reportId;
    section.className = "tab hidden gp-receipt-report";
    const header = create("header");
    const reload = create("button", "به‌روزرسانی");
    reload.type = "button";
    reload.className = "btn2";
    header.append(create("h2", "گزارش رسید انبار"), reload);
    const status = create("p");
    status.setAttribute("role", "status");
    const list = create("div");
    section.append(header, status, list);
    page.after(section);

    const legacy = window.canViewTab;
    const allowed = () => has("admin") || has("prep") || has("sales") || has("finance");
    window.canViewTab = function (tab) {
      return tab === reportId ? allowed() : legacy.apply(this, arguments);
    };
    const report = new WarehouseReceipts(url => req(url), list, status);
    const search = create("input");
    search.type = "search";
    search.maxLength = 90;
    search.placeholder = "جست‌وجوی مدل، سریال، تأمین‌کننده، سفارش یا علت";
    search.setAttribute("aria-label",search.placeholder);
    header.after(search);
    report.search = search;
    let timer;
    search.addEventListener("input", () => {
      clearTimeout(timer);
      timer = setTimeout(() => report.load(), 350);
    });
    reload.addEventListener("click", () => report.load());
    link.addEventListener("click", () => {
      if (!allowed()) return;
      show(reportId);
      if (typeof setSidebar === "function") setSidebar(false);
      report.load();
    });
    const app = document.getElementById("app");
    const reports = document.getElementById("gpPortalReportsMenu");
    const visibility = () => {
      link.classList.toggle("hidden", !allowed());
      reports.hidden = !(legacy("salesReports") || legacy("reports") || allowed());
    };
    new MutationObserver(visibility).observe(app, {attributeFilter: ["class"]});
    visibility();
  }

  function groupExitReportDays() {
    const body = document.getElementById("repBody");
    if (!body) return;
    const watch = () => observer.observe(body, {childList: true, subtree: true, attributes: true, attributeFilter: ["style"]});
    const group = () => {
      observer.disconnect();
      for (const header of body.querySelectorAll(".gp-exit-day")) header.remove();
      const days = new Map();
      for (const row of body.rows) {
        if (row.cells.length < 2) continue;
        const day = row.cells[0].textContent.trim();
        if (!days.has(day)) days.set(day, []);
        days.get(day).push(row);
      }
      const content = document.createDocumentFragment();
      for (const [day, rows] of days) {
        const divider = create("tr");
        divider.className = "gp-exit-day";
        divider.hidden = rows.every(row => row.style.display === "none" || row.hidden);
        const label = create("th", day);
        label.colSpan = rows[0].cells.length;
        divider.append(label);
        content.append(divider, ...rows);
      }
      body.append(content);
      watch();
    };
    const observer = new MutationObserver(changes => {
      if (changes.some(change => !change.target.closest(".gp-exit-day"))) group();
    });
    group();
  }

  function deduplicateOrderReturns() {
    const body = document.getElementById("orderDetailBody");
    if (!body) return;
    const reconcile = () => {
      const buttons = [...body.querySelectorAll('button[data-return-action], button[data-gp-order-return], button[onclick*="openOrderReturn("]')];
      const preferred = buttons.find(button => button.hasAttribute("data-gp-order-return")) ?? buttons[0];
      for (const button of buttons) if (button !== preferred) button.remove();
    };
    new MutationObserver(reconcile).observe(body, {childList: true, subtree: true});
    reconcile();
  }

  function installLiveWarehouse() {
    const section = document.getElementById("warehouseDaily");
    const grid = document.getElementById("warehouseLedgerWrap");
    if (!section || !grid) return;
    const nav = document.querySelector('[data-tab="warehouseDaily"]');
    const label = nav?.querySelector(".gp-menu-text") || nav;
    if (label) label.textContent = "لایو انبار";
    for (const title of section.querySelectorAll(".section-title h3, #warehousePrintTitle")) {
      if (title.closest(".card") === grid.closest(".card") || title.id === "warehousePrintTitle") title.textContent = "لایو انبار";
    }
    const card = create("aside");
    card.className = "gp-live-cell";
    card.hidden = true;
    card.setAttribute("role", "status");
    grid.before(card);
    let highlighted;
    let intersection;
    let column = [];
    let rowIndex = 0;
    let columnIndex = 0;
    const inspect = cell => {
      const row = cell?.closest("tbody tr");
      if (!row || !grid.contains(row)) return;
      if (highlighted && highlighted !== row) highlighted.classList.remove("gp-live-row");
      highlighted = row;
      row.classList.add("gp-live-row");
      const table = row.closest("table");
      rowIndex = row.sectionRowIndex;
      columnIndex = cell.cellIndex;
      const header = table.tHead?.rows[0]?.cells[columnIndex];
      for (const previous of column) previous.classList.remove("gp-live-column");
      column = [];
      if (columnIndex) {
        column = [...table.rows].map(item => item.cells[columnIndex]).filter(Boolean);
        for (const entry of column) entry.classList.add("gp-live-column");
      }
      intersection?.classList.remove("gp-live-intersection");
      intersection = cell;
      intersection.classList.add("gp-live-intersection");
      card.hidden = false;
      card.textContent = [row.cells[0].textContent.trim(),
        cell.cellIndex ? "روز " + header?.textContent.trim() : "",
        cell.cellIndex ? "موجودی: " + cell.textContent.trim() : ""].filter(Boolean).join(" · ");
    };
    grid.addEventListener("pointerover", event => inspect(event.target.closest("td")));
    grid.addEventListener("click", event => inspect(event.target.closest("td")));
    grid.tabIndex = 0;
    grid.setAttribute("aria-label", "جدول لایو انبار عمده. برای حرکت بین خانه‌ها از کلیدهای جهت استفاده کنید.");
    grid.addEventListener("keydown", event => {
      const direction = {ArrowDown: [1, 0], ArrowUp: [-1, 0], ArrowLeft: [0, 1], ArrowRight: [0, -1]}[event.key];
      const rows = grid.querySelectorAll("tbody tr");
      if (!direction || !rows.length) return;
      event.preventDefault();
      rowIndex = Math.max(0, Math.min(rows.length - 1, rowIndex + direction[0]));
      columnIndex = Math.max(0, Math.min(rows[rowIndex].cells.length - 1, columnIndex + direction[1]));
      const cell = rows[rowIndex].cells[columnIndex];
      inspect(cell);
      cell.scrollIntoView({block: "nearest", inline: "nearest"});
    });
  }

  function installModalLayout() {
    const body = document.getElementById("modalbody");
    const shell = document.getElementById("modal");
    if (!body || !shell) return;
    const box = body.closest(".modalbox");
    if (!box) return;
    box.setAttribute("role", "dialog");
    box.setAttribute("aria-modal", "true");
    box.tabIndex = -1;
    const update = () => {
      const heading = body.querySelector("h2,h3");
      if (heading) {
        if (!heading.id) heading.id = "gpModalTitle";
        box.setAttribute("aria-labelledby", heading.id);
      } else {
        box.removeAttribute("aria-labelledby");
      }
      if (!body.querySelector("#pst")) return;
      for (const details of body.querySelectorAll("details")) {
        const label = details.querySelector(":scope > summary")?.textContent.trim();
        if (label?.includes("خارج از انبار")) details.remove();
      }
      for (const field of body.querySelectorAll('input[id^="sf_"], input[id^="imei_"], input[id^="scan_"], button[onclick^="importOrderSerials("], button[onclick^="scanSerial("]')) {
        if (!body.contains(field)) continue;
        const group = field.closest(".grid, .toolbar");
        if (group && group.querySelector('button[onclick^="scanSerial("]') &&
            !group.querySelector('button[onclick*="Warehouse"]')) {
          const label = group.previousElementSibling;
          if (label?.textContent.includes("خارج از مخزن")) label.remove();
          group.remove();
        } else field.remove();
      }
    };
    new MutationObserver(update).observe(body, {childList: true});
    let opener;
    const focusable = () => [...box.querySelectorAll('button:not(:disabled), input:not(:disabled):not([type="hidden"]), select:not(:disabled), textarea:not(:disabled), a[href], summary, [tabindex="0"]')]
      .filter(node => node.getClientRects().length);
    new MutationObserver(() => {
      if (shell.classList.contains("hidden")) {
        if (opener?.isConnected) opener.focus();
        opener = null;
      } else if (!opener) {
        opener = document.activeElement;
        if (!box.contains(opener)) box.focus();
      }
    }).observe(shell, {attributeFilter: ["class"]});
    shell.addEventListener("keydown", event => {
      if (event.key === "Escape" && !body.querySelector('[aria-busy="true"]')) {
        event.preventDefault();
        closeModal();
      }
      if (event.key !== "Tab") return;
      const controls = focusable();
      const first = controls[0];
      const last = controls.at(-1);
      if (document.activeElement === box || (event.shiftKey ? document.activeElement === first : document.activeElement === last)) {
        event.preventDefault();
        ((event.shiftKey ? last : first) || box).focus();
      }
    });
    update();
  }

  document.addEventListener("DOMContentLoaded", () => {
    installReceipts();
    groupExitReportDays();
    deduplicateOrderReturns();
    installLiveWarehouse();
    installModalLayout();
  });
})();
