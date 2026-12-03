<?php
declare(strict_types=1);

require_once __DIR__.'/../lib/order-pricing-hours.php';
foreach (['09:59'=>'2027-01-01','10:00'=>null,'17:59'=>null,'18:00'=>'2027-01-01'] as $time=>$expected) {
    $instant = new DateTimeImmutable("2026-12-31 $time", new DateTimeZone('Asia/Tehran'));
    if (GpOrderPricingHours::deferredDate($instant->setTimezone(new DateTimeZone('UTC'))) !== $expected) {
        throw new LogicException("Unexpected price date at $time");
    }
}
echo "Pricing window and rollover passed.\n";
require_once __DIR__.'/../lib/credit-checkout.php';
$order = ['customer_id'=>7,'approval_status'=>'در انتظار تأیید','status'=>'در انتظار تأیید سفارش','estimated_total'=>100,
    'deferred_pricing_date'=>'2027-01-01','agent_settlement_review'=>['status'=>'staff_review']];
try {
    (new GpCreditCheckout())->prepareApproval($order,100);
    throw new LogicException('Deferred quote approved without customer confirmation');
} catch (DomainException $error) {
    if ($error->getCode() !== 409) throw $error;
}
echo "Deferred approval guard passed.\n";
