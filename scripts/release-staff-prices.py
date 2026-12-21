"""Inspect or install only the staff invoice feature using the existing FTPS client."""

from __future__ import annotations

import json
import os
import ssl
import subprocess
import sys
from ftplib import FTP_TLS, error_perm
from importlib import import_module
from pathlib import Path
from tempfile import TemporaryDirectory
from typing import Protocol, cast
from urllib.error import HTTPError
from urllib.request import urlopen

ROOT = Path(__file__).resolve().parents[1]


class DeploymentClient(Protocol):
    """The existing verified transport required by this release."""

    def read(self, path: str) -> bytes:
        """Read one deployment file."""
        ...

    def publish(self, path: str, data: bytes) -> None:
        """Publish verified bytes by atomic rename."""
        ...


class StageClient(Protocol):
    """The bounded stager required by this release."""

    def stage(self, source: Path, output: Path) -> None:
        """Write a private staged release."""
        ...


class InvoiceRelease:
    """Keep a verified copy of changed code and restore it if publication fails."""

    def __init__(self, ftp: FTP_TLS, site: str) -> None:
        """Reuse the existing certificate-verified deployment transport."""
        self.client = cast(
            DeploymentClient,
            import_module("release-portal-phase-one").PhaseOneRelease(ftp, site),
        )
        self.site = site
        self.ftp = ftp

    def run(self, apply: bool) -> None:
        """Validate the live source in private and optionally publish the reviewed changes."""
        entries = (
            "lib/irankish-wallet.php", "lib/portal-messages.php", "lib/order-followup-route.php",
            "assets/order-followup.js", "index.php", "app.html",
        )
        with TemporaryDirectory() as directory:
            source, staged = Path(directory) / "source", Path(directory) / "staged"
            originals = {name: self.client.read(name) for name in entries}
            for name, content in originals.items():
                path = source / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(content)
            subprocess.run(["node", str(ROOT / "scripts/stage-staff-prices.cjs"), str(source), str(staged)], check=True)
            for path in staged.rglob("*.php"):
                subprocess.run(
                    ["php", "-l", str(path)], check=True, capture_output=True
                )
            subprocess.run(
                ["node", "--check", str(staged / "assets/staff-prices.js")], check=True
            )
            print("Staff invoice routes, transaction guards and code syntax verified.")
            if not apply:
                return
            for name, content in originals.items():
                if self.client.read(name) != content:
                    raise RuntimeError("Live source changed during inspection")
            dependencies = [
                path.relative_to(staged).as_posix()
                for path in staged.rglob("*")
                if path.is_file() and path.relative_to(staged).as_posix() not in entries
            ]
            backups: dict[str, bytes | None] = dict(originals)
            for name in dependencies:
                try:
                    backups[name] = self.client.read(name)
                    if backups[name].replace(b"\r\n", b"\n") != (staged/name).read_bytes().replace(b"\r\n", b"\n"):
                        raise RuntimeError("Unexpected existing dependency: " + name)
                except error_perm as error:
                    if not str(error).startswith("550"):
                        raise
                    backups[name] = None
            replaced: list[str] = []
            try:
                for name in [*dependencies, *entries]:
                    content = (staged / name).read_bytes()
                    original = backups[name]
                    if original is not None:
                        normalized = original.replace(b"\r\n", b"\n")
                        if normalized == content.replace(b"\r\n", b"\n"):
                            continue
                        if self.client.read(name) != original:
                            raise RuntimeError("Live intake source changed")
                    replaced.append(name)
                    self.client.publish(name, content)
                    if self.client.read(name) != content:
                        raise RuntimeError("Published file verification failed")
                with urlopen(self.site + "/healthz", timeout=30) as response:
                    if response.status != 200:
                        raise RuntimeError("Application health check failed")
                for prefix in ("", "/partners"):
                    try:
                        with urlopen(
                            self.site + prefix + "/api/order-intake", timeout=30
                        ):
                            raise RuntimeError(
                                "Order intake must require authentication"
                            )
                    except HTTPError as error:
                        if error.code not in (401, 403):
                            raise RuntimeError(
                                "Order intake route verification failed"
                            ) from error
                print(
                    "Invoice controls installed and authenticated routes verified."
                )
            except Exception:
                for name in reversed(replaced):
                    previous = backups[name]
                    if previous is None:
                        try:
                            self.ftp.delete("/" + name)
                        except error_perm as error:
                            if not str(error).startswith("550"):
                                raise
                    else:
                        self.client.publish(name, previous)
                raise


def main() -> None:
    """Use the existing host configuration and require an explicit operation."""
    if sys.argv[1:] not in (["inspect"], ["apply"]):
        raise SystemExit("Specify inspect or apply")
    config = json.loads((ROOT / "config/portal-privacy-release.yaml").read_text())
    with FTP_TLS(
        context=ssl.create_default_context(), timeout=config["ftp_timeout"]
    ) as ftp:
        ftp.connect(config["ftp_host"], config["ftp_port"])
        ftp.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])
        ftp.prot_p()
        InvoiceRelease(ftp, config["portal_url"].rsplit("/partners/", 1)[0]).run(
            sys.argv[1] == "apply"
        )


if __name__ == "__main__":
    main()
