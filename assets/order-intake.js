// @ts-check
(() => {
  class OrderIntakeControls {
    /** @param {HTMLElement} panel */
    constructor(panel) {
      this.panel = panel;
      this.enabled = true;
      this.busy = false;
      this.section = document.createElement("section");
      this.section.className = "card";
      const heading = document.createElement("h3");
      heading.textContent = "وضعیت سفارش‌گیری اپلیکیشن";
      this.status = document.createElement("p");
      this.status.setAttribute("role", "status");
      this.button = document.createElement("button");
      this.button.type = "button";
      this.button.disabled = true;
      this.button.addEventListener("click", () => void this.toggle());
      this.section.append(heading, this.status, this.button);
      panel.prepend(this.section);
      this.observer = new MutationObserver(() => {
        if (!panel.classList.contains("hidden")) void this.load();
      });
      this.observer.observe(panel, {
        attributes: true,
        attributeFilter: ["class"],
      });
      if (!panel.classList.contains("hidden")) void this.load();
    }
    /** @param {boolean | null} enabled */
    async request(enabled) {
      const response = await fetch("/api/order-intake", {
        credentials: "same-origin",
        cache: "no-store",
        method: enabled === null ? "GET" : "POST",
        headers: { "Content-Type": "application/json" },
        body: enabled === null ? undefined : JSON.stringify({ enabled }),
      });
      if (!response.ok) throw new Error(await response.text());
      /** @type {unknown} */
      const data = await response.json();
      if (
        typeof data !== "object" ||
        data === null ||
        !("enabled" in data) ||
        typeof data.enabled !== "boolean"
      ) {
        throw new Error("وضعیت سفارش‌گیری معتبر نیست.");
      }
      return data.enabled;
    }
    /** Refresh each time the administrator opens settings. */
    async load() {
      if (this.busy) return;
      this.busy = true;
      this.button.disabled = true;
      try {
        this.enabled = await this.request(null);
        this.render();
      } catch (error) {
        this.status.textContent =
          error instanceof Error ? error.message : "دریافت وضعیت ناموفق بود.";
      } finally {
        this.busy = false;
      }
    }
    /** Ask for closure confirmation before changing the shared server state. */
    async toggle() {
      if (this.busy) return;
      if (
        !window.confirm(
          this.enabled
            ? "سفارش‌گیری برای همه مشتریان بسته شود؟"
            : "سفارش‌گیری در بازهٔ ۹ تا ۱۸ دوباره فعال شود؟",
        )
      )
        return;
      this.busy = true;
      this.button.disabled = true;
      try {
        this.enabled = await this.request(!this.enabled);
        this.render();
      } catch (error) {
        this.status.textContent =
          error instanceof Error ? error.message : "ذخیره وضعیت ناموفق بود.";
        this.button.disabled = false;
      } finally {
        this.busy = false;
      }
    }
    /** Display the last server-confirmed value. */
    render() {
      this.status.textContent = this.enabled
        ? "سفارش‌گیری فقط از ساعت ۹ تا ۱۸ به وقت تهران فعال است."
        : "سفارش‌گیری بسته است و مشتریان امکان ثبت سفارش جدید ندارند.";
      this.button.textContent = this.enabled
        ? "بستن سفارش‌گیری"
        : "باز کردن سفارش‌گیری";
      this.button.disabled = false;
    }
  }
  const panel = document.getElementById("settings");
  if (panel) new OrderIntakeControls(panel);
})();
