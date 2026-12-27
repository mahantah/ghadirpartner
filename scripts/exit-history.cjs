const fs=require('node:fs');
function once(text,from,to){
 if(text.split(from).length!==2)throw Error('Unexpected warehouse report version');
 return text.replace(from,()=>to);
}
function browser(o){
 const exchanges=(Array.isArray(o.exchanges)?o.exchanges:[]).filter(e=>e?.at&&e.product&&Array.isArray(e.new_serials));
 const extra=exchanges.map(e=>({at:e.at,by:e.by,items:[{product:e.product,serials:e.new_serials}]}));
 const batches=Array.isArray(o.shipment_batches)?o.shipment_batches.filter(b=>b?.at&&Array.isArray(b.items)&&b.items.length):[];
 if(!batches.length){
   const m=exitMeta(o);
   const items=o.exit_items?.length?o.exit_items:o.items;
   if(m.at&&Array.isArray(items))batches.push({...m,items,tracking_code:o.tracking_code});
 }
 if(!batches.length&&!extra.length)return [];
 return gpDatedBatches({...o,shipment_batches:batches.concat(extra)}).map(event=>({...event,o}));
}
const php=`function gp_exit_report_events_v40(array $s,array $o): array {
    $batches=array_values(array_filter($o['shipment_batches']??[],fn($b)=>!empty($b['at'])&&!empty($b['items'])&&is_array($b['items'])));
    if(!$batches){
        $at='';$by='';
        foreach($o['history']??[] as $h){
            $action=trim($h['action']??'');
            if(!empty($h['at']) && (strpos($action,'به «ارسال شد»')!==false || preg_match('/^[0-9۰-۹]+ دستگاه از انبار خارج شد$/u',$action))){
                $at=$h['at'];$by=$h['by']??'';break;
            }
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