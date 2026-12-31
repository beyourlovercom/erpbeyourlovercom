<?php

namespace App\Modules\Logistics\Application\Email;

use App\Modules\Identity\Application\MailSignatureService;
use App\Modules\Identity\Infrastructure\Models\User;
use Throwable;

/** Existing authorized actor identities are choices, not implicit automation grants. */
final class ShippingSenderDirectory
{
    public const DEFAULT = 'shipping@beyourlover.com';

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-z0-9][a-z0-9._+\-]{0,63}@beyourlover\.com\z/D', $value) === 1 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function verifiedAddresses(): array
    {
        return array_values(array_unique(array_filter((array) config('shipping_email.verified_senders', []), [self::class, 'valid'])));
    }

    public static function verified(string $sender): bool
    {
        return in_array($sender, self::verifiedAddresses(), true);
    }

    public function choices(?User $actor = null, ?string $current = null): array
    {
        $rows = [self::DEFAULT => ['sender' => self::DEFAULT, 'suggested' => true, 'manual_authorized' => false, 'verified' => self::verified(self::DEFAULT), 'selectable' => true]];
        // The independent provider profile may be granted for automation even
        // when this admin does not use the address as a personal mailbox.
        foreach (self::verifiedAddresses() as $sender) {
            $rows[$sender] = ['sender' => $sender, 'suggested' => $sender === self::DEFAULT, 'manual_authorized' => false, 'verified' => true, 'selectable' => true];
        }
        if ($actor?->is_active && $actor->can('system.permissions.manage')) {
            try {
                foreach (app(MailSignatureService::class)->targets($actor) as $row) {
                    $sender = $row['sender'] ?? null;
                    if (($row['canSend'] ?? false) !== true || ! self::valid($sender)) {
                        continue;
                    }
                    $rows[$sender] = ['sender' => $sender, 'suggested' => $sender === self::DEFAULT, 'manual_authorized' => true, 'verified' => self::verified($sender), 'selectable' => true];
                }
            } catch (Throwable) {/* do not guess or grant another actor's mailbox */
            }
        }
        if (self::valid($current) && ! isset($rows[$current])) {
            $rows[$current] = ['sender' => $current, 'suggested' => false, 'manual_authorized' => false, 'verified' => false, 'selectable' => false];
        }

        return array_values($rows);
    }

    public function selectable(string $sender, ?User $actor): bool
    {
        if (! self::valid($sender)) {
            return false;
        }
        if ($sender === self::DEFAULT || self::verified($sender)) {
            return true;
        }
        foreach ($this->choices($actor) as $row) {
            if ($row['sender'] === $sender && $row['selectable']) {
                return true;
            }
        }

        return false;
    }
}
