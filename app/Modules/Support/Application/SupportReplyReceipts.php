<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Only future, observed Vita reply jobs. No historical matching or email content. */
final class SupportReplyReceipts
{
    public function enabledFor(User $actor, string $mailbox): bool
    {
        return config('ticket_os.support_reply_receipts_enabled') === true
            && config('ticket_os.support_mail_integration_enabled') === true
            && SupportTriageAccess::allows($actor) && SupportTriageAccess::mailbox() === $mailbox
            && Schema::hasTable('support_reply_receipts') && Schema::hasTable('support_mail_index');
    }

    public function remember(User $actor, string $mailbox, string $source, array $receipt, bool $alreadyListed): void
    {
        $job = $receipt['id'] ?? null;
        if (!$this->enabledFor($actor, $mailbox) || !$this->opaque($source) || !$this->opaque($job)) return;

        // Never invent an association for an existing, historically untracked job.
        $state = $receipt['state'] ?? $receipt['status'] ?? null;
        // A fresh submission is normally queued/submitted. An untracked already-accepted
        // replay must remain unknown, even if the old job fell outside the bounded list.
        if (!$alreadyListed && in_array($state, ['submitted', 'queued'], true) && DB::table('support_mail_index')->where('id', $source)->where('direction', 'inbox')->exists()) {
            DB::table('support_reply_receipts')->insertOrIgnore([
                'mailbox' => $mailbox, 'job_id' => $job, 'actor_id' => $actor->id,
                'source_message_id' => $source,
            ]);
        }
        $this->observe($actor, $mailbox, [$receipt]);
    }

    public function observe(User $actor, string $mailbox, array $receipts): void
    {
        if (!$this->enabledFor($actor, $mailbox)) return;
        foreach ($receipts as $receipt) {
            if (!is_array($receipt)) continue;
            $job = $receipt['id'] ?? null;
            $acceptedAt = $receipt['accepted_at'] ?? null;
            if (($receipt['state'] ?? $receipt['status'] ?? null) !== 'accepted'
                || !$this->opaque($job) || !is_int($acceptedAt) || $acceptedAt <= 0 || $acceptedAt > 4102444800) continue;
            // Accepted time is from the signed service receipt, never the job creation time.
            // First observation wins; an unrelated actor/job/source cannot rewrite this record.
            DB::table('support_reply_receipts')->where('mailbox', $mailbox)->where('actor_id', $actor->id)
                ->where('job_id', $job)->whereNull('accepted_at')->update(['accepted_at' => $acceptedAt]);
        }
    }

    private function opaque(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value) === 1;
    }
}
