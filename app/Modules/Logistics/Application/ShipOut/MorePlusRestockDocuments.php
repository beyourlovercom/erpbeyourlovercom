<?php

namespace App\Modules\Logistics\Application\ShipOut;

use App\Modules\Inventory\Application\WarehouseRestockDocumentJobService;
use App\Modules\Inventory\Application\WarehouseRestockPackageService;
use App\Modules\Inventory\Infrastructure\Models\WarehouseRestockDocumentJob;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Isolated preview-only document flow. Uses the existing queue and never writes to provider. */
final class MorePlusRestockDocuments
{
    public function __construct(private MorePlusExistingInbound $inbound, private WarehouseRestockDocumentJobService $jobs, private WarehouseRestockPackageService $packages, private MorePlusSkuLabels $labels, private MorePlusRestockPreviewPackage $zip) {}

    private function job(int $id): ?WarehouseRestockDocumentJob
    {
        return WarehouseRestockDocumentJob::query()->where('independent_restock_order_id', $id)->where('document_kind', 'blue_labels')->first();
    }

    public function status(int $id): array
    {
        $state = $this->inbound->status($id);
        $job = $this->job($id);

        return $state + ['blue' => $job?->status, 'preview_jobs_enabled' => (bool) config('shipout.production_restock_preview_jobs_enabled', false)];
    }

    public function blue(int $id, Authenticatable $actor): array
    {
        abort_unless(config('shipout.production_restock_preview_jobs_enabled', false), 409, '测试任务未启用');
        [,,$body] = $this->inbound->bound($id);
        $barcodes = [];
        foreach ($body['packages'] as $p) {
            foreach ($p['items'] as $line) {
                $barcodes[$line['omsSku']] = $line['omsSku'];
            }
        }
        $r = $this->jobs->requestIndependentBlueLabels($id, $actor, $barcodes, true);

        return ['status' => $r['job']->status, 'reference' => $r['job']->reference];
    }

    public function carton(int $id): string
    {
        [,,,,$pdf] = $this->inbound->bound($id);

        return $pdf;
    }

    public function download(int $id): array
    {
        abort_unless(config('shipout.production_restock_preview_jobs_enabled', false), 409, '测试任务未启用');
        [$r,$snapshot,$body,$proof,$carton] = $this->inbound->bound($id);
        $job = $this->job($id);
        if ($job?->status === 'failed') {
            throw new RuntimeException('MP_RESTOCK_BLUE_FAILED');
        }
        if (! $job || $job->status !== 'succeeded') {
            return ['status' => 'pending'];
        }
        if (! hash_equals($r->snapshot_hash, $job->plan_snapshot_checksum) || ($job->payload['warehouse_code'] ?? null) !== 'US-LA' || isset($job->payload['barcode_contract'])) {
            throw new RuntimeException('MP_RESTOCK_BLUE_MISMATCH');
        }
        $ids = [];
        $qty = [];
        foreach ($body['packages'] as $p) {
            foreach ($p['items'] as $line) {
                $sku = $line['omsSku'];
                $ids[$sku] = $line['skuId'];
                $qty[$sku] = ($qty[$sku] ?? 0) + $line['quantity'];
            }
        }
        $samples = [];
        $size = 0;
        $disk = Storage::disk('local');
        foreach ($job->result_manifest['artifacts'] ?? [] as $a) {
            $sku = $a['label_sku'] ?? null;
            if (! is_string($sku) || ! isset($ids[$sku]) || isset($samples[$sku]) || ($a['product_sku'] ?? null) !== $sku || ($a['restock_qty'] ?? null) !== $qty[$sku]) {
                throw new RuntimeException('MP_RESTOCK_BLUE_MISMATCH');
            }
            $skuLabel = $this->labels->selectPreview($sku, $proof['sku_short_codes'][$sku], null);
            $item = ['sku_id' => $ids[$sku], 'barcode_value' => $sku, 'quantity' => $qty[$sku], 'sample_sha256' => $skuLabel['sha256'], 'sku_pdf' => $skuLabel['pdf'], 'sku_pdf_sha256' => $skuLabel['sha256']];
            foreach (['pdf', 'btw'] as $k) {
                $path = $this->packages->artifactPath($job, $k, $sku);
                if (! $disk->exists($path) || ($size += $disk->size($path)) > 48 * 1024 * 1024) {
                    throw new RuntimeException('MP_RESTOCK_BLUE_MISMATCH');
                }
                $key = $k === 'pdf' ? 'blue_pdf' : 'btw';
                $item[$key] = $disk->get($path);
                $item[$key.'_sha256'] = $a[$k.'_sha256'] ?? null;
            }
            $samples[$sku] = $item;
        }
        if (count($samples) !== count($qty)) {
            throw new RuntimeException('MP_RESTOCK_INCOMPLETE_PACKAGE');
        }
        // Workbook view uses the exact verified canonical SKU; stored V2 remains immutable.
        foreach ($snapshot['lines'] as &$line) {
            $line['warehouse_sku'] = $line['sku'];
            $line['warehouse_sku_verified'] = true;
        }unset($line);

        return ['status' => 'ready', 'zip' => $this->zip->buildBound($snapshot,$body,$proof,$carton,$samples)];
    }
}
