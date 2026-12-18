<?php
declare(strict_types=1);

/** Resolve channel boundaries from trusted warehouse metadata, never from the browser. */
final class GpSalesChannels
{
    /** @var array<string,int> */
    private array $ids = [];

    /**
     * @param array<string,mixed> $state
     * @param array<string,mixed> $policy
     * @param array<string,mixed> $retirement
     */
    public function __construct(array $state, array $policy, array $retirement)
    {
        $main = $policy['wholesale_id'] ?? null;
        $code = $policy['retail_code'] ?? null;
        $old = $retirement['warehouse_id'] ?? null;
        $oldCode = $retirement['warehouse_code'] ?? null;
        if (!is_int($main) || $main <= 0 || !is_int($old) || $old <= 0 || $old === $main ||
            $main !== ($retirement['preserve_warehouse_id'] ?? null) ||
            !is_string($code) || !preg_match('/^[A-Z][A-Z0-9_]+$/D', $code) ||
            !is_string($oldCode) || $oldCode === '' || $code === $oldCode) {
            throw new DomainException('invalid_channel_policy');
        }
        $retired = self::rows($state + ['retired_warehouse_ids' => []], 'retired_warehouse_ids');
        $blocked = [$old => true];
        foreach ($retired as $id) {
            $blocked[self::id($id)] = true;
        }
        $seen = [];
        foreach (self::rows($state, 'warehouses') as $warehouse) {
            if (!is_array($warehouse)) {
                throw new DomainException('invalid_warehouse');
            }
            $id = self::id($warehouse['id'] ?? null);
            $key = $warehouse['code'] ?? null;
            if (isset($seen[$id])) {
                throw new DomainException('duplicate_warehouse');
            }
            $seen[$id] = true;
            if ($id !== $main && $key !== $code) {
                continue;
            }
            $channel = $id === $main ? 'wholesale' : 'retail';
            if (isset($blocked[$id]) || $key === $oldCode || isset($this->ids[$channel]) ||
                ($id === $main && $key === $code)) {
                throw new DomainException('warehouse_conflict');
            }
            $this->ids[$channel] = $id;
        }
        if (!isset($this->ids['wholesale'])) {
            throw new DomainException('missing_wholesale');
        }
    }

    /**
     * Resolve the only permitted warehouse after existing action permissions have passed.
     * @param list<string> $serverGrants Trusted session grants only.
     */
    public function warehouse(string $channel, array $serverGrants): int
    {
        if (!isset($this->ids[$channel]) || !in_array($channel, $serverGrants, true)) {
            throw new DomainException('channel_denied');
        }
        return $this->ids[$channel];
    }

    /**
     * Return one channel of already-authorized rows. Unclassified history stays private.
     * @param list<array<string,mixed>> $records
     * @param list<string> $serverGrants
     * @return list<array<string,mixed>>
     */
    public function visible(string $channel, array $serverGrants, array $records): array
    {
        $id = $this->warehouse($channel, $serverGrants);
        $result = [];
        foreach ($records as $row) {
            if (($row['sales_channel'] ?? null) === $channel &&
                (!array_key_exists('warehouse_id', $row) || self::id($row['warehouse_id']) === $id)) {
                $result[] = $row;
            }
        }
        return $result;
    }

    /**
     * Count discrepancies without returning business records or assuming legacy ownership.
     * @param array<string,mixed> $state
     * @return array<string,int>
     */
    public function audit(array $state): array
    {
        $counts = ['missing_retail' => (int)!isset($this->ids['retail']),
            'wholesale_stock' => 0, 'retail_stock' => 0, 'outside' => 0,
            'other_stock' => 0, 'invalid_serial' => 0, 'duplicate_serial' => 0,
            'reservation_conflict' => 0, 'orders_review' => 0, 'customers_review' => 0];
        $orders = [];
        foreach (['customers', 'orders'] as $table) {
            foreach (self::rows($state, $table) as $row) {
                if (!is_array($row)) {
                    throw new DomainException('invalid_record');
                }
                $channel = $row['sales_channel'] ?? null;
                $valid = is_string($channel) && isset($this->ids[$channel])
                    && $this->visible($channel, [$channel], [$row]) !== [];
                if (!$valid) {
                    ++$counts[$table.'_review'];
                }
                if ($table === 'orders') {
                    $id = self::id($row['id'] ?? null);
                    if (array_key_exists($id, $orders)) {
                        throw new DomainException('duplicate_order');
                    }
                    $orders[$id] = $valid ? $channel : null;
                }
            }
        }
        $seen = [];
        foreach (self::rows($state, 'inventory') as $row) {
            if (!is_array($row)) {
                throw new DomainException('invalid_inventory');
            }
            $raw = $row['serial'] ?? null;
            $serial = is_string($raw) ? strtoupper(trim($raw)) : '';
            if ($serial === '') {
                ++$counts['invalid_serial'];
            } elseif (isset($seen[$serial])) {
                ++$counts['duplicate_serial'];
            }
            $seen[$serial] = true;
            $wid = self::id($row['warehouse_id'] ?? null, true);
            if ($wid === 0) {
                ++$counts['outside'];
                continue;
            }
            $channel = array_search($wid, $this->ids, true);
            if ($channel === false) {
                ++$counts['other_stock'];
                continue;
            }
            ++$counts[$channel.'_stock'];
            $order = self::id($row['order_id'] ?? 0, true);
            if ($order && ($orders[$order] ?? null) !== $channel) {
                ++$counts['reservation_conflict'];
            }
        }
        return $counts;
    }

    /** @param array<string,mixed> $state
     * @return list<mixed>
     */
    private static function rows(array $state, string $key): array
    {
        $rows = $state[$key] ?? null;
        if (!is_array($rows) || array_values($rows) !== $rows) {
            throw new DomainException('invalid_collection');
        }
        return $rows;
    }

    /** @param int|string|null $value */
    private static function id($value, bool $allowZero = false): int
    {
        if ((!is_int($value) && !is_string($value)) || (string)(int)$value !== (string)$value ||
            (int)$value < ($allowZero ? 0 : 1)) {
            throw new DomainException('invalid_id');
        }
        return (int)$value;
    }
}
