<?php
declare(strict_types=1);

if (!in_array($p, ['/api/native/banners', '/api/native/banners/manage', '/api/native/banners/upload'], true)) return;
require_once __DIR__.'/native-banners.php';
$banners = new GpNativeBanners(GpNativeBannerPolicy::load(dirname(__DIR__).'/config/native-banners.yaml'));
header('Cache-Control: no-store');
if ($p === '/api/native/banners') {
    auth();
    if ($m !== 'GET') fail('روش درخواست مجاز نیست.', 405);
    out(db(false, static function (array $state) use ($banners): array { return $banners->read($state); }));
}
auth(['admin']);
require_once __DIR__.'/native-banner-images.php';
$imagePolicy=GpNativeBannerImages::policy(dirname(__DIR__).'/config/native-banner-images.yaml');
if ($p === '/api/native/banners/upload') {
    if ($m !== 'POST') fail('روش درخواست مجاز نیست.',405);
    if (($_SERVER['HTTP_ORIGIN']??'') !== 'https://ghadirpartner.ir') fail('مبدأ درخواست معتبر نیست.',403);
    if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'',2)[0])) !== 'multipart/form-data') fail('فرمت آپلود معتبر نیست.',415);
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>$imagePolicy['max_bytes']+65536) fail('حجم تصویر بیش از حد مجاز است.',413);
    $file=$_FILES['image']??null;
    if(!is_array($file) || !is_int($file['error']??null) || $file['error']!==UPLOAD_ERR_OK) {
        fail('تصویر دریافت نشد؛ حجم و فرمت فایل را بررسی کنید.',is_array($file) && in_array($file['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)?413:422);
    }
    if(!is_string($file['tmp_name']??null) || !is_uploaded_file($file['tmp_name'])) fail('فایل آپلودشده معتبر نیست.',422);
    try { $uploaded=(new GpNativeBannerImages($imagePolicy,dirname(__DIR__).'/assets/native-banners'))->store($file['tmp_name']); }
    catch(DomainException $error) {fail($error->getMessage(),$error->getCode());}
    catch(RuntimeException $error) {fail('ذخیرهٔ تصویر ممکن نشد؛ دوباره تلاش کنید.',500);}
    out($uploaded);
}
if ($m === 'GET') out(db(false, static function (array $state) use ($banners,$imagePolicy): array { return array_merge($banners->read($state, true),['image_policy'=>$imagePolicy]); }));
if ($m !== 'POST') fail('روش درخواست مجاز نیست.', 405);
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') fail('فرمت درخواست معتبر نیست.', 415);
if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== 'https://ghadirpartner.ir') fail('مبدأ درخواست معتبر نیست.', 403);
$body = input();
if (!is_array($body)) fail('فهرست بنرها معتبر نیست.', 422);
try {
    out(db(true, static function (array &$state) use ($banners, $body): array { return $banners->replace($state, $body); }));
} catch (DomainException $error) { fail($error->getMessage(), $error->getCode()); }
