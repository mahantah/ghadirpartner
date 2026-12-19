"""Stage only reviewed intake integrations, keeping the live application private."""
import hashlib
import re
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



INPUTS=['app.html','assets/warehouse-intake.js','assets/warehouse-intake-report.js']


def stage(source):
    for name,digest in zip(INPUTS[1:],[
        '2af9edc63bd15eb5773aab250a24df8bc7406bf20e6961e8919194247d2fa481',
        'a292566bfc5a71f71263cdc788b6434c889670938f0dea066a56ce7b1a402f11'
    ]):
        if hashlib.sha256(source[name]).hexdigest()!=digest:
            raise ValueError('Unexpected asset version: '+name)
    app=source['app.html'].decode()
    for path in INPUTS[1:]:
        if app.count('/'+path+'?v=1"')!=1:
            raise ValueError('Missing loader: '+path)
        app=app.replace('/'+path+'?v=1"','/'+path+'?v=2"')
    anchor='<script defer src="/assets/warehouse-intake-report.js?v=2"></script>'
    if app.count(anchor)!=1:
        raise ValueError('Missing report')
    result={name:(ROOT/name).read_bytes() for name in ['assets/warehouse-layout.css',*INPUTS[1:]]}
    result['app.html']=app.replace(anchor,'<link rel="stylesheet" href="/assets/warehouse-layout.css?v=1">\n'+anchor).encode()
    return result


def release(ftp, site):
    client = importlib.import_module('release-portal-phase-one').PhaseOneRelease(ftp, site)
    before = {name: client.read(name) for name in
              INPUTS}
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
        for prefix in ['intake-suppliers','manual-quantity','receipts']:
            try:
                with urlopen(site + '/api/warehouse/' + prefix, timeout=20):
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
