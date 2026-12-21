<?php
declare(strict_types=1);

require_once __DIR__.'/irankish-wallet.php';

final class GpInvoiceLink
{
    public static function amount(array $order): int
    {
        $total = $order['estimated_total'] ?? 0;
        if (isset($order['staff_manual_invoice'])) {
            require_once __DIR__.'/staff-prices.php';
            if (empty($order['items']) || StaffPrices::snapshot($order) !== $order['staff_manual_invoice']
                || ($order['staff_invoice_total'] ?? null) !== $total) return 0;
        } elseif (isset($order['staff_invoice_total'])) {
            $sum = 0;
            foreach ($order['items'] ?? [] as $item) {
                if (empty($item['unit_price']) || empty($item['qty']) || empty($item['price_key'])) return 0;
                $sum += $item['unit_price'] * $item['qty'];
            }
            if ($sum !== $total || $total !== $order['staff_invoice_total']) return 0;
        }
        $payment = $order['irankish_order_payment'] ?? [];
        $terms = $order['native_settlement'] ?? [];
        $method = ($order['requested_payment_method'] ?? '') ?: ($order['payment_method'] ?? '');
        if (!is_int($total) || $total <= 0 || ($order['customer_id'] ?? 0) < 1
            || ($order['payment_status'] ?? '') !== 'پرداخت نشده'
            || !in_array($method, ['cash', 'نقدی'], true)
            || (!empty($order['approved_total']) && !GpIranKishOrderPayment::staffCashAtCreation($order)) || !empty($order['invoice_amendment'])
            || !empty($order['agent_settlement_review']) || !empty($order['order_receipt_reviews'])
            || !empty($order['payment_details']) || !empty($order['credit_repayments'])
            || !empty($order['wallet_amount']) || !empty($order['wallet_payment'])
            || !empty($terms['wallet_amount']) || !empty($terms['credit_amount']) || !empty($terms['check_amount'])
            || ($terms['cash_amount'] ?? $total) !== $total
            || !empty($payment['receipt']) || !empty($payment['claim'])
            || (!empty($payment['amount']) && $payment['amount'] !== $total)) return 0;
        $summary = (new GpCreditCheckout())->summary($order);
        if ($summary && ($summary['cash_remaining'] !== $total || $summary['wallet_amount'] !== 0)) return 0;
        $order['irankish_order_payment']['amount'] = $total;
        return (new GpIranKishOrderPayment())->payable($order) ? $total : 0;
    }

    public static function prepare(array &$order): int
    {
        $amount = self::amount($order);
        if (!$amount) throw new DomainException('فقط فاکتور نقدی پرداخت‌نشده با مبلغ قطعی و قبل از تأیید سفارش قابل پرداخت است.', 409);
        if (empty($order['irankish_order_payment']['amount'])) {
            $copy = $order;
            $copy["requested_payment_method"] = "cash";
            (new GpIranKishOrderPayment())->initialize($copy, null, ['cash_online'=>true, 'cash_amount'=>$amount], 0);
            $order["credit_checkout"] = $copy["credit_checkout"];
            $order["irankish_order_payment"] = $copy["irankish_order_payment"];
        }
        $order["irankish_order_payment"]["invoice_link"] = true;
        return $amount;
    }
}
