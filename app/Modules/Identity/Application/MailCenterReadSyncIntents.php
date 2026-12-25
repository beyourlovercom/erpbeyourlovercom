<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MailCenterReadSyncIntents
{
    private const TABLE = 'mail_center_read_sync_intents';

    private function allowed(string $mailbox, int $actor): bool
    {
        return config('byl_mail_center.read_sync.enabled') === true && config('byl_mail_center.support_workspace') === true && SupportTriageAccess::mailbox() === $mailbox
            && SupportTriageAccess::allows(User::query()->find($actor));
    }

    private function opaque(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
    }

    public function enqueue(string $mailbox, string $message, int $actor, bool $desired, bool $historical = false): bool
    {
        if (! $this->allowed($mailbox, $actor) || ! $this->opaque($message) || ($historical && (! $desired || config('byl_mail_center.read_sync.historical_enabled') !== true))) {
            return false;
        }
        if ($historical && ! DB::table('mail_center_read_marks')->where('mailbox', $mailbox)->where('message', $message)->where('origin', 'erp')->exists()) {
            return false;
        }

        return DB::transaction(function () use ($mailbox, $message, $actor, $desired, $historical) {
            $q = DB::table(self::TABLE)->where('mailbox', $mailbox)->where('message', $message);
            $old = $q->lockForUpdate()->first();
            // A historical backfill never replaces any newer explicit operation.
            if ($historical && $old) {
                return false;
            }
            if ($old && (bool) $old->desired === $desired && in_array($old->status, ['pending', 'leased', 'unknown', 'completed'], true)) {
                return false;
            }
            $fields = ['operation_id' => (string) Str::uuid(), 'generation' => $old ? ((int) $old->generation + 1) : 1, 'actor_id' => $actor, 'desired' => $desired,
                'historical' => $historical, 'status' => 'pending', 'lease_id' => null, 'lease_until' => null, 'failure_code' => null, 'updated_at' => now()];
            if ($old) {
                $q->update($fields);
            } else {
                DB::table(self::TABLE)->insert($fields + ['mailbox' => $mailbox, 'message' => $message, 'created_at' => now()]);
            }

            return true;
        }, 3);
    }

    public function claim(string $mailbox, int $limit = 16): array
    {
        if (config('byl_mail_center.read_sync.enabled') !== true || SupportTriageAccess::mailbox() !== $mailbox) {
            return [];
        }

        return DB::transaction(function () use ($mailbox, $limit) {
            $rows = DB::table(self::TABLE)->where('mailbox', $mailbox)->where(function ($q) {
                $q->whereIn('status', ['pending', 'unknown'])->orWhere(fn ($q) => $q->where('status', 'leased')->where('lease_until', '<=', now()));
            })->when(config('byl_mail_center.read_sync.historical_enabled') !== true, fn ($q) => $q->where('historical', false))->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderBy('updated_at')->orderBy('operation_id')->limit(max(1, min(16, $limit)))->lockForUpdate()->get();
            $out = [];
            foreach ($rows as $r) {
                if (! $this->allowed($mailbox, (int) $r->actor_id)) {
                    continue;
                }
                $lease = (string) Str::uuid();
                DB::table(self::TABLE)->where('operation_id', $r->operation_id)->update(['status' => 'leased', 'lease_id' => $lease, 'lease_until' => now()->addMinutes(2), 'updated_at' => now()]);
                $out[] = ['mailbox' => $mailbox, 'message' => $r->message, 'operation_id' => $r->operation_id, 'generation' => (int) $r->generation,
                    'lease_id' => $lease, 'desired' => (bool) $r->desired, 'historical' => (bool) $r->historical];
            }

            return $out;
        });
    }

    public function receipt(string $mailbox, string $operation, int $generation, string $lease, array $receipt): bool
    {
        if (config('byl_mail_center.read_sync.enabled') !== true || SupportTriageAccess::mailbox() !== $mailbox) {
            return false;
        }

        return DB::transaction(function () use ($mailbox, $operation, $generation, $lease, $receipt) {
            $row = DB::table(self::TABLE)->where('mailbox', $mailbox)->where('operation_id', $operation)->lockForUpdate()->first();
            if (! $row || (int) $row->generation !== $generation || $row->lease_id !== $lease || $row->status !== 'leased' || ! $this->allowed($mailbox, (int) $row->actor_id)) {
                return false;
            }
            $status = $receipt['status'] ?? null;
            $patch = ['lease_id' => null, 'lease_until' => null, 'updated_at' => now()];
            if ($status === 'verified' && is_bool($receipt['seen'] ?? null) && $receipt['seen'] === (bool) $row->desired
                && is_int($receipt['epoch'] ?? null) && $receipt['epoch'] > 0 && $receipt['epoch'] <= 4294967295
                && is_int($receipt['uid'] ?? null) && $receipt['uid'] > 0 && $receipt['uid'] <= 4294967295) {
                $patch += ['status' => 'completed', 'confirmed_generation' => $generation, 'provider_epoch' => $receipt['epoch'], 'provider_uid' => $receipt['uid'],
                    'provider_seen' => $receipt['seen'], 'verified_at' => now(), 'failure_code' => null];
            } elseif ($status === 'conflict') {
                $patch += ['status' => 'conflict', 'failure_code' => 'identity_conflict'];
            } else {
                $patch += ['status' => 'unknown', 'failure_code' => 'verify_before_retry'];
            }
            DB::table(self::TABLE)->where('operation_id', $operation)->update($patch);

            return true;
        });
    }

    public function observationCandidates(string $mailbox, int $limit = 4): array
    {
        $actor = (int) config('support_triage.vita_actor_id');
        if (! $this->allowed($mailbox, $actor)) {
            return [];
        }
        $limit = max(1, min(4, $limit));
        $cutoff = now()->subHours(48)->timestamp;
        $existing = DB::table(self::TABLE)->where('mailbox', $mailbox)->where('status', 'completed')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('support_mail_index')->whereColumn('id', self::TABLE.'.message')->where('direction', 'inbox')->where('received_at', '>=', $cutoff))
            ->orderBy('verified_at')->orderBy('message')->limit($limit)->get(['message', 'generation', 'operation_id']);
        $existing = $existing->map(fn ($x) => ['message' => $x->message, 'generation' => (int) $x->generation, 'operation_id' => $x->operation_id])->all();
        $out = array_slice($existing, 0, intdiv($limit, 2));
        $reserved = count($out);
        $remaining = $limit - count($out);
        if ($remaining > 0) {
            $new = DB::table('support_mail_index')->where('direction', 'inbox')->where('received_at', '>=', $cutoff)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(self::TABLE)->where('mailbox', $mailbox)->whereColumn('message', 'support_mail_index.id'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mail_center_read_marks')->where('mailbox', $mailbox)->whereColumn('message', 'support_mail_index.id'))
                ->orderByDesc('received_at')->orderBy('id')->limit($remaining)->pluck('id');
            foreach ($new as $id) {
                $out[] = ['message' => $id, 'generation' => 0, 'operation_id' => null];
            }
        }

        return array_merge($out, array_slice($existing, $reserved, $limit - count($out)));
    }

    public function observe(string $mailbox, string $message, int $generation, ?string $operation, bool $seen, int $epoch, int $uid): bool
    {
        $actor = (int) config('support_triage.vita_actor_id');
        if (! $this->allowed($mailbox, $actor) || ! $this->opaque($message) || $epoch < 1 || $epoch > 4294967295 || $uid < 1 || $uid > 4294967295) {
            return false;
        }

        return DB::transaction(function () use ($mailbox, $message, $generation, $operation, $seen, $epoch, $uid, $actor) {
            $q = DB::table(self::TABLE)->where('mailbox', $mailbox)->where('message', $message);
            $row = $q->lockForUpdate()->first();
            $marks = DB::table('mail_center_read_marks')->where('mailbox', $mailbox)->where('message', $message);
            if (! DB::table('support_mail_index')->where('id', $message)->where('direction', 'inbox')->where('received_at', '>=', now()->subHours(48)->timestamp)->exists()) {
                return false;
            }
            if ($row) {
                if ($row->status !== 'completed' || (int) $row->generation !== $generation || $row->operation_id !== $operation) {
                    return false;
                }
                if ((int) $row->provider_epoch !== $epoch || (int) $row->provider_uid !== $uid) {
                    $q->update(['status' => 'conflict', 'failure_code' => 'identity_conflict', 'updated_at' => now()]);

                    return false;
                }
                $q->update(['desired' => $seen, 'provider_seen' => $seen, 'verified_at' => now(), 'updated_at' => now()]);
            } else {
                if ($generation !== 0 || $operation !== null || $marks->exists()) {
                    return false;
                }
                DB::table(self::TABLE)->insert(['mailbox' => $mailbox, 'message' => $message, 'operation_id' => (string) Str::uuid(), 'generation' => 0,
                    'actor_id' => $actor, 'desired' => $seen, 'historical' => false, 'status' => 'completed', 'confirmed_generation' => 0,
                    'provider_seen' => $seen, 'provider_epoch' => $epoch, 'provider_uid' => $uid, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
            // Provider changes must not impersonate a human actor, or enqueue another IMAP mutation.
            if ($seen) {
                DB::table('mail_center_read_marks')->insertOrIgnore(['mailbox' => $mailbox, 'message' => $message, 'actor_id' => 0, 'origin' => 'provider', 'read_at' => now()]);
            } else {
                $marks->delete();
            }

            return true;
        }, 3);
    }

    public function historicalPlan(bool $enqueue = false): array
    {
        $mailbox = SupportTriageAccess::mailbox();
        $actor = (int) config('support_triage.vita_actor_id');
        if (! $mailbox || ! SupportTriageAccess::allows(User::query()->find($actor))) {
            return ['eligible' => 0, 'queued' => 0];
        }
        $query = DB::table('mail_center_read_marks')->where('mailbox', $mailbox)->where('origin', 'erp')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(self::TABLE)->where('mailbox', $mailbox)->whereColumn('message', 'mail_center_read_marks.message'));
        $eligible = $query->count();
        $queued = 0;
        if ($enqueue && $this->allowed($mailbox, $actor) && config('byl_mail_center.read_sync.historical_enabled') === true) {
            foreach ($query->orderBy('read_at')->limit(200)->pluck('message') as $message) {
                if ($this->enqueue($mailbox, $message, $actor, true, true)) {
                    $queued++;
                }
            }
        }

        return ['eligible' => $eligible, 'queued' => $queued];
    }
}
