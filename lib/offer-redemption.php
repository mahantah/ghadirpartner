<?php
declare(strict_types=1);

/** Evaluate a code in the same locked snapshot used to save its order. */
final class GpOfferRedemption
{
    public static function policy(array $request, array $previous): array
    {
        $threshold = array_key_exists('quantity_above', $request)
            ? $request['quantity_above'] : ($previous['quantity_above'] ?? 0);
        if (!is_int($threshold) || $threshold < 0 || $threshold > 2147483647) {
            throw new InvalidArgumentException('حد تعداد باید عدد صحیح نامنفی باشد.');
        }
        return ['quantity_above'=>$threshold, 'one_time_per_customer'=>true];
    }

    public static function used(array $state, int $offer, int $customer, int $revision = 0): bool
    {
        foreach ($state['offer_usages'] ?? [] as $use) {
            if ((int)($use['offer_id'] ?? 0) === $offer && (int)($use['customer_id'] ?? 0) === $customer
                && (!$revision || (int)($use['order_id'] ?? 0) !== $revision)) return true;
        }
        foreach ($state['orders'] ?? [] as $order) {
            if ((int)($order['offer_id'] ?? 0) === $offer && (int)($order['customer_id'] ?? 0) === $customer
                && (!$revision || (int)($order['id'] ?? 0) !== $revision)) return true;
        }
        return false;
    }

    /** Restricted staff projection. Include older orders missing a usage log only once. */
    public static function report(array $state, int $offer): array
    {
        $customers = [];
        foreach ($state['customers'] ?? [] as $c) {
            $customers[(int)$c['id']] = trim((string)($c['name'] ?? '')) ?: (string)($c['company'] ?? '');
        }
        $orders = [];
        foreach ($state['orders'] ?? [] as $order) $orders[(int)$order['id']] = $order;
        $rows = [];
        $seen = [];
        $append = static function(array $use, int $id) use (&$rows, &$seen, $orders, $customers): void {
            if ($id > 0 && isset($seen[$id])) return;
            $o = $orders[$id] ?? [];
            $customer = (int)($use['customer_id'] ?? $o['customer_id'] ?? 0);
            $actor = $use['username'] ?? $use['used_by'] ?? $o['created_by'] ?? '';
            $rows[] = [
                'username'=>is_string($actor) ? $actor : '',
                'customer_id'=>$customer,
                'customer'=>$customers[$customer] ?? '',
                'number'=>(string)($o['number'] ?? $use['order_number'] ?? ''),
                'at'=>(string)($use['used_at'] ?? $use['created_at'] ?? $use['at'] ?? $o['created_at'] ?? ''),
            ];
            $seen[$id] = true;
        };
        foreach ($state['offer_usages'] ?? [] as $use) {
            if ((int)($use['offer_id'] ?? 0) === $offer) $append($use,(int)($use['order_id'] ?? 0));
        }
        foreach ($orders as $id=>$order) {
            if ((int)($order['offer_id'] ?? 0) === $offer) $append([], $id);
        }
        usort($rows, static fn($a,$b)=>strcmp($b['at'],$a['at']));
        return $rows;
    }
}

