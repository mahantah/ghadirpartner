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
    "lib/order-followup.php": "e7532247002e37fba19d834c372b5136715d7b5ae9f2530088ab62468271adc2",
    "lib/irankish-wallet.php": "b9121d2707cfe762932df010a7f1d691e8542f48ff7732f443804c9b0cdd9d80",
    "lib/invoice-link-route.php": "793cb6cee835a50fe33beab41e12d152f1bcf30284bf280e87f67f4de6fb06c8",
    "assets/order-followup.js": "dd6226f8fe4c99c9bec67044ec514c4829a03981683b7d26ba35907ae82e570f"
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
    for old, new in [('order-followup.js?v=31"', 'order-followup.js?v=32"')]:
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
