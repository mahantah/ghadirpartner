<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/offer-product-scope.php';
function checkQty($condition) { if (!$condition) throw new LogicException('Failed at '.debug_backtrace()[0]['line']); }
$offer=['id'=>9,'products'=>['A'],'discount_type'=>'percent','discount_value'=>10,'quantity_above'=>100,'max_uses'=>1];
foreach ([99,100,101] as $qty) {
    $items=[['product'=>'A','qty'=>90,'line_total'=>900],['product'=>'B','qty'=>$qty-90,'line_total'=>100]];
    checkQty(GpOfferProductScope::discount($offer,$items)===($qty>100?90:0));
}
checkQty(GpOfferProductScope::discount(['discount_type'=>'amount','discount_value'=>3000]+$offer,$items)===900);
checkQty(GpOfferRedemption::policy([], $offer)===['quantity_above'=>100,'one_time_per_customer'=>true]);
foreach ([-1,3.2,'23',null] as $q) {
    try { GpOfferRedemption::policy(['quantity_above'=>$q],[]); throw new LogicException('Invalid threshold accepted'); }
    catch (InvalidArgumentException $e) {}
}
$headers=['HTTP_USER_AGENT'=>'GhadirPartnerNative/5.59'];
checkQty(GpOfferProductScope::visibleToClient([$offer],$headers)===[]);
checkQty(GpOfferProductScope::visibleToClient([$offer],$headers+['HTTP_X_GHADIR_OFFER_QUANTITY'=>'1'])===[$offer]);
$state=['orders'=>[['id'=>11,'number'=>'000011','created_by'=>'fixture-user','customer_id'=>2,'offer_id'=>9,'created_at'=>'2026-10-10 12:40:00']],
    'special_offers'=>[$offer],
    'customers'=>[['id'=>2,'name'=>'fixture','mobile'=>'private']],
    'offer_usages'=>[['offer_id'=>9,'customer_id'=>2,'order_id'=>11,'used_at'=>'2026-10-10 12:41:00']]];
checkQty(GpOfferRedemption::used($state,9,2));
checkQty(!GpOfferRedemption::used($state,9,2,11));
checkQty(!GpOfferRedemption::used($state,9,3));
checkQty(!GpOfferRedemption::used($state,10,2));
foreach ([0,1] as $cap) {
    $testOffer = ['max_uses'=>$cap]+$offer;
    checkQty(GpOfferProductScope::limit($testOffer)===0);
    $snapshot = $state;
    foreach ([3,4] as $next) {
        checkQty(!GpOfferProductScope::exhausted($snapshot,$testOffer));
        checkQty(GpOfferRedemption::used($snapshot,9,2));
        checkQty(!GpOfferRedemption::used($snapshot,9,$next));
        $snapshot['orders'][]=['id'=>20+$next,'customer_id'=>$next,'offer_id'=>9];
        checkQty(GpOfferRedemption::used($snapshot,9,$next));
    }
    checkQty(!GpOfferProductScope::exhausted($snapshot,$testOffer));
    checkQty(GpOfferProductScope::exhausted($snapshot,['max_uses'=>3]+$offer));
    checkQty(count(GpOfferRedemption::report($snapshot,9))===3);
}
checkQty(!GpOfferProductScope::exhausted($state,$offer,11));
checkQty(GpOfferRedemption::report($state,9)===[['username'=>'fixture-user','customer_id'=>2,'customer'=>'fixture','number'=>'000011','at'=>'2026-10-10 12:41:00']]);
unset($state['offer_usages']);
checkQty(GpOfferRedemption::used($state,9,2));
checkQty(GpOfferRedemption::report($state,9)[0]['at']==='2026-10-10 12:40:00');
function auth(){return ['roles'=>[$GLOBALS['role']]];}
function is_customer_user($actor){return in_array('customer',$actor['roles'],true);}
function fail($msg,$code){throw new DomainException('rejected',$code);}
function out($data){$GLOBALS['report']=$data;}
function db($write,$read){checkQty(!$write);return $read($GLOBALS['state']);}
$_GET=['usage_offer_id'=>'9'];
$role='finance';
include __DIR__.'/../lib/offer-usage-route.php';
checkQty(count($report['usages'])===1);
foreach(['customer','viewer'] as $role) {
    try { include __DIR__.'/../lib/offer-usage-route.php'; throw new LogicException('Report leak'); }
    catch (DomainException $error) {checkQty($error->getCode()===403);}
}
echo 'PASS: quantity boundaries, scope, per-customer use, revisions, history and report access';
