const fs=require('node:fs');
function once(text,from,to){
 if(text.split(from).length!==2)throw Error('Unexpected warehouse report version');
 return text.replace(from,()=>to);
}
function browser(o){
 const exchanges=(Array.isArray(o.exchanges)?o.exchanges:[]).filter(e=>e?.at&&e.product&&Array.isArray(e.new_serials));
 const extra=exchanges.map(e=>({at:e.at,by:e.by,items:[{product:e.product,serials:e.new_serials}]}));
 const batches=Array.isArray(o.shipment_batches)?o.shipment_batches.filter(b=>b?.at&&Array.isArray(b.items)&&b.items.length):[];
 const known=new Set(),countsOnly=new Set();
 for(const b of batches)for(const it of b.items){
   if(!Array.isArray(it.serials)||!it.serials.length)countsOnly.add(it.product);
   else for(const sn of it.serials)known.add(String(sn).trim().toUpperCase());
 }
 if(Array.isArray(o.warehouse_exit_batches)){
   for(const b of o.warehouse_exit_batches){
     if(!b?.at || !Array.isArray(b.groups) || !Array.isArray(b.serials))continue;
     let offset=0;
     const items=[];
     for(const g of b.groups){
       const qty=Number(g?.qty);
       if(!g?.product || !Number.isSafeInteger(qty) || qty<1){offset=-1;break}
       const serials=b.serials.slice(offset,offset+qty).filter(sn=>!known.has(String(sn).trim().toUpperCase()));
       if(serials.length&&!countsOnly.has(g.product))items.push({product:g.product,serials});
       offset+=qty;
     }
     if(offset===b.serials.length && items.length)batches.push({at:b.at,by:b.by,items,tracking_code:o.tracking_code});
   }
 }
 if(!batches.length){
   const m=exitMeta(o);
   if(!m.at && o.warehouse_exit_at){
     m.at=o.warehouse_exit_at;
     m.by=o.warehouse_exit_by||'';
   }
   const items=o.exit_items?.length?o.exit_items:o.items;
   if(m.at&&Array.isArray(items))batches.push({...m,items,tracking_code:o.tracking_code});
 }
 if(!batches.length&&!extra.length)return [];
 return gpDatedBatches({...o,shipment_batches:batches.concat(extra)}).map(event=>({...event,o}));
}
const php=`function gp_exit_report_events_v40(array $s,array $o): array {
    $batches=array_values(array_filter($o['shipment_batches']??[],fn($b)=>!empty($b['at'])&&!empty($b['items'])&&is_array($b['items'])));
    $known=[];$countsOnly=[];
    foreach($batches as $batch)foreach($batch['items'] as $item){
        if(empty($item['serials'])||!is_array($item['serials']))$countsOnly[$item['product']??'']=true;
        else foreach($item['serials'] as $sn)$known[strtoupper(trim((string)$sn))]=true;
    }
    {
        foreach($o['warehouse_exit_batches']??[] as $b){
            if(empty($b['at'])||!is_array($b['groups']??null)||!is_array($b['serials']??null))continue;
            $offset=0;$items=[];
            foreach($b['groups'] as $g){
                $qty=filter_var($g['qty']??null,FILTER_VALIDATE_INT);
                if(empty($g['product'])||$qty<1)continue 2;
                $serials=array_values(array_filter(array_slice($b['serials'],$offset,$qty),fn($sn)=>!isset($known[strtoupper(trim((string)$sn))])));
                if($serials&&!isset($countsOnly[$g['product']]))$items[]=['product'=>$g['product'],'serials'=>$serials];
                $offset+=$qty;
            }
            if($items&&$offset===count($b['serials']))$batches[]=['at'=>$b['at'],'by'=>$b['by']??'','items'=>$items];
        }
    }
    if(!$batches){
        $at='';$by='';
        foreach($o['history']??[] as $h){
            $action=trim($h['action']??'');
            if(!empty($h['at']) && (strpos($action,'به «ارسال شد»')!==false || preg_match('/^[0-9۰-۹]+ دستگاه از انبار خارج شد$/u',$action))){
                $at=$h['at'];$by=$h['by']??'';break;
            }
        }
        if($at===''&&!empty($o['warehouse_exit_at'])){
            $at=$o['warehouse_exit_at'];$by=$o['warehouse_exit_by']??'';
        }
        if($at!==''){
            $items=$o['exit_items']??[];
            if(!$items&&function_exists('gp_actual_shipped_items'))$items=gp_actual_shipped_items($o);
            if(!$items&&function_exists('gp_exit_items'))$items=gp_exit_items($s,$o);
            if(!$items)$items=$o['items']??[];
            if($items)$batches[]=compact('at','by','items');
        }
    }
    foreach($o['exchanges']??[] as $e){
        if(!empty($e['at'])&&!empty($e['product'])&&is_array($e['new_serials']??null)){
            $batches[]=['at'=>$e['at'],'by'=>$e['by']??'','items'=>[['product'=>$e['product'],'serials'=>$e['new_serials']]]];
        }
    }
    if(!$batches)return [];
    $o['shipment_batches']=$batches;
    return gp_dated_batches_v1($s,$o);
}
`;
function patch(app,index){
 if(app.includes('function gpDatedBatches(o){')){
   const a=app.indexOf('function exitEvents(o){'),b=app.indexOf('function gpDatedBatches(o){',a);
   const i=index.indexOf('function gp_exit_report_events_v40('),j=index.indexOf('function gp_dated_batches_v1(',i);
   if(a<0||b<a||i<0||j<i||!app.slice(a,b).includes('batches.concat(extra)')||!index.slice(i,j).includes('gp_dated_batches_v1($s,$o)'))throw Error('Unexpected exit report');
   const js=browser.toString().replace('function browser','function exitEvents');
   return {app:once(app,app.slice(a,b),js+'\n'),index:once(index,index.slice(i,j),php)};
 }
 const start=app.indexOf('function exitMeta(o){'),end=app.indexOf('function exitItemQty(',start);
 if(start<0||end<0||!app.slice(start,end).includes('o.updated_at'))throw Error('Unexpected date fallback');
 app=once(app,app.slice(start,end),`function exitMeta(o){
 const h=(o.history||[]).find(h=>h.at&&(String(h.action).includes('به «ارسال شد»')||/^[0-9۰-۹]+ دستگاه از انبار خارج شد$/.test(String(h.action).trim())));
 return {at:h?.at||'',by:h?.by||''};
}
`);
 app=once(app,'function exitEvents(o){',browser.toString().replace('function browser','function exitEvents')+'\nfunction gpDatedBatches(o){');
 const a=app.indexOf('  let m=exitMeta(o);if(!m.at)return[];'),b=app.indexOf('let EXIT_SORT=',a);
 if(a<0||b<0||b-a>800)throw Error('Unexpected batch fallback');
 app=once(app,app.slice(a,b),'  return [];\n}\n');
 const sig='function gp_exit_report_events_v40(array $s,array $o): array {';
 const i=index.indexOf(sig),j=index.indexOf("    $at='';$by='';",i),k=index.indexOf('\n}',j);
 if(i<0||j<i||k<j||k-i>3000||!index.slice(j,k).includes("['updated_at']"))throw Error('Unexpected Excel fallback');
 index=once(index,index.slice(i,k),php+index.slice(i,j).replace('gp_exit_report_events_v40','gp_dated_batches_v1')+'    return [];');
 return {app,index};
}
module.exports=patch;
if(require.main===module){
 const [a,b]=process.argv.slice(2);
 const result=patch(fs.readFileSync(a,'utf8'),fs.readFileSync(b,'utf8'));
 fs.writeFileSync(a,result.app);fs.writeFileSync(b,result.index);
}