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



INPUTS=['app.html','assets/warehouse-layout.css','assets/warehouse-intake-report.js']


def stage(source):
    app=source['app.html'].decode()
    result={}
    for name,version,digest in zip(INPUTS[1:],[1,2],[
        '09e6e26d94870081206ca49d241f7812d04591ff0869af3c393152873b3ad5e7',
        '1da6b50591d3913b3326e73798752646cae06d266f0e4d6965029cf99be4d655'
    ]):
        if hashlib.sha256(source[name]).hexdigest()!=digest:
            raise ValueError('Unexpected asset version: '+name)
        anchor=f'/{name}?v={version}"'
        if app.count(anchor)!=1:
            raise ValueError('Missing loader: '+name)
        app=app.replace(anchor,f'/{name}?v={version+1}"')
        result[name]=(ROOT/name).read_bytes()
    result['app.html']=app.encode()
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
