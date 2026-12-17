<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Finance\Infrastructure\Models\OrderCostEntry;
use App\Modules\Finance\Infrastructure\Models\OrderFinancial;
use App\Modules\Finance\Application\OrderAnalysisService;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderItem;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Internal register only. No Finance posting, payment, refund or external dispatch. */
final class ClaimLedger
{
    private const COST_TYPES = ['product_cost','last_mile_cost','overseas_handling_cost','first_mile_cost'];
    private const CURRENCIES = ['CNY','USD','CAD','EUR','GBP','AUD','HKD','SGD','PHP'];
    private const ACTUAL = ['actual','confirmed_manual','provider_import','allocated_actual'];

    public function __construct(private readonly AuditRecorder $audit, private readonly LostParcelEvidence $loss) {}

    public static function allows(?User $actor,bool $write=false): bool
    {
        return TicketWorkbenchAccess::allows($actor) && $actor->can('analysis.view') && (!$write || $actor->can('customers.operate'));
    }

    private function order(User $actor,SupportTicket $ticket,int $id): Order
    {
        $order=Order::query()->findOrFail($id);
        abort_unless(TicketWorkbenchAccess::orderAllowed($actor,$order) && $ticket->customer_id
            && (int)$order->customer_id===(int)$ticket->customer_id
            && DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket->id)->where('order_id',$id)->exists(),
            422,'请先关联同客户且有权查看的原订单及补发订单。');
        return $order;
    }

    public function create(User $actor,SupportTicket $ticket,array $input): int
    {
        abort_unless(self::allows($actor,true),403);
        $d=Validator::make($input,[
            'kind'=>['required',Rule::in(['factory','logistics'])],
            'replacement_order_id'=>['nullable','integer','min:1'],
            'loss_basis'=>['nullable',Rule::in(['replacement','refund_only'])],
            'factory_proof_type'=>['nullable',Rule::in(['purchase_order','production_batch','invoice','factory_confirmation'])],
            'factory_proof_reference'=>['nullable','string','max:300'],
            'original_shipment_id'=>['nullable','integer','min:1'],
            'diagnosis_id'=>['nullable','integer','min:1'],
            'company_id'=>['nullable','integer','min:1'],
            'evidence_reference'=>['required','string','max:1000'],
            'deadline'=>['nullable','date_format:Y-m-d'],
        ])->validate();
        return DB::transaction(function()use($actor,$ticket,$d):int{
            $ticket=SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            $refundOnly=($d['loss_basis']??'replacement')==='refund_only';
            $replacement=null;
            if($refundOnly){
                abort_unless($d['kind']==='factory'&&empty($d['replacement_order_id']),422,'仅工厂质量的无补发退款可使用此口径。');
                $diag=DB::table('support_ticket_diagnoses')->where('support_ticket_id',$ticket->id)->where('id',$d['diagnosis_id']??0)->first();
                abort_unless($diag&&$diag->order_item_id,422,'须明确原始商品行。');
                $item=OrderItem::query()->findOrFail($diag->order_item_id);
                $root=$this->order($actor,$ticket,(int)$item->order_id);
                abort_unless(!$root->fulfillment_parent_id&&$root->items()->count()===1,422,'退款仅支持单原始商品行，禁止自行分摊多商品退款。');
            }else{
                $replacement=$this->order($actor,$ticket,(int)($d['replacement_order_id']??0));
                abort_unless($replacement->fulfillment_role==='replacement' && $replacement->fulfillment_parent_id,422,'请选择真实补发单。');
                $root=$this->order($actor,$ticket,(int)$replacement->fulfillment_parent_id);
            }
            $root=Order::query()->lockForUpdate()->findOrFail($root->id);
            if($refundOnly){
                abort_unless($this->refundCandidate($root)!==null,422,'无可核实的已对账原单退款，或已存在补发/衍生订单。');
                abort_if(DB::table('support_claims')->where('root_order_id',$root->id)->exists(),409,'该订单已有追偿，请先核对防止重复。');
            }else{
                abort_if(DB::table('support_claims')->where('root_order_id',$root->id)->whereNull('replacement_order_id')->exists(),409,'该订单已有退款追偿，请先核对避免重复。');
            }
            $snapshot=['root_number'=>$root->erp_order_id,'replacement_number'=>$replacement?->erp_order_id,'loss_basis'=>$refundOnly?'refund_only':'replacement'];
            $row=['root_order_id'=>$root->id,'replacement_order_id'=>$replacement?->id,'support_ticket_id'=>$ticket->id,'kind'=>$d['kind'],
                'created_by'=>$actor->id,'evidence_reference'=>$d['evidence_reference'],'deadline'=>$d['deadline']??null,'created_at'=>now(),'updated_at'=>now()];
            if($d['kind']==='logistics'){
                $shipment=Shipment::query()->with('warehouse')->findOrFail($d['original_shipment_id']??0);
                $this->order($actor,$ticket,(int)$shipment->order_id);
                try {$facts=$this->loss->resolve($replacement,$shipment,$d['evidence_reference']);}
                catch(\DomainException $e){abort(422,$e->getMessage());}
                $tracking=strtoupper(preg_replace('/\s+/u','',trim($facts['original_tracking_number'])));
                // Conservative global tracking identity blocks duplicate claims despite carrier aliases.
                $key=hash('sha256','parcel:'.$tracking);
                $snapshot+=$facts;
                $row+=['original_shipment_id'=>$shipment->id,'warehouse_id'=>$facts['original_warehouse_id'],'counterparty_name'=>$shipment->warehouse->name];
            }else{
                $diagnosis=DB::table('support_ticket_diagnoses')->where('support_ticket_id',$ticket->id)->where('id',$d['diagnosis_id']??0)->first();
                abort_unless($diagnosis && $diagnosis->responsibility==='factory' && filled($diagnosis->root_cause) && filled($diagnosis->evidence_reference) && $diagnosis->order_item_id,422,'须先确认具体商品、根因与工厂责任。');
                $item=OrderItem::query()->findOrFail($diagnosis->order_item_id);
                $itemOrder=$this->order($actor,$ticket,(int)$item->order_id);
                abort_unless((int)$itemOrder->id===(int)$root->id&&$item->fulfillmentSourceProductId()
                    && ($refundOnly||($replacement->fulfillment_reason!=='lost'
                    && $replacement->items()->exists() && $replacement->items()->get()->every(fn($i)=>$i->fulfillmentSourceProductId()===$item->fulfillmentSourceProductId())
                    && $root->items()->get()->filter(fn($i)=>$i->fulfillmentSourceProductId()===$item->fulfillmentSourceProductId())->count()===1
                    && $replacement->items()->sum('quantity') <= $item->quantity)),
                    422,'须明确原始商品及同商品补发，或已核实单商品无补发退款。');
                abort_unless(filled($d['factory_proof_type']??null)&&filled($d['factory_proof_reference']??null),422,'请登记生产工厂身份来源及证明编号。');
                $company=Company::query()->whereNull('archived_at')->findOrFail($d['company_id']??0);
                $key=hash('sha256','factory-item:'.$item->id);
                $snapshot+=['item_id'=>$item->id,'sku'=>$item->sku,'product_id'=>$item->fulfillmentSourceProductId(),'company_id'=>$company->id,
                    'factory_name'=>$company->legal_name?:$company->name,'factory_identity_source'=>'operator_attested','factory_proof_type'=>$d['factory_proof_type'],'factory_proof_reference'=>$d['factory_proof_reference'],'diagnosis_id'=>$diagnosis->id];
                $row+=['company_id'=>$company->id,'diagnosis_id'=>$diagnosis->id,'counterparty_name'=>$company->legal_name?:$company->name];
            }
            abort_if(DB::table('support_claims')->where('identity_key',$key)->exists(),409,'该原始包裹或商品已登记追偿，请使用已有记录。');
            $id=DB::table('support_claims')->insertGetId($row+['identity_key'=>$key,'identity_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            $this->record($actor,$id,'created',['kind'=>$d['kind'],'state'=>'draft']);
            return (int)$id;
        });
    }

    public function claim(User $actor,int $id): object
    {
        abort_unless(self::allows($actor),403);
        $c=DB::table('support_claims')->where('id',$id)->first();
        abort_unless($c,404);
        $root=Order::query()->find($c->root_order_id);
        abort_unless($root && TicketWorkbenchAccess::orderAllowed($actor,$root),404);
        return $c;
    }

    private function currentReplacement(User $actor,object $c): bool
    {
        $ticket=SupportTicket::query()->find($c->support_ticket_id);
        $order=Order::query()->find($c->replacement_order_id);
        return $ticket && $order && $ticket->customer_id && (int)$order->customer_id===(int)$ticket->customer_id
            && $order->fulfillment_role==='replacement' && (int)$order->fulfillment_parent_id===(int)$c->root_order_id
            && TicketWorkbenchAccess::orderAllowed($actor,$order)
            && DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket->id)->where('order_id',$order->id)->exists();
    }

    private function refundCandidate(Order $root,bool $lock=false):?array
    {
        if($root->fulfillment_parent_id||$root->items()->count()!==1||
            DB::table('orders')->where('fulfillment_parent_id',$root->id)->exists())return null;
        $query=$root->financials();
        OrderAnalysisService::applyProviderRevenueReadyScope($query->getQuery());
        if($lock)$query->lockForUpdate();
        $f=$query->first();
        if(!$f||$f->provider!=='woocommerce'||!filled($f->provider_reference)||!in_array($f->currency,self::CURRENCIES,true)||
            bccomp((string)$f->refund_amount,'0',2)<=0)return null;
        $commercial=bcadd(bcsub((string)$f->merchandise_list_amount,(string)$f->discount_amount,2),(string)$f->shipping_revenue,2);
        if(bccomp((string)$f->refund_amount,$commercial,2)>0)return null;
        $snapshot=$f->only(['id','order_id','refund_amount','refund_tax','currency','merchandise_list_amount','discount_amount','shipping_revenue','provider_order_total','paid_at','provider','provider_reference','provider_order_status','revenue_provenance','reconciliation_status','provider_modified_at','updated_at']);
        return ['id'=>$f->id,'cost_type'=>'customer_refund','amount'=>(string)$f->refund_amount,'currency'=>$f->currency,'provenance'=>'provider_import','source_reference'=>$f->provider_reference,
            'revision'=>hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR)),'verified_usd'=>$f->currency==='USD'?(string)$f->refund_amount:null,'snapshot'=>$snapshot];
    }

    private function currentRefund(User $actor,object $c,bool $lock=false):?array
    {
        if($c->replacement_order_id!==null||$c->kind!=='factory')return null;
        $root=Order::query()->find($c->root_order_id);
        $ticket=SupportTicket::query()->find($c->support_ticket_id);
        if(!$root||!$ticket||!$ticket->customer_id||(int)$root->customer_id!==(int)$ticket->customer_id||
            !TicketWorkbenchAccess::orderAllowed($actor,$root)||
            !DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket->id)->where('order_id',$root->id)->exists())return null;
        if($lock)$root=Order::query()->lockForUpdate()->findOrFail($root->id);
        return $this->refundCandidate($root,$lock);
    }

    public function candidates(User $actor,object $c): array
    {
        abort_unless(self::allows($actor),403);
        if($c->replacement_order_id===null){
            $candidate=$this->currentRefund($actor,$c);
            return $candidate?[array_diff_key($candidate,['snapshot'=>true])]:[];
        }
        if (!$this->currentReplacement($actor,$c)) return [];
        return OrderCostEntry::query()->where('order_id',$c->replacement_order_id)->whereIn('cost_type',self::COST_TYPES)
            ->where('status','confirmed')->whereIn('provenance',self::ACTUAL)->whereIn('currency',self::CURRENCIES)
            ->where('amount','>',0)->orderBy('id')->get()->map(fn($e)=>$e->only(['id','cost_type','amount','currency','provenance','source_reference'])+['revision'=>$this->costRevision($e),'verified_usd'=>$this->verifiedUsd($e)])->all();
    }

    private function costRevision(OrderCostEntry $entry):string
    {
        $fields=$entry->only(['id','order_id','cost_type','amount','currency','provenance','status','source_reference','effective_at','updated_at','exchange_rate','exchange_rate_date','exchange_rate_source','base_amount','base_currency']);
        return hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR));
    }

    /** Use only existing, arithmetically consistent Finance posting snapshots, never fetch a new FX rate. */
    private function verifiedUsd(OrderCostEntry $e):?string
    {
        if($e->currency==='USD')return (string)$e->amount;
        if($e->base_currency!=='USD'||!filled($e->source_reference)||!filled($e->exchange_rate_source)||!$e->exchange_rate_date||$e->base_amount===null||
            !preg_match('/^\d{1,8}(?:\.\d{1,8})?$/D',(string)$e->exchange_rate)||bccomp((string)$e->exchange_rate,'0',8)<=0)return null;
        // A materialized cost may already be in transaction currency; in that
        // case the source rate is not a rate for the entry amount. Refuse an
        // ambiguous or stale snapshot rather than reinterpret it.
        $rounded=bcadd(bcmul((string)$e->amount,(string)$e->exchange_rate,10),'0.005',2);
        if(bccomp($rounded,(string)$e->base_amount,2)!==0||bccomp($rounded,'0',2)<=0)return null;
        return (string)$e->base_amount;
    }

    private function minor(string $amount):int
    {
        abort_unless(preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$amount),422,'金额必须为有效的两位小数币种金额。');
        return (int)bcmul($amount,'100',0);
    }

    public function event(User $actor,int $id,array $input):void
    {
        abort_unless(self::allows($actor,true),403);
        $this->claim($actor,$id);
        $d=Validator::make($input,[
            'operation_id'=>['required','uuid'],
            'action'=>['required',Rule::in(['prepare','submit','acknowledge','dispute','confirm','receive','reject','reverse_receipt'])],
            'evidence_reference'=>['required','string','max:1000'],
            'cost_ids'=>['exclude_unless:action,prepare','required','array','min:1','max:20'],'cost_ids.*'=>['integer','distinct','min:1'],
            'cost_revisions'=>['exclude_unless:action,prepare','required','array','min:1','max:20'],'cost_revisions.*'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'responsibility_bps'=>['nullable','integer','min:1','max:10000'],
            'settlement_currency'=>['exclude_unless:action,prepare','nullable',Rule::in(['USD'])],
            'other_recovery'=>['nullable','string','max:20'],'amount'=>['nullable','string','max:20'],
            'receipt_reference'=>['nullable','string','max:200'],
            'reverses_event_id'=>['exclude_unless:action,reverse_receipt','required','integer','min:1'],
            'receipt_method'=>['nullable',Rule::in(['cash','purchase_offset'])],
            'occurred_on'=>['required','date_format:Y-m-d','before_or_equal:today'],
        ])->validate();
        abort_if($d['action']==='reverse_receipt'&&!$actor->can('system.permissions.manage'),403);
        ksort($d);
        $hash=hash('sha256',json_encode($d,JSON_THROW_ON_ERROR));
        DB::transaction(function()use($actor,$id,$d,$hash):void{
            $c=DB::table('support_claims')->where('id',$id)->lockForUpdate()->first();
            $old=DB::table('support_claim_events')->where('operation_id',$d['operation_id'])->first();
            if($old){abort_unless((int)$old->claim_id===$id && (int)$old->actor_id===$actor->id && hash_equals($old->payload_hash,$hash),409,'操作编号已使用。');return;}
            abort_if(DB::table('support_claim_events')->where('claim_id',$id)->count()>=200,422,'流水上限，请联系财务核对。');
            $from=$c->state;$to=$from;$updates=[];$amount=null;$receiptKey=null;$reverseId=null;$receiptMethod=null;
            switch($d['action']){
                case 'prepare':
                    abort_unless($from==='draft',409,'仅草稿可核定费用。');
                    abort_unless(!empty($d['cost_ids']) && isset($d['responsibility_bps'],$d['other_recovery']),422,'请选择实际成本并核对责任比例与已回收金额（含零）。');
                    if($c->replacement_order_id===null){
                        $candidate=$this->currentRefund($actor,$c,true);
                        abort_unless($candidate&&count($d['cost_ids'])===1&&(int)$d['cost_ids'][0]===(int)$candidate['id'],422,'退款来源已变化或缺少对账证据。');
                        abort_unless(isset($d['cost_revisions'][$candidate['id']])&&hash_equals($candidate['revision'],$d['cost_revisions'][$candidate['id']]),409,'退款金额已变化，请刷新。');
                        $settlement=$candidate['currency'];
                        abort_if(($d['settlement_currency']??null)==='USD'&&$settlement!=='USD',422,'该退款无已核实USD折算，不可换汇。');
                        $gross=$this->minor($candidate['amount']);
                        $key=hash('sha256','order-refund:'.$c->root_order_id);
                        abort_if(DB::table('support_claim_costs')->where('source_key',$key)->exists(),409,'该实际退款已用于追偿。');
                        DB::table('support_claim_costs')->insert(['claim_id'=>$id,'source_entry_id'=>$candidate['id'],'source_key'=>$key,'source_snapshot'=>json_encode($candidate['snapshot']+['cost_type'=>'customer_refund','amount'=>$candidate['amount'],'source_kind'=>'order_financials','settlement_currency'=>$settlement,'settlement_minor'=>$gross],JSON_THROW_ON_ERROR),'amount_minor'=>$gross,'currency'=>$settlement,'created_at'=>now(),'updated_at'=>now()]);
                    }else{
                    abort_unless($this->currentReplacement($actor,$c),409,'补发单关联已变化，请先核对原始追偿对象。');
                    $entries=OrderCostEntry::query()->where('order_id',$c->replacement_order_id)->whereIn('id',$d['cost_ids'])->orderBy('id')->lockForUpdate()->get();
                    abort_unless($entries->count()===count($d['cost_ids']),422,'费用必须来自该补发单。');
                    $currencies=$entries->pluck('currency')->unique();
                    abort_unless($currencies->every(fn($currency)=>in_array($currency,self::CURRENCIES,true)),422,'不支持的费用币种。');
                    $convert=($d['settlement_currency']??null)==='USD';
                    abort_unless($currencies->count()===1||$convert,422,'混合币种须明确选择 USD 结算并核对已有财务折算快照。');
                    $settlement=$convert?'USD':$currencies->first();
                    $gross=0;
                    foreach($entries as $e){
                        abort_unless(in_array($e->cost_type,self::COST_TYPES,true)&&$e->status==='confirmed'&&in_array($e->provenance,self::ACTUAL,true),422,'估算或未确认费用不可用于正式追偿。');
                        abort_unless(isset($d['cost_revisions'][$e->id])&&hash_equals($this->costRevision($e),$d['cost_revisions'][$e->id]),409,'实际费用已变化，请刷新后重新核定。');
                        $original=$this->minor((string)$e->amount);abort_if($original<=0,422,'费用必须大于零。');
                        $usd=$convert?$this->verifiedUsd($e):null;
                        abort_if($convert&&$usd===null,422,'该费用缺少可核实的既有 USD 折算快照，禁止混合币种核定。');
                        $n=$convert?$this->minor($usd):$original;
                        abort_if($n<=0,422,'折算金额必须大于零。');
                        $key=hash('sha256','order-cost:'.$e->order_id.':'.$e->cost_type);
                        abort_if(DB::table('support_claim_costs')->where('source_key',$key)->exists(),409,'该费用已计入另一追偿，不得重复申请。');
                        DB::table('support_claim_costs')->insert(['claim_id'=>$id,'source_entry_id'=>$e->id,'source_key'=>$key,'source_snapshot'=>json_encode($e->only(['id','order_id','cost_type','amount','currency','provenance','status','source_reference','effective_at','exchange_rate','exchange_rate_date','exchange_rate_source','base_amount','base_currency'])+['settlement_currency'=>$settlement,'settlement_minor'=>$n],JSON_THROW_ON_ERROR),'amount_minor'=>$n,'currency'=>$settlement,'created_at'=>now(),'updated_at'=>now()]);
                        $gross+=$n;
                    }
                    }
                    $recovery=$this->minor($d['other_recovery']);
                    abort_if($recovery>$gross,422,'已回收金额超过费用。');
                    $calculated=ClaimAmount::fromVerifiedGross($gross,$recovery,(int)$d['responsibility_bps']);
                    $net=$calculated['net_loss'];$requested=$calculated['requested'];
                    abort_if($requested<=0,422,'可追偿金额为零。');
                    $updates=['currency'=>$settlement,'net_minor'=>$net,'requested_minor'=>$requested,'other_recovery_minor'=>$recovery,'responsibility_bps'=>(int)$d['responsibility_bps']];
                    $to='ready';break;
                case 'submit':
                    abort_unless($from==='ready',409,'请先核定费用，再登记实际提交凭证。');$to='submitted';break;
                case 'acknowledge':
                    abort_unless($from==='submitted',409,'请先登记已提交。');$to='acknowledged';break;
                case 'dispute':
                    abort_unless(in_array($from,['submitted','acknowledged','disputed'],true),409,'当前状态不能登记异议。');$to='disputed';break;
                case 'confirm':
                    abort_unless(in_array($from,['submitted','acknowledged','disputed'],true),409,'当前状态不能确认金额。');
                    $amount=$this->minor($d['amount']??'');abort_unless($amount>0 && $amount<=$c->requested_minor,422,'确认金额须大于零且不超过申请。');
                    $updates=['confirmed_minor'=>$amount];$to='confirmed';break;
                case 'receive':
                    abort_unless(in_array($from,['confirmed','partial'],true),409,'必须先确认追偿金额。');
                    $amount=$this->minor($d['amount']??'');
                    abort_unless($amount>0 && $amount+$c->received_minor<=$c->confirmed_minor && filled($d['receipt_reference']??null) && filled($d['receipt_method']??null),422,'赔付金额或财务凭证不完整，不能超过确认余额。');
                    $receiptMethod=$d['receipt_method'];
                    $receiptKey=hash('sha256',mb_strtolower(trim($d['receipt_reference'])));
                    abort_if(DB::table('support_claim_events')->where('receipt_key',$receiptKey)->exists(),409,'该财务凭证已登记，不得重复赔付。');
                    $updates=['received_minor'=>$amount+$c->received_minor];$to=$updates['received_minor']==$c->confirmed_minor?'settled':'partial';break;
                case 'reverse_receipt':
                    abort_unless(in_array($from,['partial','settled'],true),409,'仅已登记赔付可冲正。');
                    $original=DB::table('support_claim_events')->where('claim_id',$id)->where('id',$d['reverses_event_id'])->where('event_type','receive')->first();
                    abort_unless($original && filled($d['receipt_reference']??null),422,'须选择本追偿原赔付流水并填写实际冲正凭证。');
                    abort_if(DB::table('support_claim_events')->where('reverses_event_id',$original->id)->exists(),409,'该笔赔付已冲正。');
                    abort_if($d['occurred_on']<$original->occurred_on,422,'冲正实际日期不得早于原赔付。');
                    $amount=(int)$original->amount_minor;$reverseId=$original->id;$receiptMethod=$original->receipt_method;
                    $receiptKey=hash('sha256',mb_strtolower(trim($d['receipt_reference'])));
                    abort_if(DB::table('support_claim_events')->where('receipt_key',$receiptKey)->exists(),409,'该财务凭证已登记。');
                    abort_unless($amount>0 && $amount<=$c->received_minor,409,'原赔付余额不一致，请核对。');
                    $updates=['received_minor'=>$c->received_minor-$amount];$to=$updates['received_minor']>0?'partial':'confirmed';break;
                case 'reject':
                    abort_unless(in_array($from,['submitted','acknowledged','disputed'],true),409,'已确认或赔付的记录不得直接拒赔。');$to='rejected';break;
            }
            DB::table('support_claims')->where('id',$id)->update($updates+['state'=>$to,'updated_at'=>now()]);
            DB::table('support_claim_events')->insert(['claim_id'=>$id,'operation_id'=>$d['operation_id'],'payload_hash'=>$hash,'event_type'=>$d['action'],'from_state'=>$from,'to_state'=>$to,'amount_minor'=>$amount,'receipt_key'=>$receiptKey,'receipt_reference'=>$receiptKey ? $d['receipt_reference'] : null,'receipt_method'=>$receiptMethod,'reverses_event_id'=>$reverseId,'occurred_on'=>$d['occurred_on'],'evidence_reference'=>$d['evidence_reference'],'actor_id'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
            $this->record($actor,$id,$d['action'],['from'=>$from,'to'=>$to,'amount_minor'=>$amount]);
        });
    }

    private function record(User $actor,int $id,string $action,array $after):void
    {
        $this->audit->record(AuditActor::user($actor,AuditSource::Web),'support_claim.'.$action,'support_claim',$id,after:$after,reason:'ticket_os.claim_register');
    }
}
