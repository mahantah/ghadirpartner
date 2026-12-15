<?php
declare(strict_types=1);
/** Revision-bound normalized warehouse retirement with full row comparison. */
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !hash_equals('__TOKEN__',hash('sha256',(string)($_SERVER['HTTP_X_GP_RECONCILE_TOKEN']??'')))) {http_response_code(403);exit('{"ok":false}');}
$stage="connect";
try {
    ini_set('memory_limit','512M');
    $cfg=require __DIR__.'/config.php';$m=$cfg['mysql'];
    $pdo=new PDO('mysql:host='.($m['host']??'localhost').';port='.($m['port']??3306).';dbname='.$m['database'].';charset=utf8mb4',$m['username'],$m['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $out=[];
    $stage='preflight';
    $pdo->beginTransaction();
    $r=$pdo->query('SELECT state_json,revision,checksum FROM ghadir_state WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    if((int)$r['revision']!==15553 || hash('sha256',$r['state_json'])!==$r['checksum']) throw new RuntimeException();
    $s=json_decode($r['state_json'],true,512,JSON_THROW_ON_ERROR);
    if(isset($s['inventory']) || isset($s['cartons']) || count($s['orders'])!==408 || count($s['warehouses'])!==2) throw new RuntimeException();
    $out['orders']=count($s['orders']);
    $stage='lock';
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    foreach(['inventory'=>'serials','cartons'=>'cartons'] as $key=>$suffix){
        $stmt=$pdo->query("SELECT * FROM ghadir_inventory_$suffix ORDER BY row_position,record_id FOR UPDATE");
        while($row=$stmt->fetch(PDO::FETCH_ASSOC)){
            $iv=json_decode($row['record_json'],true,512,JSON_THROW_ON_ERROR);
            if((int)$row['record_id']!==(int)$iv['id'] || (int)$row['warehouse_id']!==(int)$iv['warehouse_id']) throw new RuntimeException();
            if($key==='inventory' && (int)$iv['warehouse_id']===2){
                if(!empty($row['order_id']) || !empty($iv['order_number']) || !empty($row['order_number'])) throw new RuntimeException();
                $backup['removed'][]=$row;
            }
            $s[$key][]=$iv;
        }
        $stmt->closeCursor();
    }
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
    $stage='plan';
    $plan=(new GpWarehouseRetirement(['warehouse_id'=>2,'warehouse_code'=>'TEHRANPARS_RETAIL','preserve_warehouse_id'=>1]))->plan($s);
    $next=$plan['state'];
    unset($plan['counts']['by_model']);
    $out['plan']=$plan['counts'];
    if(count($backup['removed'])!==73 || count($s['inventory'])!==33023 || count($next['inventory'])!==32950 ||
       count($next['cartons'])!==1050 || count($next['warehouses'])!==1 || (int)$next['warehouses'][0]['id']!==1 ||
       $next['orders']!==$s['orders'] || $plan['counts']['updated_cartons']!==3 || $plan['counts']['deleted_cartons']!==0) throw new RuntimeException();
    foreach(ghadir_protected_carton_codes() as $code){
        foreach([$s,$next] as $state) if(!gp_preswitch_allocated_carton_integrity($state,$code)['ok']) throw new RuntimeException();
    }
    foreach($s['cartons'] as $i=>$ct){
        if($ct===$next['cartons'][$i]) continue;
        if(!empty($ct['order_id']) || !empty($ct['order_number']) || (int)$next['cartons'][$i]['warehouse_id']===2) throw new RuntimeException();
        $backup['cartons'][]=$ct;
    }
    $out['link_audit']=[];
    $byId=[];$byCode=[];$bySn=[];
    foreach($s['cartons'] as $ct){
        $byId[(int)$ct['id']]=$ct;
        $byCode[gp_integrity_key($ct['code'])]=(int)$ct['id'];
        foreach($ct['serials']??[] as $sn) $bySn[gp_integrity_key($sn)][]=(int)$ct['id'];
    }
    foreach($s['inventory'] as $row) if((int)$row['warehouse_id']===2){
        $id=(int)($row['carton_id']??0);
        $code=gp_integrity_key($row['carton_code']??'');
        $refs=$bySn[gp_integrity_key($row['serial'])]??[];
        $kind=(!$id && !$code && !$refs)?'loose':((isset($byId[$id]) && (!$code || ($byCode[$code]??-1)===$id) && $refs===[$id])?'matched':'other');
        $out['link_audit'][$kind]=($out['link_audit'][$kind]??0)+1;
    }

    $links=$out['link_audit'];
    if(($links['loose']??0)!==57 || ($links['matched']??0)!==16 || isset($links['other'])) throw new RuntimeException();
    $stage='guard';
    $path=__DIR__.'/lib/storage.php';
    $body=file_get_contents($path);
    if(hash('sha256',$body)!=='96fb4e105189dc67efef3c3212b8d352992a53b8eb0ccf6fd5b47bc523506dbd') throw new RuntimeException();
    $body=str_replace("count(\$s['warehouses']) < 2","(!in_array(2,\$s['retired_warehouse_ids']??[],true) && count(\$s['warehouses']) < 2)",$body,$n);
    $check= <<<'GUARD'

    if($write && in_array(2,$s['retired_warehouse_ids']??[],true)){
        foreach(['warehouses','inventory','cartons'] as $collection){
            foreach($s[$collection]??[] as $row){
                if((int)($row[$collection==='warehouses'?'id':'warehouse_id']??0)===2)
                    throw new RuntimeException('retired_warehouse_reintroduced');
            }
        }
    }
GUARD;
    $body=str_replace('$r = $fn($s);','$r = $fn($s);'.$check,$body,$m);
    if($n!==1 || $m!==2) throw new RuntimeException();
    token_get_all($body,TOKEN_PARSE);
    $stage='backup';
    $dir=dirname(__DIR__).'/gp-retire-'.bin2hex(random_bytes(10));
    if(!mkdir($dir,0700)) throw new RuntimeException();
    $backup['core']=$r;
    $data=json_encode($backup,JSON_THROW_ON_ERROR);
    if(file_put_contents($dir.'/rollback.json',$data)!==strlen($data) || hash_file('sha256',$dir.'/rollback.json')!==hash('sha256',$data) ||
       !copy($path,$dir.'/storage.php') || hash_file('sha256',$dir.'/storage.php')!==hash_file('sha256',$path)) throw new RuntimeException();
    $stage='mutate';
    $movementHash=static function() use($pdo){
        $hash=hash_init('sha256');
        foreach($pdo->query('SELECT * FROM ghadir_inventory_movements ORDER BY record_id FOR UPDATE') as $mv) hash_update($hash,serialize($mv));
        return hash_final($hash);
    };
    $mh=$movementHash();
    if($pdo->exec('DELETE FROM ghadir_inventory_serials WHERE warehouse_id=2')!==73) throw new RuntimeException();
    $q=$pdo->prepare('UPDATE ghadir_inventory_cartons SET warehouse_id=?,record_json=? WHERE record_id=?');
    foreach($s['cartons'] as $i=>$ct){
        $new=$next['cartons'][$i];
        if($ct===$new) continue;
        $q->execute([$new['warehouse_id'],json_encode($new,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION),$ct['id']]);
        if($q->rowCount()!==1) throw new RuntimeException();
    }
    $obj=json_decode($r['state_json'],false,512,JSON_THROW_ON_ERROR);
    $obj->warehouses=array_values(array_filter($obj->warehouses,static fn($wh)=>(int)$wh->id!==2));
    $obj->retired_warehouse_ids=$next['retired_warehouse_ids'];
    $encoded=json_encode($obj,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
    $sum=hash('sha256',$encoded);
    $q=$pdo->prepare('UPDATE ghadir_state SET state_json=?,revision=15554,checksum=?,updated_at=NOW() WHERE id=1 AND revision=15553');
    $q->execute([$encoded,$sum]);
    if($q->rowCount()!==1) throw new RuntimeException();
    $pdo->prepare('INSERT INTO ghadir_state_audit (revision,checksum,bytes) VALUES (15554,?,?)')->execute([$sum,strlen($encoded)]);
    $stage='readback';
    $read=json_decode($pdo->query('SELECT state_json FROM ghadir_state WHERE id=1')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
    $expected=$next;
    unset($expected['inventory'],$expected['cartons']);
    if($read!==$expected || $mh!==$movementHash()) throw new RuntimeException();
    foreach(['inventory'=>'serials','cartons'=>'cartons'] as $key=>$suffix){
        $idx=0;
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        foreach($pdo->query("SELECT warehouse_id,record_json FROM ghadir_inventory_$suffix ORDER BY row_position,record_id") as $row){
            if((int)$row['warehouse_id']===2 || json_decode($row['record_json'],true,512,JSON_THROW_ON_ERROR)!==$next[$key][$idx++]) throw new RuntimeException();
        }
        if($idx!==count($next[$key])) throw new RuntimeException();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
    }
    $out['readback']=true;
    $stage='install_guard';
    $tmp=$path.'.'.bin2hex(random_bytes(10)).'.php';
    if(file_put_contents($tmp,$body)!==strlen($body) || !chmod($tmp,0644) || hash_file('sha256',$tmp)!==hash('sha256',$body)
       || hash_file('sha256',$path)!==hash_file('sha256',$dir.'/storage.php') || !rename($tmp,$path)) throw new RuntimeException();
    if(function_exists('opcache_invalidate')) @opcache_invalidate($path,true);
    if(hash_file('sha256',$path)!==hash('sha256',$body)) throw new RuntimeException();
    $stage='commit';
    $pdo->commit();
    $stage='post';
    $out['revision']=(int)$pdo->query('SELECT revision FROM ghadir_state WHERE id=1')->fetchColumn();
    $out['stock']=$pdo->query("SELECT warehouse_id,COUNT(*),SUM(UPPER(product) LIKE '%I90%') FROM ghadir_inventory_serials GROUP BY warehouse_id")->fetchAll(PDO::FETCH_NUM);
    $out['verified']=$out['revision']===15554 && $pdo->query('SELECT state_json FROM ghadir_state WHERE id=1')->fetchColumn()===$encoded &&
       (int)$pdo->query('SELECT COUNT(*) FROM ghadir_inventory_serials WHERE warehouse_id=2')->fetchColumn()===0 &&
       (int)$pdo->query('SELECT COUNT(*) FROM ghadir_inventory_serials WHERE warehouse_id=1')->fetchColumn()===4578;
    echo json_encode($out);
} catch(Throwable $e){
    if(isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(($out??[])+['stage'=>$stage,'error'=>get_class($e),'line'=>$e->getLine(),'code'=>$e->getCode()]);
}
