<?php
declare(strict_types=1);

require_once __DIR__.'/protected-cartons.php';

/** Prepare a bounded retirement without touching orders or other inventory rows. */
final class GpWarehouseRetirement
{
    private int $warehouseId;
    private string $warehouseCode;
    private int $preserveId;

    /** Validate the explicitly selected warehouse identity. */
    public function __construct(array $policy)
    {
        $id = $policy['warehouse_id'] ?? null;
        $code = $policy['warehouse_code'] ?? null;
        $preserve = $policy['preserve_warehouse_id'] ?? null;
        if (!is_int($id) || !is_int($preserve) || $id < 1 || $preserve < 1 ||
            $id === $preserve || !is_string($code) || trim($code) === '') {
            throw new InvalidArgumentException('invalid_policy');
        }
        $this->warehouseId = $id;
        $this->warehouseCode = $code;
        $this->preserveId = $preserve;
    }

    /** Build the complete new state and aggregate counts; fail closed on active claims. */
    public function plan(array $state): array
    {
        foreach (['warehouses', 'inventory', 'cartons', 'orders'] as $key) {
            if (!isset($state[$key]) || !is_array($state[$key])) {
                throw new RuntimeException('invalid_state');
            }
        }
        $id = $this->warehouseId;
        $retired = $state['retired_warehouse_ids'] ?? [];
        if (!is_array($retired)) {
            throw new RuntimeException('invalid_retirement_state');
        }
        $target = [];
        $preserved = 0;
        foreach ($state['warehouses'] as $warehouse) {
            if ((int)($warehouse['id'] ?? 0) === $id) {
                $target[] = $warehouse;
            }
            if ((int)($warehouse['id'] ?? 0) === $this->preserveId) {
                $preserved++;
            }
        }
        if ($preserved !== 1 || count($target) > 1 ||
            ($target && ($target[0]['code'] ?? '') !== $this->warehouseCode)) {
            throw new RuntimeException('warehouse_identity_mismatch');
        }
        if (!$target && !in_array($id, $retired, true)) {
            throw new RuntimeException('warehouse_missing');
        }
        $removed = [];
        $kept = [];
        $indexes = [];
        $serialCounts = [];
        $byModel = [];
        foreach ($state['inventory'] as $index => $row) {
            if (!is_array($row)) {
                throw new RuntimeException('invalid_inventory');
            }
            $serial = self::serialKey($row['serial'] ?? '');
            if ($serial !== '') {
                $serialCounts[$serial] = ($serialCounts[$serial] ?? 0) + 1;
            }
            if ((int)($row['warehouse_id'] ?? 0) !== $id) {
                $kept[] = $row;
                continue;
            }
            if ($serial === '' || !empty($row['order_id'])) {
                throw new RuntimeException('allocated_or_invalid_serial');
            }
            $model = (string)($row['product'] ?? '');
            if ($model === '') {
                throw new RuntimeException('invalid_product');
            }
            $indexes[] = $index;
            $removed[$serial] = $row;
            $byModel[$model] = ($byModel[$model] ?? 0) + 1;
        }
        foreach ($removed as $serial => $row) {
            if ($serialCounts[$serial] !== 1) {
                throw new RuntimeException('duplicate_serial');
            }
        }
        if (ghadir_protected_codes_for_inventory_indexes($state, $indexes)) {
            throw new RuntimeException('protected_carton_reference');
        }
        foreach ($state['orders'] as $order) {
            if (!empty($order['deleted']) ||
                in_array($order['status'] ?? '', ['ارسال شد', 'تحویل شد', 'لغو شد'], true)) {
                continue;
            }
            foreach ($order['items'] ?? [] as $item) {
                foreach ($item['serials'] ?? [] as $serial) {
                    if (isset($removed[self::serialKey($serial)])) {
                        throw new RuntimeException('active_order_reference');
                    }
                }
            }
        }
        $cartons = [];
        $removedCartons = 0;
        $changedCartons = 0;
        foreach ($state['cartons'] as $carton) {
            $cartonId = (int)($carton['id'] ?? 0);
            $code = self::serialKey($carton['code'] ?? '');
            $links = static function (array $row) use ($cartonId, $code): bool {
                return ($cartonId > 0 && (int)($row['carton_id'] ?? 0) === $cartonId) ||
                    ($code !== '' && self::serialKey($row['carton_code'] ?? '') === $code);
            };
            $original = $carton['serials'] ?? [];
            if (!is_array($original)) {
                throw new RuntimeException('invalid_carton');
            }
            $remaining = array_values(array_filter($original, static fn($serial): bool =>
                !isset($removed[self::serialKey($serial)])));
            $retailCarton = (int)($carton['warehouse_id'] ?? 0) === $id;
            if (!$retailCarton && $remaining === $original && !array_filter($removed, $links)) {
                $cartons[] = $carton;
                continue;
            }
            if (ghadir_is_protected_carton_code($code)) {
                throw new RuntimeException('protected_carton_reference');
            }
            $survivors = array_filter($kept, $links);
            if (!$survivors && !$remaining) {
                $removedCartons++;
                continue;
            }
            // Never delete a mixed carton or its historical serials.
            $locations = [];
            foreach ($survivors as $row) {
                $location = (int)($row['warehouse_id'] ?? 0);
                if ($location > 0) {
                    $locations[$location] = true;
                }
            }
            $carton['serials'] = $remaining;
            $carton['warehouse_id'] = count($locations) === 1 ? (int)array_key_first($locations) : 0;
            $cartons[] = $carton;
            $changedCartons++;
        }
        $state['inventory'] = $kept;
        $state['cartons'] = $cartons;
        $state['warehouses'] = array_values(array_filter($state['warehouses'], static fn(array $row): bool =>
            (int)($row['id'] ?? 0) !== $id));
        $state['retired_warehouse_ids'] = array_values(array_unique(array_merge($retired, [$id])));
        // Keep historical movements and the original baseline; they are not live stock.
        ksort($byModel);
        return ['state' => $state, 'counts' => [
            'deleted_serials' => count($removed),
            'deleted_cartons' => $removedCartons,
            'updated_cartons' => $changedCartons,
            'by_model' => $byModel,
            'remaining_target_serials' => 0,
        ]];
    }

    private static function serialKey($value): string
    {
        return is_string($value) ? strtoupper(trim($value)) : '';
    }
}
