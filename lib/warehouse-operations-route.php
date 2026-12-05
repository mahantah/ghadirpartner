<?php
declare(strict_types=1);

if ($p === '/api/warehouse/receipts' && $m === 'GET') {
    auth(['sales', 'prep', 'finance']);
    require_once __DIR__.'/warehouse-operations.php';
    $day = $_GET['day'] ?? null;
    $model = $_GET['model'] ?? null;
    if (($day === null) !== ($model === null) || ($day !== null
        && (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || !is_string($model) || $model === ''))) {
        fail('تاریخ و مدل معتبر نیست');
    }
    out(db(false, static fn(array $state): array => (new GpWarehouseOperations())->receipts(
        $state['warehouse_movements'] ?? [], $day, $model, $day === null ? ($state['cartons'] ?? []) : []
    )));
}

if (in_array($p, ['/api/order/wholesale-return', '/api/order/wholesale-exchange'], true) && $m === 'POST') {
    $actor = auth(['prep']);
    $request = input();
    require_once __DIR__.'/warehouse-operations.php';
    out(db(true, static function (array &$state) use ($request, $actor, $p): array {
        ghadir_warehouse_prepare_state($state);
        return (new GpWarehouseOperations())->receive($state, $request, $actor, $p === '/api/order/wholesale-exchange');
    }));
}

if ($p === '/api/warehouse/wholesale-replacements' && $m === 'GET') {
    auth(['prep']);
    require_once __DIR__.'/warehouse-operations.php';
    $model = $_GET['model'] ?? '';
    $query = $_GET['q'] ?? '';
    if (!is_string($model) || $model === '' || !is_string($query)) fail('مدل یا سریال معتبر نیست');
    out(db(false, static fn(array $state): array => (new GpWarehouseOperations())->replacements($state['inventory'] ?? [], $model, trim($query))));
}
