<?php

namespace App\Modules\Support\Application\TicketOS;

/**
 * Local consumer port; NOT the agreed Mail Center HTTP contract.
 * No credentials, body, attachment or network access.
 * A production adapter must reauthorize actor and mailbox/thread scope.
 */
interface MailThreadReader
{
    public function canReference(int $actorId, string $mailboxRef, string $threadRef): bool;
}
