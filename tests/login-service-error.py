import importlib, subprocess
stage = importlib.import_module('scripts.release-login-service-error').stage
fixture = """let label={};
const $=()=>label;
async function req(r){if(!r.ok)throw new Error(await r.text());}
async function doLogin(){try{await req(response)}catch(e){$('lmsg').textContent=e.message}}
async function doLogout(){}
const response={ok:false,status:508,text:async()=>'<html>508</html>'};
doLogin().then(()=>require('node:assert').match(label.textContent,/شلوغ/));"""
subprocess.run(['node'], input=stage(fixture),text=True,check=True)
try:
    stage('unrecognized')
except ValueError:
    pass
else:
    raise AssertionError('missing integration guard')
