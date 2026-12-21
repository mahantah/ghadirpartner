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
