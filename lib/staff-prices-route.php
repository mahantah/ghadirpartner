<?php
require_once __DIR__.'/staff-prices.php';
if ($p !== '/api/staff-prices') return;
if ($m !== 'GET') fail('درخواست معتبر نیست.',405);
auth(['admin','sales']);
header('Cache-Control: no-store');
try {
    $customer = (int)($_GET['customer_id'] ?? 0);
    out(db(false,static fn(array $state)=>['prices'=>StaffPrices::catalog($state,$customer)]));
} catch (DomainException $e) {fail($e->getMessage(),422);}
