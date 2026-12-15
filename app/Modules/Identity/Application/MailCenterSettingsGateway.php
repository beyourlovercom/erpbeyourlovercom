<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\Http;
use Throwable;

final class MailCenterSettingsGateway
{
    /** No external mailbox calls from ERP. Only a signed private service request. */
    public function call(User $actor, string $method, string $path, array $data = []): array
    {
        if (! $actor->is_active || DealerAccountAccess::external($actor)) {
            return ['status' => 403, 'data' => []];
        }
        $localPilot = config('byl_mail_center.pilot') && app()->environment(['local', 'testing']);
        $productionPilot = app()->environment('production')
            && config('byl_mail_center.production_settings') === true
            && ! config('byl_mail_center.pilot')
            && config('byl_mail_center.transport') === 'private_tls'
            && (string) config('byl_mail_center.signing_key_file', '') !== ''
            && (string) config('byl_mail_center.signing_key', '') === ''
            && (string) config('byl_mail_center.production_actor', '') === 'erp-'.(string) $actor->getAuthIdentifier()
            && filter_var(config('byl_mail_center.production_address', ''), FILTER_VALIDATE_EMAIL) !== false;
        if (! $localPilot && ! $productionPilot) {
            $configuredActor = (string) config('byl_mail_center.production_actor', '');
            $outsideScope = app()->environment('production')
                && config('byl_mail_center.production_settings') === true
                && preg_match('/^erp-[1-9][0-9]{0,18}$/D', $configuredActor)
                && $configuredActor !== 'erp-'.(string) $actor->getAuthIdentifier();
            return ['status' => $outsideScope ? 403 : 503, 'data' => []];
        }
        if ($productionPilot) {
            $allowed = $method === 'GET' && $path === '/v1/settings';
            $allowed = $allowed || ($method === 'POST' && $path === '/v1/settings/provision'
                && ($data['kind'] ?? null) === 'personal' && ($data['sync_days'] ?? null) === 30
                && is_string($data['address'] ?? null)
                && strcasecmp($data['address'], (string) config('byl_mail_center.production_address')) === 0);
            $allowed = $allowed || ($method === 'POST'
                && preg_match('~^/v1/mailboxes/[a-f0-9]{32}/(?:settings|test)$~D', $path)
                && (str_ends_with($path, '/test') || ($data['days'] ?? null) === 30));
            if (! $allowed) {
                return ['status' => 403, 'data' => []];
            }
        }
        $endpoint = (string) config('byl_mail_center.endpoint');
        $key = MailCenterSigningKey::resolve((string) config('byl_mail_center.signing_key_file', ''),
            (string) config('byl_mail_center.signing_key', ''));
        $transport = MailCenterPrivateTransport::options($endpoint, (string) config('byl_mail_center.transport', 'loopback'),
            (string) config('byl_mail_center.private_peer', ''), (string) config('byl_mail_center.private_ca', ''));
        if ($transport === null || ! is_string($key) || strlen($key) !== 32) {
            return ['status' => 503, 'data' => []];
        }
        try {
            require_once base_path('apps/byl-mail-center/erp_contract.php');
            $body = $method === 'POST' ? json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '';
            $headers = \bylMailCenterHeaders($key, $method, $path, 'erp-'.(string) $actor->getAuthIdentifier(), (string) time(), bin2hex(random_bytes(16)), $body);
            $client = Http::acceptJson()->withHeaders($headers)->connectTimeout(2)->timeout(5)->withoutRedirecting()->withOptions($transport);
            if ($method === 'POST') {
                $client = $client->withBody($body, 'application/json');
            }
            $response = $client->send($method, $endpoint.$path);
            $payload = $response->json();
            return ['status' => $response->status(), 'data' => is_array($payload) ? $payload : []];
        } catch (Throwable) {
            // Never report an exception carrying provider credentials, signed body or headers.
            return ['status' => 503, 'data' => []];
        }
    }
}
