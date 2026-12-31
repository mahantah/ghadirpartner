<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/browser-session.php';
function checkWeb($ok){if(!$ok)throw new RuntimeException('Browser session check failed');}
$_SERVER['HTTPS']='on';
$_SERVER['HTTP_USER_AGENT']='Browser';
$user=['id'=>8,'active'=>true,'roles'=>['sales'],'password_hash'=>'fixture'];
session_name('test'.bin2hex(random_bytes(8)));
session_start();
$_SESSION['uid']=8;
$_SERVER['REQUEST_URI']='/api/bootstrap';
$old=session_id();
$_SERVER['HTTP_USER_AGENT']='GhadirPartnerNative/test Android';
PartnerBrowserSession::renew($user);
checkWeb(session_id()===$old && !isset($_SESSION['gp_browser']));
$_SERVER['HTTP_USER_AGENT']='Browser';
PartnerBrowserSession::renew($user);
$id=session_id();
$path=session_save_path();
checkWeb($old!==$id && PartnerBrowserSession::valid($user));
$_SESSION['gp_browser_seen']=time()-90*86400;
session_write_close();
$_COOKIE[session_name()]=$id;
session_save_path(sys_get_temp_dir());
PartnerBrowserSession::prepare();
checkWeb(session_save_path()===$path);
session_start();
checkWeb($_SESSION['uid']===8 && PartnerBrowserSession::valid($user));
foreach([['active'=>false],['id'=>9],['password_hash'=>'other'],['roles'=>['admin']]] as $change){
    checkWeb(!PartnerBrowserSession::valid($change+$user));
}
checkWeb(!PartnerBrowserSession::valid(null));
PartnerBrowserSession::renew($user);
checkWeb($_SESSION['gp_browser_seen']>=time()-5);
session_destroy();
clearstatcache();
checkWeb(!is_file($path.'/sess_'.$id));
rmdir($path);
