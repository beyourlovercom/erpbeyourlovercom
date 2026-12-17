<?php

namespace App\Modules\Identity\Application;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Read one fixed workspace projection; a browser never chooses the service identity or route. */
final class ExmailInboxGateway
{
    public function read(string $source): ?array
    {
        if (config('byl_mail_center.exmail_read_enabled') !== true
            || ! in_array($source, ['andy', 'hiko', 'pr', 'support', 'newsletter'], true)
            || config('byl_mail_center.transport') !== 'private_tls'
            || config('byl_mail_center.signing_key') !== '') {
            return null;
        }
        $target = config('byl_mail_center.exmail_sources.'.$source);
        $id = $target['mailbox'] ?? null;
        $actor = $target['actor'] ?? null;
        if (! is_string($id) || ! preg_match('/^[a-f0-9]{32}$/D', $id)
            || ! is_string($actor) || ! preg_match('/^exmail-read-[a-z0-9-]{1,40}$/D', $actor)) {
            return null;
        }

        try {
            $endpoint = (string) config('byl_mail_center.endpoint');
            $options = MailCenterPrivateTransport::options($endpoint, 'private_tls',
                (string) config('byl_mail_center.private_peer'), (string) config('byl_mail_center.private_ca'));
            $keyFile = (string) config('byl_mail_center.signing_key_file');
            $key = $keyFile === '' ? null : MailCenterSigningKey::resolve($keyFile);
            if ($options === null || $key === null) {
                return null;
            }

            require_once base_path('apps/byl-mail-center/erp_contract.php');
            $path = '/v1/mailboxes/'.$id.'/folders/inbox';
            $headers = \bylMailCenterHeaders($key, 'GET', $path, $actor, (string) time(), bin2hex(random_bytes(16)), '');
            $response = Http::acceptJson()->withHeaders($headers)->connectTimeout(2)->timeout(5)
                ->withoutRedirecting()->withOptions($options)->get($endpoint.$path);
            $payload = $response->json();
            $items = $payload['items'] ?? null;
            if ($response->status() !== 200 || ($payload['folder'] ?? null) !== 'inbox'
                || ! is_array($items) || ! array_is_list($items) || count($items) > 20) {
                return null;
            }
            $rows = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    return null;
                }
                $row = [];
                foreach (['id' => 32, 'subject' => 1000, 'from' => 1000, 'date_header' => 128, 'snippet' => 100] as $field => $max) {
                    $value = $item[$field] ?? null;
                    if (! is_string($value) || mb_strlen($value) > $max
                        || ($field === 'id' && ! preg_match('/^[a-f0-9]{32}$/D', $value))) {
                        return null;
                    }
                    $row[$field] = $value;
                }
                $rows[] = $row;
            }

            return ['folder' => 'inbox', 'items' => $rows];
        } catch (Throwable) {
            // Do not surface transport details, HMAC headers or secrets.
            return null;
        }
    }
}
