<?php

namespace App\Modules\Orders\Application\DealerLingxing;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class LingxingAuth
{
    private const ORIGIN = 'https://openapi.lingxing.com/api/auth-server/oauth/';

    public function acquire(string $id, string $secret): array
    {
        return $this->request('access-token', ['appId' => $id, 'appSecret' => $secret]);
    }

    public function refresh(string $id, string $refresh): array
    {
        return $this->request('refresh', ['appId' => $id, 'refreshToken' => $refresh]);
    }

    private function request(string $path, array $fields): array
    {
        try {
            // Fixed destination; credentials in form body, no redirects, retries or upstream error echo.
            $response = Http::asForm()->acceptJson()
                ->withOptions(['allow_redirects' => false, 'proxy' => '', 'progress' => static function ($total, $downloaded) {
                    if ($total > 65536 || $downloaded > 65536) {
                        throw new \RuntimeException('Response too large');
                    }
                }])
                ->connectTimeout(5)->timeout(12)->post(self::ORIGIN.$path, $fields);
            $payload = $response->json();
            $data = $payload['data'] ?? null;
            if (! $response->successful() || strlen($response->body()) > 65536 || ! is_array($payload) || (string) ($payload['code'] ?? '') !== '200' || ! is_array($data)) {
                throw new \RuntimeException('Authorization rejected');
            }
            foreach (['access_token', 'refresh_token'] as $name) {
                if (! is_string($data[$name] ?? null) || trim($data[$name]) === '' || strlen($data[$name]) > 4096) {
                    throw new \RuntimeException('Invalid token');
                }
            }
            $seconds = filter_var($data['expires_in'] ?? null, FILTER_VALIDATE_INT);
            if ($seconds === false || $seconds < 1 || $seconds > 86400) {
                throw new \RuntimeException('Invalid token expiry');
            }

            return ['access_token' => $data['access_token'], 'refresh_token' => $data['refresh_token'], 'expires_in' => $seconds];
        } catch (\Throwable) {
            throw ValidationException::withMessages(['connection' => '领星认证失败，请检查 App ID、App Secret、ERP 公网 IP 白名单或稍后重试。']);
        }
    }

    // Scalar-only signing primitive; future business adapters must canonicalize nested parameters explicitly.
    public static function sign(string $id, string $token, int $timestamp, array $parameters = []): string
    {
        if (array_intersect_key($parameters, array_flip(['access_token', 'app_key', 'timestamp', 'sign']))) {
            throw new \InvalidArgumentException('Reserved signing parameter');
        }
        $parameters += ['access_token' => $token, 'app_key' => $id, 'timestamp' => $timestamp];
        ksort($parameters, SORT_STRING);
        $pairs = [];
        foreach ($parameters as $key => $value) {
            if ($value === '') {
                continue;
            }
            if (! is_string($value) && ! is_int($value) && $value !== null) {
                throw new \InvalidArgumentException('Canonical scalar required');
            }
            $pairs[] = $key.'='.($value === null ? 'null' : $value);
        }
        $cipher = match (strlen($id)) {
            16 => 'aes-128-ecb', 24 => 'aes-192-ecb', 32 => 'aes-256-ecb',
            default => throw new \InvalidArgumentException('Invalid signing key length'),
        };
        $encrypted = openssl_encrypt(strtoupper(md5(implode('&', $pairs))), $cipher, $id, OPENSSL_RAW_DATA);
        if ($encrypted === false) {
            throw new \RuntimeException('Signing failed');
        }

        return base64_encode($encrypted);
    }
}
