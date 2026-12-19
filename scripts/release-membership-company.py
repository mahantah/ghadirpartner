"""Extend registration requests with an optional company ID."""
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


ROUTE='partners/lib/portal-membership-route.php'
INPUTS=['app.html',ROUTE]


def stage(source):
    route=source[ROUTE].decode()
    template=(ROOT/'lib/portal-membership-route.php').read_text()
    start=template.index("$companyId = $payload")
    end=template.index("foreach (['company', 'city', 'address']",start)
    anchor="$details = [];"
    if route.count(anchor)!=1 or 'company_national_id' in route:
        raise ValueError('Membership route changed')
    route=route.replace(anchor,template[start:end].strip())
    subprocess.run(['php','-l'],input=route.encode(),capture_output=True,check=True)
    app=source['app.html'].decode()
    anchor="""${esc(r.company||'-')}</span></td><td>${esc(r.mobile)}"""
    if app.count(anchor)!=1:
        raise ValueError('Registration table changed')
    extra="""${/^[0-9]{11}$/.test(r.company_national_id||'')?'<br><small>شناسه ملی شرکت: <bdi dir="ltr">'+esc(r.company_national_id)+'</bdi></small>':''}"""
    app=app.replace(anchor,anchor.replace('</span>', '</span>'+extra))
    return {ROUTE:route.encode(),'app.html':app.encode()}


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
        for prefix in ['']:
            try:
                with urlopen(site + prefix + '/api/registration-requests', timeout=20):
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
