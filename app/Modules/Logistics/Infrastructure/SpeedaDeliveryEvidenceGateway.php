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
            'configured' => (bool) config('speeda.tracking_enabled', false) && self::transportAllowed(),
            'source' => 'speeda_hualei_api',
            'version' => 'selectTrack-v1',
        ];
    }

    public static function transportAllowed(): bool
    {
        $url = (string) config('speeda.tracking_endpoint');
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || ($parts['path'] ?? '') !== '/selectTrack.htm'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return false;
        if (($parts['scheme'] ?? '') === 'https') return true;
        return $url === 'http://1.116.252.239:8082/selectTrack.htm' && (bool) config('speeda.allow_cleartext_tracking', false);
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
            ->withOptions(['allow_redirects' => false, 'verify' => true])
            ->post((string) config('speeda.tracking_endpoint'), ['documentCode' => $trackingNumber]);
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
        $history = self::history($row);
        // Do not infer delivery from an old signature or a failed delivery attempt.
        $tag = self::classify($message);
        if (! self::validDate($date)) {
            return ['found' => false, 'reason' => 'speeda_invalid_date'];
        }
        if ($tag === null) {
            return ['found' => false, 'reason' => self::nonConfirming($message)
                ? 'speeda_non_delivery_status' : 'speeda_unknown_status'];
        }

        return [
            'found' => true,
            'tracking_number' => $trackingNumber,
            'slug' => $slug,
            'provider_reference' => (string) ($row['referenceNumber'] ?? ''),
            'tag' => $tag,
            'subtag' => self::stage($tag, $message),
            'subtag_message' => null,
            'provider_updated_at' => $date,
            'checkpoint' => ['tag' => $tag, 'checkpoint_time' => $date,
                'event_count' => count($events), 'source' => 'speeda_hualei_api',
                'description' => self::safeText($message, self::signers($row)),
                'location' => self::safeText($row['trackLocation'] ?? '', self::signers($row)),
                'events' => $history],
        ];
    }

    /** Only allowlisted checkpoints, never the raw provider response or signature fields. */
    private static function signers(array $row): array
    {
        $names = [$row['trackSignperson'] ?? null];
        foreach ((array) ($row['trackDetails'] ?? []) as $event) {
            if (is_array($event)) $names[] = $event['track_signperson'] ?? null;
        }
        return array_values(array_unique(array_filter($names, fn ($v) => is_string($v) && mb_strlen(trim($v)) >= 2)));
    }

    private static function safeText(mixed $value, array $signers): string
    {
        if (! is_string($value)) return '';
        $text = strip_tags($value);
        foreach ($signers as $name) $text = str_ireplace(trim($name), '[redacted]', $text);
        $text = preg_replace('/[\p{C}]+/u', ' ', $text) ?? '';
        $text = preg_replace('/(?:signed by|received by|签收人|收件人)\s*[:：]?.*$/iu', '[signature redacted]', $text) ?? '';
        $text = preg_replace('/[\w.+-]+@[\w.-]+\.[a-z]{2,}/iu', '[redacted]', $text) ?? '';
        $text = preg_replace('/(?<!\w)\+?\d[\d ()-]{6,}\d(?!\w)/u', '[redacted]', $text) ?? '';
        return mb_substr(trim($text), 0, 500);
    }

    private static function validDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date);
        return $parsed !== false && $parsed->format('Y-m-d H:i:s') === $date;
    }

    private static function history(array $row): array
    {
        $signers = self::signers($row);
        $events = [];
        foreach ((array) ($row['trackDetails'] ?? []) as $event) {
            if (! is_array($event)) continue;
            $date = $event['track_date'] ?? null;
            if (! is_string($date) || ! self::validDate($date)) continue;
            $description = self::safeText($event['track_content'] ?? '', $signers);
            if ($description === '') continue;
            $location = self::safeText($event['track_location'] ?? '', $signers);
            $tag = self::classify((string) $event['track_content']);
            $entry = ['time'=>$date, 'description'=>$description, 'location'=>$location, 'stage'=>$tag ? self::stage($tag, (string) $event['track_content']) : null];
            $events[hash('sha256', json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))] = $entry;
        }
        $events = array_values($events);
        usort($events, fn ($a,$b) => strcmp($b['time'], $a['time']) ?: strcmp($a['description'], $b['description']) ?: strcmp($a['location'], $b['location']));
        return array_slice($events, 0, 100);
    }

    private static function stage(string $tag, string $message): string
    {
        if ($tag === 'InTransit' && preg_match('/customs clearance|clearance in progress|清关中|正在清关|海关查验/iu', $message)
            && ! preg_match('/completed|cleared|released|完成|放行/iu', $message)) return 'Customs';
        if ($tag === 'Exception' && preg_match('/returned to sender|return completed|已退回|退回完成/iu', $message)
            && ! preg_match('/will be|being returned|to be returned|not returned|待退回|正在退回/iu', $message)) return 'Returned';
        return $tag;
    }

    private static function nonConfirming(string $message): bool
    {
        return (bool) preg_match('/will be delivered|to be delivered|delivered to (?:the )?(?:(?:local|last.mile|delivery) )?(?:carrier|delivery partner|service provider|hub|warehouse|post office)|expected.*delivered|预计.*签收|待签收|等待签收|待妥投|等待妥投|签收确认中/iu', $message);
    }

    public static function classify(string $message): ?string
    {
        if (preg_match('/not (?:yet )?delivered|undeliver|delivery (?:failed|attempt|exception|unsuccessful)|failed delivery|returned to sender|拒收|退回|派送失败|未签收|未妥投|投递失败|异常/iu', $message)) {
            return 'Exception';
        }
        if (self::nonConfirming($message)) {
            return null;
        }
        // A terminal statement, not a substring of a future/conditional/handoff status.
        // The bracketed carrier facility prefix and explicit signature suffix are documented fixture forms.
        $terminal = trim(preg_replace('/^【[^】]{1,60}】\s*/u', '', trim($message)) ?? '');
        if (preg_match('/^(?:shipment\s+)?delivered(?:\s*[:;,]?\s*(?:with signature|signed by [^\r\n]{1,100}))?[.!]?$/iu', $terminal)
            || preg_match('/^delivery successful[.!]?$/iu', $terminal)
            || preg_match('/^(?:已签收|已妥投|妥投|投递成功|签收成功)[。！!]?$/u', $terminal)) {
            return 'Delivered';
        }
        if (preg_match('/out for delivery|with (?:the )?courier|on board for delivery|loaded on delivery vehicle|派送中|正在派送/iu', $message)) {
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
