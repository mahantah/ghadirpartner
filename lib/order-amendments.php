<?php
declare(strict_types=1);

/** Manage customer-approved proposals separately from the live order and its ledgers. */
final class GpOrderAmendments
{
    private const PARTS = ['cash_amount', 'check_amount', 'credit_amount', 'wallet_amount'];
    private const PURCHASE_TYPES = ['serial', 'panel', 'agent'];
    private const UNDISPATCHED = ['در انتظار تأیید سفارش', 'ثبت شده', 'در حال آماده سازی', 'آماده ارسال'];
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
        if ($latest !== null) unset($latest['order_hash'], $latest['request_hash'], $latest['quantities_applied']);
        $current = $this->eligible($order) ? self::current($order) : null;
        if ($current !== null && isset($order['amendment_invoice_adjustment'])) {
            $current['invoice_adjustment'] = $order['amendment_invoice_adjustment'];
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
            'terms' => $terms, 'order_hash' => self::orderHash($order), 'actor' => $actor, 'at' => $now,
        ];
    }

    /** Return the finance-approved split while it still matches the current order. */
    public function mixedTerms(array $order): ?array
    {
        $approval = $order['amendment_mixed_approval'] ?? [];
        return ($approval['order_hash'] ?? null) === self::orderHash($order) ? $approval['terms'] : null;
    }

    /** Record or resend a proposal without touching operational totals, payments or shipping. */
    public function propose(array &$order, array $request, string $key, string $reason, string $now, ?array $availableModels = null): array
    {
        if (!$this->eligible($order)) throw new DomainException('این سفارش برای اصلاحیهٔ مشتری قابل انتخاب نیست.', 409);
        $input = $request['proposal'] ?? null;
        [$proposal, $subtotal] = $this->validate($input, self::shipping($order) !== '');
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
            $currentModels = array_column(self::current($order)['items'], 'product');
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
        $current = self::current($order);
        $proposal += [
            'id' => $key, 'version' => count($history) + 1, 'status' => 'pending',
            'reason' => $reason, 'sent_at' => $now, 'previous_total' => $current['total'],
            'difference' => $proposal['total'] - $current['total'], 'checked' => [],
            'order_hash' => self::orderHash($order), 'request_hash' => $fingerprint,
        ];
        $history[$key] = $proposal;
        $order['amendments'] = $history;
        return $proposal;
    }

    /** Accept or reject exactly the latest proposal using the authenticated order owner. */
    public function decide(array &$order, string $id, string $decision, string $now): array
    {
        $entry = &$this->latest($order, $id);
        if ($entry['status'] === $decision) return $entry;
        if ($entry['status'] !== 'pending' || $entry['order_hash'] !== self::orderHash($order)) {
            throw new DomainException('سفارش یا اصلاحیه تغییر کرده است. جزئیات جدید را بررسی کنید.', 409);
        }
        $entry['status'] = $decision;
        $entry['decided_at'] = $now;
        return $entry;
    }

    /** Reconcile accepted quantity-only changes through the existing database transaction. */
    public static function quantityCallback(callable $callback): Closure
    {
        return static function (array &$state) use ($callback) {
            foreach (array_keys($state['orders'] ?? []) as $index) {
                self::applyAcceptedQuantities($state['orders'][$index], $state['inventory'] ?? []);
            }
            return $callback($state);
        };
    }

    /** Apply the accepted quantities when the original purchase rows and allocated serials still allow it. */
    public static function applyAcceptedQuantities(array &$order, array $inventory): bool
    {
        if (empty($order['amendments']) || !empty($order['deleted'])
            || !empty($order['exit_items']) || !empty($order['exit_device_qty'])
            || !empty($order['shipment_batches'])
            || !in_array($order['status'] ?? '', self::UNDISPATCHED, true)) {
            return false;
        }
        $key = self::applicableRevision($order['amendments']);
        if ($key === null) return false;
        $revision = $order['amendments'][$key];
        if (!empty($revision['quantities_applied']) || ($revision['order_hash'] ?? '') !== self::orderHash($order)) {
            return false;
        }

        $purchase = $order['purchase_items'] ?? [];
        $proposed = $revision['items'] ?? [];
        if ($purchase === [] || count($purchase) !== count($proposed)) return false;
        $used = [];
        $changed = [];
        $before = [];
        $after = [];
        foreach ($proposed as $position => $line) {
            $index = array_key_exists('original_index', $line) ? $line['original_index'] : $position;
            $product = $line['product'];
            if ($index === null || isset($used[$index]) || ($purchase[$index]['product'] ?? '') !== $product) {
                return false;
            }
            $used[$index] = true;
            $before[$product] = ($before[$product] ?? 0) + (int) $purchase[$index]['qty'];
            if ((int) $purchase[$index]['qty'] !== $line['quantity']) {
                $changed[$product] = true;
                $purchase[$index]['qty'] = $line['quantity'];
                $purchase[$index]['line_total'] = $line['quantity'] * (int) ($purchase[$index]['unit_price'] ?? $purchase[$index]['price'] ?? 0);
            }
            $after[$product] = ($after[$product] ?? 0) + $line['quantity'];
        }
        if ($changed === []) return false;

        $byProduct = [];
        foreach ($purchase as $line) $byProduct[$line['product']][] = $line;
        $items = $order['items'] ?? [];
        $seen = [];
        foreach ($items as &$item) {
            $product = $item['product'];
            if (isset($seen[$product]) || ($before[$product] ?? null) !== (int) $item['qty']) return false;
            $seen[$product] = true;
            if (!isset($changed[$product])) continue;
            $quantity = $after[$product];
            if ($quantity < $before[$product] && self::allocatedCount($order, $item, $inventory) > $quantity) return false;
            if (isset($item['purchase_lines'])) $item['purchase_lines'] = $byProduct[$product];
            $item['qty'] = $quantity;
            $item['line_total'] = array_sum(array_map(static function (array $line): int {
                return (int) ($line['line_total'] ?? ((int) $line['qty'] * (int) ($line['unit_price'] ?? $line['price'] ?? 0)));
            }, $byProduct[$product]));
            if (count($byProduct[$product]) > 1) {
                $item['unit_price'] = $item['line_total'] / $quantity;
            }
        }
        unset($item);
        if (count($seen) !== count($before)) return false;
        $current = self::current($order);
        $order['amendment_invoice_adjustment'] ??= $current['total'] - array_sum(array_map(
            static fn (array $line): int => $line['quantity'] * $line['unit'], $current['items']
        ));
        $order['purchase_items'] = $purchase;
        $order['items'] = $items;
        $order['amendments'][$key]['quantities_applied'] = true;
        return true;
    }

    private static function applicableRevision(array $history): ?string
    {
        // Keep a newer pending proposal's original basis stable until the customer decides.
        if (($history[array_key_last($history)]['status'] ?? '') === 'pending') return null;
        foreach (array_reverse($history, true) as $key => $revision) {
            if (($revision['status'] ?? '') === 'accepted') return (string) $key;
        }
        return null;
    }

    private static function allocatedCount(array $order, array $item, array $inventory): int
    {
        $serials = $item['serials'] ?? [];
        foreach ($inventory as $unit) {
            if ((int) ($unit['order_id'] ?? 0) === (int) $order['id']
                && ($unit['product'] ?? '') === $item['product'] && !empty($unit['serial'])) {
                $serials[] = (string) $unit['serial'];
            }
        }
        return count(array_unique($serials));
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

    private static function current(array $order): array
    {
        return [
            'total' => (int) (($order['approved_total'] ?? 0) ?: ($order['estimated_total'] ?? 0)),
            'invoice' => (string) ($order['invoice_type'] ?? ''),
            'shipping' => self::shipping($order),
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

    private static function orderHash(array $order): string
    {
        return hash('sha256', serialize([self::current($order), $order['status'] ?? '',
            $order['payment_status'] ?? '', $order['customer_id'] ?? 0]));
    }

    private static function shipping(array $order): string
    {
        return trim((string) ($order['shipping_type'] ?? ''));
    }

    private function basis(array $order): string
    {
        $last = array_key_last($order['amendments'] ?? []);
        return hash('sha256', serialize([self::orderHash($order), $last, $order['amendments'][$last] ?? null, $order['amendment_mixed_approval'] ?? null]));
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
