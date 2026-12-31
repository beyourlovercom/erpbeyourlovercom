<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;

/** Explicitly opt-in generic sender adapter. Existing signed generic grant,
 * provider receipt protocol and native actor must all agree. No Support/alias
 * fallback, no new worker, no SMTP from ERP. */
final class MailNativeGenericScope
{
    public function __construct(private readonly MailCenterSettingsGateway $gateway) {}

    public function profile(User $actor, string $mailbox, bool $requireAvailable = false): ?array
    {
        if (config('mail-native.send_enabled') !== true || config('mail-native.generic_send_enabled') !== true
            || $mailbox === SupportTriageAccess::mailbox() || ! preg_match('/^[a-f0-9]{32}$/D', $mailbox)
            || ! $this->gateway->workspaceEnabled($actor, $mailbox)) {
            return null;
        }
        $res = $this->gateway->call($actor, 'GET', '/v1/settings', [], $mailbox);
        if ($res['status'] !== 200) {
            // A fresh explicit denial is not the same as an unavailable provider.
            abort_if($requireAvailable && ! in_array($res['status'], [401, 403], true), 503);

            return null;
        }
        $directory = $res['data']['mailboxes'] ?? null;
        if (! is_array($directory) || ! array_is_list($directory)) {
            abort_if($requireAvailable, 503);

            return null;
        }
        $rows = array_values(array_filter($directory, fn ($r) => is_array($r) && ($r['id'] ?? null) === $mailbox));
        if (count($rows) !== 1) {
            abort_if($requireAvailable && count($rows) > 1, 503);

            return null;
        }
        $row = $rows[0];
        if (($row['read'] ?? false) !== true || ($row['send'] ?? false) !== true || ($row['enabled'] ?? false) !== true || ! filter_var($row['address'] ?? null, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $this->receiptProfile($actor, $mailbox, $row['address'], $requireAvailable);
    }

    /** Projection only: this row originates from the same request's signed
     * nativeDirectoryRows response, never caller input. The marker GET still
     * independently checks the current read/send grant. All real actions use profile(). */
    public function projectionProfile(User $actor, array $row): ?array
    {
        $mailbox = $row['id'] ?? null;
        if (config('mail-native.send_enabled') !== true || config('mail-native.generic_send_enabled') !== true
            || ! is_string($mailbox) || $mailbox === SupportTriageAccess::mailbox()
            || $mailbox === MailNativeGretaAliasScope::mailbox() || ! preg_match('/^[a-f0-9]{32}$/D', $mailbox)
            || ($row['enabled'] ?? false) !== true || ($row['legacy_send'] ?? false) !== true
            || ! filter_var($row['address'] ?? null, FILTER_VALIDATE_EMAIL) || ! $this->gateway->workspaceEnabled($actor, $mailbox)) {
            return null;
        }

        return $this->receiptProfile($actor, $mailbox, $row['address']);
    }

    private function receiptProfile(User $actor, string $mailbox, string $address, bool $requireAvailable = false): ?array
    {
        $receipt = $this->gateway->call($actor, 'GET', '/v1/mailboxes/'.$mailbox.'/outbox/operations');
        $data = $receipt['data'] ?? [];
        if ($receipt['status'] !== 200) {
            abort_if($requireAvailable && ! in_array($receipt['status'], [401, 403], true), 503);

            return null;
        }
        if (($data['operation_receipt'] ?? false) !== true || ($data['version'] ?? null) !== 1 || ! is_array($data['items'] ?? null) || ! array_is_list($data['items']) || count($data['items']) > 20) {
            abort_if($requireAvailable, 503);

            return null;
        }

        $seen = [];
        foreach ($data['items'] as $job) {
            if (! is_array($job) || ! is_string($job['id'] ?? null) || ! preg_match('/^[a-f0-9]{32}$/D', $job['id'])
                || isset($seen[$job['id']]) || ! in_array($job['state'] ?? null, ['queued', 'sending', 'accepted', 'failed', 'uncertain'], true)
                || ! array_key_exists('accepted_at', $job) || ($job['accepted_at'] !== null && (! is_int($job['accepted_at']) || $job['accepted_at'] <= 0))) {
                abort_if($requireAvailable, 503);

                return null;
            }
            $seen[$job['id']] = true;
        }

        return ['address' => $address, 'inlineImages' => config('byl_mail_center.inline_images_enabled') === true, 'items' => $data['items']];
    }

    public function recover(User $actor, string $mailbox, string $operation): array
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $operation) && $this->profile($actor, $mailbox) !== null, 403);
        $r = $this->gateway->call($actor, 'GET', '/v1/mailboxes/'.$mailbox.'/outbox/operations/'.$operation);
        if ($r['status'] !== 200) {
            return $r;
        }
        $d = $r['data'] ?? [];
        abort_unless(is_string($d['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $d['id'])
            && in_array($d['state'] ?? null, ['queued', 'sending', 'accepted', 'failed', 'uncertain'], true)
            && array_key_exists('accepted_at', $d) && ($d['accepted_at'] === null || is_int($d['accepted_at']) && $d['accepted_at'] > 0), 503);

        return ['status' => 200, 'data' => $d];
    }
}
