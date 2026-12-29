<?php
declare(strict_types=1);
if(!defined('GP_FEED'))exit;
require_once __DIR__.'/partner1002.php';
function readPartner1002(array $settings):object{
    $cfg=require $settings['source'];
    $m=$cfg['mysql'];
    $db=new PDO('mysql:host='.($m['host']??'localhost').';port='.($m['port']??3306).';dbname='.$m['database'].';charset=utf8mb4',$m['username'],$m['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    unset($cfg,$m);
    $db->exec('START TRANSACTION READ ONLY');
    try {
        $state=[];
        foreach(['customers','products','orders'] as $name){

            $q=$db->query("SELECT JSON_EXTRACT(state_json, '$.".$name."') FROM ghadir_state WHERE id=1");
            $rows=json_decode((string)$q->fetchColumn(),true,512,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
            $q->closeCursor();
            if(!is_array($rows))throw new RuntimeException();
            if($name==='customers'){
                $rows=array_map(static fn($c)=>array_intersect_key($c,array_flip(['id','code','deleted','active'])),$rows);
                $owner=gp1002_project(['customers'=>$rows,'products'=>[],'orders'=>[]])['customer']['id'];
            }
            if($name==='orders')$rows=array_filter($rows,static fn($o)=>in_array($o['customer_id']??null,[$owner,(int)$owner],true));
            $state[$name]=$rows;
        }
    }finally{$db->exec('ROLLBACK');}
    return (object)gp1002_project($state);
}
