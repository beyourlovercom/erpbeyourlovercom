<?php

namespace App\Modules\Support\Application\TicketOS;

/** Synthetic test fixture only; never bind as a production provider. */
final class MockMailThreadReader implements MailThreadReader
{
    public function __construct(private readonly array $grants = []) {}

    public function canReference(int $actorId, string $mailboxRef, string $threadRef): bool
    {
        return in_array([$actorId, $mailboxRef, $threadRef], $this->grants, true);
    }
}
