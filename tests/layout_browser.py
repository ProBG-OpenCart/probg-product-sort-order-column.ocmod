#!/usr/bin/env python3
"""Exercise the actual layout function in Chromium, using native-shaped table fixtures."""
import argparse
import pathlib
import re
import xml.etree.ElementTree as ET

from playwright.sync_api import sync_playwright
from verify_ocmod import apply, XML

HEAD = """
<thead><tr>
<td>Select</td><td>Image</td><td>ID</td>
<td><a href="index.php?route=catalog/product&amp;sort=pd.name">Product name</a></td>
<td>Model</td><td>Price</td><td>Quantity</td><td>Sort Order</td><td>Date Added</td>
<td class="probg-stock-status-heading">Stock Status</td>
<td><a class="asc" href="index.php?route=catalog/product&amp;sort=p.status">Status</a></td>
<td>Action</td>
</tr></thead>
"""
ROW1 = """
<tr id="row-17">
<td><input type="checkbox" name="selected[]" value="17"></td><td>image</td><td>17</td>
<td id="product-name"><a href="/product/17">Custom product title</a><span class="existing-addon">SKU badge</span></td>
<td>model</td><td>12.00</td><td><input class="probg-quantity" value="9"></td>
<td><input class="probg-sort-order" value="4"></td><td>2026-01-02</td>
<td><div class="input-group"><select class="probg-stock-status" data-product-id="17" data-original-value="5"><option value="5">In Stock</option><option value="123">Custom status</option></select><span class="probg-stock-status-feedback"></span></div></td>
<td><div class="input-group"><select class="probg-product-status" data-product-id="17" data-original-value="1"><option value="1">Enabled</option><option value="0">Disabled</option><option value="3">Unavailable</option></select><span class="probg-product-status-feedback"></span></div></td>
<td><a href="/edit/17">Edit</a></td>
</tr>
"""
ROW2 = """
<tr id="row-18">
<td></td><td>image</td><td>18</td><td>Read-only product</td>
<td>model</td><td>12.00</td><td>0</td><td>0</td><td>2026-01-02</td>
<td>Unknown stock status (#999)</td><td><span class="label label-warning">Unprocessed</span></td><td>Edit</td>
</tr>
"""


def fixture(rows, head=HEAD):
    return '<form id="form-product"><table>' + head + '<tbody>' + rows + '</tbody></table></form>'


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("upstream", type=pathlib.Path)
    parser.add_argument("--chromium-executable")
    args = parser.parse_args()
    target = ET.parse(XML).getroot().find("file[@path='admin/view/template/catalog/product_list.twig']")
    original = args.upstream / "upload/admin/view/template/catalog/product_list.twig"
    generated = apply(original.read_text(), target)
    match = re.search(
        r"function probgMoveProductStatusEditors\(\) \{[\s\S]+?\n\}\n(?=\nfunction probgBindInlineProductEditor)",
        generated,
    )
    assert match, "layout function not found in generated Twig"
    script = match.group(0) + "\nprobgMoveProductStatusEditors();"

    with sync_playwright() as pw:
        launch = {"headless": True}
        if args.chromium_executable:
            launch["executable_path"] = args.chromium_executable
        browser = pw.chromium.launch(**launch)
        page = browser.new_page(viewport={"width": 1200, "height": 700})
        page.set_content(fixture(ROW1 + ROW2))
        page.evaluate("""() => {
            window.oldStatus = document.querySelector('.probg-product-status');
            window.oldStock = document.querySelector('.probg-stock-status');
            window.oldSort = document.querySelector('a[href*="sort=p.status"]');
            window.events = 0;
            window.oldStatus.addEventListener('change', () => window.events++);
            window.oldStock.addEventListener('change', () => window.events++);
        }""")
        page.add_script_tag(content=script)
        assert page.locator("thead tr td").count() == 10
        assert page.locator("#row-17 > td").count() == 10
        assert page.locator("#row-18 > td").count() == 10
        assert page.locator("#product-name > .probg-product-status-details").count() == 1
        assert page.locator("#product-name .existing-addon").count() == 1
        assert page.locator("#product-name .probg-product-status").count() == 1
        assert page.locator("#product-name .probg-stock-status").count() == 1
        assert page.locator("#product-name .probg-product-status-field").count() == 2
        assert page.locator("#row-18 .probg-product-status-details").inner_text().find("Unprocessed") >= 0
        assert page.locator("#row-18 .probg-product-status-details").inner_text().find("Unknown stock status") >= 0
        assert page.evaluate("""() => window.oldStatus === document.querySelector('.probg-product-status') &&
            window.oldStock === document.querySelector('.probg-stock-status') &&
            window.oldSort === document.querySelector('.probg-product-status-sort a')""")
        assert page.locator(".probg-product-status-sort a").get_attribute("class") == "asc"
        assert page.locator(".probg-stock-status").get_attribute("data-original-value") == "5"
        page.select_option(".probg-product-status", "0")
        page.select_option(".probg-stock-status", "123")
        assert page.evaluate("window.events") == 2
        # The layout can be called twice without duplicating controls or sort links.
        page.evaluate("probgMoveProductStatusEditors()")
        assert page.locator(".probg-product-status-details").count() == 2

        page.set_content(fixture('<tr><td colspan="12">No results</td></tr>'))
        page.add_script_tag(content=script)
        assert page.locator("thead tr td").count() == 10
        assert page.locator("tbody td").get_attribute("colspan") == "10"

        # A custom or incompatible table structure must retain its original columns.
        page.set_content(fixture(ROW1 + '<tr><td colspan="2">custom row</td><td>extra</td></tr>'))
        page.add_script_tag(content=script)
        assert page.locator("thead tr td").count() == 12
        assert page.locator("#row-17 > td").count() == 12
        assert page.locator(".probg-product-status-details").count() == 0

        page.set_content(fixture(ROW1, HEAD.replace("sort=pd.name", "sort=custom")))
        page.add_script_tag(content=script)
        assert page.locator("thead tr td").count() == 12
        assert page.locator(".probg-product-status").count() == 1
        browser.close()
    print("Chromium layout, existing node identity, sorting, read-only values, empty rows and compatibility fallback passed")


if __name__ == "__main__":
    main()
