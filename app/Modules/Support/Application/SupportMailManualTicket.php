<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\TicketOS\TicketDiagnosisService;
use App\Modules\Support\Application\TicketOS\TicketOrderLinkService;
use App\Modules\Support\Application\TicketOS\TicketOrderSearch;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An explicit human create from a single indexed Support inbox message. */
final class SupportMailManualTicket
{
    public const ISSUES = [
        'return_refund' => '退货 / 退款', 'product_quality' => '产品质量',
        'lost' => '物流丢件', 'logistics' => '物流异常', 'other' => '其他',
    ];

    public function __construct(
        private readonly SupportTicketService $tickets,
        private readonly TicketOrderLinkService $orderLinks,
        private readonly SupportMailTicketLinks $mailLinks,
        private readonly TicketDiagnosisService $diagnosis,
    ) {}

    public static function allowed(User $actor, string $mailbox): bool
    {
        return $mailbox === SupportTriageAccess::mailbox()
            && SupportTriageAccess::allows($actor)
            && TicketWorkbenchAccess::allows($actor)
            && $actor->hasPermission('customers.operate')
            && app(SupportMailTimeline::class)->availableTo($actor)
            && config('ticket_os.public_ticket_numbers_enabled')
            && Schema::hasTable('support_ticket_number_sequences')
            && Schema::hasTable('support_ticket_order_links')
            && Schema::hasTable('support_ticket_diagnoses')
            && DB::table('support_ticket_number_sequences')->where('scope', 'public')->where('last_number','>=',100)->exists();
    }

    private function orders(User $actor)
    {
        return Order::query()->whereNull('archived_at')->whereNull('fulfillment_parent_id')
            ->where('order_kind', OrderKind::Customer->value)
            ->where(KolOrderAccessScope::scopeFilters($actor, []))
            ->where(fn ($q) => $q->where(fn ($a) => $a->whereNotNull('external_order_number')->where('external_order_number','<>',''))
                ->orWhere(fn ($a) => $a->whereNotNull('erp_order_id')->where('erp_order_id','<>','')));
    }

    private function number(Order $order): string
    {
        return (string) ($order->external_order_number ?: $order->erp_order_id);
    }

    private function openTickets(Order $order): int
    {
        return SupportTicket::query()->whereIn('id', DB::table('support_ticket_order_links')
            ->where('order_id', $order->id)->select('support_ticket_id'))
            ->whereIn('status', CustomerSupportProjection::PENDING_STATUSES)->count();
    }

    private function message(string $message)
    {
        return DB::table('support_mail_index')->where('id', $message)->where('direction','inbox');
    }

    public function boundOrders(User $actor, string $mailbox, string $message): array
    {
        if (!self::allowed($actor,$mailbox)) return [];
        $ids = DB::table('mail_business_links')->where(compact('mailbox','message') + ['object_type'=>'order'])
            ->whereNull('removed_at')->pluck('object_id')->unique();
        return $this->orders($actor)->whereKey($ids)->get()->map(fn (Order $order) => [
            'id'=>(int)$order->id,'number'=>$this->number($order),'status'=>$order->order_status->value,
            'openTickets'=>$this->openTickets($order),
        ])->values()->all();
    }

    public function search(User $actor, string $mailbox, string $message, string $term): array
    {
        abort_unless(self::allowed($actor,$mailbox),403);
        $row=$this->message($message)->first();
        abort_unless($row,404);
        $term=ltrim(trim($term),'#');
        abort_if($term==='',422,'请输入订单号。');
        $orders=$this->orders($actor);
        if (strlen($term)>=3) {
            $orders->whereIn('id', TicketOrderSearch::family(TicketOrderSearch::matching(TicketOrderSearch::visible($actor), $term, true)));
        } else {
            $orders->where(fn ($q) => $q->where('external_order_number',$term)->orWhere('erp_order_id',$term));
        }
        $rows=$orders->orderByDesc('order_date')->orderByDesc('id')->limit(20)->get()->map(function (Order $order) use ($actor) {
            abort_unless(TicketWorkbenchAccess::orderAllowed($actor,$order),404);
            KolOrderAccessScope::authorize($actor,$order);
            return ['id'=>(int)$order->id,'number'=>$this->number($order),'status'=>$order->order_status->value,
                'openTickets'=>$this->openTickets($order)];
        })->values()->all();
        return ['orders'=>$rows,'revision'=>(int)$row->revision];
    }

    public function create(User $actor, string $mailbox, string $message, array $input): array
    {
        abort_unless(self::allowed($actor,$mailbox),403);
        return DB::transaction(function () use ($actor,$mailbox,$message,$input) {
            $mail=$this->message($message);
            $row=(clone $mail)->lockForUpdate()->first();
            abort_unless($row,404);
            $revision=(int)$row->revision;
            abort_if($revision!==(int)$input['revision'],409,'邮件关联已变化，请重新打开核对。');
            $scope=compact('mailbox','message')+['object_type'=>'support_ticket'];
            abort_if(DB::table('mail_business_links')->where($scope)->whereNull('removed_at')->exists(),
                409,'当前邮件已关联工单，请查看或先撤回关联。');
            $without = (bool)($input['without_order'] ?? false);
            $order = null;
            if ($without) {
                // An existing explicit mail/order link must not silently be discarded.
                abort_if(DB::table('mail_business_links')->where(compact('mailbox','message')+['object_type'=>'order'])->whereNull('removed_at')->exists(),
                    409,'邮件已关联订单，请重新打开选择对应订单。');
            } else {
                $order=$this->orders($actor)->whereKey((int)$input['order_id'])->lockForUpdate()->firstOrFail();
                abort_unless(TicketWorkbenchAccess::orderAllowed($actor,$order),404);
                KolOrderAccessScope::authorize($actor,$order);
                abort_if($this->number($order)!==$input['order_number'],409,'所选订单已变化，请重新搜索。');
                abort_if($this->openTickets($order)>0 && !($input['allow_existing']??false),409,'此订单已有未完结工单，请核对后选择关联或确认新问题。');
            }
            // Compare-and-swap the existing revision inside this same transaction.
            // A retry of a confirmed request cannot allocate a second ticket number.
            abort_unless((clone $mail)->where('revision',$revision)->update(['revision'=>$revision+1])===1,409,'邮件关联已变化，请重新打开核对。');
            $issue=self::ISSUES[$input['issue']];
            $note=trim((string)($input['note']??''));
            $description='问题类型：'.$issue.($note===''?'':"\n".$note);
            $ticket=$this->tickets->create([
                'customer_id'=>null,'subject'=>trim($input['subject']),'description'=>$description,'priority'=>$input['priority'],
            ],$actor,$without);
            // Existing ticket sequence and canonical order linking; no customer dependency.
            if ($order) $this->orderLinks->link($actor,$ticket,$order);
            $this->diagnosis->add($actor,$ticket,[
                'category'=>$input['issue']==='lost'?'lost':'other','symptom'=>$issue,'responsibility'=>'unconfirmed',
            ]);
            // Same ledger and revision contract as the existing manual mail association.
            // No auto-create, no customer changes, and no independent email copy.
            DB::table('mail_business_links')->insert($scope+[
                'object_id'=>$ticket->id,'actor_id'=>$actor->id,'linked_at'=>now(),
            ]);
            $links=$this->mailLinks->run($actor,$mailbox,$message,['op'=>'list']);
            abort_unless(count($links)===1 && (int)$links[0]['id']===(int)$ticket->id,500,'工单关联未能确认。');
            return ['tickets'=>$links,'revision'=>$revision+1,'manualLinksEnabled'=>true,'manualCreateEnabled'=>true];
        },5);
    }
}
