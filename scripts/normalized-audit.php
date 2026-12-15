<?php
declare(strict_types=1);
/** Return only collection shape and aggregate health; never export records. */
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !hash_equals('__TOKEN__',hash('sha256',(string)($_SERVER['HTTP_X_GP_RECONCILE_TOKEN']??'')))) {http_response_code(403);exit('{"ok":false}');}
try {
    $cfg=require __DIR__.'/config.php';$m=$cfg['mysql'];
    $pdo=new PDO('mysql:host='.($m['host']??'localhost').';port='.($m['port']??3306).';dbname='.$m['database'].';charset=utf8mb4',$m['username'],$m['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('START TRANSACTION READ ONLY');
    $r=$pdo->query('SELECT revision,state_json FROM ghadir_state WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $s=json_decode($r['state_json'],true,512,JSON_THROW_ON_ERROR);
    $out=['revision'=>(int)$r['revision'],'orders'=>count($s['orders'])];
    foreach($s['warehouses'] as $w) if((int)$w['id']===2) {
        $out['code_match']=($w['code']??'')==='TEHRANPARS_RETAIL';
        $out['name_match']=str_contains($w['name']??'','تهرانپارس');
    }
    $table='ghadir_inventory_serials';
    $out['stock']=$pdo->query("SELECT warehouse_id,COUNT(*) n,COUNT(DISTINCT serial_key) uniq,
      SUM(order_id>0 OR LENGTH(TRIM(COALESCE(order_number,'')))>0) linked,
      SUM(UPPER(TRIM(product))='I90') short_i90,
      SUM(TRIM(product)='دستگاه کارتخوان I90') full_i90,
      SUM(UPPER(product) LIKE '%I90%') any_i90,
      SUM(NOT (warehouse_id <=> CAST(JSON_VALUE(record_json,'$.warehouse_id') AS SIGNED))) mismatch
      FROM $table GROUP BY warehouse_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach(['carton_id','serial_key'] as $key){
        $out['shared_'.$key]=(int)$pdo->query("SELECT COUNT(*) FROM
          (SELECT $key FROM $table WHERE $key IS NOT NULL AND CAST($key AS CHAR) NOT IN ('','0')
          GROUP BY $key HAVING SUM(warehouse_id=2)>0 AND SUM(COALESCE(warehouse_id,-1)<>2)>0) x")->fetchColumn();
    }
    $out['movements']=(int)$pdo->query('SELECT COUNT(*) FROM ghadir_inventory_movements')->fetchColumn();
    $out['cartons']=(int)$pdo->query('SELECT COUNT(*) FROM ghadir_inventory_cartons')->fetchColumn();
    $pdo->exec('ROLLBACK');
    $out['private_dir_writable']=is_writable(dirname(__DIR__));
    $out['backup_count']=count(glob(dirname(__DIR__).'/backup-*.tar.gz')?:[]);
    $out['dump_tool']=is_executable('/usr/bin/mysqldump') && function_exists('proc_open');
    $out['asset']=hash_file('sha256',__DIR__.'/assets/warehouse-ledger-eod-freeze-v1.js');
    echo json_encode($out,JSON_THROW_ON_ERROR);
} catch(Throwable $e){http_response_code(500);echo '{"ok":false}';}
