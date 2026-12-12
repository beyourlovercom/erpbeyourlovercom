"""DE/Hannover observed label template only. Offline verification; no transport."""
import collections
import json
import re
import sys
import pypdfium2 as pdfium


def decode_zxing(image):
    import zxingcpp
    formats = {zxingcpp.BarcodeFormat.Code128: 'CODE128', zxingcpp.BarcodeFormat.QRCode: 'QRCODE'}
    return {(formats.get(x.format, 'OTHER'), x.text) for x in zxingcpp.read_barcodes(image) if x.valid}


def verify(source, proof, decode=decode_zxing):
    kind = proof['kind']
    doc = pdfium.PdfDocument(source)
    observed = collections.Counter()
    marks = set()
    try:
        if kind == 'de_carton':
            boxes = proof['boxes']
            if not boxes or len(doc) != len(boxes):
                raise ValueError('carton page count')
            dims = (283.46, 283.46)
        elif kind in ('de_sku','de_blue'):
            want = proof['sku_quantities']
            if not want or any(type(q) is not int or q < 1 for q in want.values()) or len(doc) != sum(want.values()):
                raise ValueError('SKU label count')
            dims = (198.43, 85.04) if kind == 'de_sku' else (50/25.4*72,30/25.4*72)
        else:
            raise ValueError('unsupported label')
        for i in range(len(doc)):
            page = doc[i]
            w, h = page.get_size()
            if abs(w-dims[0]) > .15 or abs(h-dims[1]) > .15:
                raise ValueError('label dimensions')
            tp = page.get_textpage()
            try:
                raw = [line.strip() for line in tp.get_text_range().splitlines() if line.strip()]
                if kind == 'de_carton':
                    box = boxes[i]
                    mark = box['pack_id']
                    rows = box['rows']
                    # No derivation of the real carton code from inbound number.
                    if not re.fullmatch(r'[A-Za-z0-9._-]{1,100}', mark) or mark in marks:
                        raise ValueError('duplicate/invalid carton')
                    marks.add(mark)
                    if not 1 <= len(rows) <= 5 or len({r['sku'] for r in rows}) != len(rows):
                        raise ValueError('carton row count')
                    if raw[0] != f'Inbound Box {i+1} of {len(boxes)}' or raw[-1] != mark:
                        raise ValueError('printed carton identity')
                    if not re.search(r'\bHannover\b', raw[1]) or not raw[1].endswith(f'SKUs: {len(rows)}'):
                        raise ValueError('warehouse/SKU count')
                    if not raw[2].endswith(f"PCS: {sum(r['quantity'] for r in rows)}"):
                        raise ValueError('carton quantity')
                    if raw[3] != 'SKU Item Name Qty' or len(raw) != len(rows)+6 or not raw[-2].startswith(proof['inbound_no']+' '):
                        raise ValueError('unexpected layout/inbound')
                    for j, r in enumerate(rows):
                        # Display-only text is supplied by independently verified evidence;
                        # never remove 'New' or change case in a warehouse identity.
                        sku, qty = r['sku'], r['quantity']
                        display = r.get('display_sku', sku)
                        if not re.fullmatch(r'[A-Za-z0-9._-]{1,100}', sku) or display not in (sku, sku+' New') or type(qty) is not int or qty<1:
                            raise ValueError('invalid SKU proof')
                        y = 100.3+17*j
                        printed = ' '.join(tp.get_text_bounded(12,h-(y+12),125,h-(y-3)).split())
                        m = re.search(r'(\d+)$', raw[4+j])
                        if (printed != display and not (r.get('display_sku') is None and printed == sku+' New')) or not raw[4+j].startswith(printed+' ') or not m or int(m.group(1)) != qty:
                            raise ValueError('printed carton content')
                        observed[sku] += qty
                    expected = {('CODE128',mark),('QRCODE',mark)}
                else:
                    if kind == 'de_blue':
                        if len(want)!=1 or sum(want.values())!=1:
                            raise ValueError('blue label must be one exact SKU')
                        sku=next(iter(want))
                    else:
                        if len(raw)<2 or raw[0]!=raw[1] or raw[0] not in want:
                            raise ValueError('printed SKU identity')
                        sku=raw[0]
                        # Live endpoint includes wrapped product name; original individual
                        # sample may contain only the two SKU lines.
                        names=proof.get('product_names')
                        if names is not None and (sku not in names or ''.join(''.join(raw[2:]).split()) != ''.join(names[sku].split())):
                            raise ValueError('printed product name')
                    observed[sku]+=1
                    expected={('CODE128',sku)}
            finally:
                tp.close()
            try:
                for dpi in (203,300,600):
                    bitmap=page.render(scale=dpi/72)
                    try:
                        if decode(bitmap.to_pil())!=expected:
                            raise ValueError(f'barcode mismatch page {i+1} dpi {dpi}')
                    finally:
                        bitmap.close()
            finally:
                page.close()
        if observed != collections.Counter(proof['sku_quantities']):
            raise ValueError('SKU coverage mismatch')
        return {'pages':len(doc),'checks':len(doc)*3,'sku_quantities':dict(observed)}
    finally:
        doc.close()


if __name__ == '__main__':
    with open(sys.argv[2],encoding='utf-8') as f:
        print(json.dumps(verify(sys.argv[1],json.load(f)),ensure_ascii=False))
