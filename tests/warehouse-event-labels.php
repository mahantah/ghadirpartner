<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/warehouse-intake-report.php';
function assertEvent($ok){if(!$ok)throw new RuntimeException('Unexpected warehouse label');}
$order=['id'=>3,'number'=>'GHP-000003','returns'=>[
    ['serials'=>['A'],'reason'=>'بدنه','operation'=>'exchange','request_id'=>'req'],
    ['serials'=>['B'],'reason'=>'انصراف','operation'=>'return_only']],
    'exchanges'=>[['movement_ids'=>[42],'request_id'=>'req','new_serials'=>['C'],'at'=>'2026-03-05','returned_serials_replaced'=>['A']]]];
$common=['product'=>'Demo','created_at'=>'2026-03-01','to_warehouse_id'=>1];
$rows=[['type'=>'receipt','serials'=>['Z']]+$common,
    ['type'=>'return','order_id'=>3,'serials'=>['a','B']]+$common];
$report=new GpIntakeReport();
$results=$report->receipts($rows,null,null,[],[],'۰۰۰۰۰۳',[$order]);
$row=$results['days'][0]['models'][0];
assertEvent($row['quantity']===3 && array_column($row['operations'],'kind')===['exchange_in','return']);
assertEvent(array_column($row['operations'],'qty')===[1,1]);
$details=$report->receipts($rows,'2026-03-01','Demo',[],[],'',[$order])['serial_details'];
assertEvent(!isset($details[0]['operation']) && $details[1]['operation']['note']==='بدنه' && $details[2]['operation']['note']==='انصراف');
$idx=GpWarehouseLabels::index($order);
$original=GpWarehouseLabels::outgoing($idx,['serials'=>['A','B','Z']],'2026-02-01',3);
assertEvent(array_column($original,'kind')===['later_exchange','later_return']);
$replacement=GpWarehouseLabels::outgoing($idx,['movement_id'=>42,'serials'=>['C']],'2026-03-05',1);
assertEvent($replacement===[['kind'=>'exchange_out','note'=>'بدنه','qty'=>1]]);
assertEvent(!GpWarehouseLabels::outgoing($idx,['serials'=>['C']],'2026-01-01',1));
assertEvent(!GpWarehouseLabels::outgoing(GpWarehouseLabels::index([]),['serials'=>['A']],'',1));
