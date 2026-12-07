"""Exercise staging against synthetic routers without downloading production code."""
import runpy
from pathlib import Path
from tempfile import TemporaryDirectory

root = Path(__file__).resolve().parents[1]
stage = runpy.run_path(str(root / "scripts/stage-native-banners.py"))["NativeBannersStage"](root)
fixtures = {
    "index.php": "<?php\nrequire __DIR__.'/lib/order-intake-route.php';\n// preserve staff routes\n",
    "partners/index.php": "<?php\nrequire dirname(__DIR__).'/lib/order-intake-route.php';\n// preserve portal routes\n",
    "app.html": "<html><body><section id=\"settings\"></section></body></html>",
    "lib/portal-account.php": "<?php $commonReads = ['/api/me']; // preserve permissions\n",
}
with TemporaryDirectory() as directory:
    source, output, again = [Path(directory) / part for part in ("source", "output", "again")]
    for name, content in fixtures.items():
        path = source / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding="utf-8")
    stage.stage(source, output)
    stage.stage(output, again)
    for name in fixtures:
        assert (output / name).read_bytes() == (again / name).read_bytes(), name
    for name in ("index.php", "partners/index.php"):
        result = (output / name).read_text(encoding="utf-8")
        assert result.count("native-banners-route.php") == 1
        assert "preserve" in result
    allowlist = (output / "lib/portal-account.php").read_text(encoding="utf-8")
    assert "'/api/native/banners'" in allowlist and "/manage" not in allowlist
    (source / "index.php").write_text("<?php // unknown router", encoding="utf-8")
    try:
        stage.stage(source, output)
        raise AssertionError("Unknown router accepted")
    except ValueError:
        pass
print("PASS: native banner staging is bounded, idempotent and fails on unknown routers")
