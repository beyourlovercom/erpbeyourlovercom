<?php

namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Customers\Infrastructure\Models\Customer;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\SupportTicketService;
use App\Modules\Support\Application\SupportMailTimeline;
use App\Modules\Support\Application\TicketOS\TicketDiagnosisService;
use App\Modules\Support\Application\TicketOS\TicketOrderLinkService;
use App\Modules\Support\Application\TicketOS\TicketOrderSearch;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class TicketWorkbenchController
{
    private function actor(Request $request, bool $write = false): User
    {
        abort_unless(config('ticket_os.enabled'), 404);
        $user = $request->user();
        abort_unless($user instanceof User && TicketWorkbenchAccess::allows($user)
            && (! $write || $user->can('customers.operate')), 403);
        return $user;
    }

    private function order(Request $request, int $id): Order
    {
        $order = Order::query()->findOrFail($id);
        abort_unless(TicketWorkbenchAccess::orderAllowed($this->actor($request), $order), 404);
        return $order;
    }

    private function ticketRow(SupportTicket $ticket): array
    {
        return [
            'id' => $ticket->id, 'number' => $ticket->ticket_number,
            'subject' => $ticket->subject, 'status' => $ticket->status, 'priority' => $ticket->priority,
            'customer_id' => $ticket->customer_id, 'customer_name' => $ticket->customer?->name,
            'assigned_user_id' => $ticket->assigned_user_id, 'assignee' => $ticket->assignee?->name,
            'opened_at' => $ticket->opened_at?->toIso8601String(),
        ];
    }

    public function index(Request $request): HttpResponse
    {
        $actor = $this->actor($request);
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(CustomerSupportTicketController::STATUSES)],
            'assignee' => ['nullable', 'integer', 'min:1'],
            'order' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([20, 50, 100])],
            'view' => ['nullable', Rule::in(['tickets','mail','settings'])],
            'priority' => ['nullable', Rule::in(CustomerSupportTicketController::PRIORITIES)],
            'category' => ['nullable', Rule::in(TicketDiagnosisService::CATEGORIES)],
            'unbound' => ['nullable', 'boolean'],
            'preview' => ['nullable', 'integer', 'min:1'],
        ]);
        abort_if(in_array($f['view'] ?? '', ['mail', 'settings'], true), 404);
        $order = ! empty($f['order']) ? $this->order($request, (int) $f['order']) : null;
        if ($order?->fulfillment_parent_id) {
            $order = $this->order($request, (int) $order->fulfillment_parent_id);
        }
        $query = SupportTicket::query()->with(['customer:id,name', 'assignee:id,name']);
        if ($order) {
            $query->whereIn('id', TicketOrderSearch::linkedTickets($actor, TicketOrderSearch::visible($actor)->whereKey($order->id)));
        }
        if (filled($f['q'] ?? null)) {
            $search = trim($f['q']);
            $query->where(function ($q) use ($search, $actor): void {
                $q->where('subject', 'like', '%'.$search.'%')->orWhereHas('customer', fn ($c) => $c->where('name', 'like', '%'.$search.'%'));
                if (ltrim($search, '#') !== '') {
                    $q->orWhereIn('id', TicketOrderSearch::linkedTickets($actor, TicketOrderSearch::matching(TicketOrderSearch::visible($actor), $search)));
                }
                if (preg_match('/^TKT-([0-9]+)$/D', $search, $m)) {
                    $q->orWhere(fn ($legacy) => $legacy->where('id', (int) $m[1])->whereNull('public_ticket_number'));
                } elseif (preg_match('/^#?([1-9][0-9]{2,17})$/D', $search, $m)) {
                    $q->orWhere('public_ticket_number', $m[1]);
                }
            });
        }
        if (! empty($f['status'])) $query->where('status', $f['status']);
        if (! empty($f['assignee'])) $query->where('assigned_user_id', $f['assignee']);
        if (!empty($f['priority'])) $query->where('priority',$f['priority']);
        if (!empty($f['category'])) {
            $diagnoses=DB::table('support_ticket_diagnoses as d')
                ->leftJoin('order_items as i','i.id','=','d.order_item_id')
                ->leftJoin('orders as o','o.id','=','i.order_id')
                ->leftJoin('orders as root','root.id','=','o.fulfillment_parent_id')
                ->where('d.category',$f['category'])->where(function($q)use($actor){
                    $q->whereNull('d.order_item_id')->orWhere(function($q)use($actor){
                        $q->whereNull('o.deleted_at')->whereExists(fn($l)=>$l->selectRaw('1')->from('support_ticket_order_links as l')->whereColumn('l.support_ticket_id','d.support_ticket_id')->whereColumn('l.order_id','o.id'))
                            ->where(fn($z)=>$z->where(fn($x)=>$x->whereNull('o.fulfillment_parent_id')->where('o.order_kind','customer'))->orWhere(fn($x)=>$x->whereNotNull('o.fulfillment_parent_id')->where('root.order_kind','customer')->whereNull('root.deleted_at')))
                            ->when(!$actor->can('system.permissions.manage'),fn($z)=>$z->whereNull('o.archived_at')->whereNull('root.archived_at'));
                    });
                })->select('d.support_ticket_id');
            $query->whereIn('id',$diagnoses);
        }
        if (!empty($f['unbound'])) $query->whereNotIn('id',DB::table('support_ticket_order_links')->select('support_ticket_id'));
        $tickets = $query->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 20))->withQueryString();
        // Resolve only this page, retaining the same order visibility as the detail view.
        $links = DB::table('support_ticket_order_links')->whereIn('support_ticket_id', $tickets->getCollection()->modelKeys())
            ->orderBy('order_id')->get(['support_ticket_id','order_id']);
        $visibleOrders = Order::query()->with('fulfillmentParent')
            ->whereIn('id', $links->pluck('order_id')->unique())->get()
            ->filter(fn (Order $o) => TicketWorkbenchAccess::orderAllowed($actor,$o))->keyBy('id');
        $linked = $links->groupBy('support_ticket_id');
        $tickets->through(fn (SupportTicket $t) => [
            ...$this->ticketRow($t),
            'order_numbers' => $linked->get($t->id, collect())->map(fn ($l) => ($o = $visibleOrders->get($l->order_id)) ? TicketOrderSearch::number($o) : null)
                ->filter()->unique()->values()->all(),
            // Exact same authorized page projection; keep stable order identities for read-only quick view.
            'order_previews' => $linked->get($t->id, collect())->map(fn ($l) => $visibleOrders->get($l->order_id))
                ->filter(fn ($o) => $o && filled(TicketOrderSearch::number($o)))->unique('id')
                ->map(fn ($o) => ['id' => (int) $o->id, 'number' => TicketOrderSearch::number($o)])->values()->all(),
        ]);
        $preview=null;
        $previewId=$f['preview']??($tickets->getCollection()->first()['id']??null);
        if (($f['view']??'tickets')==='tickets' && $previewId && $tickets->getCollection()->contains(fn($t)=>(int)$t['id']===(int)$previewId)) {
            $selected=SupportTicket::query()->find((int)$previewId);
            if($selected)$preview=$this->detailData($actor,$selected);
        }
        $response = Inertia::render('Customers/Support/Workbench', [
            'tickets' => $tickets, 'filters' => $f, 'preview'=>$preview, 'actorId'=>$actor->id, 'categories'=>TicketDiagnosisService::CATEGORIES, 'unboundCount'=>SupportTicket::query()->whereNotIn('id',DB::table('support_ticket_order_links')->select('support_ticket_id'))->count(), 'orderContext' => $order ? ['id' => $order->id, 'number' => TicketOrderSearch::number($order), 'customer_id' => $order->customer_id] : null,
            'counts' => SupportTicket::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'users' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'canOperate' => $actor->can('customers.operate'),
            'canViewReports' => TicketOperationsReportController::allows($actor),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    public function show(Request $request, SupportTicket $ticket): HttpResponse
    {
        $response = Inertia::render('Customers/Support/WorkbenchDetail', $this->detailData($this->actor($request), $ticket))->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private function detailData(User $actor,SupportTicket $ticket):array
    {
        $ticket->load(['customer:id,name', 'assignee:id,name']);
        $links = DB::table('support_ticket_order_links')->where('support_ticket_id', $ticket->id)->pluck('order_id');
        $orders = Order::query()->with(['items', 'shipment.warehouse', 'fulfillmentParent'])->whereIn('id', $links)->get()
            ->filter(fn ($o) => TicketWorkbenchAccess::orderAllowed($actor, $o));
        $itemIds = $orders->flatMap(fn ($o) => $o->items->pluck('id'))->all();
        $diagnoses = DB::table('support_ticket_diagnoses')->where('support_ticket_id', $ticket->id)
            ->where(fn ($q) => $q->whereNull('order_item_id')->orWhereIn('order_item_id', $itemIds))->orderByDesc('id')->get();
        return [
            'ticket' => [...$this->ticketRow($ticket), 'description' => $ticket->description],
            'orders' => $orders->map(fn ($o) => [
                'id' => $o->id, 'number' => $o->external_order_number ?: ($o->erp_order_id ?: $o->internal_order_number), 'role' => $o->fulfillment_role,
                'origin_id' => $o->fulfillment_origin_id, 'shipment_id' => $o->shipment?->id, 'warehouse' => $o->shipment?->warehouse?->name,
                'carrier' => $o->shipment?->carrier, 'tracking' => $o->shipment?->tracking_number,
                'items' => $o->items->map(fn ($i) => ['id' => $i->id, 'sku' => $i->sku, 'name' => $i->product_summary, 'quantity' => $i->quantity])->values(),
            ])->values(),
            'diagnoses' => $diagnoses,
            'mailTimeline' => app(SupportMailTimeline::class)->detail($actor, $ticket->id, $links->isNotEmpty() && $orders->count() === $links->unique()->count()),
            'simpleOperationsEnabled' => (bool) config('ticket_os.simple_operations_enabled'),
            'canRegisterLostParcel' => (bool) config('ticket_os.simple_operations_enabled') && $actor->can('logistics.view'),
            'notes' => DB::table('support_ticket_notes')->where('support_ticket_id', $ticket->id)->orderByDesc('id')->get()
                ->map(fn ($note) => (array) $note + ['recordedAt' => $note->created_at
                    ? \Illuminate\Support\Carbon::parse($note->created_at, config('app.timezone', 'UTC'))->timestamp : 0]),
            'categories' => TicketDiagnosisService::CATEGORIES, 'responsibilities' => TicketDiagnosisService::RESPONSIBILITIES,

            'users' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'canOperate' => $actor->can('customers.operate'),
        ];
    }

    private function rules(bool $update = false): array
    {
        return [
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'priority' => ['required', Rule::in(CustomerSupportTicketController::PRIORITIES)],
            'assigned_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->where('is_active', true))],
            ...($update ? ['status' => ['required', Rule::in(CustomerSupportTicketController::STATUSES)]] : []),
        ];
    }

    public function store(Request $request, SupportTicketService $service, TicketOrderLinkService $links): RedirectResponse
    {
        $actor = $this->actor($request, true);
        $data = $request->validate([...$this->rules(),
            'order_id' => ['nullable', 'integer', 'min:1'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'customer_id' => ['prohibited'],
        ]);
        $order = null;
        if (! empty($data['order_id'])) {
            $order = $this->order($request, (int) $data['order_id']);
            abort_if(! empty($data['order_number']) && (int) $this->orderByNumber($actor, $data['order_number'])->id !== (int) $order->id,
                422, '所选订单和填写的订单号不一致。');
        } elseif (!empty($data['order_number'])) {
            $order = $this->orderByNumber($actor, $data['order_number']);
        }
        // New tickets start from the original order; a derivative can still be linked later.
        if ($order?->fulfillment_parent_id) $order = $this->order($request, (int) $order->fulfillment_parent_id);
        abort_if($order?->archived_at !== null, 422, '不能从已归档订单创建工单。');
        unset($data['order_id'], $data['order_number'], $data['customer_id']);
        $data['customer_id'] = $order?->customer_id && Customer::query()->whereKey($order->customer_id)->whereNull('archived_at')->exists()
            ? $order->customer_id : null;

        $ticket = DB::transaction(function () use ($service, $actor, $data, $order, $links) {
            $ticket = $service->create($data, $actor);
            if ($order) $links->link($actor, $ticket, $order);
            return $ticket;
        }, 5);
        return redirect()->route('ticket-os.show', $ticket);
    }

    private function afterWrite(Request $request, SupportTicket $ticket): RedirectResponse
    {
        if (!$request->has('workbench_context')) return redirect()->route('ticket-os.show', $ticket);
        // Only named internal route and supported list filters; never follow a supplied URL.
        $context = $request->input('workbench_context');
        $query = is_array($context) ? array_filter(array_intersect_key($context,
            array_flip(['q','status','assignee','order','per_page','priority','category','unbound','page'])),
            fn ($v) => is_scalar($v) && strlen((string)$v) <= 150) : [];
        return redirect()->route('ticket-os.index', [...$query, 'preview'=>$ticket->id], 303);
    }

    public function update(Request $request, SupportTicket $ticket, SupportTicketService $service): RedirectResponse
    {
        $actor = $this->actor($request, true);
        $service->update($ticket, $request->validate($this->rules(true)), $actor);
        return $this->afterWrite($request, $ticket);
    }

    public function link(Request $request, SupportTicket $ticket, TicketOrderLinkService $service): RedirectResponse
    {
        $actor = $this->actor($request, true);
        $data = $request->validate(['order_number'=>['required_without:order_id','nullable','string','max:100'],'order_id'=>['required_without:order_number','nullable','integer','min:1']]);
        $order = !empty($data['order_id']) ? $this->order($request,(int)$data['order_id']) : $this->orderByNumber($actor,$data['order_number']);
        abort_if(!empty($data['order_id']) && !empty($data['order_number']) && (int)$this->orderByNumber($actor,$data['order_number'])->id !== (int)$order->id,422,'所选订单和订单号不一致。');
        if ($order->fulfillment_parent_id && !DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket->id)->exists()) $order = $this->order($request,(int)$order->fulfillment_parent_id);
        $service->link($actor, $ticket, $order);
        return $this->afterWrite($request, $ticket);
    }

    private function orderByNumber(User $actor, string $raw): Order
    {
        $term = trim($raw);
        $terms = array_values(array_unique([$term, ltrim($term, '#')]));
        abort_if($terms[count($terms) - 1] === '', 422, '请输入完整订单号。');
        $orders = Order::query()->where(fn ($q) => $q->whereIn('external_order_number', $terms)->orWhereIn('erp_order_id', $terms)->orWhereIn('internal_order_number', $terms))
            ->limit(2)->get();
        abort_unless($orders->count() === 1 && TicketWorkbenchAccess::orderAllowed($actor, $orders->first()), 422, '没有找到唯一可访问订单，请核对完整订单号。');
        return $orders->first();
    }

    public function searchOrders(Request $request): HttpResponse
    {
        $actor = $this->actor($request, true);
        $data = $request->validate(['q'=>['required','string','max:100'],'include_children'=>['nullable','boolean']]);
        return response()->json(['orders'=>TicketOrderSearch::candidates($actor,$data['q'],(bool)($data['include_children']??false))])->header('Cache-Control','private, no-store');
    }

    public function diagnose(Request $request, SupportTicket $ticket, TicketDiagnosisService $service): RedirectResponse
    {
        $service->add($this->actor($request, true), $ticket, $request->all());
        return $this->afterWrite($request, $ticket);
    }

    public function note(Request $request, SupportTicket $ticket, TicketDiagnosisService $service): RedirectResponse
    {
        $actor = $this->actor($request, true);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $service->note($actor, $ticket, $data['body']);
        return $this->afterWrite($request, $ticket);
    }

    public function quality(Request $request): Response
    {
        $actor = $this->actor($request);
        // Initial quality overview counts diagnosis events only, not distinct
        // incidents or sales-based failure rates. Exclude out-of-scope order data.
        $rows = DB::table('support_ticket_diagnoses as d')->whereNull('d.order_item_id')
            ->selectRaw('category, responsibility, count(*) as total')->groupBy('category', 'responsibility')->get();
        $productRows = DB::table('support_ticket_diagnoses as d')->join('order_items as i', 'i.id', '=', 'd.order_item_id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')->leftJoin('orders as root', 'root.id', '=', 'o.fulfillment_parent_id')
            ->whereNull('o.deleted_at')->where(fn ($q) => $q->where(fn ($x) => $x->whereNull('o.fulfillment_parent_id')->where('o.order_kind', 'customer'))
                ->orWhere(fn ($x) => $x->whereNotNull('o.fulfillment_parent_id')->where('root.order_kind', 'customer')->whereNull('root.deleted_at')))
            ->when(! $actor->can('system.permissions.manage'), fn ($q) => $q->whereNull('o.archived_at')->whereNull('root.archived_at'))
            ->selectRaw('i.sku, d.category, d.responsibility, count(*) as total')->groupBy('i.sku', 'd.category', 'd.responsibility')->orderByDesc('total')->limit(200)->get();
        return Inertia::render('Customers/Support/WorkbenchQuality', ['rows' => $rows, 'productRows' => $productRows]);
    }
}
