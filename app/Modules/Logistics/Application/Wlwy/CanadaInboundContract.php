<?php
namespace App\Modules\Logistics\Application\Wlwy;

use RuntimeException;

/** Frozen physical PL only. No guessed SKU, dimensions, transport or carton identity. */
final class CanadaInboundContract
{
    public static function payload(array $snapshot,string $reference,?string $transport=null):array
    {
        if(!preg_match('/^[A-Za-z0-9._-]{1,50}$/D',$reference))throw new RuntimeException('CA_INBOUND_REFERENCE_INVALID');
        $mode=match($snapshot['transport_mode']??null){'sea'=>'S','air'=>'A',default=>null};
        if($transport!==null && !in_array($transport,['S','A','E'],true))throw new RuntimeException('CA_INBOUND_TRANSPORT_REQUIRED');
        if($mode!==null && $transport!==null && $mode!==$transport)throw new RuntimeException('CA_INBOUND_TRANSPORT_CONFLICT');
        $mode=$mode??$transport;
        if(!$mode)throw new RuntimeException('CA_INBOUND_TRANSPORT_REQUIRED');
        $byProduct=[];$bySku=[];$expected=[];
        foreach($snapshot['lines']??[] as $line){
            $id=(int)($line['product_id']??0);$sku=$line['warehouse_sku']??null;
            if(!$id||($line['warehouse_sku_verified']??false)!==true||!is_string($sku)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$sku)||isset($byProduct[$id])||isset($bySku[strtoupper($sku)]))
                throw new RuntimeException('CA_INBOUND_SKU_UNVERIFIED');
            $byProduct[$id]=$sku;$bySku[strtoupper($sku)]=true;$expected[$id]=(int)($line['actual_qty']??0);
        }
        $items=[];$weight=0;$volume=0;$seen=[];$actual=[];
        $boxes=$snapshot['cartons']??[];
        if(!$boxes||count($boxes)>1000)throw new RuntimeException('CA_INBOUND_CARTONS_INVALID');
        foreach($boxes as $box){
            $no=(int)($box['carton_no']??0);
            if($no<1||isset($seen[$no])||empty($box['lines']))throw new RuntimeException('CA_INBOUND_CARTONS_INVALID');
            $seen[$no]=true;
            foreach(['weight_kg','length_cm','width_cm','height_cm'] as $k){
                $n=$box[$k]??null;
                if(!is_numeric($n)||!is_finite((float)$n)||(float)$n<=0||($k!=='weight_kg'&&(float)$n>=300))throw new RuntimeException('CA_INBOUND_DIMENSIONS_REVIEW_REQUIRED');
            }
            $weight+=(float)$box['weight_kg'];$volume+=(float)$box['length_cm']*(float)$box['width_cm']*(float)$box['height_cm']/1000000;
            $local=[];
            foreach($box['lines'] as $line){
                $id=(int)($line['product_id']??0);$q=filter_var($line['qty']??null,FILTER_VALIDATE_INT);
                if(!isset($byProduct[$id])||$q===false||$q<1||$q>99999||isset($local[$id]))throw new RuntimeException('CA_INBOUND_LINE_INVALID');
                $local[$id]=true;$actual[$id]=($actual[$id]??0)+$q;
                $items[]=['box_no'=>(string)$no,'sku_code'=>$byProduct[$id],'plan_qty'=>$q];
            }
        }
        ksort($actual);ksort($expected);
        if($actual!==$expected||count($items)>10000||round($volume,3)<=0||round($weight,3)<=0)throw new RuntimeException('CA_INBOUND_TOTAL_MISMATCH');
        return ['ref_no'=>$reference,'is_pickup'=>'N','from_warehouse_code'=>'CA02','to_warehouse_code'=>'CA02','transport_type'=>$mode,'total_volume'=>round($volume,3),'total_weight'=>round($weight,3),'print_box_no'=>'Y','print_box_type'=>'P','iconsignment_sku'=>$items];
    }

    /** Exact per-carton SKU quantities, ownership and distinct returned box IDs. */
    public static function verify(array $remote,array $body,string $customer):array
    {
        $ic=$remote['consignment_no']??null;
        $reference=$remote['ref_no']??null;
        if(!is_string($ic)||!preg_match('/^[A-Za-z0-9._-]{1,32}$/D',$ic)||!is_string($reference)||strcasecmp($reference,$body['ref_no'])!==0
            ||($remote['to_warehouse_code']??null)!=='CA02'||(string)($remote['customer_code']??'')!==$customer
            ||!in_array($remote['status']??null,['N','S','W','A','IH','C'],true))throw new RuntimeException('CA_INBOUND_IDENTITY_CONFLICT');
        $expected=[];$actual=[];$boxes=[];$ids=[];
        foreach($body['iconsignment_sku'] as $x)$expected[$x['box_no'].'|'.$x['sku_code']]=(int)$x['plan_qty'];
        foreach($remote['lstsku']??[] as $x){
            $n=(string)($x['box_no']??'');$sku=(string)($x['sku_code']??'');$pack=$x['box_barcode']??null;$id=$x['sku_id']??null;
            $q=filter_var($x['plan_qty']??null,FILTER_VALIDATE_INT);
            $key=$n.'|'.$sku;
            if(!isset($expected[$key])||isset($actual[$key])||$q===false||$q!==$expected[$key]||!is_string($pack)||!preg_match('/^[A-Za-z0-9._-]{1,45}$/D',$pack)
                ||!is_string($id)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$id))throw new RuntimeException('CA_INBOUND_CARTON_MISMATCH');
            if(isset($ids[$pack])&&$ids[$pack]!==$n)throw new RuntimeException('CA_INBOUND_DUPLICATE_BOX_BARCODE');
            if(isset($boxes[$n])&&$boxes[$n]['pack_id']!==$pack)throw new RuntimeException('CA_INBOUND_CARTON_MISMATCH');
            $ids[$pack]=$n;$actual[$key]=$q;
            $boxes[$n]??=['box_no'=>(int)$n,'pack_id'=>$pack,'lines'=>[]];
            $boxes[$n]['lines'][]=['sku'=>$sku,'sku_id'=>$id,'product_code'=>(string)($x['product_code']??''),'qty'=>$q,'batch_no'=>(string)($x['batch_no']??'')];
        }
        ksort($expected);ksort($actual);
        if(!$expected||$actual!==$expected)throw new RuntimeException('CA_INBOUND_CARTON_MISMATCH');
        ksort($boxes,SORT_NUMERIC);
        return ['consignment_no'=>$ic,'reference'=>$reference,'warehouse'=>'CA02','customer'=>$customer,'status'=>$remote['status'],'boxes'=>array_values($boxes)];
    }
}
