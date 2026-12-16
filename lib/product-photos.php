<?php
declare(strict_types=1);

if ($p !== '/api/native/product-photos') return;
header('Cache-Control: no-store');
if ($m === 'GET') auth();
else auth(['admin']);
$directory = dirname(__DIR__).'/storage';
$file = $directory.'/native-product-photos.json';
$readPhotos = static function () use ($file): array {
    if (!is_file($file)) return [];
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data)) throw new RuntimeException('Invalid photo index');
    return $data;
};
if ($m === 'GET') out(['photos'=>(object)$readPhotos()]);
if ($m !== 'POST') fail('روش نامعتبر',405);
if (($_SERVER['HTTP_ORIGIN']??'') !== 'https://ghadirpartner.ir') fail('مبدأ نامعتبر',403);
if (trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]) !== 'application/json') fail('درخواست نامعتبر',415);
$body = input();
$name = $body['name']??null;
$url = $body['image_url']??null;
if (!is_string($name) || trim($name)==='' || strlen($name)>512 || !is_string($url)) fail('مدل نامعتبر',422);
if ($url !== '' && (!preg_match('~^/assets/native-banners/[a-f0-9]{64}\.(?:png|jpe?g|webp)$~D',$url)
    || !is_file(dirname(__DIR__).$url))) fail('تصویر معتبر نیست',422);
$lock = fopen($file.'.lock','c');
if (!$lock || !flock($lock,LOCK_EX)) fail('ذخیره ممکن نشد',503);
try {
    $photos = $readPhotos();
    if ($url === '') unset($photos[trim($name)]);
    else $photos[trim($name)] = $url;
    $bytes = json_encode((object)$photos, JSON_THROW_ON_ERROR);
    $tmp = $file.'.new';
    if (file_put_contents($tmp,$bytes)!==strlen($bytes) || !rename($tmp,$file)) throw new RuntimeException('Photo index update failed');
} finally {
    flock($lock,LOCK_UN);
    fclose($lock);
}
out(['saved'=>true]);
