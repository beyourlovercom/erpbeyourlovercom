<?php

namespace App\Modules\Marketing\Infrastructure\GoogleDocs;

use App\Modules\Marketing\Application\Blog\GoogleDocsArticleParser;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GoogleDocsBlogImporter
{
    private const MaxImage = 3145728;

    private const MaxTotal = 12582912;

    public function import(array $source, string $cover, bool $editorial = false): array
    {
        $token = $this->accessToken();
        $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(30)
            ->get('https://docs.googleapis.com/v1/documents/'.$source['id'], ['includeTabsContent' => 'true']);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Google Docs read failed; verify the approved writer OAuth account has access.');
        }
        $article = (new GoogleDocsArticleParser)->parse($response->json(), $source['tab'], $editorial);
        if ($editorial) {
            $media = [];
            $total = 0;
            foreach (['cover' => null, ...$article['images']] as $key => $url) {
                try {
                    $bytes = $key === 'cover' ? $cover : $this->downloadImage($url);
                    $encoded = $this->image($bytes);
                    if ($total + strlen($bytes) <= self::MaxTotal) {
                        $media[$key] = $encoded;
                        $total += strlen($bytes);
                    }
                } catch (\Throwable) {
                    // Invalid or inaccessible images are omitted; OAuth/source body failures are not.
                }
            }
            $missing = array_diff_key($article['images'], $media);
            if ($missing && config('blog_publishing.drive_export_enabled')) {
                try {
                    $export = $this->exportImages($source['id'], $token, $article);
                    foreach (array_intersect_key($export, $missing) as $key => $bytes) {
                        try {
                            $encoded = $this->image($bytes);
                            if ($total + strlen($bytes) <= self::MaxTotal) {
                                $media[$key] = $encoded;
                                $total += strlen($bytes);
                            }
                        } catch (RuntimeException) {}
                    }
                } catch (\Throwable) {
                    // Optional official export failed; retain the already valid images.
                }
            }
            unset($article['images']);
            $article['media'] = $media;

            return $article;
        }
        $media = ['cover' => $this->image($cover)];
        $total = strlen($cover);
        $images = [];
        try {
            foreach ($article['images'] as $key => $url) {
                $images[$key] = $this->downloadImage($url);
                if (array_sum(array_map('strlen', $images)) + strlen($cover) > self::MaxTotal) {
                    throw new RuntimeException('Total article images exceed 12 MB.');
                }
            }
        } catch (RuntimeException $error) {
            if (! config('blog_publishing.drive_export_enabled')) {
                throw $error;
            }
            // Official export only; the user must authorize the extra read-only scope.
            $images = $this->exportImages($source['id'], $token, $article);
        }
        foreach ($images as $key => $bytes) {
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

    private function exportImages(string $id, string $token, array $article): array
    {
        $response = Http::withToken($token)->withoutRedirecting()->connectTimeout(5)->timeout(45)
            ->withOptions(['stream' => true])->get('https://www.googleapis.com/drive/v3/files/'.$id.'/export', ['mimeType' => 'application/zip']);
        $stream = $response->toPsrResponse()->getBody();
        $bytes = '';
        try {
            if (! $response->successful()) {
                throw new RuntimeException('Google Docs ZIP export requires approved Drive read-only access.');
            }
            while (! $stream->eof()) {
                $bytes .= $stream->read(65536);
                if (strlen($bytes) > 10485760) {
                    throw new RuntimeException('Google Docs export ZIP exceeds 10 MB.');
                }
            }
        } finally {
            $stream->close();
        }

        return (new GoogleDocsExportImages)->extract($bytes, $article);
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
        // Follow at most three HTTPS redirects within the Google image allowlist.
        // Never attach the Docs bearer token, cookies, or forward to a login page.
        for ($hop = 0; $hop <= 3; $hop++) {
            $p = parse_url($url);
            $host = strtolower($p['host'] ?? '');
            if (($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])
                || ! ($host === 'googleusercontent.com' || str_ends_with($host, '.googleusercontent.com') || $host === 'docs.google.com')) {
                throw new RuntimeException('Unsupported Google Docs image host.');
            }
            $response = Http::withoutRedirecting()->connectTimeout(5)->timeout(30)->withOptions(['stream' => true])->get($url);
            if ($response->successful()) {
                break;
            }
            $location = $response->header('Location');
            $response->toPsrResponse()->getBody()->close();
            if (! in_array($response->status(), [301, 302, 303, 307, 308], true) || ! is_string($location) || $location === '' || $hop === 3) {
                throw new RuntimeException('Google Docs inline image download failed (HTTP '.$response->status().').');
            }
            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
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
            $allowed = ['https://www.googleapis.com/auth/documents.readonly', 'https://www.googleapis.com/auth/drive.metadata.readonly'];
            if (config('blog_publishing.drive_export_enabled')) {
                $allowed[] = 'https://www.googleapis.com/auth/drive.readonly';
            }
            if (! in_array('https://www.googleapis.com/auth/documents.readonly', $scopes, true)
                || array_diff($scopes, $allowed)) {
                throw new RuntimeException('Google Docs OAuth scope does not match the approved read-only grant.');
            }
        }

        return $token;
    }
}
