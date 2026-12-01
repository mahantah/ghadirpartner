<?php
declare(strict_types=1);

require_once __DIR__.'/native-order-flow.php';

/** Reconcile accepted fulfillment changes while keeping accounting under its existing review flow. */
final class GpOrderAmendments
{
    private const PARTS = ['cash_amount', 'check_amount', 'credit_amount', 'wallet_amount'];
    private const PURCHASE_TYPES = ['serial', 'panel', 'agent'];
    private const OPEN_FULFILLMENT_STAGES = ['در انتظار تأیید سفارش', 'ثبت شده', 'در حال آماده سازی', 'آماده ارسال'];
    private array $policy;

    /** Reuse the configured follow-up limits for amounts and text. */
    public function __construct(array $policy)
    {
        $this->policy = $policy;
    }

    /** Identify orders with a customer-facing purchase snapshot. */
    public function eligible(array $order): bool
    {
        return (int) ($order['customer_id'] ?? 0) > 0
            && !empty($order['purchase_items'])
            && in_array($order['source'] ?? 'customer', ['', 'customer'], true);
    }

    /** Describe the saved proposal for the order owner's app inbox. */
    public function customerInvoiceMessage(array $proposal, int $limit): string
    {
        $body = 'اصلاحیهٔ شماره '.$proposal['version'].' · مبلغ نهایی پیشنهادی '
            .number_format($proposal['total']).' تومان';
        $footer = "\nبرای مشاهده همه اقلام و اعلام نظر، جزئیات سفارش را از «سفارش‌های من» باز کنید.";
        foreach ($proposal['items'] as $item) {
            $line = "\n".$item['product'].' · '.number_format($item['quantity']).' عدد × '
                .number_format($item['unit']).' تومان = '.number_format($item['quantity'] * $item['unit']).' تومان';
            if (strlen($body.$line.$footer) > $limit) break;
            $body .= $line;
        }
        return $body.$footer;
    }

    /** List models backed by unallocated units in the customer order warehouse. */
    public function availableModels(array $inventory, int $warehouse): array
    {
        $models = [];
        foreach ($inventory as $unit) {
            if (!empty($unit['order_id']) || (int) ($unit['warehouse_id'] ?? $warehouse) !== $warehouse) continue;
            $name = trim((string) ($unit['product'] ?? ''));
            if ($name !== '') $models[$name] = $name;
        }
        natcasesort($models);
        return array_values($models);
    }

    /** Give staff a prefilled form from the recorded version and expose the latest proposal. */
    public function summary(array $order): array
    {
        $history = $order['amendments'] ?? [];
        $latest = $history ? end($history) : null;
        if ($latest !== null) unset($latest['order_hash'], $latest['request_hash']);
        $current = $this->eligible($order) ? $this->current($order) : null;
        if ($current !== null && isset($order['applied_amendment_adjustment'])) {
            $current['invoice_adjustment'] = $order['applied_amendment_adjustment'];
        }
        return [
            'can_propose_amendment' => $this->eligible($order),
            'amendment' => $latest,
            'amendment_basis' => $this->basis($order),
            'amendment_mixed_terms' => $this->mixedTerms($order),
            'amendment_current' => $current,
        ];
    }

    /** Permit precisely the amounts approved by finance for this revision of this order. */
    public function approveMixedTerms(array &$order, string $basis, $input, int $actor, string $now): void
    {
        if (!$this->eligible($order)) {
            throw new DomainException('این سفارش برای اصلاحیهٔ مشتری قابل انتخاب نیست.', 409);
        }
        if (!is_array($input)) throw new DomainException('مبالغ تسویه را وارد کنید.', 422);
        $remaining = $this->policy['max_amount'];
        $terms = [];
        foreach (self::PARTS as $part) {
            $min = in_array($part, ['check_amount', 'credit_amount'], true) ? 1 : 0;
            $max = $part === 'wallet_amount' ? 0 : $remaining;
            $terms[$part] = $this->amount($input[$part] ?? null, $min, $max);
            $remaining -= $terms[$part];
        }
        if (isset($order['agent_settlement_review']) && array_sum($terms) !== (int) ($order['estimated_total'] ?? 0)) {
            throw new DomainException('جمع تسویه باید برابر مبلغ فاکتور عامل فروش باشد.', 422);
        }
        $existing = $this->mixedTerms($order);
        if ($existing === $terms) return;
        if ($basis !== $this->basis($order)) {
            throw new DomainException('سفارش تغییر کرده است. جزئیات را دوباره باز کنید.', 409);
        }
        $order['amendment_mixed_approval'] = [
            'terms' => $terms, 'order_hash' => $this->orderHash($order), 'actor' => $actor, 'at' => $now,
        ];
    }

    /** Return the finance-approved split while it still matches the current order. */
    public function mixedTerms(array $order): ?array
    {
        $approval = $order['amendment_mixed_approval'] ?? [];
        return ($approval['order_hash'] ?? null) === $this->orderHash($order) ? $approval['terms'] : null;
    }

    /** Record or resend a proposal without touching operational totals, payments or shipping. */
    public function propose(array &$order, array $request, string $key, string $reason, string $now, ?array $availableModels = null): array
    {
        if (!$this->eligible($order)) throw new DomainException('این سفارش برای اصلاحیهٔ مشتری قابل انتخاب نیست.', 409);
        $input = $request['proposal'] ?? null;
        [$proposal, $subtotal] = $this->validate($input, $this->shipping($order) !== '');
        $basis = $request['basis'] ?? '';
        $fingerprint = hash('sha256', serialize([$proposal, $reason, $basis]));
        $history = $order['amendments'] ?? [];
        if (isset($history[$key])) {
            if ($history[$key]['request_hash'] !== $fingerprint) {
                throw new DomainException('این درخواست قبلاً با اطلاعات دیگری ثبت شده است.', 409);
            }
            return $history[$key];
        }
        // Historical retries retain their original fingerprint. New proposals must explain any difference from the lines.
        if ($proposal['total'] !== $subtotal + ($proposal['adjustment'] ?? 0)) {
            throw new DomainException('مبلغ فاکتور باید برابر جمع اقلام و تعدیل ثبت‌شده باشد.', 422);
        }
        if ($basis !== $this->basis($order)) {
            throw new DomainException('سفارش یا اصلاحیه تغییر کرده است. جزئیات را دوباره باز کنید.', 409);
        }
        if ($availableModels !== null) {
            $currentModels = array_column($this->current($order)['items'], 'product');
            $used = [];
            foreach ($proposal['items'] as $position => $item) {
                $index = array_key_exists('original_index', $item) ? $item['original_index'] : $position;
                $original = $index !== null && isset($currentModels[$index]) && !isset($used[$index]);
                if (array_key_exists('original_index', $item) && $index !== null && !$original) {
                    throw new DomainException('ردیف مرجع سفارش معتبر نیست.', 422);
                }
                if (!in_array($item['product'], $availableModels, true)
                    && (!$original || $currentModels[$index] !== $item['product'])) {
                    throw new DomainException('مدل انتخاب‌شده در موجودی قابل سفارش نیست.', 409);
                }
                if ($original) $used[$index] = true;
            }
        }
        $settlement = $proposal['settlement'];
        if ($settlement['check_amount'] > 0 && $settlement['credit_amount'] > 0 && $settlement !== $this->mixedTerms($order)) {
            throw new DomainException('ترکیب چک و اعتبار فقط با تأیید همین مبالغ توسط امور مالی مجاز است.', 422);
        }
        $previousKey = array_key_last($history);
        if ($previousKey !== null && $history[$previousKey]['status'] === 'pending') {
            $history[$previousKey]['status'] = 'superseded';
        }
        if ($previousKey !== null && $history[$previousKey]['status'] === 'accepted'
            && (empty($history[$previousKey]['checked']['finance']) || empty($history[$previousKey]['checked']['shipping']))) {
            throw new DomainException('قبل از ارسال اصلاحیهٔ تازه، پیگیری نسخهٔ تأییدشده را تکمیل کنید.', 409);
        }
        $current = $this->current($order);
        $proposal += [
            'id' => $key, 'version' => count($history) + 1, 'status' => 'pending',
            'reason' => $reason, 'sent_at' => $now, 'previous_total' => $current['total'],
            'difference' => $proposal['total'] - $current['total'], 'checked' => [],
            'order_hash' => $this->orderHash($order), 'request_hash' => $fingerprint,
        ];
        $history[$key] = $proposal;
        $order['amendments'] = $history;
        return $proposal;
    }

    /** Accept or reject exactly the latest proposal using the authenticated order owner. */
    public function decide(array &$order, string $id, string $decision, string $now, array $inventory = []): array
    {
        $entry = &$this->latest($order, $id);
        if ($entry['status'] === $decision) return $entry;
        if ($entry['status'] !== 'pending' || $entry['order_hash'] !== $this->orderHash($order)) {
            throw new DomainException('سفارش یا اصلاحیه تغییر کرده است. جزئیات جدید را بررسی کنید.', 409);
        }
        if ($decision === 'accepted' && $this->fulfillmentIsOpen($order)) {
            $this->applyFulfillment($order, $entry, $inventory);
            $entry['items_applied'] = true;
        }
        $entry['status'] = $decision;
        $entry['decided_at'] = $now;
        return $entry;
    }

    private function fulfillmentIsOpen(array $order): bool
    {
        return in_array($order['status'] ?? '', self::OPEN_FULFILLMENT_STAGES, true)
            && empty($order['deleted']) && empty($order['exit_items']) && empty($order['exit_device_qty'])
            && empty($order['shipment_batches']);
    }

    private function applyFulfillment(array &$order, array $proposal, array $inventory): void
    {
        $policy = (new GpOrderPolicyRepository(dirname(__DIR__).'/config/native-order-flow.yaml'))->load();
        $flow = new GpCustomerOrderFlow($policy);
        $original = array_values($order['purchase_items']);
        $serialQuantities = [];
        $subtotal = 0;
        foreach ($proposal['items'] as $line) {
            if ($line['type'] === 'serial') {
                $product = $line['product'];
                $serialQuantities[$product] = ($serialQuantities[$product] ?? 0) + $line['quantity'];
            }
        }
        $purchases = [];
        foreach ($proposal['items'] as $position => $line) {
            $index = array_key_exists('original_index', $line) ? $line['original_index'] : $position;
            $base = $index === null ? [] : ($original[$index] ?? []);
            $priceKey = $base['price_key'] ?? '';
            $product = $line['product'];
            switch ($line['type']) {
                case 'serial':
                    $key = $serialQuantities[$product] <= $policy['serial_tier_threshold'] ? 'serial_1_50' : 'serial_51_200';
                    $label = 'سریال آزاد';
                    break;
                case 'panel':
                    $key = strpos($priceKey, 'panel_') === 0 ? $priceKey : 'panel_cash';
                    $label = 'ثبت در پنل';
                    break;
                default:
                    $key = 'sales_agent';
                    $label = 'عامل فروش';
                    break;
            }
            $total = $line['unit'] * $line['quantity'];
            $subtotal += $total;
            $purchases[] = [
                'product' => $product, 'qty' => $line['quantity'], 'unit_price' => $line['unit'],
                'line_total' => $total, 'price_key' => $key, 'price_label' => $priceKey === $key ? ($base['price_label'] ?? $label) : $label,
                'panel_switch' => $line['switch'],
            ] + ($product === ($base['product'] ?? '') ? $base : []);
        }
        $actualItems = $order['items'] ?? [];
        $actual = array_column($actualItems, null, 'product');
        if (count($actual) !== count($actualItems)) {
            throw new DomainException('اقلام انبار این سفارش نیاز به بررسی دارند.', 409);
        }
        $rows = array_column($flow->fulfillmentItems($purchases), null, 'product');
        $allocated = [];
        foreach ($actual as $product => $row) {
            $allocated[$product] = array_fill_keys($row['serials'] ?? [], true);
        }
        foreach ($inventory as $unit) {
            if ((int) ($unit['order_id'] ?? 0) === (int) $order['id'] && !empty($unit['serial'])) {
                $allocated[$unit['product']][(string) $unit['serial']] = true;
            }
        }
        foreach ($allocated as $product => $serials) {
            if (count($serials) > ($rows[$product]['qty'] ?? 0)) {
                throw new DomainException('تعداد اصلاحیه با سریال‌های تخصیص‌یافته سازگار نیست. از پشتیبانی بخواهید سفارش را بررسی کند.', 409);
            }
        }
        foreach ($rows as $product => &$row) {
            if ($row['qty'] > $policy['maximum_quantity']) {
                throw new DomainException('مجموع تعداد این مدل بیش از حد مجاز است.', 422);
            }
            $row += $actual[$product] ?? ['serials' => []];
        }
        unset($row);
        $order['items'] = array_values($rows);
        $order['purchase_items'] = $purchases;
        $order['applied_amendment_adjustment'] = $proposal['total'] - $subtotal;
    }

    /** Track manual accounting and dispatch follow-up independently after customer acceptance. */
    public function check(array &$order, string $id, string $part, string $now): array
    {
        $entry = &$this->latest($order, $id);
        if ($entry['status'] !== 'accepted') {
            throw new DomainException('ابتدا مشتری باید اصلاحیه را تأیید کند.', 409);
        }
        $entry['checked'][$part] ??= $now;
        return $entry;
    }

    /** Emit one staff queue item until the relevant follow-up is recorded. */
    public function alert(array $order, bool $finance, bool $sales): ?array
    {
        $history = $order['amendments'] ?? [];
        $entry = $history ? end($history) : null;
        if (($entry['status'] ?? '') !== 'accepted' || !(($finance && empty($entry['checked']['finance']))
            || ($sales && empty($entry['checked']['shipping'])))) return null;
        return [
            'kind' => 'amendment_accepted', 'created_at' => $entry['decided_at'],
            'order_id' => (int) $order['id'], 'number' => (string) ($order['number'] ?? ''),
        ];
    }

    private function &latest(array &$order, string $id): array
    {
        if ($id === '' || array_key_last($order['amendments'] ?? []) !== $id) {
            throw new DomainException('نسخهٔ جدیدتری از اصلاحیه وجود دارد.', 409);
        }
        return $order['amendments'][$id];
    }

    private function current(array $order): array
    {
        return [
            'total' => (int) (($order['approved_total'] ?? 0) ?: ($order['estimated_total'] ?? 0)),
            'invoice' => (string) ($order['invoice_type'] ?? ''),
            'shipping' => $this->shipping($order),
            'address' => (string) ($order['shipping_address'] ?? $order['address'] ?? ''),
            'items' => array_values(array_map(static function (array $row): array {
                $type = (string) ($row['price_key'] ?? '');
                if (strpos($type, 'serial_') === 0) $type = 'serial';
                if (strpos($type, 'panel_') === 0) $type = 'panel';
                if ($type === 'sales_agent') $type = 'agent';
                return [
                    'product' => (string) ($row['product'] ?? $row['name'] ?? ''),
                    'quantity' => (int) ($row['qty'] ?? 0),
                    'unit' => (int) ($row['unit_price'] ?? $row['price'] ?? 0),
                    'type' => $type, 'switch' => (string) ($row['panel_switch'] ?? ''),
                ];
            }, $order['purchase_items'] ?? [])),
            'settlement' => array_combine(self::PARTS, array_map(static function (string $part) use ($order): int {
                return (int) ($order['native_settlement'][$part] ?? 0);
            }, self::PARTS)),
        ];
    }

    private function orderHash(array $order): string
    {
        return hash('sha256', serialize([$this->current($order), $order['status'] ?? '',
            $order['payment_status'] ?? '', $order['customer_id'] ?? 0]));
    }

    private function shipping(array $order): string
    {
        return trim((string) ($order['shipping_type'] ?? ''));
    }

    private function basis(array $order): string
    {
        $last = array_key_last($order['amendments'] ?? []);
        return hash('sha256', serialize([$this->orderHash($order), $last, $order['amendments'][$last] ?? null, $order['amendment_mixed_approval'] ?? null]));
    }

    /** @param mixed $input Untrusted proposal from the staff form. */
    private function validate($input, bool $shippingRequired): array
    {
        if (!is_array($input) || !is_array($input['items'] ?? null)
            || !$input['items'] || count($input['items']) > $this->policy['inbox_limit']) {
            throw new DomainException('اقلام اصلاحیه را بررسی کنید.', 422);
        }
        $items = [];
        $subtotal = 0;
        foreach ($input['items'] as $row) {
            if (!is_array($row) || !in_array($row['type'] ?? '', self::PURCHASE_TYPES, true)) {
                throw new DomainException('نوع خرید هر کالا را انتخاب کنید.', 422);
            }
            $quantity = $this->amount($row['quantity'] ?? null, 1, 2147483647);
            $unit = $this->amount($row['unit'] ?? null, 0, intdiv($this->policy['max_amount'] - $subtotal, $quantity));
            $subtotal += $unit * $quantity;
            $items[] = [
                'product' => $this->text($row['product'] ?? null, true),
                'quantity' => $quantity,
                'unit' => $unit,
                'type' => $row['type'], 'switch' => $this->text($row['switch'] ?? '', false),
            ];
            if (array_key_exists('original_index', $row)) {
                $index = $row['original_index'];
                if ($index !== null && (!is_int($index) || $index < 0)) {
                    throw new DomainException('ردیف مرجع سفارش معتبر نیست.', 422);
                }
                $items[count($items) - 1]['original_index'] = $index;
            }
        }
        $total = $this->amount($input['total'] ?? null, 0, $this->policy['max_amount']);
        $remaining = $total;
        $settlement = [];
        $parts = $input['settlement'] ?? null;
        if (!is_array($parts)) throw new DomainException('مبالغ تسویه را وارد کنید.', 422);
        foreach (self::PARTS as $part) {
            $settlement[$part] = $this->amount($parts[$part] ?? null, 0, $remaining);
            $remaining -= $settlement[$part];
        }
        if ($remaining !== 0 || !in_array($input['invoice'] ?? '', ['رسمی', 'غیررسمی'], true)) {
            throw new DomainException('نوع فاکتور و برابری جمع تسویه با مبلغ نهایی را بررسی کنید.', 422);
        }
        if ($settlement['check_amount'] > 0 && $settlement['wallet_amount'] > 0) {
            throw new DomainException('چک با کیف پول ترکیب نمی‌شود.', 422);
        }
        $proposal = [
            'items' => $items, 'total' => $total, 'settlement' => $settlement, 'invoice' => $input['invoice'],
            'shipping' => $this->text($input['shipping'] ?? null, $shippingRequired),
            'address' => $this->text($input['address'] ?? '', false),
        ];
        if (array_key_exists('adjustment', $input)) {
            $proposal['adjustment'] = $this->amount($input['adjustment'], -$subtotal, $this->policy['max_amount'] - $subtotal);
        }
        return [$proposal, $subtotal];
    }

    private function text($value, bool $required): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (($required && $value === '') || mb_strlen($value) > $this->policy['max_note_chars']) {
            throw new DomainException('متن یکی از فیلدهای اصلاحیه را بررسی کنید.', 422);
        }
        return $value;
    }

    private function amount($value, int $minimum, int $maximum): int
    {
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            throw new DomainException('تعداد کالا، مبلغ یا جمع تسویه معتبر نیست.', 422);
        }
        return $value;
    }
}
