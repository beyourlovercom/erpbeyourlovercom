<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Orders\Application\ChunyiBillArchive;
use App\Modules\Orders\Application\ChunyiMonthlySettlement;
use App\Modules\Orders\Application\ChunyiSettlementWorkbook;
use App\Modules\Orders\Application\ChunyiWorkspaceQuote;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderOmsAvailability;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class ChunyiAccountingController
{
    public function __construct(private readonly ChunyiMonthlySettlement $settlement, private readonly ChunyiBillArchive $archives) {}

    private function report(Request $r, bool $export = false): array
    {
        abort_if(KolOrderAccessScope::isKolOnly($r->user()), 403);
        $d = $r->validate(['month' => 'nullable|date_format:Y-m', 'timezone' => 'nullable|in:UTC,Asia/Shanghai',  'operation' => 'nullable|numeric|min:0|max:10000']);

        return $this->settlement->report($d['month'] ?? now('UTC')->subMonthNoOverflow()->format('Y-m'), $d['timezone'] ?? 'UTC', 1200, (int) round((float) ($d['operation'] ?? 1) * 100), $export);
    }

    public function index(Request $r)
    {
        return Inertia::render('Orders/ChunyiAccounting', ['report' => $this->report($r), 'archives' => $this->archives->listing(), 'canArchive' => $r->user()->can('analysis.view'), 'canImport' => OrderOmsAvailability::import($r->user()), 'canPrice' => app(ChunyiWorkspaceQuote::class)->canViewInternal($r->user())]);
    }

    public function export(Request $r)
    {
        return app(ChunyiSettlementWorkbook::class)->download($this->report($r, true));
    }

    public function archive(Request $r)
    {
        abort_if(KolOrderAccessScope::isKolOnly($r->user()), 403);
        abort_unless($r->user()->can('analysis.view'), 403);
        $d = $r->validate(['month' => 'required|date_format:Y-m', 'file' => 'required|file|mimes:xlsx|max:8192', 'confirmed' => 'accepted']);

        return response()->json($this->archives->upload($r->file('file'), $d['month'], (int) $r->user()->id), 201);
    }

    public function operationFee(Request $r, int $order)
    {
        abort_if(KolOrderAccessScope::isKolOnly($r->user()), 403);
        abort_unless($r->user()->can('analysis.view'), 403);
        $d = $r->validate(['amount' => ['required', 'string', 'regex:/^\d{1,4}(?:\.\d{1,2})?$/D'], 'reason' => 'required|string|min:3|max:500', 'confirmed' => 'accepted']);

        return DB::transaction(function () use ($r, $order, $d) {
            $partner = OrderCollaborationPartner::where('code', 'CHUNYI')->where('is_active', true)->lockForUpdate()->firstOrFail();
            $o = Order::where('collaboration_partner_id', $partner->id)->whereNull('fulfillment_parent_id')->whereKey($order)->lockForUpdate()->firstOrFail();
            $s = $o->shipment()->first();
            abort_unless($s && $s->shipped_at && in_array($s->shipment_status, ['shipped', 'completed', 'delivered', 'exception'], true) && filled($s->tracking_number), 409, '仅可调整真实出库订单的操作费。');
            abort_if($o->originalFulfillmentChildren()->exists() || $this->archives->matches($o->external_order_number, $s->tracking_number), 409, '拆单或已归档结算订单不得直接修改。');
            $cents = (int) bcmul($d['amount'], '100', 0);
            $prior = DB::table('chunyi_operation_fee_revisions')->where('order_id', $o->id)->orderByDesc('id')->lockForUpdate()->first();
            if ($prior && (int) $prior->amount_cents === $cents && $prior->reason === $d['reason']) {
                return response()->json(['id' => $prior->id], 200);
            }
            $id = DB::table('chunyi_operation_fee_revisions')->insertGetId(['order_id' => $o->id, 'amount_cents' => $cents, 'reason' => $d['reason'], 'actor_id' => $r->user()->id, 'created_at' => now('UTC')]);

            return response()->json(['id' => $id], 201);
        }, 3);
    }

    public function original(Request $r, int $archive)
    {
        abort_if(KolOrderAccessScope::isKolOnly($r->user()), 403);

        return $this->archives->download($archive);
    }
}
