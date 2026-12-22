<?php
declare(strict_types=1);
require_once __DIR__.'/offer-redemption.php';

/** Pure facade for canonical scope, eligible amounts and older-client compatibility. */
final class GpOfferProductScope
{
    /** Accept exact catalog names and preserve the legacy one-product request contract. */
    public static function normalize(array $request, array $catalog): array
    {
        $raw = array_key_exists('products', $request) ? $request['products'] : (empty($request['product']) ? [] : [$request['product']]);
        if (!is_array($raw)) throw new InvalidArgumentException('فهرست کالاهای طرح معتبر نیست');
        $known = array_column($catalog, 'name'); $names = [];
        foreach ($raw as $name) {
            if (!is_string($name) || trim($name) === '' || !in_array(trim($name), $known, true)) throw new InvalidArgumentException('یکی از کالاهای طرح معتبر نیست');
            $names[] = trim($name);
        }
        return array_values(array_unique($names));
    }

    /** A legacy value of one means one use per customer, never one customer in total. */
    private static function sharedLimit(int $value): int
    {
        return $value > 1 ? $value : 0;
    }

    /** Validate before normalizing so invalid form values cannot silently lift a cap. */
    public static function limit(array $request): int
    {
        $raw = $request['max_uses'] ?? 0;
        if (!is_int($raw) || $raw < 0 || $raw > 9007199254740991) throw new InvalidArgumentException('سقف استفاده باید عدد صحیح و نامنفی باشد');
        return self::sharedLimit($raw);
    }

    /** Count each order once, including older orders that lacked a usage log. */
    public static function usageCount(array $state, int $id, int $revision = 0): int
    {
        $orders = []; $unlinked = 0;
        foreach ($state['offer_usages'] ?? [] as $row) {
            if ((int)($row['offer_id'] ?? 0) !== $id) continue;
            $orderId = (int)($row['order_id'] ?? 0);
            if ($orderId > 0) $orders[$orderId] = true; else $unlinked++;
        }
        foreach ($state['orders'] ?? [] as $order) if ((int)($order['offer_id'] ?? 0) === $id && (int)($order['id'] ?? 0) > 0) $orders[(int)$order['id']] = true;
        if ($revision > 0) unset($orders[$revision]);
        return count($orders) + $unlinked;
    }

    public static function exhausted(array $state, array $offer, int $revision = 0): bool
    {
        $limit = self::sharedLimit((int)($offer['max_uses'] ?? 0));
        return $limit > 0 && self::usageCount($state, (int)($offer['id'] ?? 0), $revision) >= $limit;
    }

    /** New lists are authoritative; legacy single-product offers retain their old meaning. */
    public static function names(array $offer): array
    {
        if (array_key_exists('products', $offer) && is_array($offer['products'])) return array_values($offer['products']);
        $name = trim((string)($offer['product'] ?? ''));
        return $name === '' ? [] : [$name];
    }

    public static function qualifies(array $offer, array $items): bool
    {
        $threshold = (int)($offer['quantity_above'] ?? 0);
        if (!$threshold) return true;
        $count = 0;
        foreach ($items as $item) $count += max(0, (int)($item['qty'] ?? 0));
        return $count > $threshold;
    }

    public static function discount(array $offer, array $items): int
    {
        if (!self::qualifies($offer,$items)) return 0;
        $names = self::names($offer); $eligible = 0;
        foreach ($items as $item) if (!$names || in_array($item['product'] ?? '', $names, true)) $eligible += max(0, (int)($item['line_total'] ?? 0));
        $value = max(0, (int)($offer['discount_value'] ?? 0));
        if (($offer['discount_type'] ?? '') === 'amount') return min($eligible, $value);
        if (($offer['discount_type'] ?? '') !== 'percent') return 0;
        $percent = min(100, $value);
        return intdiv($eligible, 100) * $percent + intdiv(($eligible % 100) * $percent, 100);
    }

    /** Old native clients cannot preview multiple-product scopes correctly; web clients keep all offers. */
    public static function visibleToClient(array $offers, array $headers): array
    {
        $native = strpos((string)($headers['HTTP_USER_AGENT'] ?? ''), 'GhadirPartnerNative/') === 0;
        if ($native && ($headers['HTTP_X_GHADIR_OFFER_QUANTITY'] ?? '') !== '1') {
            $offers = array_values(array_filter($offers, static fn($o)=>empty($o['quantity_above'])));
        }
        if (!$native || ($headers['HTTP_X_GHADIR_OFFER_PRODUCT_SCOPE'] ?? '') === 'multiple') return $offers;
        return array_values(array_filter($offers, static function(array $offer): bool { return count(self::names($offer)) < 2; }));
    }
}
