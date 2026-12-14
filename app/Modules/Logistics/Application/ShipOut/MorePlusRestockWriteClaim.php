<?php

namespace App\Modules\Logistics\Application\ShipOut;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Persist a unique one-shot intent, independent of outbound and Canada claims.
 * A prepared or sent/uncertain claim may never be automatically recreated. */
final class MorePlusRestockWriteClaim
{
    public static function allowed(int $id): bool
    {
        return app()->environment('production') && config('shipout.production_restock_workspace_enabled', false)
            && config('shipout.production_restock_write_enabled', false)
            && (int) config('shipout.production_restock_canary_order_id', 0) === $id;
    }

    public function claim(int $orderId, string $snapshotHash, string $kind, string $identity, array $payload, int $actor): array
    {
        if (! self::allowed($orderId)) {
            throw new RuntimeException('MP_RESTOCK_WRITE_DISABLED');
        }
        if (! in_array($kind, ['sku', 'inbound'], true) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $identity) || $actor < 1) {
            throw new RuntimeException('MP_RESTOCK_CLAIM_SCOPE');
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        if (strlen($json) > 2 * 1024 * 1024) {
            throw new RuntimeException('MP_RESTOCK_CLAIM_SCOPE');
        }

        return DB::transaction(function () use ($orderId, $snapshotHash, $kind, $identity, $json, $actor) {
            $o = DB::table('independent_restock_orders')->where('id', $orderId)->lockForUpdate()->first();
            $v = DB::table('independent_restock_versions')->where('order_id', $orderId)->where('version', 2)->first();
            if (! $o || $o->status !== 'final' || ! $v || ! hash_equals($snapshotHash, hash('sha256', $v->payload)) || ! DB::table('warehouses')->where('id', $o->warehouse_id)->where('code', 'US-LA')->exists()) {
                throw new RuntimeException('MP_RESTOCK_PREVIEW_STALE');
            }
            if ($kind === 'inbound' && DB::table('moreplus_restock_inbounds')->where('order_id', $orderId)->exists()) {
                throw new RuntimeException('MP_RESTOCK_EXISTING_REQUIRED');
            }
            if ($kind === 'inbound' && $identity !== $o->reference) {
                throw new RuntimeException('MP_RESTOCK_CLAIM_SCOPE');
            }
            if ($kind === 'sku') {
                $s = json_decode($v->payload, true, 512, JSON_THROW_ON_ERROR);
                if (! in_array($identity, array_column($s['lines'], 'sku'), true)) {
                    throw new RuntimeException('MP_RESTOCK_CLAIM_SCOPE');
                }
            }
            $old = DB::table('moreplus_restock_write_claims')->where('kind', $kind)->where('identity', $identity)->first();
            if ($old) {
                throw new RuntimeException('MP_RESTOCK_WRITE_ALREADY_CLAIMED');
            }
            $token = (string) Str::uuid();
            $id = DB::table('moreplus_restock_write_claims')->insertGetId(['order_id' => $orderId, 'kind' => $kind, 'identity' => $identity, 'snapshot_hash' => $snapshotHash,
                'payload_hash' => hash('sha256', $json), 'payload' => $json, 'claim_token' => $token, 'status' => 'prepared', 'operator_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);

            return ['id' => $id, 'token' => $token];
        });
    }

    public function consume(int $id, string $token): object
    {
        return DB::transaction(function () use ($id, $token) {
            $r = DB::table('moreplus_restock_write_claims')->where('id', $id)->lockForUpdate()->first();
            if (! $r || ! self::allowed((int) $r->order_id) || $r->status !== 'prepared' || ! hash_equals($r->claim_token, $token) || ! hash_equals($r->payload_hash, hash('sha256', $r->payload))) {
                throw new RuntimeException('MP_RESTOCK_WRITE_ALREADY_CLAIMED');
            }
            $o = DB::table('independent_restock_orders')->where('id', $r->order_id)->lockForUpdate()->first();
            $v = DB::table('independent_restock_versions')->where('order_id', $r->order_id)->where('version', 2)->first();
            if (! $o || $o->status !== 'final' || ! $v || ! hash_equals($r->snapshot_hash, hash('sha256', $v->payload))) {
                throw new RuntimeException('MP_RESTOCK_PREVIEW_STALE');
            }
            DB::table('moreplus_restock_write_claims')->where('id', $id)->update(['status' => 'sent_once', 'updated_at' => now()]);

            return $r;
        });
    }

    public function record(int $id, string $state, ?array $ack = null): void
    {
        if (! in_array($state, ['acknowledged', 'uncertain'], true)) {
            throw new RuntimeException('MP_RESTOCK_CLAIM_SCOPE');
        }
        DB::table('moreplus_restock_write_claims')->where('id', $id)->where('status', 'sent_once')->update(['status' => $state, 'acknowledgement' => $ack ? json_encode($ack, JSON_THROW_ON_ERROR) : null, 'updated_at' => now()]);
    }
}
