"""Stage reviewed offer files privately and publish only after validation."""
import hashlib
from ftplib import error_perm
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory

ROOT = Path(__file__).resolve().parents[1]
BASE = {
    "lib/offer-redemption.php": None,
    "lib/offer-usage-route.php": None,
    "lib/offer-product-scope.php": "4c2a0701178f2b83374dfe95e569faf2ea99777f8a5b9d77ab0451683165fb84",
    "assets/offer-plan-code.js": "1c584d862a7a4b0c74de101243014ac75a056473a17b50e7de4066337ebca8bb",
    "assets/sales-plans-menu-v1.js": "8daa67723a7c043991b178b2a2199a8224a083c5a125695492e09da7267637da",
}
ENTRIES = ["partners/index.php", "index.php", "app.html"]


def read(client, name):
    try:
        return client.read(name)
    except error_perm as error:
        if name in BASE and BASE[name] is None and str(error).startswith("550"):
            return None
        raise


def release(client, apply):
    for test in ["tests/offer-product-scope.php", "tests/offer-quantity.php"]:
        subprocess.run(["php", test], check=True, cwd=ROOT)
    for test in ["tests/offer-quantity.cjs", "tests/offer-product-scope.cjs", "tests/live-offer-code.cjs"]:
        subprocess.run(["node", test], check=True, cwd=ROOT)
    with TemporaryDirectory() as private:
        src, out = Path(private)/"src", Path(private)/"stage"
        originals = {name: read(client, name) for name in [*BASE, *ENTRIES]}
        for name in ENTRIES:
            (src/name).parent.mkdir(parents=True, exist_ok=True)
            (src/name).write_bytes(originals[name])
        subprocess.run(["node", "scripts/stage-quantity-offers.cjs", src, out], check=True, cwd=ROOT)
        candidates = {name: (out/name).read_bytes() for name in originals}
        for name, data in originals.items():
            if name in BASE and data is not None and data != candidates[name]:
                if hashlib.sha256(data.replace(b"\r\n", b"\n")).hexdigest() != BASE[name]:
                    raise RuntimeError("Offer baseline differs: "+name)
            if name.endswith(".php"):
                if subprocess.run(["php", "-l", out/name], capture_output=True).returncode:
                    raise RuntimeError("PHP syntax check failed: "+name)
            elif name.endswith(".js"):
                subprocess.run(["node", "--check", out/name], check=True)
        print("Both order routers and offer modules validated.")
        if not apply:
            return
        replaced = []
        try:
            for name, data in candidates.items():
                if data == originals[name]:
                    continue
                if read(client, name) != originals[name]:
                    raise RuntimeError("Offer file changed during validation: "+name)
                replaced.append(name)
                client.publish(name, data)
                if client.read(name) != data:
                    raise RuntimeError("Verification failed: "+name)
        except Exception:
            for name in reversed(replaced):
                if read(client, name) != candidates[name]:
                    continue
                if originals[name] is None:
                    client.ftp.delete("/"+name)
                else:
                    client.publish(name, originals[name])
            raise
        print("Offer release verified.")

