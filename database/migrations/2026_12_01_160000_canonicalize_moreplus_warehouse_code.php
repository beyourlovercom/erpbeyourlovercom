<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $rows = DB::table('warehouses')->whereRaw('UPPER(code) = ?', ['US-LA'])
                ->lockForUpdate()->get(['id', 'slug', 'code']);
            if ($rows->count() !== 1 || $rows->first()->slug !== 'us-la') {
                throw new \RuntimeException('MorePlus warehouse identity is missing or ambiguous; no migration applied.');
            }
            $warehouse = $rows->first();
            if ($warehouse->code !== 'US-LA') {
                DB::table('warehouses')->where('id', $warehouse->id)->update(['code' => 'US-LA']);
            }
            // Only derived, editable USPS draft zone identifiers; do not alter
            // approved rates, ZIP ranges, zone keys, provider/source evidence or orders.
            $drafts = DB::table('logistics_rate_versions as v')
                ->join('logistics_rate_books as b', 'b.id', '=', 'v.book_id')
                ->where('v.status', 'draft')->where('b.key', 'usps_public_20261004')
                ->pluck('v.id');
            $ids = DB::table('logistics_rate_zones')->whereIn('version_id', $drafts)
                ->where('carrier', 'USPS')->whereRaw('UPPER(warehouse_code) = ?', ['US-LA'])
                ->get(['id', 'warehouse_code'])->filter(fn ($row) => $row->warehouse_code !== 'US-LA')->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('logistics_rate_zones')->whereIn('id', $ids)->update(['warehouse_code' => 'US-LA']);
            }
        });
    }

    public function down(): void
    {
        // Canonical identity correction is intentionally forward-only; never
        // reintroduce legacy casing. Restore verified backup for data rollback.
    }
};
