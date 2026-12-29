const fs=require('node:fs'),assert=require('node:assert/strict'),patch=require('../scripts/exit-history.cjs');
const source=fs.readFileSync('scripts/patch-partial-shipment-per-serial.py','utf8');
const {app,index}=patch(process.argv[2]?fs.readFileSync(process.argv[2],'utf8'):source.slice(source.indexOf('function exitMeta(o){let')),source);
const js=app.slice(app.indexOf('function exitMeta(o){'),app.indexOf('let EXIT_SORT='));
const events=new Function(js+';return exitEvents')();
const old='2026-11-02',today='2026-12-27',items=[{product:'X',qty:3,serials:['A','B','C']}];
const base={number:'000313',status:'تحویل شد',items,updated_at:today};
const history=[{at:old,action:'وضعیت به «ارسال شد» تغییر کرد'},{at:today,action:'وضعیت از «ارسال شد» به «تحویل شد» تغییر کرد'}];
const exchanges=[{at:today,product:'X',new_serials:['D']}];
const batch={at:old,items};
const group={at:old,groups:[{product:'H9 PRO 4G',qty:2}],serials:['A','B']};
const cases=[
 [{...base,warehouse_exit_at:old},[[old,3]]],
 [{...base,warehouse_exit_at:old,exchanges},[[old,3],[today,1]]],
 [{...base,warehouse_exit_at:today,history},[[old,3]]],
 [{...base,warehouse_exit_at:today,shipment_batches:[batch]},[[old,3]]],
 [{...base,warehouse_exit_batches:[group],shipment_batches:[{at:today,items:[{product:'H9 PRO 4G',serials:['A']}]}]},[[old,1],[today,1]]],
 [{...base,warehouse_exit_batches:[group],shipment_batches:[{at:old,items:[{product:'H9 PRO 4G',qty:2}]}]},[[old,2]]],
 [{...base,warehouse_exit_batches:[group]},[[old,2]]],
 [{...base,warehouse_exit_batches:[group,group],exchanges},[[old,2],[today,1]]],
 [{...base,warehouse_exit_batches:[group],shipment_batches:[batch]},[[old,3]]],
 [{...base,warehouse_exit_batches:[{...group,serials:[]}]},[]],
 [base,[]],
 [{...base,history},[[old,3]]],
 [{...base,history,returned_serials:['A']},[[old,3]]],
 [{...base,history,exchanges},[[old,3],[today,1]]],
 [{...base,exchanges},[[today,1]]],
 [{...base,shipment_batches:[batch,batch],exchanges},[[old,3],[today,1]]],
 [{...base,shipment_batches:[batch,{at:today,items:[{product:'X',serials:['D']}]}],exchanges},[[old,3],[today,1]]],
 [{...base,history:[{at:old,action:'۳ دستگاه از انبار خارج شد'}]},[[old,3]]]
];
for(const [o,want] of cases){
 const copy=JSON.stringify(o);
 assert.deepEqual(events(o).map(e=>[e.m.at,e.items.reduce((a,i)=>a+i.qty,0)]),want);
 assert.equal(JSON.stringify(o),copy);
}
const code=index.slice(index.indexOf('function gp_exit_report_unique_items_v40'),index.indexOf('\n}',index.indexOf('function gp_dated_batches_v1'))+2);
const test='<?php\n'+code+"\n$cases=json_decode(base64_decode('"+Buffer.from(JSON.stringify(cases)).toString('base64')+"'),true);"+`
foreach($cases as [$o,$want]){
 $got=[];
 foreach(gp_exit_report_events_v40([],$o) as $e)$got[]=[$e['at'],array_sum(array_column($e['items'],'qty'))];
 if($got!==$want)throw new RuntimeException('Excel mismatch');
}
echo '18 Excel checks passed';
`;
if(process.argv[3])fs.writeFileSync(process.argv[3],test);
else require('node:child_process').execFileSync('php',[],{input:test,stdio:['pipe','inherit','inherit']});
console.log('18 browser checks passed');