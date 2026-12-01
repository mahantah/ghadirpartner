<?php
declare(strict_types=1);

/** Compare accepted quantities with both order representations and simulate the proposed fix in memory. */
final class GpAmendmentQuantityAudit
{
    /** Return only aggregate counts and the two order numbers already raised by the owner. */
    public static function report(array $orders, array $inventory): array
    {
        $report = [
            'orders_checked' => 0,
            'no_accepted_amendment' => 0,
            'with_accepted_amendment' => 0,
            'quantities_match' => 0,
            'quantity_mismatches' => 0,
            'eligible_for_automatic_sync' => 0,
            'needs_review' => 0,
            'has_newer_pending_amendment' => 0,
            'requested_orders' => [],
        ];
        foreach ($orders as $order) {
            if (!is_array($order) || !empty($order['deleted']) || (int) ($order['id'] ?? 0) !== 366) continue;
            ++$report['orders_checked'];
            $history = $order['amendments'] ?? [];
            $last = $history ? end($history) : null;
            $accepted = self::latestAccepted($history);
            $pending = ($last['status'] ?? '') === 'pending';
            $registered = self::quantities($order['items'] ?? [], 'qty');
            if ($pending) ++$report['has_newer_pending_amendment'];
            $status = 'no_accepted_amendment';
            ++$report[$accepted === null ? $status : 'with_accepted_amendment'];
            if ($accepted !== null) {
                $expected = self::quantities($accepted['items'] ?? [], 'quantity');
                $purchased = self::quantities($order['purchase_items'] ?? [], 'qty');
                if ($expected === $registered && $expected === $purchased) {
                    $status = 'quantities_match';
                } else {
                    ++$report['quantity_mismatches'];
                    $status = GpOrderAmendments::applyAcceptedQuantities($order, $inventory)
                        ? 'eligible_for_automatic_sync' : 'needs_review';
                }
                ++$report[$status];
            }
            $id = (int) ($order['id'] ?? 0);
            if ($id === 366) {
                $report['requested_orders'][] = [
                    'id' => $id,
                    'status' => $status,
                    'registered_units' => array_sum($registered),
                    'registered_subtotal' => array_sum(array_column($order['purchase_items'] ?? [], 'line_total')),
                    'accepted_units' => $accepted === null ? null : array_sum(self::quantities($accepted['items'] ?? [], 'quantity')),
                    'reconciliation' => $accepted === null ? null : self::inspectOrder($order, $accepted, $inventory, $pending),
                ];
            }
        }
        return $report;
    }

    private static function latestAccepted(array $history): ?array
    {
        foreach (array_reverse($history) as $revision) {
            if (($revision['status'] ?? '') === 'accepted') return $revision;
        }
        return null;
    }

    private static function inspectOrder(array $order, array $accepted, array $inventory, bool $pending): array
    {
        $hash = new ReflectionMethod(GpOrderAmendments::class, 'orderHash');
        $hash->setAccessible(true);
        $copy = $order;
        $id = array_search($accepted, $copy['amendments'], true);
        $copy['amendments'][$id]['order_hash'] = $hash->invoke(null, $copy);
        $withoutHistoricalHash = GpOrderAmendments::applyAcceptedQuantities($copy, $inventory);
        $products = array_keys(self::quantities($order['items'] ?? [], 'qty')
            + self::quantities($accepted['items'] ?? [], 'quantity')
            + self::quantities($order['purchase_items'] ?? [], 'qty'));
        $modelIds = array_flip($products);
        $lines = static function (array $items, string $field) use ($modelIds): array {
            return array_map(static function (array $item) use ($modelIds, $field): array {
                return ['model_index' => $modelIds[$item['product'] ?? $item['name'] ?? ''], 'quantity' => $item[$field] ?? null,
                    'original_index' => $item['original_index'] ?? null, 'linked_serials' => count($item['serials'] ?? [])];
            }, $items);
        };
        $allocated = [];
        foreach ($inventory as $item) {
            if ((int) ($item['order_id'] ?? 0) !== (int) $order['id']) continue;
            $model = $modelIds[$item['product'] ?? ''] ?? -1;
            $allocated[$model] = ($allocated[$model] ?? 0) + 1;
        }
        return [
            'stage' => $order['status'] ?? '', 'pending' => $pending,
            'shipping_evidence' => !empty($order['exit_items']) || !empty($order['exit_device_qty']) || !empty($order['shipment_batches']),
            'historical_version_matches' => ($accepted['order_hash'] ?? '') === $hash->invoke(null, $order),
            'applicable_with_current_version_in_memory' => $withoutHistoricalHash,
            'registered' => $lines($order['items'] ?? [], 'qty'),
            'purchased' => $lines($order['purchase_items'] ?? [], 'qty'),
            'accepted' => $lines($accepted['items'] ?? [], 'quantity'),
            'allocated_by_model_index' => $allocated,
        ];
    }

    private static function quantities(array $items, string $field): array
    {
        $totals = [];
        foreach ($items as $item) {
            $product = (string) ($item['product'] ?? $item['name'] ?? '');
            $totals[$product] = ($totals[$product] ?? 0) + (int) ($item[$field] ?? 0);
        }
        ksort($totals);
        return $totals;
    }

    /** Apply only the two reviewed quantity changes against an unchanged fulfillment snapshot. */
    public static function repair(array &$orders, array $inventory, array $targets): array
    {
        $results = [];
        foreach ($orders as &$order) {
            $id = (int) ($order['id'] ?? 0);
            if (!isset($targets[$id])) continue;
            $policy = $targets[$id];
            $history = $order['amendments'] ?? [];
            $accepted = self::latestAccepted($history);
            $last = $history ? end($history) : null;
            $lines = $accepted['items'] ?? [];
            $expected = self::quantities($lines, 'quantity');
            if (($last['status'] ?? '') === 'pending' || array_sum($expected) !== $policy['accepted_units']
                || ($accepted['total'] ?? null) !== $policy['accepted_subtotal']
                || array_sum(array_map(static fn (array $line): int => $line['quantity'] * $line['unit'], $lines)) !== $policy['accepted_subtotal']) {
                throw new RuntimeException('Approved amendment changed', 11);
            }

            $current = $order['items'] ?? [];
            $purchase = $order['purchase_items'] ?? [];
            $registered = self::quantities($current, 'qty');
            $subtotal = array_sum(array_column($purchase, 'line_total'));
            if ($registered === $expected && self::quantities($purchase, 'qty') === $expected
                && $subtotal === $policy['accepted_subtotal'] && array_sum(array_column($current, 'line_total')) === $subtotal) {
                $results[$id] = ['units' => array_sum($expected), 'changed' => false];
                continue;
            }
            if (!in_array($order['status'] ?? '', ['در انتظار تأیید سفارش', 'ثبت شده', 'در حال آماده سازی', 'آماده ارسال'], true)
                || !empty($order['deleted']) || !empty($order['exit_items']) || !empty($order['shipment_batches']) || !empty($order['exit_device_qty'])
                || array_sum($registered) !== $policy['registered_units'] || self::quantities($purchase, 'qty') !== $registered
                || $subtotal !== $policy['registered_subtotal'] || count($registered) !== count($purchase)
                || count($registered) !== count($current) || count($expected) !== count($lines)) {
                throw new RuntimeException('Fulfillment snapshot changed', 12);
            }

            $byProduct = array_column($current, null, 'product');
            $purchasesByProduct = array_column($purchase, null, 'product');
            $allocated = [];
            foreach ($byProduct as $product => $row) {
                $allocated[$product] = array_fill_keys($row['serials'] ?? [], true);
            }
            foreach ($inventory as $item) {
                if ((int) ($item['order_id'] ?? 0) !== $id) continue;
                if (empty($item['product']) || empty($item['serial'])) throw new RuntimeException('Unknown inventory allocation', 13);
                $allocated[$item['product']][(string) $item['serial']] = true;
            }
            foreach ($allocated as $product => $serials) {
                if (count($serials) > ($expected[$product] ?? 0)) throw new RuntimeException('Serial allocation exceeds approved quantity', 13);
            }

            $newItems = [];
            $newPurchases = [];
            foreach ($lines as $line) {
                $product = $line['product'];
                $row = $byProduct[$product] ?? null;
                $purchaseRow = $purchasesByProduct[$product] ?? null;
                if ($row === null || $purchaseRow === null || count($row['purchase_lines'] ?? []) > 1
                    || $line['quantity'] > $registered[$product]
                    || (int) ($purchaseRow['unit_price'] ?? $purchaseRow['price'] ?? 0) !== $line['unit']) {
                    throw new RuntimeException('Unexpected purchase line change', 14);
                }
                $updated = ['qty' => $line['quantity'], 'unit_price' => $line['unit'], 'line_total' => $line['quantity'] * $line['unit']];
                $purchaseRow = $updated + $purchaseRow;
                $row = $updated + $row;
                if (isset($row['purchase_lines'])) $row['purchase_lines'] = [$purchaseRow];
                $newPurchases[] = $purchaseRow;
                $newItems[] = $row;
            }
            $order['items'] = $newItems;
            $order['purchase_items'] = $newPurchases;
            $order['history'][] = ['at' => date('Y-m-d H:i:s'), 'by' => 'system-repair',
                'action' => 'همگام‌سازی اقلام با اصلاحیهٔ پذیرفته‌شده'];
            $results[$id] = ['units' => array_sum($expected), 'changed' => true];
        }
        unset($order);
        if (count($results) !== count($targets)) throw new RuntimeException('Order not found', 18);
        return $results;
    }

}

if (PHP_SAPI === 'cli') return;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || time() > (int) '__PROBE_EXPIRES__'
    || !hash_equals('__PROBE_TOKEN__', (string) ($_SERVER['HTTP_X_GP_AUDIT_TOKEN'] ?? ''))) {
    http_response_code(403);
    exit('{"ok":false}');
}

$phase = 'connect';
try {
    $settings = require __DIR__.'/config.php';
    date_default_timezone_set($settings['timezone'] ?? 'Asia/Tehran');
    $mysql = $settings['mysql'];
    $dsn = 'mysql:host='.($mysql['host'] ?? 'localhost').';port='.($mysql['port'] ?? 3306)
        .';dbname='.$mysql['database'].';charset=utf8mb4';
    $pdo = new PDO($dsn, $mysql['username'], $mysql['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $mode = $_POST['mode'] ?? '';
    if (!in_array($mode, ['plan', 'apply', 'verify'], true)) throw new RuntimeException('Invalid audit mode', 19);
    $write = $mode === 'apply';
    $phase = $write ? 'write_transaction' : 'read_only_transaction';
    if (!$write) $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $phase = 'read_quantities';
    $snapshot = $pdo->query('SELECT state_json, revision FROM ghadir_state WHERE id=1'.($write ? ' FOR UPDATE' : ''))->fetch(PDO::FETCH_ASSOC);
    $phase = 'decode_quantities';
    if (!is_array($snapshot)) throw new RuntimeException('Order snapshot unavailable', 1);
    $decoded = json_decode($snapshot['state_json'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded['orders'] ?? null)) throw new RuntimeException('Order collection unavailable', 2);
    $orders = $decoded['orders'];
    $inventory = $decoded['inventory'] ?? null;
    if (!is_array($inventory)) {
        $phase = 'read_quantities';
        $inventory = [];
        $statement = $pdo->query('SELECT record_json FROM ghadir_inventory_serials');
        while (($raw = $statement->fetchColumn()) !== false) {
            $record = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if ((int) ($record['order_id'] ?? 0) > 0) $inventory[] = $record;
        }
        $statement->closeCursor();
    }
    if ($mode !== 'verify') {
        $phase = 'apply_quantities';
        $targets = json_decode(base64_decode('__REPAIR_POLICY__', true), true, 32, JSON_THROW_ON_ERROR);
        $result = GpAmendmentQuantityAudit::repair($decoded['orders'], $inventory, $targets);
        $revision = (int) $snapshot['revision'];
        if ($write && in_array(true, array_column($result, 'changed'), true)) {
            $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $checksum = hash('sha256', $encoded);
            $update = $pdo->prepare('UPDATE ghadir_state SET state_json=?, revision=?, checksum=?, updated_at=NOW() WHERE id=1 AND revision=?');
            $update->execute([$encoded, $revision + 1, $checksum, $revision]);
            if ($update->rowCount() !== 1) throw new RuntimeException('State revision changed', 20);
            $audit = $pdo->prepare('INSERT INTO ghadir_state_audit (revision,checksum,bytes) VALUES (?,?,?)');
            $audit->execute([$revision + 1, $checksum, strlen($encoded)]);
            ++$revision;
        }
        if ($write) $pdo->commit();
        else $pdo->rollBack();
        echo json_encode(['ok' => true, 'operation' => $mode, 'orders' => $result, 'revision' => $revision], JSON_THROW_ON_ERROR);
        exit;
    }
    $pdo->rollBack();
    $phase = 'compare_quantities';
    echo json_encode(['ok' => true, 'read_only' => true] + GpAmendmentQuantityAudit::report($orders, $inventory), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'phase' => $phase, 'sql_state' => (string) $error->getCode()]);
}
