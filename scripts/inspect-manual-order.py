"""Read only private code and report bounded order-intake integration facts."""

from __future__ import annotations

import io
import json
import os
import re
import ssl
from ftplib import FTP_TLS
from pathlib import Path


class ManualOrderInspection:
    """Keep private source in memory and expose only known integration facts."""

    def __init__(self, ftp: FTP_TLS) -> None:
        """Use the already authenticated, certificate-verified transport."""
        self.ftp = ftp

    def inspect(self, path: str) -> dict[str, object]:
        """Report guarded variables and initialization without exposing source."""
        buffer = io.BytesIO()
        self.ftp.retrbinary("RETR /" + path, buffer.write)
        content = buffer.getvalue()
        source = content.decode("utf-8")
        facts: dict[str, object] = {
            "file": path,
            "intake_guard_count": source.count("GP_ORDER_INTAKE_TRANSACTION"),
            "intake_loader_count": source.count("/lib/order-intake-route.php"),
            "intake_variable_count": source.count("$gpOrderIntake"),
        }
        if path.endswith("index.php"):
            route = re.search(
                r"if\s*\(\s*\$p\s*===\s*['\"]/api/orders/add['\"]", source
            )
            if route:
                facts["order_route_line"] = source.count("\n", 0, route.start()) + 1
                loader_position = source.find("/lib/order-intake-route.php")
                facts["intake_loader_precedes_order_route"] = (
                    0 <= loader_position < route.start()
                )
                region = source[route.start() : route.start() + 1800]
                if path == "index.php":
                    block = region + source[route.start()+1800:route.start()+4800]
                    block = block.split("staffPricedOrderDb(",1)[-1].split("});",1)[0]
                    for key in ("id","order_id","number","customer_id","payment_method","requested_payment_method","payment_status","items","qty","estimated_total","approved_total","native_settlement","credit_checkout"):
                        facts["sets_"+key] = bool(re.search(r"['\"]"+key+r"['\"]\s*(?:\])?\s*=",block))
                    for marker in ("پرداخت نشده","تسویه نشده","ثبت شده","در انتظار تأیید سفارش","نقدی","return $o;","return $order;","return [","return[","return array","out(","fail(","staff_priced"):
                        facts["contains_"+marker] = marker in block
                    facts["returns_id"] = bool(re.search(r"return\s*\[[^;]*['\"]id['\"]",block))
                    for field in ("payment_method","approved_total","estimated_total","payment_status","status","customer_id","qty","product","payment_details"):
                        match = re.search(r"['\"]"+field+r"['\"]\s*(?:\]\s*)?=>?\s*([^,;\n]{1,85})",block)
                        value = match.group(1).strip() if match else ""
                        facts["default_"+field] = value if re.fullmatch(r"""(?:['"][\u0600-\u06ff\s\u200c\-a-z_]{0,35}['"]|null|0|false)""",value) else "computed"
                        if field in ("approved_total","estimated_total","qty","customer_id","payment_details","product"):
                            facts["kind_"+field] = {
                                "input": "$" in value and "[" in value,
                                "variable": bool(re.fullmatch(r"\$\w+",value)),
                                "other_total": "total" in value.lower(),
                                "default_zero": "0" in value,
                                "null": "null" in value.lower(),
                                "empty_list": value in ("[]","array()"),
                                "empty_string": value in ("''",'""'),
                                "numeric_cast": "int" in value,
                                "guard": "??" in value,
                                "has_name": "name" in value,
                            }
                    facts["sets_product"] = "'product'" in block
                    facts["sets_product_name"] = "'product_name'" in block
                    facts["uses_pricing_function"] = "price" in block
                    facts["has_sales_agent"] = "sales_agent" in block
                    def default(field):
                        match = re.search(r"['\"]"+field+r"['\"]\s*(?:\]\s*)?=>?\s*([^,;\n]{1,85})",block)
                        return match.group(1).strip() if match else ""
                    facts["same_totals"] = default("approved_total") == default("estimated_total")
                    facts["approval_date"] = default("approved_at") not in ("","''",'""',"null")
                    facts["approval_status_set"] = default("approval_status") not in ("","''",'""',"null")
                    facts["approved"] = "تأیید شده" in default("approval_status")
                    for field in ("unit_price","price","line_total","total","purchase_items","price_key","price_label","subtotal"):
                        facts["preset_"+field] = bool(default(field))
                    facts["template"] = "new_order(" in block
                    facts["sets_details"] = "payment_details" in block
                    facts["uses_number"] = "number_format" in block
                    facts["uses_compact"] = "compact(" in block
                    facts["uses_input"] = "input()" in block
                facts["guard_is_in_order_callback"] = bool(
                    re.search(
                        r"db\(true,\s*function\([^)]*\).*?GP_ORDER_INTAKE_TRANSACTION",
                        region,
                        re.DOTALL,
                    )
                )
                facts["guard_present_in_route_prefix"] = (
                    "GP_ORDER_INTAKE_TRANSACTION" in region
                )
            facts["intake_loader_line"] = next(
                (
                    i
                    for i, line in enumerate(source.splitlines(), 1)
                    if "/lib/order-intake-route.php" in line
                ),
                None,
            )
        if path == "lib/storage.php":
            facts["transaction_error_logged"] = "error_log(" in source
        if path == "lib/order-intake-route.php":
            facts["matches_reviewed_dependency"] = (
                content == (Path(__file__).resolve().parents[1] / path).read_bytes()
            )
            facts["global_binding_present"] = bool(
                re.search(r"global\s+\$gpOrderIntake", source)
            )
        return facts


def main() -> None:
    """Read four allowlisted code files and never change remote files or data."""
    root = Path(__file__).resolve().parents[1]
    settings = json.loads((root / "config/portal-privacy-release.yaml").read_text())
    with FTP_TLS(
        context=ssl.create_default_context(), timeout=settings["ftp_timeout"]
    ) as ftp:
        ftp.connect(settings["ftp_host"], settings["ftp_port"])
        ftp.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])
        ftp.prot_p()
        inspector = ManualOrderInspection(ftp)
        print(
            json.dumps(
                {
                    "read_only": True,
                    "files": [
                        inspector.inspect(path)
                        for path in (
                            "index.php",
                            "partners/index.php",
                            "lib/storage.php",
                            "lib/order-intake-route.php",
                        )
                    ],
                },
                indent=2,
            )
        )


if __name__ == "__main__":
    main()
