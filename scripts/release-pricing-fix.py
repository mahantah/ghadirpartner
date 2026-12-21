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
    "lib/irankish-order-payment.php": "b2f8cafa67b4fefc0b5a0b5cd11bb9d67432c2bc89d452cef3e8af36e7d0e443",
    "lib/invoice-link.php": "eb7675ba9894c1d4304864eb734e01b85dc83cbd9038e00cbf91d2cf6fba0898",
    "lib/invoice-link-route.php": "d8f0b2a9b5131c2da21d4d6c4cbdb9f7c6a7a1ac34fe98a98a8ea8695f18cfe1",
    "assets/order-followup.js": "5d0888286a83206caea19e919f7ed64e4e57e76ad2a8c67945f940a52310ba8a"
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
    for old, new in [('order-followup.js?v=30"', 'order-followup.js?v=31"')]:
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
