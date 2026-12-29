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
        return config('mail-native.send_enabled') === true && $this->outbox->applies($actor, $mailbox) && $this->outbox->live($actor, $mailbox);
    }

    public function signature(User $actor, string $mailbox): array
    {
        abort_unless($this->allowed($actor, $mailbox), 403);

        return app(MailSignatureService::class)->current($actor, $mailbox);
    }

    private function result(Response $res): array
    {
        return ['status' => $res->getStatusCode(), 'data' => json_decode($res->getContent(), true) ?: []];
    }

    public function submit(User $actor, string $mailbox, array $data): array
    {
        abort_unless($this->allowed($actor, $mailbox), 403);

        return $this->result($this->workspace->send($this->reader->request($actor, $mailbox, $data), $mailbox));
    }

    public function recover(User $actor, string $mailbox, array $data): array
    {
        abort_unless($this->allowed($actor, $mailbox), 403);

        return $this->result($this->workspace->recoverSend($this->reader->request($actor, $mailbox, $data), $mailbox));
    }
}
