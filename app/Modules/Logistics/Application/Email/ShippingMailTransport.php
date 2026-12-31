<?php

namespace App\Modules\Logistics\Application\Email;

interface ShippingMailTransport
{
    /** Submit the immutable message at most once. An ambiguous result is never a resend instruction. */
    public function submit(array $payload, string $idempotencyKey): array;

    /** Read the exact provider operation receipt without submitting a message. */
    public function status(string $idempotencyKey): array;
}
