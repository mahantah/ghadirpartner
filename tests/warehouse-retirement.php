<?php
declare(strict_types=1);

require_once __DIR__.'/../lib/warehouse-retirement.php';
require_once __DIR__.'/../lib/storage.php';

/** Assert the invariant independently of PHP's optional assertion settings. */
function retirementCheck(bool $condition): void
{
    if (!$condition) throw new RuntimeException('retirement regression');
}

$policy = json_decode((string)file_get_contents(__DIR__.'/../config/warehouse-retirement.yaml'), true, 512, JSON_THROW_ON_ERROR);
$service = new GpWarehouseRetirement($policy);
$state = [
    'warehouses' => [
        ['id'=>1,'code'=>'WHOLESALE','active'=>true],
        ['id'=>2,'code'=>'TEHRANPARS_RETAIL','active'=>true],
    ],
    'inventory' => [
        ['serial'=>'WHOLESALE','product'=>'I90','warehouse_id'=>1,'carton_id'=>10,'order_id'=>0],
        ['serial'=>'RETAIL-A','product'=>'I90','warehouse_id'=>2,'carton_id'=>10,'order_id'=>0],
        ['serial'=>'RETAIL-B','product'=>'I80','warehouse_id'=>2,'carton_id'=>11,'order_id'=>0],
        ['serial'=>'HISTORICAL','product'=>'I90','warehouse_id'=>0,'carton_id'=>10,'order_id'=>7],
    ],
    'cartons' => [
        ['id'=>10,'code'=>'MIXED','warehouse_id'=>2,'serials'=>['WHOLESALE','RETAIL-A','HISTORICAL']],
        ['id'=>11,'code'=>'RETAIL','warehouse_id'=>2,'serials'=>['RETAIL-B']],
    ],
    'orders' => [['id'=>7,'status'=>'تحویل شد','items'=>[['serials'=>['HISTORICAL']]]]],
    'warehouse_movements' => [['id'=>1,'type'=>'sale_out']],
    'warehouse_baseline' => [],
];
$result = $service->plan($state);
$after = $result['state'];
retirementCheck($result['counts']['deleted_serials'] === 2);
retirementCheck($result['counts']['deleted_cartons'] === 1);
retirementCheck($after['inventory'] === [$state['inventory'][0], $state['inventory'][3]]);
retirementCheck($after['orders'] === $state['orders']);
retirementCheck($after['warehouse_movements'] === $state['warehouse_movements']);
retirementCheck($after['cartons'][0]['warehouse_id'] === 1);
retirementCheck($after['cartons'][0]['serials'] === ['WHOLESALE', 'HISTORICAL']);
retirementCheck($service->plan($after)['state'] === $after);
ghadir_warehouse_prepare_state($after);
retirementCheck(count($after['warehouses']) === 1);
retirementCheck(ghadir_warehouse_is_active($after, 1));
retirementCheck(!ghadir_warehouse_is_active($after, 2));
ghadir_assert_retired_warehouses($after);
$unsafe = $state;
$unsafe['inventory'][1]['order_id'] = 7;
try {
    $service->plan($unsafe);
    throw new LogicException('allocated serial was removed');
} catch (RuntimeException $error) {
    retirementCheck($error->getMessage() === 'allocated_or_invalid_serial');
}
$unsafe = $state;
$unsafe['orders'][] = ['id'=>8,'status'=>'در حال آماده سازی','items'=>[['serials'=>['RETAIL-B']]]];
try {
    $service->plan($unsafe);
    throw new LogicException('active claim was removed');
} catch (RuntimeException $error) {
    retirementCheck($error->getMessage() === 'active_order_reference');
}
$unsafe = $state;
$unsafe['cartons'][1]['code'] = 'I90-097';
try {
    $service->plan($unsafe);
    throw new LogicException('protected carton was removed');
} catch (RuntimeException $error) {
    retirementCheck($error->getMessage() === 'protected_carton_reference');
}
$after['inventory'][] = $state['inventory'][1];
try {
    ghadir_assert_retired_warehouses($after);
    throw new LogicException('retired stock reintroduced');
} catch (RuntimeException $error) {
    retirementCheck($error->getMessage() === 'retired_warehouse_reintroduced');
}
echo "Warehouse retirement regression passed".PHP_EOL;
