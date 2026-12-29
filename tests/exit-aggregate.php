<?php
require __DIR__.'/exit-check.php';
$m=['product'=>'H9 PRO','created_at'=>'2026-12-08','type'=>'sale_out','qty'=>2,'order_id'=>1,'serials'=>['a','b']];
$o=['id'=>1,'shipment_batches'=>[['at'=>'2026-12-08','items'=>[['product'=>'H9 PRO','serials'=>['a','c']]]]]];
$s=['orders'=>[$o],'warehouse_movements'=>[$m,['created_at'=>'2026-12-23']+$m,['type'=>'move','from_warehouse_id'=>1,'to_warehouse_id'=>2]+$m]];
$a=exit_aggregate($s);
if($a['serial_mismatches']!==2||$a['missing']||$a['totals']['transfer']!==2)throw new Exception('serial or transfer');
$s['orders']=[];
$a=exit_aggregate($s);
if($a['missing']!==2||$a['totals']['unlinked']!==2||$a['h9']['2026-12-08']['sale']!==2)throw new Exception('missing');
echo 'OK';
