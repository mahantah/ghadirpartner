<?php
declare(strict_types=1);
if(!is_file(dirname(__DIR__).'/fixture-only'))exit(1);
function fail($msg,$status=400){throw new DomainException($msg,$status);}
function check($ok){if(!$ok)throw new RuntimeException('check failed');}
function rejected($test,$status=422){
    try{$test();}catch(DomainException $e){check($e->getCode()===$status);return;}
    throw new RuntimeException('missing validation');
}
$p='';
require dirname(__DIR__).'/lib/warehouse-intake.php';
require dirname(__DIR__).'/lib/warehouse-intake-report.php';
foreach(['رول','کیف','باتری'] as $name){
    $s=['products'=>[['name'=>$name,'serial_required'=>false,'stock'=>0,'price'=>12],['name'=>'POS','serial_required'=>true]]];
    $a=['name'=>$name,'amount'=>13,'expected'=>0,'mode'=>'add'];
    check(GpIntake::change($s,$a)['stock']===13);
    rejected(fn()=>GpIntake::change($s,$a),409);
    rejected(fn()=>GpIntake::change($s,['name'=>'POS']+$a));
    rejected(fn()=>GpIntake::change($s,['amount'=>-1]+$a));
    check(GpIntake::change($s,['mode'=>'set','amount'=>0,'expected'=>13]+$a)['stock']===0);
    check($s['products'][0]['price']===12);
}
rejected(fn()=>GpIntake::checkSupplier(''));
rejected(fn()=>GpIntake::checkSupplier('unknown'));
GpIntake::directory(GpIntake::name(' شرکت یک '));
check(GpIntake::directory('شرکت یک')===['شرکت یک']);
GpIntake::checkSupplier('شرکت یک');
$r=new GpIntakeReport();
$rows=[['to_warehouse_id'=>1,'product'=>'A-12','created_at'=>'2026-01-02','qty'=>2,'serials'=>['X1','X2']],
['to_warehouse_id'=>2,'product'=>'other','created_at'=>'2026-01-02','qty'=>30]];
$inv=[['product'=>'A-12','serial'=>'X1','carton_id'=>1],['product'=>'A-12','serial'=>'X2','supplier'=>'دو']];
$boxes=[['id'=>1,'supplier'=>'شرکت یک']];
foreach(['شرکت','a-۱۲','x۲',''] as $query){
    $days=$r->receipts($rows,null,null,$inv,$boxes,$query)['days'];
    check(count($days)===1 && $days[0]['models'][0]['quantity']===2 && count($days[0]['models'][0]['suppliers'])===2);
}
check($r->receipts($rows,null,null,$inv,$boxes,'other')['days']===[]);
check($r->receipts($rows,'2026-01-02','A-12',$inv,$boxes)['serial_details'][0]['suppliers']===['شرکت یک']);

$boxes=[['product'=>'a-۱۲','serials'=>[' x1 '],'supplier'=>'Alpha'],
        ['product'=>'other','serials'=>['X2'],'supplier'=>'Beta']];
$detail=$r->receipts($rows,'2026-01-02','A-12',[],$boxes)['serial_details'];
check($detail[0]['suppliers']===['Alpha'] && $detail[1]['suppliers']===[]);
check($r->receipts($rows,null,null,[],$boxes,'Alpha')['days'][0]['models'][0]['quantity']===2);
$boxes[]=['product'=>'A-12','serials'=>['X1'],'supplier'=>'Conflict'];
check($r->receipts($rows,null,null,[],$boxes)['days'][0]['models'][0]['suppliers']===[]);
$rows[0]['supplier']='Original';
check($r->receipts($rows,null,null,$inv,$boxes)['days'][0]['models'][0]['suppliers']===['Original']);
