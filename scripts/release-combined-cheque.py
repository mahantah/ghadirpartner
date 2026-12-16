"""Publish only the tested checkout modules if hosted files match the reviewed base."""
import difflib
import sys
import tempfile
import shutil
import importlib
import json
import os
import ssl
import subprocess
from ftplib import FTP_TLS
from pathlib import Path
from urllib.request import urlopen

ROOT = Path(__file__).resolve().parents[1]
BASE = '3142452ed1ce7a452c22168c313f9033169eb443'


def release(ftp, site):
    client = importlib.import_module('release-portal-phase-one').PhaseOneRelease(ftp, site)
    names = ['lib/credit-checkout.php', 'lib/native-order-flow.php']
    before = {name: client.read(name) for name in names}
    files = {}
    for name in names:
        expected = subprocess.check_output(['git', 'show', BASE + ':' + name]).splitlines(True)
        target = (ROOT / name).read_bytes().splitlines(True)
        current = before[name].replace(b'\r\n', b'\n')
        edits = difflib.SequenceMatcher(None, expected, target, autojunk=False)
        for group in edits.get_grouped_opcodes(3):
            old = b''.join(expected[group[0][1]:group[-1][2]])
            new = b''.join(target[group[0][3]:group[-1][4]])
            if current.count(new) == 1:
                continue
            if current.count(old) != 1:
                raise RuntimeError('Hosted checkout context changed: ' + name)
            current = current.replace(old, new, 1)
        files[name] = current
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory)
        (root / 'lib').mkdir()
        (root / 'tests').mkdir()
        for name, data in files.items():
            (root / name).write_bytes(data)
        for name in ['lib/customer-credit.php', 'lib/order-wallet.php', 'lib/portal-account.php','tests/combined-cheque.php']:
            shutil.copyfile(ROOT / name, root / name)
        subprocess.run(['php','tests/combined-cheque.php'],cwd=root,capture_output=True,check=True)
    if sys.argv[1:] != ['apply']:
        print('Staged checkout fixtures verified')
        return
    written = []
    try:
        for name, data in files.items():
            if data == before[name]:
                continue
            if client.read(name) != before[name]:
                raise RuntimeError('Live source changed')
            written.append(name)
            client.publish(name, data)
            if client.read(name) != data:
                raise RuntimeError('Upload verification failed')
        with urlopen(site + '/healthz', timeout=20) as response:
            if response.status != 200:
                raise RuntimeError('Unhealthy')
    except Exception:
        for name in reversed(written):
            client.publish(name, before[name])
            if client.read(name) != before[name]:
                raise RuntimeError('Restore verification failed')
        raise
    print('Checkout files verified')


if __name__ == '__main__':
    config = json.loads((ROOT / 'config/portal-privacy-release.yaml').read_text())
    with FTP_TLS(context=ssl.create_default_context(), timeout=config['ftp_timeout']) as ftp:
        ftp.connect(config['ftp_host'], config['ftp_port'])
        ftp.login(os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'])
        ftp.prot_p()
        release(ftp, config['portal_url'].rsplit('/partners/', 1)[0])
