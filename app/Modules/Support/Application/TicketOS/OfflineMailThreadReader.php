<?php

namespace App\Modules\Support\Application\TicketOS;

/** Default until Mail Center thread ACL contract is jointly accepted. */
final class OfflineMailThreadReader implements MailThreadReader
{
    public function canReference(int $actorId,string $mailboxRef,string $threadRef):bool
    {
        throw new \RuntimeException('Mail Center thread adapter not configured.');
    }
}
