<?php
namespace App\Modules\Logistics\Application\Wlwy;

use Symfony\Component\Process\Process;
use RuntimeException;

class CanadaPdfVerifier
{
    public function verify(string $pdf,array $proof):void
    {
        $python=config('wlwy.ca_inbound_pdf_python');
        if(!$python||!is_file($python)||!is_executable($python))throw new RuntimeException('CA_LABEL_VERIFIER_UNAVAILABLE');
        $a=tempnam(sys_get_temp_dir(),'ca-pdf-');$b=tempnam(sys_get_temp_dir(),'ca-proof-');
        try{
            chmod($a,0600);chmod($b,0600);file_put_contents($a,$pdf);file_put_contents($b,json_encode($proof,JSON_THROW_ON_ERROR));
            $process=new Process([$python,base_path('ops/label-generator/verify-carton-pdf.py'),$a,$b],null,null,null,90);
            try{$process->run();}catch(\Throwable){throw new RuntimeException('CA_LABEL_VERIFIER_UNAVAILABLE');}
            if(!$process->isSuccessful()||trim($process->getOutput())!== (in_array($proof['kind']??null,['sku','warehouse_blue'],true)?'SKU_PDF_VERIFIED 1':'CARTON_PDF_VERIFIED '.count($proof['boxes'])))throw new RuntimeException('CA_LABEL_BARCODE_VERIFICATION_FAILED');
        }finally{@unlink($a);@unlink($b);}
    }
}
