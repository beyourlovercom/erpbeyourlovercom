<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Identity\Application\DealerWorkspaceRegistry;
use App\Modules\Orders\Application\ChunyiMonthlySettlement;
use App\Modules\Orders\Application\ChunyiSettlementWorkbook;
use App\Modules\Orders\Application\ChunyiWorkspaceAccess as Access;
use App\Modules\Orders\Application\ChunyiWorkspaceIntake;
use App\Modules\Orders\Application\ChunyiWorkspaceInventory;
use App\Modules\Orders\Application\ChunyiWorkspaceQuote;
use App\Modules\Orders\Application\DealerWoo\DealerWooBridge;
use App\Modules\Orders\Application\DealerLingxing\DealerLingxingBridge;
use App\Modules\Orders\Application\OrderOmsAvailability;
use App\Modules\Orders\Application\OrderOmsBatchImport;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Support\Countries\CountryStandard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class ChunyiWorkspaceController
{
    public function __construct(private readonly ChunyiWorkspaceQuote $quotes, private readonly ChunyiWorkspaceIntake $intake, private readonly OrderService $orders) {}

    private function workspace(): array
    {
        $w = DealerWorkspaceRegistry::get(DealerWorkspaceRegistry::requestKey());

        return ['key' => $w['key'], 'name' => $w['name'], 'prefix' => $w['prefix'], 'base' => '/orders/collaboration/'.$w['key']];
    }

    private function mtzn(): bool
    {
        return DealerWorkspaceRegistry::requestKey() === 'mtzn';
    }

    private function access(Request $r, bool $write = false): void
    {
        Access::authorize($r->user());
        if ($this->mtzn() && ! Access::external($r->user())) {
            abort_unless($this->quotes->canViewInternal($r->user()), 403);
        }
        if (! Access::external($r->user()) && $write) {
            abort_unless(OrderOmsAvailability::import($r->user()), 403);
        }
        if (Access::external($r->user()) || $write) {
            abort_unless(! app()->environment('production') || config('chunyi_workspace.enabled'), 404);
        }
    }

    private function nav(Request $r): array
    {
        $external = Access::external($r->user());

        return ['workspace' => $this->workspace(), 'canImport' => $external || OrderOmsAvailability::import($r->user()), 'canPrice' => $external || $this->quotes->canViewInternal($r->user()), 'canAccounting' => $external || $r->user()->can('accounting.view')];
    }

    public function order(Request $r)
    {
        $this->access($r);
        if (! $this->mtzn() && ! Access::external($r->user())) {
            return app(OrderController::class)->index($r);
        }
        $d = $r->validate(['view_state' => 'nullable|in:all,pending,shipped', 'search' => 'nullable|string|max:80', 'per_page' => 'nullable|in:20,50,100', 'sort' => 'nullable|in:date,order_number,status', 'direction' => 'nullable|in:asc,desc']);
        $p = Access::partner();
        $filters = ['collaboration_scope' => true, 'collaboration_partner_filter' => (string) $p->id, 'search' => $d['search'] ?? '', 'oms_numeric_contains' => true, 'oms_sort' => $d['sort'] ?? 'date', 'oms_direction' => $d['direction'] ?? 'desc', 'chunyi_view_state' => $d['view_state'] ?? 'all'];
        $list = $this->orders->list($filters, (int) ($d['per_page'] ?? 50));
        $base = Order::query()->eligibleForOperations()->where('collaboration_partner_id', $p->id)->whereNull('fulfillment_parent_id')->where('order_kind', '!=', 'fulfillment_derived');
        $counts = ['all' => (clone $base)->count(), 'pending' => (clone $base)->where('order_status', 'pending_shipment')->count(), 'shipped' => (clone $base)->whereIn('order_status', ['shipped', 'completed', 'completed_delivered'])->count()];

        return Inertia::render('Orders/ChunyiWorkspace', ['tab' => 'order', 'orders' => $list->through(fn ($o) => $this->row($o))->toArray(), 'counts' => $counts, 'filters' => $d, 'external' => Access::external($r->user()), ...$this->nav($r)]);
    }

    private function row($o): array
    {
        $segments = $o->originalFulfillmentChildren->isNotEmpty() ? $o->originalFulfillmentChildren : collect([$o]);

        return ['id' => $o->id, 'editable' => $o->order_status->value === 'pending_shipment' && ! $o->shipment && ! $o->fulfillmentAllocation && $o->originalFulfillmentChildren->isEmpty() && (blank($o->routing_warehouse_code) || $o->routing_warehouse_code === 'UNASSIGNED'), 'order_number' => $o->erp_order_id, 'external_number' => $o->external_order_number, 'date' => $o->order_date?->toDateString(),
            'sku' => $o->items->map(fn ($i) => ($i->source_sku ?: $i->sku).' × '.$i->quantity)->implode(' / '),
            'recipient' => $o->address?->recipient_name, 'country' => $o->address?->country, 'status' => $o->order_status->value,
            'warehouse' => $segments->map(fn ($s) => $s->shipment?->warehouse?->code)->filter()->unique()->implode(' / '),
            'tracking' => $segments->map(fn ($s) => $s->shipment?->tracking_number)->filter()->unique()->implode(' / '),
            'carrier' => $segments->map(fn ($s) => $s->shipment?->carrier)->filter()->unique()->implode(' / ')];
    }

    public function export(Request $r)
    {
        $this->access($r);
        if (! $this->mtzn() && ! Access::external($r->user())) {
            return app(OrderController::class)->export($r);
        }
        $d = $r->validate(['view_state' => 'nullable|in:all,pending,shipped', 'search' => 'nullable|string|max:80']);
        $filters = ['collaboration_scope' => true, 'collaboration_partner_filter' => (string) Access::partner()->id, 'search' => $d['search'] ?? '', 'oms_numeric_contains' => true, 'chunyi_view_state' => $d['view_state'] ?? 'all'];

        return response()->streamDownload(function () use ($filters) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ERP订单号', '来源订单号', '日期', 'SKU', '收件人', '国家', '状态', '仓库', '物流单号', '物流商']);
            foreach ($this->orders->exportBatched($filters) as $o) {
                $row = $this->row($o);
                unset($row['id'],$row['editable']);
                fputcsv($out, array_map(fn ($v) => preg_match('/^\s*[=+@-]/u', (string) $v) ? "'".$v : (string) $v, $row));
            }
            fclose($out);
        }, $this->workspace()['prefix'].'-orders.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private,no-store']);
    }

    public function inventory(Request $r)
    {
        $this->access($r);
        if (! Access::external($r->user())) {
            abort_unless($this->quotes->canViewInternal($r->user()), 403);
        }
        $report = app(ChunyiWorkspaceInventory::class)->current();

        return Inertia::render('Orders/ChunyiWorkspace', ['tab' => 'inventory', 'stockReport' => $report, 'external' => Access::external($r->user()), ...$this->nav($r)])
            ->toResponse($r)->header('Cache-Control', 'private, no-store');
    }

    public function price(Request $r)
    {
        $this->access($r);
        if (! Access::external($r->user())) {
            abort_unless($this->quotes->canViewInternal($r->user()), 403);
        }

        return Inertia::render('Orders/ChunyiWorkspace', ['tab' => 'price', 'quote' => $this->quotes->current(), 'external' => Access::external($r->user()), ...$this->nav($r)]);
    }

    public function import(Request $r)
    {
        $this->access($r, true);

        return Inertia::render('Orders/ChunyiWorkspace', ['tab' => 'import', 'wooConnection' => $this->mtzn() ? app(DealerWooBridge::class)->descriptor() : null, 'canConfigureWoo' => $this->mtzn() && DealerWooBridge::canConfigure($r->user()), 'quote' => $this->quotes->current(), 'external' => Access::external($r->user()), ...$this->nav($r)]);
    }

    public function guide(Request $r)
    {
        $this->access($r);
        abort_unless($this->mtzn(), 403);

        return Inertia::render('Orders/MtznDealerGuide', ['canConfigureWoo' => DealerWooBridge::canConfigure($r->user()), 'external' => Access::external($r->user()), ...$this->nav($r)])
            ->toResponse($r)->header('Cache-Control', 'private,no-store');
    }

    public function settings(Request $r)
    {
        $this->access($r, true);
        abort_unless(DealerWooBridge::canConfigure($r->user()), 403);

        if (! $this->mtzn()) {
            return Inertia::render('Orders/DealerLingxingSettings', ['lingxingConnection' => app(DealerLingxingBridge::class)->descriptor(), 'external' => Access::external($r->user()), ...$this->nav($r)])
                ->toResponse($r)->header('Cache-Control', 'private,no-store');
        }

        return Inertia::render('Orders/DealerWooSettings', ['lingxingConnection' => null, 'wooConnection' => app(DealerWooBridge::class)->descriptor(), 'external' => Access::external($r->user()), ...$this->nav($r)])
            ->toResponse($r)->header('Cache-Control', 'private,no-store');
    }

    public function lingxingConfigure(Request $r)
    {
        $this->access($r, true);
        abort_unless(! $this->mtzn() && DealerWooBridge::canConfigure($r->user()), 403);
        abort_unless($r->expectsJson(), 406);
        $d = $r->validate(['app_id' => 'required|string|max:256', 'app_secret' => 'required|string|max:2048', 'consent' => 'required|accepted']);

        return response()->json(app(DealerLingxingBridge::class)->configure($d, $r->user()))->header('Cache-Control', 'private,no-store');
    }

    public function lingxingTest(Request $r)
    {
        $this->access($r, true);
        abort_unless(! $this->mtzn() && DealerWooBridge::canConfigure($r->user()), 403);
        abort_unless($r->expectsJson(), 406);
        $bridge = app(DealerLingxingBridge::class);
        $bridge->accessToken(true);

        return response()->json($bridge->descriptor())->header('Cache-Control', 'private,no-store');
    }

    public function wooTest(Request $r)
    {
        $this->access($r, true);
        abort_unless($this->mtzn(), 403);
        abort_unless(DealerWooBridge::canConfigure($r->user()), 403);
        abort_unless($r->expectsJson(), 406);
        $d = $r->validate(['url' => 'required|string|max:260', 'consumer_key' => 'nullable|required_with:consumer_secret|regex:/^ck_[a-f0-9]{40}$/i', 'consumer_secret' => 'nullable|required_with:consumer_key|regex:/^cs_[a-f0-9]{40}$/i']);

        return response()->json(app(DealerWooBridge::class)->testConnection($d, $r->user()))->header('Cache-Control', 'private,no-store');
    }

    public function wooConfigure(Request $r)
    {
        $this->access($r, true);
        abort_unless($this->mtzn(), 403);
        abort_unless(DealerWooBridge::canConfigure($r->user()), 403);
        abort_unless($r->expectsJson(), 406);
        $d = $r->validate(['url' => 'required|string|max:260', 'consumer_key' => 'nullable|required_with:consumer_secret|regex:/^ck_[a-f0-9]{40}$/i', 'consumer_secret' => 'nullable|required_with:consumer_key|regex:/^cs_[a-f0-9]{40}$/i', 'enabled' => 'required|boolean']);

        return response()->json(app(DealerWooBridge::class)->configure($d, $r->user()))->header('Cache-Control', 'private,no-store');
    }

    public function wooList(Request $r)
    {
        $this->access($r, true);
        abort_unless($this->mtzn(), 403);
        $d = $r->validate(['page' => 'nullable|integer|min:1|max:10000', 'status' => 'nullable|in:all,pending,approved,rejected']);

        return response()->json(app(DealerWooBridge::class)->listing((int) ($d['page'] ?? 1), $d['status'] ?? 'all'))->header('Cache-Control', 'private,no-store');
    }

    public function wooSync(Request $r)
    {
        $this->access($r, true);
        abort_unless($this->mtzn(), 403);
        $d = $r->validate(['page' => 'nullable|integer|min:1|max:100']);

        return response()->json(app(DealerWooBridge::class)->synchronize((int) ($d['page'] ?? 1), $r->user()))->header('Cache-Control', 'private,no-store');
    }

    public function wooDecision(Request $r)
    {
        $this->access($r, true);
        abort_unless($this->mtzn(), 403);
        $d = $r->validate(['id' => 'required|integer|min:1', 'decision' => 'required|in:approve,reject']);

        return response()->json(app(DealerWooBridge::class)->decision((int) $d['id'], $d['decision'], $r->user()))->header('Cache-Control', 'private,no-store');
    }

    public function template(Request $r)
    {
        $this->access($r, true);

        return response(app(OrderOmsBatchImport::class)->template(), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="'.$this->workspace()['prefix'].'-Order-Template.xlsx"', 'Cache-Control' => 'private,no-store']);
    }

    private function input(Request $r): array
    {
        $d = $r->validate(['file' => 'nullable|file|extensions:xlsx,txt,tsv,csv|max:5120', 'format' => 'nullable|in:standard,amazon_fbm', 'rows' => 'nullable|array|min:1|max:2000', 'rows.*' => 'array', 'rows.*.*' => 'nullable|string|max:5000', 'token' => 'nullable|string|max:8000']);
        if ($r->hasFile('file')) {
            abort_if(isset($d['rows']), 422);
            try {
                return $this->intake->read($r->file('file'), $d['format'] ?? 'standard');
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['file' => $e->getMessage()]);
            }
        }

        // Amazon item evidence must originate in the parser, never an arbitrary paste field.
        return array_map(fn ($row) => array_intersect_key($row, array_flip(OrderOmsBatchImport::FIELDS)), $d['rows'] ?? []);
    }

    public function preview(Request $r)
    {
        $this->access($r, true);

        return response()->json($this->intake->run($this->input($r), $r->user()));
    }

    public function confirm(Request $r)
    {
        $this->access($r, true);
        $d = $r->validate(['token' => 'required|string|max:8000', 'confirmed' => 'accepted']);

        return response()->json($this->intake->run($this->input($r), $r->user(), $d['token']));
    }

    private function editableOrder(int $id): Order
    {
        $o = Order::query()->eligibleForOperations()->where('collaboration_partner_id', Access::partner()->id)->whereNull('fulfillment_parent_id')->whereKey($id)->lockForUpdate()->firstOrFail();
        abort_unless($o->order_status->value === 'pending_shipment' && ! $o->shipment()->exists() && ! $o->fulfillmentAllocation()->exists() && ! $o->originalFulfillmentChildren()->exists() && (blank($o->routing_warehouse_code) || $o->routing_warehouse_code === 'UNASSIGNED') && ! DB::table('shipout_dispatch_attempts')->where('order_id', $id)->exists(), 409, '订单已进入履约，联系 ERP 内部人员修改。');

        return $o;
    }

    public function edit(Request $r, int $order)
    {
        $this->access($r, true);
        if (! Access::external($r->user())) {
            abort_unless($r->user()->can('orders.edit'), 403);
        }

        return DB::transaction(function () use ($order) {
            $o = $this->editableOrder($order);

            return response()->json(['id' => $o->id, 'erp_order_id' => $o->erp_order_id, 'address' => $o->address?->only(['recipient_name', 'phone', 'country', 'province_state', 'city', 'address_line_1', 'address_line_2', 'postal_code', 'email']) ?? [], 'order_note' => $o->order_note]);
        });
    }

    public function update(Request $r, int $order)
    {
        $this->access($r, true);
        if (! Access::external($r->user())) {
            abort_unless($r->user()->can('orders.edit'), 403);
        }
        $d = $r->validate(['recipient_name' => 'required|string|max:255', 'phone' => 'required|string|max:64', 'country' => 'required|string|max:128', 'province_state' => 'required|string|max:128', 'city' => 'required|string|max:128', 'address_line_1' => 'required|string|max:255', 'address_line_2' => 'nullable|string|max:255', 'postal_code' => 'nullable|string|max:32', 'email' => 'nullable|email|max:255', 'order_note' => 'nullable|string|max:5000', 'reason' => 'required|string|min:3|max:500']);
        $d['country'] = CountryStandard::resolve($d['country']) ?? throw ValidationException::withMessages(['country' => '国家无法识别。']);

        return DB::transaction(function () use ($r, $order, $d) {
            $o = $this->editableOrder($order);
            $reason = $d['reason'];
            unset($d['reason']);
            $this->orders->update($o, $d, null, $r->user(), $reason);

            return response()->json(['id' => $o->id]);
        }, 3);
    }

    private function finance(Request $r, bool $export = false)
    {
        $this->access($r);
        $d = $r->validate(['month' => 'nullable|date_format:Y-m', 'timezone' => 'nullable|in:UTC,Asia/Shanghai']);
        $report = app(ChunyiMonthlySettlement::class)->report($d['month'] ?? now('UTC')->subMonthNoOverflow()->format('Y-m'), $d['timezone'] ?? 'UTC', 1200, 100, $export, $this->mtzn() ? 'MTZN' : 'CHUNYI');
        // Customer projection: never expose internal handling, provider invoice IDs or financial audit notes.
        foreach ($report['rows'] as &$row) {
            $row['bill_evidence'] = null;
            $row['api_evidence'] = null;
            $row['bill_reference'] = null;
            $row['provider_reference'] = null;
            $row['operation_revision'] = null;
        }unset($row);
        foreach ($report['review'] as &$row) {
            $row['reason'] = '费用或履约凭证待内部复核，未计入试算。';
        }unset($row);

        return $report;
    }

    public function accounting(Request $r)
    {
        $this->access($r);
        if (! Access::external($r->user())) {
            abort_unless($r->user()->can('accounting.view'), 403);
            if (! $this->mtzn()) {
                return app(ChunyiAccountingController::class)->index($r);
            }
        }

        return Inertia::render('Orders/ChunyiWorkspace', ['tab' => 'accounting', 'report' => $this->finance($r), 'external' => Access::external($r->user()), ...$this->nav($r)]);
    }

    public function accountingExport(Request $r)
    {
        $this->access($r);
        if (! Access::external($r->user())) {
            abort_unless($r->user()->can('accounting.view'), 403);

            if (! $this->mtzn()) {
                return app(ChunyiAccountingController::class)->export($r);
            }
        }

        $report = $this->finance($r, true);

        return $this->mtzn() ? app(ChunyiSettlementWorkbook::class)->downloadGoodsReview($report, $this->workspace()['prefix']) : app(ChunyiSettlementWorkbook::class)->download($report);
    }
}
