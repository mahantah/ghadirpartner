<?php
declare(strict_types=1);

require_once __DIR__.'/irankish-wallet.php';

final class GpInvoiceLink
{
    public static function amount(array $order): int
    {
        return self::rejection($order) === null
            ? GpIranKishOrderPayment::positiveAmount($order['estimated_total']) : 0;
    }

    /** Return a safe explanation for the same rules used by launch and reconciliation. */
    public static function rejection(array $order): ?string
    {
        $total = GpIranKishOrderPayment::positiveAmount($order['estimated_total'] ?? null);
        $payment = $order['irankish_order_payment'] ?? [];
        $terms = $order['native_settlement'] ?? [];
        $method = ($order['requested_payment_method'] ?? '') ?: ($order['payment_method'] ?? '');
        if (!empty($order['deleted']) || ($order['customer_id'] ?? 0) < 1) return 'سفارش یا مشتری معتبر نیست.';
        if (!empty($payment['receipt'])) return 'پرداخت ایران‌کیش قبلاً تأیید شده است.';
        if (!empty($payment['claim'])) return 'پرداخت قبلی در حال بررسی است. لینک جدید صادر نمی‌شود.';
        if (($order['payment_status'] ?? '') !== 'پرداخت نشده') return 'وضعیت فاکتور «پرداخت نشده» نیست. گردش پرداخت‌ها را بررسی کنید.';
        if (!empty($order['returns']) || !empty($order['exchanges'])) return 'برای سفارش دارای مرجوعی یا تعویض لینک پرداخت صادر نمی‌شود.';
        if (!GpIranKishOrderPayment::stageAllowed($order))
            return 'مرحلهٔ سفارش برای پرداخت آنلاین مجاز نیست.';
        if (!empty($order['approved_at'])) return 'فاکتور قبلاً تأیید نهایی شده است. ابتدا وضعیت مالی را بررسی کنید.';
        if (in_array($order['approval_status'] ?? '', ['رد شده','تأیید نشد'],true)) return 'سفارش رد شده است.';
        if (!$total) return 'مبلغ فاکتور باید عدد صحیح مثبت به تومان باشد. قیمت را در ویرایش سفارش بررسی کنید.';
        if (!in_array($method,['cash','نقدی'],true)) return 'روش تسویه نقدی نیست. روش پرداخت سفارش را بررسی کنید.';
        if (!empty($order['invoice_amendment'])) return 'برای فاکتور اصلاحیه ثبت شده است. ابتدا وضعیت اصلاحیه را بررسی کنید.';
        if (!empty($order['agent_settlement_review'])) return 'تسویه عامل فروش نیاز به بررسی مالی دارد.';
        if (!empty($order['order_receipt_reviews'])) return 'برای این سفارش فیش ثبت شده است. بررسی فیش‌ها را باز کنید.';
        if (!empty($order['payment_details'])) return 'جزئیات پرداخت قبلی ثبت شده است. بخش پرداخت و مدارک را بررسی کنید.';
        if (!empty($order['credit_repayments']) || !empty($terms['credit_amount'])) return 'برای این سفارش اعتبار یا بازپرداخت ثبت شده است.';
        if (!empty($order['wallet_amount']) || !empty($order['wallet_payment']) || !empty($terms['wallet_amount']))
            return 'کیف پول در تسویه این سفارش استفاده شده است.';
        if (!empty($terms['check_amount'])) return 'بخشی از مبلغ سفارش با چک تسویه می‌شود.';
        if (($terms['cash_amount'] ?? $total) !== $total) return 'سهم نقدی با کل مبلغ فاکتور برابر نیست.';
        if (!empty($payment['amount']) && $payment['amount'] !== $total) return 'مبلغ درخواست قبلی ایران‌کیش تغییر کرده است. وضعیت آن را بررسی کنید.';
        if (isset($order['staff_invoice_total']) && GpIranKishOrderPayment::positiveAmount($order['staff_invoice_total']) !== $total)
            return 'مبلغ ذخیره‌شده برای لینک با جمع فاکتور متفاوت است. قیمت را در ویرایش سفارش بررسی کنید.';
        if (isset($order['staff_manual_invoice'])) {
            require_once __DIR__.'/staff-prices.php';
            if (!isset($order['staff_invoice_total']) || empty($order['items']) || StaffPrices::snapshot($order) !== $order['staff_manual_invoice'])
                return 'مشتری، اقلام یا تعداد با فاکتور دستی مطابقت ندارد. مبلغ دستی را دوباره بررسی کنید.';
        } elseif (isset($order['staff_invoice_total'])) {
            $sum = 0;
            foreach ($order['items'] ?? [] as $item) {
                $unit = GpIranKishOrderPayment::positiveAmount($item['unit_price'] ?? null);
                $qty = GpIranKishOrderPayment::positiveAmount($item['qty'] ?? null);
                if (!$unit || !$qty || empty($item['price_key'])) return 'قیمت واحد، نوع قیمت یا تعداد یکی از اقلام ثبت نشده است. سفارش را ویرایش کنید.';
                $sum += $unit * $qty;
            }
            if ($sum !== $total) return 'جمع قیمت واحد و تعداد اقلام با مبلغ فاکتور برابر نیست. اقلام را در ویرایش سفارش بررسی کنید.';
        }
        if (!empty($order['approved_total']) && GpIranKishOrderPayment::positiveAmount($order['approved_total']) !== $total)
            return 'مبلغ تأییدشده با مبلغ فعلی فاکتور متفاوت است.';
        if (!empty($order['approved_total']) && !GpIranKishOrderPayment::staffCashAtCreation($order))
            return 'تسویه کامل نقدی ایران‌کیش برای این فاکتور تأیید نشده است. در ویرایش سفارش مبلغ و تیک تسویه کامل نقدی را بررسی و ذخیره کنید.';
        $summary = (new GpCreditCheckout())->summary($order);
        if ($summary && ($summary['cash_remaining'] !== $total || $summary['wallet_amount'] !== 0))
            return 'مانده نقدی با مبلغ فاکتور برابر نیست. مبالغ پرداخت یا رزرو شده را بررسی کنید.';
        $order['irankish_order_payment']['amount'] = $total;
        $order['irankish_order_payment']['invoice_link'] = true;
        return (new GpIranKishOrderPayment())->payable($order) ? null : 'وضعیت تأیید سفارش اجازه صدور لینک جدید نمی‌دهد.';
    }

    /** Only the verified receipt is exposed, never a token, claim or attempt. */
    public static function receipt(array $order): ?array
    {
        $receipt = $order['irankish_order_payment']['receipt'] ?? [];
        $amount = GpIranKishOrderPayment::positiveAmount($receipt['amount'] ?? null);
        if (!$amount || empty($receipt['reference'])) return null;
        return ['amount'=>$amount, 'reference'=>(string)$receipt['reference'], 'at'=>(string)($receipt['at'] ?? '')];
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
