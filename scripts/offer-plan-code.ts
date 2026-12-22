/** Complete the active page/modal discount contracts without changing server permissions. */
declare function parseMoneyInput(value: string): number;
declare function req(path: string, options?: RequestInit): Promise<unknown>;
declare function jalaliDate(value: string): string;
declare function jalaliToGregorianIso(value: string): string;

(() => {
  interface OfferSource {
    id?: number;
    start_date?: string;
    end_date?: string;
    quantity_above?: number;
    max_uses?: number;
    usage_count?: number;
    product?: string;
    products?: string[];
    discount_type?: string;
    discount_value?: number | string;
    promo_code?: string;
    one_time_per_customer?: boolean;
  }
  interface DiscountPayload {
    start_date: string;
    end_date: string;
    quantity_above: number;
    max_uses: number;
    product: string;
    products: string[];
    discount_type: string;
    discount_value: number;
    promo_code: string;
    one_time_per_customer: boolean;
  }
  class OfferPlanEditor {
    private catalog: string[] | null = null;
    private scopes = new Map<string, string[]>();
    private ready = new Map<string, HTMLFieldSetElement>();
    private offers = new Map<string, number>();
    constructor(
      private readonly doc: Document,
      private readonly parseMoney: (value: string) => number,
      private readonly loadCatalog: () => Promise<unknown>,
    ) {}
    /** Prefixes distinguish the page from the customer-operation modal. */
    markup(prefix: string): string {
      return `<div class="gp-offer-editor"><div class="gp-offer-row"><label>نوع تخفیف<select id="${prefix}DiscountType"><option value="none">بدون تخفیف مبلغی</option><option value="percent">درصد تخفیف</option><option value="amount">مبلغ تخفیف (تومان)</option></select></label><label>مقدار تخفیف<input id="${prefix}Discount" inputmode="numeric" placeholder="درصد یا مبلغ به تومان"></label></div><label>کد تخفیف<input id="${prefix}PromoCode" dir="ltr" placeholder="مثال GHADIR10" autocomplete="off"><span class="small">برای تخفیف درصدی یا مبلغی، کد دلخواه و غیرتکراری وارد کنید.</span></label><div class="gp-offer-row"><label>تاریخ شروع (شمسی)<input id="${prefix}StartDate" dir="ltr" placeholder="۱۴۰۵/۰۸/۰۹" inputmode="numeric"></label><label>تاریخ پایان (شمسی)<input id="${prefix}EndDate" dir="ltr" placeholder="۱۴۰۵/۰۸/۳۰" inputmode="numeric"></label></div><label>تعداد کل دستگاه‌های سفارش بیشتر از<input id="${prefix}QuantityAbove" inputmode="numeric" placeholder="خالی یا صفر = بدون شرط تعداد"><span class="small">مثلاً ۱۰۰ یعنی از ۱۰۱ دستگاه به بالا.</span></label><label>سقف تعداد مشتریان کل طرح (اختیاری)<input id="${prefix}MaxUses" inputmode="numeric" placeholder="از ۲ به بالا برای محدود کردن تعداد مشتریان"><span id="${prefix}UsageCount" class="small">هر مشتری فقط یک بار. صفر، یک یا خالی یعنی تعداد مشتریان نامحدود است.</span></label><fieldset id="${prefix}Products" class="gp-offer-products" aria-describedby="${prefix}ProductHint" disabled><legend>کالاهای مشمول تخفیف</legend><span id="${prefix}ProductHint" class="small">کنار هر کالا تیک بزنید. بدون انتخاب، تخفیف شامل همه کالاهاست.</span><div class="gp-offer-product-list"></div></fieldset><button type="button" id="${prefix}AllProducts">همه کالاها</button><div id="${prefix}CatalogStatus" role="status">در حال دریافت کالاها…</div><button type="button" id="${prefix}CatalogRetry">دریافت دوباره کالاها</button><button type="button" class="gp-offer-delete" id="${prefix}Delete" disabled>حذف طرح / کد تخفیف</button></div>`;
    }
    /** Restore existing financial fields so changing the audience cannot erase them. */
    fill(prefix: string, source: OfferSource = {}): void {
      this.offers.set(prefix, source.id || 0);
      const remove = this.doc.getElementById(prefix + "Delete");
      if (remove instanceof HTMLButtonElement) remove.disabled = !source.id;
      this.field(prefix + "StartDate").value = jalaliDate(
        source.start_date || "",
      );
      this.field(prefix + "EndDate").value = jalaliDate(source.end_date || "");
      this.field(prefix + "QuantityAbove").value = String(
        source.quantity_above || "",
      );
      this.field(prefix + "MaxUses").value = String(
        (source.max_uses || 0) > 1 ? source.max_uses : "",
      );
      const usage = this.doc.getElementById(prefix + "UsageCount");
      if (usage)
        usage.textContent = `استفاده‌شده: ${Number(source.usage_count || 0).toLocaleString("fa-IR")} بار — هر مشتری فقط یک بار. صفر، یک یا خالی یعنی تعداد مشتریان نامحدود است.`;
      const names = source.products ?? (source.product ? [source.product] : []);
      this.scopes.set(prefix, names);
      if (
        this.ready.get(prefix) === this.doc.getElementById(prefix + "Products")
      )
        this.selectNames(prefix, names);
      this.field(prefix + "DiscountType").value =
        source.discount_type || "none";
      this.field(prefix + "PromoCode").value = source.promo_code || "";
      this.field(prefix + "Discount").value = String(
        source.discount_value || "",
      );
    }
    /** Load product choices once and preserve the most recently selected offer during async loading. */
    async mount(prefix: string): Promise<void> {
      const remove = this.doc.getElementById(prefix + "Delete");
      if (remove)
        remove.onclick = () => {
          void this.remove(this.offers.get(prefix) || 0);
        };
      const group = this.productField(prefix);
      const status = this.doc.getElementById(prefix + "CatalogStatus");
      const retry = this.doc.getElementById(prefix + "CatalogRetry");
      const allProducts = this.doc.getElementById(prefix + "AllProducts");
      if (allProducts)
        allProducts.onclick = () => {
          this.scopes.set(prefix, []);
          if (this.ready.get(prefix) === group) this.selectNames(prefix, []);
        };
      if (retry)
        retry.onclick = () => {
          void this.mount(prefix);
        };
      group.disabled = true;
      this.ready.delete(prefix);
      try {
        if (this.catalog === null) {
          const response = await this.loadCatalog();
          if (!Array.isArray(response))
            throw new Error("فهرست کالاها دریافت نشد");
          this.catalog = response.map((row: unknown) => {
            if (
              typeof row !== "object" ||
              row === null ||
              !("name" in row) ||
              typeof row.name !== "string" ||
              !row.name.trim()
            )
              throw new Error("فهرست کالاها معتبر نیست");
            return row.name;
          });
        }
        if (this.doc.getElementById(prefix + "Products") !== group) return;
        const selected = this.scopes.get(prefix) ?? [];
        const names = [...new Set([...this.catalog, ...selected])];
        const list = this.productList(group);
        list.replaceChildren(...names.map((name) => this.productChoice(name)));
        this.selectNames(prefix, selected);
        group.disabled = false;
        this.ready.set(prefix, group);
        group.onchange = () =>
          this.scopes.set(prefix, this.checkedProducts(group));
        if (status) status.textContent = "";
        if (retry) retry.hidden = true;
      } catch (error: unknown) {
        if (status)
          status.textContent =
            error instanceof Error ? error.message : "دریافت کالاها ناموفق بود";
        if (retry) retry.hidden = false;
      }
    }
    private selectNames(prefix: string, names: string[]): void {
      const list = this.productList(this.productField(prefix));
      const inputs = list.querySelectorAll<HTMLInputElement>(
        'input[type="checkbox"]',
      );
      const existing = new Set(Array.from(inputs, (input) => input.value));
      for (const name of names)
        if (!existing.has(name)) list.append(this.productChoice(name));
      for (const input of list.querySelectorAll<HTMLInputElement>(
        'input[type="checkbox"]',
      ))
        input.checked = names.includes(input.value);
    }
    private checkedProducts(group: HTMLFieldSetElement): string[] {
      return Array.from(
        group.querySelectorAll<HTMLInputElement>(
          'input[type="checkbox"]:checked',
        ),
        (input) => input.value,
      );
    }
    private productChoice(name: string): HTMLElement {
      const row = this.doc.createElement("div");
      row.className = "gp-offer-product cl-toggle-switch";
      const label = this.doc.createElement("label");
      label.className = "cl-switch";
      const input = this.doc.createElement("input");
      input.type = "checkbox";
      input.dataset.gpToggle = "1";
      input.value = name;
      const check = this.doc.createElement("span");
      check.setAttribute("aria-hidden", "true");
      const title = this.doc.createElement("strong");
      title.textContent = name;
      label.append(input, check, title);
      row.append(label);
      return row;
    }
    private productList(group: HTMLFieldSetElement): HTMLElement {
      const list = group.querySelector(".gp-offer-product-list");
      if (!(list instanceof HTMLElement))
        throw new Error("فهرست انتخاب کالاها در دسترس نیست");
      return list;
    }
    private productField(prefix: string): HTMLFieldSetElement {
      const field = this.doc.getElementById(prefix + "Products");
      if (!(field instanceof HTMLFieldSetElement))
        throw new Error("انتخاب کالاها در دسترس نیست");
      return field;
    }
    /** Validate before I/O and submit canonical numeric amounts and codes. */
    read(prefix: string, _source: OfferSource = {}): DiscountPayload {
      const group = this.productField(prefix);
      if (this.ready.get(prefix) !== group)
        throw new Error("ابتدا فهرست کالاهای طرح را دریافت کنید");
      const startDate = this.date(prefix + "StartDate");
      const endDate = this.date(prefix + "EndDate");
      if (startDate && endDate && startDate > endDate)
        throw new Error("تاریخ پایان نمی‌تواند قبل از شروع باشد");
      const rawQuantity = this.digits(
        this.field(prefix + "QuantityAbove").value,
      ).trim();
      const quantity = Number(rawQuantity || 0);
      if (
        !/^[0-9]*$/u.test(rawQuantity) ||
        !Number.isSafeInteger(quantity) ||
        quantity > 2147483647
      )
        throw new Error("حد تعداد دستگاه‌ها باید عدد صحیح نامنفی باشد");
      const rawLimit = this.digits(this.field(prefix + "MaxUses").value).trim();
      if (rawLimit && !/^\d+$/u.test(rawLimit))
        throw new Error("تعداد دفعات استفاده باید عدد صحیح و نامنفی باشد");
      const maxUses = Number(rawLimit || 0);
      if (!Number.isSafeInteger(maxUses) || maxUses < 0)
        throw new Error("سقف استفاده معتبر نیست");
      const products = this.checkedProducts(group);
      const type = this.field(prefix + "DiscountType").value;
      const codeField = this.field(prefix + "PromoCode");
      const code = codeField.value.replace(/\s+/gu, "").toUpperCase();
      const amount =
        type === "none"
          ? 0
          : this.parseMoney(this.field(prefix + "Discount").value);
      if (!["none", "percent", "amount"].includes(type))
        throw new Error("نوع تخفیف را انتخاب کنید");
      if (
        !Number.isSafeInteger(amount) ||
        amount < 0 ||
        (type !== "none" && amount < 1)
      )
        throw new Error("مقدار تخفیف معتبر وارد کنید");
      if (type === "percent" && amount > 100)
        throw new Error("درصد تخفیف باید بین ۱ تا ۱۰۰ باشد");
      if (type !== "none" && !code) {
        codeField.scrollIntoView({ block: "center" });
        codeField.focus();
        throw new Error(
          "کد تخفیف را در کادر «کد تخفیف» وارد کنید؛ مثال GHADIR10",
        );
      }
      codeField.value = code;
      return {
        start_date: startDate,
        end_date: endDate,
        quantity_above: quantity,
        max_uses: maxUses > 1 ? maxUses : 0,
        products,
        product: products.length === 1 ? (products[0] ?? "") : "",
        discount_type: type,
        discount_value: amount,
        promo_code: code,
        one_time_per_customer: true,
      };
    }
    /** Confirm deletion and retain historical order references on the server. */
    async remove(id: number): Promise<void> {
      if (!Number.isSafeInteger(id) || id < 1) return;
      if (
        !window.confirm(
          "این طرح و کد تخفیف حذف شود؟ سوابق استفاده در سفارش‌ها حفظ می‌شود.",
        )
      )
        return;
      try {
        await req("/api/offers/delete", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ id }),
        });
        window.location.reload();
      } catch (error: unknown) {
        window.alert(
          error instanceof Error ? error.message : "حذف طرح انجام نشد",
        );
      }
    }
    private digits(value: string): string {
      return value
        .replace(/[۰-۹]/gu, (c) => String("۰۱۲۳۴۵۶۷۸۹".indexOf(c)))
        .replace(/[٠-٩]/gu, (c) => String("٠١٢٣٤٥٦٧٨٩".indexOf(c)));
    }
    private date(id: string): string {
      const text = this.digits(this.field(id).value).trim().replace(/-/gu, "/");
      if (!text) return "";
      const parts = text.match(/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/u);
      if (!parts) throw new Error("تاریخ شمسی را به شکل ۱۴۰۵/۰۸/۰۹ وارد کنید");
      const normalized = `${parts[1]}/${String(Number(parts[2])).padStart(2, "0")}/${String(Number(parts[3])).padStart(2, "0")}`;
      const iso = jalaliToGregorianIso(normalized);
      if (!iso || jalaliDate(iso) !== normalized)
        throw new Error("تاریخ شمسی معتبر نیست");
      return iso;
    }
    private field(id: string): HTMLInputElement | HTMLSelectElement {
      const field = this.doc.getElementById(id);
      if (
        !(field instanceof HTMLInputElement) &&
        !(field instanceof HTMLSelectElement)
      )
        throw new Error("فرم طرح کامل بارگذاری نشده؛ صفحه را تازه‌سازی کنید");
      return field;
    }
  }
  Object.assign(window, {
    gpOfferPlanEditor: new OfferPlanEditor(
      document,
      (value) => parseMoneyInput(value),
      () => req("/api/catalog"),
    ),
  });
})();
