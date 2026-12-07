"""Exercise the locked order guard against sanitized routing fixtures."""

import runpy
from pathlib import Path

root = Path(__file__).resolve().parents[1]
stage_type = runpy.run_path(str(root / "scripts/stage-order-intake.py"))[
    "OrderIntakeStage"
]
stage = stage_type(root)
for partner in (False, True):
    anchor = (
        "require dirname(__DIR__).'/lib/order-followup-route.php';"
        if partner
        else "require __DIR__.'/lib/portal-activity-routes.php';"
    )
    fixture = (
        anchor
        + "\nif($p==='/api/orders/add'&&$m==='POST'){$u=auth(['customer']);$order=db(true,function(&$state)use($u){$state['orders'][]=[];return [];});out($order);}"
    )
    output = stage.stage_order_intake(fixture, partner=partner)
    assert output.index("assertOpen($state)") < output.index("$state['orders'][]")
    assert output.count("assertOpen") == 1
    assert stage.stage_order_intake(output, partner=partner) == output
print("Order intake stage passed")

legacy = "require __DIR__.'/lib/portal-activity-routes.php';\nif($p==='/api/orders/add'){$u=auth(['sales']);$o=db(true,function(&$s)use($u){$s['orders'][]=[];return [];});out($o);}"
assert "assertOpen($s)" in stage.stage_order_intake(legacy, partner=False)

revised = "require dirname(__DIR__).'/lib/order-followup-route.php';\nif($p==='/api/orders/add'&&$m==='POST'){$u=auth(['customer']);db(true,function(&$s)use($u){$revisionIndex=verifiedRevision($s);$id=$revisionIndex===null?$s['next_order']++:$revisionId;$s['orders'][]=[];});}"
output = stage.stage_order_intake(revised, partner=True)
assert (
    output.index("verifiedRevision")
    < output.index("assertOpen")
    < output.index("$s['next_order']++")
)
assert "if($revisionIndex===null)" in output
