<?php
declare(strict_types=1);

if ($p !== '/api/order-followup/invoice-link') return;
header('Cache-Control: no-store');
if ($m !== 'POST') fail('روش درخواست مجاز نیست.', 405);
$actor = auth();
if (!array_intersect($actor['roles'] ?? [], ['admin','finance','sales']) || is_customer_user($actor)) fail('دسترسی مجاز نیست.', 403);
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('درخواست معتبر نیست.', 415);
$body = input();
$send = isset($body['send_attempt']);
if ($send && (!is_string($body['send_attempt']) || !preg_match('/^[a-f0-9]{20}$/D',$body['send_attempt']))) fail('شناسه معتبر نیست.',422);
if (!is_array($body) || count($body)!==($send ? 2 : 1) || !is_int($body['order_id'] ?? null) || $body['order_id']<1) fail('سفارش معتبر نیست.',422);
require_once __DIR__.'/invoice-link.php';
try {
    $id = $body['order_id'];
    if ($send) {
        require_once __DIR__.'/invoice-message.php';
        out(db(true,static function(array &$state) use ($id,$body,$actor): array {
            return sendInvoiceMessage($state,$id,$body['send_attempt'],(int)$actor['id'],now());
        }));
    }
    $client = GpIranKishWalletClient::configured(dirname(__DIR__).'/config/irankish-wallet.yaml');
    if (!$client) fail('درگاه ایران‌کیش فعال نیست.',503);
    $customer = db(false, static function(array $state) use ($id): int {
        foreach ($state['orders'] as $order) {
            if ((int)$order['id'] === $id && empty($order['deleted'])) return (int)$order['customer_id'];
        }
        return 0;
    });
    if ($customer < 1) fail('سفارش معتبر نیست.',404);
    $gateway = new GpIranKishWallet($client, Closure::fromCallable('db'));
    $result = $gateway->startOrder($customer, $id, now(), true);
    if (!empty($result['confirmed'])) out(['paid'=>true]);
    $key = $result['id'];
    if (!$gateway->orderLaunch($key)) fail('لینک معتبر نیست. وضعیت سفارش را بررسی کنید.',409);
    out(db(false, static function(array $state) use ($key): array {
        $attempt = $state['irankish_wallet_payments'][$key];
        return ['path'=>'/partners/api/orders/irankish/launch?id='.$key, 'amount'=>$attempt['amount'], 'expires'=>$attempt['expires_at']];
    }));
} catch (DomainException $e) {
    if ($send) fail($e->getMessage(),409);
    fail('وضعیت یا مبلغ سفارش برای پرداخت نقدی کامل معتبر نیست. سفارش و پرداخت‌های قبلی را بررسی کنید.',409);
} catch (Throwable $e) {
    fail('دریافت لینک ایران‌کیش ممکن نشد. وضعیت پرداخت را بررسی کنید.',503);
}
