<?php
declare(strict_types=1);
if(!defined('GP_FEED'))exit;
function gp1002_created($value):?string {
    if(!is_string($value)||!preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}(?:[T ](?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9](?:[.][0-9]{1,6})?)?(?:Z|[+-](?:0[0-9]|1[0-3]):[0-5][0-9]|[+-]14:00)?)?$/D',$value))return null;
    $zone=new DateTimeZone('Asia/Tehran');
    try{$stamp=new DateTimeImmutable($value,$zone);}catch(Throwable $e){return null;}
    $errors=DateTimeImmutable::getLastErrors();
    if($errors&&($errors['warning_count']||$errors['error_count']))return null;
    $local=$stamp->setTimezone($zone);
    if($local->format('Y-m-d')<'2026-12-29')return null;
    return $local->format($local->format('u')==='000000'?DATE_ATOM:'Y-m-d\\TH:i:s.uP');
}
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
        $created=gp1002_created($o['created_at']??null);
        if($created===null)continue;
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
        if($items)$orders[]=['id'=>gp1002_id($o['id']),'number'=>(string)($o['number']??''),'status'=>$o['status'],'items'=>$items,'created_at'=>$created];
    }
    return ['products'=>$products,'customer'=>['id'=>$id,'code'=>'1002'],'orders'=>$orders];
}
