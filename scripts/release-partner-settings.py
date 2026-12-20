"""Install the public app configuration and authenticated controls on a healthy host."""
import subprocess
from ftplib import error_perm
from urllib.error import HTTPError
import importlib
import json
import os
import ssl
from ftplib import FTP_TLS
from pathlib import Path
from urllib.request import urlopen

ROOT = Path(__file__).resolve().parents[1]


FILES=['lib/order-intake.php','lib/order-intake-route.php','assets/order-intake.js','app.html']
NEW=['assets/partner-settings.json','lib/partner-settings.php','assets/partner-settings.js','assets/partner-settings.css']


def once(text,old,new):
    if text.count(old)!=1:
        raise ValueError('Unexpected integration point: '+old[:45])
    return text.replace(old,new)


def stage(before):
    files={name:(ROOT/name).read_bytes() for name in NEW}
    policy,route,js,app=[before[name].decode() for name in FILES]
    marker="require_once __DIR__.'/partner-settings.php';"
    route=once(route,'declare(strict_types=1);','declare(strict_types=1);\n'+marker)
    anchor='        return $policy;'
    policy=once(policy,anchor, marker+"""
        $settings=PartnerSettings::read();
        $policy['opening_hour']=$settings['opening'];
        $policy['closing_hour']=$settings['closing'];
"""+anchor)
    policy=once(policy,"'سفارش‌گیری بسته است. ثبت سفارش هر روز از ساعت ۹ تا ۱۸ به وقت تهران امکان‌پذیر است.'",
                """'سفارش‌گیری بسته است. ساعت مجاز به وقت تهران: '.$status['opening_hour'].' تا '.$status['closing_hour']""")
    js=once(js,'سفارش‌گیری در بازهٔ ۹ تا ۱۸ دوباره فعال شود؟','سفارش‌گیری در ساعات تعیین‌شده دوباره فعال شود؟')
    js=once(js,'سفارش‌گیری فقط از ساعت ۹ تا ۱۸ به وقت تهران فعال است.','سفارش‌گیری در ساعات تعیین‌شده در مدیریت اپلیکیشن فعال است.')
    app=once(app,'/assets/order-intake.js?v=1"','/assets/order-intake.js?v=2"')
    anchor='<script defer src="/assets/app-errors.js?v=1"></script>'
    app=once(app,anchor,anchor+'\n<link rel="stylesheet" href="/assets/partner-settings.css?v=1">\n<script defer src="/assets/partner-settings.js?v=1"></script>')
    for path,text in zip(FILES,[policy,route,js,app]):
        files[path]=text.encode()
    for path,data in files.items():
        if path.endswith('.php'):
            subprocess.run(['php','-l'],input=data,capture_output=True,check=True)
        if path.endswith('.js'):
            subprocess.run(['node','--check'],input=data,capture_output=True,check=True)
    return files


def health(site):
    with urlopen(site+'/healthz',timeout=10) as r:
        if r.status!=200: raise RuntimeError('Unhealthy host')


def release(ftp,site):
    health(site)
    client=importlib.import_module('release-portal-phase-one').PhaseOneRelease(ftp,site)
    before={name:client.read(name) for name in FILES}
    files=stage(before)
    for name in NEW:
        try:
            client.read(name)
        except error_perm as e:
            if not str(e).startswith('550'): raise
        else:
            raise RuntimeError('Existing file: '+name)
    health(site)
    written=[]
    try:
        for name,data in files.items():
            if name in before and client.read(name)!=before[name]: raise RuntimeError('Live source changed')
            written.append(name)
            client.publish(name,data)
            if client.read(name)!=data: raise RuntimeError('Verification failed')
        with urlopen(site+'/assets/partner-settings.json',timeout=10) as r:
            if json.load(r)!=json.loads(files['assets/partner-settings.json']): raise RuntimeError('Unexpected settings')
        try:
            with urlopen(site+'/api/manage/partner-settings',timeout=10):
                raise RuntimeError('Missing authentication')
        except HTTPError as e:
            if e.code not in (401,403): raise
        health(site)
    except Exception:
        for name in reversed(written):
            if name in before:
                client.publish(name,before[name])
            else:
                try:
                    if client.read(name)==files[name]: ftp.delete('/'+name)
                except error_perm as e:
                    if not str(e).startswith('550'): raise
        raise


if __name__ == '__main__':
    config = json.loads((ROOT / 'config/portal-privacy-release.yaml').read_text())
    with FTP_TLS(context=ssl.create_default_context(), timeout=config['ftp_timeout']) as ftp:
        ftp.connect(config['ftp_host'], config['ftp_port'])
        ftp.login(os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'])
        ftp.prot_p()
        release(ftp, config['portal_url'].rsplit('/partners/', 1)[0])

