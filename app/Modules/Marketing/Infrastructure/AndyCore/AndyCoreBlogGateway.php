<?php

namespace App\Modules\Marketing\Infrastructure\AndyCore;

use App\Modules\Marketing\Infrastructure\WordPress\NativeBlogGateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class AndyCoreBlogGateway
{
    public function __construct(private NativeBlogGateway $native) {}

    public function driver(): string
    {
        $driver = config('blog_publishing.driver') ?? 'andy_core';
        if (! in_array($driver, ['andy_core', 'native'], true)) {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }

        return $driver;
    }

    public function configured(): bool
    {
        return $this->driver() === 'native' ? $this->native->configured()
            : trim((string) config('services.andy_core.key_id')) !== '' && trim((string) config('services.andy_core.shared_secret')) !== '' && $this->host() !== '';
    }

    public function host(): string
    {
        if ($this->driver() === 'native') {
            return $this->native->host();
        }

        $url = rtrim((string) config('services.andy_core.url'), '/');
        $p = parse_url($url);
        if (! $p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])
            || isset($p['port']) || isset($p['query']) || isset($p['fragment']) || ! empty($p['path'])) {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }

        return strtolower($p['host']);
    }

    public function preview(string $title, string $slug): array
    {
        if ($this->driver() === 'native') {
            return $this->native->preview($title, $slug);
        }

        $data = $this->request('preview', ['title' => $title, 'slug' => $slug]);
        if (($data['write_performed'] ?? null) !== false || ! is_array($data['matches'] ?? null)
            || ! is_string($data['review_hash'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $data['review_hash'])
            || ! is_bool($data['seo_ready'] ?? null) || count($data['matches']) > 100) {
            throw new RuntimeException('BLOG_INVALID_PREVIEW');
        }
        foreach ($data['matches'] as $row) {
            if (! is_int($row['post_id'] ?? null) || ! is_string($row['title'] ?? null) || ! is_string($row['slug'] ?? null)
                || ! is_string($row['revision'] ?? null) || ! is_string($row['status'] ?? null)
                || ! is_bool($row['slug_match'] ?? null) || ! is_bool($row['title_match'] ?? null)
                || ! $this->safePostUrl($row['url'] ?? null)) {
                throw new RuntimeException('BLOG_INVALID_PREVIEW');
            }
        }

        return $data;
    }

    public function publish(array $input, string $idempotencyKey): array
    {
        if ($this->driver() === 'native') {
            return $this->native->publish($input, $idempotencyKey);
        }

        // Existing BYL editorial label maps to the verified WWW taxonomy, never create a new term.
        if (in_array($this->host(), ['www.beyourlover.com', 'beyourlover.com'], true)
            && strtolower(trim((string) ($input['category'] ?? ''))) === 'tips & advices') {
            $input['category'] = 'SEX TIPS &amp; ADVICE';
        }

        return $this->request('publish', $input, $idempotencyKey);
    }

    public function cancelScheduled(string $jobKey, int $postId, string $expectedDate): array
    {
        if ($this->driver() !== 'native') {
            throw new RuntimeException('BLOG_CANCEL_REVIEW');
        }

        return $this->native->cancelScheduled($jobKey, $postId, $expectedDate);
    }

    public function status(string $jobKey, int $postId): array
    {
        if ($this->driver() === 'native') {
            return $this->native->status($jobKey, $postId);
        }

        return $this->request('status', ['job_key' => $jobKey, 'post_id' => $postId]);
    }

    public function safePostUrl(mixed $url): bool
    {
        if ($this->driver() === 'native') {
            return $this->native->safePostUrl($url);
        }

        if (! is_string($url)) {
            return false;
        }
        $p = parse_url($url);

        return ($p['scheme'] ?? null) === 'https' && strtolower($p['host'] ?? '') === $this->host() && ! isset($p['user']) && ! isset($p['pass']) && ! isset($p['port']);
    }

    private function request(string $action, array $input, string $idempotencyKey = ''): array
    {
        $host = $this->host();
        $key = trim((string) config('services.andy_core.key_id'));
        $secret = (string) config('services.andy_core.shared_secret');
        $connection = trim((string) config('services.andy_core.connection_key'));
        if ($key === '' || $secret === '' || $connection === '') {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }
        $path = '/wp-json/andy-core/v1/erp/blog/'.$action;
        $body = json_encode(['target_site' => $host, ...$input], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $nonce = (string) Str::uuid();
        $canonical = implode("\n", ['POST', $path, $timestamp, $nonce, $connection, $idempotencyKey, hash('sha256', $body)]);
        try {
            $response = Http::withHeaders([
                'X-YBY-Key-Id' => $key, 'X-YBY-Connection-Key' => $connection, 'X-YBY-Timestamp' => $timestamp,
                'X-YBY-Nonce' => $nonce, 'X-YBY-Idempotency-Key' => $idempotencyKey, 'X-YBY-Signature-Version' => 'v1',
                'X-YBY-Signature' => hash_hmac('sha256', $canonical, $secret), 'User-Agent' => 'BYL-ERP-Blog/1.0',
            ])->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(120)
                ->withBody($body, 'application/json')->post('https://'.$host.$path);
        } catch (\Throwable) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
        $raw = $response->json();
        if (! $response->successful() || ! is_array($raw) || ($raw['ok'] ?? null) !== true) {
            $code = $raw['error']['code'] ?? $raw['code'] ?? '';
            throw new RuntimeException(is_string($code) && preg_match('/^[A-Z][A-Z0-9_]{2,79}$/D', $code) ? $code : 'BLOG_PROVIDER_UNKNOWN');
        }
        if (($raw['contract_version'] ?? null) !== '1' || ($raw['connection_key'] ?? null) !== $connection
            || empty($raw['request_id']) || ($raw['data']['resource_contract_version'] ?? null) !== 'erp-blog-v1') {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }

        return $raw['data'];
    }
}
