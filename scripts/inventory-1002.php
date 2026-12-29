<?php
declare(strict_types=1);
function gp1002_id($id): string {
    if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]*$/D',(string)$id)) throw new DomainException();
    return (string)$id;
}
function gp1002_project(array $s): array {
    $matches=[];$found=false;
    foreach ($s['customers'] as $c) {
        if (!in_array($c['code']??null,['1002',1002],true)) continue;
        $found=true;
        if (!empty($c['deleted'])) continue;
        if (array_key_exists('active',$c) && !in_array($c['active'],[true,1,'1'],true)) continue;
        $matches[]=$c;
    }
    if (!$matches) throw new DomainException($found?'code_inactive':'code_missing');
    if (count($matches)!==1) throw new DomainException('code_not_unique');
    $id=gp1002_id($matches[0]['id']??null);
    $owners=0;
    foreach($s['customers'] as $c) {
        if ((string)($c['id']??'')===$id) ++$owners;
    }
    if($owners!==1)throw new DomainException('ambiguous_id');
    $products=[];$tracked=[];
    foreach($s['products'] as $p){
        if(!empty($p['deleted'])||!empty($p['hidden'])||!($p['active']??true))continue;
        if(!is_string($p['name']??null))throw new DomainException();
        $name=$p['name'];$required=(bool)($p['serial_required']??false);
        $tracked[$name]=$required;
        $price=$p['prices']['panel_cash']??$p['price']??null;
        $products[]=['name'=>$name,'pattern'=>is_string($p['pattern']??null)?$p['pattern']:null,'example'=>null,'serial_required'=>$required,
            'prices'=>['panel_cash'=>is_numeric($price)&&$price>0?(int)$price:null]];
    }
    $orders=[];
    foreach($s['orders'] as $o){
        $fk=$o['customer_id']??null;
        if ((!is_int($fk)&&!is_string($fk))||(string)$fk!==$id||!empty($o['deleted']))continue;
        if(!in_array($o['status']??null,['ارسال شد','تحویل شد'],true)||($o['approval_status']??'')==='رد شده')continue;
        if(($o['return_status']??'')==='مرجوع کامل' && empty($o['exchanges']))continue;
        if(($o['return_status']??'')==='مرجوع جزئی'&&empty($o['returns']))throw new DomainException();
        $returned=[];$sent=[];$items=[];
        foreach($o['returns']??[] as $r)foreach($r['serials']??[] as $sn)$returned[strtoupper(trim((string)$sn))]=true;
        foreach($o['exit_items']??[] as $line)foreach($line['serials']??[] as $sn)$sent[$line['product']][strtoupper(trim((string)$sn))]=true;
        foreach($o['shipment_batches']??[] as $batch)foreach($batch['items']??[] as $line)foreach($line['serials']??[] as $sn)$sent[$line['product']][strtoupper(trim((string)$sn))]=true;
        foreach($o['exchanges']??[] as $ex)foreach($ex['new_serials']??[] as $sn)$sent[$ex['product']][strtoupper(trim((string)$sn))]=true;
        foreach($o['items']??[] as $line){
            if(!is_string($line['product']??null))throw new DomainException();
            $name=$line['product'];$serials=[];
            foreach($line['serials']??[] as $sn){
                if((!is_string($sn)&&!is_int($sn))||trim((string)$sn)==='')throw new DomainException();
                $key=strtoupper(trim((string)$sn));
                if(isset($returned[$key])||(!empty($o['partial_exit'])&&!isset($sent[$name][$key])))continue;
                $serials[$key]=trim($sn);
            }
            $qty=(!empty($line['serials'])||($tracked[$name]??true))?count($serials):(!empty($o['partial_exit'])?0:(int)$line['qty']);
            if(!$qty)continue;
            $unit=$line['unit_price']??null;
            if(!is_numeric($unit)||$unit<0)throw new DomainException();
            $items[]=['product'=>$name,'qty'=>$qty,'unit_price'=>$unit+0,'serials'=>array_values($serials)];
        }
        if($items&&(!is_scalar($o['number']??null)||trim((string)$o['number'])===''))throw new DomainException();
        if($items)$orders[]=['id'=>gp1002_id($o['id']),'invoice_number'=>(string)($o['number']??''),'status'=>$o['status'],'items'=>$items];
    }
    return ['products'=>$products,'customer'=>['id'=>$id,'code'=>'1002'],'orders'=>$orders];
}

function gp1002_auth(string $raw):bool {
    return preg_match('/^Bearer ([a-f0-9]{64})$/iD',$raw,$m)===1
        && hash_equals('823a337e871b85c3699db4f53bbeec9d6cc3b8c51a1b3592e2b3f07323b7c7bc',hash('sha256',$m[1]));
}
function gp1002_snapshot(PDO $db,string &$stage):array {
    $db->exec('START TRANSACTION READ ONLY');
    try {
        $state=[];
        foreach(['customers','products','orders'] as $name){
            $stage=$name;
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
    $stage='projection';
    return gp1002_project($state);
}
function gp1002_error(int $status,string $code):void{
    http_response_code($status);
    echo json_encode(['error'=>$code]);exit;
}
if(PHP_SAPI==='cli')return;
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if(!in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1'],true))gp1002_error(403,'https_required');
if(!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)){
    header('Allow: GET, HEAD');gp1002_error(405,'read_only');
}
$bearer=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if(!gp1002_auth($bearer)){
    header('WWW-Authenticate: Bearer');gp1002_error(401,'unauthorized');
}
if(($_SERVER['QUERY_STRING']??'')!==''||!empty($_SERVER['CONTENT_LENGTH']))gp1002_error(400,'no_parameters');
$stage='connection';
try{
    $cfg=require __DIR__.'/config.php';
    $m=$cfg['mysql'];
    $db=new PDO('mysql:host='.($m['host']??'localhost').';port='.($m['port']??3306).';dbname='.$m['database'].';charset=utf8mb4',$m['username'],$m['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    unset($cfg,$m);
    $snapshot=gp1002_snapshot($db,$stage);
    $stage='encode';
    $json=json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    header('X-Inventory-Contract: partner-1002-v1');
    if($_SERVER['REQUEST_METHOD']==='GET')echo $json;
}catch(DomainException $e){
    $reason=$e->getMessage();
    if(in_array($reason,['code_missing','code_not_unique','code_inactive','ambiguous_id'],true))$stage=$reason;
    header('X-Inventory-Step: '.$stage);gp1002_error(409,'contract_conflict');}
catch(Throwable $e){header('X-Inventory-Step: '.$stage);gp1002_error(503,'inventory_unavailable');}
