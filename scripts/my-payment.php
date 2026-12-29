<?php
declare(strict_types=1);
ini_set('display_errors','0');
umask(0077);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; form-action https://ikc.shaparak.ir; frame-ancestors 'none'");
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__.'/lib/my-pay.php';
try {
    $method=$_SERVER['REQUEST_METHOD'];
    $form=array_change_key_case($_POST);
    if($method==='GET'&&isset($_GET['pay'])){
        $action='pay';$in=['id'=>$_GET['pay']];
    }elseif($method==='POST'&&isset($form['requestid'])){
        $action='callback';$in=['id'=>$form['requestid'],'token'=>$form['tokenidentity']??$form['token']??''];
    }else{
        if(!hash_equals(MY_PAY_DIGEST,hash('sha256',$_SERVER['HTTP_X_MY_PAY_KEY']??'')))throw new DomainException('unauthorized',401);
        if($method!=='POST')throw new DomainException('method',405);
        $in=json_decode(file_get_contents('php://input',false,null,0,2049),true,5);
        $action=$in['action']??'';
        if(!in_array($action,['create','status','health'],true))throw new DomainException('invalid_action',422);
    }
    require_once __DIR__.'/lib/my-pay-client.php';
    $bank=MyPayClient::configured(__DIR__.'/config/irankish-wallet.yaml');
    if(!$bank)throw new RuntimeException();
    $dir=dirname(__DIR__).'/my-pay-data';
    if(!is_dir($dir)&&!mkdir($dir,0700)&&!is_dir($dir))throw new RuntimeException();
    if(is_link($dir)||!is_writable($dir)||(fileperms($dir)&0077))throw new RuntimeException();
    if($action==='health'){echo '{"ready":true}';exit;}
    $result=myPayRun($bank,$dir,$action,$in);
    if(in_array($action,['pay','callback'],true)){
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>پرداخت مای قدیر</title><h2>پرداخت مای قدیر</h2>';
        if(isset($result['token'])){
            echo '<form method="post" action="'.htmlspecialchars($bank->paymentUrl(),ENT_QUOTES).'"><input type="hidden" name="tokenIdentity" value="'.htmlspecialchars($result['token'],ENT_QUOTES).'"><button>ادامه و پرداخت در ایران‌کیش</button></form>';
        }else echo $result['status']==='paid'?'پرداخت تأیید شد. کد پیگیری '.htmlspecialchars($result['reference'],ENT_QUOTES):'پرداخت تأیید نشده است. وضعیت را در مای قدیر بررسی کنید.';
    }else echo json_encode($result,JSON_THROW_ON_ERROR);
}catch(DomainException $e){
    http_response_code(in_array($e->getCode(),[401,403,404,405,409,422],true)?$e->getCode():422);
    echo json_encode(['error'=>$e->getMessage()]);
}catch(Throwable $e){http_response_code(503);echo '{"error":"service_unavailable"}';}
