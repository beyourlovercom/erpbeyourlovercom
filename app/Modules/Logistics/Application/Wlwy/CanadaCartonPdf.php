<?php
namespace App\Modules\Logistics\Application\Wlwy;

use RuntimeException;

/** Dependency-free vector PDF; barcode patterns shared with the existing blue-label runtime. */
final class CanadaCartonPdf
{
    private const PATTERNS='212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112';
    private static function txt(float $x,float $y,string $text,int $size=10,?float $maxWidth=null):string
    {
        if(!preg_match('/^[\x20-\x7e]*$/D',$text))throw new RuntimeException('CA_LABEL_NON_ASCII');
        if($maxWidth!==null&&strlen($text)>0)$size=min($size,max(5,(int)floor($maxWidth/(strlen($text)*0.72))));
        $safe=str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$text);
        return "BT /F1 $size Tf 1 0 0 1 $x ".(350-$y)." Tm ($safe) Tj ET\n";
    }
    public static function barcode(string $text,float $y,float $height,float $pageWidth=350,float $pageHeight=350,float $available=310,float $minModule=0.7,float $shift=0):string
    {
        if(!preg_match('/^[A-Za-z0-9._-]{1,45}$/D',$text))throw new RuntimeException('CA_LABEL_BARCODE_INVALID');
        // Use Code C for numeric suffix; B for initial prefix or odd digit.
        $prefix=$text;$digits='';
        if(preg_match('/^(.*?)([0-9]{6,})$/D',$text,$m)){
            $prefix=$m[1];$digits=$m[2];
            if(strlen($digits)%2){$prefix.=$digits[0];$digits=substr($digits,1);}
        }
        $values=[$prefix===''&&$digits!==''?105:104];
        foreach(str_split($prefix) as $ch)$values[]=ord($ch)-32;
        if($digits!==''){if($prefix!=='')$values[]=99;foreach(str_split($digits,2) as $pair)$values[]=(int)$pair;}
        $checksum=$values[0];for($i=1;$i<count($values);$i++)$checksum+=$i*$values[$i];
        $values[]=$checksum%103;$values[]=106;
        $patterns=explode(' ',self::PATTERNS);$units=20;
        foreach($values as $v)$units+=array_sum(str_split($patterns[$v]));
        $module=min(1.42,$available/$units);
        if($module<$minModule)throw new RuntimeException('CA_LABEL_BARCODE_TOO_DENSE');
        $x=($pageWidth-$units*$module)/2+10*$module+$shift;$out='';
        foreach($values as $v){$black=true;foreach(str_split($patterns[$v]) as $digit){
            $w=(int)$digit*$module;
            if($black)$out.=sprintf("%.4F %.4F %.4F %.4F re f\n",$x,$pageHeight-$y-$height,$w,$height);
            $x+=$w;$black=!$black;
        }}
        return $out;
    }
    private static function line(float $y,float $width=1):string{return "$width w 18 ".(350-$y)." m 332 ".(350-$y)." l S\n";}
    public function render(array $proof,bool $test=false,bool $compatibilityPreview=false):string
    {
        $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>'];$kids=[];
        $boxes=$proof['boxes'];$n=count($boxes);
        if($compatibilityPreview&&!$test)throw new RuntimeException('CA_LABEL_COMPATIBILITY_PREVIEW_ONLY');
        $groups=$compatibilityPreview?CanadaLabelCompatibility::groups($boxes):[];
        if(!$n||$n>1000)throw new RuntimeException('CA_LABEL_BOX_COUNT_INVALID');
        foreach($boxes as $i=>$b){
            $page=4+2*$i;$stream=$page+1;$kids[]="$page 0 R";
            $lines=$b['lines'];$count=count($lines);
            if(!$count||$count>15)throw new RuntimeException('CA_LABEL_TOO_MANY_SKUS');
            if($compatibilityPreview){
                $g=$groups[$b['box_no']];
                $s=self::txt(19,22,'('.$proof['warehouse'].')',18).self::txt(134,22,'['.$g['index'].'/'.$g['total'].'] '.$b['box_no'].'/IC',16,120).self::txt(267,22,$proof['customer'],18,65).self::line(32,3);
                $s.=self::barcode($b['pack_id'],37,38).self::txt(43,94,'Pack ID: '.$b['pack_id'],12,280);
                $s.=self::txt(19,109,'IC#: '.$proof['consignment_no'].' ('.$n.')',9,150).self::txt(171,109,'SKUs: '.$count,9,65).self::txt(238,109,'REF#: '.$proof['reference'],9,95).self::line(120,3);
                $s.=self::txt(114,139,'SKU',14).self::txt(235,139,'Batch.',13).self::txt(302,139,'QTY',13);
                $s.="[1 3] 0 d ".self::line(146,.5)."[] 0 d ";
                $step=min(19,139/$count);
                foreach($lines as $j=>$r){$y=160+$j*$step;$size=min(10,max(5,(int)floor($step-2)));$s.=self::txt(19,$y,$r['sku'],$size,210).self::txt(235,$y,$r['batch_no'],min($size,9),63).self::txt(302,$y,(string)$r['qty'],$size,28);}
                $total=array_sum(array_column($lines,'qty'));
                // Only first carton A is shown in the supplied official screenshot.
                // All other letter assignments remain unknown; never invent them.
                $knownA=$proof['consignment_no']==='IC996322612080001'&&$b['box_no']===1&&$count===1&&$lines[0]['sku']==='SF036C'&&$total===6;
                if($count===1){
                    $s.=self::txt(76,231,$knownA?'A':'?',48).self::txt(237,229,(string)$total,35,86).self::txt(263,246,'Pcs',15);
                }else{
                    $s.=self::txt(217,318,'Total: '.$total.' Pcs',12,110);
                }
                $s.=self::txt(218,337,'Made in China',9,111);
                $s.=self::txt(18,346,'TEST ONLY - GROUP / LETTER RULES UNCONFIRMED',7,310);
            }else{
            $s=self::txt(19,22,'('.$proof['warehouse'].')',18).self::txt(145,22,$b['box_no'].'/IC',18).self::txt(267,22,$proof['customer'],18,65).self::line(32,3);
            $s.=self::barcode($b['pack_id'],37,38).self::txt(20,94,'Pack ID: '.$b['pack_id'],12,310);
            $s.=self::txt(19,109,'IC#: '.$proof['consignment_no'].' ('.$n.')',9).self::txt(207,109,'SKUs: '.$count,9).self::line(120,3);
            $s.=self::txt(19,134,'REF#: '.$proof['reference'],9,308).self::txt(19,150,'SKU',11).self::txt(235,150,'Batch',10).self::txt(302,150,'QTY',11);
            $step=min(26,174/$count);
            foreach($lines as $j=>$r){
                $y=154+$j*$step;$s.=self::line($y,.4).self::txt(19,$y+min(14,$step-2),$r['sku'],9,210).self::txt(235,$y+min(14,$step-2),$r['batch_no'],8,63).self::txt(302,$y+min(14,$step-2),(string)$r['qty'],9);
            }
            if($count===1&&(int)$lines[0]['qty']===1){
                $s.=self::barcode($lines[0]['sku_id'],204,35).self::txt(105,254,'SKU ID: '.$lines[0]['sku_id'],12);
            }
            $s.=self::txt(265,338,'Made in China',9);
            if($test)$s.=self::txt(90,348,'TEST - NOT FOR SHIPMENT',7);
            }
            $objects[$page]="<< /Type /Page /Parent 2 0 R /MediaBox [0 0 350 350] /Resources << /Font << /F1 3 0 R >> >> /Contents $stream 0 R >>";
            $objects[$stream]='<< /Length '.strlen($s)." >>\nstream\n".$s."endstream";
        }
        $objects[2]='<< /Type /Pages /Count '.$n.' /Kids ['.implode(' ',$kids).'] >>';ksort($objects);
        $pdf="%PDF-1.4\n";$offsets=[0];foreach($objects as $k=>$o){$offsets[$k]=strlen($pdf);$pdf.="$k 0 obj\n$o\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
        foreach(array_slice($offsets,1) as $o)$pdf.=sprintf("%010d 00000 n \n",$o);
        return $pdf."trailer\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
