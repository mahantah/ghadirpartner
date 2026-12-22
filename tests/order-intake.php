<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/order-intake.php';
$policy = (new GpOrderIntakePolicyRepository(__DIR__.'/../config/order-intake.yaml'))->load();
$service = new GpOrderIntake($policy);
foreach (['00:00:00','08:59:59','18:00:00','23:59:59'] as $clock) {
    $instant = new DateTimeImmutable('2026-12-07 '.$clock, new DateTimeZone('Asia/Tehran'));
    $service->assertOpen([], $instant);
    if (!$service->status([], $instant)['open_now'] || $service->status(['settings'=>['order_intake_enabled'=>false]], $instant)['open_now']) throw new LogicException('Temporary policy failed');
}
// Preserve regression coverage for restoring the original schedule.
$service = new GpOrderIntake(['opening_hour'=>9,'closing_hour'=>18]+$policy);
foreach (['08:59:59'=>false,'09:00:00'=>true,'17:59:59'=>true,'18:00:00'=>false,'23:59:59'=>false] as $time=>$expected) {
    $date = new DateTimeImmutable('2026-12-07 '.$time, new DateTimeZone('Asia/Tehran'));
    if ($service->status([], $date)['open_now'] !== $expected) throw new RuntimeException('Invalid intake boundary '.$time);
    try {
        $service->assertOpen([], $date->setTimezone(new DateTimeZone('UTC')));
        if (!$expected) throw new RuntimeException('Out-of-hours order allowed');
    } catch (DomainException $error) {
        if ($expected || $error->getCode() !== 409) throw $error;
    }
    if ($service->status([], $date)['prices_current'] !== $expected) throw new RuntimeException('Invalid price boundary '.$time);
    if ($service->status([], $date->setTimezone(new DateTimeZone('UTC')))['prices_current'] !== $expected) throw new RuntimeException('Wrong time zone');
}
$state = ['orders'=>[['id'=>1]],'settings'=>['sender_name'=>'fixture']];
$service->setEnabled($state, false, 'fixture-admin', 'fixture-date');
try { $service->assertOpen($state, new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('Asia/Tehran'))); throw new RuntimeException('Closed intake accepted'); }
catch (DomainException $error) { if ($error->getCode() !== 409) throw $error; }
$service->setEnabled($state, true, 'fixture-admin', 'fixture-date');
$service->assertOpen($state, new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('Asia/Tehran')));
if ($state['orders'] !== [['id'=>1]] || $state['settings']['sender_name'] !== 'fixture') throw new RuntimeException('Unrelated state changed');
echo "Order intake policy passed\n";
