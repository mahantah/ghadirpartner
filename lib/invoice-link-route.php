<?php
declare(strict_types=1);

if ($p !== '/api/order-followup/invoice-link') return;
header('Cache-Control: no-store');
if ($m !== 'POST') fail('روش درخواست مجاز نیست.', 405);
$actor = auth();
if (!array_intersect($actor['roles'] ?? [], ['admin','finance','sales']) || is_customer_user($actor)) fail('دسترسی مجاز نیست.', 403);
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('درخواست معتبر نیست.', 415);
$body = input();
$check = ($body['check_only'] ?? false) === true;
$recheck = ($body['recheck'] ?? false) === true;
$ack = ($body['ack_paid'] ?? false) === true;
$send = isset($body['send_attempt']);
if ($send && (!is_string($body['send_attempt']) || !preg_match('/^[a-f0-9]{20}$/D',$body['send_attempt']))) fail('شناسه معتبر نیست.',422);
if (!is_array($body) || count($body)!==(($send || $check || $recheck || $ack) ? 2 : 1) || !is_int($body['order_id'] ?? null) || $body['order_id']<1) fail('سفارش معتبر نیست.',422);
require_once __DIR__.'/invoice-link.php';
try {
    $id = $body['order_id'];
    if ($ack) {
        if (!array_intersect($actor['roles'], ['admin','finance'])) fail('دسترسی مجاز نیست.',403);
        out(db(true, static function(array &$state) use ($id): array {
            foreach ($state['orders'] as &$order) {
                if ((int)$order['id'] === $id && empty($order['deleted']) && GpInvoiceLink::receipt($order)) {
                    unset($order['followup_events']['irankish_paid']);
                    return ['acknowledged'=>true];
                }
            }
            return ['acknowledged'=>false];
        }));
        return;
    }
    if ($check || $recheck) {
        $invoice = db(false, static function(array $state) use ($id): array {
            foreach ($state['orders'] as $row) {
                if ((int)$row['id'] === $id && empty($row['deleted'])) return $row;
            }
            return [];
        });
        if (!$invoice) fail('سفارش یافت نشد.',404);
        $receipt = GpInvoiceLink::receipt($invoice);
        if ($receipt !== null) {
            out(['paid'=>true,'eligible'=>false,'receipt'=>$receipt]);
            return;
        }
        if ($recheck) {
            $online = $invoice['irankish_order_payment'] ?? [];
            $customer = (int)($invoice['customer_id'] ?? 0);
            if ($customer < 1 || (empty($online['attempt']) && empty($online['claim']))) {
                out(['paid'=>false,'reason'=>'برای این سفارش درخواست ثبت‌شده‌ای برای استعلام وجود ندارد.']);
                return;
            }
            $phase = 'settings';
            $client = GpIranKishWalletClient::configured(dirname(__DIR__).'/config/irankish-wallet.yaml');
            if (!$client) fail('درگاه ایران‌کیش فعال نیست.',503);
            $phase = 'recheck';
            $result = (new GpIranKishWallet($client, Closure::fromCallable('db')))->recheckOrder($customer, $id, now());
            $receipt = GpInvoiceLink::receipt(['irankish_order_payment'=>$result]);
            out($receipt ? ['paid'=>true,'receipt'=>$receipt] :
                ['paid'=>false,'reason'=>'تأیید پرداخت از ایران‌کیش دریافت نشد. در صورت برداشت، پیش از پرداخت مجدد تراکنش را پیگیری کنید.']);
            return;
        }
        $reason = GpInvoiceLink::rejection($invoice);
        out(['eligible'=>$reason === null, 'reason'=>$reason, 'amount'=>$reason === null ? (int)$invoice['estimated_total'] : 0]);
        return;
    }
    if ($send) {
        require_once __DIR__.'/invoice-message.php';
        out(db(true,static function(array &$state) use ($id,$body,$actor): array {
            return sendInvoiceMessage($state,$id,$body['send_attempt'],(int)$actor['id'],now());
        }));
    }
    $phase = "settings";
    $client = GpIranKishWalletClient::configured(dirname(__DIR__).'/config/irankish-wallet.yaml');
    if (!$client) fail('درگاه ایران‌کیش فعال نیست.',503);
    $phase = "order";
    $selected = db(false, static function(array $state) use ($id): array {
        foreach ($state['orders'] as $order) {
            if ((int)$order['id'] === $id && empty($order['deleted'])) return $order;
        }
        return [];
    });
    $customer = (int)($selected['customer_id'] ?? 0);
    if ($customer < 1) fail('سفارش معتبر نیست.',404);
    if (!empty($selected['irankish_order_payment']['receipt'])) out(['paid'=>true,'receipt'=>GpInvoiceLink::receipt($selected)]);
    if (empty($selected['irankish_order_payment']['claim'])) {
        $reason = GpInvoiceLink::rejection($selected);
        if ($reason !== null) fail($reason,409);
    }
    $phase = "gateway";
    $gateway = new GpIranKishWallet($client, Closure::fromCallable('db'));
    $result = $gateway->startOrder($customer, $id, now(), true);
    if (!empty($result['confirmed'])) out(['paid'=>true]);
    $key = $result['id'];
    if (!$gateway->orderLaunch($key)) fail('لینک معتبر نیست. وضعیت سفارش را بررسی کنید.',409);
    out(db(false, static function(array $state) use ($key): array {
        $attempt = $state['irankish_wallet_payments'][$key];
        return ['path'=>'/partners/api/orders/irankish/launch?id='.$key, 'amount'=>$attempt['amount'], 'expires'=>$attempt['expires_at'], 'valid_for'=>max(0,$attempt['expires_at']-time())];
    }));
} catch (DomainException $e) {
    if ($send) fail($e->getMessage(),409);
    fail('وضعیت یا مبلغ سفارش برای پرداخت نقدی کامل معتبر نیست. سفارش و پرداخت‌های قبلی را بررسی کنید.',409);
} catch (Throwable $e) {
    if ($send) fail('ارسال به مرکز پیام انجام نشد. وضعیت حساب مشتری را بررسی کنید.',503);
    if (($phase ?? '') === 'settings') fail('تنظیمات درگاه ایران‌کیش در سرور قابل استفاده نیست.',503);
    if ($e->getMessage() === 'Iran Kish did not issue a valid token.') fail('ایران‌کیش برای این مبلغ توکن پرداخت صادر نکرد.',502);
    fail('پاسخ معتبر از درگاه دریافت نشد. پیش از تلاش دوباره وضعیت پرداخت را بررسی کنید.',503);
}
