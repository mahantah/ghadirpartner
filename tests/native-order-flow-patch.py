"""Verify public patch bounds and optionally the owner's matching private source locally."""

from __future__ import annotations

import hashlib
import importlib.util
import json
import os
import subprocess
import tempfile
from pathlib import Path


class NativeOrderPatchTest:
    """Keep private source out of CI while validating every public replacement contract."""

    def __init__(self) -> None:
        """Locate the public package without relying on process working directory."""
        self.root = Path(__file__).resolve().parents[1]

    def verify_staff_edit_hook(self) -> None:
        """Verify staff edit authorization and the stylesheet used by its follow-up panel."""
        spec = importlib.util.spec_from_file_location(
            "stage_purchase_report",
            self.root / "scripts/stage-customer-purchase-report.py",
        )
        assert spec and spec.loader
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        stage = module.CustomerPurchaseReportStage(self.root)
        stylesheet = '<link rel="stylesheet" href="/assets/order-followup.css?v=3">\n'
        shipping = (
            '<link rel="stylesheet" href="/assets/order-shipping-receipts.css?v=1">\n'
        )
        dock = '<link rel="stylesheet" href="/assets/order-details-v2-approved-20261024.css?v=1">\n'
        styles = stage.stage_followup_styles(stylesheet + shipping + stylesheet + dock)
        assert styles == stylesheet.replace("?v=3", "?v=13") + shipping + dock
        assert stage.stage_followup_styles(styles) == styles
        customer = (
            "if($p==='/api/orders'&&$m==='GET'){$u=auth();out($orders);}\n"
            "if($p==='/api/orders/add'){out($order);}\n"
        )
        projection = stage.stage_customer_order_display(customer)
        assert "GpOrderDisplay::respondCustomer($u,$orders);" in projection
        assert stage.stage_customer_order_display(projection) == projection
        portal = (self.root / "assets/portal-r521/portal.js").read_text()
        cards = stage.stage_customer_order_cards(portal)
        assert "r521Record(order.invoice_amendment)" in cards
        assert "r521Text(order.online_payment_label)" in cards
        assert "r521Text(onlineReceipt.reference)" in cards
        assert stage.stage_customer_order_cards(cards) == cards
        drawer = (
            "  const sections=[['overview','خلاصه'],['history','تاریخچه']];\n"
            "  const panels={history:()=>gpOdHistoryHtml(o)};\n"
            """scope.querySelectorAll('button:not([disabled]),a[href],summary,[tabindex="0"]')].filter(el=>!el.closest('[hidden]'));\n"""
            "  const ship=shipHistory(o),panels=gpOdList(o.panels).length?o.panels:(o.psp?[o.psp]:[]);\n"
            "    gpOdField('وضعیت سفارش',o.status)+gpOdField('زمان ارسال',gpOdDate(ship&&ship.at),true)"
        )
        staged_drawer = stage.stage_order_details_requests(drawer)
        assert staged_drawer.count("sections.splice(-1,0,requests);") == 1
        assert staged_drawer.count("تاریخ پیشنهادی ارسال مشتری") == 1
        assert stage.stage_order_details_requests(staged_drawer) == staged_drawer
        invoice_drawer = (
            "function gpOdAmount(o){\n}\n"
            "items=gpOdList(o.items),total=1;\n"
            "items:()=>gpOdItemHtml(o)"
        )
        projected = stage.stage_order_details_invoice(invoice_drawer)
        assert "gpOdList(o.invoice_amendment?.items??o.items)" in projected
        assert "invoiceItemsHtml?.(o,registered)" in projected
        assert stage.stage_order_details_invoice(projected) == projected
        legacy_app = (self.root / "app.html").read_text()
        previous_app = legacy_app.replace(
            "${prepItems(o)}",
            "${window.gpOrderFollowup?.statusItemsHtml?.(o,prepItems(o))??prepItems(o)}",
        )
        assert stage.stage_status_invoice(previous_app) == legacy_app
        assert stage.stage_status_invoice(legacy_app) == legacy_app
        for partner in (False, True):
            for db in (
                "function db($write,$fn){return $write?GpCustomerCredit::create()->transaction(true,$fn):ghadir_db(false,$fn);}",
                "function db(bool $write, callable $fn): mixed { return ghadir_db($write, $fn); }",
            ):
                router = stage.stage_amendment_quantities(db, partner=partner)
                assert router.split("quantityCallback($fn);")[1] == db.split("{")[1]
                assert (
                    stage.stage_amendment_quantities(router, partner=partner) == router
                )
        approval = (
            "if($p==='/api/customer-order/approve')"
            "{(new GpCreditCheckout())->assertApproval($o,$total);}\n"
        )
        staged_approval = stage.stage_credit_checkout(approval, partner=False)
        assert "->prepareApproval($o,$total);" in staged_approval
        assert (
            stage.stage_credit_checkout(staged_approval, partner=False)
            == staged_approval
        )
        fixture = (
            "<?php\n"
            "if($p==='/api/orders/edit'&&$m==='POST'){\n"
            "$u=auth(['sales']);$x=input();"
            "out(db(true,function(&$s)use($x,$u){return $s['orders'][0];}));}\n"
            "if($p==='/api/payment'){out(db(true,fn(&$s)=>$s));}\n"
        )
        staged = stage.stage_staff_order_edit(fixture)
        assert staged.count("gp_staff_order_edit_transaction($x,$u,") == 1
        assert "$u=auth(['sales']);$x=input();" in staged
        assert "if($p==='/api/payment'){out(db(true,fn(&$s)=>$s));}" in staged
        assert stage.stage_staff_order_edit(staged) == staged
        try:
            stage.stage_staff_order_edit(fixture.replace("$u=auth(['sales']);", ""))
        except ValueError:
            pass
        else:
            raise AssertionError("A missing authorization anchor must stop staging")

    def run(self) -> None:
        """Validate manifest paths/hashes and fail-closed application when source is supplied."""
        manifest = json.loads(
            (self.root / "config/native-order-flow-patch.json").read_text()
        )
        assert set(manifest["before_files"]) == {"index.php", "partners/index.php"}
        assert set(manifest["expected_files"]) == {
            "index.php",
            "partners/index.php",
            "lib/native-order-flow.php",
            "lib/native-order-flow-routes.php",
            "config/native-order-flow.yaml",
        }
        for operation in manifest["operations"]:
            assert (
                operation["file"] in manifest["before_files"]
                and operation["count"] == 1
            )
            assert operation["old"] != operation["new"]
        for name in set(manifest["expected_files"]) - set(manifest["before_files"]):
            assert (
                hashlib.sha256((self.root / name).read_bytes()).hexdigest()
                == manifest["expected_files"][name]
            )
        self.verify_staff_edit_hook()
        source_env = os.environ.get("GP_OWNER_SOURCE")
        if source_env:
            spec = importlib.util.spec_from_file_location(
                "native_patch", self.root / "scripts/patch-native-order-flow.py"
            )
            assert spec and spec.loader
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            with tempfile.TemporaryDirectory() as temporary:
                output = Path(temporary)
                actual = module.NativeOrderFlowPatcher(self.root).apply(
                    Path(source_env), output
                )
                assert actual == manifest
                for name in ["index.php", "partners/index.php"]:
                    assert (
                        hashlib.sha256((output / name).read_bytes()).hexdigest()
                        == manifest["expected_files"][name]
                    )
                    subprocess.run(
                        ["php", "-l", str(output / name)],
                        check=True,
                        capture_output=True,
                    )
                try:
                    module.NativeOrderFlowPatcher(self.root).apply(output, output)
                except ValueError:
                    pass
                else:
                    raise AssertionError("Already-patched source must be rejected")
        print(
            "PASS: bounded native order patch, public dependencies and optional owner-source syntax"
        )


if __name__ == "__main__":
    NativeOrderPatchTest().run()
