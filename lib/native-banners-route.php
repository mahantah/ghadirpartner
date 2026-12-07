<?php
declare(strict_types=1);

if (!in_array($p, ['/api/native/banners', '/api/native/banners/manage'], true)) return;
require_once __DIR__.'/native-banners.php';
$banners = new GpNativeBanners(GpNativeBannerPolicy::load(dirname(__DIR__).'/config/native-banners.yaml'));
header('Cache-Control: no-store');
if ($p === '/api/native/banners') {
    auth();
    if ($m !== 'GET') fail('روش درخواست مجاز نیست.', 405);
    out(db(false, static function (array $state) use ($banners): array { return $banners->read($state); }));
}
auth(['admin']);
if ($m === 'GET') out(db(false, static function (array $state) use ($banners): array { return $banners->read($state, true); }));
if ($m !== 'POST') fail('روش درخواست مجاز نیست.', 405);
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') fail('فرمت درخواست معتبر نیست.', 415);
if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== 'https://ghadirpartner.ir') fail('مبدأ درخواست معتبر نیست.', 403);
$body = input();
if (!is_array($body)) fail('فهرست بنرها معتبر نیست.', 422);
try {
    out(db(true, static function (array &$state) use ($banners, $body): array { return $banners->replace($state, $body); }));
} catch (DomainException $error) { fail($error->getMessage(), $error->getCode()); }
