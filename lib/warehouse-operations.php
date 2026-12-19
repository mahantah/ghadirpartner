<?php
declare(strict_types=1);

require_once __DIR__.'/order-return-exchange.php';

/** Apply wholesale returns and read the wholesale receipt ledger. */
final class GpWarehouseOperations
{
    private const WHOLESALE = 1;

    /** Return a bounded selection of free matching serials with no order data. */
    public function replacements(array $inventory, string $model, string $query): array
    {
        $serials = [];
        foreach ($inventory as $row) {
            if (($row['product'] ?? '') !== $model || (int)($row['warehouse_id'] ?? 0) !== self::WHOLESALE
                || !empty($row['order_id'])) continue;
            $serial = (string)($row['serial'] ?? '');
            if ($serial === '' || ($query !== '' && stripos($serial, $query) === false)) continue;
            $serials[$serial] = $serial;
            if (count($serials) === 50) break;
        }
        return ['serials' => array_values($serials)];
    }

    /** Read daily totals or the serials for one day and model from recorded inbound movements. */
    public function receipts(array $movements, ?string $day, ?string $model, array $inventory = [], array $cartons = []): array
    {
        $totals = [];
        $serials = [];
        $serialDetails = [];
        $suppliers = [];
        $cartonSuppliers = [];
        foreach ($cartons as $carton) $cartonSuppliers[(int)($carton['id'] ?? 0)] = trim((string)($carton['supplier'] ?? ''));
        $serialSuppliers = [];
        foreach ($inventory as $row) {
            $supplier = trim((string)($row['supplier'] ?? ''));
            if ($supplier === '') $supplier = $cartonSuppliers[(int)($row['carton_id'] ?? 0)] ?? '';
            if ($supplier !== '') $serialSuppliers[(string)($row['product'] ?? '')."\0".strtoupper((string)($row['serial'] ?? ''))][$supplier] = true;
        }
        foreach ($movements as $movement) {
            if ((int)($movement['to_warehouse_id'] ?? 0) !== self::WHOLESALE
                || (int)($movement['from_warehouse_id'] ?? 0) === self::WHOLESALE) continue;
            $date = substr((string)($movement['created_at'] ?? ''), 0, 10);
            $product = (string)($movement['product'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || $product === '') continue;
            $recorded = trim((string)($movement['supplier'] ?? ''));
            if ($recorded !== '') $suppliers[$date][$product][$recorded] = true;
            $details = [];
            foreach ($movement['serials'] ?? [] as $serial) {
                $names = $recorded !== '' ? [$recorded] : array_keys($serialSuppliers[$product."\0".strtoupper((string)$serial)] ?? []);
                sort($names, SORT_STRING);
                foreach ($names as $name) $suppliers[$date][$product][$name] = true;
                $details[] = ['serial'=>(string)$serial, 'suppliers'=>$names];
            }
            if ($day !== null) {
                if ($date === $day && $model === $product) {
                    foreach ($movement['serials'] ?? [] as $serial) $serials[] = (string)$serial;
                    foreach ($details as $detail) $serialDetails[] = $detail;
                }
                continue;
            }
            $totals[$date][$product] = ($totals[$date][$product] ?? 0) + (int)($movement['qty'] ?? count($movement['serials'] ?? []));
        }
        krsort($totals);
        $days = [];
        foreach ($totals as $date => $products) {
            uksort($products, 'strnatcasecmp');
            $rows = [];
            foreach ($products as $product => $quantity) {
                $names = array_keys($suppliers[$date][$product] ?? []);
                sort($names, SORT_STRING);
                $rows[] = ['product' => (string)$product, 'quantity' => $quantity, 'suppliers'=>$names];
            }
            $days[] = ['day' => $date, 'models' => $rows];
        }
        return $day === null ? ['days' => $days] : ['serials' => $serials, 'serial_details'=>$serialDetails];
    }

    /** Register a return or an exchange in the caller's single warehouse transaction. */
    public function receive(array &$state, array $request, array $actor, bool $exchange): array
    {
        $id = (int)($request['id'] ?? 0);
        $position = idx($state['orders'], $id);
        if ($position < 0 || !empty($state['orders'][$position]['deleted'])) fail('سفارش پیدا نشد', 404);
        $order = &$state['orders'][$position];
        if (!in_array($order['status'] ?? '', ['ارسال شد', 'تحویل شد'], true)) fail('سفارش هنوز ارسال یا تحویل نشده است', 409);
        $key = $request['request_id'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9-]{16,80}$/D', $key)) fail('شناسهٔ ثبت معتبر نیست');
        $fingerprint = hash('sha256', serialize([$exchange, $request['serials'] ?? [], $request['replacement'] ?? null, $request['reason'] ?? '']));
        foreach ($order['returns'] ?? [] as $prior) {
            if (($prior['request_id'] ?? '') !== $key) continue;
            if (($prior['fingerprint'] ?? '') !== $fingerprint) fail('درخواست قبلاً با اطلاعات دیگری ثبت شده است', 409);
            return ['ok' => true, 'duplicate' => true];
        }
        $reason = $request['reason'] ?? '';
        if (!is_string($reason) || trim($reason) === '') fail('علت الزامی است');
        $serials = $request['serials'] ?? null;
        if (!is_array($serials) || !$serials || ($exchange && count($serials) !== 1)) fail('سریال برگشتی را انتخاب کنید');
        $serials = array_map(static function ($serial): string {
            if (!is_string($serial) || trim($serial) === '') fail('سریال نامعتبر است');
            return strtoupper(trim($serial));
        }, $serials);
        $serials = array_values(array_unique($serials));
        $serialIndex = [];
        foreach ($state['inventory'] as $index => $row) {
            $serialIndex[strtoupper((string)($row['serial'] ?? ''))][] = $index;
        }
        $returned = [];
        $groups = [];
        foreach ($serials as $serial) {
            $indexes = $serialIndex[$serial] ?? [];
            if (count($indexes) !== 1) fail('سریال برگشتی معتبر نیست', 409);
            $index = $indexes[0];
            $row = $state['inventory'][$index];
            if ((int)($row['order_id'] ?? 0) !== $id || (int)($row['warehouse_id'] ?? 0) !== 0) fail('سریال به این سفارش تعلق ندارد یا قبلاً برگشته است', 409);
            $returned[] = $index;
            $groups[(string)$row['product']][] = (string)$row['serial'];
        }
        $product = (string)array_key_first($groups);
        $replacement = '';
        if ($exchange) {
            if (!is_string($request['replacement'] ?? null)) fail('سریال جایگزین الزامی است');
            $replacement = strtoupper(trim($request['replacement']));
            $indexes = $serialIndex[$replacement] ?? [];
            $row = count($indexes) === 1 ? $state['inventory'][$indexes[0]] : [];
            if (($row['product'] ?? '') !== $product || (int)($row['warehouse_id'] ?? 0) !== self::WHOLESALE
                || !empty($row['order_id']) || !valid_serial($product, $replacement)
                || (ghadir_order_serial_product_map($order)[$serials[0]] ?? '') !== $product) {
                fail('جایگزین باید سریال آزاد و هم‌مدل در انبار عمده باشد', 409);
            }
        }
        $number = (string)$order['number'];
        $when = now();
        foreach ($returned as $index) {
            $row = &$state['inventory'][$index];
            $row['order_id'] = 0;
            $row['order_number'] = '';
            $row['warehouse_id'] = self::WHOLESALE;
            $row['returned_from_order_id'] = $id;
            $row['returned_from_order_number'] = $number;
            $row['returned_at'] = $row['warehouse_last_moved_at'] = $when;
            unset($row['warehouse_exited_at'], $row['warehouse_exit_order_id'], $row['warehouse_exit_order_number'], $row['warehouse_exit_by'], $row['warehouse_exit_movement_id']);
        }
        unset($row);
        $reason = trim($reason);
        foreach ($groups as $model => $batch) {
            ghadir_warehouse_record($state, 'return', (string)$model, $batch, 0, self::WHOLESALE, $actor['username'], $id, $number, $reason);
        }
        $order['returns'][] = ['at' => $when, 'by' => $actor['username'], 'warehouse_id' => self::WHOLESALE,
            'serials' => array_merge(...array_values($groups)), 'reason' => $reason, 'request_id' => $key,
            'fingerprint' => $fingerprint, 'operation' => $exchange ? 'exchange' : 'return_only'];
        $order['updated_at'] = $when;
        hist($order, $actor['username'], 'دستگاه به انبار عمده برگشت: '.$reason);
        if ($exchange) {
            return ghadir_order_return_exchange($state, [
                'id' => $id, 'product' => $product, 'serials' => [$replacement], 'request_id' => $key,
            ], $actor, $serials);
        }
        $returnTotals = [];
        foreach ($order['returns'] as $entry) foreach ($entry['serials'] ?? [] as $serial) $returnTotals[strtoupper((string)$serial)] = true;
        $actualSerials = [];
        foreach ($order['items'] ?? [] as $item) foreach ($item['serials'] ?? [] as $serial) $actualSerials[strtoupper((string)$serial)] = true;
        $order['returned_count'] = count($returnTotals);
        $order['return_status'] = $actualSerials && !array_diff_key($actualSerials, $returnTotals) ? 'مرجوع کامل' : 'مرجوع جزئی';
        return ['ok' => true];
    }
}
