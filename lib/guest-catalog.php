<?php
declare(strict_types=1);

final class PartnerGuestCatalog
{
    private const PRICES=['panel_cash','panel_7d','panel_1m','serial_1_50','serial_51_200','sales_agent'];

    public static function agent(array $customer): bool
    {
        $channel=trim((string)($customer['sales_channel']??''));
        if ($channel==='') $channel=trim((string)($customer['rep_role']??''));
        return empty($customer['deleted']) && empty($customer['parent_marketer_id'])
            && empty($customer['is_marketer']) && in_array($channel,['agent','sales_agent'],true);
    }

    public static function rows(array $state,int $warehouse): array
    {
        $free=[];
        foreach ($state['inventory']??[] as $unit) {
            if (!empty($unit['order_id']) || !empty($unit['deleted']) || !empty($unit['warehouse_exited_at'])
                || (int)($unit['warehouse_id']??$warehouse)!==$warehouse) continue;
            $free[trim((string)($unit['product']??''))]=true;
        }
        $rows=[];
        foreach ($state['products']??[] as $p) {
            $name=trim((string)($p['name']??''));
            if ($name==='' || !empty($p['deleted']) || !empty($p['hidden']) || !($p['active']??true)) continue;
            $source=is_array($p['prices']??null)?$p['prices']:[];
            $source+=['panel_cash'=>$p['price']??0];
            $prices=[];
            foreach (self::PRICES as $key) {
                $value=filter_var($source[$key]??0,FILTER_VALIDATE_INT);
                if ($value>0) $prices[$key]=$value;
            }
            if (!$prices) continue;
            $available=($p['available']??true) && (!empty($p['serial_required'])?isset($free[$name]):(int)($p['stock']??0)>0);
            $rows[$name]=compact('name','available','prices');
        }
        return array_values($rows);
    }

    public static function serve(): void
    {
        $key='partner_public_catalog_v1_'.sha1(__DIR__);
        $cache=function_exists('apcu_enabled') && apcu_enabled();
        $rows=$cache?apcu_fetch($key):false;
        if(!is_array($rows)){
            $policy=json_decode(file_get_contents(__DIR__.'/../config/portal-stock.yaml'),true,512,JSON_THROW_ON_ERROR);
            $rows=db(false,static fn($s)=>self::rows($s,(int)$policy['wholesale_warehouse_id']));
            if($cache)apcu_store($key,$rows,30);
        }
        header('Cache-Control: private, max-age=30');
        out($rows);
        exit;
    }
}