<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/warehouse-operations.php';
require_once __DIR__.'/../lib/order-display.php';
function labelAssert(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
$moves=[
 ['product'=>'A','created_at'=>'2026-12-01 10:00:00','from_warehouse_id'=>0,'to_warehouse_id'=>1,'qty'=>2,'serials'=>['S1','S2']],
 ['product'=>'A','created_at'=>'2026-12-01 11:00:00','from_warehouse_id'=>2,'to_warehouse_id'=>1,'qty'=>1,'serials'=>['S3']],
 ['product'=>'A','created_at'=>'2026-12-01 12:00:00','from_warehouse_id'=>0,'to_warehouse_id'=>1,'qty'=>1,'serials'=>['UNKNOWN']],
 ['product'=>'B','supplier'=>'تأمین‌کننده ثبت‌شده','created_at'=>'2026-12-01 13:00:00','from_warehouse_id'=>0,'to_warehouse_id'=>1,'qty'=>1,'serials'=>['S1']],
 ['product'=>'A','created_at'=>'2026-12-01 14:00:00','from_warehouse_id'=>1,'to_warehouse_id'=>2,'qty'=>99,'serials'=>['EXCLUDED']],
];
$inventory=[['product'=>'A','serial'=>'s1','supplier'=>'شرکت اول'],['product'=>'A','serial'=>'S2','carton_id'=>7],['product'=>'A','serial'=>'S3','supplier'=>'شرکت اول'],['product'=>'B','serial'=>'S1','supplier'=>'نام فعلی']];
$cartons=[['id'=>7,'supplier'=>'شرکت دوم']];
$before=serialize([$moves,$inventory,$cartons]);
$service=new GpWarehouseOperations();
$view=$service->receipts($moves,null,null,$inventory,$cartons);
labelAssert($view['days'][0]['models'][0]['quantity']===4,'Preserve received quantity and filters');
labelAssert(count($view['days'][0]['models'][0]['suppliers'])===2,'List both suppliers for a mixed-model receipt');
$detail=$service->receipts($moves,'2026-12-01','A',$inventory,$cartons);
labelAssert($detail['serials']===['S1','S2','S3','UNKNOWN'],'Preserve lazy serial order');
labelAssert($detail['serial_details'][1]['suppliers']===['شرکت دوم'],'Resolve carton supplier');
labelAssert($detail['serial_details'][3]['suppliers']===[],'Never invent missing suppliers');
$b=$service->receipts($moves,'2026-12-01','B',$inventory,$cartons);
labelAssert($b['serial_details'][0]['suppliers']===['تأمین‌کننده ثبت‌شده'],'Prefer recorded receipt supplier and scope by model');
labelAssert(serialize([$moves,$inventory,$cartons])===$before,'Receipt report is read-only');
$order=['id'=>9,'customer_id'=>2,'payment_status'=>'پرداخت نشده','approval_status'=>'در انتظار تأیید','credit_checkout'=>['wallet_reserved'=>200]];
$original=$order;
$view=GpOrderDisplay::decorate($order,[]);
labelAssert($view['wallet_payment']===['paid'=>0,'reserved'=>200],'A reservation is not a payment');
labelAssert($view['payment_status']==='پرداخت نشده' && $order===$original,'Never change financial status or the order');
$order['approval_status']='تأیید شده';
$state=['customer_wallet'=>[2=>[
 ['order_id'=>9,'source'=>'order_purchase','amount'=>-200],
 ['order_id'=>9,'source'=>'credit_repayment','amount'=>-30],
 ['order_id'=>10,'source'=>'order_purchase','amount'=>-900],
 ['order_id'=>9,'source'=>'manual_credit','amount'=>-500],
],3=>[['order_id'=>9,'source'=>'order_purchase','amount'=>-999]]]];
$before=serialize([$order,$state]);
$view=GpOrderDisplay::decorate($order,$state);
labelAssert($view['wallet_payment']===['paid'=>230,'reserved'=>0],'Use only this customer and order audited wallet debits');
labelAssert($view['payment_status']==='پرداخت نشده','Display does not authorize settlement or dispatch');
labelAssert(serialize([$order,$state])===$before,'Wallet projection is read-only');
echo "PASS: supplier provenance, unchanged receipt quantities, exact wallet debits and separate reservations\n";
