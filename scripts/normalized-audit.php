<?php
declare(strict_types=1);
/** Return only collection shape and aggregate health; never export records. */
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !hash_equals('__TOKEN__',hash('sha256',(string)($_SERVER['HTTP_X_GP_RECONCILE_TOKEN']??'')))) {http_response_code(403);exit('{"ok":false}');}
$stage="connect";
try {
    ini_set('memory_limit','512M');
    $cfg=require __DIR__.'/config.php';$m=$cfg['mysql'];
    $pdo=new PDO('mysql:host='.($m['host']??'localhost').';port='.($m['port']??3306).';dbname='.$m['database'].';charset=utf8mb4',$m['username'],$m['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('START TRANSACTION READ ONLY');
    $r=$pdo->query('SELECT revision,state_json FROM ghadir_state WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $s=json_decode($r['state_json'],true,512,JSON_THROW_ON_ERROR);
    $out=['revision'=>(int)$r['revision'],'orders'=>count($s['orders'])];
    foreach($s['warehouses'] as $w) if((int)$w['id']===2) {
        $out['code_match']=($w['code']??'')==='TEHRANPARS_RETAIL';
        $out['name_match']=strpos($w['name']??'','تهرانپارس')!==false;
    }
    $table='ghadir_inventory_serials';
    $stage='stock';
    $out['stock']=$pdo->query("SELECT warehouse_id,COUNT(*) n,COUNT(DISTINCT serial_key) uniq,
      SUM(order_id>0 OR LENGTH(TRIM(COALESCE(order_number,'')))>0) linked,
      SUM(UPPER(TRIM(product))='I90') short_i90,
      SUM(TRIM(product)='دستگاه کارتخوان I90') full_i90,
      SUM(UPPER(product) LIKE '%I90%') any_i90,
      SUM(NOT (warehouse_id <=> CAST(JSON_VALUE(record_json,'$.warehouse_id') AS SIGNED))) mismatch
      FROM $table GROUP BY warehouse_id")->fetchAll(PDO::FETCH_ASSOC);
    $stage='links';
    foreach(['carton_id','serial_key'] as $key){
        $out['shared_'.$key]=(int)$pdo->query("SELECT COUNT(*) FROM
          (SELECT $key FROM $table WHERE $key IS NOT NULL AND CAST($key AS CHAR) NOT IN ('','0')
          GROUP BY $key HAVING SUM(warehouse_id=2)>0 AND SUM(COALESCE(warehouse_id,-1)<>2)>0) x")->fetchColumn();
    }
    $stage='movements';
    $out['movements']=(int)$pdo->query('SELECT COUNT(*) FROM ghadir_inventory_movements')->fetchColumn();
    $stage='cartons';
    $out['cartons']=(int)$pdo->query('SELECT COUNT(*) FROM ghadir_inventory_cartons')->fetchColumn();

    $stage='i90';
    $out['daily']=[];
    foreach($pdo->query("SELECT record_json FROM ghadir_inventory_movements") as $mv){
        $m=json_decode($mv["record_json"],true,512,JSON_THROW_ON_ERROR);
        if(!preg_match('/\bI90\b/i',$m['product']??'')) continue;
        $date=$m['jdate']??substr($m['created_at']??'',0,10);
        if(!preg_match('~^(1405/09/2[34]|2026-12-1[45])~',$date)) continue;
        $k=substr($date,0,10);
        $delta=((int)(($m['to_warehouse_id']??0)==1)-(int)(($m['from_warehouse_id']??0)==1))*(int)($m['qty']??0);
        if($k==='2026-12-15' || $k==='1405/09/24'){
            $out['deltas'][$delta]=($out['deltas'][$delta]??0)+1;
            $out['by_hour'][substr($m['created_at']??'',11,2)]=($out['by_hour'][substr($m['created_at']??'',11,2)]??0)+$delta;
        }
        $out['daily'][$k]=($out['daily'][$k]??0)+$delta;
    }
    $out['i90_groups']=$pdo->query("SELECT warehouse_id,COUNT(*) n FROM $table WHERE warehouse_id IN(1,2) AND UPPER(product) LIKE '%I90%' GROUP BY warehouse_id,product")->fetchAll(PDO::FETCH_ASSOC);
    $out['app_hash']=hash_file('sha256',__DIR__.'/app.html');
    $out['guard']=strpos(file_get_contents(__DIR__.'/index.php'),'retired_warehouse_ids')!==false;

    $stage='plan';
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    foreach(['inventory'=>'serials','cartons'=>'cartons'] as $key=>$suffix){
        $s[$key]=[];
        $stmt=$pdo->query("SELECT record_json FROM ghadir_inventory_$suffix ORDER BY row_position,record_id");
        while(($raw=$stmt->fetchColumn())!==false) $s[$key][]=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    }
    $codes=ghadir_protected_carton_codes();
    $out['protected_ok']=count(array_unique($codes))===18;
    foreach($codes as $code){
        $result=gp_preswitch_allocated_carton_integrity($s,$code);
        $out['integrity'][$result['kind']]=($out['integrity'][$result['kind']]??0)+1;
        $out['protected_ok']=$out['protected_ok'] && $result['ok'];
    }
    foreach(ghadir_protected_carton_report($s) as $ct){
        $kind=$ct['kind'];
        $out['checks'][$kind]=($out['checks'][$kind]??0)+1;
        foreach(['expected','actual','reserved','invalid_links','detached'] as $name)
            $out['protected_totals'][$name]=($out['protected_totals'][$name]??0)+$ct[$name];
    }
    $policy=['warehouse_id'=>2,'warehouse_code'=>'TEHRANPARS_RETAIL','preserve_warehouse_id'=>1];
    try{
        $plan=(new GpWarehouseRetirement($policy))->plan($s);
        unset($plan['counts']['by_model']);
        $out['simulation']=$plan['counts'];
        $out['protected_unchanged']=ghadir_protected_carton_report($s)===ghadir_protected_carton_report($plan['state']);
    }catch(RuntimeException $ex){
        $out['blocked']=preg_match('/^[a-z_]+$/D',$ex->getMessage())?$ex->getMessage():'invalid_plan';
    }
    $out['storage_guard']=is_file(__DIR__.'/lib/storage.php') && strpos(file_get_contents(__DIR__.'/lib/storage.php'),'retired_warehouse_ids')!==false;
    $out['delivered_check']=[];
    $targets=[];
    foreach($s['inventory'] as $iv){
        if(in_array(gp_integrity_key($iv['carton_code']??''),$codes,true)){
            $targets[(int)$iv['order_id']][gp_integrity_key($iv['serial'])]=1;
        }
    }
    foreach($s['orders'] as $order){
        $linked=$targets[(int)$order['id']]??[];
        if(!$linked) continue;
        $label=($order['status']??'')==='تحویل شد'?'delivered':'other';
        $out['delivered_check'][$label]=($out['delivered_check'][$label]??0)+count($linked);
        $out['recorded']=($out['recorded']??0)+count(array_intersect_key($linked,gp_integrity_shipped_serials($order)));
    }
    try{
        $preview=(new LegacyExitMetadata($codes))->reconcile($s);
        $out['preview']=array_intersect_key($preview,array_flip(['orders','units','changed']));
        $out['preview']['inventory_unchanged']=$preview['state']['inventory']===$s['inventory'];
        unset($preview);
    }catch(RuntimeException $ex){
        $out['reason']=preg_match('/^[a-z_]+$/D',$ex->getMessage())?$ex->getMessage():'invalid';
    }
    $out['tables_engine']=$pdo->query("SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
    try{
        $out['proposed']=gp_preview_exit_labels($s,$codes);
    }catch(RuntimeException $e){
        $out['proposal_blocked']=preg_match('/^[a-z_]+$/D',$e->getMessage())?$e->getMessage():'invalid';
    }
    $out['verified_snapshots']=count(glob(dirname(__DIR__).'/gp-private-*/verified.json')?:[]);
    $storage=file_get_contents(__DIR__.'/lib/storage.php');
    $index=file_get_contents(__DIR__.'/index.php');
    foreach(['count($s[\'warehouses\']) < 2','count($s[\'warehouses\'])<2','function ghadir_db(','$r = $fn($s);','$fn($s)','if ($write) {','ghadir_state_prepare($s);','function ghadir_warehouse_prepare_state(array &$s): void {','function ghadir_state_prepare(array &$s): void {','UPDATE ghadir_state','ghadir_inventory_','[1, 2]','[1,2]','TEHRANPARS_RETAIL'] as $needle)
        $out['anchors'][]=[substr_count($storage,$needle),substr_count($index,$needle)];
    foreach(['storage'=>$storage,'index'=>$index] as $key=>$src){
        preg_match_all('/function\s+(\w*(?:warehouse|inventory|storage|db|state)\w*)\s*\(/i',$src,$f);
        $out['functions'][$key]=implode(',',array_slice($f[1],0,45));
    }
    $out['lib_files']=array_values(array_map('basename',glob(__DIR__.'/lib/*inventory*.php')?:[]));
    $out['triggers']=(int)$pdo->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn();
    $out['carton_links']=0;
    foreach($s['inventory'] as $row) if((int)($row['warehouse_id']??0)===2 && (!empty($row['order_number'])||!empty($row['order_id']))) $out['carton_links']++;
    $out['changed_carton_allocations']=0;
    foreach($s['cartons'] as $idx=>$ct) if($ct!==$plan['state']['cartons'][$idx] && (!empty($ct['order_id'])||!empty($ct['order_number']))) $out['changed_carton_allocations']++;
    $out['columns']=$pdo->query('SHOW INDEX FROM ghadir_inventory_serials')->fetchAll(PDO::FETCH_COLUMN,4);
    foreach($pdo->query('SELECT EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()') as $tr){
        $out['trigger']=[$tr["EVENT_OBJECT_TABLE"],$tr["ACTION_TIMING"],$tr["EVENT_MANIPULATION"],stripos($tr["ACTION_STATEMENT"],'inventory')!==false,stripos($tr["ACTION_STATEMENT"],'warehouse')!==false];
    }
    $out['position']=$pdo->query("SELECT min(row_position),max(row_position),count(distinct row_position),count(distinct record_id) FROM ghadir_inventory_serials")->fetch(PDO::FETCH_NUM);
    $out['post_protected']=true;
    foreach($codes as $code) if(!gp_preswitch_allocated_carton_integrity($plan['state'],$code)['ok']) $out['post_protected']=false;
    $out['stock_references']=0;
    foreach($plan['state']['cartons'] as $ct) if((int)($ct['warehouse_id']??0)===2) $out['stock_references']++;
    $out['guards']=[];
    foreach(['$r = $fn($s);','function ghadir_mysql_db','count($s[\'warehouses\']) < 2','ghadir_warehouse_prepare_state($s);','function ghadir_db(bool $write, callable $fn) {','ghadir_mysql_db(','ghadir_inventory','gp_inventory','inventory_store','inventory_vault','normalized','require_once','ghadir_warehouse_prepare_state(','warehouse_id\']??0','TEHRANPARS','تهرانپارس'] as $key)
        $out['guards'][]=substr_count($storage,$key).':'.substr_count($index,$key);
    preg_match_all('/[a-zA-Z0-9_-]+\.php/',$storage,$matches);
    $out['dependencies']=array_values(array_unique($matches[0]));
    $out['opcache']=[function_exists('opcache_invalidate'),ini_get('opcache.validate_timestamps')];
    $out['file_mode']=decoct(fileperms(__DIR__.'/lib/storage.php')&0777);
    $out['orders_ok']=($s['orders']===$plan['state']['orders']);
    $sql=strtolower($tr['ACTION_STATEMENT']);
    foreach(['signal','insert ','delete ','update ','old.','new.','json_set','json_remove','inventory','warehouses','warehouse_id','serials','cartons','movement','retired','call ','count('] as $kw) $out['trigger_ops'][$kw]=substr_count($sql,$kw);
    $w=file_get_contents(__DIR__.'/lib/warehouse-storage.php');
    preg_match_all('/function\s+(\w+)\s*\(/',$w,$names);
    $out['warehouse_functions']=implode(',',array_slice($names[1],0,40));
    foreach(['row_position','warehouse_id','ghadir_inventory_serials','DELETE FROM','TEHRANPARS_RETAIL','warehouses','ghadir_warehouse_prepare_state','UPDATE ghadir_state'] as $kw)
        $out['persistence'][$kw]=substr_count($w,$kw);
    $out['stage_parse']=defined('TOKEN_PARSE');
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
    foreach($s as $key=>$v){
        if(!preg_match('/^[a-z_]*(split|storage|schema|warehouse|serial|inventory|carton)[a-z_]*$/i',$key) || in_array($key,['inventory','cartons'],true)) continue;
        $out['meta'][$key]=is_array($v)?array_values(array_filter(array_keys($v),'is_string')):gettype($v);
    }
    preg_match_all('/(?:class\s+\w+|(?:public |private |static )+function\s+(?:persist|create|snapshot|hydrate|isSplit|reconcile)\([^)]*\))/',$w,$sig);
    $out['api']=$sig[0];
    foreach(['serials','cartons','movements'] as $suffix) {
        $out['remaining'][$suffix]=$pdo->query("SELECT warehouse_id,COUNT(*) n FROM ghadir_inventory_$suffix GROUP BY warehouse_id LIMIT 6")->fetchAll(PDO::FETCH_NUM);
    }
    $out['carton_counts']=[];
    foreach($s['cartons'] as $i=>$ct) if($ct!==$plan['state']['cartons'][$i]){
        $new=$plan['state']['cartons'][$i];
        $out['carton_counts'][]=[count($ct['serials']??[]),count($new['serials']),$new['warehouse_id']];
    }
    $out['shapes']=[];
    foreach(['serials','cartons'] as $suffix) $out['shapes'][$suffix]=$pdo->query("SELECT SUM(record_id=JSON_VALUE(record_json,'$.id')),COUNT(*),SUM(warehouse_id=JSON_VALUE(record_json,'$.warehouse_id')) FROM ghadir_inventory_$suffix")->fetch(PDO::FETCH_NUM);
    $stage='rollback';
    $pdo->exec('ROLLBACK');
    $stage='private_dir_writable';
    $out['private_dir_writable']=is_writable(dirname(__DIR__));
    $stage='backup_count';
    $out['backup_count']=count(function_exists('glob') ? glob(dirname(__DIR__).'/backup-*.tar.gz')?:[] : []);
    $stage='dump_tool';
    $out['dump_tool']=function_exists('proc_open') && is_file('/usr/bin/mysqldump');
    $stage='asset';
    $out['asset']=hash_file('sha256',__DIR__.'/assets/warehouse-ledger-eod-freeze-v1.js');
    echo json_encode($out,JSON_THROW_ON_ERROR);
} catch(Throwable $e){echo json_encode(($out??[])+['stage'=>$stage,'error'=>get_class($e),'code'=>$e->getCode(),'driver'=>$e->errorInfo[1]??null]);}
