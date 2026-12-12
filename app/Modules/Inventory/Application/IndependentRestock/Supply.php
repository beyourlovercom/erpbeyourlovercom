<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\Restock\TrackingImport;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Supply
{
    public function __construct(private readonly TrackingImport $tracking, private readonly AuditRecorder $audit) {}

    public static function quantities(array $payload): array
    {
        $out=[];
        foreach ($payload['lines'] ?? [] as $line) if ($line['actual_qty']>0) $out[(int)$line['product_id']]=(int)$line['actual_qty'];
        ksort($out);
        return $out;
    }

    public static function batchQuantities(array $batch): ?array
    {
        $out=[];
        foreach ($batch['items'] ?? [] as $item) {
            $qty=(int)$item['qty'];
            if ($qty===0) continue;
            $match=$item['skuMatch']??[];
            $id=(int)($match['productId']??0);
            if ($qty<0 || $id<1 || !in_array($match['status']??null,['matched','manual'],true)) return null;
            $out[$id]=($out[$id]??0)+$qty;
        }
        ksort($out);
        return $out && array_sum($out)===(int)$batch['qty'] ? $out : null;
    }

    private static function matchesWarehouse(array $batch, object $warehouse): bool
    {
        $code=strtoupper((string)$warehouse->code);
        if (!empty($batch['inboundLink'])) return $batch['inboundLink']['warehouse']===$code;
        $raw=trim(preg_split('/\R/u',(string)$batch['warehouse'])[0]??'');
        // Existing Canadian transport sheet uses these exact destination labels.
        if (in_array($raw,['速达加拿大海外仓','加拿大仓'],true)) return $code==='CA';
        $options=$batch['inboundWarehouseOptions']??[];
        if ($options) return $options===[$code];
        return in_array(strtoupper(trim((string)$batch['warehouse'])),[$code,strtoupper(trim((string)$warehouse->name))],true);
    }

    /** Match only a unique, complete V2 remainder (possibly a set of split shipments), or a separately supplied ERP reference.
     * Other unlinked batches and compatible split-order candidates prevent guessing.
     */
    public function autoLinkImported(array $batchIds, Authenticatable $actor): array
    {
        $links=DB::table('independent_restock_scm_links')->get();
        $linked=$links->keyBy('batch_id');
        $warehouses=DB::table('warehouses')->get()->keyBy('id');
        $orders=[];
        $rows=DB::table('independent_restock_orders as o')
            ->join('independent_restock_versions as v','v.order_id','=','o.id')
            ->join('independent_restock_versions as first','first.order_id','=','o.id')
            ->where('o.status','final')->where('v.version',2)->where('first.version',1)
            ->get(['o.id','o.reference','o.warehouse_id','v.payload','first.payload as first_payload','first.created_at as arranged_at']);
        foreach($rows as $row){
            $payload=json_decode($row->payload,true,512,JSON_THROW_ON_ERROR);
            $first=json_decode($row->first_payload,true,512,JSON_THROW_ON_ERROR);
            $qty=self::quantities($payload);
            $orders[$row->id]=['row'=>$row,'qty'=>$qty,'remaining'=>$qty,
                'earliest'=>$first['document_date']??substr((string)$row->arranged_at,0,10),
                'boxes'=>count($payload['cartons']??[])];
        }
        foreach($links as $link)if(isset($orders[$link->order_id]))
            foreach(json_decode($link->quantities,true,512,JSON_THROW_ON_ERROR) as $p=>$n)
                $orders[$link->order_id]['remaining'][$p]=max(0,($orders[$link->order_id]['remaining'][$p]??0)-$n);
        $candidates=[];$claims=[];$batches=[];$explicit=[];$quantities=[];
        foreach($this->tracking->records() as $batch){
            $bid=$batch['id'];
            if(isset($linked[$bid])||!empty($batch['historicallyCompleted']))continue;
            $qty=self::batchQuantities($batch);
            if(!$qty)continue;
            preg_match_all('/^\s*(?:ERP\s*)?备货单号\s*[:：]\s*([^\r\n]+?)\s*$/mu',(string)($batch['remark']??''),$matches);
            $refs=array_values(array_unique(array_map('trim',$matches[1])));
            $batches[$bid]=$batch;$quantities[$bid]=$qty;$explicit[$bid]=count($refs)>0;
            if(count($refs)>1)continue;
            foreach($orders as $oid=>$order){
                $warehouse=$warehouses->get($order['row']->warehouse_id);
                if(!$warehouse||!self::matchesWarehouse($batch,$warehouse)||$batch['ship']<$order['earliest'])continue;
                if($refs && $refs[0]!==$order['row']->reference)continue;
                $fits=true;
                foreach($qty as $p=>$n)if($n>($order['remaining'][$p]??0)){$fits=false;break;}
                if(!$fits)continue;
                $candidates[$bid][]=$oid;$claims[$oid][]=$bid;
            }
        }
        $result=['auto_linked'=>0,'already_linked'=>0,'pending_link'=>0];
        // Check all explicit parts together before linking any of them.
        $explicitFits=[];
        foreach($claims as $oid=>$bids){
            $sum=[];
            foreach($bids as $bid)if($explicit[$bid]&&count($candidates[$bid])===1)
                foreach($quantities[$bid] as $p=>$n)$sum[$p]=($sum[$p]??0)+$n;
            $explicitFits[$oid]=true;
            foreach($sum as $p=>$n)if($n>($orders[$oid]['remaining'][$p]??0))$explicitFits[$oid]=false;
        }
        // A set of split shipments may also match automatically, but only when
        // every shipment is in this upload, has exactly one possible order, and
        // their combined canonical SKU counts exhaust the same V2 remainder.
        $imported=array_fill_keys($batchIds,true);
        $safeGroups=[];
        foreach($claims as $oid=>$bids){
            $sum=[];$boxes=0;$safe=true;
            foreach($bids as $bid){
                if(!isset($imported[$bid])||$explicit[$bid]||count($candidates[$bid])!==1){$safe=false;break;}
                foreach($quantities[$bid] as $p=>$n)$sum[$p]=($sum[$p]??0)+$n;
                $boxes+=(int)$batches[$bid]['boxes'];
            }
            ksort($sum);
            $remaining=array_filter($orders[$oid]['remaining'],fn($n)=>$n>0);
            if($safe && $sum===$remaining && ($remaining!==$orders[$oid]['qty']||$orders[$oid]['boxes']===0||$boxes===$orders[$oid]['boxes']))
                $safeGroups[$oid]=true;
        }
        foreach($batchIds as $bid){
            if(isset($linked[$bid])){$result['already_linked']++;continue;}
            $matches=$candidates[$bid]??[];
            if(count($matches)!==1){$result['pending_link']++;continue;}
            $oid=$matches[0];
            $safe=$explicit[$bid] ? $explicitFits[$oid] : isset($safeGroups[$oid]);
            if(!$safe){$result['pending_link']++;continue;}
            try{
                $this->bind((int)$oid,$bid,$actor,'import_auto');
                $result['auto_linked']++;
            }catch(ValidationException $e){$result['pending_link']++;}
            catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){
                if(!in_array($e->getStatusCode(),[404,409],true))throw $e;
                $result['pending_link']++;
            }
        }
        return $result;
    }

    public function bind(int $id,string $batchId,Authenticatable $actor,string $source='manual'): void
    {
        DB::transaction(function () use ($id,$batchId,$actor,$source) {
            $order=DB::table('independent_restock_orders')->where('id',$id)->lockForUpdate()->first();
            abort_unless($order,404);
            abort_unless($order->status==='final',409,'须先确认 V2 实际出货版。');
            abort_unless(DB::table('scm_tracking_batches')->where('id',$batchId)->lockForUpdate()->first(),404);
            $existing=DB::table('independent_restock_scm_links')->where('batch_id',$batchId)->first();
            if ($existing) { abort_unless((int)$existing->order_id===$id,409,'该运输批次已关联其他备货单。'); return; }
            $snapshot=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
            abort_unless($snapshot,409);
            $remaining=self::quantities(json_decode($snapshot->payload,true,512,JSON_THROW_ON_ERROR));
            $warehouse=DB::table('warehouses')->where('id',$order->warehouse_id)->first();
            $batch=collect($this->tracking->records())->firstWhere('id',$batchId);
            $qty=$batch ? self::batchQuantities($batch) : null;
            if (!$batch || !$qty || !$warehouse || !self::matchesWarehouse($batch,$warehouse)) throw ValidationException::withMessages(['batch_id'=>'仓库或逐 SKU 匹配不明确，请先在现有 SCM 核对。']);
            foreach (DB::table('independent_restock_scm_links')->where('order_id',$id)->get() as $link)
                foreach (json_decode($link->quantities,true,512,JSON_THROW_ON_ERROR) as $p=>$n) $remaining[$p]=($remaining[$p]??0)-$n;
            foreach ($qty as $p=>$n) if ($n>($remaining[$p]??0)) throw ValidationException::withMessages(['batch_id'=>'批次 SKU 或数量超出 V2 尚未关联数量。']);
            DB::table('independent_restock_scm_links')->insert(['batch_id'=>$batchId,'order_id'=>$id,'quantities'=>json_encode($qty,JSON_THROW_ON_ERROR),'actor_id'=>$actor->getAuthIdentifier(),'created_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'inventory.independent_restock.bind_scm','independent_restock_order',$id,null,['batch_id'=>$batchId,'quantities'=>$qty,'source'=>$source]);
        });
    }

    public function cancel(int $id,int $revision,Authenticatable $actor): void
    {
        DB::transaction(function() use ($id,$revision,$actor) {
            $order=DB::table('independent_restock_orders')->where('id',$id)->lockForUpdate()->first();
            abort_unless($order,404);
            abort_unless((int)$order->current_revision===$revision && in_array($order->status,['draft','arranged','final'],true),409);
            app(Shortfalls::class)->lock((int)$order->warehouse_id);
            abort_if(DB::table('ca_restock_inbounds')->where('order_id',$id)->exists(),409,'已关联或提交海外仓入库请求，必须先完成仓库侧处理。');
            abort_if(DB::table('de_restock_write_claims')->where('order_id',$id)->where('kind','inbound')->exists(),409,'德国仓入库提交记录须先核对，不可直接取消。');
            abort_if(DB::table('de_restock_inbounds')->where('order_id',$id)->exists(),409,'已关联德国仓入库，必须先完成仓库侧处理。');
            abort_if(DB::table('moreplus_restock_inbounds')->where('order_id',$id)->exists(),409,'已关联 MorePlus 海外仓入库，必须先完成仓库侧处理。');
            abort_if(DB::table('moreplus_restock_write_claims')->where('order_id',$id)->where('kind','inbound')->exists(),409,'MorePlus 入库提交记录须先核对，不可直接取消。');
            abort_if(DB::table('independent_restock_scm_links')->where('order_id',$id)->exists(),409,'已关联运输批次，不可直接取消。');
            DB::table('independent_restock_orders')->where('id',$id)->update(['status'=>'cancelled','current_revision'=>$revision+1,'updated_by'=>$actor->getAuthIdentifier(),'updated_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'inventory.independent_restock.cancel','independent_restock_order',$id,['status'=>$order->status],['status'=>'cancelled']);
        });
    }

    /** A provider's received count is not a putaway count. Never guess a partial putaway. */
    public static function outstanding(array $qty,array $batch): array
    {
        $uncertain=array_fill_keys(array_keys($qty),0);
        $known=$qty;
        $proofs=array_values(array_filter($batch['warehouseEvidence']??[],fn($e)=>($e['kind']??null)==='provider_match'));
        $link=$batch['inboundLink']??null;
        $proof=count($proofs)===1 && $link && $proofs[0]['reference']===$link['reference'] ? $proofs[0] : null;
        if ($proof && ($proof['putaway']??null)===array_sum($qty) && ($proof['received']??null)===array_sum($qty) && ($proof['damaged']??null)===0) return [array_fill_keys(array_keys($qty),0),$uncertain];
        if ($proof) {
            $bySku=[];
            foreach ($batch['items'] as $item) if (($item['qty']??0)>0) $bySku[strtoupper(trim($item['skuMatch']['sku']??''))]=(int)$item['skuMatch']['productId'];
            $seen=[];
            foreach ($proof['items']??[] as $i) {
                $sku=strtoupper(trim($i['canonicalSku']??$i['sku']??''));
                $id=$bySku[$sku]??null;
                if (!$id || isset($seen[$id]) || !isset($qty[$id]) || (int)$i['expected']!==$qty[$id] || !isset($i['received'],$i['damaged']) || $i['received']<0 || $i['received']>$qty[$id] || $i['damaged']<0 || $i['damaged']>$i['received']) continue;
                $seen[$id]=true;
                $known[$id]=($proof['putaway']??null)===0 ? $qty[$id]-(int)$i['damaged'] : $qty[$id]-(int)$i['received'];
                $uncertain[$id]=($proof['putaway']??null)===0 ? 0 : (int)$i['received']-(int)$i['damaged'];
            }
            foreach ($qty as $id=>$n) if (!isset($seen[$id])) { $known[$id]=0; $uncertain[$id]=$n; }
        } elseif (!empty($batch['warehouseEvidence']) || !empty($batch['arrived']) || isset($batch['manualEvents']['delivered']) || isset($batch['manualEvents']['closed']) || !empty($batch['historicallyCompleted'])) {
            $known=array_fill_keys(array_keys($qty),0); $uncertain=$qty;
        }
        return [$known,$uncertain];
    }

    public function forWarehouse(object $warehouse, bool $includeForecastBatches = false): array
    {
        $out=[]; $records=collect($this->tracking->records())->keyBy('id');
        $links=DB::table('independent_restock_scm_links')->get()->groupBy('order_id');
        $linkedIds=$links->flatten(1)->pluck('batch_id')->all();
        $orders=DB::table('independent_restock_orders as o')->join('independent_restock_versions as v','v.order_id','=','o.id')
            ->where('o.warehouse_id',$warehouse->id)->where(function($q){$q->where(fn($q)=>$q->where('o.status','arranged')->where('v.version',1))->orWhere(fn($q)=>$q->where('o.status','final')->where('v.version',2));})
            ->get(['o.id','o.reference','o.status','v.payload']);
        $add=function($id,$field,$n)use(&$out){$out[$id][$field]=($out[$id][$field]??0)+max(0,$n);};
        $addBatch=function($p,$order,$id,$kind,$known,$uncertain,$completed=false,$completedQty=0)use(&$out,$includeForecastBatches){
            if(!$includeForecastBatches)return;
            $out[$p]['forecast_batches'][$id]=[
                'id'=>$id,'order_id'=>(int)$order->id,'reference'=>$order->reference,'kind'=>$kind,
                'quantity'=>max(0,$known)+max(0,$uncertain),'confirmed_quantity'=>max(0,$known),
                'uncertain_quantity'=>max(0,$uncertain),'verified_completed'=>$completed,'completed_quantity'=>$completed?max(0,$completedQty):0,
            ];
        };
        foreach ($orders as $order) {
            $remaining=self::quantities(json_decode($order->payload,true,512,JSON_THROW_ON_ERROR));
            foreach ($links->get($order->id,[]) as $link) {
                $qty=json_decode($link->quantities,true,512,JSON_THROW_ON_ERROR);
                foreach ($qty as $p=>$n) $remaining[$p]=max(0,($remaining[$p]??0)-$n);
                $batch=$records->get($link->batch_id);
                if (!$batch || !self::matchesWarehouse($batch,$warehouse) || self::batchQuantities($batch)!==$qty) {
                    foreach($qty as $p=>$n){$add($p,'uncertain',$n);$addBatch($p,$order,'scm:'.$link->batch_id,'transit',0,$n);}
                    continue;
                }
                [$known,$unknown]=self::outstanding($qty,$batch);
                foreach($known as $p=>$n)$add($p,'transit',$n);
                foreach($unknown as $p=>$n)$add($p,'uncertain',$n);
                $proofs=array_values(array_filter($batch['warehouseEvidence']??[],fn($e)=>($e['kind']??null)==='provider_match'));
                $proof=count($proofs)===1?$proofs[0]:null;
                $complete=$proof && !empty($batch['inboundLink']) && $proof['reference']===$batch['inboundLink']['reference'] && ($proof['putaway']??null)===array_sum($qty) && ($proof['received']??null)===array_sum($qty) && ($proof['damaged']??null)===0;
                foreach($qty as $p=>$n)$addBatch($p,$order,'scm:'.$link->batch_id,'transit',$known[$p]??0,$unknown[$p]??0,(bool)$complete,$n);
            }
            foreach($remaining as $p=>$n){$add($p,'preparing',$n);if($n>0)$addBatch($p,$order,'order:'.$order->id,'preparing',$n,0);}
        }
        // Unlinked historical SCM quantities are advisory only: their overlap with
        // previously activated inventory or independent orders is not established.
        foreach($records as $batch) {
            if(in_array($batch['id'],$linkedIds,true)||!self::matchesWarehouse($batch,$warehouse)||!empty($batch['historicallyCompleted'])||isset($batch['manualEvents']['closed']))continue;
            $qty=self::batchQuantities($batch);
            if(!$qty)continue;
            [$known,$unknown]=self::outstanding($qty,$batch);
            foreach($qty as $p=>$n)$add($p,'unlinked',($known[$p]??0)+($unknown[$p]??0));
        }
        return $out;
    }

    public function detail(int $id): array
    {
        $order=DB::table('independent_restock_orders')->where('id',$id)->first();
        abort_unless($order,404);
        $warehouse=DB::table('warehouses')->where('id',$order->warehouse_id)->first();
        $links=DB::table('independent_restock_scm_links')->get()->keyBy('batch_id');
        $bound=[];$candidates=[];
        $remaining=[];
        if($order->status==='final'){
            $snapshot=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->value('payload');
            if($snapshot)$remaining=self::quantities(json_decode($snapshot,true,512,JSON_THROW_ON_ERROR));
            foreach($links as $link)if((int)$link->order_id===$id)foreach(json_decode($link->quantities,true,512,JSON_THROW_ON_ERROR) as $p=>$n)$remaining[$p]=($remaining[$p]??0)-$n;
        }
        foreach($this->tracking->records() as $batch) {
            $link=$links->get($batch['id']);
            $info=['id'=>$batch['id'],'tracking'=>$batch['tracking'],'warehouse'=>$batch['warehouse'],'ship'=>$batch['ship'],'qty'=>$batch['qty'],'arrived'=>$batch['arrived']??null,'closed'=>isset($batch['manualEvents']['closed'])];
            if($link && (int)$link->order_id===$id)$bound[]=$info;
            elseif(!$link && $order->status==='final' && self::matchesWarehouse($batch,$warehouse) && ($qty=self::batchQuantities($batch))){
                $fits=true;foreach($qty as $p=>$n)if($n>($remaining[$p]??0))$fits=false;
                if($fits)$candidates[]=$info;
            }
        }
        return ['bound'=>$bound,'candidates'=>$candidates];
    }
}
