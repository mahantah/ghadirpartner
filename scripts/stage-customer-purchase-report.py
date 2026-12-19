"""Stage the customer purchase report against the owner's application source."""

import json
import re
from argparse import ArgumentParser
from hashlib import sha256
from html import escape, unescape
from pathlib import Path
from shutil import copyfile


class CustomerPurchaseReportStage:
    """Apply exact additive changes to an independently staged release."""

    _route = "if($p==='/api/reports/customers'&&$m==='GET')"
    _section = (
        '<section id="salesReports" class="tab hidden"><div class="sales-report-shell">'
    )
    _script = '<script defer src="/assets/customer-purchase-report.js"></script>'
    _messages_script = '<script defer src="/assets/portal-messages.js"></script>'
    _reports_v2 = (
        '<script defer src="/assets/customer-purchase-report.js?v=2"></script>'
    )
    _messages_v2 = '<script defer src="/assets/portal-messages.js?v=2"></script>'
    _messages_v3 = _messages_v2.replace("?v=2", "?v=3")
    _new_assets = (
        '<link rel="stylesheet" href="/assets/portal-phase-two.css?v=2">'
        '\n<script defer src="/assets/portal-phase-two-navigation.js?v=2"></script>'
    )
    _old_assets = _new_assets.replace("?v=2", "")
    _sidebar_release = _new_assets.replace("?v=2", "?v=3")
    _current_assets = _sidebar_release.replace("?v=3", "?v=4") + (
        '\n<script defer src="/assets/portal-phase-two-activity.js?v=1"></script>'
    )
    _report_submenu_assets = _current_assets.replace("?v=4", "?v=5")
    _report_icon_assets = _report_submenu_assets.replace(
        "navigation.js?v=5", "navigation.js?v=6"
    )
    _sidebar_rail_assets = _report_icon_assets.replace(
        "navigation.js?v=6", "navigation.js?v=7"
    )
    _recipient_assets = _sidebar_rail_assets.replace("css?v=5", "css?v=6")
    _workspace_assets = (
        _recipient_assets.replace("navigation.js?v=7", "navigation.js?v=8")
        + '\n<script defer src="/assets/portal-wallet-report.js?v=1"></script>'
    )
    _customer_menu_assets = _workspace_assets.replace(
        "navigation.js?v=8", "navigation.js?v=9"
    )
    _wallet_credit_assets = _customer_menu_assets.replace(
        "portal-wallet-report.js?v=1", "portal-wallet-report.js?v=2"
    )
    _irankish_assets = _wallet_credit_assets.replace(
        "portal-wallet-report.js?v=2", "portal-wallet-report.js?v=3"
    )
    _settings_menu_assets = _irankish_assets.replace(
        "navigation.js?v=9", "navigation.js?v=10"
    )
    _wallet_card = """
<details id="gpPortalWallet" class="card" hidden>
  <summary>کیف پول مشتریان</summary>
  <form class="sales-custom-range">
    <label>مشتری <select name="customer_id" required><option value="">انتخاب مشتری</option></select></label>
    <button type="submit" class="btn2">نمایش کیف پول</button>
  </form>
  <p role="status"></p>
  <dl></dl>
  <div class="tablewrap" hidden><table>
    <caption>گردش کیف پول</caption>
    <thead><tr><th>زمان</th><th>نوع تراکنش</th><th>سفارش</th><th>مبلغ</th></tr></thead>
    <tbody></tbody>
  </table></div>
</details>
"""
    _wallet_credit_card = _wallet_card.replace(
        '  <p role="status"></p>',
        """  <form class="sales-custom-range hidden" data-wallet-credit>
    <label>مبلغ افزایش موجودی (تومان) <input name="amount" type="text" inputmode="numeric" required></label>
    <label>علت افزایش موجودی <input name="note" type="text" required></label>
    <button type="submit" class="btn2">افزایش دستی موجودی</button>
  </form>
  <p role="status"></p>""",
    )
    _wallet_ipg_card = _wallet_credit_card.replace(
        "<th>سفارش</th>", "<th>سفارش یا شماره پیگیری</th>"
    )
    _wallet_search_card = _wallet_ipg_card.replace(
        '  <form class="sales-custom-range">\n    <label>مشتری ',
        '  <form class="sales-custom-range gp-wallet-picker">\n'
        '    <label>جست‌وجوی مشتری <input type="search" name="customer_search" '
        'placeholder="نام، موبایل یا کد مشتری" maxlength="80" autocomplete="off"></label>\n'
        '    <label>مشتری ',
        1,
    )
    _wallet_search_assets = _settings_menu_assets.replace(
        "portal-wallet-report.js?v=3", "portal-wallet-report.js?v=4"
    )
    _wallet_refund_section = """
  <section data-wallet-refunds>
    <h3>درخواست‌های عودت وجه</h3>
    <button type="button" class="btn2" data-refund-refresh>به‌روزرسانی درخواست‌ها</button>
    <p role="status"></p>
    <div class="tablewrap"><table>
      <thead><tr><th>مشتری</th><th>نوع درخواست</th><th>مبلغ</th><th>شبا</th><th>بانک</th><th>وضعیت و اقدام</th></tr></thead>
      <tbody></tbody>
    </table></div>
  </section>"""
    _wallet_panel = _wallet_search_card.replace(
        "</details>", _wallet_refund_section + "\n</details>"
    )
    _wallet_panel_pattern = re.compile(r'<details\b[^>]*\bid="gpPortalWallet"[^>]*>.*?</details>', re.DOTALL)
    _consignment_assets = _wallet_search_assets.replace(
        "navigation.js?v=10", "navigation.js?v=11"
    ).replace("portal-phase-two.css?v=6", "portal-phase-two.css?v=7")
    _consignment_script = '<script defer src="/assets/customer-consignments.js?v=1"></script>'
    _consignment_card = """
<details id="gpCustomerConsignments" class="card" hidden>
  <summary>کالاهای امانی</summary>
  <form class="sales-custom-range" data-consignment-send>
    <label>مشتری <select name="customer_id" required><option value="">انتخاب مشتری</option></select></label>
    <label>کالا <select name="product" required><option value="">انتخاب کالا</option></select></label>
    <label>تعداد تحویلی <input name="quantity" inputmode="numeric" required></label>
    <label>توضیحات <input name="note" placeholder="اختیاری"></label>
    <button type="submit" class="btn2">ثبت تحویل امانی</button>
  </form>
  <form class="sales-custom-range hidden" data-consignment-return>
    <p data-consignment-recipient></p>
    <label>تعداد برگشتی <input name="quantity" inputmode="numeric" required></label>
    <label>توضیحات برگشت <input name="note" placeholder="اختیاری"></label>
    <button type="submit" class="btn2">ثبت برگشت</button>
    <button type="button" class="btn2" data-consignment-cancel>انصراف</button>
  </form>
  <p role="status"></p>
  <button type="button" class="btn2" data-consignment-refresh>تازه‌سازی</button>
  <div class="tablewrap"><table>
    <caption>تحویل و برگشت کالای امانی</caption>
    <thead><tr><th>مشتری</th><th>کالا</th><th>تاریخ تحویل</th><th>تحویلی</th><th>برگشتی</th><th>مانده</th><th>سوابق</th><th>عملیات</th></tr></thead>
    <tbody></tbody>
  </table></div>
</details>
"""
    _consignment_search_card = (
        _consignment_card.replace(
            '    <label>مشتری <select name="customer_id"',
            '    <label>جست‌وجوی مشتری <input type="search" data-consignment-customer-search placeholder="نام یا کد مشتری"></label>\n'
            '    <label>مشتری <select name="customer_id"',
        ).replace(
            '    <label>کالا <select name="product"',
            '    <label>جست‌وجوی کالا <input type="search" data-consignment-product-search placeholder="نام یا مدل کالا"></label>\n'
            '    <label>کالا <select name="product"',
        ).replace(
            '  <button type="button" class="btn2" data-consignment-refresh>',
            '  <label>جست‌وجوی سوابق امانی <input type="search" data-consignment-filter placeholder="نام مشتری یا کالا"></label>\n'
            '  <button type="button" class="btn2" data-consignment-refresh>',
        )
    )
    _activity_client = (
        '<script defer src="/assets/portal-phase-two-activity-client.js?v=1"></script>'
    )
    _irankish_portal = """
<section id="gpIranKishWallet" class="card" hidden>
  <h2>شارژ آنلاین کیف پول</h2>
  <p>موجودی قابل استفاده: <output></output></p>
  <form><label>مبلغ به تومان <input name="amount" inputmode="numeric" required></label>
    <button type="submit">پرداخت با ایران‌کیش</button></form>
  <p role="status"></p><ul aria-label="پرداخت‌های اخیر"></ul>
</section>
<script defer src="/assets/irankish-wallet.js?v=1"></script>
"""
    _activity_route = "require dirname(__DIR__).'/lib/portal-activity-routes.php';"
    _activity_card = """
<details id="gpPortalActivity" class="card" hidden>
  <summary>فعالیت کاربران و سبدهای خرید</summary>
  <p>آنلاین بر اساس آخرین حضور در برنامه یا وب سنجیده می‌شود. سبد رهاشده تا پایان روز تهران در گزارش دیده می‌شود.</p>
  <div class="sales-custom-range">
    <label>جست‌وجوی مشتری <input type="search"></label>
    <label>وضعیت <select><option value="">همه</option><option value="online">آنلاین</option><option value="abandoned">سبد رهاشده</option></select></label>
    <button type="button" class="btn2">به‌روزرسانی گزارش</button>
  </div>
  <p role="status"></p>
  <div class="tablewrap"><table>
    <thead><tr><th>مشتری</th><th>وضعیت حضور</th><th>آخرین حضور</th><th>انتخاب محصولات در دورهٔ گزارش</th><th>سفارش‌های ثبت‌شده</th><th>سفارش‌های ارسال‌شده یا تحویل‌شده</th><th>سبدهای امروز</th></tr></thead>
    <tbody></tbody>
  </table></div>
</details>
"""
    sidebar_assets = (
        "ui-v53435-menu2.js",
        "nav-restructure-v1.js",
        "menu-live-v4.js",
    )
    console_assets = (
        "production-login-v1.css",
        "customer-ops-stabilize-v1.js",
        "session-keep-v1.js",
    )
    dock_asset = "account-logout-access-v1.css"
    dock_script = "account-logout-access-v1.js"
    proof_asset = "order-details-v2-approved-20261024.js"
    _credit_base_hashes = (
        "d1a5e6706afca7d98619dc7ce9c6dee7fb4417da5d8be6c58b8621fe7afa8d8b",
        "9342209c672e847095bceaca176cd3b72ffdba8fcd3247aec6ed0283073ad55f",
        "ccd1e9706b31c9e37ce9b8529a27e886e8b820094f6caf7b0b8878688d6c33ab",
        "f1e81a2c0e1935ad120fa68ad327aa9d741692bac968173714e4242e71eeb10e",
        "3433bb437caa42ee066c5e90f7f4de4b49d3d07c0e65b2f40ae07c4c2adc6238",
    )
    credit_library = "lib/customer-credit.php"
    followup_bridge = "production-order-details-bridge-v1.js"
    followup_asset = "order-followup.js"
    order_return_asset = "order-return-exchange-v3.js"
    warehouse_operations_assets = ("warehouse-operations.css", "warehouse-operations.js")
    native_proof_router = "partners/native-r54.php"
    order_flow_library = "lib/native-order-flow.php"
    _sales_entry = """nav.querySelector('[data-tab="salesReports"]'),"""
    _portal_entry = _sales_entry + '\n      nav.querySelector("#gpPortalReportsMenu"),'
    _reports_entry = """nav.querySelector(':scope > #gpPortalReportsMenu') || nav.querySelector(':scope > [data-tab="salesReports"]'),"""
    _workspace_nav_entry = _reports_entry + "\n      $('gpCustomerPortalMenu'),"
    _customer_section = '<section id="customers" class="tab hidden">'
    _legacy_registration = (
        "let showPanel=x.dataset.portalPanel===key || "
        "(key==='accounts'&&x.dataset.portalPanel==='registrations');"
    )
    _approval = "if($action!=='approve')fail('عملیات نامعتبر است');$mobile="
    _card = """
<details id="gpCustomerPurchaseReport" class="card" hidden>
  <summary>خرید و اعتبار هر مشتری</summary>
  <form class="sales-custom-range">
    <label>مشتری <select name="customer_id" required><option value="">انتخاب مشتری</option></select></label>
    <label>از تاریخ شمسی <input name="from" placeholder="۱۴۰۵/۰۸/۰۱"></label>
    <label>تا تاریخ شمسی <input name="to" placeholder="۱۴۰۵/۰۸/۳۰"></label>
    <button class="btn2" type="submit">نمایش گزارش</button>
  </form>
  <p class="small" role="status"></p>
  <dl></dl>
  <ul aria-label="اقلام خریداری‌شده"></ul>
  <div class="tablewrap" hidden>
    <table>
      <caption>سفارش‌های مشتری در بازه</caption>
      <thead><tr><th>شماره</th><th>تاریخ شمسی</th><th>وضعیت</th><th>تأیید</th><th>مبلغ سفارش</th></tr></thead>
      <tbody></tbody>
    </table>
  </div>
</details>
"""
    _membership_card = """
<details id="gpMembershipRequests" class="card" hidden>
  <summary>درخواست‌های عضویت</summary>
  <button type="button" class="btn2">به‌روزرسانی درخواست‌ها</button>
  <p class="small" role="status"></p>
  <div class="tablewrap">
    <table>
      <thead><tr><th>متقاضی</th><th>شماره همراه</th><th>تأیید شماره</th><th>کد ملی</th><th>وضعیت</th><th>عملیات</th></tr></thead>
      <tbody></tbody>
    </table>
  </div>
</details>
<details id="gpPortalMessages" class="card" hidden>
  <summary>ارسال پیام به مشتریان</summary>
  <form>
    <label>عنوان <input name="title" required maxlength="120"></label>
    <label>متن <textarea name="body" required maxlength="800"></textarea></label>
    <label>گیرندگان <select name="recipients" multiple size="7" required></select></label>
    <label><input type="checkbox" name="app" checked> داخل اپ</label>
    <label><input type="checkbox" name="sms"> پیامک</label>
    <button type="submit" class="btn2">ارسال</button>
  </form>
  <p role="status"></p>
  <div class="tablewrap"><table><caption>آخرین ارسال‌ها</caption>
    <thead><tr><th>پیام</th><th>گیرنده</th><th>خواندن در اپ</th><th>پیامک</th></tr></thead>
    <tbody></tbody>
  </table></div>
</details>
"""
    automation_form_assets = ("automation-forms.css", "automation-forms.js")
    anime_asset = "anime-waapi-4.5.0.min.js"
    offer_editor_assets = ("offer-plan-code.css", "offer-plan-code.js")
    _files = (
        "assets/automation-forms.css",
        "assets/automation-forms.js",
        "assets/anime-waapi-4.5.0.min.js",
        "assets/anime-4.5.0.LICENSE.txt",
        "assets/automation-animated-checkbox.css",
        "assets/customer-consignments.js",
        "config/customer-consignments.yaml",
        "lib/customer-consignments.php",
        "lib/customer-consignments-route.php",
        "assets/account-logout-access-v1.js",
        "assets/offer-plan-code.css",
        "assets/offer-plan-code.js",
        "lib/portal-panel-switches.php",
        "lib/portal-panel-switches-route.php",
        "lib/customer-purchase-report.php",
        "lib/customer-purchase-report-route.php",
        "assets/customer-purchase-report.js",
        "assets/portal-messages.js",
        "assets/portal-phase-two-navigation.js",
        "assets/portal-wallet-report.js",
        "lib/portal-wallet-report-route.php",
        "lib/wallet-refund-route.php",
        "lib/portal-account.php",
        "lib/portal-account-route.php",
        "lib/portal-account-staff-route.php",
        "assets/portal-customer-access.js",
        "assets/portal-phase-two.css",
        "lib/portal-messages.php",
        "lib/portal-messages-routes.php",
        "lib/order-proof-upload.php",
        "lib/order-followup.php",
        "lib/order-edit-review.php",
        "lib/order-amendments.php",
        "lib/order-display.php",
        "lib/credit-checkout.php",
        "lib/order-wallet.php",
        "lib/irankish-wallet.php",
        "lib/irankish-order-payment.php",
        "lib/irankish-checkout.php",
        "lib/irankish-wallet-client.php",
        "lib/irankish-wallet-route.php",
        "config/irankish-wallet.yaml",
        "assets/irankish-wallet.js",
        "lib/order-settlement-progress.php",
        "lib/order-followup-route.php",
        "config/order-followup.yaml",
        "assets/order-followup.js",
        "assets/" + order_return_asset,
        "assets/warehouse-operations.css",
        "assets/warehouse-operations.js",
        "lib/warehouse-operations.php",
        "lib/bijak-notes.php",
        "lib/warehouse-operations-route.php",
        "lib/order-return-exchange.php",
        "assets/order-shipping-receipts.js",
        "assets/order-shipping-receipts.css",
        "config/order-shipping-receipts.yaml",
        "lib/order-shipping-receipts.php",
        "lib/issued-invoices-route.php",
        "lib/order-pricing-hours.php",
        "config/order-pricing-hours.yaml",
        "lib/order-shipping-receipts-route.php",
        "assets/order-followup.css",
        "lib/order-proof-upload-route.php",
        "config/order-proof-upload.yaml",
        "config/portal-messages.yaml",
        "config/portal-stock.yaml",
        "config/portal-activity.yaml",
        "lib/portal-activity.php",
        "lib/portal-activity-routes.php",
        "assets/portal-phase-two-activity.js",
        "assets/portal-phase-two-activity-client.js",
    )

    def __init__(self, package: Path) -> None:
        """Use reviewed dependencies from the repository."""
        self._package = package

    @staticmethod
    def _insert(source: str, anchor: str, replacement: str) -> str:
        if source.count(replacement) == 1:
            return source
        if source.count(anchor) != 1:
            raise ValueError(f"Expected a single source anchor for {anchor}")
        return source.replace(anchor, replacement, 1)

    def stage_console(self, app: str, source: Path, output: Path) -> str:
        """Patch the live login stylesheet and avoid polling an expired session."""
        app = self._insert(
            app,
            "background:#f3f6fa;-webkit-text-size-adjust:100%;padding-bottom:",
            "background:#f3f6fa;text-size-adjust:100%;padding-bottom:",
        )
        app = self._insert(
            app,
            "async function pollNotif(){try{",
            "async function pollNotif(){if(!ME)return;try{",
        )
        patches = (
            (
                "@font-face{font-family:GhadirIranSans;src:url('/assets/fonts/IRANSansWeb.woff2') format('woff2');font-display:swap;font-weight:100 900}\n",
                "",
            ),
            (
                "if (login || notify || (err && err.status !== 401)) throw err;",
                "if (login || notify || (err && err.status !== 401) || !ME) throw err;",
            ),
            (
                "        var me = await peekMe();",
                (
                    "        if (notify) {\n"
                    "          window.showSessionExpired();\n"
                    "          return [];\n"
                    "        }\n"
                    "        var me = await peekMe();"
                ),
            ),
        )
        for name, (old, new) in zip(self.console_assets, patches, strict=True):
            asset = Path("assets", name)
            data = (source / asset).read_text()
            if new:
                data = self._insert(data, old, new)
            else:
                if old in data:
                    data = self._insert(data, old, "")
                data = data.replace("GhadirIranSans,IRANSans", "IRANSans", 1)
            target = output / asset
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text(data)
            attribute = "href" if name.endswith(".css") else "src"
            start = f'{attribute}="/{asset.as_posix()}?'
            _, found, tail = app.partition(start)
            query, end, _ = tail.partition('"')
            if not found or not end:
                raise ValueError(f"Expected a versioned loader for {asset}")
            if not query.endswith("&console=1"):
                app = self._insert(
                    app, start + query + end, start + query + "&console=1" + end
                )
        return app

    def stage_proof_documents(self, app: str, source: Path, output: Path) -> str:
        """Add PDF downloads alongside the existing photo previews."""
        asset = Path("assets", self.proof_asset)
        data = self._insert(
            (source / asset).read_text(),
            "extension:proof.proof_mime==='image/png'?'png':'jpg'",
            "extension:proof.proof_mime==='application/pdf'?'pdf':proof.proof_mime==='image/png'?'png':'jpg'",
        )
        if "if(image.extension==='pdf')" not in data:
            label = "    const label=image.label;\n"
            data = self._insert(
                data,
                label,
                label
                + """    if(image.extension==='pdf')return '<figure class="od2-evidence"><figcaption>'+label.replace(/^تصویر /,'')+'</figcaption><a class="btn2" href="'+image.src+'" download="payment-'+String(Number(o.id)||0)+'-'+index+'.pdf">دانلود فایل PDF</a></figure>';\n""",
            )
        doc_label = "label:proof.kind"
        data = self._insert(data, doc_label, "note:gpOdEsc(proof.note)," + doc_label)
        data = self._insert(
            data,
            "'+label+'</figcaption>",
            "'+label+(image.note?' · '+image.note:'')+'</figcaption>",
        )
        data = self._insert(
            data,
            "label.replace(/^تصویر /,'')+'</figcaption>",
            "label.replace(/^تصویر /,'')+(image.note?' · '+image.note:'')+'</figcaption>",
        )
        bridge = Path("assets", self.followup_bridge)
        bridge_source = (source / bridge).read_text()
        (output / bridge).write_text(
            self._insert(
                bridge_source,
                "return legacy.open(id);",
                "return legacy.open(id, section);",
            )
        )
        bridge_url = f'src="/{bridge.as_posix()}?'
        _, found_bridge, bridge_tail = app.partition(bridge_url)
        bridge_query, bridge_end, _ = bridge_tail.partition('"')
        if not found_bridge or not bridge_end:
            raise ValueError(f"Expected a versioned loader for {bridge}")
        if not bridge_query.endswith("&followup=1"):
            app = self._insert(
                app,
                bridge_url + bridge_query + bridge_end,
                bridge_url + bridge_query + "&followup=1" + bridge_end,
            )
        hook = "  overlay.classList.remove('hidden');gpOdActivate(section);"
        data = self._insert(
            data, hook, hook + "\n  window.gpOrderFollowup?.mount(root,o.id);"
        )
        data = self.stage_order_details_requests(data)
        data = self.stage_order_details_invoice(data)
        payment = "gpOdEsc(o.payment_status||'پرداخت نشده')"
        data = self._insert(
            data,
            payment,
            "(window.gpOrderFollowup?.settlementHtml(o,"
            + payment
            + ")??"
            + payment
            + ")",
        )
        (output / asset).write_text(data)
        start = f'src="/{asset.as_posix()}?'
        _, found, tail = app.partition(start)
        query, end, _ = tail.partition('"')
        if not found or not end:
            raise ValueError(f"Expected a versioned loader for {asset}")
        if not query.endswith("&proofs=6"):
            prior = re.sub(r"&(?:proofs=[2-5]|suggested-shipping-date=1)(?=&|$)", "", query)
            app = self._insert(
                app,
                start + query + end,
                start + prior + "&proofs=6" + end,
            )
        return app

    def stage_order_details_invoice(self, data: str) -> str:
        """Use the same invoice revision in the drawer header and items panel."""
        anchor = "function gpOdAmount(o){\n"
        data = self._insert(
            data,
            anchor,
            anchor + "  const revision=o.invoice_amendment;\n"
            "  if(Number.isSafeInteger(revision?.total)&&revision.total>=0)\n"
            "    return {value:revision.total,label:revision.status==='accepted'?'مبلغ اصلاحیه پذیرفته‌شده':'مبلغ پیشنهادی اصلاحیه'};\n",
        )
        data = self._insert(
            data, "items=gpOdList(o.items),total=",
            "items=gpOdList(o.invoice_amendment?.items??o.items),total=",
        )
        return self._insert(
            data, "items:()=>gpOdItemHtml(o)",
            "items:()=>{const registered=gpOdItemHtml(o);return window.gpOrderFollowup?.invoiceItemsHtml?.(o,registered)??registered;}",
        )

    def stage_order_details_requests(self, data: str) -> str:
        """Attach order follow-up and the checkout date to the reviewed live drawer."""
        tabs = "  const sections=[['overview','خلاصه']"
        if "sections.splice(-1,0,requests);" not in data:
            head, found, tail = data.partition(tabs)
            line, newline, rest = tail.partition("\n")
            if not found or not newline or not line.endswith("];"):
                raise ValueError("Expected the order details tab list.")
            data = (
                head + found + line + newline
                + "  const requests=window.gpOrderFollowup?.requestsTab?.();\n"
                + "  if(requests)sections.splice(-1,0,requests);\n"
                + rest
            )
        data = self._insert(
            data, "history:()=>gpOdHistoryHtml(o)",
            "requests:()=>'',history:()=>gpOdHistoryHtml(o)",
        )
        data = self._insert(
            data,
            """scope.querySelectorAll('button:not([disabled]),a[href],summary,[tabindex="0"]')].filter(el=>!el.closest('[hidden]')""",
            """scope.querySelectorAll('button,input,select,textarea,a[href],summary,[tabindex="0"]')].filter(el=>el.tabIndex>=0&&!el.matches(':disabled')&&!el.closest('[hidden]')""",
        )
        ship = "  const ship=shipHistory(o),panels=gpOdList(o.panels).length?o.panels:(o.psp?[o.psp]:[]);"
        data = self._insert(
            data, ship, ship + "\n"
            "  // Checkout already stores a Jalali date. Localize its digits without reparsing it.\n"
            "  const suggestedDate=typeof o.suggested_shipping_date==='string'\n"
            "    ? o.suggested_shipping_date.replace(/[0-9]/g,digit=>Number(digit).toLocaleString('fa-IR'))\n"
            "    : '';",
        )
        field = "    gpOdField('وضعیت سفارش',o.status)+gpOdField('زمان ارسال',"
        return self._insert(
            data, field, "    gpOdField('تاریخ پیشنهادی ارسال مشتری',suggestedDate)+\n" + field,
        )

    def stage_checkout_proofs(self, router: str, source: Path, output: Path) -> str:
        """Run multi-file checkout inside the existing order write transaction."""
        native = Path(self.native_proof_router)
        header = "header('Content-Type: '.$proof['proof_mime']);"
        (output / native).parent.mkdir(parents=True, exist_ok=True)
        (output / native).write_text(
            self._insert(
                (source / native).read_text(),
                header,
                header
                + """if($proof['proof_mime']==='application/pdf')header('Content-Disposition: attachment; filename="payment-document.pdf"');""",
            )
        )
        if "if($checkoutProofs!==null)$checkoutProofs->commit();" in router:
            return router
        method_guard = "    if($isCustomer&&!isset($paymentLabels[$requestedPayment]))"
        router = self._insert(
            router,
            method_guard,
            "    $paymentLabels['mixed']=$paymentLabels['mixed']??'تسویه ترکیبی';\n"
            + method_guard,
        )
        checkout = "    $result=db(true,function(&$s)use($x,$u,$isCustomer,$requestedPayment,$paymentLabels,$promoInput,$gpCustomerOrderFlow){"
        router = self._insert(
            router,
            checkout,
            """    $paymentFiles=$isCustomer?($x['settlement_details']['payment_files']??null):null;
    $checkoutProofs=null;
    if($paymentFiles!==null){
        if(!is_array($paymentFiles))fail('فایل‌های پرداخت معتبر نیستند.',422);
        require_once dirname(__DIR__).'/lib/order-proof-upload.php';
        $checkoutProofs=GpOrderProofUpload::configured(dirname($file).'/native-proofs');
    }
"""
            + checkout.replace(
                "$gpCustomerOrderFlow){",
                "$gpCustomerOrderFlow,$checkoutProofs,$paymentFiles){",
            ),
        )
        order = "        $history=$isCustomer?'سفارش توسط مشتری با فاکتور "
        router = self._insert(
            router,
            order,
            """        if($isCustomer&&$requestedPayment==='mixed'){
            foreach(['cash','check'] as $kind){
                $amount=$kind.'_amount';
                $o['native_settlement'][$amount]=$o['native_settlement'][$amount]??($x['settlement_details'][$amount]??0);
            }
        }
        if($checkoutProofs!==null){
            try {
                $checkoutProofs->appendCheckout($o,$paymentFiles,$o['created_at']);
            } catch (DomainException $error) {
                fail($error->getMessage(),$error->getCode());
            }
        }
"""
            + order,
        )
        result = "    [$order,$customer,$adminMobiles]=$result;"
        return self._insert(
            router,
            result,
            "    if($checkoutProofs!==null)$checkoutProofs->commit();\n" + result,
        )

    def stage_order_revision(self, router: str) -> str:
        """Reuse the priced checkout for an owner editing a returned order in place."""
        if "if($revisionId>0)out($order);" in router:
            return router
        loader = "    $paymentFiles=$isCustomer?"
        router = self._insert(
            router,
            loader,
            """    $revisionId=$isCustomer?($x['revision_order_id']??0):0;
    $revisionVersion=$isCustomer?($x['revision_version']??0):0;
    if(!is_int($revisionId)||$revisionId<0||!is_int($revisionVersion)||$revisionVersion<0
        ||(($revisionId>0)!==($revisionVersion>0)))fail('شماره یا نسخه سفارش معتبر نیست.',422);
    unset($x['revision_order_id'],$x['revision_version']);
    $revisionService=null;
    if($revisionId>0){
        require_once dirname(__DIR__).'/lib/order-followup.php';
        $revisionService=GpOrderFollowup::configured(dirname($file).'/native-proofs');
    }
"""
            + loader,
        )
        capture = "$gpCustomerOrderFlow,$checkoutProofs,$paymentFiles){"
        router = self._insert(
            router,
            capture,
            "$gpCustomerOrderFlow,$checkoutProofs,$paymentFiles,$revisionService,$revisionId,$revisionVersion){\n"
            """        $revisionIndex=null;
        if($revisionService!==null){
            try{
                $revisionIndex=$revisionService->revisionIndex($s,$revisionId,(int)$x['customer_id'],$revisionVersion);
            }catch(DomainException $error){fail($error->getMessage(),$error->getCode());}
        }""",
        )
        router = self._insert(
            router,
            "$id=$s['next_order']++;$c=$s['customers'][$ci];$o=$x;",
            "$id=$revisionIndex===null?$s['next_order']++:$revisionId;$c=$s['customers'][$ci];$o=$x;",
        )
        offer = "$offer=offer_by_code($s,$promoInput,(int)$x['customer_id']);"
        router = self._insert(
            router,
            offer,
            """if($revisionIndex!==null){
                $s['offer_usages']=array_values(array_filter($s['offer_usages']??[],
                    static fn(array $entry):bool=>(int)($entry['order_id']??0)!==$revisionId));
            }"""
            + offer,
        )
        history = "        $history=$isCustomer?'سفارش توسط مشتری با فاکتور "
        router = self._insert(
            router,
            history,
            """        if($revisionIndex!==null){
            try{$revisionService->preserveRevision($s['orders'][$revisionIndex],$o,$paymentFiles??[],$o['updated_at']);}
            catch(DomainException $error){fail($error->getMessage(),$error->getCode());}
        }
"""
            + history,
        )
        store = "hist($o,$u['username'],$history);$s['orders'][]=$o;"
        router = self._insert(
            router,
            store,
            """if($revisionIndex!==null){
            hist($o,$u['username'],'سفارش پس از اصلاح دوباره ارسال شد');
            $s['orders'][$revisionIndex]=$o;
            if($promoInput===''){
                $s['offer_usages']=array_values(array_filter($s['offer_usages']??[],
                    static fn(array $entry):bool=>(int)($entry['order_id']??0)!==$id));
            }
        }else{hist($o,$u['username'],$history);$s['orders'][]=$o;}""",
        )
        return self._insert(
            router,
            "    sms_status($customer,$order,'','order_created');",
            "    if($revisionId>0)out($order);\n    sms_status($customer,$order,'','order_created');",
        )

    def stage_credit_checkout(self, router: str, *, partner: bool) -> str:
        """Bind credit checkout to priced orders and guard the existing approval entry points."""
        if partner:
            revision = "$revisionService->preserveRevision($s['orders'][$revisionIndex],$o,$paymentFiles??[],$o['updated_at']);"
            if revision in router:
                router = self._insert(
                    router,
                    revision,
                    "try{" + revision + "}\n"
                    "            catch(DomainException $error){fail($error->getMessage(),$error->getCode());}",
                )
        if partner and "->initialize($o,$prior,$walletAmount)" not in router:
            order = "$c=$s['customers'][$ci];$o=$x;"
            router = self._insert(
                router,
                order,
                order
                + "\n        if($isCustomer){"
                + "$o=array_intersect_key($o,array_flip(['invoice_type','address_id','notes']));"
                + "}",
            )
            history = "        $history=$isCustomer?'سفارش توسط مشتری با فاکتور "
            router = self._insert(
                router,
                history,
                """        if($isCustomer){
            require_once dirname(__DIR__).'/lib/credit-checkout.php';
            $prior=$revisionIndex===null?null:$s['orders'][$revisionIndex];
            $walletAmount=$x['settlement_details']['wallet_amount']??0;
            if(!is_int($walletAmount)||$walletAmount<0)fail('مبلغ کیف پول معتبر نیست.',422);
            try{
                (new GpCreditCheckout())->initialize($o,$prior,$walletAmount);
                (new GpOrderWallet())->assertReservation($s,$o);
            }
            catch(DomainException $error){fail($error->getMessage(),$error->getCode());}
        }
"""
                + history,
            )
        if partner:
            router = self.stage_irankish_checkout(
                self.stage_irankish_order_payment(router)
            )
            router = self._insert(
                router,
                "$amount=$x['settlement_details']['cash_amount']??null;",
                "$amount=$x['settlement_details']['cash_online_amount']??$x['settlement_details']['cash_amount']??null;",
            )
            # Existing receipts must remain recoverable after the invoice policy changes.
            anchor = "$onlineCheckout=null;"
            router = self._insert(router, anchor, anchor + """
    if($onlineCheckoutMode==='prepare' && ($x['invoice_type']??'')!=='رسمی')
        fail('پرداخت آنلاین فقط برای فاکتور رسمی فعال است.',422);""")
            sms = "    sms_status($customer,$order,'','order_created');"
            router = self._insert(router, sms, """    if(function_exists('fastcgi_finish_request')){
        register_shutdown_function(static function()use($customer,$order){
            fastcgi_finish_request();
            sms_status($customer,$order,'','order_created');
        });
        out($order);
    }
""" + sms)
            router = self.stage_agent_settlement_review(router)
            anchor = "if($prior===null)(new GpCreditCheckout())->startAgentReview($o,$x['settlement_details']??[]);"
            router = self._insert(router, anchor, """if($prior===null){
                    require_once dirname(__DIR__).'/lib/order-pricing-hours.php';
                    $pricingDate=GpOrderPricingHours::deferredDate(new DateTimeImmutable());
                    if(isset($x['deferred_date']) && $x['deferred_date']!==$pricingDate)
                        fail('زمان قیمت‌گذاری تغییر کرده است. سفارش را دوباره بررسی کنید.',409);
                    if($pricingDate!==null && $onlineCheckoutMode!=='finalize'){
                        if($onlineCheckoutMode==='prepare'||$walletAmount>0)
                            fail('تسویه پس از اعلام قیمت روز بعد و تأیید شما امکان‌پذیر است.',409);
                        $o['deferred_pricing_date']=$pricingDate;
                        $o['agent_settlement_review']=['status'=>'staff_review','reason'=>'اعلام قیمت روز '.$pricingDate.' و تأیید مجدد عامل فروش'];
                    }else (new GpCreditCheckout())->startAgentReview($o,$x['settlement_details']??[]);
                }""")

        approval = (
            "$o['approved_total']=max(0,$total);"
            if partner
            else "$o['approved_total']=max(0,(int)($x['total']??$o['estimated_total']??0));"
        )
        total = "$total" if partner else "(int)($x['total']??$o['estimated_total']??0)"
        library = "dirname(__DIR__)" if partner else "__DIR__"
        route = router.index("if($p==='/api/customer-order/approve'")
        # A multiline approval handler can already contain the checkout guard.
        boundary = re.search(r"\n\s*if\s*\(\s*\$p\s*===", router[route + 1:])
        end = route + 1 + boundary.start() if boundary else router.index("\n", route)
        approval_route = router[route:end]
        if "->assertApproval($o," in approval_route or "->prepareApproval($o," in approval_route:
            return (
                router[:route]
                + self._insert(approval_route, "->assertApproval($o,", "->prepareApproval($o,")
                + router[end:]
            )
        return (
            router[:route]
            + self._insert(
                router[route:end],
                approval,
                f"require_once {library}.'/lib/credit-checkout.php';"
                + "try{"
                + f"(new GpCreditCheckout())->prepareApproval($o,{total});"
                + "(new GpOrderWallet())->purchase($s,$o,now());}"
                + "catch(DomainException $error){fail($error->getMessage(),$error->getCode());}"
                + "(new GpCreditCheckout())->recordApproval($o);"
                + approval,
            )
            + router[end:]
        )

    def stage_agent_settlement_review(self, router: str) -> str:
        """Review an agent order before wallet reservation or an online payment handoff."""
        if "->startAgentReview($o," in router:
            return router
        validation = "            if(!is_int($walletAmount)||$walletAmount<0)fail('مبلغ کیف پول معتبر نیست.',422);"
        router = self._insert(
            router,
            validation,
            validation
            + """
            try {
                if($prior===null)(new GpCreditCheckout())->startAgentReview($o,$x['settlement_details']??[]);
                else $revisionService->assertAgentRevision($prior,$o,$x['settlement_details']??[]);
            } catch(DomainException $error){fail($error->getMessage(),$error->getCode());}""",
        )
        return self._insert(
            router,
            "(new GpCreditCheckout())->initialize($o,$prior,$walletAmount);\n                (new GpIranKishOrderPayment())",
            "if(($o['agent_settlement_review']['status']??'')!=='staff_review')"
            "(new GpCreditCheckout())->initialize($o,$prior,$walletAmount);\n"
            "                (new GpIranKishOrderPayment())",
        )

    def stage_irankish_order_payment(self, router: str) -> str:
        """Patch the installed or newly staged checkout using the same pricing anchor."""
        anchor = "                (new GpCreditCheckout())->initialize($o,$prior,$walletAmount);"
        marker = "->initialize($o,$prior,$x['settlement_details']??[],$walletAmount);"
        if marker in router:
            return router
        return self._insert(
            router,
            anchor,
            """                require_once dirname(__DIR__).'/lib/irankish-order-payment.php';
                if(($x['settlement_details']['cash_online']??false)===true){
                    require_once dirname(__DIR__).'/lib/irankish-wallet-client.php';
                    $client=GpIranKishWalletClient::configured(dirname(__DIR__).'/config/irankish-wallet.yaml');
                    if($client===null)fail('پرداخت آنلاین سفارش در دسترس نیست.',503);
                    $amount=$x['settlement_details']['cash_amount']??null;
                    if(!is_int($amount))fail('مبلغ پرداخت آنلاین معتبر نیست.',422);
                    $client->rials($amount);
                }
                if(!isset($prior['irankish_order_payment'])&&($x['settlement_details']['cash_online']??false)!==true)
                    (new GpCreditCheckout())->initialize($o,$prior,$walletAmount);
                (new GpIranKishOrderPayment())->initialize($o,$prior,$x['settlement_details']??[],$walletAmount);
""".rstrip(),
        )

    def stage_irankish_checkout(self, router: str) -> str:
        """Run normal pricing before bank handoff and consume the receipt on final submission."""
        if "$onlineCheckoutMode=" in router:
            return router
        origin = "if($origin!==''&&strcasecmp("
        # Bank POSTs cross origins by design. Only exempt the exact return URL.
        router = self._insert(
            router,
            origin,
            "if(parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)!=='/partners/api/wallet/irankish/callback'"
            "&&$origin!==''&&strcasecmp(",
        )
        capture = "    $result=db(true,function(&$s)use($x,$u,$isCustomer,$requestedPayment,$paymentLabels,$promoInput,$gpCustomerOrderFlow,$checkoutProofs,$paymentFiles,$revisionService,$revisionId,$revisionVersion){"
        router = self._insert(
            router,
            capture,
            """    $onlineCheckoutMode=$isCustomer?($x['online_checkout_mode']??''):'';
    $onlineCheckoutId=$isCustomer?($x['online_checkout_id']??null):null;
    unset($x['online_checkout_mode'],$x['online_checkout_id']);
    $onlineCheckout=null;
    if($isCustomer&&(($x['settlement_details']['cash_online']??false)===true||$onlineCheckoutMode!==''||$onlineCheckoutId!==null)){
        require_once dirname(__DIR__).'/lib/irankish-wallet.php';
        if(($x['settlement_details']['cash_online']??false)!==true
            || !in_array($onlineCheckoutMode,['prepare','finalize'],true)
            || ($onlineCheckoutMode==='prepare'&&$onlineCheckoutId!==null)
            || ($onlineCheckoutMode==='finalize'&&$onlineCheckoutId!==null&&!GpIranKishCheckout::validId($onlineCheckoutId)))
            fail('پرداخت آنلاین را پیش از ثبت نهایی از داخل نسخهٔ جدید اپ انجام دهید.',422);
        $onlineCheckout=new GpIranKishCheckout();
    }
    $result=db($onlineCheckoutMode!=='prepare',function(&$persisted)use($x,$u,$isCustomer,$requestedPayment,$paymentLabels,$promoInput,$gpCustomerOrderFlow,$checkoutProofs,$paymentFiles,$revisionService,$revisionId,$revisionVersion,$onlineCheckoutMode,$onlineCheckoutId,$onlineCheckout){
        if($onlineCheckoutMode==='prepare')$s=$persisted;
        else $s=&$persisted;
        if($onlineCheckoutMode==='finalize'&&$onlineCheckoutId!==null){
            try{
                $completed=$onlineCheckout->completed($s,$onlineCheckoutId,(int)$x['customer_id']);
                if($completed!==null)return ['online_completed'=>$completed];
            }catch(DomainException $error){fail($error->getMessage(),$error->getCode());}
        }""",
        )
        anchor = "        $history=$isCustomer?'سفارش توسط مشتری با فاکتور "
        # By this point all validation ran, including split, proofs and revision checks.
        router = self._insert(
            router,
            anchor,
            """        if($onlineCheckout!==null){
            try{
                $priorReceipt=$o['irankish_order_payment']['receipt']??null;
                if($onlineCheckoutMode==='prepare'&&$priorReceipt!==null)return ['online_already_confirmed'=>true];
                if($priorReceipt===null||$onlineCheckoutId!==null){
                    $fingerprint=$onlineCheckout->fingerprint($x,$o,$revisionId,$revisionVersion);
                    if($onlineCheckoutMode==='prepare')
                        return ['online_prepare'=>$fingerprint,'online_amount'=>$o['irankish_order_payment']['amount']];
                    if($onlineCheckoutId===null||$priorReceipt!==null)fail('ابتدا پرداخت آنلاین همین سفارش را بررسی کنید.',409);
                    $onlineCheckout->apply($s,$o,$onlineCheckoutId,$fingerprint);
                }
            }catch(DomainException $error){fail($error->getMessage(),$error->getCode());}
        }
"""
            + anchor,
        )
        result = "    if($checkoutProofs!==null)$checkoutProofs->commit();"
        return self._insert(
            router,
            result,
            """    if(isset($result['online_completed']))out($result['online_completed']);
    if(isset($result['online_already_confirmed']))out(['confirmed'=>true]);
    if(isset($result['online_prepare'])){
        $client=GpIranKishWalletClient::configured(dirname(__DIR__).'/config/irankish-wallet.yaml');
        if($client===null)fail('پرداخت آنلاین سفارش در دسترس نیست.',503);
        try{
            $gateway=new GpIranKishWallet($client,Closure::fromCallable('db'));
            out($gateway->startCheckout((int)$x['customer_id'],$result['online_amount'],$result['online_prepare'],now()));
        }catch(DomainException $error){fail($error->getMessage(),$error->getCode());}
        catch(Throwable $error){fail('درگاه ایران‌کیش پاسخ نداد. دوباره تلاش کنید.',502);}
    }
"""
            + result,
        )

    def stage_staff_wallet_cancellation(self, index: str) -> str:
        """Post the refund inside the existing admin cancel transaction."""
        route = "if($p==='/api/customer-order/cancel'&&$m==='POST')"
        start = index.index(route)
        end = index.index("\n", start)
        status = "$o['status']='لغو شد';"
        hook = (
            "require_once __DIR__.'/lib/order-wallet.php';"
            "try{(new GpOrderWallet())->creditStaffCancellation($s,$o,(int)$u['id'],now());}"
            "catch(DomainException $error){fail($error->getMessage(),$error->getCode());}"
        )
        return index[:start] + self._insert(index[start:end], status, hook + status) + index[end:]

    def stage_settlement_progress(self, index: str, app: str) -> tuple[str, str]:
        """Use the accounting projection in the existing automation payment column and detail views."""
        decorator = "function gp_decorate_order($s,$o){\n"
        index = self._insert(
            index,
            decorator,
            decorator + " require_once __DIR__.'/lib/order-settlement-progress.php';\n"
            " static $settlementProgress;\n"
            " $settlementProgress=$settlementProgress??new GpOrderSettlementProgress(new GpCreditModel());\n"
            " $o['settlement_progress']=$settlementProgress->read($o);\n",
        )
        projection = " $o['settlement_progress']=$settlementProgress->read($o);\n"
        index = self._insert(
            index,
            projection,
            projection + " require_once __DIR__.'/lib/order-display.php';\n"
            " $o=GpOrderDisplay::decorate($o);\n",
        )
        row = '<td><span class="badge ${payClass(o.payment_status)}">${esc(o.payment_status)}</span></td><td><span class="badge ${statusClass(o.status)}">'
        new_row = '<td>${window.gpOrderFollowup?.settlementHtml(o,detailPayBadge(o.payment_status))??detailPayBadge(o.payment_status)}</td><td><span class="badge ${statusClass(o.status)}">'
        # The dashboard has a similar row, so scope the patch to the Orders list.
        prefix, marker, rest = app.partition("function renderOrders(){")
        orders, end, suffix = rest.partition("function goOrderPage(")
        if not marker or not end:
            raise ValueError("Orders list renderer not found.")
        listing = "let all=orderFiltered(),"
        if "gpOrderFollowup?.showInOrderList" not in orders:
            orders = self._insert(
                orders,
                listing,
                "let all=orderFiltered().filter(o=>window.gpOrderFollowup?.showInOrderList(o)??true),",
            )
        items = "${itemSummary(o)}"
        orders = orders.replace(items + "${window.gpOrderFollowup?.amendmentHtml(o)??''}", items, 1)
        orders = self._insert(
            orders,
            items,
            "${window.gpOrderFollowup?.orderItemsHtml(o)??itemSummary(o)}",
        )
        app = prefix + marker + self._insert(orders, row, new_row) + end + suffix
        app = self._insert(
            app,
            marker,
            marker + "window.gpOrderFollowup?.renderPreorders?.();",
        )
        old_badge = "${detailPayBadge(o.payment_status)}${o.payment_method_label?"
        new_badge = "${window.gpOrderFollowup?.settlementHtml(o,detailPayBadge(o.payment_status))??detailPayBadge(o.payment_status)}${o.payment_method_label?"
        single_badge = new_badge.replace("o.payment_method_label?", "!o.online_payment_label&&o.payment_method_label?")
        if single_badge not in app:
            if new_badge not in app:
                app = self._insert(app, old_badge, new_badge)
            app = self._insert(app, new_badge, single_badge)
        modal = '${paymentDetailHtml(o)}<select id="pstatus"'
        app = self._insert(
            app, modal, "${window.gpOrderFollowup?.settlementHtml(o)??''}" + modal
        )
        return index, self.stage_status_invoice(app)

    def stage_status_invoice(self, app: str) -> str:
        """Use the revised invoice for the status dialog's item summary."""
        return self._insert(
            app,
            "${prepItems(o)}",
            "${window.gpOrderFollowup?.statusItemsHtml?.(o,prepItems(o))??prepItems(o)}",
        )

    def stage_customer_order_display(self, router: str) -> str:
        """Decorate the customer list after its existing authorization and filtering."""
        anchor = "if($p==='/api/orders'&&$m==='GET')"
        start = router.index(anchor)
        next_route = re.search(r"(?m)^[ \t]*if\s*\(\s*\$p\b", router[start + len(anchor):])
        if next_route is None:
            raise ValueError("Customer orders handler boundary not found.")
        end = start + len(anchor) + next_route.start()
        handler = router[start:end]
        if "GpOrderDisplay::respondCustomer(" in handler:
            return router
        if not re.search(r"\$u\s*=\s*auth\s*\(", handler):
            raise ValueError("Customer orders authentication anchor not found.")
        handler = self._insert(handler, anchor + "{", anchor + "{"
            "require_once dirname(__DIR__).'/lib/order-display.php';")
        handler = self._insert(handler, "out(", "GpOrderDisplay::respondCustomer($u,")
        return router[:start] + handler + router[end:]

    def stage_customer_order_cards(self, web: str) -> str:
        """Show the amendment total and verified channel in the customer's order card."""
        anchor = 'if (line)\n                card.append(this.detailLine("اقلام سفارش", line));'
        web = self._insert(
            web,
            anchor,
            anchor + '\n            const proposedInvoice = r521Record(order.invoice_amendment);'
            '\n            if (typeof proposedInvoice.total === "number")'
            '\n                card.append(this.detailLine(r521Text(proposedInvoice.label), r521Money(proposedInvoice.total)));'
            '\n            if (order.online_payment_label)'
            '\n                card.append(this.detailLine("روش پرداخت", r521Text(order.online_payment_label)));',
        )
        receipt = 'card.append(this.detailLine("روش پرداخت", r521Text(order.online_payment_label)));'
        return self._insert(
            web,
            receipt,
            receipt + '\n            const onlineReceipt = r521Record(order.online_payment_receipt);'
            '\n            if (onlineReceipt.reference)'
            '\n                card.append(this.detailLine("کد پیگیری ایران‌کیش", r521Text(onlineReceipt.reference)));',
        )

    def stage_bijak_notes(self, index: str) -> str:
        """Attach notes after the existing print route has authorized and loaded the order."""
        route = "if($p==='/pdf/order-details')"
        start = index.index(route)
        order = re.search(r"\[\s*\$o\s*,[^;]+?\]\s*=\s*\$d\s*;", index[start:start + 2400])
        if order is None:
            raise ValueError("Order print data anchor missing.")
        head = start + order.end()
        hook = """
    require_once __DIR__.'/lib/bijak-notes.php';
    $bijakNote = (string)($o['notes'] ?? '');
    if (trim($bijakNote) !== '') {
        ob_start(static fn(string $html): string => (new GpBijakNotes())->render($html, $bijakNote));
    }
"""
        # Previously published routers already contain the renderer hook.
        if not index.startswith(hook, head):
            index = index[:head] + hook + index[head:]
        # Opening the print view again must load the current saved order note.
        cache_header = "    header('Cache-Control: private, no-store');\n"
        hook_end = head + len(hook)
        if not index.startswith(cache_header, hook_end):
            index = index[:hook_end] + cache_header + index[hook_end:]
        return index

    def stage_staff_order_edit(self, index: str) -> str:
        """Record order edits within the authenticated editor's existing transaction."""
        hook = "gp_staff_order_edit_transaction($x,$u,"
        route = re.search(
            r"(?m)^[ \t]*if\s*\(\s*\$p\s*===\s*'/api/orders/edit'"
            r"(?:\s*&&\s*\$m\s*===\s*'POST')?\s*\)\s*\{",
            index,
        )
        if route is None:
            raise ValueError("Automation order edit route not found.")
        tail = index[route.end():]
        next_route = re.search(r"(?m)^[ \t]*if\s*\(\s*\$p\b", tail)
        end = route.end() + (next_route.start() if next_route else len(tail))
        editor = index[route.start():end]
        if hook in editor:
            return index
        writes = list(re.finditer(r"\bdb\s*\(\s*true\s*,", editor))
        if len(writes) != 1:
            raise ValueError("Automation order edit transaction is ambiguous.")
        write = writes[0]
        before = editor[:write.start()]
        if not re.search(r"\$u\s*=\s*auth\s*\(", before) or not re.search(
            r"\$x\s*=\s*input\s*\(", before
        ):
            raise ValueError("Automation order edit authentication or input anchor missing.")
        loader = "if($p==='/api/orders/edit')require_once __DIR__.'/lib/order-edit-review.php';\n"
        return (
            index[:route.start()] + loader + before + hook + editor[write.end():] + index[end:]
        )

    def stage_followup(
        self, index: str, app: str, source: Path, output: Path
    ) -> tuple[str, str]:
        """Publish both authenticated follow-up routes and the staff order controls."""
        loader = "require __DIR__.'/lib/portal-activity-routes.php';"
        index = self._insert(
            index, loader, "require __DIR__.'/lib/order-followup-route.php';\n" + loader
        )
        followup_route = "require __DIR__.'/lib/order-followup-route.php';"
        index = self._insert(
            index, followup_route,
            "require __DIR__.'/lib/warehouse-operations-route.php';\n" + followup_route,
        )
        # Refuse to replace a credit implementation changed independently on the host.
        credit = Path(self.credit_library)
        live = (source / credit).read_bytes()
        candidate = (self._package / credit).read_bytes()
        if (
            live != candidate
            and sha256(live).hexdigest() not in self._credit_base_hashes
        ):
            raise ValueError(
                "The live credit library differs from the reviewed baseline."
            )
        (output / credit).parent.mkdir(parents=True, exist_ok=True)
        (output / credit).write_bytes(candidate)
        script = '<script defer src="/assets/order-followup.js?v=28"></script>'
        for previous_version in range(1, 28):
            old_script = f'<script defer src="/assets/order-followup.js?v={previous_version}"></script>'
            if old_script in app:
                app = self._insert(app, old_script, script)
        if script not in app:
            app = self._insert(
                app, self._messages_v3, self._messages_v3 + "\n" + script
            )
        shipping_script = '<script defer src="/assets/order-shipping-receipts.js?v=1"></script>'
        if shipping_script not in app:
            app = self._insert(app, script, shipping_script + "\n" + script)
        return_script = f'<script defer src="/assets/{self.order_return_asset}?v=2"></script>'
        if return_script not in app:
            legacy = re.search(r'<script[^>]+src="/assets/order-return-exchange-v[123]\.js(?:\?[^"]*)?"[^>]*></script>', app)
            if legacy:
                app = self._insert(app, legacy.group(), return_script)
            else:
                app = self._insert(app, script, return_script + "\n" + script)
        old_operations = ('<link rel="stylesheet" href="/assets/warehouse-operations.css?v=1">\n'
                          '<script defer src="/assets/warehouse-operations.js?v=1"></script>')
        operations = old_operations.replace("?v=1", "?v=2")
        if old_operations in app:
            app = self._insert(app, old_operations, operations)
        elif operations not in app:
            app = self._insert(app, script, script + "\n" + operations)
        alerts = """<button class="gp-order-alerts" type="button" id="gpOrderAlerts" aria-haspopup="dialog" aria-label="اعلان‌های سفارش" title="اعلان‌های سفارش" hidden>
  <span aria-hidden="true">🔔</span><span class="gp-order-alert-badge" id="gpOrderAlertsCount" hidden></span>
</button>
<dialog class="gp-order-alerts-dialog" id="gpOrderAlertsDialog" aria-labelledby="gpOrderAlertsTitle" dir="rtl">
  <div><div class="gp-order-alerts-heading"><h2 id="gpOrderAlertsTitle">اعلان‌های سفارش</h2>
  <form method="dialog"><button class="btn2" type="submit" autofocus>بستن</button></form></div>
  <p id="gpOrderAlertsStatus" role="status">در حال دریافت اعلان‌ها…</p><ul id="gpOrderAlertsList"></ul></div>
</dialog>
"""
        header = '<div id="app" class="hidden"><header>'
        old_button = """<button class="gp-order-alerts" type="button" id="gpOrderAlerts" aria-haspopup="dialog" hidden>
  <span aria-hidden="true">🔔</span><span>اعلان‌های سفارش</span><span class="gp-order-alert-badge" id="gpOrderAlertsCount" hidden></span>
</button>"""
        if old_button in app:
            app = self._insert(app, old_button, alerts.split("\n<dialog", 1)[0])
        elif 'id="gpOrderAlerts"' not in app:
            app = self._insert(app, header, header + alerts)
        app = self.stage_followup_styles(app)
        legacy = "$('orderDetailOverlay').classList.remove('hidden')}\nfunction closeOrderDetails()"
        app = self._insert(
            app,
            legacy,
            "$('orderDetailOverlay').classList.remove('hidden');"
            "window.gpOrderFollowup?.mount($('orderDetailBody'),o.id,section)}\nfunction closeOrderDetails()",
        )
        app = self._insert(
            app,
            "async function openOrderDetails(id){await ensureOrderSerialMeta(id);",
            "async function openOrderDetails(id,section='overview'){await ensureOrderSerialMeta(id);",
        )
        poll = "async function pollNotif(){if(!ME)return;try{"
        app = self._insert(app, poll, poll + "window.gpOrderFollowup?.updateAlerts();")
        return index, app

    def stage_followup_styles(self, app: str) -> str:
        """Replace the known legacy links and load each stylesheet exactly once."""
        shipping = '<link rel="stylesheet" href="/assets/order-shipping-receipts.css?v=1">'
        followup = '<link rel="stylesheet" href="/assets/order-followup.css?v=14">'
        dock = '<link rel="stylesheet" href="/assets/order-details-v2-approved-20261024.css'
        app = re.sub(
            r'<link rel="stylesheet" href="/assets/order-followup\.css\?v=(?:[1-9]|1[0-4])">\r?\n?',
            "",
            app,
        )
        app = app.replace(shipping + "\n", "").replace(shipping, "")
        return self._insert(app, dock, followup + "\n" + shipping + "\n" + dock)

    def stage_panel_switches(
        self, app: str, router: str, source: Path, output: Path
    ) -> str:
        """Publish the form's current switch options and preserve each order line's choice."""
        form = re.search(r'<div id="pspSelect"[^>]*>(.*?)</div>', app, re.DOTALL)
        if form is None:
            raise ValueError("Automation switch list is missing.")
        options = [
            unescape(label)
            for label in re.findall(r'<input\b[^>]*\bvalue="([^"]+)"', form[1])
        ]
        if not options or len(set(options)) != len(options):
            raise ValueError("Automation switch options are empty or duplicated.")
        policy = output / "config/portal-panel-switches.yaml"
        policy.parent.mkdir(parents=True, exist_ok=True)
        policy.write_text(json.dumps(options, ensure_ascii=False) + "\n")
        flow = Path(self.order_flow_library)
        identity = '$identity = $name . "\\0" . $key;'
        (output / flow).parent.mkdir(parents=True, exist_ok=True)
        (output / flow).write_text(
            self._insert(
                (source / flow).read_text(),
                identity,
                "$identity = $name . \"\\0\" . $key . \"\\0\" . (is_string($item['panel_switch'] ?? null) ? $item['panel_switch'] : '');",
            )
        )
        loader = "require_once dirname(__DIR__).'/lib/native-order-flow-routes.php';"
        router = self._insert(
            router,
            loader,
            "require dirname(__DIR__).'/lib/portal-panel-switches-route.php';\n"
            + loader,
        )
        prepare = "        $subtotal=0;$items=[];$requested=[];$seenItems=[];"
        legacy_prepare = "        $panelSwitches=null;$selectedPanels=[];\n" + prepare
        router = self._insert(
            router,
            legacy_prepare if legacy_prepare in router else prepare,
            "        $panelSwitches=null;$selectedPanels=[];"
            "$switchProducts=array_column($s['products'],null,'name');\n" + prepare,
        )
        key = "$purchaseIdentity=$isCustomer?$name.\"\\0\".trim((string)($it['price_key']??'')):$name;"
        old_switches = (
            "$switch='';if($isCustomer&&array_key_exists('panel_switch',$it)){"
            "require_once dirname(__DIR__).'/lib/portal-panel-switches.php';"
            "$panelSwitches=$panelSwitches??GpPortalPanelSwitches::published();"
            "try{$switch=$panelSwitches->choice($it);}catch(InvalidArgumentException $e){fail($e->getMessage(),422);}"
            "if($switch!=='')$selectedPanels[$switch]=true;}\n            "
            "$purchaseIdentity=$isCustomer?$name.\"\\0\".trim((string)($it['price_key']??'')).\"\\0\".$switch:$name;"
        )
        new_switches = old_switches.replace(
            "if($isCustomer&&array_key_exists('panel_switch',$it)){", "if($isCustomer){"
        ).replace("$panelSwitches->choice($it)", "$panelSwitches->choice($it,$switchProducts[$name]??null)")
        router = self._insert(router, old_switches if old_switches in router else key, new_switches)
        amount = "$subtotal+=$line;"
        router = self._insert(
            router,
            amount,
            "if($switch!=='')$items[count($items)-1]['panel_switch']=$switch;" + amount,
        )
        store = "$o['purchase_items']=$purchaseItems;"
        return self._insert(
            router,
            store,
            store
            + "if($selectedPanels){$o['panels']=array_keys($selectedPanels);$o['psp']=$o['panels'][0];}",
        )

    def stage_product_panel_switch(self, index: str, app: str) -> tuple[str, str]:
        """Keep product switch settings in the existing product forms and write transactions."""
        product_section = '<section id="products" class="tab hidden">'
        app = self._insert(
            app, product_section,
            '<style>#products .gp-product-add{grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));'
            'align-items:center;gap:7px;max-width:760px}#products .gp-product-add>input{min-height:34px;padding:5px 8px}'
            '#products .gp-product-add fieldset{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:4px 12px;'
            'padding:4px 8px;margin:0;min-width:0}#products .gp-product-add fieldset label{display:inline-flex;'
            'align-items:center;gap:4px;font-size:12px;white-space:nowrap}#products .gp-product-add fieldset input{'
            'min-height:0;margin:0}</style>' + product_section,
        )
        add_grid = '<div class="grid"><input id="productName"'
        app = self._insert(app, add_grid, '<div class="grid gp-product-add"><input id="productName"')
        form_options = re.search(r'<div id="pspSelect"[^>]*>(.*?)</div>', app, re.DOTALL)
        if form_options is None:
            raise ValueError("Automation switch list is missing.")
        labels = [unescape(label) for label in re.findall(r'<input\b[^>]*\bvalue="([^"]+)"', form_options[1])]
        if not labels:
            raise ValueError("Automation switch list is empty.")
        for action in ("add", "edit"):
            route = f"if($p==='/api/products/{action}'&&$m==='POST')"
            start = index.index(route)
            end = index.index("\n", start)
            current = index[start:end]
            hook = "$serial=!empty($x['serial_required']);"
            current = current.replace(
                "GpPortalPanelSwitches::productSetting($x)",
                "GpPortalPanelSwitches::published()->productSetting($x)",
            )
            current = self._insert(
                current,
                hook,
                "require_once __DIR__.'/lib/portal-panel-switches.php';"
                "try{$switchSetting=GpPortalPanelSwitches::published()->productSetting($x);}"
                "catch(InvalidArgumentException $error){fail($error->getMessage(),422);}"
                + hook,
            )
            current = self._insert(
                current,
                "'serial_required'=>$serial]",
                "'serial_required'=>$serial]+$switchSetting",
            )
            index = index[:start] + current + index[end:]
        helpers = (
            "function productSwitchModels(id){return Array.from(document.querySelectorAll('#'+id+' input:checked'),input=>input.value)}\n"
            "function setProductSwitchModels(id,product){const models=product.panel_switch_models;"
            "document.querySelectorAll('#'+id+' input').forEach(input=>{input.checked=Array.isArray(models)?models.includes(input.value):product.panel_switch_enabled===true})}\n"
        )
        app = self._insert(app, "function toggleProductSerialFields()", helpers + "function toggleProductSerialFields()")
        for prefix, check in (("product", ""), ("editProduct", "${p.panel_switch_enabled===true?'checked':''}")):
            pattern = prefix + "Pattern"
            control = prefix + "PanelSwitch"
            anchor = f'<input id="{pattern}"'
            legacy = (f'<label><input type="checkbox" style="width:auto" id="{control}" {check}> انتخاب سوئیچ در اپ</label>')
            app = app.replace(legacy, "")
            labels_html = "".join(
                f'<label><input type="checkbox" style="width:auto" value="{escape(label, quote=True)}"> {escape(label)}</label>'
                for label in labels
            )
            app = self._insert(app, anchor, f'<fieldset id="{control}"><legend>مدل‌های سوئیچ در اپ</legend>{labels_html}</fieldset>' + anchor)
            form = f"pattern:$('{pattern}').value.trim()"
            app = app.replace(f"panel_switch_enabled:$('{control}').checked,", "")
            app = self._insert(app, form, f"panel_switch_models:productSwitchModels('{control}')," + form)
            if prefix == "product":
                reset = "$('productSerialRequired').checked=false;"
                app = app.replace(reset + f"$('{control}').checked=false;", reset)
                app = self._insert(app, reset, reset + f"setProductSwitchModels('{control}',{{}});")
            else:
                anchor_edit = "onclick=\"closeModal()\">بستن</button></div>`)}\nfunction toggleEditProductSerial"
                app = self._insert(app, anchor_edit, anchor_edit.replace("`)}", f"`);setProductSwitchModels('{control}',p)}}"))
        return index, app

    def stage_delegate_authentication(self, router: str, *, partner: bool) -> str:
        """Enforce a delegate account's restrictions wherever an API authorizes it."""
        if "/* GP_PORTAL_DELEGATE_ACCESS */" in router:
            return router
        auth = re.search(r"(?m)^function auth\([^\n]+return \$u;\}", router)
        if auth is None:
            raise ValueError("Expected the customer authentication function.")
        guard = """
/* GP_PORTAL_DELEGATE_ACCESS */
if(!empty($u['portal_delegate_owner'])&&isset($u['portal_access_level'])){
    global $p,$m;
    require_once GP_ACCOUNT_ROOT.'/lib/portal-account.php';
    try{
        (new GpPortalAccount())->assertDelegateRoute($u,$m??'',$p??'',
            $m==='POST'&&in_array($p,['/api/order-followup','/api/orders/add'],true)?(array)input():[]);
    }catch(DomainException $error){fail($error->getMessage(),$error->getCode());}
}
"""
        root = "dirname(__DIR__)" if partner else "__DIR__"
        position = auth.end() - len("return $u;}")
        return router[:position] + guard.replace("GP_ACCOUNT_ROOT", root) + router[position:]

    def stage_wallet_panel(self, app: str) -> str:
        """Keep one wallet at its existing location across repeated releases."""
        panels = list(self._wallet_panel_pattern.finditer(app))
        if not panels:
            anchor = self._section + self._card + self._activity_card
            return self._insert(app, anchor, anchor + self._wallet_panel)
        for panel in reversed(panels[1:]):
            app = app[:panel.start()] + app[panel.end():]
        panel = panels[0]
        return app[:panel.start()] + self._wallet_panel.strip() + app[panel.end():]

    def stage_account_refunds(self, app: str, partner: str | None) -> tuple[str, str | None]:
        """Install the finance wallet script and authenticated customer account routes."""
        current = 'src="/assets/portal-wallet-report.js?v=6"'
        if current not in app:
            old = 'src="/assets/portal-wallet-report.js?v=5"'
            if old not in app:
                old = 'src="/assets/portal-wallet-report.js?v=4"'
            app = self._insert(app, old, current)
        if partner is not None:
            anchor = "require dirname(__DIR__).'/lib/order-followup-route.php';"
            for filename in ("portal-account-route.php", "wallet-refund-route.php"):
                loader = f"require dirname(__DIR__).'/lib/{filename}';"
                if loader not in partner:
                    partner = self._insert(partner, anchor, loader + "\n" + anchor)
            partner = self.stage_delegate_authentication(partner, partner=True)
            shipping = "        $history=$isCustomer?'سفارش توسط مشتری با فاکتور "
            delivery_date = """
        if($isCustomer){
            $suggestedDate=$x['suggested_shipping_date']??'';
            if(!is_string($suggestedDate)||($suggestedDate!==''&&
                !preg_match('~^1[34][0-9]{2}/(?:0[1-9]|1[0-2])/(?:0[1-9]|[12][0-9]|3[01])$~D',$suggestedDate))){
                fail('تاریخ پیشنهادی ارسال معتبر نیست.',422);
            }
            if($suggestedDate!=='')$o['suggested_shipping_date']=$suggestedDate;
        }
"""
            # Previously staged routers call a normalizer defined only by the automation entry point.
            legacy_date = delivery_date.replace(
                "$suggestedDate!==''&&\n", "$suggestedDate!==''&&(\n"
            ).replace(
                "$suggestedDate))){",
                "$suggestedDate)\n                ||normalize_jalali_input($suggestedDate)!==$suggestedDate))){",
            )
            previous_fix = delivery_date.replace(
                "            if(!is_string($suggestedDate)",
                "            // The checkout accepts canonical dates, so reporting normalization is unnecessary.\n"
                "            if(!is_string($suggestedDate)",
            )
            for existing in (legacy_date, previous_fix):
                partner = partner.replace(existing, "")
            partner = self._insert(partner, shipping, delivery_date + shipping)
        return app, partner

    def stage(
        self, source: Path, output: Path, partner_router: Path | None = None
    ) -> None:
        """Write a candidate only after verifying all source anchors."""
        if source.resolve() == output.resolve():
            raise ValueError("Choose a distinct staging directory.")
        index = self._insert(
            (source / "index.php").read_text(),
            self._route,
            "require __DIR__.'/lib/customer-purchase-report-route.php';\n"
            "require __DIR__.'/lib/portal-messages-routes.php';\n" + self._route,
        )
        report_loader = "require __DIR__.'/lib/customer-purchase-report-route.php';"
        index = self._insert(
            index,
            report_loader,
            "require __DIR__.'/lib/portal-activity-routes.php';\n" + report_loader,
        )
        index = self._insert(
            index,
            self._approval,
            "if($action!=='approve')fail('عملیات نامعتبر است');"
            "if(isset($r['national_id'])){"
            "if(($x['identity_reviewed']??false)!==true)fail('ابتدا هویت متقاضی را بررسی کنید',422);"
            "$r['identity_verified_at']=now();}"
            "$mobile=",
        )
        app = self._insert(
            (source / "app.html").read_text()
            .replace('src="/assets/portal-wallet-report.js?v=5"', 'src="/assets/portal-wallet-report.js?v=4"')
            .replace('src="/assets/portal-wallet-report.js?v=6"', 'src="/assets/portal-wallet-report.js?v=4"'),
            self._section,
            self._section + self._card,
        )
        app = self._insert(
            app, self._customer_section, self._customer_section + self._membership_card
        )
        checkbox_anchor = "<!-- GP_TOGGLE_SWITCH_CL_V2_20261026 -->"
        checkbox_stylesheet = '<link rel="stylesheet" href="/assets/automation-animated-checkbox.css?v=1">'
        app = self._insert(
            app, checkbox_anchor, f"{checkbox_stylesheet}\n{checkbox_anchor}"
        )
        app = self._insert(
            app,
            self._section + self._card,
            self._section + self._card + self._activity_card,
        )
        closing = "\n</body></html>"
        if self._messages_v2 not in app and self._messages_v3 not in app:
            if self._messages_script not in app:
                app = self._insert(
                    app,
                    closing,
                    "\n" + self._script + "\n" + self._messages_script + closing,
                )
            app = self._insert(app, self._script, self._reports_v2)
            app = self._insert(
                app, self._messages_script, self._messages_v2 + "\n" + self._new_assets
            )
        app = self._insert(app, self._messages_v2, self._messages_v3)
        app = self._insert(
            app, self._legacy_registration, "let showPanel=x.dataset.portalPanel===key;"
        )
        if (
            self._recipient_assets not in app
            and self._workspace_assets not in app
            and self._customer_menu_assets not in app
            and self._wallet_credit_assets not in app
            and self._irankish_assets not in app
            and self._settings_menu_assets not in app
            and self._wallet_search_assets not in app
            and self._consignment_assets not in app
            and self._sidebar_rail_assets not in app
            and self._report_icon_assets not in app
            and self._report_submenu_assets not in app
        ):
            if self._current_assets not in app:
                if self._sidebar_release not in app:
                    app = self._insert(app, self._old_assets, self._new_assets)
                    app = self._insert(app, self._new_assets, self._sidebar_release)
                app = self._insert(app, self._sidebar_release, self._current_assets)
            app = self._insert(app, self._current_assets, self._report_submenu_assets)
        if all(
            marker not in app
            for marker in (
                self._sidebar_rail_assets,
                self._recipient_assets,
                self._workspace_assets,
                self._customer_menu_assets,
                self._wallet_credit_assets,
                self._irankish_assets,
                self._settings_menu_assets,
                self._wallet_search_assets,
                self._consignment_assets,
            )
        ):
            app = self._insert(
                app, self._report_submenu_assets, self._report_icon_assets
            )
            app = self._insert(app, self._report_icon_assets, self._sidebar_rail_assets)
        if all(
            marker not in app
            for marker in (self._wallet_credit_assets, self._irankish_assets, self._settings_menu_assets, self._wallet_search_assets, self._consignment_assets)
        ):
            if self._customer_menu_assets not in app:
                if self._workspace_assets not in app:
                    app = self._insert(app, self._sidebar_rail_assets, self._recipient_assets)
                app = self._insert(app, self._recipient_assets, self._workspace_assets)
                app = self._insert(app, self._workspace_assets, self._customer_menu_assets)
            app = self._insert(app, self._customer_menu_assets, self._wallet_credit_assets)
        if all(marker not in app for marker in (self._settings_menu_assets, self._wallet_search_assets, self._consignment_assets)):
            app = self._insert(app, self._wallet_credit_assets, self._irankish_assets)
            app = self._insert(app, self._irankish_assets, self._settings_menu_assets)
        if self._consignment_assets not in app:
            app = self._insert(app, self._settings_menu_assets, self._wallet_search_assets)
            app = self._insert(app, self._wallet_search_assets, self._consignment_assets)
        app = self.stage_wallet_panel(app)
        if self._consignment_search_card not in app:
            app = self._insert(app, self._wallet_panel, self._wallet_panel + self._consignment_card)
            app = self._insert(app, self._consignment_card, self._consignment_search_card)
        app = self._insert(
            app,
            "portalAdmin:['admin'],",
            "portalAdmin:['admin'],gpPortalWalletPage:['finance'],",
        )
        app = self._insert(
            app,
            "gpPortalWalletPage:['finance'],",
            "gpPortalWalletPage:['finance'],gpCustomerConsignmentsPage:['admin','sales'],",
        )
        credit_loader = "require_once __DIR__.'/lib/customer-credit-routes.php';"
        index = self._insert(
            index,
            credit_loader,
            "require __DIR__.'/lib/portal-wallet-report-route.php';\n" + credit_loader,
        )
        wallet_route = "require __DIR__.'/lib/portal-wallet-report-route.php';"
        index = self._insert(
            index, wallet_route, "require __DIR__.'/lib/customer-consignments-route.php';\n" + wallet_route
        )
        for name in self.sidebar_assets:
            asset = Path("assets", name)
            text = (source / asset).read_text()
            target = output / asset
            target.parent.mkdir(parents=True, exist_ok=True)
            if self._reports_entry not in text:
                text = self._insert(text, self._sales_entry, self._portal_entry)
            text = text.replace(self._workspace_nav_entry, self._reports_entry, 1)
            orders_entry = "      $('gpOrders'),"
            text = text.replace(orders_entry + "\n      $('gpPreordersButton'),", orders_entry, 1)
            target.write_text(self._insert(text, self._portal_entry, self._reports_entry))
            start = f'src="/{asset.as_posix()}?'
            _, found, tail = app.partition(start)
            query, end, _ = tail.partition('"')
            if not found or not end:
                raise ValueError(f"Expected a versioned loader for {asset}")
            current_query = re.sub(r"&portalreports=[3-8]$", "", query)
            app = self._insert(
                app,
                start + query + end,
                start + current_query + "&portalreports=8" + end,
            )
        form_loaders = (
            '<link rel="stylesheet" href="/assets/automation-forms.css?v=1">\n'
            '<script defer src="/assets/automation-forms.js?v=1"></script>'
        )
        old_form_styles = 'href="/assets/automation-forms.css?v=1"'
        new_form_styles = 'href="/assets/automation-forms.css?v=2"'
        current_form_styles = 'href="/assets/automation-forms.css?v=3"'
        if new_form_styles not in app and current_form_styles not in app:
            app = self._insert(app, closing, "\n" + form_loaders + closing)
            app = self._insert(app, old_form_styles, new_form_styles)
        app = self._insert(app, new_form_styles, current_form_styles)
        app = self._insert(app, 'src="/assets/automation-forms.js?v=1"', 'src="/assets/automation-forms.js?v=2"')
        total_prompt = "prompt('مبلغ نهایی قابل پرداخت (تومان):',moneyInputValue(estimated||0))"
        app = app.replace(
            total_prompt,
            "await window.gpAutomationForms.promptAmount('مبلغ نهایی قابل پرداخت (تومان)',estimated||0)",
            1,
        )
        app = self._insert(
            app,
            """map(([category,rows],idx)=>`<details class="sms-template-group" ${idx===0?'open':''}>""",
            'map(([category,rows])=>`<details class="sms-template-group" open>',
        )
        consignment_v2 = self._consignment_script.replace("?v=1", "?v=2")
        if consignment_v2 not in app:
            app = self._insert(app, closing, "\n" + self._consignment_script + closing)
            app = self._insert(app, self._consignment_script, consignment_v2)
        for name in self.offer_editor_assets:
            app = self._insert(
                app,
                f'/assets/{name}?v=20261031scope"',
                f'/assets/{name}?v=20261117checks"',
            )
        app = self.stage_console(app, source, output)
        app = self.stage_proof_documents(app, source, output)
        index = self.stage_bijak_notes(index)
        index = self.stage_staff_order_edit(index)
        index, app = self.stage_followup(index, app, source, output)
        index, app = self.stage_settlement_progress(index, app)
        index, app = self.stage_product_panel_switch(index, app)
        dock_path = Path("assets", self.dock_asset)
        copyfile(self._package / dock_path, output / dock_path)
        dock_url = f'href="/{dock_path.as_posix()}?v=1&whfix=20261028a'
        if dock_url + '&dock=6"' not in app:
            if dock_url + '&dock=5"' not in app:
                if dock_url + '&dock=4"' not in app:
                    if dock_url + '&dock=3"' not in app:
                        app = self._insert(app, dock_url + '"', dock_url + '&dock=2"')
                        app = self._insert(app, dock_url + '&dock=2"', dock_url + '&dock=3"')
                    app = self._insert(app, dock_url + '&dock=3"', dock_url + '&dock=4"')
                app = self._insert(app, dock_url + '&dock=4"', dock_url + '&dock=5"')
            app = self._insert(app, dock_url + '&dock=5"', dock_url + '&dock=6"')
        dock_script_url = f'/assets/{self.dock_script}?v=2&whfix=20261028a'
        app = self._insert(app, dock_script_url + '"', dock_script_url + '&dock=5"')
        router = None
        if partner_router is not None:
            anchor = "if($p==='/api/register'&&$m==='POST')"
            router = self._insert(
                partner_router.read_text(),
                anchor,
                "require __DIR__.'/lib/portal-membership-route.php';\n"
                "require __DIR__.'/lib/portal-messages-routes.php';\n" + anchor,
            )
            membership_loader = "require __DIR__.'/lib/portal-membership-route.php';"
            router = self._insert(
                router,
                membership_loader,
                self._activity_route + "\n" + membership_loader,
            )
            proof_route = (
                "require dirname(__DIR__).'/lib/order-proof-upload-route.php';"
            )
            router = self._insert(
                router, self._activity_route, proof_route + "\n" + self._activity_route
            )
            router = self._insert(
                router,
                proof_route,
                "require dirname(__DIR__).'/lib/order-followup-route.php';\n"
                + proof_route,
            )
            wallet_router = "require dirname(__DIR__).'/lib/order-followup-route.php';"
            router = self._insert(
                router,
                wallet_router,
                "require dirname(__DIR__).'/lib/irankish-wallet-route.php';\n"
                + wallet_router,
            )
            stock = "function warehouse_free_stock($s,$product){$n=0;"
            router = self._insert(
                router,
                stock + "foreach($s['inventory']??[] as $iv)",
                stock
                + "$policy=json_decode(file_get_contents(dirname(__DIR__).'/config/portal-stock.yaml'),true,512,JSON_THROW_ON_ERROR);"
                + "$wholesale=$policy['wholesale_warehouse_id']??null;"
                + "if(!is_int($wholesale)||$wholesale<1)throw new RuntimeException('Invalid portal stock policy');"
                + "foreach($s['inventory']??[] as $iv)",
            )
            # The web catalog uses bootstrap while Android uses /api/catalog.
            router = self._insert(
                router,
                "if(!empty($iv['order_id']))continue;\n            $name=(string)($iv['product']??'');",
                "if(!empty($iv['order_id'])||(int)($iv['warehouse_id']??$wholesale)!==$wholesale)continue;\n"
                "            $name=(string)($iv['product']??'');",
            )
            router = self._insert(
                router,
                "        $free=[];\n        foreach($s['inventory']",
                "        $policy=json_decode(file_get_contents(dirname(__DIR__).'/config/portal-stock.yaml'),true,512,JSON_THROW_ON_ERROR);\n"
                "        $wholesale=$policy['wholesale_warehouse_id'];\n        $free=[];\n        foreach($s['inventory']",
            )
            router = self._insert(
                router,
                "&&empty($iv['order_id']))$n++;return $n;}",
                "&&empty($iv['order_id'])&&(int)($iv['warehouse_id']??$wholesale)===$wholesale)$n++;return $n;}",
            )
        staff_access = "require __DIR__.'/lib/portal-account-staff-route.php';"
        wallet_route = "require __DIR__.'/lib/portal-wallet-report-route.php';"
        index = self._insert(index, wallet_route, staff_access + "\n" + wallet_route)
        access_asset = '<script defer src="/assets/portal-customer-access.js?v=1"></script>'
        app = self._insert(app, closing, access_asset + "\n" + closing)
        app, router = self.stage_account_refunds(app, router)
        output.mkdir(parents=True, exist_ok=True)
        for name in self._files:
            path = output / name
            path.parent.mkdir(parents=True, exist_ok=True)
            copyfile(self._package / name, path)
        (output / "index.php").write_text(
            self.stage_delegate_authentication(
                self.stage_staff_wallet_cancellation(self.stage_credit_checkout(index, partner=False)),
                partner=False,
            )
        )
        (output / "app.html").write_text(app)
        if router is not None:
            target = output / "partners"
            (target / "lib").mkdir(parents=True, exist_ok=True)
            (output / "config").mkdir(parents=True, exist_ok=True)
            copyfile(
                self._package / "lib/portal-membership.php",
                output / "lib/portal-membership.php",
            )
            copyfile(
                self._package / "lib/portal-membership-route.php",
                target / "lib/portal-membership-route.php",
            )
            copyfile(
                self._package / "lib/portal-messages-routes.php",
                target / "lib/portal-messages-routes.php",
            )
            copyfile(
                self._package / "config/portal-membership.yaml",
                output / "config/portal-membership.yaml",
            )
            router = self.stage_customer_order_display(router)
            (target / "index.php").write_text(
                self.stage_credit_checkout(
                    self.stage_order_revision(
                        self.stage_checkout_proofs(
                            self.stage_panel_switches(app, router, source, output),
                            source,
                            output,
                        )
                    ),
                    partner=True,
                )
            )
            web = self.stage_customer_order_cards((source / "partners/portal.html").read_text())
            policy = json.loads(
                (self._package / "config/portal-activity.yaml").read_text()
            )
            heartbeat = policy["heartbeat_seconds"]
            if type(heartbeat) is not int or heartbeat <= 0:
                raise ValueError("Invalid activity heartbeat.")
            web = self._insert(
                web,
                '<div id="app" ',
                f'<div id="app" data-portal-heartbeat="{heartbeat}" ',
            )
            hook = "window.gpPortalR521?.cartChanged();}"
            web = self._insert(
                web,
                hook,
                hook[:-1] + 'document.dispatchEvent(new Event("gp-portal-cart"));}',
            )
            discard = (
                "this.draft.clear(this.accountKey());\n            banner.remove();"
            )
            web = self._insert(
                web,
                discard,
                "this.draft.clear(this.accountKey());\n"
                '            document.dispatchEvent(new Event("gp-portal-cart-clear"));\n'
                "            banner.remove();",
            )
            submitted = 'this.draft.clear(this.accountKey());\n                    r521Node("orderItems").replaceChildren();'
            web = self._insert(
                web,
                submitted,
                "this.draft.clear(this.accountKey());\n"
                '                    document.dispatchEvent(new Event("gp-portal-cart-clear"));\n'
                '                    r521Node("orderItems").replaceChildren();',
            )
            web = self._insert(
                web, "</body></html>", self._activity_client + "\n</body></html>"
            )
            web = self._insert(web, "</header>", "</header>" + self._irankish_portal)
            (target / "portal.html").write_text(web)

    @classmethod
    def main(cls) -> None:
        """Stage the report using the explicitly supplied source and output."""
        parser = ArgumentParser(description=__doc__)
        parser.add_argument("source", type=Path)
        parser.add_argument("output", type=Path)
        parser.add_argument("--partner-router", type=Path)
        args = parser.parse_args()
        cls(Path(__file__).resolve().parents[1]).stage(
            args.source, args.output, args.partner_router
        )


if __name__ == "__main__":
    CustomerPurchaseReportStage.main()
