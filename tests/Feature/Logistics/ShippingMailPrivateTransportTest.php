<?php

namespace Tests\Feature\Logistics;

use App\Modules\Logistics\Application\Email\ShippingMailPrivateTransport as Transport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ShippingMailPrivateTransportTest extends TestCase
{
    private const ENDPOINT = 'https://100.64.0.22:18777';

    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $dir;

    private string $oldEnv;

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('curl') || ! function_exists('posix_geteuid')) {
            $this->markTestSkipped('native private transport extensions unavailable');
        }
        $this->dir = realpath(sys_get_temp_dir()).'/shipping-transport-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        foreach (['api-key' => str_repeat('s', 32), 'ca.pem' => 'isolated fixture'] as $name => $value) {
            file_put_contents($this->dir.'/'.$name, $value);
            chmod($this->dir.'/'.$name, 0600);
        }
        $this->oldEnv = app()->environment();
        $this->app->instance('env', 'production');
        config(['shipping_email.verified_senders' => ['shipping@beyourlover.com', 'andy@beyourlover.com'], 'shipping_mail_transport.enabled' => true, 'shipping_mail_transport.endpoint' => self::ENDPOINT,
            'shipping_mail_transport.private_peer' => '100.64.0.22', 'shipping_mail_transport.private_ca' => $this->dir.'/ca.pem',
            'shipping_mail_transport.signing_key_file' => $this->dir.'/api-key',
            'byl_mail_center.endpoint' => 'https://100.64.0.22:18740',
            'byl_mail_center.support_read.endpoint' => 'https://100.64.0.22:18741',
            'byl_mail_center.support_sender.endpoint' => 'https://100.64.0.22:18742']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            foreach (['api-key', 'ca.pem'] as $file) {
                unlink($this->dir.'/'.$file);
            }
            rmdir($this->dir);
        }
        if (isset($this->oldEnv)) {
            $this->app->instance('env', $this->oldEnv);
        }
        parent::tearDown();
    }

    private function payload(): array
    {
        return ['sender' => 'shipping@beyourlover.com', 'to' => 'fixture@example.invalid', 'subject' => 'Shipping fixture', 'text' => 'Track your parcel', 'html' => '<p>Track</p>'];
    }

    private function receipt(string $state, ?string $hash = null, array $overrides = []): array
    {
        return $overrides + ['idempotency_key' => self::ID, 'state' => $state, 'request_hash' => $hash,
            'sender' => Transport::SENDER, 'reply_to' => Transport::REPLY_TO,
            'accepted_at' => $state === 'accepted' ? time() : null, 'failure_code' => null];
    }

    private function signed(Request $request, array $receipt, int $status = 200, bool $valid = true)
    {
        $body = json_encode($receipt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $nonce = $request->header('X-BYL-Nonce')[0];
        $path = parse_url($request->url(), PHP_URL_PATH);
        self::assertSame([Transport::ACTOR], $request->header('X-BYL-Actor'));
        require_once base_path('apps/byl-mail-center/erp_contract.php');
        $expected = \bylMailCenterHeaders(str_repeat('s', 32), $request->method(), $path, Transport::ACTOR,
            $request->header('X-BYL-Timestamp')[0], $nonce, $request->body());
        self::assertSame([$expected['X-BYL-Signature']], $request->header('X-BYL-Signature'));
        $material = json_encode(['BYL-SHIPPING-RECEIPT-V2', $request->method(), $path, $nonce, (string) $status, hash('sha256', $body)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return Http::response($body, $status, ['X-BYL-Shipping-Receipt' => $valid ? hash_hmac('sha256', $material, str_repeat('s', 32)) : str_repeat('0', 64)]);
    }

    public function test_disabled_or_unsafe_endpoint_never_requests_existing_mailboxes(): void
    {
        Http::fake();
        $service = new Transport;
        config(['shipping_mail_transport.enabled' => false]);
        self::assertSame('unavailable', $service->submit($this->payload(), self::ID)['state']);
        config(['shipping_email.verified_senders' => ['shipping@beyourlover.com', 'andy@beyourlover.com'], 'shipping_mail_transport.enabled' => true, 'shipping_mail_transport.endpoint' => config('byl_mail_center.support_sender.endpoint')]);
        self::assertSame('unavailable', $service->status(self::ID)['state']);
        config(['shipping_mail_transport.endpoint' => 'https://public.example:443']);
        self::assertSame('unavailable', $service->status(self::ID)['state']);
        config(['shipping_mail_transport.endpoint' => self::ENDPOINT]);
        self::assertSame('unavailable', $service->submit($this->payload() + ['from' => 'other@example.invalid'], self::ID)['state']);
        self::assertSame('unavailable', $service->submit([...$this->payload(), 'subject' => "Heading\r\nBcc: outsider@example.invalid"], self::ID)['state']);
        Http::assertNothingSent();
    }

    public function test_one_post_then_independent_signed_get_with_exact_digest(): void
    {
        $hash = Transport::requestHash($this->payload(), self::ID);
        Http::fake(function (Request $request) use ($hash) {
            if ($request->method() === 'POST') {
                self::assertSame('/v1/shipping/outbox', parse_url($request->url(), PHP_URL_PATH));
                self::assertSame($hash, hash('sha256', $request->body()));
                self::assertSame(['idempotency_key' => self::ID, ...$this->payload()], json_decode($request->body(), true));

                return $this->signed($request, $this->receipt('queued', $hash), 202);
            }
            self::assertSame('/v1/shipping/outbox/'.self::ID, parse_url($request->url(), PHP_URL_PATH));
            self::assertSame('', $request->body());

            return $this->signed($request, $this->receipt('accepted', $hash));
        });
        $service = new Transport;
        self::assertSame('queued', $service->submit($this->payload(), self::ID)['state']);
        $actual = $service->status(self::ID);
        self::assertSame('accepted', $actual['state']);
        self::assertSame($hash, $actual['request_hash']);
        Http::assertSentCount(2);
    }

    public function test_wrong_identity_wrong_hash_and_bad_signature_are_uncertain_not_replayed(): void
    {
        $hash = Transport::requestHash($this->payload(), self::ID);
        $i = 0;
        Http::fake(function (Request $request) use (&$i, $hash) {
            return match (++$i) {
                1 => $this->signed($request, $this->receipt('accepted', $hash, ['sender' => 'vita@beyourlover.com'])),
                2 => $this->signed($request, $this->receipt('accepted', str_repeat('b', 64))),
                3 => $this->signed($request, $this->receipt('accepted', $hash), 200, false),
                default => throw new ConnectionException('fixture timeout'),
            };
        });
        $service = new Transport;
        for ($j = 0; $j < 4; $j++) {
            self::assertSame('uncertain', $service->submit($this->payload(), self::ID)['state']);
        }
        // Exactly one HTTP invocation per explicit call; no implicit retries.
        self::assertSame(4, $i);
    }

    public function test_selected_sender_is_signed_immutable_and_receipt_rejects_wrong_selected_identity(): void
    {
        $payload = [...$this->payload(), 'sender' => 'andy@beyourlover.com'];
        $hash = Transport::requestHash($payload, self::ID);
        self::assertNotSame($hash, Transport::requestHash($this->payload(), self::ID));
        $calls = 0;
        Http::fake(function (Request $r) use (&$calls, $hash) {
            $calls++;
            if ($r->method() === 'GET') {
                return $this->signed($r, $this->receipt('accepted', $hash, ['sender' => 'andy@beyourlover.com']));
            }
            self::assertSame('andy@beyourlover.com', json_decode($r->body(), true)['sender']);

            return $this->signed($r, $this->receipt('queued', $hash, ['sender' => $calls === 1 ? 'shipping@beyourlover.com' : 'andy@beyourlover.com']), 202);
        });
        $service = new Transport;
        self::assertSame('uncertain', $service->submit($payload, self::ID)['state']);
        self::assertSame('queued', $service->submit($payload, self::ID)['state']);
        config(['shipping_email.verified_senders' => ['shipping@beyourlover.com']]);
        self::assertSame('unavailable', $service->submit($payload, self::ID)['state']);
        self::assertSame('andy@beyourlover.com', $service->status(self::ID)['sender']);
        Http::assertSentCount(3);
    }

    public function test_status_not_found_and_definite_uncertain_receipt(): void
    {
        $hash = Transport::requestHash($this->payload(), self::ID);
        $counter = 0;
        Http::fake(function (Request $r) use (&$counter, $hash) {
            return ++$counter === 1 ? $this->signed($r, $this->receipt('not_found', null, ['sender' => null]), 404)
                : $this->signed($r, $this->receipt('uncertain', $hash, ['failure_code' => 'smtp_unknown']));
        });
        $service = new Transport;
        self::assertSame('not_found', $service->status(self::ID)['state']);
        self::assertSame('uncertain', $service->status(self::ID)['state']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }
}
