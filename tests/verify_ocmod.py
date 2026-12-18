#!/usr/bin/env python3
"""Apply literal OCMOD operations to the pinned upstream tree and lint the result."""
import argparse
import pathlib
import subprocess
import tempfile
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parents[1]
XML = ROOT / "probg-product-sort-order-column.ocmod.xml"


def apply(source, file, optional=False):
    for op in file.findall("operation"):
        search = op.find("search").text.strip()
        add = op.find("add")
        content = add.text.strip("\n")
        position = add.attrib["position"]
        lines = source.splitlines()
        found = [i for i, line in enumerate(lines) if search.lower() in line.lower()]
        if not found:
            if optional:
                continue
            raise AssertionError(f"Missing anchor {file.attrib['path']}: {search}")
        # These anchors are deliberately unique, apart from the two native p.status sort lists.
        for i in reversed(found):
            if position == "before":
                lines[i:i] = content.splitlines()
            elif position == "after":
                lines[i+1:i+1] = content.splitlines()
            elif position == "replace":
                assert search in lines[i]
                lines[i:i+1] = lines[i].replace(search, content).splitlines()
            else:
                raise AssertionError(position)
        source = "\n".join(lines) + "\n"
    return source


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("upstream", type=pathlib.Path)
    parser.add_argument("--static-only", action="store_true")
    args = parser.parse_args()
    root = ET.parse(XML).getroot()
    assert root.findtext("version") == "1.5.1"
    generated = {}
    for file in root.findall("file"):
        path = file.attrib["path"]
        original = args.upstream / "upload" / path
        if not original.exists() and path.startswith(("admin/language/bg/", "admin/language/bg-bg/")):
            # Official upstream ships EN only. Exercise translation operations on an EN-shaped fixture.
            original = args.upstream / "upload/admin/language/en-gb/catalog/product.php"
        generated[path] = apply(original.read_text(), file)

    ctrl = generated["admin/controller/catalog/product.php"]
    model = generated["admin/model/catalog/product.php"]
    twig = generated["admin/view/template/catalog/product_list.twig"]
    assert ctrl.count("public function probgUpdateProductStatus()") == 1
    assert model.count("public function probgUpdateNativeStatus(") == 1
    assert twig.count('class="form-control probg-product-status"') == 1
    assert twig.count("probgBindInlineProductEditor('.probg-product-status'") == 1
    assert twig.count('class="form-control probg-quantity"') == 1
    assert twig.count('class="form-control probg-sort-order"') == 1
    assert 'colspan="12"' in twig
    assert twig.count('probg-stock-status-heading') == 2
    assert twig.count('{{ column_probg_stock_status }}</td>') == 1
    assert twig.count('function probgMoveProductStatusEditors()') == 1
    assert twig.count('probgMoveProductStatusEditors();') == 1
    assert twig.index('probgMoveProductStatusEditors();') < twig.index("probgBindInlineProductEditor('.probg-sort-order'")
    # Preserve the title cell so subsequent OCMODs can still replace or extend it.
    assert twig.count('<td class="text-left">{{ product.name }}</td>') == 1
    assert twig.count('class="form-control probg-stock-status"') == 1
    assert twig.count("probgBindInlineProductEditor('.probg-stock-status'") == 1
    assert "stock_status_name|e" in twig
    assert "product.probg_inline_stock_status_name|e" in twig
    assert "product.probg_inline_stock_status_known" in twig
    assert ctrl.count("public function probgUpdateProductStockStatus()") == 1
    assert model.count("public function probgUpdateNativeStockStatus(") == 1
    assert "p.stock_status_id = ss.stock_status_id, p.date_modified = NOW()" in model
    assert ctrl.count("getStockStatuses(array('order' => 'ASC'))") == 1
    assert "product.probg_inline_native_status in [0, 1]" in twig
    assert "hash_equals($session_token, $token)" in ctrl
    assert "AND status IN (0, 1)" in model
    # Keep the native status-cell anchor for later OCMODs (e.g. importer badges).
    assert twig.count('<td class="text-left">{{ product.status }}</td>') == 1

    # Use the actual native localisation model for the endpoint tests.
    stock_model_path = "admin/model/localisation/stock_status.php"
    generated[stock_model_path] = (args.upstream / "upload" / stock_model_path).read_text()

    with tempfile.TemporaryDirectory() as work:
        out = pathlib.Path(work)
        for path, content in generated.items():
            dest = out / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_text(content)
            if path.endswith(".php") and not args.static_only:
                subprocess.run(["php", "-l", str(dest)], check=True)
        script = twig.split('<script type="text/javascript"><!--', 1)[1].split("//--></script>", 1)[0]
        script = script.replace("{{ user_token }}", "test-token")
        # Other upstream Twig interpolations only occur inside JS strings.
        js = out / "inline.js"
        js.write_text(script)
        subprocess.run(["node", "--check", str(js)], check=True)
        if not args.static_only:
            subprocess.run(["php", str(ROOT / "tests/status_endpoint.php"), str(out)], check=True)
    print("OCMOD anchors, existing editors and JavaScript syntax verified")


if __name__ == "__main__":
    main()
