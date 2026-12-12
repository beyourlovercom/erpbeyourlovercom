<?php

namespace App\Modules\Orders\Application\DealerWoo;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class DealerWooHttp
{
    public static function host(string $url): string
    {
        $p = parse_url(trim($url));
        $host = strtolower($p['host'] ?? '');
        if (($p['scheme'] ?? '') !== 'https' || isset($p['port']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || ! in_array($p['path'] ?? '', ['', '/'], true) || strlen($host) > 253 || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) || filter_var($host, FILTER_VALIDATE_IP)) {
            throw ValidationException::withMessages(['url' => '请输入公开 HTTPS WooCommerce 网站根域名，不含路径、端口或账号。']);
        }

        return $host;
    }

    protected function resolve(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }

    public function fetch(object $connection, array $query): array
    {
        // Only a public HTTPS origin; pin DNS, disable proxies and redirects.
        // Never allow a user-supplied path, query host, or response redirect.
        $host = self::host('https://'.$connection->host);
        $ips = $this->resolve($host);
        if (! $ips || array_filter($ips, fn ($ip) => ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE))) {
            throw ValidationException::withMessages(['connection' => '网站域名未解析到安全公开 IPv4 地址。']);
        }
        try {
            $response = Http::acceptJson()->withBasicAuth(Crypt::decryptString($connection->consumer_key_encrypted), Crypt::decryptString($connection->consumer_secret_encrypted))
                ->withOptions(['allow_redirects' => false, 'proxy' => '', 'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$ips[0]], CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4],
                    'progress' => function ($total, $downloaded) {
                        if ($total > 4 * 1024 * 1024 || $downloaded > 4 * 1024 * 1024) {
                            throw new \RuntimeException('Response too large');
                        }
                    }])
                ->connectTimeout(5)->timeout(20)->get('https://'.$host.'/wp-json/wc/v3/orders', $query);
            if (in_array($response->status(), [401, 403], true)) {
                throw ValidationException::withMessages(['connection' => 'API 认证或读取权限失败，请检查密钥、Read 权限及站点防护。']);
            }
            if ($response->status() === 404) {
                throw ValidationException::withMessages(['connection' => '未找到 WooCommerce REST API，请检查网站根域名、WooCommerce 和固定链接设置。']);
            }
            if ($response->status() === 429) {
                throw ValidationException::withMessages(['connection' => '网站限制请求频率，请稍后重试。']);
            }
            if (! $response->successful() || strlen($response->body()) > 4 * 1024 * 1024) {
                throw new \RuntimeException('Remote response rejected');
            }
            $rows = $response->json();
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 50) {
                throw new \RuntimeException('Remote response invalid');
            }

            return $rows;
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['connection' => 'WooCommerce 读取失败，请检查 HTTPS、API Read 权限和站点防护。']);
        }
    }
}
