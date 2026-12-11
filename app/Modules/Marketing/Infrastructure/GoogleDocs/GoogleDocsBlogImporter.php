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
            throw new RuntimeException('Google Docs read failed; verify the approved writer OAuth account has access.');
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
        $id = trim((string) config('blog_publishing.google_client_id'));
        $secret = trim((string) config('blog_publishing.google_client_secret'));
        $refresh = trim((string) config('blog_publishing.google_refresh_token'));
        if ($id === '' || $secret === '' || $refresh === '') {
            throw new RuntimeException('Google Docs read-only OAuth is not configured.');
        }

        // Use the existing approved Docs OAuth authority, not Google Ads or a new account.
        $response = Http::asForm()->withoutRedirecting()->connectTimeout(5)->timeout(20)
            ->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'refresh_token',
                'client_id' => $id,
                'client_secret' => $secret,
                'refresh_token' => $refresh,
            ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Google Docs OAuth refresh failed.');
        }
        // The approved grant has Docs read-only and optional Drive metadata read-only.
        // Reject broader scopes if Google returns the scope set on refresh.
        $scope = $response->json('scope');
        if (is_string($scope) && trim($scope) !== '') {
            $scopes = preg_split('/\s+/', trim($scope));
            if (! in_array('https://www.googleapis.com/auth/documents.readonly', $scopes, true)
                || array_diff($scopes, ['https://www.googleapis.com/auth/documents.readonly', 'https://www.googleapis.com/auth/drive.metadata.readonly'])) {
                throw new RuntimeException('Google Docs OAuth scope does not match the approved read-only grant.');
            }
        }

        return $token;
    }
}
