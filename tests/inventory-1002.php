<?php
require dirname(__DIR__).'/scripts/inventory-1002.php';
$line=['product'=>'TEST','qty'=>3,'unit_price'=>123,'serials'=>['001','002','003']];
$base=['number'=>'000088','customer_id'=>77,'status'=>'ارسال شد','items'=>[$line],'id'=>88,'partial_exit'=>true,'exit_items'=>[['product'=>'TEST','serials'=>['001','002']]],'returns'=>[['serials'=>['002']]]];
$s=['customers'=>[['id'=>1002,'username'=>'1002','code'=>'999'],['id'=>77,'code'=>'1002']],'products'=>[['name'=>'TEST','serial_required'=>true,'prices'=>['panel_cash'=>123]]],'orders'=>[$base,['customer_id'=>1002]+$base,['status'=>'لغو شد']+$base,['return_status'=>'مرجوع کامل']+$base,['status'=>'آماده ارسال']+$base]];
$a=gp1002_project($s);
if(count($a['orders'])!==1||$a['orders'][0]['items'][0]['serials']!==['001']||$a['customer']['id']!=='77')throw new Exception();
foreach(['01002','1002 ','۱۰۰۲','1002.0',null] as $bad){
    $s['customers'][1]['code']=$bad;
    try{gp1002_project($s);throw new Exception();}catch(DomainException $e){}
}
$s['customers'][1]['code']='1002';$s['customers'][]=['id'=>99,'code'=>1002];
try{gp1002_project($s);throw new Exception();}catch(DomainException $e){}
if($a['orders'][0]['invoice_number']!=='000088'||gp1002_auth('Bearer '.str_repeat('c',64)))throw new Exception();
$s['customers']=[['id'=>77,'code'=>1002,'mobile'=>'private']];
$s['orders']=[['partial_exit'=>false,'wallet'=>'private','items'=>[['serials'=>['00001','00002'],'note'=>'private']+$line]]+$base];
$a=gp1002_project($s);
if(strpos(json_encode($a),'private')!==false||$a['orders'][0]['items'][0]['serials']!==['00001','00002'])throw new Exception();
$s['orders'][]=['customer_id'=>99,'id'=>987]+$base;
foreach([['deleted'=>true],['deleted'=>'1'],['active'=>0],['active'=>false]] as $flags){
    $s['customers']=[['id'=>99,'code'=>'1002']+$flags,['id'=>77,'code'=>1002,'active'=>true]];
    $a=gp1002_project($s);
    if($a['customer']['id']!=='77'||count($a['orders'])!==1||$a['orders'][0]['id']!=='88')throw new Exception('scope');
    $s['customers'][1]['active']=false;
    try{gp1002_project($s);throw new Exception();}catch(DomainException $e){if($e->getMessage()!=='code_inactive')throw $e;}
}
$s['customers']=[['id'=>77,'code'=>1002],['id'=>77,'code'=>1002,'deleted'=>true]];
try{gp1002_project($s);throw new Exception();}catch(DomainException $e){if($e->getMessage()!=='ambiguous_id')throw $e;}
echo 'Partner contract passed';
