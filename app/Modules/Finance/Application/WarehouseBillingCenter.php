<?php

namespace App\Modules\Finance\Application;

use App\Modules\Finance\Infrastructure\WarehouseBilling\MorePlusCostSource;
use App\Modules\Inventory\Application\WarehouseCost\MorePlusBillFileReader;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class WarehouseBillingCenter
{
    public function __construct(private readonly MorePlusCostSource $source, private readonly MorePlusBillFileReader $reader) {}

    public function warehouse(): Warehouse
    {
        $rows = Warehouse::query()->where('code', 'US-LA')->get();
        if ($rows->count() !== 1) {
            throw new RuntimeException('BILLING_WAREHOUSE_IDENTITY_UNBOUND');
        }

        return $rows->first();
    }

    /** Append-only snapshot: never overwrite approved financial evidence. */
    public function sync(): array
    {
        $result = Cache::lock('warehouse-billing:moreplus', 600)->get(function () {
            $warehouse = $this->warehouse();
            $rows = $this->source->collect();

            return $this->record($warehouse, $rows);
        });

        return is_array($result) ? $result : throw new RuntimeException('BILLING_SYNC_BUSY');
    }

    /** Input is the strictly projected, complete API visibility scan. */
    public function record(Warehouse $warehouse, array $rows): array
    {
        if ($warehouse->code !== 'US-LA' || count($rows) > 10000 || count(array_unique(array_column($rows, 'id'))) !== count($rows)) {
            throw new RuntimeException('BILLING_SNAPSHOT_UNTRUSTED');
        }
        usort($rows, fn ($a, $b) => strcmp($a['id'], $b['id']));
        $hash = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($warehouse, $rows, $hash) {
            $id = DB::table('warehouse_api_cost_runs')->insertGetId([
                'warehouse_id' => $warehouse->id, 'provider' => 'moreplus', 'observed_at' => now('UTC')->format('Y-m-d H:i:s'),
                'order_count' => count($rows), 'source_hash' => $hash,
            ]);
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('warehouse_api_cost_observations')->insert(array_map(fn ($r) => [
                    'run_id' => $id, 'provider_order_id' => $r['id'], 'evidence' => json_encode($r, JSON_THROW_ON_ERROR),
                ], $chunk));
            }

            return ['run_id' => $id, 'order_count' => count($rows), 'source_hash' => $hash];
        });
    }

    /** Latest observation per order. An absent historical order is not erased;
     * a present cancelled/relabelled order supersedes its earlier observations. */
    public function latestRows(int $warehouseId, ?int $asOfRun = null): array
    {
        $runs = DB::table('warehouse_api_cost_runs')->where('warehouse_id', $warehouseId)->where('provider', 'moreplus');
        $latest = $asOfRun ?? (clone $runs)->max('id');
        $lastByOrder = DB::table('warehouse_api_cost_observations as o')->join('warehouse_api_cost_runs as r', 'r.id', '=', 'o.run_id')
            ->where('r.warehouse_id', $warehouseId)->where('r.provider', 'moreplus')->where('r.id', '<=', $latest ?? 0)->groupBy('o.provider_order_id')
            ->selectRaw('o.provider_order_id, MAX(o.run_id) AS run_id');
        $orders = DB::table('warehouse_api_cost_observations as o')->joinSub($lastByOrder, 'last', function ($j) {
            $j->on('last.provider_order_id', '=', 'o.provider_order_id')->on('last.run_id', '=', 'o.run_id');
        })->join('warehouse_api_cost_runs as r', 'r.id', '=', 'o.run_id')->get(['o.evidence', 'o.run_id', 'r.observed_at']);
        $rows = [];
        foreach ($orders as $o) {
            $order = json_decode($o->evidence, true, flags: JSON_THROW_ON_ERROR);
            foreach ($order['shipments'] as $s) {
                $rows[] = [...$s, 'order_id' => $order['id'], 'order_no' => $order['order_no'], 'order_status' => $order['status'],
                    'observed_at' => $o->observed_at, 'run_id' => (int) $o->run_id, 'historical' => (int) $o->run_id !== (int) $latest,
                    'currency' => config('warehouse_billing.moreplus_currency')];
            }
        }
        $counts = collect($rows)->filter(fn ($r) => $r['tracking'] !== null && in_array($r['state'], ['shipped', 'labelled'], true))->countBy('tracking');
        $outbounds = collect($rows)->filter(fn ($r) => $r['outbound'] !== null && in_array($r['state'], ['shipped', 'labelled'], true))->countBy('outbound');

        return array_map(function ($r) use ($counts, $outbounds) {
            if (($counts[$r['tracking'] ?? ''] ?? 0) > 1 || ($outbounds[$r['outbound'] ?? ''] ?? 0) > 1) {
                $r['state'] = 'identity_conflict';
            }

            return $r;
        }, $rows);
    }

    public function month(int $warehouseId, string $month, ?int $asOfRun = null): array
    {
        if (! preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $month)) {
            throw new RuntimeException('BILLING_MONTH_INVALID');
        }
        $run = DB::table('warehouse_api_cost_runs')->where('warehouse_id', $warehouseId)->when($asOfRun, fn ($q) => $q->where('id', $asOfRun))->latest('id')->first();
        abort_if($asOfRun !== null && ! $run, 404);
        $rows = array_values(array_filter($this->latestRows($warehouseId, $run ? (int) $run->id : 0), fn ($r) => str_starts_with($r['shipped_at'] ?? '', $month)));
        usort($rows, fn ($a, $b) => strcmp($a['shipped_at'], $b['shipped_at']) ?: strcmp($a['tracking'] ?? '', $b['tracking'] ?? ''));
        $eligible = array_filter($rows, fn ($r) => $r['state'] === 'shipped');
        $shipping = $handling = '0.0000';
        $shippingCount = $handlingCount = 0;
        foreach ($eligible as $r) {
            if ($r['shipping'] !== null) {
                $shipping = bcadd($shipping, $r['shipping'], 4);
                $shippingCount++;
            }
            // Zero can mean not yet billed; never assert actual zero cost.
            if ($r['handling'] !== null && bccomp($r['handling'], '0', 4) > 0) {
                $handling = bcadd($handling, $r['handling'], 4);
                $handlingCount++;
            }
        }

        return ['month' => $month, 'warehouse_id' => $warehouseId, 'currency' => config('warehouse_billing.moreplus_currency'),
            'date_basis' => 'OMS shippedTime UTC; not invoice charge date', 'coverage' => 'partial_not_certified',
            'run' => $run, 'rows' => $rows, 'shipping' => $shippingCount ? $shipping : null, 'handling' => $handlingCount ? $handling : null,
            'known_total' => ($shippingCount || $handlingCount) ? bcadd($shipping, $handling, 4) : null,
            'storage' => null, 'shipping_count' => $shippingCount, 'handling_count' => $handlingCount,
            'shipped_count' => count($eligible), 'review_count' => count($rows) - count($eligible)];
    }

    /** Independent archive, no calls to the existing bill apply/materialization path. */
    public function archive(UploadedFile $file, int $actor): int
    {
        \App\Modules\Finance\Application\BillingManagerLegacyGuard::morePlus();

        $w = $this->warehouse();
        // Existing reader requires a .xlsx suffix. Store private bytes first.
        $hash = hash_file('sha256', $file->getRealPath());
        $existing = DB::table('warehouse_billing_comparison_files')->where('warehouse_id', $w->id)->where('source_hash', $hash)->first();
        if ($existing) {
            return (int) $existing->id;
        }
        $path = 'warehouse-billing-comparison/moreplus/'.$hash.'/source.xlsx';
        $disk = Storage::disk('local');
        $result = Cache::lock('warehouse-billing:archive:'.$hash, 120)->get(function () use ($file, $actor, $w, $hash, $path, $disk) {
            $existing = DB::table('warehouse_billing_comparison_files')->where('warehouse_id', $w->id)->where('source_hash', $hash)->first();
            if ($existing) {
                return (int) $existing->id;
            }
            if (! $disk->exists($path) && ! $disk->putFileAs(dirname($path), $file, 'source.xlsx')) {
                throw new RuntimeException('BILLING_ARCHIVE_FAILED');
            }
            try {
                if (! hash_equals($hash, hash_file('sha256', $disk->path($path)))) {
                    throw new RuntimeException('BILLING_ARCHIVE_HASH_MISMATCH');
                }
                $parsed = $this->reader->read($disk->path($path));
                $invoice = $parsed['invoice'];
                if (blank($invoice['invoice_number']) || blank($invoice['invoice_date']) || $invoice['currency'] !== 'USD' || mb_strlen($invoice['invoice_number']) > 190) {
                    throw new RuntimeException('BILLING_INVOICE_IDENTITY_INVALID');
                }
                $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace(chr(92), '/', $file->getClientOriginalName()))) ?: 'bill.xlsx', 0, 250);
                // Only reconciliation fields are served to the UI; original stays private.
                $parsed['rows'] = array_map(fn ($r) => array_intersect_key($r, array_flip(['category', 'source_sheet', 'source_row_number', 'transaction_number', 'outbound_order_number', 'source_order_reference', 'tracking_number', 'charged_on', 'quantity', 'charge_item_name', 'charge_amount'])), $parsed['rows']);

                return DB::table('warehouse_billing_comparison_files')->insertGetId(['warehouse_id' => $w->id,
                    'invoice_number' => $invoice['invoice_number'], 'invoice_date' => $invoice['invoice_date'], 'source_hash' => $hash,
                    'original_name' => $name, 'storage_path' => $path, 'evidence' => json_encode($parsed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'uploaded_by' => $actor, 'uploaded_at' => now('UTC')->format('Y-m-d H:i:s')]);
            } catch (\Throwable $e) {
                $disk->delete($path);
                throw $e;
            }
        });

        return is_int($result) ? $result : throw new RuntimeException('BILLING_ARCHIVE_BUSY');
    }

    /** Reuse already applied MorePlus originals; no cost application or modification. */
    public function archiveExisting(int $actor): array
    {
        $w = $this->warehouse();
        $disk = Storage::disk('local');
        $batches = DB::table('warehouse_bill_import_batches')->where('warehouse_id', $w->id)
            ->where('provider', 'moreplus')->where('status', 'applied')->orderBy('id')->get();
        $out = [];
        foreach ($batches as $batch) {
            $hash = (string) $batch->source_checksum;
            if (! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                $out[] = ['batch_id' => $batch->id, 'status' => 'source_identity_invalid'];

                continue;
            }
            $paths = $disk->files('warehouse-bill-originals/moreplus/'.$hash);
            $matches = array_values(array_filter($paths, fn ($p) => strtolower(pathinfo($p, PATHINFO_EXTENSION)) === 'xlsx' && hash_equals($hash, hash_file('sha256', $disk->path($p)))));
            if (count($matches) !== 1) {
                $out[] = ['batch_id' => $batch->id, 'status' => 'original_not_uniquely_available'];

                continue;
            }
            $file = new UploadedFile($disk->path($matches[0]), basename($matches[0]), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $id = $this->archive($file, $actor);
            $out[] = ['batch_id' => $batch->id, 'invoice_id' => $id, 'status' => 'archived'];
        }

        return $out;
    }

    public function invoice(int $warehouseId, int $id): object
    {
        return DB::table('warehouse_billing_comparison_files')->where('warehouse_id', $warehouseId)->where('id', $id)->first() ?? abort(404);
    }

    public function invoices(int $warehouseId, string $month): array
    {
        return DB::table('warehouse_billing_comparison_files')->where('warehouse_id', $warehouseId)
            ->whereBetween('invoice_date', [$month.'-01', Carbon::parse($month.'-01')->endOfMonth()->format('Y-m-d')])->orderByDesc('invoice_date')->orderByDesc('id')
            ->get(['id', 'invoice_number', 'invoice_date', 'source_hash', 'original_name', 'uploaded_at'])->all();
    }

    /** Compare against all preserved exact identities, not just invoice month.
     * API-only rows are contextual, never called omitted charges without a verified billing period. */
    public function reconcile(int $warehouseId, string $month, int $invoiceId, ?int $asOfRun = null): array
    {
        $file = $this->invoice($warehouseId, $invoiceId);
        $bill = json_decode($file->evidence, true, flags: JSON_THROW_ON_ERROR);
        return $this->reconcileOriginal($warehouseId,$month,$bill,['id'=>$file->id,'number'=>$file->invoice_number,'date'=>$file->invoice_date,'hash'=>$file->source_hash,'conflicting_versions'=>DB::table('warehouse_billing_comparison_files')->where('warehouse_id',$warehouseId)->where('invoice_number',$file->invoice_number)->count()>1],$asOfRun);
    }

    /** Compare a currently archived original directly against preserved API evidence, with no second archive. */
    public function reconcileOriginal(int $warehouseId,string $month,array $bill,array $invoice,?int $asOfRun=null):array
    {

        $api = collect($this->latestRows($warehouseId, $asOfRun))->filter(fn ($r) => in_array($r['state'], ['shipped', 'identity_conflict'], true) && $r['tracking'])->groupBy('tracking');
        $groups = [];
        $out = [];
        $seen = [];
        $transactionCounts = collect($bill['rows'])->countBy(fn ($r) => $r['category'].':'.($r['transaction_number'] ?? ''));
        foreach ($bill['rows'] as $r) {
            $tracking = WarehouseBillingEvidence::identity($r['tracking_number'] ?? null);
            $outbound = WarehouseBillingEvidence::identity($r['outbound_order_number'] ?? null);
            $key = $r['category'].':'.($tracking ?? 'unbound:'.$r['source_row_number']);
            $groups[$key][] = $r;
        }
        foreach ($groups as $rows) {
            $first = $rows[0];
            $category = $first['category'];
            $tracking = $first['tracking_number'] ?? null;
            $outbound = $first['outbound_order_number'] ?? null;
            $sum = '0.0000';
            foreach ($rows as $r) {
                $sum = bcadd($sum, (string) $r['charge_amount'], 4);
            }
            $matches = $api->get($tracking, collect());
            $r = $matches->count() === 1 ? $matches->first() : null;
            $valid = $r && $r['state'] === 'shipped' && $outbound && $r['outbound'] === $outbound && collect($rows)->every(fn ($v) => ($v['outbound_order_number'] ?? null) === $outbound);
            $transactions = array_column($rows, 'transaction_number');
            $dup = collect($transactions)->contains(fn ($t) => $t === null || $t === '' || ($transactionCounts[$category.':'.$t] ?? 0) > 1);
            $amount = $valid ? match ($category) {
                'shipping' => $r['shipping'], 'parcel_outbound' => $r['handling'], default => null
            } : null;
            $status = 'api_not_covered';
            if ($dup) {
                $status = 'duplicate_transaction_review';
            } elseif ($category === 'storage') {
                $status = 'storage_api_unavailable';
            } elseif ($matches->isNotEmpty() && ! $valid) {
                $status = 'identity_conflict';
            } elseif ($valid && ($amount === null || bccomp($amount, '0', 4) <= 0)) {
                $status = 'api_fee_unconfirmed';
            } elseif ($valid) {
                $status = bccomp($sum, $amount, 4) === 0 ? 'matched' : 'difference';
            }
            if ($valid) {
                $seen[$category.':'.$tracking] = true;
            }
            $comparable = in_array($status, ['matched', 'difference'], true);
            $out[] = ['category' => $category, 'tracking' => $tracking, 'outbound' => $outbound, 'transactions' => $transactions,
                'charge_dates' => array_values(array_unique(array_column($rows, 'charged_on'))), 'api_shipped_at' => $valid ? $r['shipped_at'] : null,
                'bill' => $sum, 'api' => $amount, 'difference' => $comparable ? bcsub($sum, $amount, 4) : null, 'status' => $status];
        }
        foreach ($this->month($warehouseId, $month, $asOfRun ?: null)['rows'] as $r) {
            if ($r['state'] !== 'shipped') {
                continue;
            }
            foreach (['shipping' => 'shipping', 'parcel_outbound' => 'handling'] as $category => $field) {
                if (! isset($seen[$category.':'.$r['tracking']]) && $r[$field] !== null && bccomp($r[$field], '0', 4) > 0) {
                    $out[] = ['category' => $category, 'tracking' => $r['tracking'], 'outbound' => $r['outbound'], 'transactions' => [],
                        'charge_dates' => [], 'api_shipped_at' => $r['shipped_at'], 'bill' => null, 'api' => $r[$field], 'difference' => null, 'status' => 'api_only_period_unverified'];
                }
            }
        }
        return ['invoice' => $invoice,
            'totals' => $bill['totals'], 'periods' => $bill['periods'], 'counts' => collect($out)->countBy('status')->all(), 'rows' => $out];
    }

    /** Stable read-only bridge for finance and future wallet; no posting. */
    public function feeForShipment(int $warehouseId, string $tracking, string $erpOrderNo, ?string $providerOrderId = null, ?array $currentRows = null): ?array
    {
        $matches = collect($currentRows ?? $this->latestRows($warehouseId))->where('tracking', $tracking)->where('order_no', $erpOrderNo)
            ->when($providerOrderId !== null, fn ($rows) => $rows->where('order_id', $providerOrderId))
            ->filter(fn ($r) => in_array($r['state'], ['shipped', 'labelled'], true) && $r['shipping'] !== null && ! $r['historical'] && Carbon::parse($r['observed_at'], 'UTC')->between(now('UTC')->subHours(2), now('UTC')->addMinute()));
        if ($matches->count() !== 1) {
            return null;
        }
        $r = $matches->first();

        return ['shipping' => $r['shipping'], 'handling' => $r['handling'] !== null && bccomp($r['handling'], '0', 4) > 0 ? $r['handling'] : null, 'currency' => $r['currency'], 'state' => $r['state'],
            'source' => 'moreplus_api_provisional', 'observed_at' => $r['observed_at'], 'run_id' => $r['run_id'], 'final_invoice' => false];
    }
}
