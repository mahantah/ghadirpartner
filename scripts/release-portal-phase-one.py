"""Stage and publish the phase-one portal changes using the configured FTPS account."""

from __future__ import annotations

import io
import json
import os
import re
import ssl
import subprocess
import sys
from ftplib import FTP_TLS, error_perm
from importlib import import_module
from pathlib import Path
from shutil import which
from tempfile import TemporaryDirectory
from urllib.error import HTTPError
from urllib.request import urlopen
from uuid import uuid4

ROOT = Path(__file__).resolve().parents[1]


class PhaseOneRelease:
    """Publish dependencies first and restore previous entry points on verification failure."""

    def __init__(self, ftp: FTP_TLS, site: str) -> None:
        """Use a verified connection and the configured portal origin."""
        self.ftp = ftp
        self.site = site.rstrip("/")

    def read(self, path: str) -> bytes:
        """Read a deployment file without printing its content."""
        content = io.BytesIO()
        self.ftp.retrbinary("RETR /" + path, content.write)
        return content.getvalue()

    def publish(self, path: str, data: bytes) -> None:
        """Verify staging bytes before replacing a file by rename."""
        try:
            if self.read(path) == data:
                return
        except error_perm as error:
            if not str(error).startswith("550"):
                raise
        directory, _, _ = path.rpartition("/")
        staging = (
            (directory + "/" if directory else "") + ".phase-" + uuid4().hex + ".php"
        )
        try:
            # The staging suffix is executable, so HTML or JS is guarded while temporary.
            guarded = (
                data
                if data.startswith(b"<?php")
                else b"<?php http_response_code(404);exit;?>" + data
            )
            self.ftp.storbinary("STOR /" + staging, io.BytesIO(guarded))
            if self.read(staging) != guarded:
                raise RuntimeError("staging verification failed for " + path)
            if guarded != data:
                self.ftp.storbinary("STOR /" + staging, io.BytesIO(data))
            self.ftp.rename("/" + staging, "/" + path)
        finally:
            try:
                self.ftp.delete("/" + staging)
            except error_perm:
                pass

    def verify(self, staged: Path, shell_assets: tuple[str, ...]) -> None:
        """Check public asset bytes and require the private report routes to reject anonymous access."""
        stage = import_module("stage-customer-purchase-report").CustomerPurchaseReportStage
        app = (staged / "app.html").read_text() + (
            staged / "partners/portal.html"
        ).read_text()
        for asset in (
            "customer-purchase-report.js",
            "portal-messages.js",
            "portal-phase-two-navigation.js",
            "portal-wallet-report.js",
            "portal-customer-access.js",
            "customer-consignments.js",
            "irankish-wallet.js",
            "portal-phase-two.css",
            "automation-animated-checkbox.css",
            "portal-phase-two-activity.js",
            "portal-phase-two-activity-client.js",
            "order-followup.js",
            stage.order_return_asset,
            *stage.warehouse_operations_assets,
            "order-followup.css",
            "order-shipping-receipts.js",
            "order-shipping-receipts.css",
            *stage.automation_form_assets,
            *stage.offer_editor_assets,
            stage.dock_script,
            *shell_assets,
        ):
            match = re.search(
                r'["\x27](/assets/' + re.escape(asset) + r'[^"\x27]*)', app
            )
            if not match:
                raise RuntimeError("missing asset loader: " + asset)
            with urlopen(self.site + match[1], timeout=20) as response:
                if response.read() != (staged / "assets" / asset).read_bytes():
                    raise RuntimeError("public asset mismatch: " + asset)
        with urlopen(f"{self.site}/assets/{stage.anime_asset}", timeout=20) as response:
            if response.read() != (staged / "assets" / stage.anime_asset).read_bytes():
                raise RuntimeError("public Anime.js module mismatch")
        for route in (
            "/partners/api/native/panel-switches",
            "/partners/api/wallet/refunds",
            "/partners/api/native/account-bank",
            "/partners/api/native/account-users",
            "/api/customer-accounts/access?customer_id=1",
            "/api/warehouse/receipts",
            "/partners/api/native/order-proof",
            "/api/reports/portal-activity",
            "/api/portal-messages/templates",
            "/api/order-followup/alerts",
            "/api/reports/portal-wallet",
            "/api/customer-consignments",
            "/partners/api/wallet/irankish",
            "/partners/api/order-followup",
            "/api/order-shipping-receipts",
            "/partners/api/order-shipping-receipts",
            "/api/reports/customer-purchases",
            "/api/portal-messages",
            "/partners/api/notifications/staff",
        ):
            try:
                with urlopen(self.site + route, timeout=20):
                    raise RuntimeError(
                        "private route accepted anonymous request: " + route
                    )
            except HTTPError as error:
                if error.code not in (401, 403):
                    raise

    def verify_bijak_layout(self, work: Path, staged: Path) -> None:
        """Print a synthetic order through the installed dispatch template."""
        labels = work / "labels-v5348.php"
        labels.write_bytes(self.read("lib/labels-v5348.php"))
        preview = work / "bijak.html"
        subprocess.run(
            ["php", str(ROOT / "tests/bijak-live-template.php"), str(labels),
             str(staged / "lib/bijak-notes.php"), str(preview)],
            check=True,
        )
        browser = which("google-chrome") or which("chromium")
        if browser is None:
            raise RuntimeError("Chromium is required to verify the dispatch print layout.")
        pdf = work / "bijak.pdf"
        subprocess.run(
            [browser, "--headless", "--no-sandbox", "--disable-background-networking",
             "--host-resolver-rules=MAP * ~NOTFOUND", "--no-pdf-header-footer",
             f"--user-data-dir={work / 'bijak-chrome'}", f"--print-to-pdf={pdf}",
             preview.as_uri()],
            check=True, capture_output=True, timeout=30,
        )
        pages = len(re.findall(rb"/Type\s*/Page\b", pdf.read_bytes()))
        if pages != 1:
            raise RuntimeError(f"Synthetic dispatch slip printed on {pages} pages; expected one.")
        print("Synthetic dispatch slip printed on one page with the full order note.")

    def run(self, apply: bool) -> None:
        """Prepare and lint the exact live candidate, then apply when explicitly invoked."""
        module = import_module("stage-customer-purchase-report")
        stage = module.CustomerPurchaseReportStage
        shell_assets: tuple[str, ...] = (
            *stage.sidebar_assets,
            *stage.console_assets,
            stage.dock_asset,
            stage.proof_asset,
            stage.followup_bridge,
        )
        entries = (
            *(f"assets/{name}" for name in shell_assets),
            stage.order_flow_library,
            stage.credit_library,
            stage.native_proof_router,
            "index.php",
            "app.html",
            "partners/index.php",
            "partners/privacy.html",
            "partners/portal.html",
        )
        with TemporaryDirectory() as directory:
            work = Path(directory)
            source, staged = work / "source", work / "staged"
            (source / "partners").mkdir(parents=True)
            originals = {path: self.read(path) for path in entries}
            for path, data in originals.items():
                (source / path).parent.mkdir(parents=True, exist_ok=True)
                (source / path).write_bytes(data)
            stage(ROOT).stage(source, staged, source / "partners/index.php")
            self.verify_bijak_layout(work, staged)
            privacy = (source / "partners/privacy.html").read_text()
            note = "<p>در عضویت، کد ملی برای بررسی هویت توسط مدیر و شماره همراه برای ارسال کد تأیید دریافت می‌شود. وضعیت خواندن پیام‌های داخل برنامه برای پیگیری پیام‌ها ثبت می‌شود.</p>"
            if note not in privacy:
                if privacy.count("</main>") != 1:
                    raise RuntimeError("privacy notice anchor mismatch")
                privacy = privacy.replace("</main>", note + "\n</main>", 1)
            activity_note = "<p>زمان آخرین حضور و نام و تعداد کالاهای انتخاب‌شده برای گزارش همکاری ثبت می‌شود. سبدهای رهاشده تا پایان روز تهران در گزارش دیده می‌شوند. سابقهٔ آماری انتخاب‌ها تا ۳۰ روز در گزارش قابل مشاهده است.</p>"
            if activity_note not in privacy:
                privacy = privacy.replace("</main>", activity_note + "\n</main>", 1)
            (staged / "partners/privacy.html").write_text(privacy)
            for php_path in staged.rglob("*.php"):
                subprocess.run(
                    ["php", "-l", str(php_path)], check=True, capture_output=True
                )
            for name in (
                *shell_assets,
                *stage.automation_form_assets,
                *stage.offer_editor_assets,
                stage.dock_script,
                stage.anime_asset,
                stage.followup_asset,
                stage.order_return_asset,
                *stage.warehouse_operations_assets,
                "portal-wallet-report.js",
                "portal-customer-access.js",
                "customer-consignments.js",
                "irankish-wallet.js",
                "order-shipping-receipts.js",
            ):
                if not name.endswith(".js"):
                    continue
                subprocess.run(
                    ["node", "--check", str(staged / "assets" / name)], check=True
                )
            subprocess.run(
                ["node", str(ROOT / "tests/portal-sidebar.cjs"), str(staged)],
                check=True,
            )
            subprocess.run(
                ["node", str(ROOT / "tests/portal-console.cjs"), str(staged)],
                check=True,
            )
            subprocess.run(
                ["php", str(ROOT / "tests/portal-panel-switches.php"), str(staged)],
                check=True,
            )
            print("Live anchors and PHP syntax verified.")
            if not apply:
                return
            for path in entries:
                if self.read(path) != originals[path]:
                    raise RuntimeError(
                        "live entry point changed before publication: " + path
                    )
            for folder in ("/partners/lib",):
                try:
                    self.ftp.mkd(folder)
                except error_perm:
                    self.ftp.cwd(folder)
                    self.ftp.cwd("/")
            for file in sorted(staged.rglob("*")):
                if file.is_file():
                    path = file.relative_to(staged).as_posix()
                    if path not in entries:
                        self.publish(path, file.read_bytes())
            replaced = []
            try:
                for path in entries:
                    data = (staged / path).read_bytes()
                    self.publish(path, data)
                    replaced.append(path)
                    if self.read(path) != data:
                        raise RuntimeError("entry point verification failed: " + path)
                self.verify(staged, shell_assets)
            except Exception:
                for path in reversed(replaced):
                    self.publish(path, originals[path])
                raise
            print("Published and verified phase-one routes and assets.")


def main() -> None:
    """Run inspection or application using the existing production configuration."""
    if sys.argv[1:] not in (["inspect"], ["apply"]):
        raise SystemExit("Specify inspect or apply.")
    # The invoice release owns these two shared modules. Avoid republishing the
    # full portal (and its older follow-up script tag) for this scoped update.
    before = os.environ.get("BEFORE", "")
    if not before and os.environ.get("GITHUB_EVENT_NAME") == "push":
        before = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text())["before"]
    if sys.argv[1] == "inspect" and os.environ.get("GITHUB_EVENT_NAME") == "pull_request":
        before = subprocess.check_output(["git", "rev-parse", "HEAD^1"], text=True).strip()
    if re.fullmatch(r"[a-f0-9]{40}", before):
        changed = set(
            subprocess.check_output(
                ["git", "diff", "--name-only", before, "HEAD"], text=True
            ).splitlines()
        )
        if "scripts/release-pricing-fix.py" in changed and changed <= {
            "assets/order-followup.js",
            "lib/invoice-link-route.php",
            "lib/irankish-wallet.php",
            "lib/order-followup.php",
            "scripts/release-portal-phase-one.py",
            "scripts/release-pricing-fix.py",
            "tests/invoice-link.php",
            "tests/irankish-wallet.php",
            "tests/order-amendment-entry.test.js",
        }:
            subprocess.run(
                [sys.executable, str(ROOT / "scripts/release-pricing-fix.py"), sys.argv[1]],
                check=True,
            )
            return
    config = json.loads((ROOT / "config/portal-privacy-release.yaml").read_text())
    with FTP_TLS(
        context=ssl.create_default_context(), timeout=config["ftp_timeout"]
    ) as ftp:
        ftp.connect(config["ftp_host"], config["ftp_port"])
        ftp.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])
        ftp.prot_p()
        site = config["portal_url"].rsplit("/partners/", 1)[0]
        if re.fullmatch(r"[a-f0-9]{40}",before) and "tests/warehouse-event-labels.php" in changed:
            client=PhaseOneRelease(ftp,site)
            route="lib/warehouse-operations-route.php"
            report="lib/warehouse-intake-report.php"
            asset="assets/warehouse-intake-report.js"
            originals={p:client.read(p) for p in ("index.php","app.html",route,report,asset)}
            index=originals["index.php"].decode()
            entry=originals[route].decode()
            helper="lib/warehouse-intake-labels.php"
            test="tests/warehouse-event-labels.php"
            if changed!={helper,asset,report,test,"scripts/release-portal-phase-one.py"}:
                raise RuntimeError("Unexpected report change")
            for name in (report,asset):
                if originals[name].replace(b"\r",b"")!=subprocess.check_output(["git","show",before+":"+name]):
                    raise RuntimeError("Unexpected report revision")
            subprocess.run(["php",test],cwd=ROOT,check=True)
            subprocess.run(["node","--check",asset],cwd=ROOT,check=True)
            def once(s,anchor,replacement):
                if s.count(anchor)!=1:
                    raise RuntimeError("Unexpected report anchor: "+anchor[:60])
                return s.replace(anchor,replacement,1)
            entry=once(entry,"$state['cartons'] ?? [], $intakeSearch)","$state['cartons'] ?? [], $intakeSearch, $state['orders'] ?? [])")
            anchor="$events[$key]['items'][]=['product'=>$sale['product']"
            index=once(index,anchor,anchor+",'movement_id'=>$sale['id']??0,'movement_note'=>$sale['note']??''")
            loop="foreach($s['orders']??[] as $o){"
            a=index.index(loop,index.index("if($p==='/export/exit.xlsx'){"))
            b=index.index("usort($data",a)
            part=once(index[a:b],loop,"require_once __DIR__.'/lib/warehouse-intake-labels.php';$gpLabelRows=($_GET['view']??'')==='warehouse_rows';"+loop+"if($gpLabelRows)$gpLabelIndex=GpWarehouseLabels::index($o);")
            pos=part.index(";",part.index("$data[]"))+1
            part=part[:pos]+"if($gpLabelRows)$data[count($data)-1]['operations']=GpWarehouseLabels::outgoing($gpLabelIndex,$it,(string)($ev['at']??''),$qty);"+part[pos:]
            part=once(part,"'qty','shipping','by']","'qty','shipping','by','operations']")
            index=index[:a]+part+index[b:]
            html=once(originals["app.html"].decode(),asset+"?v=2",asset+"?v=3")
            html=once(html,"items:[{product:row.product,qty:row.qty}]","items:[{product:row.product,qty:row.qty,operations:row.operations}]")
            a=html.index("function gpRenderExitRows(events)")
            b=html.index("function closeJPickers()",a)
            field="${esc(x.it.product)}</div>"
            block=once(html[a:b],field,field+"${window.gpExitOperationLabels?.(x.it.operations)||''}")
            html=html[:a]+block+html[b:]
            subprocess.run(["node","--check"],input=block.encode(),capture_output=True,check=True)
            updates={helper:(ROOT/helper).read_bytes(),report:(ROOT/report).read_bytes(),route:entry.encode(),"index.php":index.encode(),asset:(ROOT/asset).read_bytes(),"app.html":html.encode()}
            for name,data in updates.items():
                if name.endswith(".php"):
                    subprocess.run(["php","-l"],input=data,check=True,capture_output=True)
            if sys.argv[1]=="apply":
                try:
                    installed=client.read(helper)
                except error_perm as error:
                    if not str(error).startswith("550"):
                        raise
                else:
                    if installed!=updates[helper]:
                        raise RuntimeError("Unknown session helper")
                written=[]
                try:
                    for name,data in updates.items():
                        if name in originals and client.read(name)!=originals[name]:
                            raise RuntimeError("Concurrent change")
                        client.publish(name,data)
                        written.append(name)
                        if client.read(name)!=data:
                            raise RuntimeError("Verification failed")
                except Exception:
                    for name in reversed(written):
                        if name in originals:
                            client.publish(name,originals[name])
                    raise
            print("AGENT_CHECK labels verified",sys.argv[1])
            return
        if re.fullmatch(r"[a-f0-9]{40}",before) and "tests/channel-offers-loader.test.js" in changed:
            asset="assets/channel-offers-loader.js"
            if changed!={asset,"scripts/release-portal-phase-one.py","tests/channel-offers-loader.test.js"}:
                raise RuntimeError("Unexpected channel offers patch")
            subprocess.run(["node","--test","tests/channel-offers-loader.test.js"],cwd=ROOT,check=True)
            client=PhaseOneRelease(ftp,site)
            menu="assets/menu-live-v3.js"
            originals={name:client.read(name) for name in (menu,"app.html")}
            def swap(text,old,new):
                if text.count(old)!=1:
                    raise RuntimeError("Unexpected channel offers anchor: "+old[:35])
                return text.replace(old,new,1)
            source=originals[menu].decode().replace("\r\n","\n")
            ref=(ROOT/menu).read_text()
            start=ref.index("    if (typeof loadPortalAdmin === 'function' && !(window.PORTAL_CATALOG")
            end=ref.index("\n  }",start)
            source=swap(source,ref[start:end],"    if (typeof loadPortalOffers === 'function') loadPortalOffers('channel');")
            html=originals["app.html"].decode()
            start="async function loadPortalOffers(){try{PORTAL_OFFERS=await req('/api/offers');"
            a=html.index(start)
            b=html.index("}catch(e){alert(e.message)}}",a)
            renderer="function gpRenderChannelOffers(catalog){"+html[a+len(start):b]+"}"
            renderer=swap(renderer,"PORTAL_CATALOG.map(","catalog.map(")
            loader=(ROOT/asset).read_text()+"\n"+renderer
            html=swap(html,html[a:b+len("}catch(e){alert(e.message)}}")],loader)
            html=swap(html,"PORTAL_CATALOG=cat;","PORTAL_CATALOG=gpProductList(cat);")
            html=swap(html,menu+"?v=",menu+"?channelFix=1&v=")
            for js in (source,loader):
                subprocess.run(["node","--check"],input=js.encode(),capture_output=True,check=True)
            updates={menu:source.encode(),"app.html":html.encode()}
            if sys.argv[1]=="apply":
                written=[]
                try:
                    for name,data in updates.items():
                        if client.read(name)!=originals[name]:
                            raise RuntimeError("Concurrent page change")
                        client.publish(name,data)
                        written.append(name)
                        if client.read(name)!=data:
                            raise RuntimeError("Channel page verification failed")
                except Exception:
                    for name in reversed(written):
                        client.publish(name,originals[name])
                    raise
            print("AGENT_CHECK channel loading verified",sys.argv[1])
            return
        if re.fullmatch(r"[a-f0-9]{40}",before) and "tests/browser-session.php" in changed:
            module="lib/browser-session.php"
            if changed!={module,"tests/browser-session.php","scripts/release-portal-phase-one.py"}:
                raise RuntimeError("Unexpected browser update")
            with TemporaryDirectory() as temp:
                root=Path(temp)/"site"
                for item in [module,"tests/browser-session.php"]:
                    target=root/item
                    target.parent.mkdir(parents=True,exist_ok=True)
                    target.write_bytes((ROOT/item).read_bytes())
                subprocess.run(["php","tests/browser-session.php"],cwd=root,check=True)
            client=PhaseOneRelease(ftp,site)
            originals={}
            updates={module:(ROOT/module).read_bytes()}
            targets=["index.php"]
            for path in targets:
                original=client.read(path)
                router=original.decode()
                prefix="__DIR__"
                timeout="if(!empty($_SESSION['last_seen'])"
                if router.count(timeout)!=1 or router.count("function auth(")!=1:
                    raise RuntimeError("Unexpected browser session policy")
                if router.count("setcookie(session_name()")!=1 or router.count("session_start();")!=2 or router.count("session_name('ghadir_session')")!=1:
                    raise RuntimeError("Unexpected session cookie setup")
                if router.index("setcookie(session_name()")<router.index("session_start();"):
                    raise RuntimeError("Unexpected cookie refresh order")
                router=router.replace("setcookie(session_name()", "if(!isset($_SESSION['gp_browser']))setcookie(session_name()",1)
                boot="require_once "+prefix+".'/lib/browser-session.php';PartnerBrowserSession::prepare();"
                router=router.replace('session_start();',boot+'session_start();',1)
                router=router.replace(timeout,"if(!isset($_SESSION['gp_browser'])&&"+timeout[3:])
                start=router.index("function auth(")
                end=router.index("return $u;}",router.index("if(!$u)fail(",start))
                if end-start>2400:
                    raise RuntimeError("Unexpected authentication guard")
                check="if(!PartnerBrowserSession::valid($u)){session_unset();session_destroy();fail('ورود مجدد الزامی است',401);}"
                renew="PartnerBrowserSession::renew($u);"
                router=router[:end]+renew+router[end:]
                router=router[:start]+router[start:].replace("if(!$u)fail(",check+"if(!$u)fail(",1)
                subprocess.run(["php","-l"],input=router.encode(),check=True,capture_output=True)
                originals[path]=original
                updates[path]=router.encode()
            from urllib.error import HTTPError as WebSessionError
            from urllib.request import Request
            from secrets import token_hex
            import time
            stage="gp-browser-"+uuid4().hex+".php"
            nonce=token_hex(32)
            guard="<?php if(time()>"+str(int(time.time())+150)+"||!hash_equals('"+nonce+"',$_SERVER['HTTP_X_SESSION_CHECK']??'')){http_response_code(404);exit;}ini_set('display_errors','0');"
            source=(ROOT/module).read_text().split("declare(strict_types=1);",1)[1].replace("dirname(__DIR__,2)","dirname(__DIR__)")
            test=(ROOT/"tests/browser-session.php").read_text().split("require dirname(__DIR__).'/lib/browser-session.php';",1)[1]
            probe=guard+source+test+"echo 'BROWSER_OK';"
            try:
                client.publish(stage,probe.encode())
                with urlopen(Request(site+"/"+stage,data=b"test",headers={"X-Session-Check":nonce}),timeout=30) as res:
                    cookies=res.headers.get_all("Set-Cookie") or []
                    if res.read()!=b"BROWSER_OK" or not any("Max-Age=31536000" in c and "httponly" in c.lower() and "secure" in c.lower() for c in cookies):
                        raise RuntimeError("Browser persistence check failed")
            finally:
                ftp.delete("/"+stage)
            if sys.argv[1]=="apply":
                try:
                    installed=client.read(module)
                except error_perm as error:
                    if not str(error).startswith("550"):
                        raise
                else:
                    if installed!=updates[module]:
                        raise RuntimeError("Unknown session module")
                written=[]
                try:
                    for name,data in updates.items():
                        if name in originals and client.read(name)!=originals[name]:
                            raise RuntimeError("Concurrent change")
                        client.publish(name,data)
                        written.append(name)
                        if client.read(name)!=data:
                            raise RuntimeError("Verification failed")
                    for name in targets:
                        endpoint=site+"/api/me"
                        try:
                            urlopen(Request(endpoint,headers={"User-Agent":"Browser session test"}),timeout=30)
                        except WebSessionError as error:
                            if error.code!=401:
                                raise
                        else:
                            raise RuntimeError("Expected anonymous rejection")
                except Exception:
                    for name in reversed(written):
                        if name in originals:
                            client.publish(name,originals[name])
                    raise
            print("AGENT_CHECK browser session verified",sys.argv[1])
            return
        if re.fullmatch(r"[a-f0-9]{40}",before) and "tests/native-session.php" in changed:
            module="lib/native-session.php"
            if changed != {"scripts/release-portal-phase-one.py","tests/native-session.php"}:
                raise RuntimeError("Unexpected native session patch")
            subprocess.run(["php","tests/native-session.php"],cwd=ROOT,check=True)
            client=PhaseOneRelease(ftp,site)
            path="partners/index.php"
            original=client.read(path)
            router=original.decode()
            timeout="session_start();if(!empty($_SESSION['last_seen'])&&time()-$_SESSION['last_seen']>1800)"
            hook="require_once dirname(__DIR__).'/lib/native-session.php';"
            hook+="PartnerNativeSession::prepare(PartnerNativeSession::directory());session_start();"
            hook+="if(!isset($_SESSION['gp_native_binding'])&&!empty($_SESSION['last_seen'])&&time()-$_SESSION['last_seen']>1800)"
            if router.count(timeout)!=1 or router.count('function auth(')!=1:
                raise RuntimeError("Unexpected session initialization")
            router=router.replace(timeout,hook)
            start=router.index('function auth(')
            end=router.index('return $u;}',router.index('if(!$u)fail(',start))
            if end-start>2400:
                raise RuntimeError("Unexpected active-user lookup")
            check="if(!PartnerNativeSession::valid($u)){session_unset();session_destroy();fail('ورود مجدد الزامی است',401);}"
            persist="PartnerNativeSession::persist($u,PartnerNativeSession::directory());"
            router=router[:end]+persist+router[end:]
            router=router[:start]+router[start:].replace('if(!$u)fail(',check+'if(!$u)fail(',1)
            subprocess.run(["php","-l"],input=router.encode(),check=True,capture_output=True)
            import time
            from secrets import token_hex
            from urllib.request import Request
            nonce=token_hex(32)
            stage="gp-session-"+uuid4().hex+".php"
            guard="<?php if(time()>"+str(int(time.time())+150)+"||!hash_equals('"+nonce+"',$_SERVER['HTTP_X_SESSION_CHECK']??'')){http_response_code(404);exit;}ini_set('display_errors','0');"
            source=(ROOT/module).read_text().split("declare(strict_types=1);",1)[1]
            test=(ROOT/"tests/native-session.php").read_text().split("require dirname(__DIR__).'/lib/native-session.php';",1)[1]
            from urllib.error import HTTPError as session_http_error
            probe=guard+source+test.replace("sys_get_temp_dir()", "dirname(__DIR__)")+"echo 'SESSION_OK';"
            try:
                client.publish(stage,probe.encode())
                with urlopen(Request(site+"/"+stage,data=b"test",headers={"X-Session-Check":nonce}),timeout=30) as res:
                    if res.read()!=b"SESSION_OK":
                        raise RuntimeError("Host session test failed")
            finally:
                ftp.delete("/"+stage)
            if sys.argv[1]=="apply":
                if client.read(path)!=original:
                    raise RuntimeError("Router changed during test")
                try:
                    installed=client.read(module)
                except error_perm as error:
                    if not str(error).startswith("550"):
                        raise
                else:
                    if installed!=(ROOT/module).read_bytes():
                        raise RuntimeError("Unexpected session module")
                client.publish(module,(ROOT/module).read_bytes())
                try:
                    client.publish(path,router.encode())
                    if client.read(path)!=router.encode() or client.read(module)!=(ROOT/module).read_bytes():
                        raise RuntimeError("Deployment verification failed")
                    try:
                        urlopen(Request(site+"/partners/api/me",headers={"User-Agent":"GhadirPartnerNative/test Android"}),timeout=30)
                    except session_http_error as error:
                        if error.code!=401:
                            raise
                    else:
                        raise RuntimeError("Expected unauthenticated response")
                except Exception:
                    client.publish(path,original)
                    raise
            print("AGENT_CHECK session verified",sys.argv[1])
            return
        if re.fullmatch(r"[a-f0-9]{40}",before) and "tests/agent-save.test.js" in changed:
            script="assets/plans-icon-agent-lock-v1.js"
            if changed != {script,"scripts/release-portal-phase-one.py","tests/agent-save.test.js"}:
                raise RuntimeError("Unexpected agent patch")
            subprocess.run(["node","--test","tests/agent-save.test.js"],cwd=ROOT,check=True)
            subprocess.run(["php","tests/guest-catalog.php"],cwd=ROOT,check=True)
            client=PhaseOneRelease(ftp,site)
            old=subprocess.check_output(["git","show",before+":"+script])
            if client.read(script).replace(b"\r",b"")!=old:
                raise RuntimeError("Unexpected channel asset")
            router=client.read("partners/index.php").decode()
            admin=client.read("index.php").decode()
            shell=client.read("app.html")
            tag=b"assets/plans-icon-agent-lock-v1.js?v=1&whfix=20261028a"
            if shell.count(tag)!=1:
                raise RuntimeError("Unexpected agent asset reference")
            sources={script:client.read(script),"app.html":shell}
            files={script:(ROOT/script).read_bytes(),"app.html":shell.replace(tag,tag+b"&channel=2")}
            if client.read("lib/guest-catalog.php").replace(b"\r",b"")!=(ROOT/"lib/guest-catalog.php").read_bytes() or router.count("PartnerGuestCatalog::agent")!=2:
                raise RuntimeError("Unexpected ordering policy")
            route="if($p==='/api/customers/edit'){$u=auth(['sales']);"
            anchor="$c['parent_marketer_id']=$newParent;"
            if admin.count(route)!=1:
                raise RuntimeError("Unexpected customer edit authorization")
            start=admin.index(route)
            end=admin.index("return $c;}));}",start)
            block=admin[start:end]
            if block.count(anchor)!=1 or "sales_channel" in block or "$c=&$s['customers'][$i];" not in block:
                raise RuntimeError("Unexpected customer edit implementation")
            patch="""if(array_key_exists('sales_channel',$x)){
                $channel=$x['sales_channel'];
                $role=$x['rep_role']??null;
                if($channel==='agent'){
                    if($role!=='agent'||$newParent!==0||!empty($c['is_marketer']))fail('مدل عامل فروش با اطلاعات همکاری سازگار نیست',422);
                }elseif($channel==='rep'){
                    $role=$newParent>0?'sub':(!empty($c['is_marketer'])?'marketer':'rep');
                }else{fail('مدل همکاری معتبر نیست',422);}
                $c['sales_channel']=$channel;
                $c['rep_role']=$role;
            }"""
            changed_block=block.replace(anchor,anchor+patch)
            sources["index.php"]=admin.encode()
            files["index.php"]=(admin[:start]+changed_block+admin[end:]).encode()
            subprocess.run(["php","-l"],input=files["index.php"],capture_output=True,check=True)
            fixture="""require 'lib/guest-catalog.php';
            function fail($m,$code){throw new DomainException($m,$code);}
            function applyChannel($c,$x,$newParent=0){"""+anchor+patch+"""return $c;}
            $agent=['sales_channel'=>'agent','rep_role'=>'agent'];
            $c=applyChannel(['id'=>7],$agent);
            if(!PartnerGuestCatalog::agent($c)||$c['id']!==7||applyChannel($c,[])!==$c)exit(1);
            if(PartnerGuestCatalog::agent(applyChannel($c,['sales_channel'=>'rep'])))exit(2);
            if(PartnerGuestCatalog::agent(applyChannel([],['visible_price_groups'=>['agent']])))exit(3);
            foreach([[[],$agent,1],[['is_marketer'=>true],$agent,0],[[],['sales_channel'=>'agent'],0]] as $args){
                try{applyChannel(...$args);exit(4);}catch(DomainException $e){}
            }"""
            subprocess.run(["php","-r",fixture],cwd=ROOT,check=True)

            if sys.argv[1]=="apply":
                written=[]
                try:
                    for name,data in files.items():
                        if client.read(name)!=sources[name]:
                            raise RuntimeError("Concurrent change")
                        client.publish(name,data)
                        written.append(name)
                        if client.read(name)!=data:
                            raise RuntimeError("Agent patch verification failed")
                except Exception:
                    for name in reversed(written):
                        client.publish(name,sources[name])
                    raise
            print("AGENT_CHECK verified",sys.argv[1])
            return
        if re.fullmatch(r"[a-f0-9]{40}",before) and "lib/warehouse-intake-report.php" in changed:
            if changed != {"scripts/release-portal-phase-one.py","lib/warehouse-intake-report.php","tests/warehouse-intake.php"}:
                raise RuntimeError("Unexpected receipt patch")
            path="lib/warehouse-intake-report.php"
            old=subprocess.check_output(["git","show",before+":"+path])
            with TemporaryDirectory() as temp:
                root=Path(temp)
                (root/"fixture-only").touch()
                (root/"storage").mkdir()
                for item in (path,"lib/warehouse-intake.php","tests/warehouse-intake.php"):
                    target=root/item
                    target.parent.mkdir(exist_ok=True)
                    target.write_bytes((ROOT/item).read_bytes())
                subprocess.run(["php","tests/warehouse-intake.php"],cwd=root,check=True)
            client=PhaseOneRelease(ftp,site)
            if client.read(path)!=old:
                raise RuntimeError("Receipt source changed")
            originals={path:old}
            updates={path:(ROOT/path).read_bytes()}
            writer="lib/warehouse-v53438.php"
            source=originals[writer]=client.read(writer)
            # Both manual and file imports build the same carton and serial records.
            value=b"'supplier'=>trim((string)($x['supplier']??'')),"
            anchors=[b"'color'=>$x['color']??'','capacity'=>$cap,",
                     b"'carton_id'=>$id,'carton_code'=>$code,'shelf_level'=>"]
            if source.count(b"$x=$_POST;$x['serials']=[];")!=1 or b"'/api/warehouse/import')$x=input();" not in source:
                raise RuntimeError("Unknown upload mapping")
            for anchor in anchors:
                if source.count(anchor)!=1 or value+anchor in source:
                    raise RuntimeError("Unexpected warehouse writer")
                source=source.replace(anchor,value+anchor)
            updates[writer]=source
            # Exercise the actual inserted PHP array expression with synthetic inputs.
            check=b"""$cap=3;$id=2;$code='C';
            foreach([json_decode('{"supplier":" Demo "}',true),['supplier'=>' Demo ','serials'=>[]]] as $x){
                $box=["""+value+anchors[0]+b"""];
                $serial=["""+value+anchors[1]+b"""1];
                if($box['supplier']!=='Demo'||$serial['supplier']!=='Demo'||$serial['carton_id']!==2||$box['capacity']!==3)exit(1);
            }"""
            subprocess.run(["php","-r",check.decode()],check=True)
            for name,data in updates.items():
                subprocess.run(["php","-l"],input=data,capture_output=True,check=True)
            if sys.argv[1]=="apply":
                written=[]
                try:
                    for name,data in updates.items():
                        if client.read(name)!=originals[name]:
                            raise RuntimeError("Source changed during release")
                        client.publish(name,data)
                        written.append(name)
                        if client.read(name)!=data:
                            raise RuntimeError("Receipt verification failed")
                except Exception:
                    for name in reversed(written):
                        client.publish(name,originals[name])
                    raise
            print("RECEIPT_FLAGS verified",sys.argv[1])
            return
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and "myghadir-feed/partner1002.php" in changed and "myghadir-feed/index.php" not in changed:
            if changed != {"myghadir-feed/partner1002.php","tests/myghadir-feed.php","scripts/check-feed-date.php.in","scripts/release-portal-phase-one.py"}:
                raise RuntimeError("Unexpected feed patch")
            import hashlib, base64, time
            from secrets import token_hex
            from urllib.request import Request
            subprocess.run(["php","tests/myghadir-feed.php"],cwd=ROOT,check=True)
            path="myghadir-feed/partner1002.php"
            nonce=token_hex(32)
            old=subprocess.check_output(["git","show",before+":"+path])
            code=(ROOT/"scripts/check-feed-date.php.in").read_text().replace("__EXPIRES__",str(int(time.time())+150)).replace("__NONCE__",nonce)
            code=code.replace("__OLD__",hashlib.sha256(old).hexdigest()).replace("__READER__",hashlib.sha256((ROOT/"myghadir-feed/read.php").read_bytes()).hexdigest())
            code=code.replace("__SOURCE__",base64.b64encode((ROOT/path).read_bytes()).decode()).replace("__APPLY__","true" if sys.argv[1]=="apply" else "false")
            subprocess.run(["php","-l"],input=code.encode(),check=True,capture_output=True)
            stage="gp-dated-"+uuid4().hex+".php"
            try:
                PhaseOneRelease(ftp,site).publish(stage,code.encode())
                request=Request(site+"/"+stage,data=b"check",headers={"X-Feed-Check":nonce})
                with urlopen(request,timeout=60) as res:
                    if res.read()!=b"CREATED_AT_OK":
                        raise RuntimeError("Creation field check failed")
            finally:
                ftp.delete("/"+stage)
            print("Verified live creation field and dated feed",sys.argv[1])
            return
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and "myghadir-feed/index.php" in changed:
            from urllib.error import HTTPError
            from urllib.request import Request
            import base64, time
            folder="myghadir-feed"
            required={folder+"/"+n for n in ["index.php",".htaccess","partner1002.php","read.php","install.php.in"]}
            if changed != required | {"scripts/release-portal-phase-one.py","tests/myghadir-feed.php"}:
                raise RuntimeError("Unexpected feed change")
            release=PhaseOneRelease(ftp,site)
            src=ROOT / folder
            modules={n:base64.b64encode((src/n).read_bytes()).decode() for n in ["partner1002.php","read.php"]}
            literal="["+",".join("'"+k+"'=>'"+v+"'" for k,v in modules.items())+"]"
            bootstrap=(src/"install.php.in").read_text().replace("__MODULES__",literal).replace("__EXPIRES__",str(int(time.time())+420)).encode()
            for code in [bootstrap]+[f.read_bytes() for f in src.glob("*.php")]:
                subprocess.run(["php","-l"],input=code,capture_output=True,check=True)
            subprocess.run(["php","tests/myghadir-feed.php"],cwd=ROOT,check=True)
            if sys.argv[1]=="apply":
                if any(n.strip("/")==folder for n in ftp.nlst("/")):
                    raise RuntimeError("Existing feed directory")
                stage="gp-feed-setup-"+os.environ["GITHUB_SHA"][:16]+".php"
                release.publish(stage,bootstrap)
                try:
                    for _ in range(90):
                        try:
                            with urlopen(site+"/"+stage,timeout=20) as res:
                                if res.read()==b"READY":
                                    break
                        except HTTPError as e:
                            if e.code!=404:
                                raise
                        time.sleep(3)
                    else:
                        raise RuntimeError("Private setup timed out")
                finally:
                    ftp.delete("/"+stage)
                ftp.mkd("/"+folder)
                for n in [".htaccess","index.php"]:
                    path=folder+"/"+n
                    release.publish(path,(src/n).read_bytes())
                    if release.read(path)!=(src/n).read_bytes():
                        raise RuntimeError("Feed mismatch")
                for suffix,method,expected in [("/","GET",401),("/index.php","GET",401),("/","POST",405)]:
                    try:
                        with urlopen(Request(site+"/"+folder+suffix,method=method),timeout=15):
                            raise RuntimeError("Expected restricted endpoint")
                    except HTTPError as e:
                        if e.code!=expected:
                            raise
                print("Verified private setup and read-only feed")
            return
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and "scripts/inventory-1002.php" in changed:
            if changed - {"scripts/inventory-1002.php","tests/inventory-1002.php","scripts/release-portal-phase-one.py"}:
                raise RuntimeError("Unexpected inventory connector release")
            from urllib.error import HTTPError
            from urllib.request import Request
            target="inventory-1002.php"
            source=(ROOT / "scripts" / target).read_bytes()
            subprocess.run(["php","-l"],input=source,check=True,capture_output=True)
            subprocess.run(["php",str(ROOT / "tests" / target)],check=True)
            release=PhaseOneRelease(ftp,site)
            try:
                current=release.read(target)
            except error_perm as exc:
                if not str(exc).startswith("550"):
                    raise
                current=None
            if current is not None and current!=source:
                previous=subprocess.run(["git","show",before+":scripts/"+target],capture_output=True)
                if previous.returncode or previous.stdout!=current:
                    raise RuntimeError("Existing connector differs from approved source")
            if sys.argv[1]=="apply":
                release.publish(target,source)
                try:
                    if release.read(target)!=source:
                        raise RuntimeError("Connector verification failed")
                    for method,expected in [("HEAD",401),("POST",405)]:
                        try:
                            with urlopen(Request(site+"/"+target,method=method),timeout=15):
                                raise RuntimeError("Unexpected access")
                        except HTTPError as exc:
                            if exc.code!=expected:
                                raise
                except Exception:
                    if release.read(target)==source:
                        if current is None:
                            ftp.delete("/"+target)
                        else:
                            release.publish(target,current)
                    raise
                print("Verified active-only inventory connector access controls")
            return
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and "scripts/my-payment.php" in changed:
            names = ["lib/my-pay-client.php","lib/my-pay.php","scripts/my-payment.php"]
            if changed != set(names + ["scripts/release-portal-phase-one.py","tests/my-pay.php"]):
                raise RuntimeError("Unexpected payment files")
            from urllib.error import HTTPError
            release = PhaseOneRelease(ftp, site)
            data = {}
            for name in names:
                target = name.replace("scripts/","")
                data[target] = (ROOT / name).read_bytes()
                subprocess.run(["php","-l"],input=data[target],check=True,capture_output=True)
                try:
                    current=release.read(target)
                except error_perm as exc:
                    if not str(exc).startswith("550"):
                        raise
                else:
                    if current!=data[target]:
                        raise RuntimeError("Payment path already used")
            subprocess.run(["php",str(ROOT / "tests/my-pay.php")],check=True)
            if sys.argv[1]=="apply":
                for target,source in data.items():
                    release.publish(target,source)
                    if release.read(target)!=source:
                        raise RuntimeError("Payment publish check failed")
                try:
                    with urlopen(site+"/my-payment.php",timeout=15):
                        raise RuntimeError("Authentication missing")
                except HTTPError as exc:
                    if exc.code!=401:
                        raise
                print("Verified isolated payment endpoint and authentication")
            return
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and "scripts/exit-history.cjs" in changed:
            if changed != {"tests/exit-aggregate.php", "scripts/exit-aggregate.php", "scripts/exit-history.cjs", "tests/exit-history.cjs", "scripts/release-portal-phase-one.py"}:
                raise RuntimeError("Unexpected audit files")
            from urllib.request import Request
            from secrets import token_hex
            import time
            with TemporaryDirectory() as work:
                fixture = Path(work) / "exit-check.php"
                subprocess.run(["node", "tests/exit-aggregate.cjs", str(fixture)], cwd=ROOT, check=True)
                test = Path(work) / "test.php"
                test.write_bytes((ROOT / "tests/exit-aggregate.php").read_bytes())
                subprocess.run(["php", str(test)], check=True)
                prefix = (ROOT / "scripts/diagnose-warehouse-readonly.php").read_text().split("    $summary=[];")[0]
                prefix = prefix.replace("    $row=$pdo", "    $pdo->exec('START TRANSACTION READ ONLY');\n    $row=$pdo")
                token = token_hex(32)
                prefix = prefix.replace("__TOKEN__", token).replace("try {", "if(time() > " + str(int(time.time())+240) + ")exit;\ntry {")
                code = prefix + """
    unset($row);
    foreach(['inventory'=>'ghadir_inventory_serials','warehouse_movements'=>'ghadir_warehouse_movements'] as $key=>$table){
        if(!empty($s[$key]))continue;
        $check=$pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name='record_json'");
        $check->execute([$table]);
        if(!$check->fetchColumn())continue;
        $stmt=$pdo->query('SELECT record_json FROM '.$table);
        while(($raw=$stmt->fetchColumn())!==false){
            $entry=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            $s[$key][]=$key==='inventory'?array_intersect_key($entry,array_flip(['product','warehouse_exited_at'])):$entry;
        }
        $stmt->closeCursor();
    }
    $tables=$pdo->query("SELECT table_name,column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name REGEXP '^ghadir_[a-z0-9_]*(movement|ledger|warehouse|inventory)[a-z0-9_]*$'")->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_COLUMN);
    foreach($tables as $table=>$cols){
        if(!preg_match('/^[a-z0-9_]+$/D',$table)||!preg_match('/movement|ledger/',$table)||!empty($s['warehouse_movements']))continue;
        if(in_array('record_json',$cols,true)){
            foreach($pdo->query('SELECT record_json FROM '.$table) as $record){
                $m=json_decode($record[0],true);
                if(isset($m['product'],$m['type'],$m['created_at']))$s['warehouse_movements'][]=$m;
            }
        }elseif(!array_diff(['created_at','type','product','qty'],$cols)){
            $fields=array_intersect(['created_at','type','product','qty','order_id','from_warehouse_id','to_warehouse_id','serials_json'],$cols);
            foreach($pdo->query('SELECT '.implode(',',$fields).' FROM '.$table) as $m){
                $m['serials']=json_decode($m['serials_json']??'[]',true)?:[];
                $s['warehouse_movements'][]=$m;
            }
        }
    }
    $pdo->exec('ROLLBACK');
    $result=exit_aggregate($s);
    $result['sources']=array_keys($tables);
    foreach($tables as $table=>$cols)if(preg_match('/movement|ledger/',$table))$result['columns'][$table]=$cols;
    echo json_encode($result,JSON_THROW_ON_ERROR);
} catch(Throwable $e){http_response_code(500);exit;}
""" + fixture.read_text()[5:]
                subprocess.run(["php","-l"], input=code.encode(), check=True, capture_output=True)
                name = "/__gp_exit_" + uuid4().hex + ".php"
                try:
                    ftp.storbinary("STOR " + name, io.BytesIO(code.encode()))
                    req = Request(site+name,data=b"inspect=1", headers={"X-GP-Reconcile-Token":token})
                    with urlopen(req,timeout=80) as response:
                        summary=json.load(response)
                finally:
                    ftp.delete(name)
                pub = Path(work) / "report.pem"
                pub.write_text("""-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAvsRzafafMP4IYnEOp543
nEk2YhodLfPHNUi0jJfKAnEp9BSxQWQtRGZF0IuJ0A46G1l50xtiGD+8MfcwcbrN
AFhsvmsvOMPPQOwlf/I+Rqqpy2Uqra/nctCLumtyhSW0CMy+Nn7CmadGweUC6CQ5
Em/YrrBOzaJFD3Esg9QHBGX9dAvICcDBUnqnngcIdM3+Rux07Zocp7dhAubAQQHC
MTV4nosjzjfBRLifV0OOjR7s5XedLS++iEk9eAB89FTlftVDwR9oXSLxc4qWO0LL
c95LjkoBep3wbozDZXg8LdSh0z1m4ggQT6VdyLCQKSvkZ9fua2+gAdUp5DE5Uj4z
YAKfiPBmX8txadVqzQkxBex7K3NL82KawPSEzSx0Zj58qA1uaQACA9kx8qTfCcUR
oFFc/YLltV1bevwt2jukkFABmbenxiSitSvu9Qt6024KxS0thSMRCpiSwz8yWz9h
YoEdK3ek/UX4E8lFl2yg4JK/l+bcHpCKbPYM2TGpnOZ5AgMBAAE=
-----END PUBLIC KEY-----
""")
                import base64
                data=json.dumps(summary,separators=(",",":")).encode()
                for offset in range(0,len(data),300):
                    encrypted=subprocess.check_output(["openssl","pkeyutl","-encrypt","-pubin","-inkey",str(pub),"-pkeyopt","rsa_padding_mode:oaep","-pkeyopt","rsa_oaep_md:sha256"],input=data[offset:offset+300])
                    print("EXIT_TOTALS_"+base64.b64encode(encrypted).decode())
                print("Exit audit complete and temporary endpoint removed")
                if not summary.get("movement_count") or not summary.get("totals",{}).get("sale") or summary.get("missing") or summary.get("excess") or summary.get("serial_mismatches"):
                    raise RuntimeError("Dated exits do not reconcile")
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and "scripts/exit-history.cjs" in changed and changed <= {
            "tests/exit-aggregate.php", "scripts/exit-aggregate.php", "scripts/exit-history.cjs", "tests/exit-history.cjs", "scripts/release-portal-phase-one.py",
        }:
            subprocess.run(["node", "tests/exit-history.cjs"], cwd=ROOT, check=True)
            release = PhaseOneRelease(ftp, site)
            names = ["index.php", "app.html"]
            with TemporaryDirectory() as work:
                files = {name: Path(work) / name for name in names}
                old = {name: release.read(name) for name in names}
                for name in names:
                    files[name].write_bytes(old[name])
                subprocess.run(["node", str(ROOT / "scripts/exit-history.cjs"), str(files["app.html"]), str(files["index.php"])], check=True)
                for name in names:
                    if b"warehouse_exit_batches" not in files[name].read_bytes():
                        raise RuntimeError("Missing warehouse batch support")
                subprocess.run(["php", "-l", str(files["index.php"])], capture_output=True, check=True)
                if sys.argv[1] == "apply":
                    new = {name: files[name].read_bytes() for name in names}
                    if any(release.read(name) != old[name] for name in names):
                        raise RuntimeError("Report source changed")
                    try:
                        for name in names:
                            release.publish(name, new[name])
                            if release.read(name) != new[name]:
                                raise RuntimeError("Report verification failed")
                    except Exception:
                        for name in reversed(names):
                            if release.read(name) == new[name]:
                                release.publish(name, old[name])
                        raise
                    print("Verified warehouse exit report and export")
            return
        settings = ["assets/partner-settings.json", "assets/partner-settings.css",
                    "assets/partner-settings.js", "lib/partner-settings.php"]
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and settings[0] in changed:
            if changed != set(settings + ["tests/partner-settings.php", "scripts/release-portal-phase-one.py"]):
                raise RuntimeError("Unexpected settings release")
            data = {key: (ROOT / key).read_bytes() for key in settings}
            subprocess.run(["node", "--check", str(ROOT / settings[2])], check=True)
            with TemporaryDirectory() as work:
                tmp = Path(work)
                (tmp / "fixture-only").touch()
                (tmp / "storage").mkdir()
                for key in settings + ["tests/partner-settings.php"]:
                    (tmp / key).parent.mkdir(exist_ok=True)
                    (tmp / key).write_bytes((ROOT / key).read_bytes())
                subprocess.run(["php", str(tmp / "tests/partner-settings.php")], check=True)
            release = PhaseOneRelease(ftp, site)
            route = "lib/order-intake-route.php"
            original = {key: release.read(key) for key in [route, "app.html"]}
            marker = b"declare(strict_types=1);"
            anchor = b'<script defer src="/assets/app-errors.js?v=1"></script>'
            if original[route].count(marker) != 1 or original["app.html"].count(anchor) != 1:
                raise RuntimeError("Settings anchors changed")
            data[route] = original[route].replace(marker, marker + b"\nrequire_once __DIR__.'/partner-settings.php';")
            data["app.html"] = original["app.html"].replace(anchor, anchor +
                b'\n<link rel="stylesheet" href="/assets/partner-settings.css?v=1">\n<script defer src="/assets/partner-settings.js?v=1"></script>')
            subprocess.run(["php", "-l"], input=data[route], capture_output=True, check=True)
            for key in settings:
                try:
                    existing = release.read(key)
                except error_perm as exc:
                    if not str(exc).startswith("550"):
                        raise
                else:
                    if existing != data[key]:
                        raise RuntimeError("Settings asset already exists: " + key)
            if sys.argv[1] == "apply":
                try:
                    for key, content in data.items():
                        if key in original and release.read(key) != original[key]:
                            raise RuntimeError("Live source changed")
                        release.publish(key, content)
                        if release.read(key) != content:
                            raise RuntimeError("Settings publish verification failed")
                except Exception:
                    for key in reversed(original):
                        if release.read(key) == data[key]:
                            release.publish(key, original[key])
                    raise
                print("Verified partner settings installation")
            return
        membership = "lib/portal-membership-route.php"
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and membership in changed:
            if changed - {membership, "tests/membership-unique.php", "scripts/release-portal-phase-one.py"}:
                raise RuntimeError("Unexpected files in membership release")
            subprocess.run(["php", str(ROOT / "tests/membership-unique.php")], check=True)
            release = PhaseOneRelease(ftp, site)
            target = "partners/" + membership
            original = release.read(target)
            candidate = original.replace(b"\r\n", b"\n")
            source = (ROOT / membership).read_bytes().replace(b"\r\n", b"\n")
            marker = b"out(['ok' => true, 'status' => 'pending'], 201);"
            start = b"// Notify only after"
            if candidate.count(marker) != 1 or start in candidate or b"return 'created';" not in candidate:
                raise RuntimeError("Unexpected membership source")
            candidate = candidate.replace(marker, source[source.index(start):source.index(marker)] + marker)
            subprocess.run(["php", "-l"], input=candidate, check=True, capture_output=True)
            if sys.argv[1] == "apply":
                if release.read(target) != original:
                    raise RuntimeError("Registration source changed")
                release.publish(target, candidate)
                if release.read(target) != candidate:
                    raise RuntimeError("Registration update verification failed")
                print("Verified new membership admin alert")
            return
        guest = "lib/guest-catalog.php"
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and guest in changed and changed <= {
            guest, "scripts/guest-stage.py", "tests/guest-catalog.php", "scripts/release-portal-phase-one.py",
        }:
            subprocess.run(["php", str(ROOT / "tests/guest-catalog.php")], check=True)
            release = PhaseOneRelease(ftp, site)
            target = "partners/index.php"
            original = release.read(target)
            updated = import_module("guest-stage").stage_guest(original)
            data = (ROOT / guest).read_bytes()
            for code in (updated, data):
                subprocess.run(["php", "-l"], input=code, capture_output=True, check=True)
            if sys.argv[1] == "apply":
                release.publish(guest, data)
                if release.read(guest) != data or release.read(target) != original:
                    raise RuntimeError("Guest staging mismatch")
                release.publish(target, updated)
                if release.read(target) != updated:
                    raise RuntimeError("Guest deployment mismatch")
                print("Verified public prices and agent restriction")
            return
        customer_asset = "assets/customer-edit-fields-v1.js"
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and customer_asset in changed and changed <= {
            customer_asset, "scripts/release-portal-phase-one.py", "scripts/stage-customer-purchase-report.py",
        }:
            release = PhaseOneRelease(ftp, site)
            original = release.read("app.html")
            data = (ROOT / customer_asset).read_bytes()
            subprocess.run(["node", "--check", str(ROOT / customer_asset)], check=True)
            end = b"</body></html>"
            if not original.rstrip().endswith(end) or not all(
                token in original for token in (b'function openCustomerEdit(id)', b'id="ecn"', b'id="modalbody"', b'saveCustomer(')
            ):
                raise RuntimeError("Unexpected customer editor")
            link = b'<script defer src="/assets/customer-edit-fields-v1.js"></script>'
            old_link = link
            link = old_link.replace(b'.js"', b'.js?v=2"')
            if original.count(old_link) + original.count(link) != 1:
                raise RuntimeError("Unexpected customer field script count")
            updated = original.replace(old_link, link)
            if sys.argv[1] == "apply":
                release.publish(customer_asset, data)
                if release.read(customer_asset) != data or release.read("app.html") != original:
                    raise RuntimeError("Customer edit staging mismatch")
                release.publish("app.html", updated)
                if release.read("app.html") != updated:
                    raise RuntimeError("Customer edit deployment mismatch")
                print("Verified customer editor release")
            return
        popup_assets = ("assets/create-popups-v1.css", "assets/create-popups-v1.js")
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and set(popup_assets) <= changed <= {
            *popup_assets, "scripts/release-portal-phase-one.py", "scripts/stage-customer-purchase-report.py",
        }:
            release = PhaseOneRelease(ftp, site)
            original = release.read("app.html")
            files = {path: (ROOT / path).read_bytes() for path in popup_assets}
            subprocess.run(["node", "--check", str(ROOT / popup_assets[1])], check=True)
            if not original.rstrip().endswith(b"</body></html>") or b'createOrderBtn' not in original:
                raise RuntimeError("Unexpected automation page")
            links = (b'<link rel="stylesheet" href="/assets/create-popups-v1.css">'
                     b'<script defer src="/assets/create-popups-v1.js"></script>')
            if b"create-popups-v1" in original and original.count(links) != 1:
                raise RuntimeError("Unexpected popup installation")
            updated = original if links in original else (links + b"</body></html>").join(original.rsplit(b"</body></html>", 1))
            if sys.argv[1] == "apply":
                for path, data in files.items():
                    release.publish(path, data)
                    if release.read(path) != data:
                        raise RuntimeError("Popup asset mismatch")
                if release.read("app.html") != original:
                    raise RuntimeError("Automation changed during staging")
                release.publish("app.html", updated)
                if release.read("app.html") != updated:
                    raise RuntimeError("Popup page mismatch")
                print("Verified creation popups on automation page")
            return
        if before and re.fullmatch(r"[a-f0-9]{40}", before) and "lib/membership-approval.php" in changed and changed <= {
            "lib/membership-approval.php", "tests/membership-approval.php",
            "scripts/stage-customer-purchase-report.py", "scripts/release-portal-phase-one.py",
        }:
            release = PhaseOneRelease(ftp, site)
            original = release.read("index.php")
            prefix = b"if($p==='/api/registration-requests/review'&&$m==='POST'){auth(['admin']);$x=input();"
            old = prefix + b"out(db(true,function("
            new = prefix + b"require_once __DIR__.'/lib/membership-approval.php';out(gp_review_membership($x,function("
            if original.count(old) + original.count(new) != 1:
                raise RuntimeError("Review route differs from expected version")
            updated = original.replace(old, new)
            module = "lib/membership-approval.php"
            data = (ROOT / module).read_bytes()
            for code in (updated, data):
                subprocess.run(["php", "-l"], input=code, check=True, capture_output=True)
            subprocess.run(["php", str(ROOT / "tests/membership-approval.php")], check=True)
            if sys.argv[1] == "apply":
                release.publish(module, data)
                if release.read(module) != data or release.read("index.php") != original:
                    raise RuntimeError("Membership staging mismatch")
                release.publish("index.php", updated)
                if release.read("index.php") != updated:
                    raise RuntimeError("Membership release mismatch")
                print("Verified membership approval release")
            return
        PhaseOneRelease(ftp, site).run(sys.argv[1] == "apply")


if __name__ == "__main__":
    main()
