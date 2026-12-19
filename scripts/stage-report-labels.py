"""Patch only read-only report presentation against the current owner-hosted source."""
import hashlib
from pathlib import Path


class ReportLabelsStage:
    """Keep stock, payment actions, permissions and all unrelated source bytes intact."""

    def __init__(self, repository: Path) -> None:
        self.repository = repository

    @staticmethod
    def replace_once(source: str, old: str, new: str) -> str:
        """Require a unique known anchor and allow a verified second staging pass."""
        if new in source:
            if source.count(new) != 1 or old in source.replace(new, "", 1):
                raise ValueError("Duplicated report label source anchor")
            return source
        if source.count(old) != 1:
            raise ValueError("Report label source anchor mismatch")
        return source.replace(old, new, 1)

    @staticmethod
    def digest(source: str) -> str:
        return hashlib.sha256(source.replace("\r\n", "\n").encode()).hexdigest()

    @staticmethod
    def receipt_method(source: str) -> tuple[int, int]:
        start = source.index("    /** Read daily totals")
        return start, source.index("    /** Register a return", start)

    def stage(self, source: Path, output: Path) -> None:
        """Refuse unknown live versions instead of overwriting unrelated changes."""
        entries = ["index.php", "app.html", "lib/warehouse-operations.php", "lib/warehouse-operations-route.php",
                   "lib/order-display.php", "assets/warehouse-operations.js", "assets/order-followup.js",
                   "assets/redesign-v5348.css", "assets/ui-v53417.css", "assets/native-banners.js"]
        for name in entries:
            original = (source / name).read_bytes().decode("utf-8")
            content = original
            if name == "index.php":
                content = self.replace_once(content, "GpOrderDisplay::decorate($o);", "GpOrderDisplay::decorate($o,$s);")
                start = content.index("if($p==='/export/exit.xlsx'){")
                end = content.index("xlsx_out('ghadir-exit-report.xlsx',$rows);", start)
                block = content[start:end]
                block = self.replace_once(block, "'customer_code'=>$c['code']??'',", "'company'=>$c['company']??'','customer_code'=>$c['code']??'',")
                block = self.replace_once(block, "'مشتری','کد مشتری','کالا / مدل'", "'مشتری','شرکت','کد مشتری','کالا / مدل'")
                block = self.replace_once(block, "$r['customer'],$r['customer_code']", "$r['customer'],$r['company'],$r['customer_code']")
                content = content[:start] + block + content[end:]
            elif name == "app.html":
                start = content.index("function renderExitReport(){")
                end = content.index("function ", start + len("function renderExitReport(){"))
                block = content[start:end]
                old = '<td>${esc(x.o.customer_name)}<div class="small">${esc(x.c.code||\'\')}</div></td>'
                new = '<td>${esc(x.o.customer_name)}<div class="small">${esc(x.c.company||\'\')}</div><div class="small">${esc(x.c.code||\'\')}</div></td>'
                content = content[:start] + self.replace_once(block, old, new) + content[end:]
                content = self.replace_once(content, "/assets/warehouse-operations.js?v=2", "/assets/warehouse-operations.js?v=3")
                content = self.replace_once(content, "/assets/order-followup.js?v=28", "/assets/order-followup.js?v=29")
                content = self.replace_once(content, "/assets/redesign-v5348.css?v=5348&", "/assets/redesign-v5348.css?v=5348compact1&")
                content = self.replace_once(content, "/assets/ui-v53417.css?v=53421&", "/assets/ui-v53417.css?v=53421compact1&")
                content = self.replace_once(content, "/assets/native-banners.js?v=2", "/assets/native-banners.js?v=3")
            elif name == "lib/warehouse-operations-route.php":
                old = "->receipts($state['warehouse_movements'] ?? [], $day, $model)"
                content = self.replace_once(content, old, old[:-1] + ", $state['inventory'] ?? [], $state['cartons'] ?? [])")
            elif name == "lib/warehouse-operations.php":
                reference = (self.repository / name).read_text(encoding="utf-8")
                start, end = self.receipt_method(content)
                new_start, new_end = self.receipt_method(reference)
                old, new = content[start:end], reference[new_start:new_end]
                if self.digest(old) != self.digest(new):
                    if self.digest(old) != "58a0d072ecfdfd43df5032c0a147d52c350c9d7a8fdabb4ce64f4457a41fdc8d":
                        raise ValueError("Unknown receipt report implementation")
                    content = content[:start] + (new.replace("\n", "\r\n") if "\r\n" in old else new) + content[end:]
            else:
                reference = (self.repository / name).read_text(encoding="utf-8")
                baseline = {
                    "lib/order-display.php": "b78766c961aa8dcf48818f0ed77469c5b9095e559b8fa09d75225cae5542df69",
                    "assets/warehouse-operations.js": "4963d90c67e6a7ad6b3388679e44ecda43df1dd70496e41a47dc30008b6e8bb2",
                    "assets/order-followup.js": "0477485bb39945f7618e6fd4f999a1a1eb956dba4f484736f2f0981129371baa",
                    "assets/redesign-v5348.css": "174410eda52002cc7c45e92dee2f9f77bf80c74a1700ede481bf429d523e4278",
                    "assets/ui-v53417.css": "0cdbb58c8a3f0198d58f56e37d0a78c6ed9581c0b6251f6c3ba581c3f4e43bb5",
                    "assets/native-banners.js": "d4f491962624dd4a77f9cb7e01bea70a95e493c29108f5b008946ccd4de59bec",
                }[name]
                if self.digest(content) not in (baseline, self.digest(reference)):
                    raise ValueError("Live report dependency changed: " + name)
                content = reference.replace("\n", "\r\n") if "\r\n" in original else reference
            target = output / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(content.encode("utf-8"))
