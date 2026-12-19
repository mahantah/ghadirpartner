<?php
declare(strict_types=1);

require_once __DIR__.'/../lib/sales-channels.php';

$policy = json_decode(file_get_contents(__DIR__.'/../config/sales-channels.yaml'), true, 512, JSON_THROW_ON_ERROR);
$old = json_decode(file_get_contents(__DIR__.'/../config/warehouse-retirement.yaml'), true, 512, JSON_THROW_ON_ERROR);
$state = [
    'warehouses' => [['id' => 1], ['id' => 7, 'code' => $policy['retail_code']]],
    'retired_warehouse_ids' => [2],
    'orders' => [['id' => 4, 'sales_channel' => 'retail'], ['id' => 5],
        ['id' => 6, 'sales_channel' => 'wholesale', 'warehouse_id' => 7]],
    'customers' => [['id' => 9], ['id' => 10, 'sales_channel' => 'wholesale']],
    'inventory' => [
        ['warehouse_id' => 7, 'serial' => 'A1', 'order_id' => 4],
        ['warehouse_id' => '1', 'serial' => ' a1 ', 'order_id' => '4'],
        ['warehouse_id' => 2, 'serial' => 'B1'],
        ['warehouse_id' => 0, 'serial' => 'C1'],
    ],
];
$before = $state;
$service = new GpSalesChannels($state, $policy, $old);
$counts = $service->audit($state);
if ($counts !== ['missing_retail' => 0, 'wholesale_stock' => 1, 'retail_stock' => 1,
    'outside' => 1, 'other_stock' => 1, 'invalid_serial' => 0, 'duplicate_serial' => 1,
    'reservation_conflict' => 1, 'orders_review' => 2, 'customers_review' => 1] ||
    $state !== $before ||
    $service->visible('retail', ['retail'], $state['orders']) !== [$state['orders'][0]] ||
    $service->visible('wholesale', ['wholesale'], $state['orders']) !== [] ||
    $service->visible('retail', ['retail'], $state['customers']) !== []) {
    throw new RuntimeException('channel_isolation_failed');
}
$missing = $state;
array_pop($missing['warehouses']);
$empty = new GpSalesChannels($missing, $policy, $old);
if ($empty->audit($missing)['missing_retail'] !== 1 || $empty->warehouse('wholesale', ['wholesale']) !== 1) {
    throw new RuntimeException('missing_retail_not_detected');
}
foreach ([
    fn() => $empty->warehouse('retail', ['retail']),
    fn() => $service->warehouse('wholesale', ['retail']),
    fn() => $service->warehouse('retail', ['wholesale']),
    fn() => $service->warehouse('unknown', ['unknown']),
    fn() => new GpSalesChannels(['retired_warehouse_ids' => [7]] + $state, $policy, $old),
    fn() => new GpSalesChannels(['warehouses' => [['id' => 1], ['id' => 2, 'code' => $policy['retail_code']]]] + $state, $policy, $old),
    fn() => new GpSalesChannels(['warehouses' => array_merge($state['warehouses'], [['id' => 1]])] + $state, $policy, $old),
    fn() => $service->audit(['inventory' => [['warehouse_id' => '7x']]] + $state),
] as $reject) {
    try {
        $reject();
    } catch (DomainException $expected) {
        continue;
    }
    throw new RuntimeException('expected_denial');
}
echo "Sales channel checks passed.\n";
