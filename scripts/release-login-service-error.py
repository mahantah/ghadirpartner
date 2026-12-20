"""Only change error display in the static automation shell."""
import importlib
import json
import os
import ssl
from ftplib import FTP_TLS
from pathlib import Path
from urllib.request import urlopen

ROOT = Path(__file__).resolve().parents[1]


def stage(app):
    helper = (ROOT / 'assets/login-service-error.js').read_text()
    start = 'async function doLogin(){'
    catch = "$('lmsg').textContent=e.message"
    guard = 'if(!r.ok)throw new Error(await r.text());'
    if any(app.count(token) != 1 for token in (start,catch,guard)) or 'gpLoginServiceError' in app:
        raise ValueError('Unexpected login shell')
    if not app.index(start) < app.index(catch) < app.index('async function doLogout()',app.index(start)):
        raise ValueError('Unexpected error handler')
    app = app.replace(start,helper+start).replace(catch,"$('lmsg').textContent=gpLoginServiceError(e.message)")
    return app.replace(guard, "if(r.status===508||r.status===503)throw new Error(gpLoginServiceError('',r.status));"+guard)


def release(ftp, site):
    client = importlib.import_module('release-portal-phase-one').PhaseOneRelease(ftp,site)
    before = client.read('app.html')
    after = stage(before.decode()).encode()
    if client.read('app.html') != before:
        raise RuntimeError('Live source changed')
    try:
        client.publish('app.html',after)
        if client.read('app.html') != after:
            raise RuntimeError('Upload verification failed')
        with urlopen(site+'/app.html?check=login-service-error',timeout=20) as response:
            if b'gpLoginServiceError(e.message)' not in response.read():
                raise RuntimeError('Missing login message handler')
    except Exception:
        if client.read('app.html') == after:
            client.publish('app.html',before)
        raise


if __name__ == '__main__':
    config = json.loads((ROOT / 'config/portal-privacy-release.yaml').read_text())
    with FTP_TLS(context=ssl.create_default_context(), timeout=config['ftp_timeout']) as ftp:
        ftp.connect(config['ftp_host'], config['ftp_port'])
        ftp.login(os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'])
        ftp.prot_p()
        release(ftp, config['portal_url'].rsplit('/partners/', 1)[0])

