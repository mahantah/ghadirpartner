<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex');
function deny(int $code):void{http_response_code($code);echo '{"available":false}';exit;}
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'||($_SERVER['HTTP_HOST']??'')!=='ghadirpartner.ir')deny(403);
if($_SERVER['REQUEST_METHOD']!=='GET'||($_SERVER['QUERY_STRING']??'')!==''||!empty($_SERVER['CONTENT_LENGTH']))deny(405);
$auth=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if(!preg_match('/^Bearer ([a-f0-9]{64})$/D',$auth,$m))deny(401);
$root=dirname(__DIR__,2).'/gp1002-private/';
try{
 if(is_link($root)||!is_file($root.'feed.php')||is_link($root.'feed.php')||(fileperms($root.'feed.php')&0077))deny(503);
 define('GP_FEED',true);
 $settings=require $root.'feed.php';
 if(!hash_equals($settings['digest'],hash('sha256',$m[1])))deny(401);
 require $root.'read.php';
 $payload=readPartner1002($settings);
 $payload->complete=true;
 $payload->generated=time();
 echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}catch(Throwable $e){error_log('GP1002 '.get_class($e).' line '.$e->getLine());deny(503);}
