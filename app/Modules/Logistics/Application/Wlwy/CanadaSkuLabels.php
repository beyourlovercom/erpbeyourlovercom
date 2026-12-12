<?php
namespace App\Modules\Logistics\Application\Wlwy;

use RuntimeException;

/** One printable warehouse template per distinct confirmed SKU. Quantity in manifest is print count. */
final class CanadaSkuLabels
{
    public function __construct(private readonly CanadaPdfVerifier $verifier){}
    public static function items(array $proof):array
    {
        $items=[];$barcodes=[];
        foreach($proof['boxes']??[] as $box)foreach($box['lines']??[] as $r){
            $sku=$r['sku']??'';$id=CanadaLabelCompatibility::barcode($r);
            if(!is_string($sku)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$sku)||in_array($sku,['.','..'],true)||str_ends_with($sku,'.')||preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i',$sku)||!is_string($id)||!preg_match('/^[0-9]{6,20}$/D',$id)||(int)($r['qty']??0)<1)
                throw new RuntimeException('CA_SKU_LABEL_IDENTITY_INVALID');
            $key=strtoupper($sku);
            if(isset($items[$key])&&($items[$key]['sku']!==$sku||$items[$key]['sku_id']!==$id)||isset($barcodes[$id])&&$barcodes[$id]!==$key)throw new RuntimeException('CA_SKU_LABEL_IDENTITY_CONFLICT');
            $barcodes[$id]=$key;
            $items[$key]??=['sku'=>$sku,'sku_id'=>$id,'quantity'=>0];
            $items[$key]['quantity']+=(int)$r['qty'];
        }
        if(!$items||count($items)>500)throw new RuntimeException('CA_SKU_LABEL_ITEMS_INVALID');
        ksort($items);
        return array_values($items);
    }
    public function render(array $r,float $shift=0,float $available=69.5):string
    {
        $txt=static function($x,$y,$value,$size=3.1){
            $v=str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$value);
            return "BT /F1 $size Tf 1 0 0 1 $x $y Tm ($v) Tj ET\n";
        };
        // Same 70x40 pt as real warehouse examples; barcode is the provider SKU ID, not ERP SKU.
        $s=CanadaCartonPdf::barcode($r['sku_id'],2,18,70,40,$available,.50,$shift);
        $s.=$txt(max(2,35-strlen($r['sku_id'])*1.1),15,$r['sku_id'],3.8);
        $s.=$txt(5,9,$r['sku'],min(3.2,110/max(1,strlen($r['sku']))));
        $s.=$txt(44,3,'Made in China',2.8);
        $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>'<< /Type /Pages /Count 1 /Kids [3 0 R] >>',3=>'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 70 40] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',5=>'<< /Length '.strlen($s)." >>\nstream\n".$s."endstream"];
        $pdf="%PDF-1.4\n";$offsets=[];
        foreach($objects as $k=>$o){$offsets[]=strlen($pdf);$pdf.="$k 0 obj\n$o\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";
        foreach($offsets as $o)$pdf.=sprintf("%010d 00000 n \n",$o);
        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
    public function artifacts(array $proof):array
    {
        if(app()->environment('production')&&!config('wlwy.ca_sku_label_approved'))throw new RuntimeException('CA_SKU_LABEL_APPROVAL_REQUIRED');
        $out=[];
        foreach(self::items($proof) as $r){
            // Keep the 70x40 pt page and same code; minor module geometry alternatives
            // are allowed only after independent decoding at every print resolution.
            $verified=false;
            foreach([[0,69.5],[0,69],[0.2,68],[0.3,70]] as [$shift,$width]){
                $pdf=$this->render($r,$shift,$width);
                try{$this->verifier->verify($pdf,['kind'=>'sku','sku_id'=>$r['sku_id']]);$verified=true;break;}
                catch(RuntimeException $e){if($e->getMessage()!=='CA_LABEL_BARCODE_VERIFICATION_FAILED')throw $e;}
            }
            if(!$verified)throw new RuntimeException('CA_LABEL_BARCODE_VERIFICATION_FAILED');
            $out[]=$r+['pdf'=>$pdf,'sha256'=>hash('sha256',$pdf)];
        }
        return $out;
    }
}
