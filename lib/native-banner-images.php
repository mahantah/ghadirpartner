<?php
declare(strict_types=1);

/** Keep image constraints shared by server validation and the admin upload hints. */
final class GpNativeBannerImages
{
    private array $policy;
    private string $directory;
    public function __construct(array $policy, string $directory) { $this->policy=$policy; $this->directory=$directory; }

    /** Read a strictly bounded JSON-compatible YAML image policy. */
    public static function policy(string $path): array
    {
        $policy=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        $limits=['max_bytes'=>2097152,'max_dimension'=>4096,'recommended_width'=>4096,'recommended_height'=>4096];
        if(!is_array($policy) || count($policy)!==count($limits)) throw new RuntimeException('Invalid banner image policy');
        foreach($limits as $key=>$limit) if(!is_int($policy[$key]??null) || $policy[$key]<1 || $policy[$key]>$limit) throw new RuntimeException('Invalid banner image policy');
        if(max($policy['recommended_width'],$policy['recommended_height'])>$policy['max_dimension']) throw new RuntimeException('Invalid recommended image size');
        return $policy;
    }

    /** Persist only bounded raster images under immutable, server-generated public filenames. */
    public function store(string $source): array
    {
        clearstatcache(true,$source);
        $size=filesize($source);
        if($size===false || $size<1 || $size>$this->policy['max_bytes']) throw new DomainException('حجم تصویر باید حداکثر ۲ مگابایت باشد.',413);
        $bytes=file_get_contents($source);
        if($bytes===false || strlen($bytes)!==$size) throw new RuntimeException('Cannot read banner image');
        $info=@getimagesizefromstring($bytes);
        $types=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
        if($info===false || !isset($types[$info['mime']??'']) || $info[0]<1 || $info[1]<1
            || max($info[0],$info[1])>$this->policy['max_dimension']) throw new DomainException('فقط تصویر سالم PNG، JPG یا WebP با ابعاد حداکثر ۴۰۹۶ پیکسل مجاز است.',422);
        if(is_link($this->directory)) throw new RuntimeException('Invalid image directory');
        if(!is_dir($this->directory) && !mkdir($this->directory,0755,true) && !is_dir($this->directory)) throw new RuntimeException('Cannot create banner image directory');
        $name=hash('sha256',$bytes).'.'.$types[$info['mime']];
        $target=$this->directory.'/'.$name;
        if(!is_file($target)) {
            $temporary=tempnam($this->directory,'.upload-');
            if($temporary===false) throw new RuntimeException('Cannot stage banner image');
            try {
                if(file_put_contents($temporary,$bytes,LOCK_EX)!==$size || !chmod($temporary,0644) || !rename($temporary,$target)) throw new RuntimeException('Cannot save banner image');
            } finally { if(is_file($temporary)) unlink($temporary); }
        }
        if(hash_file('sha256',$target)!==hash('sha256',$bytes)) throw new RuntimeException('Banner image verification failed');
        return ['image_url'=>'/assets/native-banners/'.$name,'width'=>$info[0],'height'=>$info[1],'bytes'=>$size];
    }
}