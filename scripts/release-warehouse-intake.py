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



INPUTS=['app.html','index.php','lib/warehouse-operations-route.php','assets/warehouse-operations.js']


def once(text, anchor, replacement):
    if text.count(anchor)!=1:
        raise ValueError('Unrecognized integration: '+anchor[:44])
    return text.replace(anchor,replacement)


def stage(source):
    result={name:(ROOT/name).read_bytes() for name in [
        'lib/warehouse-intake.php','lib/warehouse-intake-report.php',
        'assets/warehouse-intake.js','assets/warehouse-intake-report.js']}
    app,index,route,js=(source[name].decode() for name in INPUTS)
    if hashlib.sha256(js.encode()).hexdigest()!='4963d90c67e6a7ad6b3388679e44ecda43df1dd70496e41a47dc30008b6e8bb2':
        raise ValueError('Unknown live receipt renderer')
    anchor='<script defer src="/assets/warehouse-operations.js?v=2"></script>'
    app=once(app,anchor,'<script defer src="/assets/warehouse-intake-report.js?v=1"></script>\n<script defer src="/assets/warehouse-intake.js?v=1"></script>')
    app=once(app,'shown=rows.filter(r=>r.serial_required||r.incoming||r.current||r.reserved||r.outgoing)','shown=rows')
    old="(new GpWarehouseOperations())->receipts($state['warehouse_movements'] ?? [], $day, $model)"
    route=once(route,old,"(new GpIntakeReport())->receipts($state['warehouse_movements'] ?? [], $day, $model, $state['inventory'] ?? [], $state['cartons'] ?? [], $intakeSearch)")
    anchor="$day = $_GET['day'] ?? null;"
    route=once(route,anchor,"require_once __DIR__.'/warehouse-intake-report.php';\n    $intakeSearch=$_GET['q']??''; if(!is_string($intakeSearch)||strlen($intakeSearch)>360) fail('جست‌وجو معتبر نیست',422);\n    "+anchor)
    anchor="if($p==='/api/warehouse/import'||$p==='/api/warehouse/import-file')"
    for field in ['stock','physical_stock','sellable_stock','max_sellable_stock','manual_stock','stock_source']:
        print('Product schema',field,index.count("'"+field+"'"))
    index=once(index,anchor,"require_once __DIR__.'/lib/warehouse-intake.php';\n"+anchor)
    result['index.php']=index.encode()
    result['lib/warehouse-operations-route.php']=route.encode()
    result['app.html']=app.encode()
    for name, data in result.items():
        if name.endswith('.php'):
            subprocess.run(['php','-l'],input=data,capture_output=True,check=True)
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
