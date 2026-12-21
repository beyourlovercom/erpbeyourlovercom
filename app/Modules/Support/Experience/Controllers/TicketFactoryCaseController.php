<?php

namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderSourceType;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderItem;
use App\Modules\Support\Application\TicketOS\FactoryCaseWorkbook;
use App\Modules\Support\Application\TicketOS\TicketCsv;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TicketFactoryCaseController
{
    private const TABLE = 'support_ticket_factory_cases';
    private const QUALITY_CATEGORIES = ['charging', 'function', 'structure', 'appearance', 'packaging', 'other'];

    public function __construct(private readonly AuditRecorder $audit) {}

    private function actor(Request $request, bool $write = false): User
    {
        abort_unless(config('ticket_os.enabled') && config('ticket_os.simple_operations_enabled'), 404);
        $actor = $request->user();
        abort_unless($actor instanceof User && !DealerAccountAccess::external($actor) && TicketWorkbenchAccess::allows($actor)
            && (!$write || $actor->can('customers.operate')), 403);
        return $actor;
    }

    private function linkedOrder(User $actor, SupportTicket $ticket, int $id, bool $lock = false): Order
    {
        $q = Order::query()->whereKey($id);
        if ($lock) $q->lockForUpdate();
        $order = $q->firstOrFail();
        abort_unless(($ticket->customer_id === null || (int)$ticket->customer_id === (int)$order->customer_id)
            && !$order->fulfillment_parent_id && $order->order_kind === OrderKind::Customer
            && TicketWorkbenchAccess::orderAllowed($actor, $order)
            && DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id)->where('order_id', $id)->exists(), 404);
        return $order;
    }

    public function index(Request $request, SupportTicket $ticket): JsonResponse
    {
        $actor = $this->actor($request);
        $rows = DB::table(self::TABLE)->where('support_ticket_id', $ticket->id)->orderByDesc('id')
            ->get(['id','order_id','diagnosis_id','external_order_number','sku','issue_reason','replacement_quantity','evidence_name','created_at']);
        $orders = Order::query()->whereIn('id', $rows->pluck('order_id')->unique())->get()->keyBy('id');
        $rows = $rows->filter(function ($row) use ($orders, $actor, $ticket) {
            $order = $orders->get($row->order_id);
            return $order && ($ticket->customer_id === null || (int)$ticket->customer_id === (int)$order->customer_id)
                && !$order->fulfillment_parent_id && $order->order_kind === OrderKind::Customer
                && TicketWorkbenchAccess::orderAllowed($actor, $order)
                && DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id)->where('order_id', $row->order_id)->exists();
        })->values();
        $choices = $actor->can('customers.operate') ? $this->choices($actor, $ticket) : [];
        return response()->json(['cases'=>$rows,'choices'=>$choices])->header('Cache-Control','private, no-store');
    }

    private function choices(User $actor, SupportTicket $ticket): array
    {
        $linked = DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket->id)->select('order_id');
        $orders = Order::query()->whereIn('id',$linked)
            ->when($ticket->customer_id !== null,fn ($query) => $query->where('customer_id',$ticket->customer_id))
            ->whereNull('fulfillment_parent_id')->whereNull('archived_at')->where('order_kind',OrderKind::Customer->value)
            ->get()->filter(fn (Order $order) => !$order->isOperationallyArchived()
                && TicketWorkbenchAccess::orderAllowed($actor,$order)
                && trim((string)$order->external_order_number) !== '')->keyBy('id');
        $items = OrderItem::query()->whereIn('order_id',$orders->keys())->get(['id','order_id','sku'])->keyBy('id');
        return DB::table('support_ticket_diagnoses')->where('support_ticket_id',$ticket->id)
            ->whereIn('category',self::QUALITY_CATEGORIES)->whereIn('responsibility',['factory','unconfirmed'])
            ->whereIn('order_item_id',$items->keys())->whereNotIn('id',DB::table(self::TABLE)
                ->where('support_ticket_id',$ticket->id)->select('diagnosis_id'))->orderByDesc('id')
            ->get(['id','order_item_id','root_cause','symptom'])->map(function ($diagnosis) use ($items,$orders) {
                $item = $items->get($diagnosis->order_item_id);
                $sku = trim((string)$item->sku);
                $reason = $this->issueReason($diagnosis);
                if ($sku === '' || $reason === '') return null;
                return ['diagnosis_id'=>(int)$diagnosis->id,
                    'external_order_number'=>trim((string)$orders->get($item->order_id)->external_order_number),
                    'sku'=>$sku,'issue_reason'=>$reason];
            })->filter()->values()->all();
    }

    private function issueReason(object $diagnosis): string
    {
        return trim((string)$diagnosis->root_cause) ?: trim((string)$diagnosis->symptom);
    }

    public function store(Request $request, SupportTicket $ticket): JsonResponse
    {
        $actor = $this->actor($request, true);
        $data = $request->validate([
            'diagnosis_id' => ['required','integer','min:1'],
            'replacement_quantity' => ['required','integer','min:1'],
            'evidence' => ['required','file','mimes:jpg,jpeg,png,webp,pdf,mp4,mov','max:10240'],
        ]);
        $file = $request->file('evidence');
        $hash = hash_file('sha256', $file->getRealPath());
        abort_unless(is_string($hash), 422, '无法读取证据文件。');
        $name = Str::limit(preg_replace('/[[:cntrl:]]/u', '', basename(str_replace('\\','/',$file->getClientOriginalName()))) ?: 'evidence', 180, '');

        $disk = Storage::disk('local');
        $written = null;
        try {
            $result = DB::transaction(function () use ($actor,$ticket,$data,$file,$hash,$name,$disk,&$written): array {
                $ticket = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
                $diagnosis = DB::table('support_ticket_diagnoses')->where('support_ticket_id',$ticket->id)
                    ->where('id',$data['diagnosis_id'])->lockForUpdate()->first();
                abort_unless($diagnosis && $diagnosis->order_item_id, 422, '请选择此工单已绑定原始商品的诊断记录。');
                abort_unless(in_array($diagnosis->category, self::QUALITY_CATEGORIES, true)
                    && in_array($diagnosis->responsibility, ['factory','unconfirmed'], true), 422, '仅产品问题可登记中国工厂补产品。');
                $item = OrderItem::query()->findOrFail($diagnosis->order_item_id);
                $order = $this->linkedOrder($actor,$ticket,(int)$item->order_id,true);
                abort_if($order->archived_at !== null || $order->isOperationallyArchived(), 409, '归档订单不可追加备注。');
                $item = OrderItem::query()->where('order_id',$order->id)->lockForUpdate()->findOrFail($item->id);
                $existing = DB::table(self::TABLE)->where('diagnosis_id',$diagnosis->id)->first();
                if ($existing) {
                    abort_unless((int)$existing->replacement_quantity === (int)$data['replacement_quantity']
                        && hash_equals($existing->evidence_sha256,$hash),409,'此诊断已经登记，不可重复追加订单备注。');
                    return ['id'=>(int)$existing->id,'created'=>false];
                }
                $external = trim((string)$order->external_order_number);
                $sku = trim((string)$item->sku);
                $reason = $this->issueReason($diagnosis);
                abort_if($external === '' || $sku === '' || $reason === '', 422, '客户订单号、SKU 和工单问题描述均不能为空。');
                $quantity = (int)$data['replacement_quantity'];
                $prior = (int)DB::table(self::TABLE)->where('order_item_id',$item->id)->sum('replacement_quantity');
                abort_if($quantity > (int)$item->quantity-$prior
                    || ($diagnosis->verified_defective_units !== null && $quantity > (int)$diagnosis->verified_defective_units), 422, '补产品数量不能超过已核实故障件数或原订单剩余可登记件数。');
                $written = $disk->putFileAs('ticket-os/factory-evidence',$file,(string)Str::uuid());
                abort_unless(is_string($written), 503, '证据保存失败，请重试。');
                $body = sprintf('【中国工厂补产品】客户订单 %s · SKU %s × %d · 工单 %s：%s',
                    $external,$sku,$quantity,$ticket->ticket_number,$reason);
                $entry = $order->noteEntries()->create(['author_user_id'=>$actor->id,'author_name'=>$actor->name,'body'=>$body]);
                $id = DB::table(self::TABLE)->insertGetId([
                    'support_ticket_id'=>$ticket->id,'order_id'=>$order->id,'order_item_id'=>$item->id,'diagnosis_id'=>$diagnosis->id,
                    'external_order_number'=>$external,'sku'=>$sku,'issue_reason'=>$reason,'replacement_quantity'=>$quantity,
                    'evidence_path'=>$written,'evidence_name'=>$name,'evidence_sha256'=>$hash,'order_note_entry_id'=>$entry->id,
                    'created_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now(),
                ]);
                $auditActor = AuditActor::user($actor,AuditSource::Web);
                $this->audit->record($auditActor,'order.note_appended',Order::class,$order->id,
                    after:['note_entry_id'=>$entry->id,'body'=>$body],reason:'ticket_os.factory_replacement');
                $this->audit->record($auditActor,'support_ticket.factory_replacement_recorded',SupportTicket::class,$ticket->id,
                    after:['case_id'=>$id,'order_id'=>$order->id,'order_item_id'=>$item->id,'order_note_entry_id'=>$entry->id],
                    reason:'ticket_os.factory_replacement');
                return ['id'=>(int)$id,'created'=>true];
            });
        } catch (\Throwable $e) {
            if (is_string($written)) $disk->delete($written);
            throw $e;
        }
        return response()->json($result,$result['created'] ? 201 : 200)->header('Cache-Control','private, no-store');
    }

    public function export(Request $request, SupportTicket $ticket, int $case, FactoryCaseWorkbook $workbook): StreamedResponse
    {
        $actor = $this->actor($request);
        $record = DB::table(self::TABLE)->where('support_ticket_id',$ticket->id)->where('id',$case)
            ->firstOrFail(['order_id','order_item_id','diagnosis_id','created_at','external_order_number','sku','replacement_quantity']);
        $order = $this->linkedOrder($actor,$ticket,(int)$record->order_id);
        $item = OrderItem::query()->where('order_id',$order->id)->findOrFail($record->order_item_id);
        $category = DB::table('support_ticket_diagnoses')->where('support_ticket_id',$ticket->id)
            ->where('order_item_id',$item->id)->where('id',$record->diagnosis_id)->value('category');
        abort_if($category === null,404);
        $payload = $request->validate(['factory_details'=>['nullable','string','max:240']]);
        $details = trim((string)($payload['factory_details'] ?? ''));
        if (preg_match('~https?://|www[.]|\b[^\s@]+@[^\s@]+[.][^\s@]+|\d(?:[ .()-]*\d){6,}~iu',$details)) {
            throw ValidationException::withMessages(['factory_details'=>'请移除网址、邮箱或电话号码等不应交给工厂的信息。']);
        }
        if ($details === '') {
            $details = match ($category) {
                'charging'=>'充电故障','function'=>'功能失效','structure'=>'结构问题',
                'appearance'=>'外观问题','packaging'=>'包装问题',default=>'其他产品问题',
            };
        }
        $platform = match ($order->source_type) {
            OrderSourceType::WooCommerce=>'WooCommerce',
            OrderSourceType::Website=>'网站',
            OrderSourceType::Manual,OrderSourceType::ManualOther=>'手工登记',
            OrderSourceType::Collaboration=>'合作订单',
            default=>'',
        };
        // The purchaser's free text and raw diagnosis/evidence never leave the ERP.
        $product = trim((string)($item->sourceProduct?->name ?? $item->product?->name ?? '')) ?: $record->sku;
        $date = CarbonImmutable::parse($record->created_at,'UTC')->setTimezone('Asia/Shanghai')->format('Y-m-d');
        $book = $workbook->build($date,$platform,$record->external_order_number,$product,$record->sku,(int)$record->replacement_quantity,$details);
        return response()->streamDownload(static function () use ($book): void {
            try { (new Xlsx($book))->save('php://output'); }
            finally { $book->disconnectWorksheets(); }
        },'factory-after-sales.xlsx',[
            'Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
        ]);
    }


    /** Export only the responsible factory's safe, existing records; never raw case notes or customer files. */
    public function csvAll(Request $request): StreamedResponse { return $this->csv($request); }

    public function csv(Request $request, ?SupportTicket $ticket = null): StreamedResponse
    {
        $actor = $this->actor($request);
        // Global report uses the same analysis permission as the existing weekly/monthly report.
        if ($ticket === null) abort_unless(TicketOperationsReportController::allows($actor),403);
        $range = TicketCsv::periodBounds($request);
        $rows = DB::table(self::TABLE.' as c')->join('support_tickets as t','t.id','=','c.support_ticket_id')
            ->join('orders as o','o.id','=','c.order_id')->join('order_items as item','item.id','=','c.order_item_id')
            ->join('support_ticket_diagnoses as d','d.id','=','c.diagnosis_id')
            ->whereColumn('d.support_ticket_id','t.id')->whereColumn('d.order_item_id','item.id')->whereColumn('item.order_id','o.id')
            ->where(fn ($q)=>$q->whereNull('t.customer_id')->orWhereColumn('t.customer_id','o.customer_id'))
            ->whereNull('o.deleted_at')->whereNull('o.fulfillment_parent_id')->where('o.order_kind',OrderKind::Customer->value)
            ->whereExists(fn ($q)=>$q->selectRaw('1')->from('support_ticket_order_links as l')
                ->whereColumn('l.support_ticket_id','t.id')->whereColumn('l.order_id','o.id'))
            ->when(!$actor->can('system.permissions.manage'),fn($q)=>$q->whereNull('o.archived_at')
                ->whereNotExists(fn($c)=>$c->selectRaw('1')->from('customers as customer')->whereColumn('customer.id','t.customer_id')->whereNotNull('customer.archived_at')))
            ->when($ticket !== null,fn($q)=>$q->where('t.id',$ticket->id))
            ->when($range !== null,fn($q)=>$q->where('c.created_at','>=',$range[0])->where('c.created_at','<',$range[1]))
            ->orderBy('c.id')->get(['c.id','t.id as ticket_id','t.public_ticket_number','c.order_id','c.external_order_number','c.sku',
                'c.evidence_name','c.created_at','c.replacement_quantity','d.verified_defective_units','d.category','d.responsibility']);
        $export = [];
        $categories = ['charging'=>'充电故障','function'=>'功能失效','structure'=>'结构问题','appearance'=>'外观问题','packaging'=>'包装问题'];
        foreach ($rows->groupBy(fn($r)=>json_encode([$r->ticket_id,$r->order_id,$r->sku])) as $group) {
            $r=$group->first();
            $verified=$group->filter(fn($row)=>$row->verified_defective_units !== null);
            // Quantity recorded as requested replacement is not actual proven failure or compensated quantity.
            // Missing compensation evidence remains blank, not zero.
            $qty=$verified->count() === $group->count() ? (int)$verified->sum('verified_defective_units') : '';
            $evidence=$group->map(function($row){
                // Original filenames may contain customer identity. Use the existing record identifier plus actual safe extension.
                $ext=strtolower(pathinfo($row->evidence_name,PATHINFO_EXTENSION));
                return '证据登记#'.$row->id.(in_array($ext,['jpg','jpeg','png','webp','pdf','mp4','mov'],true)?' ('.$ext.')':'');
            })->implode('；');
            $reasons=$group->map(fn($row)=>$categories[$row->category]??'其他产品问题')->unique()->implode('；');
            $factory=$group->every(fn($row)=>$row->responsibility==='factory')?'工厂（未登记名称）':'';
            $registered=$group->map(fn($row)=>CarbonImmutable::parse($row->created_at,'UTC')->setTimezone('Asia/Shanghai')->format('Y-m-d'))->unique()->implode('；');
            $export[]=[
                $r->public_ticket_number!==null?'#'.$r->public_ticket_number:'TKT-'.str_pad((string)$r->ticket_id,8,'0',STR_PAD_LEFT),
                $r->external_order_number,$r->sku,$reasons,$qty,$evidence,$factory,'','','',$registered,'','',
            ];
        }
        return TicketCsv::download('factory-quality'.($ticket?'-'.$ticket->ticket_number:($range?'-'.$range[2]:'')).'.csv',
            ['工单编号','官网订单号','SKU','质量问题原因','故障数量（件）','证据文件','责任工厂','已补偿数量（件）','待补偿数量（件）','赔偿进度','登记日期','赔偿完结日期','备注'],$export);
    }

    public function evidence(Request $request, SupportTicket $ticket, int $case): StreamedResponse
    {
        $actor = $this->actor($request);
        $record = DB::table(self::TABLE)->where('support_ticket_id',$ticket->id)->where('id',$case)->firstOrFail();
        $this->linkedOrder($actor,$ticket,(int)$record->order_id);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($record->evidence_path),404);
        $actual = hash_file('sha256',$disk->path($record->evidence_path));
        abort_unless(is_string($actual) && hash_equals($record->evidence_sha256,$actual),409);
        return $disk->download($record->evidence_path,$record->evidence_name,[
            'Content-Type'=>'application/octet-stream','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
        ]);
    }
}
