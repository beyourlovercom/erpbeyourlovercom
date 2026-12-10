<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Warehouse-scoped demand, not inventory or a shipment. All mutations share the warehouse row lock. */
final class Shortfalls
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function rows(int $warehouse): array
    {
        $claims=DB::table('independent_restock_shortfall_allocations as a')
            ->join('independent_restock_orders as o','o.id','=','a.order_id')
            ->where('o.warehouse_id',$warehouse)->whereIn('o.status',['arranged','final'])
            ->groupBy('a.shortfall_id')
            ->selectRaw("a.shortfall_id, SUM(CASE WHEN o.status='arranged' THEN a.reserved_qty ELSE 0 END) AS reserved, SUM(CASE WHEN o.status='final' THEN a.fulfilled_qty ELSE 0 END) AS fulfilled")->get()->keyBy('shortfall_id');
        return DB::table('independent_restock_shortfalls as s')
            ->join('independent_restock_orders as o','o.id','=','s.source_order_id')
            ->join('products as p','p.id','=','s.product_id')
            ->where('s.warehouse_id',$warehouse)->orderBy('s.id')
            ->get(['s.*','o.reference','p.sku','p.name'])->map(function($s)use($claims){
                $claim=$claims->get($s->id);
                $remaining=max(0,(int)$s->quantity-(int)$s->cancelled_qty-(int)($claim->fulfilled??0));
                $reserved=(int)($claim->reserved??0);
                return ['id'=>(int)$s->id,'source_order_id'=>(int)$s->source_order_id,'reference'=>$s->reference,'product_id'=>(int)$s->product_id,'sku'=>$s->sku,'name'=>$s->name,'quantity'=>(int)$s->quantity,'fulfilled'=>(int)($claim->fulfilled??0),'cancelled'=>(int)$s->cancelled_qty,'remaining'=>$remaining,'reserved'=>$reserved,'available'=>max(0,$remaining-$reserved)];
            })->all();
    }

    public function totals(int $warehouse): array
    {
        $out=[];
        foreach($this->rows($warehouse) as $row){
            $id=$row['product_id'];
            foreach(['remaining','reserved','available'] as $key)$out[$id][$key]=($out[$id][$key]??0)+$row[$key];
        }
        return $out;
    }

    public function lock(int $warehouse): void
    {
        abort_unless(DB::table('warehouses')->where('id',$warehouse)->lockForUpdate()->first(['id']),404);
    }

    /** Replace only this arranged order's claims, oldest unmet source first. */
    public function reserve(int $warehouse,int $order,array $planned,array $requested=[]): void
    {
        $this->lock($warehouse);
        DB::table('independent_restock_shortfall_allocations')->where('order_id',$order)->delete();
        $rows=$this->rows($warehouse);
        $available=[];
        foreach($rows as $row)$available[$row['product_id']]=($available[$row['product_id']]??0)+$row['available'];
        foreach($requested as $id=>$qty)if(min((int)$qty,(int)($planned[$id]??0))>($available[$id]??0))
            throw ValidationException::withMessages(['carryover'=>'SKU #'.$id.' 的待补数量已被其他备货单占用或取消，请刷新待补需求并重新确认计划。']);
        foreach($rows as $row){
            $id=$row['product_id'];
            $qty=min((int)($planned[$id]??0),$row['available']);
            if($qty<=0 || $row['source_order_id']===$order)continue;
            DB::table('independent_restock_shortfall_allocations')->insert(['shortfall_id'=>$row['id'],'order_id'=>$order,'reserved_qty'=>$qty,'fulfilled_qty'=>0,'created_at'=>now(),'updated_at'=>now()]);
            $planned[$id]-=$qty;
        }
    }

    /** Only actual packed units fulfill claimed demand; remaining claimed units reopen, not duplicate. */
    public function reconcile(int $warehouse,int $order,array $planned,array $actual): array
    {
        $this->lock($warehouse);
        $claims=DB::table('independent_restock_shortfall_allocations as a')->join('independent_restock_shortfalls as s','s.id','=','a.shortfall_id')
            ->where('a.order_id',$order)->where('s.warehouse_id',$warehouse)->orderBy('s.id')->get(['a.id','a.reserved_qty','s.product_id']);
        $claimed=[];$used=[];$created=[];
        foreach($claims as $c){
            $p=(int)$c->product_id;
            $n=min((int)$c->reserved_qty,max(0,($actual[$p]??0)-($used[$p]??0)));
            $claimed[$p]=($claimed[$p]??0)+(int)$c->reserved_qty;
            $used[$p]=($used[$p]??0)+$n;
            DB::table('independent_restock_shortfall_allocations')->where('id',$c->id)->update(['fulfilled_qty'=>$n,'updated_at'=>now()]);
        }
        foreach($planned as $p=>$n){
            $new=max(0,$n-max($actual[$p]??0,$claimed[$p]??0));
            if(!$new)continue;
            DB::table('independent_restock_shortfalls')->insert(['source_order_id'=>$order,'warehouse_id'=>$warehouse,'product_id'=>$p,'quantity'=>$new,'cancelled_qty'=>0,'created_at'=>now(),'updated_at'=>now()]);
            $created[$p]=$new;
        }
        return ['claimed'=>$claimed,'fulfilled'=>$used,'new_shortfalls'=>$created];
    }

    public function cancelAvailable(int $id,int $warehouse,int $expected,Authenticatable $actor): void
    {
        DB::transaction(function()use($id,$warehouse,$expected,$actor){
            $this->lock($warehouse);
            $row=DB::table('independent_restock_shortfalls')->where('id',$id)->where('warehouse_id',$warehouse)->first();
            abort_unless($row,404);
            $current=collect($this->rows((int)$row->warehouse_id))->firstWhere('id',$id);
            if(!$current || $current['available']!==$expected || $expected<=0)
                throw ValidationException::withMessages(['shortfall'=>'待补数量已变化，请刷新后重新确认。']);
            DB::table('independent_restock_shortfalls')->where('id',$id)->increment('cancelled_qty',$expected,['updated_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'inventory.independent_restock.shortfall_cancelled','independent_restock_shortfall',$id,$current,['cancelled_qty'=>$expected,'source_order_id'=>$row->source_order_id]);
        });
    }
}
