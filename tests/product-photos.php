<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !is_file(__DIR__.'/../fixture-only')) exit(1);
function auth($roles = []) {
    global $m;
    if ($m === 'POST' && $roles !== ['admin']) throw new Exception('Missing admin check');
}
function fail($message,$code) {throw new DomainException($message,$code);}
function input() {return $GLOBALS['payload'];}
function out($value) {$GLOBALS['answer']=$value;throw new LogicException('done');}
function invokePhoto($m,$url='') {
    $p='/api/native/product-photos';
    $GLOBALS['m']=$m;
    $GLOBALS['payload']=['name'=>'T3','image_url'=>$url];
    try {require __DIR__.'/../lib/product-photos.php';}
    catch (DomainException $e) {throw $e;}
    catch (LogicException $e) {return $GLOBALS['answer'];}
    throw new Exception('No response');
}
$_SERVER['HTTP_ORIGIN']='https://ghadirpartner.ir';
$_SERVER['CONTENT_TYPE']='application/json';
$url='/assets/native-banners/'.str_repeat('a',64).'.png';
invokePhoto('POST',$url);
if (invokePhoto('GET')['photos']->T3 !== $url) throw new Exception('Save failed');
try {invokePhoto('POST','/external.png');throw new Exception('Invalid URL accepted');}
catch (DomainException $e) {if ($e->getCode()!==422) throw $e;}
invokePhoto('POST','');
if ((array)invokePhoto('GET')['photos'] !== []) throw new Exception('Reset failed');
