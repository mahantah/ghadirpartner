"""Publish only the tested checkout modules if hosted files match the reviewed base."""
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
    files = {name: (ROOT / name).read_bytes() for name in names}
    for name in names:
        expected = subprocess.check_output(['git', 'show', BASE + ':' + name])
        if before[name].replace(b'\r\n', b'\n') != expected.replace(b'\r\n', b'\n'):
            raise RuntimeError('Hosted checkout differs from reviewed source: ' + name)
    written = []
    try:
        for name, data in files.items():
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
