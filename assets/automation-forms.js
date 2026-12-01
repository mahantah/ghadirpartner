(() => {
    "use strict";

    const rawMoney = (value) => String(value ?? "").replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15))
        .replace(/[٬,\s]/g, "").replace(/^−/, "-");
    const displayMoney = (value) => /^-?\d+$/.test(value) ? value.replace(/\B(?=(\d{3})+(?!\d))/g, ",") : value;
    const nativeValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value");
    const currencyControls = "input[data-gp-amount],input[id],input[name],input[placeholder],input[aria-label],label input,input[oninput]";
    const paymentOptions = "select option";
    const errorNodes = new WeakMap();
    let errorId = 0;

    /** Place an accessible message immediately after the associated control. */
    function fieldError(control, message) {
        let output = errorNodes.get(control);
        if (!output && !message) return;
        if (!output) {
            output = document.createElement("small");
            output.id = "gp-field-error-" + ++errorId;
            output.className = "gp-field-error";
            output.setAttribute("aria-live", "polite");
            control.after(output);
            control.setAttribute("aria-describedby", [control.getAttribute("aria-describedby"), output.id].filter(Boolean).join(" "));
            errorNodes.set(control, output);
        }
        output.textContent = message;
        output.hidden = !message;
        if (message) control.setAttribute("aria-invalid", "true");
        else control.removeAttribute("aria-invalid");
    }

    /** Format toman inputs while legacy calculations and form payloads still receive plain numbers. */
    function formatCurrency(input) {
        if (!["text", "number", "tel"].includes(input.type) || input.dataset.gpCurrencyReady) return;
        const label = Array.from(input.labels ?? []).map(item => item.textContent).join(" ");
        const precedingLabel = input.previousElementSibling?.matches("label") ? input.previousElementSibling.textContent : "";
        const hints = [input.placeholder, input.getAttribute("aria-label"), label, precedingLabel].join(" ");
        const name = input.id + " " + input.name;
        if (!input.hasAttribute("data-gp-amount") && /درصد|شماره|کد پیگیری|تعداد/.test(hints)) return;
        if (!input.hasAttribute("data-gp-amount") && !/قیمت|مبلغ|تومان/.test(hints)
            && !/(?:price|amount|total|^p(?:cp|p7|p1|s1|s2|sa)_)/i.test(name)
            && !input.getAttribute("oninput")?.includes("formatMoneyField")) return;
        const original = nativeValue.get.call(input);
        const min = input.type === "number" && input.min !== "" ? Number(input.min) : null;
        const max = input.type === "number" && input.max !== "" ? Number(input.max) : null;
        input.type = "text";
        if (input.inputMode !== "text") input.inputMode = "numeric";
        input.dataset.gpCurrencyReady = "true";
        const write = (value) => {
            const raw = rawMoney(value);
            nativeValue.set.call(input, displayMoney(raw));
            const number = Number(raw);
            const invalid = raw !== "" && (!/^-?\d+$/.test(raw) || !Number.isSafeInteger(number)
                || (min !== null && number < min) || (max !== null && number > max));
            input.setCustomValidity(invalid ? "مبلغ معتبر به تومان وارد کنید." : "");
        };
        Object.defineProperty(input, "value", {
            configurable: true,
            get: () => rawMoney(nativeValue.get.call(input)),
            set: write,
        });
        write(original);
        input.addEventListener("input", () => {
            const previous = nativeValue.get.call(input);
            const tail = rawMoney(previous.slice(input.selectionStart ?? previous.length)).length;
            write(previous);
            const formatted = nativeValue.get.call(input);
            let caret = formatted.length;
            while (caret && rawMoney(formatted.slice(caret)).length < tail) caret--;
            input.setSelectionRange(caret, caret);
        }, {capture: true});
    }

    /** Adjust payment captions without changing the saved payment method or gateway. */
    function updatePaymentOption(option) {
        const label = option.textContent.replace(/ي/g, "ی").replace(/[()–—-]/g, " ").replace(/[\s\u200c]+/g, " ").trim();
        if (/^(?:آنلاین|انلاین|پرداخت آنلاین|پرداخت انلاین) (?:با )?ایران ?کیش$/.test(label)) {
            if (!option.hasAttribute("value")) option.value = option.textContent.trim();
            if (option.textContent !== "پرداخت آنلاین") option.textContent = "پرداخت آنلاین";
        }
        if (!/^(?:پرداخت |تسویه )?(?:قسطی|اقساطی)$/.test(label)) return;
        if (option.selected && option.value !== "") {
            const placeholder = new Option("روش تسویه را انتخاب کنید", "", true, true);
            placeholder.disabled = true;
            option.before(placeholder);
            placeholder.selected = true;
            option.closest("select").required = true;
        }
        option.remove();
    }

    /** Initialize controls in newly rendered forms and dialogs. */
    function enhance(root) {
        if (!(root instanceof Element)) return;
        if (root.matches(currencyControls)) formatCurrency(root);
        root.querySelectorAll(currencyControls).forEach(formatCurrency);
        if (root.matches(paymentOptions)) updatePaymentOption(root);
        root.querySelectorAll(paymentOptions).forEach(updatePaymentOption);
    }

    /** Replace the legacy total prompt with the same formatted, validated input. */
    function promptAmount(caption, amount) {
        return new Promise(resolve => {
            const dialog = document.createElement("dialog");
            const form = document.createElement("form");
            const label = document.createElement("label");
            const input = document.createElement("input");
            const confirm = document.createElement("button");
            const cancel = document.createElement("button");
            dialog.className = "gp-amount-dialog";
            label.textContent = caption;
            input.required = true;
            input.type = "number";
            input.min = "0";
            input.value = amount;
            input.setAttribute("data-gp-amount", "");
            confirm.textContent = "تأیید مبلغ";
            cancel.type = "button";
            cancel.textContent = "انصراف";
            label.append(input);
            form.append(label, confirm, cancel);
            dialog.append(form);
            document.body.append(dialog);
            formatCurrency(input);
            form.addEventListener("submit", event => {
                event.preventDefault();
                dialog.close(input.value);
            });
            cancel.addEventListener("click", () => dialog.close());
            dialog.addEventListener("close", () => {
                dialog.remove();
                resolve(dialog.returnValue || null);
            }, {once: true});
            dialog.showModal();
            input.select();
        });
    }

    window.gpAutomationForms = {fieldError, formatCurrency, promptAmount};
    document.addEventListener("invalid", event => {
        const control = event.target;
        if (!(control instanceof HTMLElement) || !control.validationMessage) return;
        event.preventDefault();
        fieldError(control, control.validity.valueMissing ? "این کادر را تکمیل کنید." : control.validationMessage);
    }, true);
    document.addEventListener("click", event => {
        const button = event.target instanceof Element ? event.target.closest("button[onclick]") : null;
        if (!button || !/^\s*(?:save|submit)[\w]*\(/i.test(button.getAttribute("onclick") ?? "")) return;
        const scope = button.closest("form, #modalbody, [role='dialog']");
        const invalid = Array.from(scope?.querySelectorAll(":is(input, select, textarea):required, [data-gp-currency-ready]") ?? [])
            .filter(control => control.getClientRects().length && !control.validity.valid);
        if (!invalid.length) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        for (const control of invalid) control.checkValidity();
        invalid[0].focus();
    }, true);
    for (const eventName of ["input", "change"]) {
        document.addEventListener(eventName, event => {
            if (errorNodes.has(event.target) && event.target.validity?.valid) fieldError(event.target, "");
        }, true);
    }
    document.addEventListener("formdata", event => {
        const fields = Array.from(event.target.elements ?? []).filter(input => input.dataset.gpCurrencyReady && !input.disabled && input.name);
        for (const field of fields) {
            if (event.formData.getAll(field.name).length === 1) event.formData.set(field.name, field.value);
        }
    });
    const observer = new MutationObserver(changes => {
        for (const {addedNodes} of changes) addedNodes.forEach(enhance);
    });
    observer.observe(document.body, {subtree: true, childList: true});
    enhance(document.body);

    /** Keep standalone report pages open and soften transitions between visible tabs. */
    class AutomationForms {
        /** @param {HTMLElement} app @param {MediaQueryList} reducedMotion */
        constructor(app, reducedMotion) {
            this.app = app;
            this.reducedMotion = reducedMotion;
            /** @type {HTMLElement | null} */
            this.activePage = null;
            this.frame = 0;
            this.observer = new MutationObserver((changes) => {
                if (changes.some(({ target }) => target instanceof HTMLElement && (
                    target === app || target.matches(".tab, .gp-report-page > details")
                ))) {
                    this.schedule();
                }
            });
        }

        /** Follow the existing navigation and permission changes without changing their handlers. */
        start() {
            this.observer.observe(this.app, {
                subtree: true,
                childList: true,
                attributes: true,
                attributeFilter: ["class", "hidden"],
            });
            this.schedule();
        }

        /** Coalesce tab visibility updates into one render. */
        schedule() {
            if (this.frame) return;
            this.frame = requestAnimationFrame(() => {
                this.frame = 0;
                this.refresh();
            });
        }

        /** Open page content after its existing permission checks have made it visible. */
        refresh() {
            const previous = this.activePage;
            const page = Array.from(this.app.querySelectorAll(".tab")).find(
                (tab) => tab instanceof HTMLElement && !tab.closest(".hidden, [hidden]"),
            );
            this.activePage = page instanceof HTMLElement ? page : null;
            if (!this.activePage) return;

            for (const panel of this.activePage.querySelectorAll(":scope.gp-report-page > details:not([hidden])")) {
                if (!(panel instanceof HTMLDetailsElement) || panel.open) continue;
                // Existing report listeners use the summary to start their first data load.
                panel.querySelector("summary")?.click();
            }

            if (previous && previous !== this.activePage && !this.reducedMotion.matches) {
                void this.animate(this.activePage);
            }
        }

        /** @param {HTMLElement} page */
        async animate(page) {
            const target = page.querySelector(":scope > h2, :scope > h3, :scope > .card");
            if (!target) return;
            try {
                const { waapi } = await import("./anime-waapi-4.5.0.min.js");
                if (page !== this.activePage || this.reducedMotion.matches) return;
                waapi.animate(target, { opacity: [0.94, 1], duration: 150, ease: "outQuad" });
            } catch {
                // Navigation and form controls are usable while the optional animation module loads.
            }
        }
    }

    const app = document.getElementById("app");
    if (app) new AutomationForms(app, matchMedia("(prefers-reduced-motion: reduce)")).start();
})();
