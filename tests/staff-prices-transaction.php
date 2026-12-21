<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/staff-prices.php';
require_once __DIR__.'/../lib/invoice-link.php';

final class PricingResponse extends RuntimeException {}
function fail(string $message, int $status): void { throw new PricingResponse($message, $status); }

$name = 'Fixture D600';
$state = ['orders'=>[], 'customers'=>[['id'=>45,'price_groups'=>['agent']]],
    'products'=>[['name'=>$name, 'prices'=>['sales_agent'=>46500000]]]];
$input = ['customer_id'=>45, 'staff_cash'=>true,'items'=>[
    ['product'=>$name,'qty'=>1,'price_key'=>'sales_agent','quoted_unit'=>46500000],
]];
$create = static function(array &$s) use ($name): array {
    $o=['id'=>count($s['orders'])+1,'customer_id'=>45,'number'=>'fixture','status'=>'ثبت شده','approval_status'=>'تأیید شده',
        'payment_status'=>'پرداخت نشده','payment_method'=>'','payment_details'=>[],
        'estimated_total'=>12000000,'approved_total'=>12000000,'items'=>[['product'=>$name,'qty'=>1,'serials'=>[]]]];
    $s['orders'][]=$o;
    return $o;
};
$transaction = static function(array $input) use (&$state,$create) {
    $working=$state;
    $result=staffPricingCallback($input,$create)($working);
    $state=$working;
    return $result;
};
$result=$transaction($input);
if ($result['approved_total']!==46500000 || $result['estimated_total']!==46500000 || count($state['orders'])!==1 ||
    GpInvoiceLink::amount($state['orders'][0])!==46500000) throw new LogicException('Wrong agent price');
$input['items'][0]['quoted_unit']++;
try {
    $transaction($input);
    throw new LogicException('Stale price accepted');
} catch(PricingResponse $e) {
    if ($e->getCode()!==422 || count($state['orders'])!==1) throw $e;
}
$input['items']=[['product'=>$name,'qty'=>1]];
$input['manual_total']=46500001;
$transaction($input);
if (GpInvoiceLink::amount($state['orders'][1])!==46500001) throw new LogicException('Manual price');
$invoice = $state['orders'][0];
if (GpInvoiceLink::prepare($invoice)!==46500000) throw new LogicException('Link amount');
foreach ([['staff_cash_at_creation'=>false],['approved_total'=>123],['approved_at'=>'later'],
    ['payment_status'=>'تسویه کامل'],['approval_status'=>'رد شده']] as $change) {
    if (GpInvoiceLink::amount($change+$invoice) || (new GpIranKishOrderPayment())->payable($change+$invoice)) {
        throw new LogicException('Ineligible order');
    }
}
echo "Agent cash invoice, stale price rollback and manual total passed.";

$key = openssl_pkey_new(['private_key_bits'=>2048]);
$client = new GpIranKishWalletClient([
    'gateway'=>'https://ikc.shaparak.ir', 'terminal_id'=>'02000001','acceptor_id'=>'992180000000001',
    'pass_phrase'=>'001122334455AABB','public_key'=>openssl_pkey_get_details($key)['key'],
    'purchase_suffix'=>'00','rsa_padding'=>'pkcs1','callback'=>'https://example.test/callback',
    'max_rials'=>999999999999,'token_lifetime_seconds'=>600,
],static function($path,$payload) {
    if ($payload['request']['amount']!==465000000) throw new LogicException('Wrong bank amount');
    return ['status'=>true,'responseCode'=>'00','result'=>['token'=>'fixture']];
});
$db = static function($write,$fn) use (&$state) {
    $copy=json_decode(json_encode($state),true);
    $response=$fn($copy);
    if ($write) $state=$copy;
    return $response;
};
$gateway = new GpIranKishWallet($client,$db);
$state['orders'][0]['status']='در حال آماده سازی';
$attempt=$gateway->startOrder(45,1,'2026-12-21',true);
$state['orders'][0]['status']='ارسال شد';
if (($gateway->orderLaunch($attempt['id'])['token']??null)!=='fixture') throw new LogicException('Launch');
echo " Invoice launch passed.";

require_once __DIR__.'/../lib/order-edit-review.php';
function idx($rows,$id) {return array_search($id,array_column($rows,'id'),true);}
function now() {return '2026-12-21';}
function hist(&$order,$user,$message) {$order['history'][]=$message;}
function db($write,$fn) {global $db; return $db($write,$fn);}
$edit = static function(array &$s) {
    $s['orders'][1]['estimated_total']=5;
    $s['orders'][1]['items'][0]['qty']=2;
    return $s['orders'][1];
};
$request=['id'=>2,'customer_id'=>45,'staff_cash'=>true,'staff_priced'=>true,'prior_total'=>46500001,
    'items'=>[['product'=>$name,'qty'=>2,'price_key'=>'sales_agent','quoted_unit'=>46500000]]];
$actor=['username'=>'fixture'];
$changed=gp_staff_order_edit_transaction($request,$actor,$edit);
if ($changed['approved_total']!==93000000 || GpInvoiceLink::amount($state['orders'][1])!==93000000
    || isset($changed['staff_manual_invoice'])) throw new LogicException('Edited tier');
foreach ([$request, array_replace($request,['id'=>1,'prior_total'=>46500000])] as $locked) {
    try {
        gp_staff_order_edit_transaction($locked,$actor,$edit);
        throw new LogicException('Stale edit or active payment accepted');
    } catch(PricingResponse $error) {if ($error->getCode()!==409) throw $error;}
}
$request['prior_total']=93000000;
unset($request['items'][0]['price_key']);
$request['manual_total']=95000000;
$changed=gp_staff_order_edit_transaction($request,$actor,$edit);
if ($changed['approved_total']!==95000000 || GpInvoiceLink::amount($state['orders'][1])!==95000000) throw new LogicException('Edited manual amount');
echo " Price edits and payment locks passed.";
