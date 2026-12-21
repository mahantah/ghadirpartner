<?php
declare(strict_types=1);
require_once __DIR__.'/invoice-link.php';
require_once __DIR__.'/portal-messages.php';

function sendInvoiceMessage(array &$state, int $id, string $key, int $actor, string $now): array
{
    $attempt = $state['irankish_wallet_payments'][$key] ?? [];
    $customer = (int)($attempt['customer_id'] ?? 0);
    if (!$customer || ($attempt['order_id'] ?? null) !== $id || empty($attempt['token'])
        || ($attempt['expires_at'] ?? 0) <= time() || isset($attempt['reference'])
        || !empty($attempt['declined']) || !empty($attempt['released'])) {
        throw new DomainException('لینک معتبر نیست. دوباره لینک بگیرید.',409);
    }
    $order = $state['orders'][(new GpIranKishOrderPayment())->index($state,$id,$customer)];
    $amount = GpInvoiceLink::amount($order);
    if (!$amount || $amount !== $attempt['amount'] || ($order['irankish_order_payment']['attempt'] ?? '') !== $key) {
        throw new DomainException('وضعیت پرداخت یا مبلغ تغییر کرده است.',409);
    }
    $policy = json_decode(file_get_contents(dirname(__DIR__).'/config/portal-messages.yaml'),true,512,JSON_THROW_ON_ERROR);
    $messages = new GpPortalMessages($policy);
    $audience = $messages->recipients($state,'is_customer_user','clean_mobile');
    if (!isset($audience[$customer])) throw new DomainException('مشتری حساب فعال در اپ ندارد.',409);
    $messageId = substr(hash('sha256','invoice:'.$key),0,32);
    if (isset($state['portal_messages'][$messageId])) return ['sent'=>true,'duplicate'=>true];
    $messages->create($state,[
        'id'=>$messageId,'title'=>'پرداخت فاکتور سفارش '.$order['number'],
        'body'=>'مبلغ فاکتور '.number_format($amount).' تومان است. برای بررسی وضعیت و پرداخت با ایران‌کیش، سفارش را باز کنید.',
        'recipients'=>[$customer],'app'=>true,'sms'=>false,
    ],$audience,$actor,$now);
    $state['portal_messages'][$messageId]['invoice_order_id']=$id;
    return ['sent'=>true,'duplicate'=>false];
}
