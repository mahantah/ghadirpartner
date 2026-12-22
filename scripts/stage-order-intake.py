"""Stage order-intake controls against the owner's current application code."""

import re
from pathlib import Path
from shutil import copyfile


class OrderIntakeStage:
    """Apply bounded code changes without restaging financial features."""

    def __init__(self, repository: Path) -> None:
        """Resolve public dependencies separately from private source files."""
        self.repository = repository

    @staticmethod
    def _insert(source: str, anchor: str, replacement: str) -> str:
        """Require a unique source anchor before adding a feature."""
        if replacement in source:
            return source
        if source.count(anchor) != 1:
            raise ValueError("Order intake source anchor mismatch")
        return source.replace(anchor, replacement, 1)

    def stage_order_intake(self, router: str, *, partner: bool) -> str:
        """Install the public status route and gate creation inside its write transaction."""
        root = "dirname(__DIR__)" if partner else "__DIR__"
        loader = f"require {root}.'/lib/order-intake-route.php';"
        anchor = (
            "require dirname(__DIR__).'/lib/order-followup-route.php';"
            if partner
            else "require __DIR__.'/lib/portal-activity-routes.php';"
        )
        if loader not in router:
            router = self._insert(router, anchor, loader + "\n" + anchor)
        marker = "/* GP_ORDER_INTAKE_TRANSACTION */"
        if router.count(loader) != 1:
            raise ValueError("Expected one order intake loader.")
        route = re.search(
            r"if\s*\(\s*\$p\s*===\s*['\"]/api/orders/add['\"](?:\s*&&\s*\$m\s*===\s*['\"]POST['\"])?\s*\)",
            router,
        )
        if route is None:
            raise ValueError("Expected one authenticated order creation route.")
        if router.index(loader) > route.start():
            # Staff order creation exits before the later activity routes are loaded.
            position = route.start()
            router = router.replace(loader + "\n", "", 1)
            if loader in router:
                raise ValueError("Expected a standalone order intake loader.")
            router = router[:position] + loader + "\n" + router[position:]
            return self.stage_order_intake(router, partner=partner)
        if marker in router:
            return router
        callback = re.search(
            r"db\(\s*true\s*,\s*(?:static\s+)?function\s*\([^)]*&\$(\w+)\s*\)\s*(?:use\s*\([^)]*\)\s*)?\{",
            router[route.end() :],
        )
        if callback is None:
            raise ValueError("Expected the locked order creation callback.")
        position = route.end() + callback.end()
        revision_anchor = "$id=$revisionIndex===null?$s['next_order']++:$revisionId;"
        revision = router.find(revision_anchor, position) if partner else -1
        if revision >= 0:
            position = revision
        guard = (
            marker + " global $gpOrderIntake; "
            "try{$gpOrderIntake->assertOpen($" + callback.group(1) + ");}"
            "catch(DomainException $error){fail($error->getMessage(),$error->getCode());}\n"
        )
        if revision >= 0:
            guard = "if($revisionIndex===null){" + guard + "}\n"
        return router[:position] + guard + router[position:]

    def stage(self, source: Path, output: Path) -> None:
        """Stage entry points and dependencies while preserving all unrelated bytes."""
        entries = (
            "index.php",
            "partners/index.php",
            "app.html",
            "lib/portal-account.php",
        )
        for name in entries:
            content = (source / name).read_text()
            if name in ("index.php", "partners/index.php"):
                content = self.stage_order_intake(
                    content, partner=name.startswith("partners/")
                )
            elif name == "app.html":
                content = content.replace(
                    '/assets/order-intake.js?v=1"', '/assets/order-intake.js?v=2"'
                )
                asset = '<script defer src="/assets/order-intake.js?v=2"></script>'
                if asset not in content:
                    endings = list(re.finditer(r"</body\s*>", content, re.IGNORECASE))
                    if not endings:
                        raise ValueError("Missing application body closing tag")
                    position = endings[-1].start()
                    content = content[:position] + asset + "\n" + content[position:]
            elif "'/api/order-intake'" not in content:
                content = self._insert(
                    content, "$commonReads = [", "$commonReads = ['/api/order-intake',"
                )
            target = output / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text(content)
        for name in (
            "lib/order-intake.php",
            "lib/order-intake-route.php",
            "config/order-intake.yaml",
            "assets/order-intake.js",
        ):
            target = output / name
            target.parent.mkdir(parents=True, exist_ok=True)
            copyfile(self.repository / name, target)
