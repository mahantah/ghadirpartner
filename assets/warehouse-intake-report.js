(() => {
  "use strict";
  const reportId = "gpWarehouseReceipts";
  const number = value => Number(value).toLocaleString("fa-IR");
  const create = (tag, text) => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
  };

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

    model(day, {product, quantity, suppliers = []}) {
      const row = create("button");
      row.type = "button";
      row.className = "gpSerialRow";
      row.setAttribute("aria-haspopup", "dialog");
      row.title = "مشاهده سریال‌ها";
      row.append(create("span", product), create("strong", number(quantity) + " دستگاه"),
        create("small", suppliers.length ? suppliers.join("، ") : "ثبت نشده"));
      row.onclick = () => this.openSerials(day, product);
      return row;
    }

    async openSerials(day, product) {
      const dialog = create("dialog");
      dialog.id = "gpReceiptSerialDialog";
      dialog.dir = "rtl";
      dialog.setAttribute("aria-labelledby","gpSerialTitle");
      const header = create("header");
      const title = create("h3", "سریال‌های " + product);
      title.id = "gpSerialTitle";
      const close = create("button", "بستن");
      close.type = "button";
      close.onclick = () => dialog.close();
      header.append(title,close);
      const status = create("div", "در حال دریافت سریال‌ها…");
      status.setAttribute("role","status");
      dialog.append(header,create("small",jalaliDate(day + " 12:00:00") || day),status);
      document.body.append(dialog);
      dialog.onclose = () => dialog.remove();
      dialog.showModal();
      try {
        const query = new URLSearchParams({day,model:product});
        const {serials,serial_details = []} = await this.request("/api/warehouse/receipts?" + query);
        if (!dialog.open) return;
        if (!serials.length) {
          status.textContent = "سریالی برای این رسید ثبت نشده است.";
          return;
        }
        const search = create("input");
        search.type = "search";
        search.placeholder = "جست‌وجوی سریال یا تأمین‌کننده";
        search.setAttribute("aria-label",search.placeholder);
        const list = create("ul");
        list.tabIndex = 0;
        list.setAttribute("aria-label","فهرست سریال‌ها");
        const footer = create("footer");
        const prev = create("button","قبلی");
        const next = create("button","بعدی");
        prev.type = next.type = "button";
        footer.append(prev,next);
        dialog.append(search,list,footer);
        const normalize = value => value.toLowerCase().replace(/[۰-۹٠-٩]/g,d=>String(d.charCodeAt(0)%16));
        const rows = serials.map((serial,i)=>{
          const detail = serial_details[i];
          const supplier = (detail?.serial === serial && detail.suppliers?.join("، ")) || "ثبت نشده";
          return {serial,supplier,key:normalize(serial+" "+supplier)};
        });
        let matches = rows, start = 0;
        const size = 100;
        function render() {
          const end = Math.min(start+size,matches.length);
          status.textContent = matches.length ? number(start+1)+" تا "+number(end)+" از "+number(matches.length)+" سریال" : "نتیجه‌ای پیدا نشد.";
          footer.hidden = matches.length <= size;
          prev.disabled = start === 0;
          next.disabled = end === matches.length;
          list.replaceChildren(...matches.slice(start,end).map(({serial,supplier})=>{
            const item = create("li");
            const code = create("bdi",serial);
            code.dir = "ltr";
            item.append(code,create("small","تأمین‌کننده: "+supplier));
            return item;
          }));
          list.scrollTop = 0;
        }
        prev.onclick = () => {start -= size; render();};
        next.onclick = () => {start += size; render();};
        search.oninput = () => {
          const term = normalize(search.value.trim());
          matches = term ? rows.filter(row=>row.key.includes(term)) : rows;
          start = 0;
          render();
        };
        render();
      } catch (error) {
        status.textContent = error.message || "دریافت سریال‌ها انجام نشد.";
      }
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
    search.placeholder = "جست‌وجوی مدل، سریال یا تأمین‌کننده";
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
