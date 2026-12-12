<?php
declare(strict_types=1);

/** Prepare read-only invoice and payment labels without changing order or accounting state. */
final class GpOrderDisplay
{
    /** Attach the latest sent or customer-approved proposal to an order view. */
    public static function decorate(array $order, array $state = []): array
    {
        $history = $order['amendments'] ?? [];
        $proposal = self::visibleAmendment($history);
        if (in_array($proposal['status'] ?? '', ['pending', 'accepted'], true)) {
            $order['invoice_amendment'] = [
                'status' => $proposal['status'],
                'items_applied' => !empty($proposal['items_applied']),
                'label' => $proposal['status'] === 'accepted'
                    ? 'اصلاحیه پذیرفته‌شده توسط مشتری' : 'فاکتور پیشنهادی · در انتظار پاسخ مشتری',
                'total' => $proposal['total'],
                'invoice' => (string) ($proposal['invoice'] ?? ''),
                'shipping' => (string) ($proposal['shipping'] ?? ''),
                'items' => array_map(static function (array $line, int $position) use ($proposal): array {
                    return [
                        'product' => $line['product'], 'qty' => $line['quantity'], 'unit_price' => $line['unit'],
                        'line_total' => $line['quantity'] * $line['unit'],
                    ] + (!empty($proposal['items_applied']) ? ['original_index' => $position]
                        : (array_key_exists('original_index', $line) ? ['original_index' => $line['original_index']] : []));
                }, $proposal['items'], array_keys($proposal['items'])),
            ];
        }

        $wallet = self::walletPayment($state, $order);
        if ($wallet !== null) $order['wallet_payment'] = $wallet;
        else unset($order['wallet_payment']);
        $receipt = $order['irankish_order_payment']['receipt'] ?? [];
        $online = (int) ($receipt['amount'] ?? 0);
        if ($online > 0 && !empty($receipt['reference'])) {
            $terms = $order['native_settlement'] ?? [];
            $cash = max((int) ($terms['cash_amount'] ?? 0), (int) ($order['credit_checkout']['cash_required'] ?? 0));
            $mixed = $cash > $online || !empty($terms['check_amount']) || !empty($terms['credit_amount'])
                || !empty($order['credit_checkout']['wallet_reserved']);
            $order['online_payment_label'] = $mixed ? 'ترکیبی شامل پرداخت آنلاین' : 'پرداخت آنلاین';
            $order['payment_method_label'] = $order['online_payment_label'];
            $order['online_payment_receipt'] = [
                'status' => 'پرداخت موفق',
                'reference' => (string) $receipt['reference'],
                'amount' => $online,
                'at' => (string) ($receipt['at'] ?? ''),
            ];
        }
        return $order;
    }

    /** Show audited wallet debits separately from an unspent reservation; never alter settlement. */
    private static function walletPayment(array $state, array $order): ?array
    {
        $id = (int)($order['id'] ?? 0);
        $customer = (int)($order['customer_id'] ?? 0);
        if ($id < 1 || $customer < 1) return null;
        $paid = 0;
        foreach ($state['customer_wallet'][$customer] ?? [] as $entry) {
            if ((int)($entry['order_id'] ?? 0) !== $id || !in_array($entry['source'] ?? '', ['order_purchase','credit_repayment'], true)) continue;
            $amount = $entry['amount'] ?? 0;
            if (is_int($amount) && $amount < 0) $paid -= $amount;
        }
        $reserved = 0;
        if (empty($order['deleted']) && ($order['status'] ?? '') !== 'لغو شد'
            && in_array($order['approval_status'] ?? '', ['در انتظار تأیید','نیازمند اصلاح'], true)) {
            $reserved = max(0, (int)($order['credit_checkout']['wallet_reserved'] ?? 0));
        }
        return $paid > 0 || $reserved > 0 ? ['paid'=>$paid,'reserved'=>$reserved] : null;
    }

    /** Keep showing the last accepted revision if a newer proposal was rejected. */
    private static function visibleAmendment(array $history): ?array
    {
        $latest = $history ? end($history) : null;
        if (($latest['status'] ?? '') === 'pending') return $latest;
        foreach (array_reverse($history) as $proposal) {
            if (($proposal['status'] ?? '') === 'accepted') return $proposal;
        }
        return null;
    }

    /** Format the existing authenticated customer order list for older app versions. */
    public static function customerOrders(array $actor, array $orders): array
    {
        if (!in_array('customer', $actor['roles'] ?? [], true)) return $orders;
        $customer = (int) ($actor['customer_id'] ?? 0);
        foreach ($orders as $index => $order) {
            if (!is_array($order) || $customer < 1 || (int) ($order['customer_id'] ?? 0) !== $customer) continue;
            $view = self::decorate($order);
            $invoice = $view['invoice_amendment'] ?? null;
            if ($invoice !== null) {
                // Keep the original payable fields for existing payment actions.
                $view['items'] = $invoice['items'];
                $view['purchase_items'] = $view['items'];
            }
            $orders[$index] = $view;
        }
        return $orders;
    }

    /** Emit the projected list through the router's existing response helper. */
    public static function respondCustomer(array $actor, array $result, int $status = 200): void
    {
        if (isset($result['orders']) && is_array($result['orders'])) {
            $result['orders'] = self::customerOrders($actor, $result['orders']);
        } else {
            $result = self::customerOrders($actor, $result);
        }
        out($result, $status);
    }
}
