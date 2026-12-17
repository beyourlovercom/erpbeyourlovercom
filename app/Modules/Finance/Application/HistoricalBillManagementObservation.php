<?php

namespace App\Modules\Finance\Application;

use App\Modules\Audit\Application\{AuditActor,AuditService,AuditSource};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/** Owner-approved historical management classification. Never writes financial evidence or order records. */
final class HistoricalBillManagementObservation
{
    public const ACTION = 'billing.historical_management.observed';
    public const SCHEMA = 'native-usd-1e4-v1';
    private const SUPPORTED_PERIODS = ['US-NY'=>[2,10], 'US-LA'=>[1,10]];

    public function __construct(private readonly BillingManagerArchive $archive, private readonly AuditService $audit) {}

    private function key(Warehouse $w, int $year): string
    {
        return $w->getKey().':'.$year;
    }

    private function latest(Warehouse $w, int $year): ?array
    {
        $record = DB::table('audit_records')->where('entity_type', 'warehouse_historical_management')
            ->where('entity_id', $this->key($w, $year))->where('action', self::ACTION)
            ->latest('id')->first(['after', 'created_at']);
        if (! $record) return null;
        $value = json_decode($record->after ?? '', true);
        if (! is_array($value) || ($value['schema'] ?? null) !== self::SCHEMA || ($value['warehouse'] ?? null) !== $w->code
            || ($value['year'] ?? null) !== $year || ($value['observation_only'] ?? null) !== true || ! is_array($value['months'] ?? null)) return null;

        return ['payload'=>$value, 'observed_at'=>$record->created_at];
    }

    private function current(Warehouse $w, int $year)
    {
        return DB::table('warehouse_monthly_bills as b')->join('warehouse_monthly_bill_versions as v', function ($join) {
            $join->on('v.id', '=', 'b.current_version_id')->on('v.bill_id', '=', 'b.id');
        })->where('b.warehouse_id', $w->id)->whereBetween('b.settlement_month', [$year.'-01-01', $year.'-12-01'])
            ->get(['b.settlement_month','v.id','v.sha256','v.currency','v.approved_at'])
            ->keyBy(fn ($row) => substr($row->settlement_month, 0, 7));
    }

    public function year(Warehouse $w, int $year): ?array
    {
        if (! isset(self::SUPPORTED_PERIODS[$w->code]) || $year !== 2026 || ! ($record = $this->latest($w, $year))) return null;
        $current = $this->current($w, $year);
        $result = [];
        foreach ($record['payload']['months'] as $month => $row) {
            if (! is_string($month) || ! is_array($row)) continue;
            $v = $current->get($month);
            if (! $v || (int)$v->id !== ($row['version_id'] ?? null) || $v->sha256 !== ($row['sha256'] ?? null)
                || $v->currency !== 'USD' || ! $this->validRow($month, $row)) continue;
            $result[] = collect($row)->except(['sha256'])->all() + ['month'=>$month, 'original_approved'=>(bool)$v->approved_at];
        }

        return ['months'=>$result, 'covered'=>count($result), 'expected'=>count($record['payload']['months']),
            'approved_default'=>'customer', 'unit'=>'USD', 'observed_at'=>$record['observed_at']];
    }

    private function validRow(string $month, array $row): bool
    {
        if (! preg_match('/^2026-(0[1-9]|1[0-2])$/D', $month) || ! is_int($row['version_id'] ?? null)
            || ! is_string($row['sha256'] ?? null) || ! preg_match('/^[0-9a-f]{64}$/D', $row['sha256'])
            || ! is_int($row['default_rows'] ?? null) || $row['default_rows'] < 0 || $row['default_rows'] > 50000) return false;
        foreach (['period_from','period_to'] as $field) {
            $d = $row[$field] ?? null;
            if (! is_string($d) || ! preg_match('/^2026-(\d{2})-(\d{2})$/D', $d, $m) || ! checkdate((int)$m[1], (int)$m[2], 2026)) return false;
        }
        if ($row['period_from'] > $row['period_to'] || substr($row['period_to'],0,7) !== $month) return false;
        $sum = 0;
        foreach (['customer_shipping','customer_operation','kol_shipping','kol_operation','storage','other','invoice_total','default_usd'] as $key) {
            $n = $row[$key] ?? null;
            if (! is_int($n) || abs($n) > 100000000000) return false;
            if ($key !== 'invoice_total' && $key !== 'default_usd') $sum += $n;
        }
        return $sum === $row['invoice_total'] && ($row['default_rows'] !== 0 || $row['default_usd'] === 0);
    }

    /** This entry point is for a controlled owner-authorized import, not an HTTP action. */
    public function recordOwnerApprovedBatch(Warehouse $w, int $year, array $rows, string $approvalReference): bool
    {
        $supported = self::SUPPORTED_PERIODS[$w->code] ?? null;
        if (! $supported || $year !== 2026
            || ! preg_match('/^[A-Z0-9-]{12,80}$/D', $approvalReference)) {
            throw new \InvalidArgumentException('Unsupported historical observation scope');
        }
        ksort($rows,SORT_STRING);
        if (array_keys($rows) !== array_map(fn ($i) => sprintf('2026-%02d',$i), range(...$supported))) {
            throw new \InvalidArgumentException('Unexpected historical billing periods');
        }
        foreach ($rows as $month => $row) {
            if (! is_array($row) || ! $this->validRow($month,$row)) throw new \InvalidArgumentException('Unbalanced historical observation');
        }
        $payload = ['schema'=>self::SCHEMA, 'year'=>$year, 'warehouse'=>$w->code, 'observation_only'=>true,
            'policy'=>'owner_default_customer', 'decision_ref'=>$approvalReference, 'months'=>$rows];

        return DB::transaction(function () use ($w,$year,$rows,$payload) {
            Warehouse::query()->whereKey($w->id)->lockForUpdate()->firstOrFail();
            foreach ($rows as $month => $row) {
                $slot = DB::table('warehouse_monthly_bills')->where('warehouse_id',$w->id)
                    ->where('settlement_month',$month.'-01')->lockForUpdate()->first();
                if (! $slot || (int)$slot->current_version_id !== $row['version_id']) throw new \RuntimeException('Current bill version changed');
                $version = $this->archive->version($slot,$row['version_id']);
                if ($version->sha256 !== $row['sha256'] || $version->currency !== 'USD') throw new \RuntimeException('Original bill identity changed');
                $this->archive->verify($version);
            }
            $previous = $this->latest($w,$year);
            if ($previous) {
                if (DomesticBillClassificationSnapshot::canonical($previous['payload']) === DomesticBillClassificationSnapshot::canonical($payload)) return false;
                throw new \RuntimeException('An observation already exists for these periods');
            }
            $this->audit->record(AuditActor::system(AuditSource::InternalSystem),self::ACTION,
                'warehouse_historical_management',$this->key($w,$year),null,$payload,'owner_approved_management_observation');

            return true;
        },3);
    }
}
