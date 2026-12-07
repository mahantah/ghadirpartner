<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/order-intake.php';
$service = new GpOrderIntake((new GpOrderIntakePolicyRepository(__DIR__.'/../config/order-intake.yaml'))->load());
foreach (['08:59:59'=>false,'09:00:00'=>true,'17:59:59'=>true,'18:00:00'=>false,'23:59:59'=>false] as $time=>$expected) {
    $date = new DateTimeImmutable('2026-12-07 '.$time, new DateTimeZone('Asia/Tehran'));
    if ($service->status([], $date)['prices_current'] !== $expected) throw new RuntimeException('Invalid price boundary '.$time);
    if ($service->status([], $date->setTimezone(new DateTimeZone('UTC')))['prices_current'] !== $expected) throw new RuntimeException('Wrong time zone');
}
$state = ['orders'=>[['id'=>1]],'settings'=>['sender_name'=>'fixture']];
$service->setEnabled($state, false, 'fixture-admin', 'fixture-date');
try { $service->assertOpen($state); throw new RuntimeException('Closed intake accepted'); }
catch (DomainException $error) { if ($error->getCode() !== 409) throw $error; }
$service->setEnabled($state, true, 'fixture-admin', 'fixture-date');
$service->assertOpen($state);
if ($state['orders'] !== [['id'=>1]] || $state['settings']['sender_name'] !== 'fixture') throw new RuntimeException('Unrelated state changed');
echo "Order intake policy passed\n";
