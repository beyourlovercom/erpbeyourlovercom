<?php

namespace App\Modules\Marketing\Infrastructure\GoogleDocs;

use App\Modules\Marketing\Application\Blog\GoogleDocsArticleParser;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GoogleDocsBlogImporter
{
    private const MaxImage = 3145728;

    private const MaxTotal = 12582912;

    public function import(array $source, string $cover): array
    {
        $token = $this->accessToken();
        $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(30)
            ->get('https://docs.googleapis.com/v1/documents/'.$source['id'], ['includeTabsContent' => 'true']);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Google Docs read failed; verify sharing with the ERP service account.');
        }
        $article = (new GoogleDocsArticleParser)->parse($response->json(), $source['tab']);
        $media = ['cover' => $this->image($cover)];
        $total = strlen($cover);
        foreach ($article['images'] as $key => $url) {
            $bytes = $this->downloadImage($url);
            $total += strlen($bytes);
            if ($total > self::MaxTotal) {
                throw new RuntimeException('Total article images exceed 12 MB.');
            }
            $media[$key] = $this->image($bytes);
        }
        unset($article['images']);
        $article['media'] = $media;

        return $article;
    }

    private function image(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        if (strlen($bytes) > self::MaxImage || ! $info || $info[0] > 6000 || $info[1] > 6000
            || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('Images must be bounded JPEG, PNG or WebP, max 3 MB each.');
        }

        return base64_encode($bytes);
    }

    private function downloadImage(string $url): string
    {
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        if (($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])
            || ! ($host === 'googleusercontent.com' || str_ends_with($host, '.googleusercontent.com') || $host === 'docs.google.com')) {
            throw new RuntimeException('Unsupported Google Docs image host.');
        }
        // Never follow redirects or send the Docs bearer token to a media URL.
        $response = Http::withoutRedirecting()->connectTimeout(5)->timeout(30)->withOptions(['stream' => true])->get($url);
        if (! $response->successful()) {
            throw new RuntimeException('Google Docs inline image download failed.');
        }
        $stream = $response->toPsrResponse()->getBody();
        $bytes = '';
        try {
            while (! $stream->eof()) {
                $bytes .= $stream->read(65536);
                if (strlen($bytes) > self::MaxImage) {
                    throw new RuntimeException('Inline image exceeds 3 MB.');
                }
            }
        } finally {
            $stream->close();
        }

        return $bytes;
    }

    private function accessToken(): string
    {
        $path = (string) config('blog_publishing.google_service_account_file');
        if ($path === '' || ! is_readable($path)) {
            throw new RuntimeException('Google Docs read-only service account is not configured.');
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ($data['type'] ?? '') !== 'service_account' || empty($data['private_key']) || empty($data['client_email'])) {
            throw new RuntimeException('Invalid Google Docs service account configuration.');
        }
        $base64 = static fn (string $x): string => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
        $now = time();
        $jwt = $base64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)).'.'.$base64(json_encode([
            'iss' => $data['client_email'], 'scope' => 'https://www.googleapis.com/auth/documents.readonly',
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        if (! openssl_sign($jwt, $signature, $data['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Google Docs service account signature failed.');
        }
        $response = Http::asForm()->withoutRedirecting()->connectTimeout(5)->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt.'.'.$base64($signature),
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Google Docs service account authentication failed.');
        }

        return $token;
    }
}
