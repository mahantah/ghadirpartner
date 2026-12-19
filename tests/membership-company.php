<?php
declare(strict_types=1);
function fail($message,$status){throw new DomainException($message,$status);}
$src=file_get_contents(__DIR__.'/../lib/portal-membership-route.php');
$start=strpos($src,'$companyId = $payload');
$end=strpos($src,"foreach (['company', 'city', 'address']",$start);
$body=substr($src,$start,$end-$start);
foreach([[],['company_national_id'=>''],['company_national_id'=>'00123456789'],['company_national_id'=>'123'],['company_national_id'=>[]]] as $i=>$payload) {
    try {
        $fixture=tempnam(sys_get_temp_dir(),'membership-case');
        try {
            file_put_contents($fixture,"<?php\n".$body);
            require $fixture;
        } finally {unlink($fixture);}
        if($i>2 || $details['company_national_id']!==($payload['company_national_id']??''))exit(1);
    } catch (DomainException $e){if($i<3 || $e->getCode()!==422)exit(1);}
}
