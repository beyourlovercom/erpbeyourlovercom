<?php

namespace App\Modules\Marketing\Infrastructure\WordPress;

use App\Modules\Marketing\Application\Blog\BlogPublishingTime;
use App\Modules\Marketing\Application\Blog\GutenbergArticleSerializer;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Native REST publishing: fail closed and never replay an uncertain write. */
final class NativeBlogGateway
{
    private const UserAgent = 'Mozilla/5.0 BYL-ERP-Blog/1.0';

    private const SeoAbility = '/wp-abilities/v1/abilities/rank-math/get-post-seo-meta';

    public function host(): string
    {
        $p = parse_url(rtrim((string) config('blog_publishing.native_url'), '/'));
        if (! $p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])
            || isset($p['port']) || isset($p['query']) || isset($p['fragment']) || ! empty($p['path'])) {
            throw new RuntimeException('BLOG_CONNECTOR_UNCONFIGURED');
        }

        return strtolower($p['host']);
    }

    public function configured(): bool
    {
        return trim((string) config('blog_publishing.native_username')) !== ''
            && trim((string) config('blog_publishing.native_application_password')) !== ''
            && $this->host() !== '';
    }

    public function safePostUrl(mixed $url): bool
    {
        if (! is_string($url)) {
            return false;
        }
        $p = parse_url($url);

        return ($p['scheme'] ?? '') === 'https' && strtolower($p['host'] ?? '') === $this->host()
            && ! isset($p['user']) && ! isset($p['pass']) && ! isset($p['port']);
    }

    /** Attachment URLs may use the verified BYL CDN; API and post URLs remain origin-bound. */
    public function safeMediaUrl(mixed $url): bool
    {
        if ($this->safePostUrl($url)) {
            return true;
        }
        if (! is_string($url) || $this->host() !== 'www.beyourlover.com') {
            return false;
        }
        $p = parse_url($url);

        return is_array($p) && ($p['scheme'] ?? '') === 'https' && strtolower($p['host'] ?? '') === 'img.beyourlover.com'
            && ! isset($p['user']) && ! isset($p['pass']) && ! isset($p['port']) && ! isset($p['query']) && ! isset($p['fragment'])
            && ! empty($p['path']) && ! preg_match('#(?:^|/)[.]{1,2}(?:/|$)|[\\x00-\\x20\\x7f]|\\\\#', rawurldecode($p['path']))
            && in_array(strtolower(pathinfo($p['path'], PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'webp'], true);
    }

    private function request(string $method, string $path, array $data = [], ?string $bytes = null, array $headers = []): Response
    {
        try {
            $http = Http::withBasicAuth((string) config('blog_publishing.native_username'), str_replace(' ', '', (string) config('blog_publishing.native_application_password')))
                ->acceptJson()->withoutRedirecting()->connectTimeout(8)->timeout(45)->withHeaders($headers)
                ->withUserAgent(self::UserAgent);
            $url = 'https://'.$this->host().'/wp-json'.$path;
            $response = match ($method) {
                'GET' => $http->get($url, $data),
                'OPTIONS' => $http->send('OPTIONS', $url),
                'POST' => $bytes === null ? $http->post($url, $data) : $http->withBody($bytes, $headers['Content-Type'])->post($url),
                default => throw new RuntimeException('BLOG_INVALID'),
            };
        } catch (\Throwable) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
        // WordPress's native duplicate-term receipt is meaningful only on tag creation.
        $existingTag = $method === 'POST' && $path === '/wp/v2/tags'
            && $response->status() === 400 && $response->json('code') === 'term_exists'
            && is_int($response->json('data.term_id')) && $response->json('data.term_id') > 0;
        if ((! $response->successful() && ! $existingTag) || ! is_array($response->json())) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }

        return $response;
    }

    private function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query)->json();
    }

    private function post(string $path, array $body): array
    {
        return $this->request('POST', $path, $body)->json();
    }

    private function assertIdentity(): int
    {
        $me = $this->get('/wp/v2/users/me', ['context' => 'edit']);
        $caps = $me['capabilities'] ?? [];
        $approvedAdmin = config('blog_publishing.native_allow_admin') === '1'
            && $this->host() === 'www.beyourlover.com'
            && (int) config('blog_publishing.author_id') === 7
            && ($me['id'] ?? null) === 7
            && strcasecmp((string) config('blog_publishing.native_username'), 'Andy') === 0;

        // Authenticate the API actor independently of the configured editorial byline.
        // Cross-author publishing/review still requires edit_others_posts and private-post access.
        if (! is_int($me['id'] ?? null) || $me['id'] < 1 || (int) config('blog_publishing.author_id') < 1
            || empty($caps['edit_posts']) || empty($caps['edit_others_posts']) || empty($caps['read_private_posts'])
            || empty($caps['publish_posts']) || empty($caps['upload_files']) || empty($caps['rank_math_onpage_general']) || (! empty($caps['manage_options']) && ! $approvedAdmin)) {
            throw new RuntimeException('BLOG_AUTHOR_INVALID');
        }

        return $me['id'];
    }

    /** Read-only connection check, including when publishing is disabled. */
    public function connectionCheck(): array
    {
        $actor = $this->assertIdentity();
        $this->get('/wp/v2/posts', ['context' => 'edit', 'per_page' => 1, '_fields' => 'id,author']);

        return ['authenticated' => true, 'actor_id' => $actor, 'author_id' => (int) config('blog_publishing.author_id'),
            'seo_ready' => $this->seoAvailable(), 'write_performed' => false];
    }

    private function seoAvailable(): bool
    {
        try {
            $write = $this->request('OPTIONS', '/rankmath/v1/updateMeta')->json();
            $read = $this->get(self::SeoAbility);

            return in_array('POST', $write['methods'] ?? [], true)
                && ($read['name'] ?? '') === 'rank-math/get-post-seo-meta';
        } catch (\Throwable) {
            return false;
        }
    }

    private function collection(string $path, array $query): array
    {
        $rows = [];
        for ($page = 1; $page <= 10; $page++) {
            $response = $this->request('GET', $path, [...$query, 'page' => $page, 'per_page' => 100]);
            $data = $response->json();
            $pages = filter_var($response->header('X-WP-TotalPages'), FILTER_VALIDATE_INT);
            if (! array_is_list($data) || $pages === false || $pages > 10 || $pages < 0) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
            $rows = [...$rows, ...$data];
            if ($page >= $pages) {
                return $rows;
            }
        }

        throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
    }

    /** Read-only WordPress post calendar, including other authors and native editor entries. */
    public function occupiedCalendarDays(DateTimeImmutable $now, bool $verifyActor = true): array
    {
        try {
            if ($verifyActor) {
                $this->assertIdentity();
            }
            $utc = $now->setTimezone(new DateTimeZone('UTC'));
            // post_date filtering can use the site's wall clock; use a 48h overlap, then group by date_gmt.
            $after = $utc->modify('-2 days')->format('Y-m-d\TH:i:s');
            $today = BlogPublishingTime::localDay($utc->format(DATE_ATOM));
            $days = [];
            $seen = [];
            foreach (['future' => [], 'publish' => ['after' => $after]] as $state => $filters) {
                $total = null;
                $pages = null;
                $count = 0;
                $last = 0;
                for ($page = 1; $page <= 5; $page++) {
                    $response = $this->request('GET', '/wp/v2/posts', [
                        'context' => 'edit', 'status' => $state, '_fields' => 'id,status,date_gmt',
                        'orderby' => 'id', 'order' => 'asc', 'per_page' => 100, 'page' => $page, ...$filters,
                    ]);
                    $rows = $response->json();
                    $nextTotal = filter_var($response->header('X-WP-Total'), FILTER_VALIDATE_INT);
                    $nextPages = filter_var($response->header('X-WP-TotalPages'), FILTER_VALIDATE_INT);
                    if (! array_is_list($rows) || $nextTotal === false || $nextTotal < 0 || $nextTotal > 500
                        || $nextPages !== (int) ceil($nextTotal / 100)
                        || ($total !== null && ($nextTotal !== $total || $nextPages !== $pages))
                        || count($rows) !== min(100, max(0, $nextTotal - (($page - 1) * 100)))) {
                        throw new RuntimeException('BLOG_CALENDAR_UNAVAILABLE');
                    }
                    $total = $nextTotal;
                    $pages = $nextPages;
                    $count += count($rows);
                    foreach ($rows as $row) {
                        $id = $row['id'] ?? null;
                        $value = $row['date_gmt'] ?? null;
                        if (! is_int($id) || $id <= $last || isset($seen[$id]) || ($row['status'] ?? null) !== $state
                            || ! is_string($value) || ! preg_match('/^2\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D', $value)) {
                            throw new RuntimeException('BLOG_CALENDAR_UNAVAILABLE');
                        }
                        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, new DateTimeZone('UTC'));
                        if (! $date || $date->format('Y-m-d\TH:i:s') !== $value) {
                            throw new RuntimeException('BLOG_CALENDAR_UNAVAILABLE');
                        }
                        $day = BlogPublishingTime::localDay($value.'Z');
                        if ($day >= $today) {
                            $days[$day] = true;
                        }
                        $seen[$id] = true;
                        $last = $id;
                    }
                    if ($page >= $pages && $count === $total) {
                        break;
                    }
                    if ($page === 5) {
                        throw new RuntimeException('BLOG_CALENDAR_UNAVAILABLE');
                    }
                }
            }

            return array_keys($days);
        } catch (\Throwable) {
            throw new RuntimeException('BLOG_CALENDAR_UNAVAILABLE');
        }
    }

    private function assertCalendarVacant(array $input): void
    {
        if (($input['daily_calendar'] ?? false) === true
            && in_array(BlogPublishingTime::localDay($input['scheduled_at']), $this->occupiedCalendarDays(new DateTimeImmutable('now'), false), true)) {
            throw new RuntimeException('BLOG_CALENDAR_CONFLICT');
        }
    }

    /** Complete, site-scoped category list; incomplete reads must never imply absence. */
    public function categories(): array
    {
        $rows = $this->collection('/wp/v2/categories', ['hide_empty' => false, '_fields' => 'id,name,slug,parent']);
        $ids = [];
        foreach ($rows as $row) {
            if (! is_int($row['id'] ?? null) || $row['id'] < 1 || ! is_string($row['name'] ?? null)
                || ! is_string($row['slug'] ?? null) || ! is_int($row['parent'] ?? null) || isset($ids[$row['id']])) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
            $ids[$row['id']] = true;
        }

        return $rows;
    }

    public function validateCategoryIds(array $ids): array
    {
        if (! $ids || count($ids) > 100 || count(array_unique($ids)) !== count($ids)) {
            throw new RuntimeException('BLOG_CATEGORY_UNKNOWN');
        }
        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw new RuntimeException('BLOG_CATEGORY_UNKNOWN');
            }
        }
        if (array_diff($ids, array_column($this->categories(), 'id'))) {
            throw new RuntimeException('BLOG_CATEGORY_UNKNOWN');
        }

        return array_values($ids);
    }

    private function titleKey(string $title): string
    {
        return mb_strtolower(trim(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function revision(array $row): string
    {
        $fields = array_intersect_key($row, array_flip(['id', 'slug', 'status', 'modified_gmt', 'title', 'content', 'date_gmt', 'featured_media', 'categories', 'tags', 'author']));
        ksort($fields);

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    public function preview(string $title, string $slug): array
    {
        $this->assertIdentity();

        return $this->inspect($title, $slug);
    }

    private function inspect(string $title, string $slug, int $exclude = 0): array
    {
        $base = ['context' => 'edit', 'status' => 'any', '_fields' => 'id,slug,status,link,modified_gmt,title,content,date_gmt,featured_media,categories,tags,author'];
        $rows = [...$this->collection('/wp/v2/posts', [...$base, 'slug' => $slug]),
            ...$this->collection('/wp/v2/posts', [...$base, 'search' => $title, 'search_columns' => ['post_title']])];
        $matches = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? 0;
            $name = $row['title']['raw'] ?? null;
            if (! is_int($id) || $id < 1 || ! is_string($name) || ! is_string($row['slug'] ?? null) || ! is_string($row['status'] ?? null)) {
                throw new RuntimeException('BLOG_INVALID_PREVIEW');
            }
            if ($id === $exclude) {
                continue;
            }
            $tm = $this->titleKey($name) === $this->titleKey($title);
            $sm = $row['slug'] === $slug;
            if (! $tm && ! $sm) {
                continue;
            }
            if (! $this->safePostUrl($row['link'] ?? null)) {
                throw new RuntimeException('BLOG_INVALID_PREVIEW');
            }
            $matches[$id] = ['post_id' => $id, 'title' => $name, 'slug' => $row['slug'], 'url' => $row['link'],
                'status' => $row['status'], 'title_match' => $tm, 'slug_match' => $sm, 'revision' => $this->revision($row)];
        }
        ksort($matches);
        $matches = array_values($matches);
        if (count($matches) > 100) {
            throw new RuntimeException('BLOG_INVALID_PREVIEW');
        }

        return ['write_performed' => false, 'matches' => $matches,
            'review_hash' => hash('sha256', json_encode([$this->host(), $title, $slug, $matches], JSON_THROW_ON_ERROR)),
            'seo_ready' => $this->seoAvailable()];
    }

    private function term(string $taxonomy, string $name): int
    {
        $rows = $this->collection('/wp/v2/'.$taxonomy, ['search' => html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'hide_empty' => false]);
        $exact = array_values(array_filter($rows, fn ($r) => $this->titleKey((string) ($r['name'] ?? '')) === $this->titleKey($name)));
        if (count($exact) !== 1 || ! is_int($exact[0]['id'] ?? null)) {
            throw new RuntimeException($taxonomy === 'categories' ? 'BLOG_CATEGORY_UNKNOWN' : 'BLOG_TAG_UNKNOWN');
        }

        return $exact[0]['id'];
    }

    /** Null means a complete, successful search found no exact tag. */
    private function findTag(string $name): ?int
    {
        $decoded = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $queries = array_unique([$decoded, htmlspecialchars($decoded, ENT_QUOTES | ENT_HTML401, 'UTF-8')]);
        $exact = [];
        foreach ($queries as $query) {
            $rows = $this->collection('/wp/v2/tags', ['search' => $query, 'hide_empty' => false]);
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                if (! is_int($id) || $id < 1 || ! is_string($row['name'] ?? null)) {
                    throw new RuntimeException('BLOG_TAG_UNKNOWN');
                }
                if ($this->titleKey($row['name']) === $this->titleKey($name)) {
                    $exact[$id] = $id;
                }
            }
        }
        if (count($exact) > 1) {
            throw new RuntimeException('BLOG_TAG_UNKNOWN');
        }

        return array_values($exact)[0] ?? null;
    }

    /** Plan all taxonomy operations before the irreversible receipt is created. */
    private function tagPlan(array $names): array
    {
        if (! $names || count($names) > 50) {
            throw new RuntimeException('BLOG_TAG_UNKNOWN');
        }
        $plan = [];
        foreach ($names as $name) {
            if (! is_string($name)) {
                throw new RuntimeException('BLOG_TAG_UNKNOWN');
            }
            $name = trim(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($name === '' || mb_strlen($name) > 200 || preg_match('/[<>\\x00-\\x1f\\x7f]/u', $name)) {
                throw new RuntimeException('BLOG_TAG_UNKNOWN');
            }
            $key = $this->titleKey($name);
            if (! isset($plan[$key])) {
                $plan[$key] = ['name' => $name, 'id' => $this->findTag($name)];
            }
        }
        if (collect($plan)->contains(fn ($tag) => $tag['id'] === null)) {
            $methods = $this->request('OPTIONS', '/wp/v2/tags')->json('methods');
            if (! is_array($methods) || ! in_array('POST', $methods, true)) {
                throw new RuntimeException('BLOG_TAG_UNKNOWN');
            }
        }

        return array_values($plan);
    }

    private function resolveTag(array $tag): int
    {
        // Recheck immediately before a possible create; WP owns concurrent term uniqueness.
        $id = $this->findTag($tag['name']);
        if ($tag['id'] !== null && $id !== $tag['id']) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
        if ($id === null) {
            $row = $this->post('/wp/v2/tags', ['name' => $tag['name']]);
            $id = ($row['code'] ?? null) === 'term_exists' ? ($row['data']['term_id'] ?? null) : ($row['id'] ?? null);
            if (! is_int($id) || $id < 1) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
            $read = $this->get('/wp/v2/tags/'.$id, ['context' => 'edit', '_fields' => 'id,name,taxonomy']);
            if (($read['id'] ?? null) !== $id || ($read['taxonomy'] ?? null) !== 'post_tag'
                || $this->titleKey((string) ($read['name'] ?? '')) !== $this->titleKey($tag['name'])
                || $this->findTag($tag['name']) !== $id) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
        }

        return $id;
    }

    private function categoryId(string $name): int
    {
        // BYL's editorial labels are not necessarily the actual WP term names.
        // Resolve only verified site-scoped aliases and validate the term identity.
        if (in_array($this->host(), ['www.beyourlover.com', 'beyourlover.com'], true)) {
            $term = match ($this->titleKey($name)) {
                'tips & advices', 'sex tips & advice' => [120, 'sex-tips-advice', 'sex tips & advice'],
                'positions', 'sex positions' => [954, 'sex-positions', 'sex positions'],
                default => null,
            };
            if ($term !== null) {
                [$id, $slug, $title] = $term;
                $row = $this->get('/wp/v2/categories/'.$id, ['context' => 'edit', '_fields' => 'id,name,slug']);
                if (($row['id'] ?? null) !== $id || ($row['slug'] ?? null) !== $slug
                    || $this->titleKey((string) ($row['name'] ?? '')) !== $title) {
                    throw new RuntimeException('BLOG_CATEGORY_UNKNOWN');
                }

                return $id;
            }
        }

        return $this->term('categories', $name);
    }

    private function categoryIds(string $names): array
    {
        $parts = array_map('trim', explode(',', $names));
        if (count($parts) > 20 || in_array('', $parts, true)) {
            throw new RuntimeException('BLOG_CATEGORY_UNKNOWN');
        }

        return array_values(array_unique(array_map(fn (string $name): int => $this->categoryId($name), $parts)));
    }

    private function receiptPath(string $job): string
    {
        if (! Str::isUuid($job)) {
            throw new RuntimeException('BLOG_INVALID');
        }

        return 'blog-publications/'.$job.'/native-receipt.json';
    }

    private function saveReceipt(string $path, array $receipt): void
    {
        if (! Storage::disk('local')->put($path, json_encode($receipt, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
    }

    /** Validate the exact source IDs before creating tags, media or posts. */
    private function verifyProductCards(string $blocks): void
    {
        preg_match_all('/^\[product_card id="([1-9][0-9]{0,9})"\]$/m', $blocks, $matches);
        $ids = array_unique($matches[1]);
        if (count($ids) > 50) {
            throw new RuntimeException('BLOG_PRODUCT_UNKNOWN');
        }
        foreach ($ids as $id) {
            try {
                $product = $this->get('/wc/v3/products/'.$id, ['_fields' => 'id,status']);
                if (($product['id'] ?? null) !== (int) $id || ($product['status'] ?? null) !== 'publish') {
                    throw new RuntimeException('BLOG_PRODUCT_UNKNOWN');
                }
            } catch (\Throwable) {
                throw new RuntimeException('BLOG_PRODUCT_UNKNOWN');
            }
        }
    }

    private function prepareMedia(array $input): array
    {
        $dom = new DOMDocument;
        if (! @$dom->loadHTML('<?xml encoding="UTF-8">'.$input['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('BLOG_MEDIA_INVALID');
        }
        $alts = ['cover' => $input['title']];
        foreach ($dom->getElementsByTagName('img') as $img) {
            if (! preg_match('/^BLOG_MEDIA_(image-[1-9][0-9]?)_END$/D', $img->getAttribute('src'), $m)
                || isset($alts[$m[1]]) || ! isset($input['media'][$m[1]])) {
                throw new RuntimeException('BLOG_MEDIA_INVALID');
            }
            $alts[$m[1]] = mb_substr(trim($img->getAttribute('alt')) ?: 'Illustration for '.$input['title'], 0, 180);
        }
        if (array_diff_key($input['media'], $alts) || array_diff_key($alts, $input['media']) || count($alts) > 13) {
            throw new RuntimeException('BLOG_MEDIA_INVALID');
        }
        $images = [];
        $total = 0;
        foreach ($alts as $key => $alt) {
            $bytes = base64_decode($input['media'][$key], true);
            $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
            $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
            if (! $ext || strlen($bytes) > 3145728 || $info[0] > 6000 || $info[1] > 6000 || ($total += strlen($bytes)) > 12582912) {
                throw new RuntimeException('BLOG_MEDIA_INVALID');
            }
            $images[$key] = ['bytes' => $bytes, 'mime' => $info['mime'], 'alt' => $alt,
                'filename' => (substr(Str::slug($alt), 0, 110) ?: $input['slug'].'-'.$key).'.'.$ext];
        }

        return $images;
    }

    private function upload(array $image): array
    {
        $row = $this->request('POST', '/wp/v2/media', [], $image['bytes'], ['Content-Type' => $image['mime'],
            'Content-Disposition' => 'attachment; filename="'.$image['filename'].'"'])->json();
        $id = $row['id'] ?? null;
        if (! is_int($id) || $id < 1) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
        $this->post('/wp/v2/media/'.$id, ['alt_text' => $image['alt'], 'title' => $image['alt']]);
        $read = $this->get('/wp/v2/media/'.$id, ['context' => 'edit']);
        if (($read['alt_text'] ?? null) !== $image['alt'] || ($read['title']['raw'] ?? null) !== $image['alt']
            || ! $this->safeMediaUrl($read['source_url'] ?? null)) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }

        return ['id' => $id, 'url' => $read['source_url']];
    }

    private function verifySeo(int $id, array $expected): void
    {
        $read = $this->get(self::SeoAbility.'/run', ['input' => ['post_id' => $id]]);
        if (($read['post_id'] ?? null) !== $id || isset($read['error'])) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
        foreach (['seo_title' => 'title', 'meta_description' => 'description', 'focus_keyword' => 'focus_keyword'] as $key => $field) {
            if (isset($expected[$key]) && ($read[$field] ?? null) !== $expected[$key]) {
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
        }
    }

    private function verifyPost(array $row, array $payload, int $id, string $status): void
    {
        if (($row['id'] ?? null) !== $id || ($row['status'] ?? null) !== $status
            || ($row['slug'] ?? null) !== $payload['slug'] || ($row['title']['raw'] ?? null) !== $payload['title']
            || ($row['content']['raw'] ?? null) !== $payload['content'] || ($row['featured_media'] ?? null) !== $payload['featured_media']
            || ($row['author'] ?? null) !== $payload['author']
            || array_diff($row['categories'] ?? [], $payload['categories']) || array_diff($payload['categories'], $row['categories'] ?? [])
            || array_diff($row['tags'] ?? [], $payload['tags']) || array_diff($payload['tags'], $row['tags'] ?? [])) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
    }

    public function publish(array $input, string $idempotencyKey): array
    {
        // A series of native calls cannot guarantee atomic overwrite of a live post.
        if (($input['action'] ?? '') !== 'new') {
            throw new RuntimeException('BLOG_NATIVE_OVERWRITE_REVIEW');
        }
        $path = $this->receiptPath($input['job_key']);
        $lock = Cache::lock('erp-blog-native:'.$this->host(), 3600);
        if (! $lock->get()) {
            throw new RuntimeException('BLOG_BUSY');
        }
        try {
            if (Storage::disk('local')->exists($path)) {
                $receipt = json_decode((string) Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
                if (($receipt['stage'] ?? null) !== 'verified' || ($receipt['host'] ?? null) !== $this->host()
                    || ($receipt['attempt'] ?? null) !== hash('sha256', $idempotencyKey)
                    || ($receipt['author_id'] ?? null) !== (int) config('blog_publishing.author_id')) {
                    throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
                }

                return ['post_id' => $receipt['post_id']];
            }
            $this->assertIdentity();
            $preview = $this->inspect($input['title'], $input['slug']);
            if ($preview['review_hash'] !== $input['review_hash']) {
                throw new RuntimeException('BLOG_REVIEW_STALE');
            }
            if (! $preview['seo_ready']) {
                throw new RuntimeException('BLOG_SEO_UNAVAILABLE');
            }
            if (collect($preview['matches'])->contains('slug_match', true)) {
                throw new RuntimeException('BLOG_SLUG_CONFLICT');
            }
            $due = strtotime($input['scheduled_at']);
            if (! $due || $due < time() + 120) {
                throw new RuntimeException('BLOG_SCHEDULE_CHANGED');
            }
            $categories = array_key_exists('category_ids', $input)
                ? $this->validateCategoryIds($input['category_ids'])
                : $this->categoryIds($input['category']);
            $tagPlan = $this->tagPlan($input['tags']);
            $images = $this->prepareMedia($input);
            $serializer = new GutenbergArticleSerializer;
            $this->verifyProductCards($serializer->serialize($input['html']));
            $seo = array_intersect_key($input['seo'], array_flip(['seo_title', 'meta_description', 'focus_keyword']));
            if (! isset($seo['seo_title']) || (int) $input['author_id'] !== (int) config('blog_publishing.author_id')) {
                throw new RuntimeException('BLOG_INVALID');
            }
            $this->assertCalendarVacant($input);
            // Persist irreversible-attempt marker before any remote write. No automatic replay.
            $receipt = ['stage' => 'started', 'host' => $this->host(), 'attempt' => hash('sha256', $idempotencyKey), 'author_id' => (int) $input['author_id'], 'media_ids' => [], 'tag_ids' => []];
            $this->saveReceipt($path, $receipt);
            try {
                foreach ($tagPlan as $tag) {
                    $receipt['tag_ids'][] = $this->resolveTag($tag);
                    $this->saveReceipt($path, $receipt);
                }
                $tags = array_values(array_unique($receipt['tag_ids']));
                $html = $input['html'];
                $mediaIds = [];
                foreach ($images as $key => $image) {
                    $media = $this->upload($image);
                    $receipt['media_ids'][$key] = $media['id'];
                    $this->saveReceipt($path, $receipt);
                    if ($key !== 'cover') {
                        $mediaIds[$media['url']] = $media['id'];
                        $html = str_replace('BLOG_MEDIA_'.$key.'_END', htmlspecialchars($media['url'], ENT_QUOTES, 'UTF-8'), $html);
                    }
                }
                $payload = ['title' => $input['title'], 'slug' => $input['slug'], 'content' => $serializer->serialize($html, $mediaIds),
                    'featured_media' => $receipt['media_ids']['cover'], 'categories' => $categories, 'tags' => $tags, 'author' => (int) $input['author_id']];
                $draft = $this->post('/wp/v2/posts', [...$payload, 'status' => 'draft']);
                $id = $draft['id'] ?? null;
                if (! is_int($id) || $id < 1) {
                    throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
                }
                $receipt['post_id'] = $id;
                $receipt['stage'] = 'draft';
                $this->saveReceipt($path, $receipt);
                $this->verifyPost($this->get('/wp/v2/posts/'.$id, ['context' => 'edit']), $payload, $id, 'draft');
                $meta = [];
                foreach (['seo_title' => 'rank_math_title', 'meta_description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword'] as $key => $field) {
                    if (isset($seo[$key])) {
                        $meta[$field] = $seo[$key];
                    }
                }
                $this->post('/rankmath/v1/updateMeta', ['objectType' => 'post', 'objectID' => $id, 'meta' => $meta]);
                $this->verifySeo($id, $seo);
                $recheck = $this->inspect($input['title'], $input['slug'], $id);
                if ($recheck['review_hash'] !== $input['review_hash'] || ! $recheck['seo_ready'] || $due < time() + 120) {
                    throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
                }
                // Recheck after creating the draft, before making it scheduled. A concurrent
                // native WP edit cannot be locked by the ERP; never move a reservation when a collision occurs.
                $this->assertCalendarVacant($input);
                $this->post('/wp/v2/posts/'.$id, ['status' => 'future', 'date_gmt' => gmdate('Y-m-d\TH:i:s', $due)]);
                $row = $this->get('/wp/v2/posts/'.$id, ['context' => 'edit']);
                $this->verifyPost($row, $payload, $id, 'future');
                $this->verifySeo($id, $seo);
                if (($row['date_gmt'] ?? null) !== gmdate('Y-m-d\TH:i:s', $due) || ! $this->safePostUrl($row['link'] ?? null)) {
                    throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
                }
                $receipt['stage'] = 'verified';
                $receipt['category_ids'] = $categories;
                $receipt['date'] = gmdate('Y-m-d H:i:s', $due);
                $receipt['slug'] = $payload['slug'];
                $this->saveReceipt($path, $receipt);

                return ['post_id' => $id];
            } catch (\Throwable) {
                // A failed receipt is intentionally not reset or retried.
                throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
        } finally {
            $lock->release();
        }
    }

    /** Cancel only the exact ERP-owned future post. Never retry an uncertain mutation. */
    public function cancelScheduled(string $jobKey, int $postId, string $expectedDate): array
    {
        $lock = Cache::lock('erp-blog-native:'.$this->host(), 3600);
        if (! $lock->get()) {
            throw new RuntimeException('BLOG_BUSY');
        }
        try {
            $this->assertIdentity();
            $path = $this->receiptPath($jobKey);
            $receipt = json_decode((string) Storage::disk('local')->get($path), true);
            $state = $this->status($jobKey, $postId);
            if ($postId < 1 || $state['post_id'] !== $postId || $state['status'] !== 'future'
                || $state['date'] !== $expectedDate) {
                throw new RuntimeException('BLOG_CANCEL_REVIEW');
            }
            if (strtotime($expectedDate.' UTC') < time() + 120) {
                throw new RuntimeException('BLOG_CANCEL_TOO_LATE');
            }
            $receipt['stage'] = 'cancel_started';
            $this->saveReceipt($path, $receipt);
            try {
                $this->post('/wp/v2/posts/'.$postId, ['status' => 'draft']);
                $row = $this->get('/wp/v2/posts/'.$postId, ['context' => 'edit']);
                if (($row['id'] ?? null) !== $postId || ($row['slug'] ?? null) !== $receipt['slug']
                    || ($row['author'] ?? null) !== $receipt['author_id'] || ($row['status'] ?? null) !== 'draft'
                    || ! $this->safePostUrl($row['link'] ?? null)) {
                    throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
                }
                $receipt['stage'] = 'cancelled';
                $this->saveReceipt($path, $receipt);

                return ['post_id' => $postId, 'status' => 'draft', 'url' => $row['link']];
            } catch (\Throwable) {
                throw new RuntimeException('BLOG_CANCEL_UNKNOWN');
            }
        } finally {
            $lock->release();
        }
    }

    /** Only mutate categories on a receipt-verified post; an uncertain write is never replayed. */
    public function updateCategories(string $jobKey, int $postId, string $expectedDate, string $expectedStatus, array $ids, array $expectedIds): array
    {
        $lock = Cache::lock('erp-blog-native:'.$this->host(), 3600);
        if (! $lock->get()) throw new RuntimeException('BLOG_BUSY');
        try {
            $this->assertIdentity();
            $ids = $this->validateCategoryIds($ids);
            $state = $this->status($jobKey, $postId);
            if ($state['date'] !== $expectedDate || $state['status'] !== $expectedStatus || ! in_array($expectedStatus, ['future', 'publish'], true)) {
                throw new RuntimeException('BLOG_REVIEW_STALE');
            }
            if (! is_array($state['category_ids']) || count($state['category_ids']) !== count($expectedIds) || array_diff($state['category_ids'], $expectedIds) || array_diff($expectedIds, $state['category_ids'])) throw new RuntimeException('BLOG_REVIEW_STALE');
            $before = $this->get('/wp/v2/posts/'.$postId, ['context' => 'edit']);
            $path = $this->receiptPath($jobKey);
            $receipt = json_decode((string) Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
            foreach (['id', 'slug', 'author', 'status', 'date_gmt', 'link', 'content', 'title', 'excerpt'] as $field) {
                if (! array_key_exists($field, $before)) throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
            }
            if (! is_array($before['categories'] ?? null) || count($before['categories']) !== count($expectedIds) || array_diff($before['categories'], $expectedIds) || array_diff($expectedIds, $before['categories'])) throw new RuntimeException('BLOG_REVIEW_STALE');
            if (($before['id'] ?? null) !== $postId || ($before['slug'] ?? null) !== ($receipt['slug'] ?? null)
                || ($before['author'] ?? null) !== ($receipt['author_id'] ?? null) || ! $this->safePostUrl($before['link'] ?? null) || ($before['status'] ?? null) !== $expectedStatus
                || str_replace('T', ' ', (string) $before['date_gmt']) !== $expectedDate) throw new RuntimeException('BLOG_REVIEW_STALE');
            $receipt['stage'] = 'category_started';
            $this->saveReceipt($path, $receipt);
            try {
                $this->post('/wp/v2/posts/'.$postId, ['categories' => $ids]);
                $after = $this->get('/wp/v2/posts/'.$postId, ['context' => 'edit']);
                foreach (['id', 'slug', 'author', 'status', 'date_gmt', 'link', 'content', 'title', 'excerpt'] as $field) {
                    if (! array_key_exists($field, $after) || $after[$field] !== $before[$field]) throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
                }
                $actual = $after['categories'] ?? null;
                if (! is_array($actual) || count($actual) !== count($ids) || array_diff($actual, $ids) || array_diff($ids, $actual)) throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
                $receipt['stage'] = 'verified';
                $receipt['category_ids'] = $ids;
                $this->saveReceipt($path, $receipt);
                return ['category_ids' => $ids];
            } catch (\Throwable) {
                throw new RuntimeException('BLOG_CATEGORY_UPDATE_UNKNOWN');
            }
        } finally {
            $lock->release();
        }
    }

    public function status(string $jobKey, int $postId): array
    {
        $path = $this->receiptPath($jobKey);
        $receipt = json_decode((string) Storage::disk('local')->get($path), true);
        $id = $receipt['post_id'] ?? 0;
        if (($receipt['stage'] ?? null) !== 'verified' || ($receipt['host'] ?? null) !== $this->host()
            || ! is_int($id) || $id < 1 || ($postId && $postId !== $id)) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }
        $row = $this->get('/wp/v2/posts/'.$id, ['context' => 'edit']);
        if (($row['id'] ?? null) !== $id || ($row['slug'] ?? null) !== $receipt['slug']
            || ($row['author'] ?? null) !== ($receipt['author_id'] ?? null) || ! $this->safePostUrl($row['link'] ?? null)
            || str_replace('T', ' ', (string) ($row['date_gmt'] ?? '')) !== $receipt['date']) {
            throw new RuntimeException('BLOG_PROVIDER_UNKNOWN');
        }

        return ['post_id' => $id, 'status' => $row['status'], 'url' => $row['link'], 'date' => $receipt['date'], 'category_ids' => $row['categories'] ?? null];
    }
}
