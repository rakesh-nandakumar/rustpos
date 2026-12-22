#!/usr/bin/env python3
"""
Flattens the two Ribundu (PBI Food City) workbooks into one JSON file that
RibunduCatalogueSeeder reads.

    python ribundu-data/extract-catalogue.py

Output: database/seeders/data/ribundu-catalogue.json

This script does EXTRACTION ONLY. Every business decision -- how a product is
categorised, which unit of measure it maps to, how much demo stock it gets --
lives in PHP (App\\Support\\Ribundu\\CatalogueTaxonomy and config/ribundu.php)
so it is reviewable and editable in the codebase. The one judgement call made
here is which purchase line counts as "the latest price", because that rule is
inseparable from the quirks of the source sheet:

  * "BARCODE ListofItems.xlsx"  -> Name / Alias(barcode) / Parent Group /
    Op. Stock (always 0, so it is ignored) / Unit.
  * "PRICE List of PurchaseVouchers.xlsx" -> every purchase line Jan 1 2026 to
    Sep 5 2026. Date / Vch No / Particulars(supplier) repeat only on the first
    line of a voucher, so they are carried down.

  Item Details in the price sheet matches Name in the barcode sheet exactly for
  all 2,670 priced items, so the product name is the join key.

Latest-price rule, in order:
  1. The most recent line where 0 < Price <= MRP. The sheet mixes unit and
     case quantities on the same item (ANCHOR 400G appears both as qty 36 @
     1,147 and qty 1 @ 39,572 -- the same carton priced two ways), and it
     carries free-issue lines at Price 0. Requiring cost <= MRP filters both.
  2. Otherwise the most recent line with Price > 0, flagged cost_above_mrp.
  3. Otherwise no cost at all, flagged no_cost.
  MRP is taken as the most recent non-zero MRP for the item, independent of
  which line supplied the cost.
"""

import datetime
import json
import os
import re
import sys
import zipfile
from collections import defaultdict
from xml.etree import ElementTree as ET

NS = "{http://schemas.openxmlformats.org/spreadsheetml/2006/main}"

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
ITEMS_XLSX = os.path.join(HERE, "BARCODE ListofItems.xlsx")
PRICES_XLSX = os.path.join(HERE, "PRICE List of PurchaseVouchers.xlsx")
OUT = os.path.join(ROOT, "database", "seeders", "data", "ribundu-catalogue.json")


def shared_strings(zf):
    out = []
    with zf.open("xl/sharedStrings.xml") as fh:
        for _, el in ET.iterparse(fh, events=("end",)):
            if el.tag == NS + "si":
                out.append("".join(t.text or "" for t in el.iter(NS + "t")))
                el.clear()
    return out


def sheet_rows(path):
    zf = zipfile.ZipFile(path)
    strings = shared_strings(zf)
    with zf.open("xl/worksheets/sheet1.xml") as fh:
        for _, el in ET.iterparse(fh, events=("end",)):
            if el.tag != NS + "row":
                continue
            row = {}
            for cell in el.findall(NS + "c"):
                col = re.match(r"[A-Z]+", cell.get("r")).group()
                kind = cell.get("t")
                value_el = cell.find(NS + "v")
                if kind == "inlineStr":
                    value = "".join(t.text or "" for t in cell.iter(NS + "t"))
                elif value_el is None:
                    value = None
                elif kind == "s":
                    value = strings[int(value_el.text)]
                else:
                    value = value_el.text
                row[col] = value
            yield row
            el.clear()


def clean(value):
    if value is None:
        return None
    value = " ".join(str(value).split())
    return value or Non


def to_float(value):
    try:
        return float(value)
    except (TypeError, ValueError):
        return 0.0


def excel_date(serial):
    try:
        days = int(float(serial))
    except (TypeError, ValueError):
        return None
    return (datetime.date(1899, 12, 30) + datetime.timedelta(days=days)).isoformat()


def read_items():
    """Name / Alias / Parent Group / Op. Stock / Unit, header on row 4."""
    items = []
    for index, row in enumerate(sheet_rows(ITEMS_XLSX)):
        if index < 4:
            continue
        name = clean(row.get("A"))
        if not name:
            continue
        items.append(
            {
                "name": name,
                "barcode": clean(row.get("B")),
                "group": clean(row.get("C")) or "UNGROUPED",
                "unit": clean(row.get("E")) or "NOS",
            }
        )
    return items


def read_purchase_lines():
    """Date / Vch No / Particulars / Item Details / MRP / MC / Qty / Unit / Price / Amount."""
    lines = []
    date = voucher = supplier = None
    for index, row in enumerate(sheet_rows(PRICES_XLSX)):
        if index < 5:
            continue
        if row.get("A"):
            date = row["A"]
        if row.get("B"):
            voucher = row["B"]
        if row.get("C"):
            supplier = clean(row["C"])
        item = clean(row.get("D"))
        if not item or clean(row.get("F")) == "Totals":
            continue
        lines.append(
            {
                "seq": len(lines),
                "date": excel_date(date),
                "voucher": clean(voucher),
                "supplier": supplier,
                "item": item,
                "mrp": to_float(row.get("E")),
                "qty": to_float(row.get("G")),
                "cost": to_float(row.get("I")),
            }
        )
    return lines


def latest_price(lines):
    """Apply the rule documented in the module docstring to one item's lines."""
    lines.sort(key=lambda line: (line["date"] or "", line["seq"]))

    mrps = [line["mrp"] for line in lines if line["mrp"] > 0]
    mrp = mrps[-1] if mrps else None

    sane = [ln for ln in lines if 0 < ln["cost"] <= ln["mrp"]]
    if sane:
        chosen, quality = sane[-1], "ok"
    else:
        priced = [ln for ln in lines if ln["cost"] > 0]
        if priced:
            chosen, quality = priced[-1], "cost_above_mrp"
        else:
            chosen, quality = lines[-1], "no_cost"

    if mrp is None:
        quality = "no_mrp"

    return {
        "cost": round(chosen["cost"], 2) if quality == "ok" else None,
        "mrp": round(mrp, 2) if mrp is not None else None,
        "supplier": chosen["supplier"],
        "date": chosen["date"],
        "voucher": chosen["voucher"],
        "receipts": len(lines),
        "quality": quality,
    }


def main():
    for path in (ITEMS_XLSX, PRICES_XLSX):
        if not os.path.exists(path):
            sys.exit("missing source workbook: " + path)

    items = read_items()
    lines = read_purchase_lines()

    by_item = defaultdict(list)
    for line in lines:
        by_item[line["item"]].append(line)

    prices = {name: latest_price(rows) for name, rows in by_item.items()}

    suppliers = sorted({line["supplier"] for line in lines if line["supplier"]})

    unmatched = sorted(set(prices) - {item["name"] for item in items})

    for item in items:
        item["price"] = prices.get(item["name"])

    quality = defaultdict(int)
    for item in items:
        quality["unpriced" if not item["price"] else item["price"]["quality"]] += 1

    payload = {
        "generated_at": datetime.datetime.now().replace(microsecond=0).isoformat(),
        "sources": {
            "items": os.path.basename(ITEMS_XLSX),
            "prices": os.path.basename(PRICES_XLSX),
            "price_period": "2026-01-01 to 2026-09-05",
        },
        "stats": {
            "items": len(items),
            "purchase_lines": len(lines),
            "priced_items": len(prices),
            "suppliers": len(suppliers),
            "price_quality": dict(quality),
            "price_items_not_in_barcode_sheet": unmatched,
        },
        "suppliers": suppliers,
        "items": items,
    }

    os.makedirs(os.path.dirname(OUT), exist_ok=True)
    with open(OUT, "w", encoding="utf-8") as fh:
        json.dump(payload, fh, ensure_ascii=False, indent=1)

    print("wrote " + OUT)
    for key, value in payload["stats"].items():
        if key != "price_items_not_in_barcode_sheet":
            print("  {}: {}".format(key, value))
    print("  unmatched price rows: {}".format(len(unmatched)))


if __name__ == "__main__":
    main()
