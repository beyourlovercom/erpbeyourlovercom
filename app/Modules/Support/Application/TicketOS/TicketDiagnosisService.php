<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\OrderItem;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class TicketDiagnosisService
{
    public const CATEGORIES = ['charging', 'function', 'structure', 'appearance', 'packaging', 'wrong_item', 'missing_item', 'lost', 'transport_damage', 'usage', 'other'];
    public const RESPONSIBILITIES = ['unconfirmed', 'factory', 'warehouse', 'carrier', 'operations', 'customer', 'other'];

    public function __construct(private readonly AuditRecorder $audit) {}

    public function add(User $actor, SupportTicket $ticket, array $input): int
    {
        abort_unless(TicketWorkbenchAccess::allows($actor) && $actor->can('customers.operate'), 403);
        $data = Validator::make($input, [
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'symptom' => ['required', 'string', 'max:255'],
            'root_cause' => ['nullable', 'string', 'max:255'],
            'responsibility' => ['required', Rule::in(self::RESPONSIBILITIES)],
            'evidence_reference' => ['nullable', 'string', 'max:4000'],
            'order_item_id' => ['nullable', 'integer', 'exists:order_items,id'],
            'verified_defective_units' => ['nullable','integer','min:0'],
        ])->validate();

        if ($data['responsibility'] !== 'unconfirmed') {
            abort_if(blank($data['root_cause'] ?? null) || blank($data['evidence_reference'] ?? null), 422, '确认责任前必须登记根因及证据。');
        }

        $quantity=$data['verified_defective_units']??null;
        abort_if($quantity!==null&&($data['responsibility']!=='factory'||!in_array($data['category'],['charging','function','structure','appearance','packaging'],true)||empty($data['order_item_id'])),422,'仅已确认工厂质量且绑定原始商品行可登记故障件数。');
        return DB::transaction(function () use ($actor, $ticket, $data,$quantity): int {
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            if (! empty($data['order_item_id'])) {
                $item = OrderItem::query()->with('order')->findOrFail($data['order_item_id']);
                abort_unless($item->order && TicketWorkbenchAccess::orderAllowed($actor, $item->order)
                    && DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id)->where('order_id', $item->order_id)->exists(), 422, '商品必须来自已关联且有权访问的订单。');
                if($quantity!==null){
                    $item=OrderItem::query()->lockForUpdate()->findOrFail($item->id);
                    abort_unless($item->order && $item->order->fulfillment_parent_id === null, 422, '补发商品不得作为销售分母。');
                    // Serialize every ticket claiming this source item. The locking read sees
                    // completed competing writes even under a repeatable-read transaction.
                    $verified = (int) DB::table('support_ticket_diagnoses')
                        ->where('order_item_id', $item->id)->whereNotNull('verified_defective_units')
                        ->lockForUpdate()->pluck('verified_defective_units')->sum();
                    abort_if((int) $quantity > max(0, (int) $item->quantity - $verified), 422, '本次新增故障件数与已登记件数合计不能超过原始购买件数。');
                }
            }
            abort_if(DB::table('support_ticket_diagnoses')->where('support_ticket_id', $ticket->id)->count() >= 100, 422, '单工单归因记录已达上限，请使用关联工单。');
            $id = DB::table('support_ticket_diagnoses')->insertGetId([...$data, 'support_ticket_id' => $ticket->id, 'recorded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'support_ticket.diagnosis_added', SupportTicket::class, $ticket->id,
                after: ['diagnosis_id' => $id, 'category' => $data['category'], 'responsibility' => $data['responsibility'],'verified_defective_units'=>$quantity], reason: 'ticket_os.manual_diagnosis');
            return (int) $id;
        });
    }

    public function note(User $actor, SupportTicket $ticket, string $body): int
    {
        abort_unless(TicketWorkbenchAccess::allows($actor) && $actor->can('customers.operate'), 403);
        $body = trim($body);
        abort_if($body === '' || mb_strlen($body) > 4000, 422, '内部备注不能为空或超过4000字。');
        return DB::transaction(function () use ($actor, $ticket, $body): int {
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            abort_if(DB::table('support_ticket_notes')->where('support_ticket_id', $ticket->id)->count() >= 200, 422, '备注已达上限，请使用关联工单。');
            $id = DB::table('support_ticket_notes')->insertGetId(['support_ticket_id' => $ticket->id, 'recorded_by' => $actor->id, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'support_ticket.note_added', SupportTicket::class, $ticket->id, after: ['note_id' => $id], reason: 'ticket_os.internal_note');
            return (int) $id;
        });
    }
}
