<?php
declare(strict_types=1);

/** Read-only links between recorded returns, replacement movements and serials. */
final class GpWarehouseLabels {
    private static function key($sn): string {
        return strtoupper(trim((string)$sn));
    }

    public static function index(array $order): array {
        $returns=[]; $replaced=[]; $out=[]; $byRequest=[];
        foreach ($order['returns']??[] as $r) {
            $note=trim((string)($r['reason']??''));
            if (!empty($r['request_id'])) $byRequest[$r['request_id']]=$note;
            foreach ($r['serials']??[] as $sn) {
                $key=self::key($sn);
                if ($key==='') continue;
                $returns[$key]=$note;
                if (($r['operation']??'')==='exchange') $replaced[$key]=true;
            }
        }
        foreach ($order['exchanges']??[] as $ex) {
            $notes=[];
            foreach ($ex['returned_serials_replaced']??[] as $sn) {
                $key=self::key($sn);
                $replaced[$key]=true;
                if (($returns[$key]??'')!=='') $notes[$returns[$key]]=true;
            }
            $note=trim((string)($ex['reason']??$ex['note']??''));
            if ($note==='') $note=$byRequest[$ex['request_id']??'']??'';
            if ($note==='') $note=implode('، ',array_keys($notes));
            foreach ($ex['movement_ids']??[] as $id) if ((int)$id>0) $out['m:'.$id]=$note;
            foreach ($ex['new_serials']??[] as $sn) {
                if (self::key($sn)!=='' && !empty($ex['at'])) $out[$ex['at'].'|'.self::key($sn)]=$note;
            }
        }
        return compact('returns','replaced','out')+['order'=>(string)($order['number']??'')];
    }

    public static function incoming(array $idx,array $m,string $sn): ?array {
        if (($m['type']??'')!=='return') return null;
        $key=self::key($sn);
        $note=trim((string)($m['note']??''));
        return ['kind'=>isset($idx['replaced'][$key])?'exchange_in':'return',
            'order'=>trim((string)($m['order_number']??''))?:($idx['order']??''),
            'note'=>$note!==''?$note:($idx['returns'][$key]??'')];
    }

    public static function outgoing(array $idx,array $item,string $at,int $qty): array {
        $id='m:'.($item['movement_id']??0);
        $note=trim((string)($item['movement_note']??''));
        $tags=[];
        $add=static function($kind,$reason,$count) use (&$tags) {
            $key=$kind.'|'.$reason;
            if (!isset($tags[$key])) $tags[$key]=['kind'=>$kind,'note'=>$reason,'qty'=>0];
            $tags[$key]['qty']+=$count;
        };
        $replacement=isset($idx['out'][$id]) || $note==='خروج جایگزین مرجوعی سفارش';
        if ($replacement) $add('exchange_out',($idx['out'][$id]??'')?:$note,$qty);
        foreach ($item['serials']??[] as $sn) {
            $key=self::key($sn);
            if (!$replacement && isset($idx['out'][$at.'|'.$key])) $add('exchange_out',$idx['out'][$at.'|'.$key],1);
            if (isset($idx['returns'][$key])) $add(isset($idx['replaced'][$key])?'later_exchange':'later_return',$idx['returns'][$key],1);
        }
        return array_values($tags);
    }
}
