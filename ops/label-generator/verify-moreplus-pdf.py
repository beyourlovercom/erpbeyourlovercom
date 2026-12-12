"""MorePlus original-label contract, independent of CA. Local files only."""
import json
import re
import sys
import pypdfium2 as pdfium


def zxing_decode(image):
    import zxingcpp
    formats = {zxingcpp.BarcodeFormat.Code128: "CODE128",
               zxingcpp.BarcodeFormat.QRCode: "QRCODE"}
    return {(formats.get(x.format, "OTHER"), x.text)
            for x in zxingcpp.read_barcodes(image) if x.valid}


def verify(pdf, proof, decode=zxing_decode):
    kind = proof["kind"]
    if kind == "moreplus_carton":
        short = proof["inbound_short"]
        boxes = proof["boxes"]
        ids = [b["pack_id"] for b in boxes]
        if not boxes or len(ids) != len(set(ids)) or short in ids:
            raise ValueError("invalid carton proof")
        sizes = (288, 432)
    elif kind == "moreplus_sku":
        sizes = (189, 70)
        boxes = [None]
    elif kind == "moreplus_blue":
        sizes = (50 / 25.4 * 72, 30 / 25.4 * 72)
        boxes = [None]
    else:
        raise ValueError("unsupported kind")
    doc = pdfium.PdfDocument(pdf)
    try:
        if len(doc) != len(boxes):
            raise ValueError("page count")
        for i, box in enumerate(boxes):
            page = doc[i]
            w, h = page.get_size()
            if abs(w - sizes[0]) > .12 or abs(h - sizes[1]) > .12:
                raise ValueError("label dimensions")
            if box:
                expected = {("CODE128", box["pack_id"]), ("QRCODE", box["pack_id"]),
                            ("CODE128", short)}
                tp = page.get_textpage()
                try:
                    text = " ".join(tp.get_text_range().split())
                    head = tp.get_text_bounded(25, 370, 140, 383).strip()
                    ordinal = tp.get_text_bounded(165, 370, 260, 383).strip()
                    if head != proof["inbound_no"] or ordinal != f"Packages {i+1} of {len(boxes)}":
                        raise ValueError("inbound/ordinal mismatch")
                    if "MOREPLUS" not in text or f"Inbound Id : {short}" not in text:
                        raise ValueError("short inbound mismatch")
                    # Observed 4x6 template; fail closed if a different layout or
                    # too many rows prevents exact SKU/quantity column extraction.
                    skus = tp.get_text_bounded(28, 239, 139, 303).split()
                    qty = tp.get_text_bounded(225, 239, 259, 303).split()
                    if len(skus) != len(qty) or len(skus) != len(set(skus)):
                        raise ValueError("carton contents unreadable")
                    actual = dict(zip(skus, map(int, qty)))
                    if actual != box["sku_quantities"]:
                        raise ValueError("carton contents mismatch")
                finally:
                    tp.close()
            else:
                expected = {("CODE128", proof["barcode_value"])}
                if kind == "moreplus_sku":
                    tp = page.get_textpage()
                    try:
                        if tp.get_text_range().split() != [proof["barcode_value"], proof["short_code"]]:
                            raise ValueError("SKU printed identity mismatch")
                    finally:
                        tp.close()
            try:
                for dpi in (203, 300, 600):
                    bm = page.render(scale=dpi/72)
                    try:
                        if decode(bm.to_pil()) != expected:
                            raise ValueError(f"barcode mismatch page {i+1} DPI {dpi}")
                    finally:
                        bm.close()
            finally:
                page.close()
    finally:
        doc.close()
    return len(boxes)


if __name__ == "__main__":
    with open(sys.argv[2], encoding="utf-8") as f:
        proof = json.load(f)
    print("MOREPLUS_PDF_VERIFIED", verify(sys.argv[1], proof))
