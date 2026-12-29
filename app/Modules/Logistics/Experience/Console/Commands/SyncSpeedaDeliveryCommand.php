<?php

namespace App\Modules\Logistics\Experience\Console\Commands;

use App\Modules\Logistics\Application\DeliveryEvidenceIngestService;
use App\Modules\Logistics\Infrastructure\SpeedaDeliveryEvidenceGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SyncSpeedaDeliveryCommand extends Command
{
    protected $signature = 'logistics:sync-speeda-delivery
        {--shipment-id=* : Exact shipment IDs for canary}
        {--apply : Persist delivery evidence only}
        {--scheduled : Rotate through recent Speeda shipments}';

    protected $description = 'Read Speeda tracking evidence, without dispatch or WooCommerce writes';

    public function handle(DeliveryEvidenceIngestService $service, SpeedaDeliveryEvidenceGateway $gateway): int
    {
        if (! $gateway->descriptor()['configured'] || ($this->option('apply') && ! config('speeda.apply_enabled', false))) {
            $this->error('SPEEDA_TRACKING_DISABLED');

            return self::FAILURE;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->option('shipment-id')))));
        $scheduled = (bool) $this->option('scheduled');
        if (($scheduled && ($ids !== [] || ! config('speeda.schedule_enabled', false))) || (! $scheduled && $ids === []) || count($ids) > 25) {
            $this->error('SPEEDA_SCOPE_REQUIRED');

            return self::FAILURE;
        }

        $lock = Cache::lock('speeda:delivery-sync', 900);
        if (! $lock->get()) {
            $this->warn('SPEEDA_SYNC_ALREADY_RUNNING');

            return self::FAILURE;
        }

        try {
            $q = DB::table('shipments as s')->join('orders as o', 'o.id', '=', 's.order_id')
                ->leftJoin('shipment_carrier_billing as b', 'b.shipment_id', '=', 's.id')
                ->where('s.carrier', '4PX')->whereIn('s.shipment_status', ['shipped', 'completed', 'exception'])
                ->whereNotNull('s.shipped_at')->whereNotNull('s.tracking_number')->where('s.tracking_number', '!=', '')
                ->whereNull('o.deleted_at')->whereNull('o.archived_at')->whereNull('o.operational_archived_at');
            $cursorKey = 'speeda:delivery-sync:cursor';
            if ($scheduled) {
                $q->where('s.shipped_at', '>=', now()->subDays(90))
                    ->where(fn ($j) => $j->whereNull('b.delivery_status')->orWhere('b.delivery_status', '!=', 'delivered'))
                    ->where('s.id', '>', (int) Cache::get($cursorKey, 0));
            } else {
                $q->whereIn('s.id', $ids);
            }
            $selected = $q->orderBy('s.id')->limit(25)->get(['s.id','s.tracking_number']);
            $counts = ['selected' => count($selected), 'change' => 0, 'noop' => 0, 'blocked' => 0, 'applied' => 0, 'failed' => 0, 'not_due' => 0, 'non_delivery' => 0, 'unknown_status' => 0, 'invalid_date' => 0, 'not_registered' => 0, 'reasons' => []];
            if (! $scheduled && count($selected) !== count($ids)) {
                $counts['blocked'] += count($ids) - count($selected);
            }
            foreach ($selected as $candidate) {
                $id = (int) $candidate->id;
                $dueKey = 'speeda:delivery-due:'.$id.':'.hash('sha256', trim((string)$candidate->tracking_number));
                if ($scheduled && Cache::has($dueKey)) { $counts['not_due']++; continue; }
                try {
                    $preview = $service->preview((int) $id, true);
                    $decision = $preview['decision'] ?? 'blocked';
                    if (! in_array($decision, ['change', 'noop'], true) || ($preview['source']['source'] ?? '') !== 'speeda_hualei_api') {
                        $reason = match ($preview['reason'] ?? null) {
                            'speeda_non_delivery_status' => 'non_delivery',
                            'speeda_unknown_status' => 'unknown_status',
                            'speeda_invalid_date' => 'invalid_date',
                            'aftership_tracking_not_registered' => 'not_registered',
                            'speeda_existing_manual_evidence' => 'manual_evidence_preserved',
                            'speeda_delivered_regression' => 'delivered_evidence_preserved',
                            'speeda_stale_checkpoint' => 'stale_checkpoint',
                            default => 'source_or_scope_mismatch',
                        };
                        if (in_array($reason, ['non_delivery', 'unknown_status', 'invalid_date', 'not_registered'], true)) {
                            $counts[$reason]++;
                        } else {
                            $counts['blocked']++;
                        }
                        $counts['reasons'][$reason] = ($counts['reasons'][$reason] ?? 0) + 1;
                        if ($scheduled && $this->option('apply')) Cache::put($dueKey, true, now()->addHour());

                        continue;
                    }
                    $counts[$decision]++;
                    if ($decision === 'change' && $this->option('apply')) {
                        $service->apply((int) $id, $preview['fingerprint'], false, true);
                        $counts['applied']++;
                    }
                    if ($scheduled && $this->option('apply')) {
                        $hours = match ($preview['remote']['subtag'] ?? null) {
                            'OutForDelivery' => 4, 'InfoReceived', 'Customs', 'Exception' => 6,
                            'Delivered', 'Returned' => 24 * 90, default => 12,
                        };
                        Cache::put($dueKey, true, now()->addHours($hours));
                    }
                } catch (Throwable $e) {
                    $counts['failed']++;
                    if ($scheduled && $this->option('apply')) Cache::put($dueKey, true, now()->addHour());
                    $reason = match ($e->getMessage()) {
                        'SPEEDA_TRACKING_HTTP_FAILED' => 'tracking_http_failed',
                        'SPEEDA_TRACKING_INVALID_RESPONSE' => 'tracking_invalid_response',
                        'SPEEDA_TRACKING_NOT_AUTHORIZED' => 'tracking_not_authorized',
                        default => $e instanceof \Illuminate\Http\Client\ConnectionException
                            ? 'tracking_connection_failed' : 'evidence_processing_failed',
                    };
                    $counts['reasons'][$reason] = ($counts['reasons'][$reason] ?? 0) + 1;
                }
            }
            $due = $counts['selected'] - $counts['not_due'];
            $counts['outcome'] = match (true) {
                $due > 0 && $counts['failed'] === $due => 'failed',
                $counts['failed'] > 0 => 'partial_failure',
                ($counts['blocked'] || $counts['unknown_status'] || $counts['invalid_date']) > 0 => 'unresolved_evidence',
                default => 'completed',
            };
            if ($scheduled && $this->option('apply')) {
                Cache::put($cursorKey, count($selected) < 25 ? 0 : $selected->max('id'), now()->addDays(7));
                $hasWarnings = $counts['failed'] || $counts['blocked'] || $counts['unknown_status'] || $counts['invalid_date'];
                // The scheduler discards BOTH stdout and stderr. Use the existing rotating
                // daily file channel explicitly, even when the application default is stderr.
                // Only bounded, identifier-free counters and allowlisted reason codes are written.
                Log::channel('daily')->log($hasWarnings ? 'warning' : 'info', 'speeda.delivery_evidence.poll', $counts);
            }
            $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

            if (! $scheduled) {
                return ($counts['failed'] || $counts['blocked'] || $counts['non_delivery'] || $counts['unknown_status']
                    || $counts['invalid_date'] || $counts['not_registered']) ? self::FAILURE : self::SUCCESS;
            }
            // Return a real error only after all candidate rows have been independently processed.
            // Unclassified evidence is surfaced as unresolved; no status is fabricated.
            return $counts['failed'] ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
