<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/native-order-flow.php';
require_once __DIR__.'/../lib/credit-checkout.php';
require_once __DIR__.'/../lib/order-wallet.php';
require_once __DIR__.'/../lib/customer-credit.php';

function mustReject(callable $fn): void {
    try { $fn(); } catch (DomainException | InvalidArgumentException $expected) { return; }
    throw new RuntimeException('Invalid settlement accepted');
}
$flow = new GpCustomerOrderFlow(['maximum_quantity'=>200,'serial_tier_threshold'=>50,'credit_commitment'=>'terms']);
$checkout = new GpCreditCheckout();
$wallet = new GpOrderWallet();
foreach ([[0,50,30,20],[0,70,30,0],[0,80,0,20],[10,40,30,20]] as [$cash,$check,$credit,$funds]) {
    $parts = ['split'=>true, 'terms_accepted'=>true, 'commitment_sha256'=>hash('sha256','terms')];
    foreach (['cash'=>$cash,'check'=>$check,'credit'=>$credit,'wallet'=>$funds] as $key=>$amount) {
        $parts[$key.'_amount']=$amount;
        $parts[$key.'_enabled']=$amount>0;
    }
    $request = ['settlement_details'=>$parts,'requested_payment_method'=>'mixed','invoice_type'=>'رسمی',
        'items'=>[['product'=>'Test','price_key'=>'serial_1_50','qty'=>1]]];
    $flow->validateRequest($request);
    $order = ['id'=>1,'customer_id'=>2,'number'=>'fixture','estimated_total'=>100,
        'requested_payment_method'=>'mixed','native_settlement'=>$parts];
    $checkout->initialize($order,null,$funds);
    if ($order['credit_checkout'] !== ['cash_required'=>$cash,'credit_reserved'=>$credit,'wallet_reserved'=>$funds]
        || (new GpCreditModel())->amount($order) !== $credit) throw new RuntimeException('Wrong reservation');
    if ($cash) mustReject(fn()=> $checkout->assertApproval($order,100));
    if ($funds) {
        mustReject(fn()=> $wallet->assertReservation([], $order));
        $state=['customer_wallet'=>[2=>[['amount'=>20]]]];
        $wallet->purchase($state,$order,'fixture');
        $wallet->purchase($state,$order,'fixture');
        if ($wallet->read($state,2)['balance'] !== 0) throw new RuntimeException('Wallet debit mismatch');
        $bad=$request;
        $bad['settlement_details']['wallet_enabled']=false;
        mustReject(fn()=> $flow->validateRequest($bad));
    }
    if ($credit) {
        $bad=$request;
        $bad['settlement_details']['terms_accepted']=false;
        mustReject(fn()=> $flow->validateRequest($bad));
    }
    foreach ([99,101] as $wrong) {
        $invalid=$order;
        $invalid['estimated_total']=$wrong;
        mustReject(static function () use ($checkout,$invalid,$funds) { $checkout->initialize($invalid,null,$funds); });
    }
}
echo "Combined cheque fixtures passed\n";
