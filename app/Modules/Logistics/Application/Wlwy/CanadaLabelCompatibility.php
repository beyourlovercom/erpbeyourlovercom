<?php
namespace App\Modules\Logistics\Application\Wlwy;

use RuntimeException;

/** Candidate template rules. Do not equate visual similarity with warehouse acceptance. */
final class CanadaLabelCompatibility
{
    /** Identical full contents, independent of API row order. Grouping is a test hypothesis. */
    public static function groups(array $boxes):array
    {
        $sorted=$boxes;usort($sorted,fn($a,$b)=>$a['box_no']<=>$b['box_no']);
        $groups=[];$seen=[];
        foreach($sorted as $box){
            $no=(int)$box['box_no'];if($no<1||isset($seen[$no])||empty($box['lines']))throw new RuntimeException('CA_LABEL_BOX_GROUP_INVALID');
            $seen[$no]=true;
            $lines=array_map(fn($r)=>[(string)$r['sku'],(string)$r['sku_id'],(string)($r['product_code']??''),(string)($r['batch_no']??''),(int)$r['qty']],$box['lines']);
            sort($lines,SORT_REGULAR);
            $key=hash('sha256',json_encode($lines,JSON_THROW_ON_ERROR));$groups[$key][]=$no;
        }
        $out=[];
        foreach($groups as $numbers)foreach($numbers as $i=>$no)$out[$no]=['index'=>$i+1,'total'=>count($numbers),'rule'=>'identical_contents_unconfirmed'];
        ksort($out,SORT_NUMERIC);return $out;
    }

    /** Conservative policy until a warehouse sample establishes semantics for differing values. */
    public static function barcode(array $row):string
    {
        $id=$row['sku_id']??null;$code=$row['product_code']??null;
        if(!is_string($id)||!is_string($code)||!preg_match('/^[0-9]{6,20}$/D',$id)||$id!==$code)
            throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED');
        return $code;
    }

    /** Never map an old warehouse alias to a different ERP SKU. */
    public static function exactBarcodes(array $proof):array
    {
        $out=[];$owners=[];
        foreach($proof['boxes']??[] as $box)foreach($box['lines']??[] as $r){
            $sku=$r['sku']??null;$code=self::barcode($r);
            if(!is_string($sku)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$sku)||isset($out[$sku])&&$out[$sku]!==$code||isset($owners[$code])&&$owners[$code]!==$sku)
                throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_CONFLICT');
            $out[$sku]=$code;$owners[$code]=$sku;
        }
        if(!$out)throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED');
        return $out;
    }
    /** Bind codes to the canonical ERP SKU in each exact physical carton, not just totals. */
    public static function exactSnapshotBarcodes(array $proof,array $snapshot):array
    {
        $byProduct=[];$expected=[];
        foreach($snapshot['lines']??[] as $r){
            $sku=$r['sku']??null;$id=$r['product_id']??null;
            if(!$id||!is_string($sku)||isset($byProduct[$id]))throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_CONFLICT');
            $byProduct[$id]=$sku;
        }
        foreach($snapshot['cartons']??[] as $box)foreach($box['lines']??[] as $r){
            $sku=$byProduct[$r['product_id']]??null;
            $key=$box['carton_no'].'|'.$sku;
            if(!$sku||isset($expected[$key]))throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_CONFLICT');
            $expected[$key]=(int)$r['qty'];
        }
        $actual=[];
        foreach($proof['boxes']??[] as $box)foreach($box['lines']??[] as $r){
            $key=$box['box_no'].'|'.$r['sku'];
            if(isset($actual[$key]))throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_CONFLICT');
            $actual[$key]=(int)$r['qty'];
        }
        ksort($actual);ksort($expected);
        if(!$expected||$actual!==$expected)throw new RuntimeException('CA_LABEL_WAREHOUSE_BARCODE_CONFLICT');
        return self::exactBarcodes($proof);
    }

}
