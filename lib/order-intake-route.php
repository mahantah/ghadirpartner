<?php
declare(strict_types=1);

if (!in_array($p, ['/api/order-intake', '/api/orders/add'], true)) return;
require_once __DIR__.'/order-intake.php';
$gpOrderIntake = new GpOrderIntake((new GpOrderIntakePolicyRepository(dirname(__DIR__).'/config/order-intake.yaml'))->load());
if ($p !== '/api/order-intake') return;
header('Cache-Control: no-store');
if ($m === 'GET') {
    auth();
    try { out(db(false, static function (array $state) use ($gpOrderIntake): array { return $gpOrderIntake->status($state); })); }
    catch (DomainException $error) { fail($error->getMessage(), $error->getCode()); }
}
if ($m !== 'POST') fail('روش درخواست مجاز نیست.', 405);
$actor = auth(['admin']);
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') fail('فرمت درخواست معتبر نیست.', 415);
$body = input();
if (!is_array($body) || !is_bool($body['enabled'] ?? null) || count($body) !== 1) fail('وضعیت سفارش‌گیری معتبر نیست.', 422);
$result = db(true, static function (array &$state) use ($gpOrderIntake, $body, $actor): array {
    return $gpOrderIntake->setEnabled($state, $body['enabled'], (string) $actor['username'], now());
});
out($result);
