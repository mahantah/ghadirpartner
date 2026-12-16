"""Install product photos through the existing authenticated banner router."""
import importlib
import json
import os
import ssl
import subprocess
from ftplib import FTP_TLS, error_perm
from pathlib import Path
from urllib.request import urlopen
from urllib.error import HTTPError

ROOT = Path(__file__).resolve().parents[1]


def stage(source):
    changes = {
        'app.html': ('<script defer src="/assets/native-banners.js?v=2"></script>',
                     '<script defer src="/assets/product-photos.js?v=1"></script>'),
        'lib/native-banners-route.php': ('declare(strict_types=1);',
                                        "require __DIR__.'/product-photos.php';"),
        'lib/portal-account.php': ("'/api/native/banners',", "'/api/native/product-photos',"),
    }
    result = {}
    for name in ['lib/product-photos.php', 'assets/product-photos.js']:
        result[name] = (ROOT / name).read_bytes()
    for name, (anchor, extra) in changes.items():
        data = source[name].decode()
        if data.count(anchor) != 1 or extra in data:
            raise ValueError('Check integration anchor in ' + name)
        result[name] = data.replace(anchor, anchor + '\n' + extra).encode()
    for name, data in result.items():
        if name.endswith('.php'):
            subprocess.run(['php', '-l'], input=data, capture_output=True, check=True)
    return result


def release(ftp, site):
    client = importlib.import_module('release-portal-phase-one').PhaseOneRelease(ftp, site)
    before = {name: client.read(name) for name in
              ['app.html', 'lib/native-banners-route.php', 'lib/portal-account.php']}
    files = stage(before)
    for name in files.keys() - before.keys():
        try:
            client.read(name)
        except error_perm as error:
            if not str(error).startswith('550'):
                raise
        else:
            raise RuntimeError('File already exists: ' + name)
    written = []
    try:
        for name, data in files.items():
            if name in before and client.read(name) != before[name]:
                raise RuntimeError('Live source changed')
            written.append(name)
            client.publish(name, data)
            if client.read(name) != data:
                raise RuntimeError('Upload verification failed')
        for prefix in ['', '/partners']:
            try:
                with urlopen(site + prefix + '/api/native/product-photos', timeout=20):
                    raise RuntimeError('Missing authentication')
            except HTTPError as error:
                if error.code not in (401, 403):
                    raise
        with urlopen(site + '/healthz', timeout=20) as response:
            if response.status != 200:
                raise RuntimeError('Unhealthy')
    except Exception:
        for name in reversed(written):
            if name in before:
                client.publish(name, before[name])
            else:
                ftp.delete('/' + name)
        raise


if __name__ == '__main__':
    config = json.loads((ROOT / 'config/portal-privacy-release.yaml').read_text())
    with FTP_TLS(context=ssl.create_default_context(), timeout=config['ftp_timeout']) as ftp:
        ftp.connect(config['ftp_host'], config['ftp_port'])
        ftp.login(os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'])
        ftp.prot_p()
        release(ftp, config['portal_url'].rsplit('/partners/', 1)[0])
