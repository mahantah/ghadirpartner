<?php
declare(strict_types=1);

$p = '/fixture';
require __DIR__.'/../lib/invoice-link-route.php';
require_once __DIR__.'/../lib/invoice-link.php';
$invoice = ['id'=>74, 'customer_id'=>5, 'status'=>'ثبت شده', 'payment_status'=>'پرداخت نشده',
    'payment_method'=>'نقدی', 'estimated_total'=>250];
foreach ([
    ['estimated_total'=>0], ['approved_at'=>'2026'], ['deleted'=>true], ['customer_id'=>0],
    ['payment_status'=>'تسویه کامل'], ['payment_method'=>'mixed'], ['native_settlement'=>['wallet_amount'=>1]],
    ['order_receipt_reviews'=>[['status'=>'approved','amount'=>10]]], ['invoice_amendment'=>['total'=>99]],
    ['irankish_order_payment'=>['receipt'=>['amount'=>250]]], ['irankish_order_payment'=>['claim'=>'busy']],
] as $change) {
    if (GpInvoiceLink::amount($change + $invoice)) throw new LogicException('Unsafe invoice');
}
GpInvoiceLink::prepare($invoice);
$invoice['irankish_order_payment']['attempt'] = $key = str_repeat('a',20);
$state = ['orders'=>[$invoice], 'irankish_wallet_payments'=>[$key=>[
    'id'=>$key,'customer_id'=>5,'order_id'=>74,'token'=>'fixture','amount'=>250,'expires_at'=>time()+600,
]]];
$database = static function(bool $write, Closure $fn) use (&$state) {return $fn($state);};
$client = new GpIranKishWalletClient(['gateway'=>'https://ikc.shaparak.ir', 'terminal_id'=>'02000001', 'pass_phrase'=>'001122334455AABB'], static function() {
    return ['status'=>true, 'responseCode'=>'00','result'=>[]];
});
$service = new GpIranKishWallet($client,$database);
if (!$service->orderLaunch($key)) throw new LogicException('Launch failed');
if ($service->startOrder(5,74,'2026-12-21',true)['id'] !== $key) throw new LogicException('Duplicate attempt');
$state['orders'][0]['estimated_total'] = 300;
if ($service->orderLaunch($key)) throw new LogicException('Stale link');
$state['orders'][0] = $invoice;
$state['irankish_wallet_payments'][$key]['expires_at'] = time()-1;
if ($service->orderLaunch($key)) throw new LogicException('Expired link');
echo "Invoice restrictions, reuse, stale amount and expiry passed.";
