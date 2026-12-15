<?php
namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/** Approved original, read-only management evidence. Order references classify fees,
 * never create orders or imply historical shipment quantities. */
final class DomesticBillClassification
{
    public function __construct(private readonly BillingManagerArchive $archive,private readonly BillingManagerFeePreview $preview){}
    private function keys(?string $v):array
    {
        $v=strtoupper(trim((string)$v));if($v==='')return [];
        $out=['exact:'.$v];
        if(preg_match('/^007-\d{4}-((?:C|KOL|K)\d+)(?:-007)?([A-Z](?:-\d+)?|-\d+)?$/D',$v,$m)||preg_match('/^((?:C|KOL|K)\d+)(?:-007)?([A-Z](?:-\d+)?|-\d+)?$/D',$v,$m))$out[]='canonical:'.$m[1].($m[2]??'');
        return $out;
    }
    private function sourceType(string $reference):?string
    {
        $v=strtoupper(trim($reference));
        if(preg_match('/^(?:007-\d{4}-)?C\d+(?:-007)?(?:[A-Z](?:-\d+)?|-\d+)?$/D',$v))return 'customer';
        if(preg_match('/^(?:007-\d{4}-)?(?:KOL|K)\d+(?:-007)?(?:[A-Z](?:-\d+)?|-\d+)?$/D',$v))return 'kol';
        return null;
    }
    private function root(int $id,array $orders):?object
    {
        $seen=[];while(isset($orders[$id])){$o=$orders[$id];if(isset($seen[$id])||$o->deleted_at!==null)return null;$seen[$id]=1;if(!$o->fulfillment_parent_id)return $o;$id=(int)$o->fulfillment_parent_id;}return null;
    }
    public function year(Warehouse $w,int $year):array
    {
        if($w->code!=='FACTORY')throw new \InvalidArgumentException('Domestic warehouse only');
        $orders=DB::table('orders')->get(['id','erp_order_id','internal_order_number','external_order_number','order_kind','fulfillment_parent_id','deleted_at'])->keyBy('id')->all();
        $refs=[];foreach($orders as $o)foreach([$o->erp_order_id,$o->internal_order_number,$o->external_order_number] as $v)foreach($this->keys($v) as $k)$refs[$k][$o->id]=true;
        foreach(DB::table('order_external_references')->where('provider','historical_logistics')->get(['order_id','reference']) as $o)foreach($this->keys($o->reference) as $k)$refs[$k][$o->order_id]=true;
        $tracks=[];foreach(DB::table('shipments')->get(['order_id','warehouse_id','tracking_number']) as $s){$t=strtoupper(trim((string)$s->tracking_number));if($t!=='')$tracks[$t][]=$s;}
        $out=[];$seenCharges=[];
        for($i=1;$i<=12;$i++){
            $month=sprintf('%04d-%02d',$year,$i);$v=$this->archive->current($w->id,$month);if(!$v||!$v->approved_at)continue;
            $p=$this->preview->read($w,$v,$month);
            if($p['status']!=='parsed')continue;
            $r=$this->classify($p,$refs,$orders,$tracks,$w->id);
            $out[$month]=$r+['version_id'=>(int)$v->id,'sha256'=>$v->sha256];
            foreach($r['charge_keys'] as $k)$seenCharges[$k][]=$month;
            unset($out[$month]['charge_keys']);
        }
        foreach($seenCharges as $months)if(count($months)>1)foreach(array_unique($months) as $m){$out[$m]['complete']=false;$out[$m]['issues']['REPEATED_CHARGE_IDENTITY']=($out[$m]['issues']['REPEATED_CHARGE_IDENTITY']??0)+1;}
        return $out;
    }
    public function classify(array $p,array $refs,array $orders,array $tracks,int $warehouseId):array
    {
        $r=['total_fen'=>0,'customer_fen'=>0,'kol_fen'=>0,'unassigned_fen'=>0,'independent_fen'=>0,'fourpx_fen'=>0,'fourpx_unassigned_fen'=>0,'row_count'=>0,'matched_rows'=>0,'source_coded_rows'=>0,'source_customer_fen'=>0,'source_kol_fen'=>0,'unassigned_rows'=>0,'reasons'=>[],'issues'=>array_count_values(array_column($p['issues']??[],'code')),'warnings'=>array_count_values(array_column($p['warnings']??[],'code')),'charge_keys'=>[],'independent'=>['sea'=>0,'air'=>0,'other'=>0]];
        foreach($p['rows'] as $x){
            $amount=$x['amount_fen'];$r['total_fen']+=$amount;$r['row_count']++;
            if($x['kind']!=='fulfillment'){$r['independent_fen']+=$amount;$r['independent'][$x['kind']]=($r['independent'][$x['kind']]??0)+$amount;continue;}
            $ids=[];foreach($this->keys($x['order']) as $key)$ids+=$refs[$key]??[];
            $roots=[];foreach(array_keys($ids) as $id){$root=$this->root((int)$id,$orders);if($root)$roots[$root->id]=$root;else $roots[-1]=null;}
            $trackRoots=[];$conflict=false;foreach($x['tracking'] as $t){$hits=$tracks[strtoupper($t)]??[];if(count($hits)>1){$conflict=true;continue;}foreach($hits as $s){$root=$this->root((int)$s->order_id,$orders);if(!$root||(int)$s->warehouse_id!==$warehouseId)$conflict=true;else $trackRoots[$root->id]=$root;}}
            if($trackRoots&&$roots&&array_diff_key($roots,$trackRoots))$conflict=true;
            if($trackRoots&&$x['order']!==''&&!$roots)$conflict=true;
            $rootSet=$trackRoots?:$roots;
            $owner=!$conflict&&count($rootSet)===1?reset($rootSet):null;
            $type=match($owner?->order_kind){'customer'=>'customer','kol_fulfillment'=>'kol',default=>null};
            if($type&&$this->sourceType($x['order'])!==null&&$this->sourceType($x['order'])!==$type){$type=null;$conflict=true;}
            if(!$type&&!$conflict&&!$roots&&!$trackRoots&&($coded=$this->sourceType($x['order']))!==null){
                $type=$coded;$r['source_'.$type.'_fen']+=$amount;$r['source_coded_rows']++;$r[$type.'_fen']+=$amount;
            }elseif($type){$r[$type.'_fen']+=$amount;$r['matched_rows']++;}
            else{$r['unassigned_fen']+=$amount;$r['unassigned_rows']++;$reason=$conflict?'identity_conflict':(count($rootSet)>1?'ambiguous_order':'owner_missing');$r['reasons'][$reason]=($r['reasons'][$reason]??0)+1;}
            if($x['channel']==='4PX'){$r['fourpx_fen']+=$amount;if(!$type)$r['fourpx_unassigned_fen']+=$amount;}
            if($x['tracking']&&$x['date'])$r['charge_keys'][]=hash('sha256',json_encode([$x['tracking'],$x['date'],$x['fee_type'],$x['original_amount']],JSON_THROW_ON_ERROR));
        }
        $r['duplicate_excluded_fen']=array_sum(array_map(fn($w)=>$w['code']==='EXACT_DUPLICATE_SHEET'?($w['amount_fen']??0):0,$p['warnings']??[]));
        $r['complete']=$r['issues']===[]&&$r['unassigned_rows']===0&&!isset($r['warnings']['MISSING_IDENTITY'])&&!isset($r['warnings']['INVALID_DATE'])&&count($r['charge_keys'])===count(array_unique($r['charge_keys']));
        if($r['total_fen']!==$r['customer_fen']+$r['kol_fen']+$r['unassigned_fen']+$r['independent_fen'])throw new \RuntimeException('Domestic classification does not conserve amounts');
        return $r;
    }
}
