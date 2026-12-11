<?php

namespace App\Modules\Logistics\Infrastructure;

use App\Modules\Logistics\Application\Contracts\DeliveryEvidenceGateway;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class SpeedaDeliveryEvidenceGateway implements DeliveryEvidenceGateway
{
    private static float $lastRequest = 0.0;

    public function descriptor(): array
    {
        return [
            'configured' => (bool) config('speeda.tracking_enabled', false)
                && (bool) config('speeda.allow_cleartext_tracking', false),
            'source' => 'speeda_hualei_api',
            'version' => 'selectTrack-v1',
        ];
    }

    public function inspect(string $slug, string $trackingNumber): array
    {
        $trackingNumber = trim($trackingNumber);
        if (! $this->descriptor()['configured'] || $slug !== '4px'
            || ! preg_match('/^[A-Za-z0-9-]{5,80}$/D', $trackingNumber)) {
            throw new RuntimeException('SPEEDA_TRACKING_NOT_AUTHORIZED');
        }

        // Documented limit: five calls per second. No redirects, retries or credentials.
        $remaining = 0.25 - (microtime(true) - self::$lastRequest);
        if ($remaining > 0) {
            usleep((int) ceil($remaining * 1000000));
        }
        self::$lastRequest = microtime(true);
        $response = Http::asForm()->connectTimeout(4)->timeout(12)
            ->withOptions(['allow_redirects' => false])
            ->post('http://1.116.252.239:8082/selectTrack.htm', ['documentCode' => $trackingNumber]);
        if ($response->status() !== 200 || strlen($response->body()) > 2000000) {
            throw new RuntimeException('SPEEDA_TRACKING_HTTP_FAILED');
        }
        $body = $response->body();
        if (! mb_check_encoding($body, 'UTF-8')) {
            $body = mb_convert_encoding($body, 'UTF-8', 'GB18030');
        }
        $payload = json_decode($body, true);
        if (! is_array($payload) || ! array_is_list($payload)) {
            throw new RuntimeException('SPEEDA_TRACKING_INVALID_RESPONSE');
        }
        $matches = [];
        foreach ($payload as $group) {
            if (! is_array($group) || ! in_array($group['ack'] ?? null, [true, 'true'], true)) {
                continue;
            }
            foreach ((array) ($group['data'] ?? []) as $row) {
                if (is_array($row) && ($row['trackingNumber'] ?? null) === $trackingNumber) {
                    $matches[] = $row;
                }
            }
        }
        if (count($matches) !== 1) {
            return ['found' => false, 'tracking_number' => $trackingNumber, 'slug' => $slug];
        }
        $row = $matches[0];
        $message = trim((string) ($row['trackContent'] ?? ''));
        $date = trim((string) ($row['trackDate'] ?? ''));
        $events = array_values(array_filter((array) ($row['trackDetails'] ?? []), 'is_array'));
        // Do not infer delivery from an old signature or a failed delivery attempt.
        $tag = self::classify($message);
        if ($tag === null || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date)) {
            throw new RuntimeException('SPEEDA_TRACKING_AMBIGUOUS_STATUS');
        }

        return [
            'found' => true,
            'tracking_number' => $trackingNumber,
            'slug' => $slug,
            'provider_reference' => (string) ($row['referenceNumber'] ?? ''),
            'tag' => $tag,
            'subtag' => $tag,
            'subtag_message' => null,
            'provider_updated_at' => $date,
            'checkpoint' => ['tag' => $tag, 'checkpoint_time' => $date,
                'event_count' => count($events), 'source' => 'speeda_hualei_api'],
        ];
    }

    public static function classify(string $message): ?string
    {
        if (preg_match('/not delivered|undeliver|delivery (?:failed|attempt|exception|unsuccessful)|failed delivery|returned to sender|拒收|退回|派送失败|未签收|未妥投|投递失败|异常/iu', $message)) {
            return 'Exception';
        }
        if (preg_match('/will be delivered|to be delivered|delivered to (?:the )?(?:carrier|delivery partner|service provider|hub|warehouse|post office)|expected.*delivered|预计.*签收/iu', $message)) {
            return null;
        }
        if (preg_match('/\bdelivered\b|\bdelivery successful\b|已签收|妥投/iu', $message)) {
            return 'Delivered';
        }
        if (preg_match('/out for delivery|with (?:the )?courier|派送中|正在派送/iu', $message)) {
            return 'OutForDelivery';
        }
        if (preg_match('/information received|label created|shipment information|电子信息|预报/iu', $message)) {
            return 'InfoReceived';
        }
        if (preg_match('/arrived|departed|in transit|processed|dispatch|customs|hub|transit|收货|运输|到达|离开|清关|转运/iu', $message)) {
            return 'InTransit';
        }

        return null;
    }
}
