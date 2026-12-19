<?php
declare(strict_types=1);
/** One-time approved revision-bound correction and ledger release. */
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !hash_equals('__TOKEN__',hash('sha256',(string)($_SERVER['HTTP_X_GP_RECONCILE_TOKEN']??'')))) {http_response_code(403);exit('{"ok":false}');}
$stage="connect";
try {
    ini_set('memory_limit','512M');
    $cfg=require __DIR__.'/config.php';$m=$cfg['mysql'];
    $pdo=new PDO('mysql:host='.($m['host']??'localhost').';port='.($m['port']??3306).';dbname='.$m['database'].';charset=utf8mb4',$m['username'],$m['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $stage='backup';
    $out=[];
    if(!glob(dirname(__DIR__).'/gp-private-*/verified.json')) throw new RuntimeException();
    $pdo->beginTransaction();
    $r=$pdo->query('SELECT state_json,revision,checksum FROM ghadir_state WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    $rev=(int)$r['revision'];
    $out['before']=$rev;
    if(!in_array($rev,[15552,15553],true)) throw new RuntimeException();
    $stage='checksum';
    if(hash('sha256',$r['state_json'])!==$r['checksum']) throw new RuntimeException();
    $s=json_decode($r['state_json'],true,512,JSON_THROW_ON_ERROR);
    $out['orders']=count($s['orders']);
    if($out['orders']!==408 || isset($s['inventory']) || isset($s['cartons'])) throw new RuntimeException();
    $stage='hydrate';
    foreach(['inventory'=>'serials','cartons'=>'cartons'] as $key=>$suffix){
        $stmt=$pdo->query("SELECT record_json FROM ghadir_inventory_$suffix ORDER BY row_position,record_id FOR UPDATE");
        while(($raw=$stmt->fetchColumn())!==false) $s[$key][]=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $stmt->closeCursor();
    }
    $codes=ghadir_protected_carton_codes();
    if($rev===15552){
        $stage='preview';
        $changes=[];
        $out['matched']=gp_preview_exit_labels($s,$codes,$changes);
        if($out['matched']!==['orders'=>10,'lines'=>10,'units'=>429,'verified_cartons'=>18] || count($changes)!==10) throw new RuntimeException();
        $stage='private_copy';
        umask(0077);
        $dir=dirname(__DIR__).'/gp-labels-'.bin2hex(random_bytes(12));
        if(!mkdir($dir,0700) || file_put_contents($dir.'/original.json',$r['state_json'])!==strlen($r['state_json']) ||
            hash_file('sha256',$dir.'/original.json')!==$r['checksum']) throw new RuntimeException();
        $stage='patch';
        $obj=json_decode($r['state_json'],false,512,JSON_THROW_ON_ERROR);
        foreach($changes as [$i,$j,$name]){
            $obj->orders[$i]->exit_items[$j]->product=$name;
            $s['orders'][$i]['exit_items'][$j]['product']=$name;
        }
        $encoded=json_encode($obj,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
        $expected=$s;
        unset($expected['inventory'],$expected['cartons']);
        if(json_decode($encoded,true,512,JSON_THROW_ON_ERROR)!==$expected) throw new RuntimeException();
        $stage='update';
        $sum=hash('sha256',$encoded);
        $q=$pdo->prepare('UPDATE ghadir_state SET state_json=?,revision=15553,checksum=?,updated_at=NOW() WHERE id=1 AND revision=15552');
        $q->execute([$encoded,$sum]);
        if($q->rowCount()!==1) throw new RuntimeException();
        $pdo->prepare('INSERT INTO ghadir_state_audit (revision,checksum,bytes) VALUES (15553,?,?)')->execute([$sum,strlen($encoded)]);
        if($pdo->query('SELECT state_json FROM ghadir_state WHERE id=1')->fetchColumn()!==$encoded) throw new RuntimeException();
    }
    $stage='verify';
    foreach($codes as $code) if(!gp_preswitch_allocated_carton_integrity($s,$code)['ok']) throw new RuntimeException();
    $pdo->commit();
    $out['revision']=(int)$pdo->query('SELECT revision FROM ghadir_state WHERE id=1')->fetchColumn();
    $out['protected_ok']=count($codes)===18;
    $out['asset']=hash_file('sha256',__DIR__.'/assets/warehouse-ledger-eod-freeze-v1.js');
    $out['app_hash']=hash_file('sha256',__DIR__.'/app.html');
    foreach(['lib/storage.php','index.php'] as $file){
        if(!is_file(__DIR__.'/'.$file)) continue;
        $body=file_get_contents(__DIR__.'/'.$file);
        $out[$file]=[hash('sha256',$body)];
        foreach(['TEHRANPARS_RETAIL','function ghadir_warehouse_prepare_state','function ghadir_state_prepare','function db(','ghadir_inventory_serials','ghadir_assert_retired_warehouses','ghadir_warehouse_is_active','[1,2]'] as $needle)
            $out[$file][]=substr_count($body,$needle);
    }
    $stage='ledger';
    umask(0022);
    $active=__DIR__."/app.html";
    $js=__DIR__."/assets/warehouse-ledger-7221aef8.js";
    if($rev===15553 && substr_count(file_get_contents($active),"assets/warehouse-ledger-7221aef8.js")===1 && hash_file("sha256",$js)==="7221aef8d08f025d42062c521e7fb98e679e88e03ce71710dee828c394bf9717"){
        foreach([$js,$active] as $file){
            if(!chmod($file,0644)) throw new RuntimeException();
        }
        echo json_encode($out+["published"=>true]);exit;
    }
    if(!$out['protected_ok'] || $out['asset']!=='9409323a6c02a1e9c898e473a7ecb481d5d81b5d9cffdf0a7d20650986cedd7f'
       || $out['app_hash']!=='b24461840d5b7fc56281511e1c481dab6d3f4027bb45de515281d7cd1a99b207') throw new RuntimeException();
    $app=__DIR__.'/app.html';
    $html=file_get_contents($app);
    $url='assets/warehouse-ledger-7221aef8.js';
    $new=str_replace('assets/warehouse-ledger-eod-freeze-v1.js?v=20261104history&whfix=20261028a',$url,$html,$hits);
    $bytes=base64_decode('__OVERLAY__',true);
    if($hits!==1 || hash('sha256',$bytes)!=='7221aef8d08f025d42062c521e7fb98e679e88e03ce71710dee828c394bf9717') throw new RuntimeException();
    $dest=__DIR__.'/'.$url;
    if(!file_exists($dest) && file_put_contents($dest,$bytes)!==strlen($bytes)) throw new RuntimeException();
    if(hash_file('sha256',$dest)!==hash('sha256',$bytes)) throw new RuntimeException();
    $tmp=$app.'.'.bin2hex(random_bytes(12)).'.html';
    if(file_put_contents($tmp,$new)!==strlen($new) || hash_file('sha256',$tmp)!==hash('sha256',$new)
       || hash_file('sha256',$app)!==$out['app_hash'] || !rename($tmp,$app)) throw new RuntimeException();
    $out['published']=hash_file('sha256',$app)===hash('sha256',$new);
    echo json_encode($out);
} catch(Throwable $e){
    if(isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(($out??[])+['stage'=>$stage,'error'=>get_class($e),'code'=>$e->getCode()]);
}
