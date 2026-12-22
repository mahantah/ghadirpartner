<?php
declare(strict_types=1);
ob_start();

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

$cashInvoice = [
    'id'=>999, 'customer_id'=>4, 'status'=>'ثبت شده', 'approval_status'=>'تأیید شده',
    'payment_status'=>'پرداخت نشده','requested_payment_method'=>'cash','staff_cash_at_creation'=>true,
    'estimated_total'=>'46500000','approved_total'=>46500000,'staff_invoice_total'=>'46500000',
    'items'=>[['product'=>'Fixture','qty'=>1,'unit_price'=>46500000,'price_key'=>'sales_agent']],
];
if (GpInvoiceLink::prepare($cashInvoice) !== 46500000 || !(new GpIranKishOrderPayment())->payable($cashInvoice))
    throw new LogicException('Equivalent decimal totals');
foreach (['046500000','46500000.0','4.65e7','46500000 ',true,46500000.5,'9999999999999999999'] as $bad) {
    if (GpInvoiceLink::amount(['estimated_total'=>$bad]+$cashInvoice)) throw new LogicException('Ambiguous amount');
}
foreach ([
    ['approved_total'=>44000000], ['payment_details'=>['reference'=>'fixture']],
    ['payment_status'=>'تسویه کامل'],['staff_cash_at_creation'=>false],
    ['items'=>[['unit_price'=>500,'qty'=>1,'price_key'=>'sales_agent']]],
    ['native_settlement'=>['wallet_amount'=>100]],
    ['irankish_order_payment'=>['claim'=>'in progress']],
] as $invalid) {
    if (!GpInvoiceLink::rejection($invalid+$cashInvoice) || GpInvoiceLink::amount($invalid+$cashInvoice)!==0)
        throw new LogicException('Invalid invoice accepted');
}
echo " Eligibility and exact decimal checks passed.";

function auth(){return ['roles'=>['finance']];}
function is_customer_user($user){return false;}
function input(){return ['order_id'=>999,($GLOBALS['action'] ?? 'check_only')=>true];}
function db($write,$read) {
    global $cashInvoice;
    if ($write) throw new LogicException('Unexpected write');
    return $read(['orders'=>[$cashInvoice]]);
}
function out($data){ $GLOBALS['inspection']=$data; }
function fail($message,$status){ throw new LogicException('Unexpected rejection '.$status); }
$p='/api/order-followup/invoice-link';
$m='POST';
$_SERVER['CONTENT_TYPE']='application/json';
$original=$cashInvoice;
include __DIR__.'/../lib/invoice-link-route.php';
if (!$inspection['eligible'] || $inspection['amount']!==46500000 || $cashInvoice!==$original) throw new LogicException('Read only check failed');
$cashInvoice['payment_status']='تسویه کامل';
include __DIR__.'/../lib/invoice-link-route.php';
if ($inspection['eligible'] || !$inspection['reason'] || $inspection['amount']!==0) throw new LogicException('Paid check');
echo " Read-only route passed.";


foreach (['در حال آماده سازی','در حال آماده‌سازی','آماده ارسال','ارسال شد','ارسال شده'] as $stage) {
    $cashInvoice = ['status'=>$stage]+$original;
    unset($cashInvoice['irankish_order_payment'],$cashInvoice['credit_checkout']);
    if (GpInvoiceLink::prepare($cashInvoice)!==46500000 || !(new GpIranKishOrderPayment())->payable($cashInvoice))
        throw new LogicException('Stage failed: '.$stage);
    include __DIR__.'/../lib/invoice-link-route.php';
    if (!$inspection['eligible']) throw new LogicException('Preview blocked');
    foreach ([['status'=>'لغو شد'],['status'=>'تحویل شد'],['returns'=>[['qty'=>1]]],['exchanges'=>[['qty'=>1]]],
        ['payment_status'=>'تسویه کامل'],['payment_status'=>'بیعانه'],['customer_credit_cancel'=>['at'=>'today']],
        ['native_settlement'=>['wallet_amount'=>100]],['staff_cash_at_creation'=>false],['approved_total'=>1]] as $bad) {
        $blocked=$bad+$cashInvoice;
        if (GpInvoiceLink::amount($blocked) || (new GpIranKishOrderPayment())->payable($blocked))
            throw new LogicException('Unsafe shipping stage payment');
    }
}
$cashInvoice['irankish_order_payment']['receipt']=['amount'=>46500000,'reference'=>'0000123456','at'=>'2026-12-21 12:13:14','token'=>'hidden'];
include __DIR__.'/../lib/invoice-link-route.php';
if (!$inspection['paid'] || $inspection['eligible'] || $inspection['receipt']!==['amount'=>46500000,'reference'=>'0000123456','at'=>'2026-12-21 12:13:14']
    || GpInvoiceLink::amount($cashInvoice) || (new GpIranKishOrderPayment())->payable($cashInvoice)) throw new LogicException('Receipt mismatch');
echo ' Shipping stages, return guards and verified receipt passed.';
$action='recheck';
include __DIR__.'/../lib/invoice-link-route.php';
if (empty($inspection['paid'])) throw new LogicException('Saved receipt recheck');
$cashInvoice=$original;
unset($cashInvoice['irankish_order_payment']);
include __DIR__.'/../lib/invoice-link-route.php';
if ($inspection['paid']!==false || empty($inspection['reason'])) throw new LogicException('Attempt missing');
ob_end_flush();
