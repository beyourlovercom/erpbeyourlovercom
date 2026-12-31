<?php

namespace Tests\Unit\Identity;

use App\Modules\Identity\Application\MailCenterReadConnectRetry;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use PHPUnit\Framework\TestCase;

final class MailCenterReadConnectRetryTest extends TestCase
{
    private function stats(array $override = [], int $errno = 28, bool $hasResponse = false): TransferStats
    {
        return new TransferStats(new Request('GET', 'https://example.invalid'), $hasResponse ? new Response(503) : null,
            2.004, $errno, $override + ['connect_time' => 0, 'appconnect_time' => 0, 'http_code' => 0,
                'request_size' => 0, 'size_upload' => 0, 'total_time' => 2.004]);
    }

    public function test_exact_pre_http_read_only_eligibility(): void
    {
        $mb = str_repeat('a', 32);
        $id = str_repeat('b', 32);
        foreach ([
            ['GET', '/v1/settings', []], ['GET', "/v1/mailboxes/$mb/messages/$id", []],
            ['GET', "/v1/mailboxes/$mb/folders/sent", []], ['GET', "/v1/mailboxes/$mb/folders/inbox/1/50", []],
            ['POST', "/v1/mailboxes/$mb/folders/sent/search", ['query' => 'synthetic']],
            ['POST', "/v1/mailboxes/$mb/folders/all_mail/search", []],
        ] as [$method, $path, $data]) {
            self::assertTrue(MailCenterReadConnectRetry::allowed($method, $path, $data));
        }
        foreach ([
            ['GET', '/v1/settings', ['unexpected' => true]], ['POST', '/v1/settings/provision', []],
            ['POST', "/v1/mailboxes/$mb/outbox", []], ['GET', "/v1/mailboxes/$mb/outbox/operations", []],
            ['POST', "/v1/mailboxes/$mb/sync/inbox", []], ['GET', "/v1/mailboxes/$mb/sync/sent", []],
            ['POST', "/v1/mailboxes/$mb/tags", ['op' => 'view']],
            ['PATCH', "/v1/mailboxes/$mb/messages/$id", []], ['POST', "/v1/mailboxes/$mb/folders/sent/search/extra", []],
        ] as [$method, $path, $data]) {
            self::assertFalse(MailCenterReadConnectRetry::allowed($method, $path, $data));
        }
    }

    public function test_only_zero_transport_and_zero_request_bytes_retry(): void
    {
        self::assertTrue(MailCenterReadConnectRetry::preHttpConnectionTimeout($this->stats()));
        self::assertFalse(MailCenterReadConnectRetry::preHttpConnectionTimeout(null));
        self::assertFalse(MailCenterReadConnectRetry::preHttpConnectionTimeout($this->stats(errno: 7)));
        self::assertFalse(MailCenterReadConnectRetry::preHttpConnectionTimeout($this->stats(hasResponse: true)));
        foreach ([
            ['connect_time' => .175], ['appconnect_time' => .36], ['request_size' => 100],
            ['size_upload' => 20], ['http_code' => 401], ['total_time' => 5], ['total_time' => .1],
            ['request_size' => null], ['size_upload' => 'unknown'],
        ] as $override) {
            self::assertFalse(MailCenterReadConnectRetry::preHttpConnectionTimeout($this->stats($override)));
        }
    }

    public function test_one_only_retry_and_fresh_attempt_callback(): void
    {
        $calls = [];
        $mb = str_repeat('a', 32);
        $value = MailCenterReadConnectRetry::run(true, 'POST', "/v1/mailboxes/$mb/folders/sent/search", ['query' => 'synthetic'],
            function ($onStats) use (&$calls) {
                $calls[] = bin2hex(random_bytes(16));
                if (count($calls) === 1) {
                    $onStats($this->stats());
                    throw new ConnectionException('synthetic');
                }

                return 'actual-second-response';
            });
        self::assertSame('actual-second-response', $value);
        self::assertCount(2, $calls);
        self::assertNotSame($calls[0], $calls[1]);
        foreach ([['GET', '/v1/settings', true, 2], ['POST', "/v1/mailboxes/$mb/outbox", true, 1], ['GET', '/v1/settings', false, 1]] as [$m, $p, $tls, $expected]) {
            $n = 0;
            try {
                MailCenterReadConnectRetry::run($tls, $m, $p, [], function ($onStats) use (&$n) {
                    $n++;
                    $onStats($this->stats());
                    throw new ConnectionException('synthetic');
                });
                self::fail('expected failure');
            } catch (ConnectionException) {
                self::assertSame($expected, $n);
            }
        }
    }

    public function test_actual_http_status_not_retried_even_with_empty_body(): void
    {
        foreach ([401, 403, 409, 503] as $code) {
            $n = 0;
            $value = MailCenterReadConnectRetry::run(true, 'GET', '/v1/settings', [], function () use (&$n, $code) {
                $n++;

                return new Response($code);
            });
            self::assertSame($code, $value->getStatusCode());
            self::assertSame(1, $n);
        }
    }
}
