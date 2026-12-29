const fs=require('node:fs'),patch=require('../scripts/exit-history.cjs');
const source=fs.readFileSync('scripts/patch-partial-shipment-per-serial.py','utf8');
const {index}=patch(source.slice(source.indexOf('function exitMeta(o){let')),source);
const code=index.slice(index.indexOf('function gp_exit_report_unique_items_v40'),index.indexOf('\n}',index.indexOf('function gp_dated_batches_v1'))+2);
const audit=fs.readFileSync('scripts/exit-aggregate.php','utf8');
fs.writeFileSync(process.argv[2],audit+'\n'+code+'\n');
