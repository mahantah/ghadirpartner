<?php
require __DIR__.'/exit-check.php';
$m=['product'=>'H9 PRO','created_at'=>'2026-12-08','type'=>'sale_out','qty'=>2,'order_id'=>1,'serials'=>['a','b']];
$o=['id'=>1,'shipment_batches'=>[['at'=>'2026-12-08','items'=>[['product'=>'H9 PRO','serials'=>['a','c']]]]]];
$s=['orders'=>[$o],'warehouse_movements'=>[$m,['created_at'=>'2026-12-23']+$m,['type'=>'move','from_warehouse_id'=>1,'to_warehouse_id'=>2]+$m]];
$a=exit_aggregate($s);
if($a['serial_mismatches']!==0||$a['missing']||$a['totals']['transfer']!==2)throw new Exception('serial or transfer');
$indexed=gp_sales_index([['id'=>2]+$m,['id'=>2]+$m,['type'=>'transfer']+$m]);
$rows=gp_exit_report_events_v40(['gp_sales_by_order'=>$indexed],$o);
if(count($rows)!==1||count($rows[0]['items'])!==1||$rows[0]['items'][0]['serials']!==['a','b'])throw new Exception('authoritative sale records');
$s['orders']=[];
$a=exit_aggregate($s);
if($a['missing']!==2||$a['totals']['unlinked']!==2||$a['h9']['2026-12-08']['sale']!==2)throw new Exception('missing');
$sample=['orders'=>[],'warehouse_movements'=>[]];
foreach([13=>2,14=>5,15=>5,16=>6,19=>2,20=>22,21=>10,22=>15] as $day=>$qty){
    $sample['orders'][]=['id'=>$day,'updated_at'=>'2026-12-29'];
    $sample['warehouse_movements'][]=['id'=>$day,'order_id'=>$day,'qty'=>$qty,'serials'=>range(1,$qty),'created_at'=>'2026-12-'.$day]+$m;
}
$a=exit_aggregate($sample);
if($a['missing']||$a['excess']||$a['serial_mismatches']||$a['totals']['report']!==67)throw new Exception('daily reconciliation');
echo 'OK';
