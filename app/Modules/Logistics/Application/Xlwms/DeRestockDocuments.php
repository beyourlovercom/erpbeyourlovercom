<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Modules\Inventory\Application\WarehouseRestockDocumentJobService;
use App\Modules\Inventory\Application\WarehouseRestockPackageService;
use App\Modules\Inventory\Infrastructure\Models\WarehouseRestockDocumentJob;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class DeRestockDocuments
{
    public function __construct(private DeRestockExistingInbound $inbound, private WarehouseRestockDocumentJobService $jobs, private WarehouseRestockPackageService $packages, private DeRestockPreviewPackage $zip) {}

    private function job(int $id): ?WarehouseRestockDocumentJob
    {
        return WarehouseRestockDocumentJob::query()->where('independent_restock_order_id', $id)->where('document_kind', 'blue_labels')->first();
    }

    public function status(int $id): array
    {
        return $this->inbound->status($id) + ['blue' => $this->job($id)?->status, 'preview_jobs_enabled' => (bool) config('xlwms.de_restock_preview_jobs_enabled', false)];
    }

    public function blue(int $id, Authenticatable $actor): array
    {
        abort_unless(config('xlwms.de_restock_preview_jobs_enabled', false), 409);
        [,, $proof] = $this->inbound->bound($id);
        $codes = [];
        foreach ($proof['sku']['sku_quantities'] as $s => $q) {
            $codes[$s] = $s;
        }
        $r = $this->jobs->requestIndependentBlueLabels($id, $actor, $codes, false, true);

        return ['status' => $r['job']->status, 'reference' => $r['job']->reference];
    }

    public function original(int $id, bool $sku): string
    {
        $r = $this->inbound->bound($id);

        return $r[$sku ? 4 : 3];
    }

    public function download(int $id): array
    {
        abort_unless(config('xlwms.de_restock_preview_jobs_enabled', false), 409);
        [$r,$s,$proof,$carton,$sku] = $this->inbound->bound($id);
        $job = $this->job($id);
        if ($job?->status === 'failed') {
            throw new RuntimeException('DE_RESTOCK_BLUE_FAILED');
        }
        if (! $job || $job->status !== 'succeeded') {
            return ['status' => 'pending'];
        }
        if (! hash_equals($r->snapshot_hash, $job->plan_snapshot_checksum) || ($job->payload['warehouse_code'] ?? null) !== 'DE' || isset($job->payload['barcode_contract'])) {
            throw new RuntimeException('DE_RESTOCK_BLUE_MISMATCH');
        }
        $want = $proof['sku']['sku_quantities'];
        $blue = [];
        $total = 0;
        $disk = Storage::disk('local');
        foreach ($job->result_manifest['artifacts'] ?? [] as $a) {
            $key = $a['label_sku'] ?? null;
            if (! is_string($key) || ! isset($want[$key]) || isset($blue[$key]) || ($a['product_sku'] ?? null) !== $key || ($a['restock_qty'] ?? null) !== $want[$key]) {
                throw new RuntimeException('DE_RESTOCK_BLUE_MISMATCH');
            }
            $item = ['quantity' => $want[$key]];
            foreach (['pdf', 'btw'] as $k) {
                $path = $this->packages->artifactPath($job, $k, $key);
                if (! $disk->exists($path) || ($total += $disk->size($path)) > 48 * 1024 * 1024) {
                    throw new RuntimeException('DE_RESTOCK_BLUE_MISMATCH');
                }
                $item[$k] = $disk->get($path);
                $item[$k.'_sha256'] = $a[$k.'_sha256'] ?? null;
            }
            $blue[$key] = $item;
        }

        return ['status' => 'ready', 'zip' => $this->zip->build($s,$proof,$carton,$sku,$blue)];
    }
}
