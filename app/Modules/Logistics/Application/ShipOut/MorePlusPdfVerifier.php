<?php

namespace App\Modules\Logistics\Application\ShipOut;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Same pinned decoder environment as CA, different warehouse-specific contract. */
class MorePlusPdfVerifier
{
    public function verify(string $pdf,array $proof):void
    {
        $python=config('wlwy.ca_inbound_pdf_python');
        if(!$python||!is_file($python)||!is_executable($python))throw new RuntimeException('MP_LABEL_VERIFIER_UNAVAILABLE');
        $a=tempnam(sys_get_temp_dir(),'mp-pdf-');$b=tempnam(sys_get_temp_dir(),'mp-proof-');
        try{
            if(!$a||!$b)throw new RuntimeException('MP_LABEL_VERIFIER_UNAVAILABLE');
            chmod($a,0600);chmod($b,0600);
            if(file_put_contents($a,$pdf)!==strlen($pdf)||file_put_contents($b,json_encode($proof,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('MP_LABEL_VERIFIER_UNAVAILABLE');
            $p=new Process([$python,base_path('ops/label-generator/verify-moreplus-pdf.py'),$a,$b],null,null,null,180);
            $p->run();
            $count=($proof['kind']??null)==='moreplus_carton'?count($proof['boxes']):1;
            if(!$p->isSuccessful()||trim($p->getOutput())!=='MOREPLUS_PDF_VERIFIED '.$count)throw new RuntimeException('MP_LABEL_BARCODE_VERIFICATION_FAILED');
        }finally{if($a)@unlink($a);if($b)@unlink($b);}
    }
}
