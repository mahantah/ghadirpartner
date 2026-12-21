<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/staff-prices.php';
$state = ['customers'=>[['id'=>4,'price_groups'=>['panel','serial']]],
    'products'=>[['name'=>'V77','prices'=>['panel_cash'=>100,'panel_7d'=>120,'sales_agent'=>50,'serial_1_50'=>65,'serial_51_200'=>60]]]];
$catalog = StaffPrices::catalog($state,4);
if (isset($catalog['V77']['sales_agent'])) throw new Exception('access');
foreach ([['panel_cash',2,100,true],['panel_7d',3,120,true],['panel_cash',2,1,false],['sales_agent',2,50,false],
    ['serial_1_50',50,65,true],['serial_1_50',51,65,false],['serial_51_200',51,60,true],['serial_51_200',201,60,false]] as [$key,$qty,$unit,$ok]) {
    $order = ['customer_id'=>4,'items'=>[['product'=>'V77','qty'=>$qty,'serials'=>[]]]];
    $request = ['customer_id'=>4,'items'=>[['product'=>'V77','qty'=>$qty,'price_key'=>$key,'quoted_unit'=>$unit]]];
    try { StaffPrices::apply($state,$order,$request); }
    catch (DomainException $e) { if ($ok) throw $e; continue; }
    if (!$ok || $order['estimated_total']!==$qty*$unit || !isset($order['items'][0]['serials'])) throw new Exception('price');
}
require_once __DIR__.'/../lib/invoice-link.php';
$order = ['customer_id'=>4,'items'=>[['product'=>'V77','qty'=>2]],'status'=>'ثبت شده','payment_status'=>'پرداخت نشده'];
StaffPrices::apply($state,$order,['customer_id'=>4,'staff_cash'=>true,'items'=>[
    ['product'=>'V77','qty'=>2,'price_key'=>'panel_cash','quoted_unit'=>100]
]]);
if (GpInvoiceLink::prepare($order)!==200) throw new Exception('Invoice total');
$order['items'][0]['qty'] = 3;
if (GpInvoiceLink::amount($order)!==0) throw new Exception('Stale invoice');
echo "Staff pricing and invoice passed";
require_once __DIR__.'/../lib/invoice-message.php';
function is_customer_user($user) {return $user['type']==='customer';}
function clean_mobile($mobile) {return '';}
$state['users']=[['customer_id'=>4,'active'=>true,'type'=>'customer'],['customer_id'=>9,'active'=>true,'type'=>'customer']];
$state['customers'][]=['id'=>9];
$base=['id'=>71,'number'=>'T71','customer_id'=>4,'items'=>[['product'=>'V77','qty'=>2]],'status'=>'ثبت شده','payment_status'=>'پرداخت نشده'];
$data=['customer_id'=>4,'staff_cash'=>true,'items'=>$base['items']];
foreach ([0,-10,0.5,'1000',9007199254740992] as $bad) {
    $order=$base;
    try { StaffPrices::apply($state,$order,$data+['manual_total'=>$bad]); }
    catch(DomainException $e) {continue;}
    throw new Exception('Invalid amount accepted');
}
$order=$base;
StaffPrices::apply($state,$order,$data+['manual_total'=>15500001]);
if (GpInvoiceLink::prepare($order)!==15500001) throw new Exception('Manual total changed');
$key=str_repeat('c',20);
$order['irankish_order_payment']['attempt']=$key;
$state['orders']=[$order];
$state['irankish_wallet_payments'][$key]=['amount'=>15500001,'order_id'=>71,'customer_id'=>4,'token'=>'fixture','expires_at'=>time()+60];
$now='2026-12-21';
if (sendInvoiceMessage($state,71,$key,3,$now)['duplicate'] || !sendInvoiceMessage($state,71,$key,3,$now)['duplicate']) throw new Exception('Duplicate');
$service=new GpPortalMessages(json_decode(file_get_contents(__DIR__.'/../config/portal-messages.yaml'),true));
$messages=$service->inbox($state,4);
if (count($messages)!==1 || $messages[0]['kind']!=='order' || $messages[0]['order_id']!==71 || $service->inbox($state,9)) throw new Exception('Wrong recipient');
$state['orders'][0]['items'][0]['qty']=3;
try {sendInvoiceMessage($state,71,$key,3,$now); throw new Exception('Stale invoice');} catch(DomainException $e) {}
echo " Manual total, recipient, duplicate and stale checks passed.";
