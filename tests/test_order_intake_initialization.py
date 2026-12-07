"""Regress the production route layout that previously used an uninitialized guard."""

from __future__ import annotations

import json
import runpy
import shutil
import subprocess
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from typing import Protocol, cast


class IntakeStage(Protocol):
    """The staging facade exercised by the release regression."""

    def stage_order_intake(self, router: str, *, partner: bool) -> str:
        """Stage one sanitized order route."""
        ...


class IntakeInitializationTests(unittest.TestCase):
    """Check both initial installation and repair of the already deployed layout."""

    def setUp(self) -> None:
        """Load the real stager with no production files or database access."""
        root = Path(__file__).resolve().parents[1]
        namespace = runpy.run_path(str(root / "scripts/stage-order-intake.py"))
        self.stage = cast(IntakeStage, namespace["OrderIntakeStage"](root))

    def test_staff_guard_loads_before_early_order_route(self) -> None:
        """A later activity loader must never delay intake initialization."""
        fixture = (
            "if($p==='/api/orders/add'){$o=db(true,function(&$state){"
            "$state['orders'][]=[];return [];});out($o);}\n"
            "require __DIR__.'/lib/portal-activity-routes.php';"
        )
        output = self.stage.stage_order_intake(fixture, partner=False)
        self.assertLess(
            output.index("/lib/order-intake-route.php"),
            output.index("if($p==='/api/orders/add')"),
        )
        self.assertEqual(self.stage.stage_order_intake(output, partner=False), output)

    def test_repair_existing_guard_with_late_loader(self) -> None:
        """Repair the deployed marker instead of treating its presence as success."""
        fixture = (
            "if($p==='/api/orders/add'){$o=db(true,function(&$state){"
            "/* GP_ORDER_INTAKE_TRANSACTION */ global $gpOrderIntake; "
            "try{$gpOrderIntake->assertOpen($state);}"
            "catch(DomainException $error){fail($error->getMessage(),$error->getCode());}\n"
            "$state['orders'][]=[];return [];});out($o);}\n"
            "require __DIR__.'/lib/order-intake-route.php';\n"
            "require __DIR__.'/lib/portal-activity-routes.php';"
        )
        output = self.stage.stage_order_intake(fixture, partner=False)
        self.assertLess(
            output.index("/lib/order-intake-route.php"), output.index("assertOpen")
        )
        self.assertEqual(output.count("GP_ORDER_INTAKE_TRANSACTION"), 1)
        self.assertEqual(output.count("/lib/order-intake-route.php"), 1)
        self.assertEqual(self.stage.stage_order_intake(output, partner=False), output)

    def test_runtime_staff_order_respects_intake(self) -> None:
        """Execute the staged router and real intake facade with sanitized memory state."""
        root = Path(__file__).resolve().parents[1]
        if shutil.which("php") is None:
            self.skipTest("PHP CLI is required; the CI job installs PHP 7.4")
        fixture = (
            "if($p==='/api/orders/add'){$o=db(true,function(&$state){"
            "$state['orders'][]=['id'=>1];return ['id'=>1];});out($o);exit;}\n"
            "require __DIR__.'/lib/portal-activity-routes.php';"
        )
        router = self.stage.stage_order_intake(fixture, partner=False)
        for enabled, expected_status, expected_orders in (
            (True, 200, 1),
            (False, 409, 0),
        ):
            with self.subTest(enabled=enabled), TemporaryDirectory() as directory:
                destination = Path(directory)
                for name in (
                    "lib/order-intake.php",
                    "lib/order-intake-route.php",
                    "config/order-intake.yaml",
                ):
                    target = destination / name
                    target.parent.mkdir(parents=True, exist_ok=True)
                    shutil.copyfile(root / name, target)
                prefix = (
                    "<?php declare(strict_types=1);\n"
                    "$p='/api/orders/add';$m='POST';\n"
                    "$fixture=['orders'=>[],'settings'=>['order_intake_enabled'=>"
                    + ("true" if enabled else "false")
                    + "]];\n"
                    "function db(bool $write,callable $fn):array{global $fixture;return $fn($fixture); }\n"
                    "function out(array $data):void{global $fixture;echo json_encode(['status'=>200,'orders'=>count($fixture['orders'])]);}\n"
                    "function fail(string $message,int $status=400):void{global $fixture;echo json_encode(['status'=>$status,'orders'=>count($fixture['orders'])]);exit;}\n"
                )
                script = destination / "index.php"
                script.write_text(prefix + router)
                result = subprocess.run(
                    ["php", str(script)], check=True, capture_output=True, text=True
                )
                self.assertEqual(result.stderr, "")
                self.assertEqual(
                    json.loads(result.stdout),
                    {"status": expected_status, "orders": expected_orders},
                )

    def test_duplicate_loader_is_rejected(self) -> None:
        """Ambiguous source must fail before any private file can be replaced."""
        fixture = (
            "require __DIR__.'/lib/order-intake-route.php';\n"
            "require __DIR__.'/lib/order-intake-route.php';\n"
            "if($p==='/api/orders/add'){db(true,function(&$state){});}"
        )
        with self.assertRaises(ValueError):
            self.stage.stage_order_intake(fixture, partner=False)


if __name__ == "__main__":
    unittest.main()
