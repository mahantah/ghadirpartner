"""Publish just the reviewed delivery-map delta to the existing order UI."""
from hashlib import sha256
from pathlib import Path
import runpy
import subprocess
import tempfile

helpers = runpy.run_path(str(Path(__file__).with_name("deploy-production-order-details-v2-frontend.py")))
ftp, quote, remote = (helpers[key] for key in ("ftp", "quote", "JS_REMOTE"))
expected = "05e1f786a4824a18c334711b20bcca61480885859a01f0715976061c068d470d"


def release():
    with tempfile.TemporaryDirectory() as directory:
        temp = Path(directory)

        def read(name):
            path = temp / name
            ftp([f"get {remote} -o {quote(path)}"], temp)
            return path.read_bytes()

        original = read("before.js")
        if sha256(original).hexdigest() == expected:
            print("Already installed")
            return
        candidate = temp / "after.js"
        subprocess.run(["node", "scripts/order-address-map.cjs", temp / "before.js", candidate], check=True)
        if sha256(candidate.read_bytes()).hexdigest() != expected:
            raise RuntimeError("Unreviewed output")
        subprocess.run(["node", "--check", candidate], check=True)
        if read("preflight.js") != original:
            raise RuntimeError("Asset changed during staging")
        try:
            ftp([f"put {quote(candidate)} -o {remote}"], temp)
            if read("installed.js") != candidate.read_bytes():
                raise RuntimeError("Verification failed")
        except Exception:
            ftp([f"put {quote(temp / 'before.js')} -o {remote}"], temp)
            if read("restored.js") != original:
                raise RuntimeError("Restore verification failed")
            raise
        print("Verified order delivery map asset")


if __name__ == "__main__":
    release()
