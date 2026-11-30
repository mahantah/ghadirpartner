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
            if (!is_array($order) || !empty($order['deleted'])) continue;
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
            if (in_array($id, [355, 358], true)) {
                $report['requested_orders'][] = [
                    'id' => $id,
                    'status' => $status,
                    'registered_units' => array_sum($registered),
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
    $mysql = $settings['mysql'];
    $dsn = 'mysql:host='.($mysql['host'] ?? 'localhost').';port='.($mysql['port'] ?? 3306)
        .';dbname='.$mysql['database'].';charset=utf8mb4';
    $pdo = new PDO($dsn, $mysql['username'], $mysql['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $phase = 'read_only_transaction';
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $phase = 'read_quantities';
    $snapshot = $pdo->query('SELECT state_json FROM ghadir_state WHERE id=1')->fetchColumn();
    $phase = 'decode_quantities';
    if (!is_string($snapshot)) throw new RuntimeException('Order snapshot unavailable', 1);
    $decoded = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded['orders'] ?? null)) throw new RuntimeException('Order collection unavailable', 2);
    $orders = $decoded['orders'];
    $inventory = $decoded['inventory'] ?? null;
    unset($decoded, $snapshot);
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
    $pdo->rollBack();
    $phase = 'compare_quantities';
    echo json_encode(['ok' => true, 'read_only' => true] + GpAmendmentQuantityAudit::report($orders, $inventory), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'phase' => $phase, 'sql_state' => (string) $error->getCode()]);
}
