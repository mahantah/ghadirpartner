<?php
require __DIR__.'/../lib/membership-approval.php';
$cfg = ['homa_api_token'=>'test'];
$calls = 0;
function idx($rows,$id){return 0;}
function clean_mobile($n){return $n;}
function db($write,$fn){
    global $state,$commit,$rollback;
    $commit=false;
    $copy=$state;
    $out=$fn($copy);
    if ($rollback) throw new Exception('rollback');
    $state=$copy;
    $commit=true;
    return $out;
}
function homa_token_send($url,$token,$number,$body,$sender){
    global $calls,$commit,$bad;
    ++$calls;
    $bad=!$commit || $number!=='09000000000' || false === strpos($body,'تأیید شد');
    return ['meta'=>['ok'=>$calls===1]];
}
foreach ([
    ['pending','approved',true,false,1],
    ['approved','approved',true,false,1],
    ['pending','rejected',true,false,1],
    ['pending','approved',false,false,1],
    ['pending','approved',true,true,1],
    ['pending','approved',true,false,2],
] as [$from,$to,$verified,$rollback,$expected]){
    $state=['registration_requests'=>[['id'=>1,'mobile_verified_at'=>$verified,'mobile'=>'09000000000','status'=>$from]]];
    try {
        $r=gp_review_membership(['id'=>1,'mobile'=>'09111111111'],function(&$s)use($to){
            $s['registration_requests'][0]['status']=$to;
            $s['registration_requests'][0]['customer_id']=8;
            return ['ok'=>true];
        });
        if ($rollback || $r!==['ok'=>true]) throw new Error('response');
    } catch (Exception $e) {
        if (!$rollback || $e->getMessage()!=='rollback') throw $e;
    }
    if ($calls!==$expected || $bad) throw new Error('sms');
}
echo '6 checks passed';
