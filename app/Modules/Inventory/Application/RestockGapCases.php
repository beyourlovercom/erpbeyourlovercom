<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\NotificationCenter\Application\NotificationPublisher;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RestockGapCases
{
    private const TABLE='inventory_restock_gap_cases';
    public const PLANS=['wait','factory_direct','transfer','air'];

    public function __construct(
        private readonly RestockGapSource $source,
        private readonly RestockGapDecision $decision,
        private readonly NotificationPublisher $notifications,
        private readonly AuditRecorder $audit,
        private readonly RestockGapScope $scope,
    ) {}

    private function decode(?string $value): ?array
    {
        return $value===null?null:json_decode($value,true,512,JSON_THROW_ON_ERROR);
    }

    private function encode(array $value): string
    {
        return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }

    /** Serialize per warehouse so estimate/accept/refresh cannot race. */
    public function refresh(Warehouse $warehouse): int
    {
        return DB::transaction(function()use($warehouse){
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $existing=DB::table(self::TABLE)->where('warehouse_id',$warehouse->id)->get()->keyBy('product_id');
            $scope=$this->scope->current();
            $changed=0;
            $skuByProduct=DB::table('products')->whereIn('id',$existing->keys()->all())->pluck('sku','id');
            foreach($existing as $id=>$row){
                if(($multi=\App\Modules\Products\Application\ProductTagPolicy::isMultiProductSku($skuByProduct[$id]??null)) || !$this->scope->allows($scope,(int)$warehouse->id,(int)$id)){
                    if($row->state==='paused')continue;
                    $pauseReason=$multi?'multi_sku_excluded':'scope_paused';
                    DB::table(self::TABLE)->where('id',$row->id)->update(['state'=>'paused','paused_from_state'=>$row->state,'reason'=>$pauseReason,'revision'=>$row->revision+1,'updated_at'=>now()]);
                    $this->clearUnread($row->id);
                    $this->audit->record(AuditActor::system(AuditSource::InternalSystem),'inventory.restock_gap.transition','inventory_restock_gap_case',$row->id,['state'=>$row->state,'reason'=>$row->reason],['state'=>'paused','reason'=>$pauseReason]);
                    $changed++;
                }
            }
            if($scope['warehouse_ids']!==null && !in_array((int)$warehouse->id,$scope['warehouse_ids'],true))return $changed;
            $accepted=$existing->filter(fn($r)=>in_array($r->state,['following','needs_action','paused'],true))
                ->map(fn($r)=>$this->decode($r->accepted_snapshot))->all();
            $snapshots=$this->source->forWarehouse($warehouse,$accepted,fn(int $id)=>$this->scope->allows($scope,(int)$warehouse->id,$id));
            foreach($snapshots as $productId=>$current){
                if(!$this->scope->allows($scope,(int)$warehouse->id,(int)$productId))continue;
                $row=$existing->get($productId);
                $old=$row?$this->decode($row->accepted_snapshot):null;
                if(!$current['data_valid'] && !$row) continue; // unknown is not a zero-stock assertion
                if(!$row && !$current['has_gap'] && !collect($current['batches'])->contains(fn($b)=>$b['quantity']>0)) continue;
                $decision=$this->decision->evaluate($current,$old,$current['as_of']);
                $state=$decision['state'];
                $reason=$decision['reason'];
                if($state==='resolved' && collect($current['batches'])->contains(fn($b)=>$b['quantity']>0)) $state='healthy_transit';
                // Once reopened, keep the actionable case visible until explicit acceptance or true resolution.
                if($row && ($row->state==='needs_action'||($row->state==='paused'&&$row->paused_from_state==='needs_action')) && $state==='following'){
                    $state='needs_action';$reason=$row->state==='paused'?'scope_resumed':$row->reason;
                }
                $snapshot=$this->encode($current);
                if($row && $row->state===$state && $row->reason===$reason && $this->decode($row->current_snapshot)==$current) continue;
                $values=['state'=>$state,'paused_from_state'=>null,'reason'=>$reason,'current_snapshot'=>$snapshot,'updated_at'=>now()];
                if(!$row){
                    $id=DB::table(self::TABLE)->insertGetId([...$values,'warehouse_id'=>$warehouse->id,'product_id'=>$productId,'revision'=>1,'created_at'=>now()]);
                }else{
                    $id=$row->id;
                    $values['revision']=$row->revision+1;
                    if(in_array($state,['resolved','healthy_transit'],true) && !in_array($row->state,['resolved','healthy_transit'],true)) $values['accepted_snapshot']=null;
                    DB::table(self::TABLE)->where('id',$id)->update($values);
                }
                if(!$row || $row->state!==$state){
                    $changed++;
                    $this->audit->record(AuditActor::system(AuditSource::InternalSystem),'inventory.restock_gap.transition','inventory_restock_gap_case',$id,
                        $row?['state'=>$row->state,'reason'=>$row->reason]:null,['state'=>$state,'reason'=>$reason,'snapshot'=>$current]);
                    if($state==='needs_action'){
                        $this->notifications->publishToPermission('inventory.operate',[
                            'category'=>'inventory','title'=>'补货断档需要处理',
                            'message'=>$warehouse->name.' · '.$current['sku'].' · 请核对最新补货断档风险。',
                            'action_url'=>'/inventory/restock-gaps?warehouse_id='.$warehouse->id,
                            'entity_type'=>'inventory_restock_gap_case','entity_id'=>$id,
                        ]);
                    }else $this->clearUnread($id);
                }
            }
            // An absent projection is not proof of recovered inventory.
            return $changed;
        });
    }

    private function clearUnread(int $id): void
    {
        // The existing notifications table stores JSON as text. Scope exact
        // entity identity via decoded data; do not mark unrelated notices read.
        DatabaseNotification::query()->whereNull('read_at')->where('data','like','%inventory_restock_gap_case%')
            ->chunkById(200,function($rows)use($id){
                foreach($rows as $notice){
                    if(($notice->data['entity_type']??null)==='inventory_restock_gap_case' && (string)($notice->data['entity_id']??'')===(string)$id) $notice->markAsRead();
                }
            });
    }

    public function acknowledge(int $id,int $revision,string $plan,?string $note,?string $review,User $actor): void
    {
        abort_unless(in_array($plan,self::PLANS,true),422);
        DB::transaction(function()use($id,$revision,$plan,$note,$review,$actor){
            $initial=DB::table(self::TABLE)->where('id',$id)->first();
            abort_unless($initial,404);
            Warehouse::query()->whereKey($initial->warehouse_id)->lockForUpdate()->firstOrFail();
            $row=DB::table(self::TABLE)->where('id',$id)->lockForUpdate()->first();
            abort_unless($row && collect($this->source->warehouses())->contains(fn($w)=>(int)$w->id===(int)$row->warehouse_id),404);
            abort_unless((int)$row->revision===$revision && in_array($row->state,['needs_action','following'],true),409,'风险状态已更新，请刷新后确认。');
            abort_if(\App\Modules\Products\Application\ProductTagPolicy::isMultiProductSku(DB::table('products')->where('id',$row->product_id)->value('sku')),409,'组合 SKU 不参与备货预警。');
            $current=$this->decode($row->current_snapshot);
            abort_unless($current['data_valid'],409,'库存数据未确认，不能将未知库存视为已处理的缺货。');
            $today=now('Asia/Shanghai')->toDateString();
            $old=$this->decode($row->accepted_snapshot);
            $dates=collect($current['batches'])->filter(fn($b)=>$b['quantity']>0)->pluck('expected_sellable_on')->filter()->sort()->values();
            $next=$dates->first();
            $oldNext=collect($old['batches']??[])->filter(fn($b)=>$b['quantity']>0)->pluck('expected_sellable_on')->filter()->sort()->first();
            $reviewCompleted=$old && ($old['review_completed']??false) && $next===$oldNext;
            if($row->reason==='scheduled_review' && $next===$oldNext) $reviewCompleted=true;
            if(!$review && !$reviewCompleted && $next){
                $candidate=(new \DateTimeImmutable($next))->modify('-7 days')->format('Y-m-d');
                if($candidate>$today) $review=$candidate;
                else $reviewCompleted=true;
            }
            if($review && $review<=$today) throw ValidationException::withMessages(['review_on'=>'复核日期必须晚于今天。']);
            if($review) $reviewCompleted=false;
            $accepted=[...$current,'accepted_on'=>$today,'review_on'=>$review,'review_completed'=>(bool)$reviewCompleted];
            DB::table(self::TABLE)->where('id',$id)->update([
                'state'=>'following','reason'=>null,'accepted_snapshot'=>$this->encode($accepted),
                'plan'=>$plan,'note'=>$note,'accepted_by'=>$actor->id,'accepted_at'=>now(),
                'revision'=>$revision+1,'updated_at'=>now(),
            ]);
            $this->clearUnread($id);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'inventory.restock_gap.acknowledge','inventory_restock_gap_case',$id,
                ['state'=>$row->state,'accepted'=>$old],['state'=>'following','plan'=>$plan,'note'=>$note,'accepted'=>$accepted]);
        });
    }

    public function setEta(Warehouse $warehouse,string $key,?string $date,User $actor): void
    {
        DB::transaction(function()use($warehouse,$key,$date,$actor){
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $current=$this->source->forWarehouse($warehouse);
            $scope=$this->scope->current();
            $valid=collect($current)->contains(fn($r,$id)=>$this->scope->allows($scope,(int)$warehouse->id,(int)$id) && isset($r['batches'][$key]) && $r['batches'][$key]['quantity']>0);
            abort_unless($valid,422,'补货批次不存在或已经完成。');
            $q=DB::table('inventory_restock_gap_etas')->where('warehouse_id',$warehouse->id)->where('source_key',$key);
            $old=$q->first();
            if($old && $old->expected_sellable_on===$date) return;
            DB::table('inventory_restock_gap_etas')->updateOrInsert(['warehouse_id'=>$warehouse->id,'source_key'=>$key],[
                'expected_sellable_on'=>$date,'updated_by'=>$actor->id,'updated_at'=>now(),...(!$old?['created_at'=>now()]:[]),
            ]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'inventory.restock_gap.eta','warehouse',$warehouse->id,
                ['source_key'=>$key,'date'=>$old?->expected_sellable_on],['source_key'=>$key,'date'=>$date]);
        });
        $this->refresh($warehouse);
    }

    public function page(?int $warehouseId,string $state,string $search,int $perPage): array
    {
        $base=DB::table(self::TABLE.' as c')->join('warehouses as w','w.id','=','c.warehouse_id')->join('products as p','p.id','=','c.product_id')
            ->whereIn('c.warehouse_id',array_map(fn($w)=>$w->id,$this->source->warehouses()))
            ->when($warehouseId,fn($q)=>$q->where('c.warehouse_id',$warehouseId))
            ->when($search!=='',fn($q)=>$q->where(fn($sub)=>$sub->where('p.sku','like','%'.$search.'%')->orWhere('p.name','like','%'.$search.'%')->orWhere('c.current_snapshot','like','%'.$search.'%')));
        $counts=(clone $base)->groupBy('c.state')->selectRaw('c.state, count(*) as total')->pluck('total','state');
        $page=$base->when($state!=='all',fn($q)=>$q->where('c.state',$state))
            ->orderBy('p.sku')->orderBy('w.name')->orderBy('c.id')
            ->select('c.*','w.name as warehouse_name','p.sku','p.name')->paginate($perPage)->withQueryString();
        $page->through(fn($r)=>[
            'id'=>$r->id,'warehouse_id'=>$r->warehouse_id,'warehouse_name'=>$r->warehouse_name,'sku'=>$r->sku,'name'=>$r->name,
            'state'=>$r->state,'reason'=>$r->reason,'revision'=>$r->revision,'current'=>$this->decode($r->current_snapshot),
            'accepted'=>$this->decode($r->accepted_snapshot),'plan'=>$r->plan,'note'=>$r->note,'accepted_at'=>$r->accepted_at,
        ]);
        $recent=DB::table('audit_records as a')->join(self::TABLE.' as c','a.entity_id','=','c.id')
            ->join('warehouses as w','w.id','=','c.warehouse_id')->join('products as p','p.id','=','c.product_id')
            ->where('a.entity_type','inventory_restock_gap_case')
            ->whereIn('a.action',['inventory.restock_gap.transition','inventory.restock_gap.acknowledge'])
            ->whereIn('c.warehouse_id',array_map(fn($w)=>$w->id,$this->source->warehouses()))
            ->when($warehouseId,fn($q)=>$q->where('c.warehouse_id',$warehouseId))
            ->orderByDesc('a.id')->limit(6)->get(['a.id','a.action','a.after','a.created_at','p.sku','w.name as warehouse_name'])
            ->map(function($r){
                $data=$this->decode($r->after)??[];
                return ['id'=>$r->id,'sku'=>$r->sku,'warehouse_name'=>$r->warehouse_name,'action'=>$r->action,
                    'state'=>$data['state']??null,'reason'=>$data['reason']??null,'created_at'=>$r->created_at];
            });
        return ['counts'=>$counts,'page'=>$page,'recent'=>$recent];
    }
}
