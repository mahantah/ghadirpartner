<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/native-session.php';
function verifyNative($ok){if(!$ok)throw new RuntimeException('Native session test failed');}
$user=['id'=>2,'active'=>true,'customer_id'=>7,'roles'=>['customer'],'password_hash'=>'fixture'];
verifyNative(PartnerNativeSession::eligible($user));
foreach([['roles'=>['admin']],['roles'=>['customer','sales']],['customer_id'=>0],['active'=>false]] as $change){
    verifyNative(!PartnerNativeSession::eligible($change+$user));
}
verifyNative(PartnerNativeSession::binding($user)!==PartnerNativeSession::binding(['password_hash'=>'changed']+$user));
$dir=sys_get_temp_dir().'/native-'.bin2hex(random_bytes(8));
$_SERVER['HTTPS']='on';
$_SERVER['HTTP_USER_AGENT']='GhadirPartnerNative/fixture Android';
session_start();
$_SESSION['uid']=2;
$old=session_id();
PartnerNativeSession::persist($user,$dir);
$id=session_id();
verifyNative($id!==$old && PartnerNativeSession::valid($user));
$_SESSION['last_seen']=time()-31536000;
session_write_close();
$_COOKIE[session_name()]=$id;
verifyNative(PartnerNativeSession::prepare($dir));
session_start();
verifyNative($_SESSION['uid']===2 && PartnerNativeSession::valid($user));
verifyNative(!PartnerNativeSession::valid(null));
verifyNative(!PartnerNativeSession::valid(['roles'=>['admin']]+$user));
verifyNative(!PartnerNativeSession::valid(['password_hash'=>'changed']+$user));
verifyNative(!PartnerNativeSession::valid(['active'=>false]+$user));
verifyNative(!PartnerNativeSession::valid(['customer_id'=>9]+$user));
$_SERVER['HTTP_USER_AGENT']='Browser';
verifyNative(!PartnerNativeSession::prepare($dir));
$_SERVER['HTTP_USER_AGENT']='GhadirPartnerNative/test Android';
session_destroy();
clearstatcache();
verifyNative(!PartnerNativeSession::prepare($dir));
rmdir($dir);
