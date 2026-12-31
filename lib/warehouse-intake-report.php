<?php
declare(strict_types=1);
require_once __DIR__.'/warehouse-intake-labels.php';
final class GpIntakeReport {
    private const WHOLESALE = 1;
    public function receipts(array $movements, ?string $day, ?string $model, array $inventory = [], array $cartons = [], string $query = "", array $orders = []): array
    {
        $fold = static fn($v)=>strtolower(strtr(trim((string)$v),array_combine(
            preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩كي‌',-1,PREG_SPLIT_NO_EMPTY),
            str_split('01234567890123456789') + [20=>'ک',21=>'ی',22=>' '])));
        $needle = $fold($query);
        $tags=[]; $links=[];
        foreach ($orders as $order) {
            if (!empty($order['id']) && (!empty($order['returns']) || !empty($order['exchanges']))) {
                $links[(int)$order['id']]=GpWarehouseLabels::index($order);
            }
        }
        $matches = [];
        $totals = [];
        $serials = [];
        $serialDetails = [];
        $suppliers = [];
        $cartonSuppliers = [];
        $byBoxSerial = [];
        $key = static fn($product,$serial) => $fold($product)."\0".$fold($serial);
        foreach ($cartons as $carton) {
            $name = trim((string)($carton['supplier'] ?? ''));
            if ($name === '') continue;
            $id = (int)($carton['id'] ?? 0);
            if ($id > 0) $cartonSuppliers[$id] = $name;
            foreach ($carton['serials'] ?? [] as $sn) {
                if (!is_scalar($sn) || trim((string)$sn)==='') continue;
                $byBoxSerial[$key($carton['product'] ?? '',$sn)][$name] = true;
            }
        }
        $serialSuppliers = [];
        foreach ($inventory as $row) {
            $supplier = trim((string)($row['supplier'] ?? ''));
            if ($supplier === '') $supplier = $cartonSuppliers[(int)($row['carton_id'] ?? 0)] ?? '';
            if ($supplier !== '') $serialSuppliers[$key($row['product'] ?? '',$row['serial'] ?? '')][$supplier] = true;
        }
        foreach ($movements as $movement) {
            if ((int)($movement['to_warehouse_id'] ?? 0) !== self::WHOLESALE
                || (int)($movement['from_warehouse_id'] ?? 0) === self::WHOLESALE) continue;
            $date = substr((string)($movement['created_at'] ?? ''), 0, 10);
            $product = (string)($movement['product'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || $product === '') continue;
            $recorded = trim((string)($movement['supplier'] ?? ''));
            if ($recorded === '') $recorded = $cartonSuppliers[(int)($movement['carton_id'] ?? 0)] ?? '';
            if ($needle !== '' && strpos($fold($date.' '.$product.' '.$recorded),$needle)!==false) $matches[$date][$product]=true;
            if ($recorded !== '') $suppliers[$date][$product][$recorded] = true;
            $details = [];
            $link=$links[(int)($movement['order_id']??0)]??[];
            $recordTag=static function($tag,$qty) use (&$tags,&$matches,$date,$product,$needle,$fold) {
                if (!$tag) return;
                $id=serialize($tag);
                if (!isset($tags[$date][$product][$id])) $tags[$date][$product][$id]=$tag+['qty'=>0];
                $tags[$date][$product][$id]['qty']+=$qty;
                if ($needle!=='' && strpos($fold($tag['order'].' '.$tag['note'].' '.($tag['kind']==='exchange_in'?'تعویض':'مرجوعی')),$needle)!==false) $matches[$date][$product]=true;
            };
            if (empty($movement['serials'])) $recordTag(GpWarehouseLabels::incoming($link,$movement,''),(int)($movement['qty']??0));
            foreach ($movement['serials'] ?? [] as $serial) {
                $serialKey = $key($product,$serial);
                $candidates = $serialSuppliers[$serialKey] ?? $byBoxSerial[$serialKey] ?? [];
                $names = $recorded !== '' ? [$recorded] : (count($candidates)===1 ? array_keys($candidates) : []);
                sort($names, SORT_STRING);
                if ($needle !== '' && strpos($fold($serial.' '.implode(' ', $names)),$needle)!==false) $matches[$date][$product]=true;
                foreach ($names as $name) $suppliers[$date][$product][$name] = true;
                $tag=GpWarehouseLabels::incoming($link,$movement,(string)$serial);
                $recordTag($tag,1);
                $details[] = ['serial'=>(string)$serial, 'suppliers'=>$names]+($tag?['operation'=>$tag]:[]);
            }
            if ($day !== null) {
                if ($date === $day && $model === $product) {
                    foreach ($movement['serials'] ?? [] as $serial) $serials[] = (string)$serial;
                    foreach ($details as $detail) $serialDetails[] = $detail;
                }
                continue;
            }
            $totals[$date][$product] = ($totals[$date][$product] ?? 0) + (int)($movement['qty'] ?? count($movement['serials'] ?? []));
        }
        krsort($totals);
        $days = [];
        foreach ($totals as $date => $products) {
            uksort($products, 'strnatcasecmp');
            $rows = [];
            foreach ($products as $product => $quantity) {
                if ($needle !== '' && empty($matches[$date][$product])) continue;
                $names = array_keys($suppliers[$date][$product] ?? []);
                sort($names, SORT_STRING);
                $rows[] = ['product' => (string)$product, 'quantity' => $quantity, 'suppliers'=>$names, 'operations'=>array_values($tags[$date][$product]??[])];
            }
            if ($rows) $days[] = ['day' => $date, 'models' => $rows];
        }
        return $day === null ? ['days' => $days] : ['serials' => $serials, 'serial_details'=>$serialDetails];
    }

}
