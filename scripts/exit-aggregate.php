<?php
function exit_aggregate(array $s): array {
    $s['gp_sales_by_order']=gp_sales_index($s['warehouse_movements']??[]);
    $buckets=[]; $serials=[]; $orders=[]; $out=[];
    $add=static function($product,$at,$kind,$n,$oid,$sns)use(&$buckets,&$serials,&$out){
        $day=substr((string)$at,0,10);
        if($day<'2026-12-08'||$day>'2026-12-22')return;
        $model=trim((string)$product);
        $key=$day.'|'.$model;
        $buckets[$key][$kind]=($buckets[$key][$kind]??0)+$n;
        if(preg_match('/H[ -]*9[ -]*PRO/i',$model))$out['h9'][$day][$kind]=($out['h9'][$day][$kind]??0)+$n;
        if(!in_array($kind,['sale','report'],true))return;
        foreach($sns as $sn){
            $k=$key.'|'.$oid.'|'.strtoupper(trim((string)$sn));
            $serials[$k]=($serials[$k]??0)+($kind==='sale'?1:-1);
        }
    };
    $out['movement_count']=count($s['warehouse_movements']??[]);
    $out['stock_count']=count($s['inventory']??[]);
    foreach($s['orders']??[] as $o){
        $oid=(int)($o['id']??0);
        $orders[$oid]=true;
        $events=gp_exit_report_events_v40($s,$o);
        if(!$events){
            foreach($o['items']??[] as $item){
                if(!preg_match('/H[ -]*9[ -]*PRO/i',$item['product']??''))continue;
                foreach(['created_at','updated_at','warehouse_exit_at','shipped_at','delivered_at'] as $key){
                    if(!empty($o[$key]))$add($item['product'],$o[$key],'no_report_'.$key,(int)($item['qty']??0),$oid,[]);
                }
            }
            foreach($o['history']??[] as $h){
                if(strpos($h['action']??'','ارسال شد')===false)continue;
                foreach($o['items']??[] as $item)$add($item['product']??'',$h['at']??'','history_only',(int)($item['qty']??0),$oid,[]);
                break;
            }
        }
        foreach($events as $e)foreach($e['items'] as $i)
            $add($i['product'],$e['at'],'report',$i['qty'],$oid,$i['serials']??[]);
    }
    foreach($s['warehouse_movements']??[] as $m){
        $out['years'][substr(preg_replace('/[^0-9-]/','',(string)($m['created_at']??'')),0,4)]=1;
        $oid=(int)($m['order_id']??0);
        $from=(int)($m['from_warehouse_id']??0);
        $to=(int)($m['to_warehouse_id']??0);
        $kind=($m['type']??'')==='sale_out'?'sale':($from?($to?'transfer':'other_out'):'in');
        $add($m['product']??'',$m['created_at']??'',$kind,(int)($m['qty']??0),$oid,$m['serials']??[]);
        if($kind==='sale'&&!isset($orders[$oid]))$add($m['product'],$m['created_at'],'unlinked',$m['qty'],$oid,[]);
    }
    foreach($s['inventory']??[] as $i)if(!empty($i['warehouse_exited_at']))
        $add($i['product'],$i['warehouse_exited_at'],'exit_stamp',1,0,[]);
    foreach($buckets as $row){
        $delta=($row['sale']??0)-($row['report']??0);
        foreach($row as $kind=>$n)$out['totals'][$kind]=($out['totals'][$kind]??0)+$n;
        if($delta)$out['different_days_models']=1+($out['different_days_models']??0);
        $out['missing']=($out['missing']??0)+max(0,$delta);
        $out['excess']=($out['excess']??0)+max(0,-$delta);
    }
    $undated=[];$byOrder=[];
    foreach($serials as $key=>$value){
        if(!$value)continue;
        [$day,$model,$oid,$sn]=explode('|',$key,4);
        $undated[$oid.'|'.$sn]=($undated[$oid.'|'.$sn]??0)+$value;
        $byOrder[$oid]=($byOrder[$oid]??0)+$value;
        $kind=$value>0?'missing':'excess';
        $out['delta'][$day][$kind]=($out['delta'][$day][$kind]??0)+abs($value);
    }
    $out['undated']=count(array_filter($undated));
    $out['order_net']=count(array_filter($byOrder));
    $out['serial_mismatches']=count(array_filter($serials));
    return $out;
}
