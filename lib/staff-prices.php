<?php
declare(strict_types=1);
require_once __DIR__.'/customer-price-access.php';

final class StaffPrices
{
    private const LABELS = [
        'panel_cash'=>'پنل نقدی', 'panel_7d'=>'پنل ۷ روزه', 'panel_1m'=>'پنل یک‌ماهه',
        'serial_1_50'=>'سریال آزاد ۱ تا ۵۰', 'serial_51_200'=>'سریال آزاد ۵۱ تا ۲۰۰', 'sales_agent'=>'عامل فروش',
    ];

    public static function catalog(array $state, int $id): array
    {
        foreach ($state['customers'] as $customer) {
            if ($id>0 && (int)$customer['id']===$id && empty($customer['deleted'])) {
                $groups = ghadir_customer_price_groups($customer);
                break;
            }
        }
        if (!isset($groups)) throw new DomainException('مشتری معتبر انتخاب کنید.');
        $result = [];
        foreach ($state['products'] as $product) {
            if (!empty($product['deleted'])) continue;
            $name = trim($product['name']);
            $prices = ($product['prices'] ?? []) + ['panel_cash'=>$product['price'] ?? 0];
            foreach (self::LABELS as $key=>$label) {
                $value = filter_var($prices[$key] ?? null,FILTER_VALIDATE_INT);
                if ($value>0 && ghadir_price_key_allowed($key,$groups)) {
                    $result[$name][$key] = ['label'=>$label,'unit'=>$value];
                }
            }
        }
        return $result;
    }

    public static function snapshot(array $order): array
    {
        return [(int)$order['customer_id'],array_map(static fn($row)=>[$row['product'],(int)$row['qty']],$order['items'])];
    }

    public static function failedAttempt(array $state, array $order): bool
    {
        $online = $order['irankish_order_payment'] ?? [];
        return !empty($online['invoice_link']) && !empty($online['attempt'])
            && empty($online['claim']) && empty($online['receipt'])
            && !isset($state['irankish_wallet_payments'][$online['attempt']])
            && empty($order['credit_checkout']['credit_reserved'])
            && empty($order['credit_checkout']['wallet_reserved']);
    }

    public static function checkEdit(array $state, array $before, array $request): void
    {
        if (($before['status'] ?? '') !== 'ثبت شده' || ($before['payment_status'] ?? '') !== 'پرداخت نشده'
            || ($before['approval_status'] ?? '') !== 'تأیید شده' || !empty($before['deleted'])
            || !empty($before['approved_at']) || !empty($before['purchase_items'])
            || !empty($before['native_settlement']) || !empty($before['invoice_amendment'])
            || !empty($before['payment_details']) || !empty($before['order_receipt_reviews'])
            || !empty($before['credit_repayments']) || !empty($before['wallet_payment'])
            || !empty($before['wallet_amount']) || !empty($before['agent_settlement_review'])
            || !in_array($before['payment_method'] ?? '', ['', 'cash','نقدی'],true)
            || !in_array($before['requested_payment_method'] ?? '', ['', 'cash'],true)) {
            fail('امکان تغییر قیمت این سفارش وجود ندارد.',409);
        }
        if (($request['prior_total'] ?? null) !== (int)(($before['approved_total'] ?? 0) ?: ($before['estimated_total'] ?? 0))) {
            fail('مبلغ تغییر کرده است. سفارش را دوباره باز کنید.',409);
        }
        if ((!empty($before['irankish_order_payment']) || !empty($before['credit_checkout'])) && !self::failedAttempt($state,$before)) {
            fail('ابتدا وضعیت پرداخت ایران‌کیش را مشخص کنید. مبلغ سفارش دارای درخواست پرداخت قابل تغییر نیست.',409);
        }
    }

    public static function edit(array $state, array &$order, array $before, array $request): void
    {
        if ($order['id'] !== $before['id'] || !empty($order['approved_at'])
            || ($order['payment_status'] ?? '') !== 'پرداخت نشده') fail('وضعیت سفارش تغییر کرده است.',409);
        if (self::failedAttempt($state,$before)) unset($order['irankish_order_payment'],$order['credit_checkout']);
        unset($order['staff_manual_invoice'],$order['staff_invoice_total'],$order['staff_cash_at_creation']);
        if (!empty($before['staff_cash_at_creation'])) unset($order['requested_payment_method']);
        $order['approved_total'] = null;
        try {
            self::apply($state,$order,$request);
        } catch (DomainException $error) {
            fail($error->getMessage(),422);
        }
        $order['approved_total'] = $order['estimated_total'];
        if (!empty($order['staff_invoice_total'])) $order['staff_cash_at_creation'] = true;
    }

    public static function apply(array $state, array &$order, array $request): void
    {
        $id = (int)$order['customer_id'];
        if ($id !== ($request['customer_id'] ?? null)) throw new DomainException('مشتری تغییر کرده است.');
        $catalog = self::catalog($state,$id);
        $manual = $request['manual_total'] ?? null;
        if ($manual !== null) {
            if (!is_int($manual) || $manual < 1 || $manual > 9007199254740991 || empty($order['items'])
                || !empty($order['approved_total']) || !empty($order['irankish_order_payment'])) {
                throw new DomainException('مبلغ دستی فاکتور معتبر نیست.');
            }
            foreach ($request['items'] as $item) {
                if (!empty($item['price_key'])) throw new DomainException('فقط یک روش قیمت‌گذاری انتخاب کنید.');
            }
            // A manual amount prices the entire invoice, not each unit at the old catalog price.
            foreach ($order['items'] as &$manualRow) {
                unset($manualRow['unit_price'], $manualRow['line_total']);
                $manualRow['price_key'] = 'manual';
                $manualRow['price_label'] = 'مبلغ دستی فاکتور';
            }
            unset($manualRow);
            $order['staff_manual_invoice'] = self::snapshot($order);
            $total = $manual;
        } else {
            $rows = [];
            $total = 0;
            foreach ($request['items'] as $item) {
                $name = trim($item['product']);
                $qty = $item['qty'];
                $key = $item['price_key'] ?? '';
                $price = $catalog[$name][$key] ?? null;
                if (!$price || $price['unit'] !== ($item['quoted_unit'] ?? null)) {
                    throw new DomainException('قیمت یا دسترسی مشتری تغییر کرده است. قیمت‌ها را به‌روز کنید.');
                }
                if (!is_int($qty) || $qty<1 || isset($rows[$name]) ||
                    ($key==='serial_1_50' && $qty>50) || ($key==='serial_51_200' && ($qty<51 || $qty>200))) {
                    throw new DomainException('تعداد یا رده قیمت معتبر نیست. هر مدل را در یک ردیف وارد کنید.');
                }
                $line = $qty*$price['unit'];
                $total += $line;
                if (!is_int($total) || $total>9007199254740991) throw new DomainException('مبلغ خارج از محدوده است.');
                $rows[$name] = ['price_key'=>$key,'price_label'=>$price['label'],'unit_price'=>$price['unit'],'line_total'=>$line,'qty'=>$qty];
            }
            foreach ($order['items'] as &$row) {
                $name = trim($row['product']);
                if (!isset($rows[$name]) || $rows[$name]['qty']!==(int)$row['qty']) throw new DomainException('اقلام سفارش تغییر کرده‌اند.');
                $row = array_replace($row,$rows[$name]);
                unset($rows[$name]);
            }
            if ($rows || !$total || !empty($order['approved_total'])) throw new DomainException('مبلغ فاکتور قابل ثبت نیست.');
        }
        if (($request['staff_cash'] ?? false) === true) {
            if (!empty($order['native_settlement']) || !empty($order['credit_checkout'])
                || !in_array($order['requested_payment_method'] ?? '', ['', 'cash'], true)
                || !in_array($order['payment_method'] ?? '', ['', 'نقدی','cash'], true)
                || ($order['payment_status'] ?? '') !== 'پرداخت نشده') {
                throw new DomainException('روش تسویه با پرداخت نقدی سازگار نیست.');
            }
            $order['requested_payment_method'] = 'cash';
            $order['staff_invoice_total'] = $total;
        }
        $order['estimated_total'] = $total;
    }
}

function staffPricedOrderDb(bool $write, Closure $create)
{
    $body = json_decode(file_get_contents('php://input'),true);
    if (empty($body['staff_priced'])) return db($write,$create);
    return db(true, staffPricingCallback($body, $create));
}

/** Keep expected validation failures out of the storage layer's generic exception handler. */
function staffPricingCallback(array $body, Closure $create): Closure
{
    return static function(array &$state) use ($create,$body) {
        $before = count($state['orders']);
        $existing = array_column($state['orders'],'id');
        $result = $create($state);
        if (count($state['orders']) !== $before+1 || !isset($result['id']) || in_array($result['id'],$existing)) {
            fail('ثبت قیمت ممکن نشد.',422);
        }
        foreach ($state['orders'] as &$order) {
            if ((string)$order['id'] !== (string)$result['id']) continue;
            // Only the freshly appended manual order can have its provisional total replaced.
            $automatic = ($order['approval_status'] ?? '') === 'تأیید شده'
                && isset($order['estimated_total'], $order['approved_total'])
                && $order['approved_total'] === $order['estimated_total'];
            if (!empty($order['approved_at']) || !empty($order['irankish_order_payment'])
                || ($order['payment_status'] ?? '') !== 'پرداخت نشده'
                || ($order['status'] ?? '') !== 'ثبت شده'
                || (!$automatic && in_array($order['approval_status'] ?? '', ['تأیید شده','رد شده','تأیید نشد'],true))
                || (!empty($order['approved_total']) && $order['approved_total'] !== ($order['estimated_total'] ?? null))) {
                fail('تغییر مبلغ سفارش تأییدشده یا تسویه‌شده مجاز نیست.',422);
            }
            // The legacy creator seeds both fields with the same default catalog total.
            $order['approved_total'] = null;
            try {
                StaffPrices::apply($state,$order,$body);
            } catch (DomainException $error) {
                // fail terminates the request before the database callback can commit.
                fail($error->getMessage(),422);
            }
            if ($automatic) {
                $order['approved_total'] = $order['estimated_total'];
                if (!empty($order['staff_invoice_total'])) $order['staff_cash_at_creation'] = true;
            }
            return array_replace($result,array_intersect_key($order,$result));
        }
        fail('سفارش یافت نشد.',422);
    };
}
