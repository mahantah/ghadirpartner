"""Stage banner routes against the owner's current deployed entry points, never a stale rebuild."""
import re
from pathlib import Path
from shutil import copyfile


class NativeBannersStage:
    """Apply bounded, idempotent additions to authenticated routes and the admin settings page."""

    def __init__(self, repository: Path) -> None:
        self.repository = repository

    def stage(self, source: Path, output: Path) -> None:
        """Fail closed if the reviewed integration anchors do not match the live source."""
        for name in ("index.php", "partners/index.php", "app.html", "lib/portal-account.php"):
            content = (source / name).read_bytes().decode("utf-8")
            if name in ("index.php", "partners/index.php"):
                root = "dirname(__DIR__)" if name.startswith("partners/") else "__DIR__"
                anchor = f"require {root}.'/lib/order-intake-route.php';"
                loader = f"require {root}.'/lib/native-banners-route.php';"
                if loader not in content:
                    if content.count(anchor) != 1:
                        raise ValueError("Native banner router anchor mismatch")
                    content = content.replace(anchor, loader + "\n" + anchor, 1)
                if content.count(loader) != 1:
                    raise ValueError("Duplicate native banner router loader")
            elif name == "app.html":
                old_asset = '<script defer src="/assets/native-banners.js?v=1"></script>'
                asset = '<script defer src="/assets/native-banners.js?v=2"></script>'
                content = content.replace(old_asset, asset)
                if asset not in content:
                    endings = list(re.finditer(r"</body\s*>", content, re.IGNORECASE))
                    if not endings:
                        raise ValueError("Missing admin application body")
                    position = endings[-1].start()
                    content = content[:position] + asset + "\n" + content[position:]
            elif "'/api/native/banners'" not in content:
                anchor = "$commonReads = ["
                if content.count(anchor) != 1:
                    raise ValueError("Delegate read allowlist anchor mismatch")
                content = content.replace(anchor, anchor + "'/api/native/banners',", 1)
            target = output / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(content.encode("utf-8"))
        for name in ("lib/native-banners.php", "lib/native-banners-route.php", "lib/native-banner-images.php", "assets/native-banners.js", "config/native-banners.yaml", "config/native-banner-images.yaml"):
            target = output / name
            target.parent.mkdir(parents=True, exist_ok=True)
            copyfile(self.repository / name, target)
