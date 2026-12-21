"""Check and replace only the vetted staff pricing module."""
import hashlib
import json
import os
import ssl
import sys
from ftplib import FTP_TLS
from importlib import import_module
from pathlib import Path

root = Path(__file__).resolve().parents[1]
baseline = {
    "lib/staff-prices.php": "cb4f2253d0d18e697d44aaf82de00cb6a5ab72dd15ded2f84e876b0ca51f5eb0",
    "lib/order-edit-review.php": "b4742c9cfc5e5ae4d4f55dab8796b724ee6ec8bad66d7282c588eaaf279b68b9",
    "lib/invoice-link-route.php": "17f855a7c021edf92553d25cf7c466a958da04faef607f1a5ae2a90ba13bfbfd",
    "assets/staff-prices.js": "2cf5f865504df833646100fa0a263b802046170d02211506c30abe3a6eda244b",
    "assets/order-followup.js": "bd88afac4f5a4f7f6a85a231ff2a1e49f4b383d30ad7f4b70c0c4f5d0f4e7b8b"
}
settings = json.loads((root / "config/portal-privacy-release.yaml").read_text())

if sys.argv[1:] not in (["inspect"], ["apply"]):
    raise SystemExit("Expected inspect or apply")
with FTP_TLS(context=ssl.create_default_context(), timeout=settings["ftp_timeout"]) as ftp:
    ftp.connect(settings["ftp_host"], settings["ftp_port"])
    ftp.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])
    ftp.prot_p()
    client = import_module("release-portal-phase-one").PhaseOneRelease(ftp, settings["portal_url"].split("/partners/")[0])
    originals = {name: client.read(name) for name in baseline}
    candidates = {name: (root/name).read_bytes().replace(b"\r\n", b"\n") for name in baseline}
    changed = []
    for name, data in originals.items():
        data = data.replace(b"\r\n", b"\n")
        if data != candidates[name]:
            if hashlib.sha256(data).hexdigest() != baseline[name]:
                raise RuntimeError("Unexpected pricing baseline: " + name)
            changed.append(name)
    page = "app.html"
    originals[page] = client.read(page)
    html = originals[page].decode("utf-8")
    for old, new in (
        ("`)}function addEditItem()", "`);window.mountStaffEdit(o)}function addEditItem()"),
        ("items:getItems($('editItems'))", "...window.staffEditPayload()"),
        ("staff-prices.js?v=1\"", "staff-prices.js?v=2\""),
        ("order-followup.js?v=28\"", "order-followup.js?v=29\""),
    ):
        if html.count(new) == 1 and old not in html:
            continue
        if html.count(old) != 1 or new in html:
            raise RuntimeError("Unexpected edit form layout")
        html = html.replace(old,new)
    candidates[page] = html.encode("utf-8")
    if candidates[page] != originals[page]:
        changed.append(page)
    if sys.argv[1] == "apply":
        replaced = []
        try:
            for name in changed:
                if client.read(name) != originals[name]:
                    raise RuntimeError("Pricing changed during inspection")
                replaced.append(name)
                client.publish(name, candidates[name])
                if client.read(name) != candidates[name]:
                    raise RuntimeError("Pricing verification failed")
        except Exception:
            for name in reversed(replaced):
                client.publish(name, originals[name])
            raise
    print("Staff pricing verified", sys.argv[1])
