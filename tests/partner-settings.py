import importlib, subprocess, tempfile, shutil
from pathlib import Path
release=importlib.import_module('scripts.release-partner-settings')
before={name:Path(name).read_bytes() for name in release.FILES[:-1]}
before['app.html']=b'<script defer src="/assets/order-intake.js?v=1"></script><script defer src="/assets/app-errors.js?v=1"></script>'
files=release.stage(before)
assert b'partner-settings.js' in files['app.html']
with tempfile.TemporaryDirectory() as td:
    dest=Path(td)
    for name,data in files.items():
        path=dest/name
        path.parent.mkdir(exist_ok=True)
        path.write_bytes(data)
    for folder in ['storage','tests','config']:
        (dest/folder).mkdir()
    for name in ['config/order-intake.yaml','tests/partner-settings.php']:
        shutil.copy(name,dest/name)
    (dest/'fixture-only').touch()
    subprocess.run(['php',str(dest/'tests/partner-settings.php')],check=True)
