<?php
function clean_mobile($v){return $v;}
function now(){return 'today';}
function mobile_identity_in_use($s,$m){return !empty($s['taken']);}
function db($write,$fn){global $state;return $fn($state);}
function fail($msg,$status){throw new RuntimeException($msg,$status);}
function out($body,$status=200){throw new RuntimeException('ok',$status);}
function scenario($data,$expected,$otp=true){
    global $state;
    $state=$data+['next_registration'=>1];
    $before=$state;
    $membership=new class {function verify($s,$m,$code,$time){return $code==='123456';}};
    $mobile='09000000001';$code=$otp?'123456':'000000';$name='test';$password='test-only';$nationalId='0123456789';$details=[];
    $src=file_get_contents(__DIR__.'/../lib/portal-membership-route.php');
    try {eval(substr($src,strpos($src,'$status = db(')));}catch(RuntimeException $e){
        if($e->getCode()===$expected && ($expected===201 ? count($state['registration_requests'])===count($before['registration_requests']??[])+1 : $state===$before)) return;
    }
    throw new Exception('unexpected membership result');
}
scenario([],201);
scenario(['taken'=>true],409);
scenario(['taken'=>true],422,false);
scenario(['customers'=>[['national_id'=>'۰۱۲-۳۴۵۶۷۸۹']]],409);
scenario(['customers'=>[['mobile'=>'۰۹۰۰۰۰۰۰۰۰۱']]],409);
scenario(['registration_requests'=>[['mobile'=>'09000000001']]],409);
scenario(['registration_requests'=>[['national_id'=>'٠١٢٣٤٥٦٧٨٩']]],409);
scenario(['registration_requests'=>[['national_id'=>'0123456789','status'=>'approved']]],409);
scenario(['registration_requests'=>[['national_id'=>'0123456789','status'=>'rejected']]],201);
echo '9 registration scenarios passed';
