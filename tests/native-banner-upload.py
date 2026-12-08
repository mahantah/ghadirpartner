"""Send real multipart uploads to a loopback PHP fixture, never the live system."""
import base64
import hashlib
import json
import socket
import subprocess
import time
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

root = Path(__file__).resolve().parents[1]
png = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=")
with socket.socket() as sock:
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
base = f"http://127.0.0.1:{port}"
asset = root / "assets/native-banners" / (hashlib.sha256(png).hexdigest() + ".png")
existed = asset.exists()


def upload(data: bytes, role: str = "admin", origin: str = "https://ghadirpartner.ir") -> tuple[int, dict]:
    """Use a misleading original filename to verify that the server controls extensions."""
    boundary = "native-banner-fixture-boundary"
    body = (f'--{boundary}\r\nContent-Disposition: form-data; name="image"; filename="unsafe.php"\r\nContent-Type: image/png\r\n\r\n'.encode() + data + f"\r\n--{boundary}--\r\n".encode())
    request = Request(base + "/api/native/banners/upload", data=body, headers={
        "Content-Type": "multipart/form-data; boundary=" + boundary,
        "Cookie": "fixture_role=" + role, "Origin": origin,
    })
    try:
        with urlopen(request, timeout=10) as response:
            return response.status, json.load(response)
    except HTTPError as error:
        return error.code, json.load(error)


with subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "tests/native-banner-upload-router.php"], cwd=root, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as server:
    try:
        for attempt in range(50):
            try:
                with urlopen(base + "/healthz", timeout=1):
                    break
            except URLError:
                time.sleep(0.1)
        else:
            raise RuntimeError("PHP fixture did not start")
        assert upload(png, role="")[0] == 401
        assert upload(png, role="customer")[0] == 403
        assert upload(png, origin="https://evil.example")[0] == 403
        assert upload(b"not a raster image")[0] == 422
        assert upload(b"x" * (2097152 + 1))[0] == 413
        status, result = upload(png)
        assert status == 200 and result["width"] == result["height"] == 1, (status, result)
        assert result["image_url"].endswith(hashlib.sha256(png).hexdigest() + ".png")
        with urlopen(base + result["image_url"], timeout=10) as response:
            assert response.read() == png
        assert upload(png)[1] == result
    finally:
        server.terminate()
        server.wait(timeout=10)
        if not existed and asset.exists():
            asset.unlink()
print("PASS: real multipart upload, admin/session/origin checks and public raster delivery")
