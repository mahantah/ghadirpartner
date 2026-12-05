<?php
declare(strict_types=1);

require_once __DIR__.'/order-return-exchange-scenarios.php';
require_once dirname(__DIR__).'/lib/warehouse-operations.php';

$state = base_state();
$state['orders'][0]['returns'] = [];
foreach ([0, 1] as $position) {
    $state['inventory'][$position]['warehouse_id'] = 0;
    $state['inventory'][$position]['order_id'] = 137;
}
$actor = ['username' => 'prep'];
$operations = new GpWarehouseOperations();
$return = ['id' => 137, 'reason' => 'fixture', 'serials' => ['P125000001'], 'request_id' => 'fixture-return-0001'];
$operations->receive($state, $return, $actor, false);
assert_true($state['inventory'][0]['warehouse_id'] === 1 && $state['inventory'][0]['order_id'] === 0, 'standalone return enters wholesale');
assert_true($state['orders'][0]['exchanges'] === [], 'standalone return has no replacement');
assert_true(ghadir_order_exchange_pending_by_product($state['orders'][0]) === [], 'standalone return is excluded from old exchange flow');

$exchange = ['id' => 137, 'reason' => 'fixture', 'serials' => ['P125000002'], 'request_id' => 'fixture-exchange-01'];
$before = $state;
try {
    $operations->receive($state, $exchange + ['replacement' => 'P125000102'], $actor, true);
    throw new LogicException('A retail replacement unexpectedly succeeded');
} catch (RuntimeException $error) {
    assert_true($error->getCode() === 409 && $state === $before, 'invalid replacement leaves warehouse state unchanged');
}
$request = $exchange + ['replacement' => 'P125000101'];
$operations->receive($state, $request, $actor, true);
assert_true($state['inventory'][1]['warehouse_id'] === 1 && $state['inventory'][1]['order_id'] === 0, 'exchange returned serial enters wholesale');
assert_true($state['inventory'][4]['warehouse_id'] === 0 && $state['inventory'][4]['order_id'] === 137, 'wholesale replacement exits against same order');
assert_true($state['orders'][0]['exchanges'][0]['returned_serials_replaced'] === ['P125000002'], 'exchange uses the chosen returned serial');
assert_true($state['orders'][0]['approved_total'] === $before['orders'][0]['approved_total'], 'exchange keeps invoice total');
$after = $state;
$result = $operations->receive($state, $request, $actor, true);
assert_true($result['duplicate'] && $state === $after, 'retry adds no movements');

$day = substr((string)$state['warehouse_movements'][0]['created_at'], 0, 10);
$report = $operations->receipts($state['warehouse_movements'], null, null);
assert_true($report['days'][0]['models'][0]['quantity'] === 2, 'two inbound moves are grouped by day and model');
assert_true($operations->receipts($state['warehouse_movements'], $day, 'MOREFUN - H9 PRO')['serials'] === ['P125000001', 'P125000002'],
    'serial expansion excludes outbound movement');
echo "Wholesale operations and receipt report passed.\n";

$receipt = ['type' => 'receipt', 'to_warehouse_id' => 1, 'from_warehouse_id' => 0,
    'created_at' => $day.' 08:00:00', 'product' => 'MOREFUN - H9 PRO', 'qty' => 1];
$historical = $receipt + ['note' => 'رسید انبار / ورود کارتن BOX-2', 'serials' => ['P125000150']];
$recorded = $receipt + ['supplier' => 'تأمین‌کننده ثبت‌شده', 'serials' => ['P125000151']];
$summary = $operations->receipts(array_merge($state['warehouse_movements'], [$historical, $recorded]), null, null,
    [['code' => 'BOX-2', 'supplier' => 'تأمین‌کننده کارتن']]);
assert_true($summary['days'][0]['models'][0]['quantity'] === 4, 'supplier labels do not change totals');
assert_true($summary['days'][0]['models'][0]['suppliers'] === ['تأمین‌کننده کارتن', 'تأمین‌کننده ثبت‌شده'],
    'receipts return the saved supplier and fall back to the original carton supplier');
