"""Verify every expected warehouse Pack ID independently from rendered PDF pages.
Requires a dedicated Python environment with pinned pypdfium2, Pillow, zxing-cpp.
Input paths and expected carton list are local files only. No network or print.
"""
import json
import sys
import pypdfium2 as pdfium
import zxingcpp

def main():
    pdf, proof_file = sys.argv[1:3]
    proof = json.load(open(proof_file, encoding="utf-8"))
    if proof.get("kind") in ("sku", "warehouse_blue"):
        doc = pdfium.PdfDocument(pdf)
        try:
            if len(doc) != 1: raise ValueError("SKU PDF page count")
            page = doc[0]
            w,h=page.get_size()
            blue = proof.get("kind") == "warehouse_blue"
            ew, eh = (50/25.4*72,30/25.4*72) if blue else (70,40)
            if abs(w-ew)>0.1 or abs(h-eh)>0.1: raise ValueError("SKU label dimensions")
            for dpi in (203,300,600):
                bitmap=page.render(scale=dpi/72)
                codes={c.text for c in zxingcpp.read_barcodes(bitmap.to_pil()) if c.valid}
                if codes!={proof["barcode_value"] if blue else proof["sku_id"]}: raise ValueError(f"SKU barcode mismatch at {dpi} DPI")
                bitmap.close()
            page.close()
        finally: doc.close()
        print("SKU_PDF_VERIFIED 1")
        return
    expected = {b["pack_id"]: {r["sku_id"] for r in b["lines"]} for b in proof["boxes"]}
    if not expected or len(expected) != len(proof["boxes"]):
        raise ValueError("duplicate expected Pack ID")
    seen = set()
    doc = pdfium.PdfDocument(pdf)
    try:
        if len(doc) != len(expected):
            raise ValueError("wrong PDF page count")
        for page in doc:
            w,h=page.get_size()
            if not (80 <= w <= 1000 and 80 <= h <= 1000):
                raise ValueError("unexpected page dimensions")
            bitmap=page.render(scale=300/72)
            im=bitmap.to_pil()
            codes = {c.text for c in zxingcpp.read_barcodes(im) if c.valid}
            packs = codes & expected.keys()
            if len(packs) != 1:
                raise ValueError("missing or ambiguous Pack ID")
            pack = next(iter(packs))
            if pack in seen or codes - ({pack} | expected[pack]):
                raise ValueError("duplicate or unrelated barcode")
            seen.add(pack)
            bitmap.close()
            page.close()
    finally:
        doc.close()
    if seen != set(expected):
        raise ValueError("incomplete")
    print("CARTON_PDF_VERIFIED", len(seen))
if __name__ == "__main__":
    main()
