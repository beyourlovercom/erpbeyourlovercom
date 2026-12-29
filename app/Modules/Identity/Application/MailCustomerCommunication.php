<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

/** Exact visible From/To identity, independently of RFC threads and business links. */
final class MailCustomerCommunication
{
    public function __construct(private readonly MailCenterSettingsGateway $gateway,private readonly VitaSupportOutbox $outbox) {}

    private function opaque(mixed $id):bool{return is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id)===1;}
    private function address(mixed $value):?string
    {
        if(!is_string($value)||strlen($value)>254||!filter_var($value,FILTER_VALIDATE_EMAIL))return null;
        [$local,$domain]=explode('@',$value,2);
        if(strlen($local)>64||str_starts_with($local,'.')||str_ends_with($local,'.')||str_contains($local,'..')
            ||!preg_match("~^[A-Za-z0-9.!#$%&'*+/=?^_{}|\\~\\-]+$~D",$local)
            ||!preg_match('/^[A-Za-z0-9.-]+\.[A-Za-z]{2,63}$/D',$domain))return null;
        foreach(explode('.',$domain) as $label)if($label===''||strlen($label)>63||str_starts_with($label,'-')||str_ends_with($label,'-'))return null;
        return $local.'@'.strtolower($domain);
    }
    private function recipients(array $row):array
    {
        if(!is_array($row['recipient_addresses']??null)||!array_is_list($row['recipient_addresses']))return [];
        return array_values(array_unique(array_filter(array_map(fn($v)=>$this->address($v),$row['recipient_addresses']))));
    }
    private function accepted(array $row):bool
    {
        return $this->opaque($row['id']??null)&&($row['state']??null)==='accepted'
            &&is_int($row['accepted_at']??null)&&$row['accepted_at']>0&&$row['accepted_at']<=4102444800;
    }
    private function orderQuery(User $actor)
    {
        return Order::query()->whereNull('archived_at')->whereNull('fulfillment_parent_id')
            ->whereIn('order_kind',[OrderKind::Customer->value,OrderKind::KolFulfillment->value])
            ->whereNotNull('external_order_number')->where('external_order_number','<>','')
            ->where(KolOrderAccessScope::scopeFilters($actor,[]));
    }
    private function fail(int $status=503):array{return ['status'=>$status,'data'=>[]];}
    private function ids(mixed $values,int $limit=1000):?array
    {
        if(!is_array($values)||!array_is_list($values)||count($values)>$limit)return null;
        $set=[];foreach($values as $id){if(!$this->opaque($id)||isset($set[$id]))return null;$set[$id]=true;}
        return $values;
    }

    public function query(User $actor,string $mailbox,string $anchor,array $input):array
    {
        $selected=isset($input['address'])?$this->address($input['address']):null;
        abort_if(isset($input['address'])&&$selected===null,422);
        $page=(int)$input['page'];$orderId=isset($input['order_id'])?(int)$input['order_id']:null;
        abort_if($orderId!==null&&$selected===null,422);
        $kind=$input['kind'];
        $context=['anchor'=>$anchor,'kind'=>$kind,'self_addresses'=>$mailbox===SupportTriageAccess::mailbox()?[VitaSupportOutbox::ADDRESS]:[]];
        $anchorReceipt=null;
        if($kind==='receipt'){
            abort_unless($this->outbox->applies($actor,$mailbox),403);
            $r=$this->outbox->call($actor,$mailbox,'GET',$anchor);
            if($r['status']!==200)return $this->fail($r['status']);
            $anchorReceipt=$r['data'];
            if(!$this->accepted($anchorReceipt)||$anchorReceipt['id']!==$anchor)return $this->fail(409);
            $choices=$this->recipients($anchorReceipt);
            if(!$choices)return $this->fail(409);
            $context['receipt_addresses']=$choices;$context['receipt_jobs']=[$anchor];
        }
        if($selected!==null)$context['address']=$selected;
        $filterIds=null;
        if($orderId!==null){
            abort_unless($actor->can('orders.view'),403);
            $order=$this->orderQuery($actor)->find($orderId);
            abort_unless($order,403);KolOrderAccessScope::authorize($actor,$order);
            $filterIds=DB::table('mail_business_links')->where(['mailbox'=>$mailbox,'object_type'=>'order','object_id'=>$orderId])
                ->whereNull('removed_at')->distinct()->limit(1001)->pluck('message')->all();
            if(count($filterIds)>1000)return $this->fail();
            $filterIds=array_values(array_filter($filterIds,fn($id)=>$this->opaque($id)));
            $context['filter_ids']=$filterIds;
        }
        // Independent Vita sent archive: only the signed actual To list can
        // match this customer's exact address. A source ID alone is not enough.
        $senderAvailable=true;$outgoing=[];
        if($selected!==null&&$this->outbox->applies($actor,$mailbox)){
            $sent=$this->outbox->call($actor,$mailbox,'GET');
            $senderAvailable=$sent['status']===200;
            $rows=$senderAvailable?($sent['data']['items']??[]):[];
            if(!is_array($rows)){$rows=[];$senderAvailable=false;}
            if($anchorReceipt)$rows=array_merge([$anchorReceipt],$rows);
            foreach($rows as $row){
                if(!is_array($row)||!$this->accepted($row)||!in_array($selected,$this->recipients($row),true))continue;
                $outgoing[$row['id']]=$row;
                if(count($outgoing)>=100)break;
            }
            $context['receipt_jobs']=array_keys($outgoing);
        }
        $r=$this->gateway->call($actor,'POST','/v1/mailboxes/'.$mailbox.'/folders/all_mail/search',[
            'query'=>'','page'=>$page,'limit'=>20,'sort'=>'desc','customer_context'=>$context,
        ]);
        if($r['status']!==200)return $r;
        $d=$r['data']??[];$all=$this->ids($d['all_member_ids']??null);$members=$this->ids($d['member_ids']??null);
        $archived=$this->ids($d['archived_receipt_jobs']??null,100);
        if($all===null||$members===null||$archived===null||array_diff($members,$all)||array_diff($archived,array_keys($outgoing))
            ||!is_array($d['customer_choices']??null)||!array_is_list($d['customer_choices'])||count($d['customer_choices'])>20
            ||!array_key_exists('customer_address',$d)||$d['customer_address']!==$selected||!is_bool($d['customer_complete']??null)
            ||!is_array($d['items']??null)||!array_is_list($d['items'])||($d['total']??null)!==count($members))return $this->fail();
        $receiptLinks=$d['archived_receipt_links']??null;$receiptMap=[];$receiptSeen=[];
        if(!is_array($receiptLinks)||!array_is_list($receiptLinks)||count($receiptLinks)!==count($archived))return $this->fail();
        foreach($receiptLinks as $link){
            if(!is_array($link)||!$this->opaque($link['job']??null)||!$this->opaque($link['message']??null)||!in_array($link['job'],$archived,true)||!in_array($link['message'],$members,true)||isset($receiptMap[$link['message']])||isset($receiptSeen[$link['job']]))return $this->fail();
            $receiptMap[$link['message']]=$outgoing[$link['job']]['accepted_at'];$receiptSeen[$link['job']]=true;
        }
        $choices=[];
        foreach($d['customer_choices'] as $choice){if($this->address($choice)!==$choice||$choice===null||isset($choices[$choice]))return $this->fail();$choices[$choice]=true;}
        if($selected!==null&&!isset($choices[$selected]))return $this->fail();
        $next=($page+1)*20<count($members)?$page+1:null;
        if(!array_key_exists('next',$d)||$d['next']!==$next||count($d['items'])!==max(0,min(20,count($members)-$page*20)))return $this->fail();
        $expected=array_fill_keys($members,true);$seen=[];
        foreach($d['items'] as $item){
            if(!is_array($item)||!$this->opaque($item['id']??null)||!isset($expected[$item['id']])||isset($seen[$item['id']])
                ||!in_array($item['folder']??null,['inbox','sent'],true))return $this->fail();
            $seen[$item['id']]=true;
        }
        if($filterIds!==null&&array_diff($members,$filterIds))return $this->fail();
        if($selected===null&&($all||$members||$d['items']||$archived))return $this->fail();
        // Source identity determines only the order association, not customer identity.
        $jobSources=[];
        if($outgoing){
            $jobSources=DB::table('mail_center_action_receipts')->where(['mailbox'=>$mailbox,'actor_id'=>$actor->id,'state'=>'accepted'])
                ->whereNotNull('accepted_at')->whereIn('job_id',array_keys($outgoing))->get(['job_id','source_message_id','accepted_at'])
                ->filter(fn($r)=>$this->opaque($r->source_message_id)&&isset($outgoing[$r->job_id])&&(int)$r->accepted_at===$outgoing[$r->job_id]['accepted_at'])
                ->pluck('source_message_id','job_id')->all();
        }
        $orderOptions=[];$mailOrders=[];
        if($actor->can('orders.view')&&($all||$jobSources)){
            $links=DB::table('mail_business_links')->where(['mailbox'=>$mailbox,'object_type'=>'order'])->whereNull('removed_at')
                ->whereIn('message',array_values(array_unique([...$all,...array_values($jobSources)])))->get(['message','object_id']);
            $visible=$this->orderQuery($actor)->whereIn('id',$links->pluck('object_id')->unique()->values()->all())->get()->keyBy('id');
            foreach($links as $link){
                $order=$visible[$link->object_id]??null;if(!$order)continue;
                KolOrderAccessScope::authorize($actor,$order);
                $option=['id'=>(int)$order->id,'number'=>$order->external_order_number];
                $orderOptions[$order->id]=$option;$mailOrders[$link->message][$order->id]=$option;
            }
        }
        foreach($d['items'] as &$item){$item['orders']=array_values($mailOrders[$item['id']]??[]);if(isset($receiptMap[$item['id']])){if($item['folder']!=='sent')return $this->fail();$item['accepted_at']=$receiptMap[$item['id']];}}unset($item);
        $cards=[];
        foreach($outgoing as $job=>$row){
            if(in_array($job,$archived,true))continue;
            $source=$jobSources[$job]??null;$linked=array_values($mailOrders[$source]??[]);
            if($orderId!==null&&!in_array($orderId,array_column($linked,'id'),true))continue;
            $cards[]=['id'=>'reply:'.$job,'job_id'=>$job,'source_id'=>$source,'folder'=>'sent','state'=>'accepted',
                'accepted_at'=>$row['accepted_at'],'sort_at'=>$row['accepted_at'],'date_header'=>gmdate(DATE_RFC2822,$row['accepted_at']),
                'subject'=>$row['subject']??'已发送','to'=>$row['to']??'','orders'=>$linked];
        }
        return ['status'=>200,'data'=>['items'=>$d['items'],'member_ids'=>$members,'all_member_ids'=>$all,'total'=>count($members),'next'=>$next,
            'choices'=>array_keys($choices),'address'=>$selected,'outgoing'=>$cards,'order_options'=>array_values($orderOptions),
            'complete'=>$d['customer_complete']&&$senderAvailable,'reason'=>$senderAvailable?($d['customer_reason']??null):'sender_unavailable',
            'sender_recent_only'=>$this->outbox->applies($actor,$mailbox),'archive_links'=>$receiptLinks]];
    }
}
