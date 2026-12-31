<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Experience\Controllers\MailboxWorkspaceController;
use App\Modules\Identity\Infrastructure\Models\User;
use Symfony\Component\HttpFoundation\Response;

/** The only sending path is the existing ERP provider adapter. No native Koi SMTP or worker. */
class MailNativeCanonicalSender
{
    public function __construct(private readonly VitaSupportOutbox $outbox, private readonly MailboxWorkspaceController $workspace, private readonly MailNativeReadProjection $reader) {}

    public function allowed(User $actor, string $mailbox): bool
    {
        if (config('mail-native.send_enabled') !== true) {
            return false;
        }
        if ($mailbox === MailNativeGretaAliasScope::mailbox()) {
            return $this->aliasProfile($actor, $mailbox) !== null;
        }
        if ($this->outbox->applies($actor, $mailbox)) {
            return $this->outbox->live($actor, $mailbox);
        }

        return $this->genericProfile($actor, $mailbox) !== null;
    }

    public function sourceQuoteImages(User $actor, string $mailbox): bool
    {
        if (config('mail-native.vita_source_quote_images_enabled') !== true || ! $this->outbox->applies($actor, $mailbox)) {
            return false;
        }
        $result = $this->outbox->call($actor, $mailbox, 'GET');

        return ($result['status'] ?? null) === 200 && ($result['data']['source_quote_images'] ?? null) === true;
    }

    /** UI capability projection from the current signed directory result.
     * Submit/recovery/signature mutations continue to use allowed() and fresh profile(). */
    public function projectDirectory(User $actor, array $row): array
    {
        if (config('mail-native.send_enabled') !== true) {
            return ['send' => false, 'generic' => null];
        }
        if ($row['id'] === SupportTriageAccess::mailbox()) {
            return ['send' => $this->allowed($actor, $row['id']), 'generic' => null];
        }
        $generic = app(MailNativeGenericScope::class)->projectionProfile($actor, $row);

        return ['send' => $generic !== null, 'generic' => $generic];
    }

    public function genericProfile(User $actor, string $mailbox, bool $requireAvailable = false): ?array
    {
        return $mailbox === MailNativeGretaAliasScope::mailbox() ? null : app(MailNativeGenericScope::class)->profile($actor, $mailbox, $requireAvailable);
    }

    public function aliasProfile(User $actor, string $mailbox): ?array
    {
        return $mailbox === MailNativeGretaAliasScope::mailbox() ? app(MailNativeGretaAliasScope::class)->profile($actor) : null;
    }

    public function signature(User $actor, string $mailbox): array
    {
        abort_unless($this->allowed($actor, $mailbox), 403);

        return app(MailSignatureService::class)->current($actor, $mailbox === MailNativeGretaAliasScope::mailbox() ? 'greta' : $mailbox);
    }

    private function result(Response $res): array
    {
        return ['status' => $res->getStatusCode(), 'data' => json_decode($res->getContent(), true) ?: []];
    }

    /** Independent metadata view of the existing sender ledger; no second queue or retry path. */
    public function receipts(User $actor, string $mailbox): array
    {
        $this->reader->account($actor, $mailbox, false);
        abort_unless($this->allowed($actor, $mailbox), 403);
        if ($mailbox === MailNativeGretaAliasScope::mailbox()) {
            $alias = $this->aliasProfile($actor, $mailbox);
            abort_unless($alias !== null, 403);
            $rows = $alias['items'];
        } elseif ($this->outbox->applies($actor, $mailbox)) {
            $result = $this->outbox->call($actor, $mailbox, 'GET');
            abort_unless($result['status'] === 200, 503);
            $rows = $result['data']['items'] ?? null;
        } else {
            $generic = $this->genericProfile($actor, $mailbox);
            abort_unless($generic !== null, 403);
            $rows = $generic['items'];
        }
        abort_unless(is_array($rows) && array_is_list($rows) && count($rows) <= 100, 503);
        $items = [];
        foreach ($rows as $row) {
            abort_unless(is_array($row) && is_string($row['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $row['id']), 503);
            $state = $row['state'] ?? null;
            abort_unless(in_array($state, ['submitted', 'queued', 'sending', 'accepted', 'failed', 'uncertain', 'unknown', 'rejected', 'blocked'], true), 503);
            abort_if(isset($items[$row['id']]), 503);
            if ($state === 'accepted' && (! is_int($row['accepted_at'] ?? null) || $row['accepted_at'] <= 0)) {
                $state = 'uncertain';
            }
            $items[$row['id']] = ['id' => $row['id'], 'state' => $state, 'subject' => $row['subject'] ?? '',
                'to' => $row['to'] ?? '', 'date' => $row['date_header'] ?? '', 'sourceId' => $row['source_message_id'] ?? null,
                'acceptedAt' => $state === 'accepted' ? $row['accepted_at'] : null];
        }

        return ['items' => array_values($items), 'recentOnly' => true];
    }

    /** Verify an exact provider-receipt-to-original association, never guess by subject or recipient. */
    public function receiptArchive(User $actor, string $mailbox, string $job): array
    {
        $this->reader->account($actor, $mailbox, false);
        abort_unless($this->allowed($actor, $mailbox), 403);
        if (! $this->outbox->applies($actor, $mailbox)) {
            return ['state' => 'unverified'];
        } // generic archive identity has not been linked by a signed provider receipt
        $receipt = $this->outbox->call($actor, $mailbox, 'GET', $job);
        abort_unless($receipt['status'] === 200, $receipt['status'] === 404 ? 404 : 503);
        $row = $receipt['data'];
        abort_unless(($row['id'] ?? null) === $job && ($row['state'] ?? null) === 'accepted' && is_int($row['accepted_at'] ?? null) && $row['accepted_at'] > 0, 409);
        $addresses = $row['recipient_addresses'] ?? [];
        if (! is_array($addresses) || count($addresses) !== 1) {
            return ['state' => 'unverified'];
        }
        $r = app(MailCustomerCommunication::class)->query($actor, $mailbox, $job, ['kind' => 'receipt', 'page' => 0, 'address' => $addresses[0]]);
        abort_unless($r['status'] === 200, 503);
        foreach ($r['data']['archive_links'] ?? [] as $link) {
            if ($link['job'] === $job) {
                $nativeId = $mailbox.'~'.$link['message'].'~sent';
                // Independent original ACL and folder identity check.
                $this->reader->detail($actor, $nativeId);

                return ['state' => 'archived', 'originalId' => $nativeId];
            }
        }

        return ['state' => ($r['data']['complete'] ?? false) ? 'pending_archive' : 'unverified'];
    }

    public function submit(User $actor, string $mailbox, array $data): array
    {
        abort_unless($this->allowed($actor, $mailbox), 403);

        if ($mailbox === MailNativeGretaAliasScope::mailbox()) {
            return app(MailNativeGretaAliasScope::class)->submit($actor, $data);
        }
        if (! $this->outbox->applies($actor, $mailbox) && isset($data['forward_source'])) {
            $source = $data['forward_source'];
            abort_unless(is_string($source) && preg_match('/^[a-f0-9]{32}$/D', $source) && ! isset($data['reply_to']), 422);
            $this->reader->detail($actor, $mailbox.'~'.$source.'~inbox');
            unset($data['forward_source']); // legacy generic forwards are new messages
        }

        return $this->result($this->workspace->send($this->reader->request($actor, $mailbox, $data), $mailbox));
    }

    public function recover(User $actor, string $mailbox, array $data): array
    {
        abort_unless($this->allowed($actor, $mailbox), 403);

        if ($mailbox === MailNativeGretaAliasScope::mailbox()) {
            return app(MailNativeGretaAliasScope::class)->recover($actor, $data['idempotency_key'] ?? '');
        }
        if (! $this->outbox->applies($actor, $mailbox)) {
            return app(MailNativeGenericScope::class)->recover($actor, $mailbox, $data['idempotency_key'] ?? '');
        }

        return $this->result($this->workspace->recoverSend($this->reader->request($actor, $mailbox, $data), $mailbox));
    }
}
