<?php

namespace App\Modules\Logistics\Application\Xlwms;

use RuntimeException;
use Symfony\Component\Process\Process;

class DeRestockPdfVerifier
{
    public function verify(string $pdf, array $proof): void
    {
        $python = config('wlwy.ca_inbound_pdf_python');
        if (! $python || ! is_file($python) || ! is_executable($python)) {
            throw new RuntimeException('DE_RESTOCK_VERIFIER_UNAVAILABLE');
        }
        $a = tempnam(sys_get_temp_dir(), 'de-pdf-');
        $b = tempnam(sys_get_temp_dir(), 'de-proof-');
        try {
            if (! $a || ! $b) {
                throw new RuntimeException('DE_RESTOCK_VERIFIER_UNAVAILABLE');
            }
            chmod($a, 0600);
            chmod($b, 0600);
            if (file_put_contents($a, $pdf) !== strlen($pdf) || file_put_contents($b, json_encode($proof, JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('DE_RESTOCK_VERIFIER_UNAVAILABLE');
            }
            $process = new Process([$python, base_path('ops/label-generator/verify-de-restock-pdf.py'), $a, $b], null, null, null, 240);
            $process->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('DE_RESTOCK_PDF_VERIFY_FAILED');
            }
            $r = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $want = $proof['sku_quantities'];
            $got = $r['sku_quantities'] ?? [];
            ksort($want, SORT_STRING);
            ksort($got, SORT_STRING);
            $pages = $proof['kind'] === 'de_carton' ? count($proof['boxes']) : array_sum($want);
            if ($got !== $want || ($r['pages'] ?? null) !== $pages || ($r['checks'] ?? null) !== $pages * 3) {
                throw new RuntimeException('DE_RESTOCK_PDF_VERIFY_FAILED');
            }
        } finally {
            if ($a) {
                @unlink($a);
            }if ($b) {
                @unlink($b);
            }
        }
    }
}
