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
    "lib/irankish-order-payment.php": "739f276ea79ae7c8a4227070fa8a0ed99b2fdea839b1110d33f2cb6683701484",
    "lib/invoice-link.php": "3b2ce7c3d7fd6ac291b3f50c55bfe9fd401f156c2cc773ada1d02287064bf291",
    "lib/staff-prices.php": "3ef550ff358b978265cc7ffea70518749f9a3994d70e4796ba9c7cc49fe2e991"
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
