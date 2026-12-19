<?php
if (!is_file(dirname(__DIR__).'/fixture-only')) exit(1);
class Done extends Exception {}
function auth($roles){global $role; if(!in_array($role,$roles,true))fail('',403); return ['id'=>33,'customer_id'=>14];}
function fail($msg,$status){throw new Done('', $status);}
function input(){global $data;return $data;}
function out($value){global $result;$result=$value;throw new Done('',200);}
function checkRequest($m,$expected){
    $p='/api/native/app-errors';
    try { require dirname(__DIR__).'/lib/app-errors.php'; }
    catch(Done $e){if($e->getCode()===$expected)return;throw $e;}
    throw new Exception('Missing response');
}
$_SERVER['CONTENT_TYPE']='application/json';
$role='customer';
checkRequest('GET',403);
$data=['user'=>99,'events'=>[['time'=>time()*1000,'code'=>'timeout','version'=>'5.4.3.9-r5.57','screen'=>'orders','action'=>'submit','kind'=>'IOException','site'=>'Api:23','password'=>'secret']]];
$data['events'][0]['action']='bad?token';
checkRequest('POST',422);
$data['events'][0]['action']='submit';
checkRequest('POST',200);
checkRequest('POST',429);
$role='admin';
checkRequest('GET',200);
$row=$result['reports'][0];
if($row['user']!==33 || $row['customer']!==14 || strpos(json_encode($result),'secret')!==false)exit(1);
