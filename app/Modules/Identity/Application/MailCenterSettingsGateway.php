<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\Http;
use Throwable;

final class MailCenterSettingsGateway
{
    public function supportWorkspaceEnabled(User $actor, ?string $mailbox = null): bool
    {
        return config('byl_mail_center.support_workspace') === true && SupportTriageAccess::allows($actor)
            && app()->environment(['local', 'testing', 'production'])
            && ($mailbox === null || $mailbox === SupportTriageAccess::mailbox());
    }

    public function adminSupportWorkspaceEnabled(User $actor, ?string $mailbox = null): bool
    {
        $support = SupportTriageAccess::mailbox();
        $pinned = (string) config('byl_mail_center.support_read.admin_actor', '');

        return $support !== null && config('byl_mail_center.support_workspace') === true
            && ! SupportTriageAccess::allows($actor) && SupportTriageAccess::canSwitch($actor)
            && app()->environment(['local', 'testing', 'production'])
            && preg_match('/^erp-[1-9][0-9]{0,18}$/D', $pinned)
            && $pinned === 'erp-'.(string) $actor->getAuthIdentifier()
            && ($mailbox === null || $mailbox === $support);
    }

    public function workspaceEnabled(User $actor, ?string $mailbox = null): bool
    {
        if ($this->supportWorkspaceEnabled($actor)) return $this->supportWorkspaceEnabled($actor, $mailbox);
        if ($mailbox !== null && $this->adminSupportWorkspaceEnabled($actor, $mailbox)) return true;
        if (app()->environment(['local','testing'])) {
            return config('byl_mail_center.pilot') === true && config('byl_mail_center.workspace_pilot') === true;
        }
        $approved = (string) config('byl_mail_center.workspace_mailbox');
        return app()->environment('production') && config('byl_mail_center.production_settings') === true
            && !config('byl_mail_center.pilot') && !config('byl_mail_center.workspace_pilot')
            && config('byl_mail_center.production_actor') === 'erp-'.$actor->getAuthIdentifier()
            && preg_match('/^[a-f0-9]{32}$/D', $approved) && ($mailbox === null || $mailbox === $approved);
    }

    /** No external mailbox calls from ERP. Only a signed private service request. */
    public function call(User $actor, string $method, string $path, array $data = [], ?string $settingsMailbox = null): array
    {
        if (! $actor->is_active || DealerAccountAccess::external($actor)) {
            return ['status' => 403, 'data' => []];
        }
        $localPilot = config('byl_mail_center.pilot') && app()->environment(['local', 'testing']);
        $supportMailbox = SupportTriageAccess::mailbox();
        $adminSupportPath = $supportMailbox !== null && (
            ($path === '/v1/settings' && $settingsMailbox === $supportMailbox)
            || str_starts_with($path, '/v1/mailboxes/'.$supportMailbox.'/'));
        $support = $this->supportWorkspaceEnabled($actor)
            || ($adminSupportPath && $this->adminSupportWorkspaceEnabled($actor, $supportMailbox));
        $supportRead = (array) config('byl_mail_center.support_read', []);
        $productionSupport = $support && app()->environment('production')
            && ! config('byl_mail_center.pilot')
            && (string) ($supportRead['endpoint'] ?? '') !== ''
            && (string) ($supportRead['endpoint'] ?? '') !== (string) config('byl_mail_center.endpoint')
            && (string) ($supportRead['signing_key_file'] ?? '') !== ''
            && (string) ($supportRead['signing_key_file'] ?? '') !== (string) config('byl_mail_center.signing_key_file');
        $productionPilot = app()->environment('production')
            && config('byl_mail_center.production_settings') === true
            && ! config('byl_mail_center.pilot')
            && config('byl_mail_center.transport') === 'private_tls'
            && (string) config('byl_mail_center.signing_key_file', '') !== ''
            && (string) config('byl_mail_center.signing_key', '') === ''
            && (string) config('byl_mail_center.production_actor', '') === 'erp-'.(string) $actor->getAuthIdentifier()
            && filter_var(config('byl_mail_center.production_address', ''), FILTER_VALIDATE_EMAIL) !== false;
        if (! $localPilot && ! $productionPilot && ! $productionSupport) {
            return ['status' => 503, 'data' => []];
        }
        if ($support) {
            // A Support reader cannot write to the archive or fall back to the Andy service.
            // Only Vita may request the existing canonical incremental writer task.
            $prefix = '/v1/mailboxes/'.SupportTriageAccess::mailbox().'/';
            $allowed = $method === 'GET' && $data === [] && ($path === '/v1/settings'
                || (str_starts_with($path, $prefix) && preg_match(
                    '~^(?:folders/(?:inbox|sent)(?:/[1-9][0-9]{0,9}/[1-9][0-9]{0,9})?|messages/[a-f0-9]{32}(?:/attachments/[1-9][0-9]{0,5})?)$~D',
                    substr($path, strlen($prefix)))));
            $allowed = $allowed || ($method === 'POST' && str_starts_with($path, $prefix)
                && preg_match('~^folders/(?:inbox|sent|all_mail)/search$~D', substr($path, strlen($prefix))));
            $allowed = $allowed || ($this->supportWorkspaceEnabled($actor, $supportMailbox)
                && $path === $prefix.'sync/inbox' && $data === []
                && in_array($method, ['GET','POST'], true));
            if (! $allowed) return ['status' => 403, 'data' => []];
        } elseif ($productionPilot) {
            $allowed = $method === 'GET' && $path === '/v1/settings';
            $allowed = $allowed || ($method === 'POST' && $path === '/v1/settings/provision'
                && ($data['kind'] ?? null) === 'personal' && ($data['sync_days'] ?? null) === 30
                && is_string($data['address'] ?? null)
                && strcasecmp($data['address'], (string) config('byl_mail_center.production_address')) === 0);
            $allowed = $allowed || ($method === 'POST'
                && preg_match('~^/v1/mailboxes/[a-f0-9]{32}/(?:settings|test)$~D', $path)
                && (str_ends_with($path, '/test') || ($data['days'] ?? null) === 30));
            if ($this->workspaceEnabled($actor)) {
                $prefix = '/v1/mailboxes/'.config('byl_mail_center.workspace_mailbox').'/';
                $allowed = ($method === 'GET' && $path === '/v1/settings') ||
                    (str_starts_with($path, $prefix) && preg_match($method === 'GET'
                        ? '~^(?:tags|sync/(?:inbox|sent)|folders/(?:inbox|sent)(?:/[0-9]+/[0-9]+)?|messages/[a-f0-9]{32}(?:/attachments/[0-9]+)?|outbox(?:/[a-f0-9]{32}|/operations(?:/[a-f0-9]{64})?)?)$~D'
                        : '~^(?:tags|sync/(?:inbox|sent)|folders/(?:inbox|sent|all_mail)/search|outbox)$~D', substr($path, strlen($prefix)))
                        && in_array($method, ['GET','POST'], true));
            }
            if (! $allowed) {
                return ['status' => 403, 'data' => []];
            }
        }
        if ($productionSupport) {
            $endpoint = (string) $supportRead['endpoint'];
            $key = MailCenterSigningKey::resolve((string) $supportRead['signing_key_file'], '');
            $transport = MailCenterPrivateTransport::options($endpoint, 'private_tls',
                (string) ($supportRead['private_peer'] ?? ''), (string) ($supportRead['private_ca'] ?? ''));
        } else {
            $endpoint = (string) config('byl_mail_center.endpoint');
            $key = MailCenterSigningKey::resolve((string) config('byl_mail_center.signing_key_file', ''),
                (string) config('byl_mail_center.signing_key', ''));
            $transport = MailCenterPrivateTransport::options($endpoint, (string) config('byl_mail_center.transport', 'loopback'),
                (string) config('byl_mail_center.private_peer', ''), (string) config('byl_mail_center.private_ca', ''));
        }
        if ($transport === null || ! is_string($key) || strlen($key) !== 32) {
            return ['status' => 503, 'data' => []];
        }
        try {
            require_once base_path('apps/byl-mail-center/erp_contract.php');
            $body = $method === 'POST' ? json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '';
            $response = MailCenterReadConnectRetry::run($productionSupport || $productionPilot, $method, $path, $data,
                function (\Closure $onStats) use ($actor, $key, $method, $path, $body, $data, $transport, $endpoint) {
                    // Fresh timestamp and nonce for every independently signed attempt.
                    $headers = \bylMailCenterHeaders($key, $method, $path, 'erp-'.(string) $actor->getAuthIdentifier(), (string) time(), bin2hex(random_bytes(16)), $body);
                    $client = Http::acceptJson()->withHeaders($headers)->connectTimeout(2)->timeout((str_ends_with($path, '/search') || (str_ends_with($path, '/tags') && ($data['op'] ?? null) === 'view')) ? 20 : 5)->withoutRedirecting()->withOptions($transport + ['on_stats' => $onStats]);
                    if ($method === 'POST') {
                        $client = $client->withBody($body, 'application/json');
                    }

                    return $client->send($method, $endpoint.$path);
                });
            $payload = $response->json();
            $result=['status' => $response->status(), 'data' => is_array($payload) ? $payload : []];
            // Numeric duration only; do not propagate arbitrary upstream HTTP headers.
            if ($response->status() === 200 && $method === 'GET'
                && preg_match('~^/v1/mailboxes/[a-f0-9]{32}/messages/[a-f0-9]{32}$~D', $path)
                && preg_match('/^mail_service;dur=([0-9]{1,6}(?:\.[0-9]{1,3})?)$/D', (string) $response->header('Server-Timing'), $match)) {
                $result['mail_service_ms']=(float) $match[1];
            }
            return $result;
        } catch (Throwable) {
            // Never report an exception carrying provider credentials, signed body or headers.
            return ['status' => 503, 'data' => []];
        }
    }
}
