<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/native-banner-images.php';
$policy=GpNativeBannerImages::policy(__DIR__.'/../config/native-banner-images.yaml');
$directory=sys_get_temp_dir().'/native-banner-fixture-'.bin2hex(random_bytes(6));
mkdir($directory);
$source=$directory.'/source';
$store=new GpNativeBannerImages($policy,$directory.'/images');
function imageAssert(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
try {
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=',true);
    file_put_contents($source,$png);
    $first=$store->store($source); $second=$store->store($source);
    imageAssert($first===$second,'Deduplicate repeated images');
    imageAssert($first['width']===1 && $first['height']===1 && $first['bytes']===strlen($png),'Report actual dimensions and bytes');
    imageAssert($first['image_url']==='/assets/native-banners/'.hash('sha256',$png).'.png','Server controls the path and extension');
    imageAssert(count(glob($directory.'/images/*'))===1,'Only one immutable asset is stored');
    foreach(['<?php echo "not an image";', '<svg xmlns="http://www.w3.org/2000/svg"></svg>',str_repeat('x',$policy['max_bytes']+1)] as $invalid) {
        file_put_contents($source,$invalid);
        try {$store->store($source);throw new RuntimeException('Invalid upload accepted');}
        catch(DomainException $error) {imageAssert(in_array($error->getCode(),[413,422],true),'Reject non-raster and oversized files');}
    }
    imageAssert(count(glob($directory.'/images/*'))===1,'Invalid files leave no public assets');
} finally {
    foreach(glob($directory.'/images/*')?:[] as $path)unlink($path);
    if(is_dir($directory.'/images'))rmdir($directory.'/images');
    if(is_file($source))unlink($source);
    rmdir($directory);
}
echo "PASS: raster MIME detection, size limits, metadata, generated names and deduplication\n";
