<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Logistics\Application\Wlwy\CanadaCartonPdf;
use RuntimeException;

/** Independent candidate SKU-label format. Prefer verified originals. Never redraw carton marks. */
final class MorePlusSkuLabels
{
    public function __construct(private MorePlusPdfVerifier $verifier) {}

    public function selectPreview(string $sku, string $shortCode, ?string $original): array
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $sku) || ! preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $shortCode)) {
            throw new RuntimeException('MP_SKU_LABEL_IDENTITY');
        }
        $proof = ['kind' => 'moreplus_sku', 'barcode_value' => $sku, 'short_code' => $shortCode];
        // An invalid official document is a mismatch, not a reason to silently replace it.
        $pdf = $original ?? $this->render($sku, $shortCode);
        $this->verifier->verify($pdf, $proof);

        return ['pdf' => $pdf, 'sha256' => hash('sha256', $pdf), 'source' => $original !== null ? 'original' : 'compatibility-preview', 'test_only' => true];
    }

    private function render(string $sku, string $shortCode): string
    {
        // Original samples: 189 x 70 pt; SKU Code128, visible SKU and short code.
        // Reuse only the generic Code128 vector encoder, not CA field rules.
        $content = CanadaCartonPdf::barcode($sku, 7, 29, 189, 70, 185, .48);
        $size = min(8, 145 / (strlen($sku) * .7));
        $small = min(6, 125 / (strlen($shortCode) * .7));
        $x = max(8, (189 - strlen($sku) * $size * .62) / 2);
        $sx = max(8, 70 - strlen($shortCode) * $small * .58 / 2);
        $content .= "BT /F1 $size Tf 1 0 0 1 $x 25 Tm ($sku) Tj ET\n";
        $content .= "BT /F1 $small Tf 1 0 0 1 $sx 5 Tm ($shortCode) Tj ET\n";
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 189 70] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
            5 => '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream'];
        $pdf = "%PDF-1.4\n";
        $offset = [];
        foreach ($objects as $k => $o) {
            $offset[] = strlen($pdf);
            $pdf .= "$k 0 obj\n$o\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach ($offset as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
