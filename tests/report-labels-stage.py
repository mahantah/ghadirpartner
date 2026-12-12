"""Exercise bounded production patches using synthetic source only."""
from importlib import import_module
from pathlib import Path
from tempfile import TemporaryDirectory
import sys

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'scripts'))
Stage = import_module('stage-report-labels').ReportLabelsStage

with TemporaryDirectory() as directory:
    source = Path(directory) / 'source'
    output = Path(directory) / 'output'
    again = Path(directory) / 'again'
    fixtures = {
        'index.php': "<?php GpOrderDisplay::decorate($o); if($p==='/export/exit.xlsx'){\n'customer_code'=>$c['code']??'',\n'مشتری','کد مشتری','کالا / مدل'\n$r['customer'],$r['customer_code'];\nxlsx_out('ghadir-exit-report.xlsx',$rows);}\n// untouched",
        'app.html': '''/assets/warehouse-operations.js?v=2 /assets/order-followup.js?v=28
/assets/redesign-v5348.css?v=5348&whfix=test /assets/ui-v53417.css?v=53421&whfix=test /assets/native-banners.js?v=2
function renderExitReport(){return `<td>${esc(x.o.customer_name)}<div class="small">${esc(x.c.code||'')}</div></td>`;}
function untouched(){}''',
        'lib/warehouse-operations-route.php': "AUTH_UNCHANGED ->receipts($state['warehouse_movements'] ?? [], $day, $model) WRITE_ROUTES_UNCHANGED",
        'lib/warehouse-operations.php': 'PREFIX_UNCHANGED\n' + (ROOT / 'tests/receipt-method-baseline.txt').read_text(encoding='utf-8') + '    /** Register a return UNCHANGED */',
    }
    for name in ['lib/order-display.php', 'assets/warehouse-operations.js', 'assets/order-followup.js',
                 'assets/redesign-v5348.css', 'assets/ui-v53417.css', 'assets/native-banners.js']:
        fixtures[name] = (ROOT / name).read_text(encoding='utf-8')
    for name, content in fixtures.items():
        path = source / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding='utf-8')
    stage = Stage(ROOT)
    stage.stage(source, output)
    stage.stage(output, again)
    for path in output.rglob('*'):
        if path.is_file():
            assert path.read_bytes() == (again / path.relative_to(output)).read_bytes(), path
    index = (output / 'index.php').read_text(encoding='utf-8')
    assert "'company'=>$c['company']??''" in index
    assert "'مشتری','شرکت','کد مشتری'" in index
    assert "$r['customer'],$r['company'],$r['customer_code']" in index
    app = (output / 'app.html').read_text(encoding='utf-8')
    assert "${esc(x.c.company||'')}" in app
    receipt = (output / 'lib/warehouse-operations.php').read_text(encoding='utf-8')
    assert receipt.startswith('PREFIX_UNCHANGED\n')
    assert receipt.endswith('    /** Register a return UNCHANGED */')
    (source / 'assets/order-followup.js').write_text('UNKNOWN LIVE CHANGE', encoding='utf-8')
    try:
        stage.stage(source, again)
    except ValueError:
        pass
    else:
        raise AssertionError('Unknown live code must block release')
print('PASS: bounded report patches, company exports, idempotency and unknown-source rejection')
