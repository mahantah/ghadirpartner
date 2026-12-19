<?php
declare(strict_types=1);

/** Build an in-memory proposal only. Require independent agreement for every serial on a line. */
function gp_preview_exit_labels(array $state, array $codes, ?array &$changes=null): array {
    $old='دستگاه کارتخوان i90';
    $new='دستگاه کارتخوان szzt-i90';
    $inventory=[];
    $protected=[];
    foreach($state['inventory'] as $i=>$row) {
        $sn=gp_integrity_key($row['serial']??'');
        $inventory[$sn][]=$i;
        if(in_array(gp_integrity_key($row['carton_code']??''),$codes,true)) $protected[$sn]=true;
    }
    if(count($protected)!==360) throw new RuntimeException('unexpected_target_count');
    $covered=[];
    $orders=[];
    $lines=0;
    foreach($state['orders'] as $idx=>$order) {
        $items=[];
        foreach($order['items']??[] as $item) {
            foreach($item['serials']??[] as $serial) $items[gp_integrity_key($serial)][]=gp_integrity_product($item['product']??'');
        }
        foreach($order['exit_items']??[] as $j=>$item) {
            $keys=array_map('gp_integrity_key',$item['serials']??[]);
            if(!array_intersect_key(array_flip($keys),$protected)) continue;
            if($order['status']!=='تحویل شد' || !empty($order['deleted']) || empty($order['id']) ||
               count($keys)!==(int)$item['qty'] || gp_integrity_product($item['product'])!==$old)
                throw new RuntimeException('unexpected_line');
            foreach($keys as $sn) {
                if($sn==='' || isset($covered[$sn]) || count($inventory[$sn]??[])!==1 ||
                   ($items[$sn]??[])!==[$new]) throw new RuntimeException('ambiguous_serial');
                $row=$state['inventory'][$inventory[$sn][0]];
                if((int)($row['warehouse_id']??-1)!==0 || (int)$row['order_id']!==(int)$order['id'] ||
                   (!empty($row['order_number']) && (string)$row['order_number']!==(string)$order['number']) ||
                   gp_integrity_product($row['product'])!==$new) throw new RuntimeException('inventory_conflict');
                $covered[$sn]=true;
            }
            $changes[]=[$idx,$j,$row["product"]];
            $state['orders'][$idx]['exit_items'][$j]['product']=$row['product'];
            $orders[$idx]=true;
            $lines++;
        }
    }
    if(array_diff_key($protected,$covered)) throw new RuntimeException('incomplete_coverage');
    foreach($codes as $code) if(!gp_preswitch_allocated_carton_integrity($state,$code)['ok'])
        throw new RuntimeException('integrity_failed');
    return ['orders'=>count($orders),'lines'=>$lines,'units'=>count($covered),'verified_cartons'=>count($codes)];
}
