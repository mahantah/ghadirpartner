<?php
declare(strict_types=1);
// Loopback-only test harness. No production sessions, data or credentials are loaded.
if(($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1') {http_response_code(403);exit;}
$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$m=$_SERVER['REQUEST_METHOD'];
if($p==='/healthz') {echo 'fixture';return;}
if(strpos($p,'/assets/native-banners/')===0)return false;
function out($payload):void {header('Content-Type: application/json');echo json_encode($payload);exit;}
function fail(string $message,int $status):void {http_response_code($status);out(['message'=>$message]);}
function auth(array $roles=[]):array {
    $role=$_COOKIE['fixture_role']??'';
    if($role==='')fail('fixture unauthenticated',401);
    if($roles && !in_array($role,$roles,true))fail('fixture forbidden',403);
    return ['username'=>'fixture'];
}
function db(bool $write,callable $callback) {$state=[];return $callback($state);}
function input():array {return [];}
require __DIR__.'/../lib/native-banners-route.php';
