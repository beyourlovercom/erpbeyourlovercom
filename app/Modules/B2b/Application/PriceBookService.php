<?php

namespace App\Modules\B2b\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductMedia;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PriceBookService
{
    public function __construct(private readonly AuditService $audit) {}

    public const CATALOGUE_BRANDS = ['BYL', 'MOMONII'];

    public const DROPSHIPPING_COSTS = ['first_mile' => '2.00', 'warehouse_operation' => '1.00', 'warehousing' => '2.00', 'loss_allowance' => '3.00'];

    public const DEFAULT_DROPSHIPPING_MARKUP = '8.00';

    public const PRICE_COLUMNS = ['msrp', 'wholesale_price', 'distributor_price', 'dropshipping_price'];

    /** Explicit column selections are authoritative; legacy restrictions remain valid until edited. */
    public static function visiblePriceColumns(object $book, array $payload): array
    {
        if (in_array($book->kind, ['standard', 'brand_share'], true)) {
            return self::PRICE_COLUMNS;
        }
        if ($book->kind !== 'dealer') {
            return ['unit_price'];
        }
        $policy = $payload['policy'] ?? [];
        $drop = ($policy['price_mode'] ?? 'dealer') === 'dropshipping';
        if (isset($policy['public_price_columns'])) {
            return array_values(array_intersect($drop ? self::PRICE_COLUMNS : [...self::PRICE_COLUMNS, 'unit_price'], $policy['public_price_columns']));
        }
        if ($drop) {
            return match ($policy['dropshipping_public_tiers'] ?? 'all') {
                'none' => ['dropshipping_price'],
                'msrp' => ['msrp', 'dropshipping_price'],
                default => self::PRICE_COLUMNS,
            };
        }

        return ! empty($payload['terms']['show_standard_prices']) ? ['msrp', 'wholesale_price', 'distributor_price', 'unit_price'] : ['unit_price'];
    }

    public static function dropshippingPrice(string $base, string $markup): string
    {
        return number_format(((int) round((float) $base * 100) + (int) round((float) $markup * 100)) / 100, 2, '.', '');
    }

    public static function catalogueBrand(array $row): ?string
    {
        if (in_array($row['catalogue_brand'] ?? null, self::CATALOGUE_BRANDS, true)) {
            return $row['catalogue_brand'];
        }

        return match (strtoupper(trim((string) ($row['brand'] ?? '')))) {
            'BEYOURLOVER', 'BYL' => 'BYL',
            'MOMONI', 'MOMONII' => 'MOMONII',
            default => null,
        };
    }

    private function standardBook(): object
    {
        return DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
    }

    public function brandShares(User $actor): array
    {
        abort_unless($actor->can('b2b.view'), 403);

        return collect(self::CATALOGUE_BRANDS)->mapWithKeys(function ($brand) {
            $book = DB::table('b2b_price_books')->where('identity_key', 'brand-share:'.$brand)->first();

            return [$brand => $book ? $this->summary($book) : null];
        })->all();
    }

    public function issueBrandShare(User $actor, string $brand): string
    {
        abort_unless(in_array($brand, self::CATALOGUE_BRANDS, true), 422);
        abort_unless($actor->can('b2b.view') && $actor->can('b2b.operate'), 403);

        return DB::transaction(function () use ($actor, $brand) {
            $master = DB::table('b2b_price_books')->where('identity_key', 'standard')->lockForUpdate()->firstOrFail();
            $published = $this->revision($master);
            abort_unless(collect($published?->payload['rows'] ?? [])->contains(fn ($row) => self::catalogueBrand($row) === $brand), 422, '本品牌尚未发布标准报价。');
            $key = 'brand-share:'.$brand;
            $book = DB::table('b2b_price_books')->where('identity_key', $key)->first();
            if (! $book) {
                $id = DB::table('b2b_price_books')->insertGetId(['kind' => 'brand_share', 'identity_key' => $key, 'share_slug' => $brand === 'BYL' ? 'global' : 'm', 'owner_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
                $book = $this->book($id);
            }
            $slug = $brand === 'BYL' ? 'global' : 'm';
            if ($book->share_slug !== $slug) {
                DB::table('b2b_price_books')->where('id', $book->id)->update(['share_slug' => $slug]);
            }
            if ($book->share_digest) {
                return $this->existingShare($actor, $book->id);
            }

            return $this->share($actor, $book->id, false);
        });
    }

    /** Resolve explicit inheritance policy against the current published master, never drafts. */
    public function effectivePayload(object $book, object $revision): array
    {
        $payload = $revision->payload;
        if ($book->kind !== 'dealer' || ! isset($payload['policy'])) {
            return $payload;
        }
        $policy = $payload['policy'];
        $standard = $this->revision($this->standardBook());
        $overrides = collect($payload['rows'])->keyBy('product_id');
        $dropshipping = ($policy['price_mode'] ?? 'dealer') === 'dropshipping';
        $markup = $policy['dropshipping_markup'] ?? $standard?->payload['terms']['dropshipping_markup'] ?? self::DEFAULT_DROPSHIPPING_MARKUP;
        $standardRows = collect($standard?->payload['rows'] ?? []);
        $live = Product::query()->businessCatalog()->where('is_active', true)->whereIn('id', $standardRows->pluck('product_id'))->pluck('sku', 'id');
        $standardRows = $standardRows->filter(fn ($row) => $live->get($row['product_id']) === $row['sku']);
        $payload['override_rows'] = $payload['rows'];
        $payload['rows'] = $standardRows->filter(fn ($row) => $policy['scope'] === 'all'
            ? ! in_array($row['product_id'], $policy['excluded_ids'], true)
            : in_array($row['product_id'], $policy['selected_ids'], true))
            ->map(function ($row) use ($overrides, $standard, $dropshipping, $markup) {
                $override = $overrides->get($row['product_id']);
                // An SKU identity change must not transfer a special price to a different SKU.
                if ($override && $override['sku'] !== $row['sku']) {
                    $override = null;
                }
                $price = $dropshipping
                    ? self::dropshippingPrice($row['distributor_price'], $override['dropshipping_markup'] ?? $markup)
                    : $row['distributor_price'];

                return [...$row, 'unit_price' => $override['unit_price'] ?? $price,
                    'price_override' => isset($override['unit_price']) || ($dropshipping && isset($override['dropshipping_markup'])), 'moq' => $dropshipping ? 1 : ($override['moq'] ?? null),
                    'reference_price' => $row['distributor_price'], 'reference_revision_id' => (int) $standard->id,
                    'public_tiers' => array_intersect_key($row, array_flip(self::PRICE_COLUMNS))];
            })->values()->all();
        if ($policy['inherit_terms']) {
            $payload['terms'] = $standard?->payload['terms'] ?? [];
        }
        if ($dropshipping || isset($policy['public_price_columns'])) {
            $payload['terms']['show_standard_prices'] = count(array_diff(self::visiblePriceColumns($book, $payload), $dropshipping ? ['dropshipping_price'] : ['unit_price'])) > 0;
        }

        return $payload;
    }

    public function book(int $id): object
    {
        return DB::table('b2b_price_books')->where('id', $id)->first() ?? abort(404);
    }

    public function available(object $book): bool
    {
        return match ($book->kind) {
            'standard' => true,
            'brand_share' => in_array($book->identity_key, ['brand-share:BYL', 'brand-share:MOMONII'], true),
            'dealer' => Company::query()->whereKey($book->company_id)->whereNull('archived_at')->exists(),
            'partner' => OrderCollaborationPartner::query()->whereKey($book->partner_id)->where('is_active', true)->whereNotIn('code', ['CHUNYI', 'MTZN'])->exists(),
            default => false,
        };
    }

    public function canView(User $user, object $book): bool
    {
        if (! $this->available($book)) {
            return false;
        }
        if ($book->kind === 'partner') {
            return $user->can('b2b.partner.view') || $user->can('b2b.approve');
        }

        return $user->can('b2b.view') && (in_array($book->kind, ['standard', 'brand_share'], true) || $user->can('b2b.approve') || Company::query()->whereKey($book->company_id)->where('owner_id', $user->id)->whereNull('archived_at')->exists());
    }

    public function canEdit(User $user, object $book): bool
    {
        return $this->canView($user, $book) && $user->can($book->kind === 'partner' ? 'b2b.partner.operate' : 'b2b.operate');
    }

    public function revision(object $book, string $which = 'published'): ?object
    {
        if ($book->kind === 'brand_share') {
            if ($which === 'pending') {
                return null;
            }
            $revision = $this->revision($this->standardBook());
            if (! $revision) {
                return null;
            }
            $brand = substr($book->identity_key, strlen('brand-share:'));
            $revision->payload['rows'] = collect($revision->payload['rows'])->filter(fn ($row) => self::catalogueBrand($row) === $brand)->values()->all();

            return $revision;
        }
        $id = $which === 'pending' ? $book->pending_revision_id : $book->published_revision_id;
        if (! $id) {
            return null;
        }
        $r = DB::table('b2b_price_revisions')->where('book_id', $book->id)->where('id', $id)->where('state', $which === 'pending' ? 'pending' : 'published')->first();
        if ($r) {
            $r->payload = json_decode($r->payload, true, flags: JSON_THROW_ON_ERROR);
            if ($book->kind === 'standard') {
                $markup = $r->payload['terms']['dropshipping_markup'] ?? self::DEFAULT_DROPSHIPPING_MARKUP;
                $r->payload['terms']['dropshipping_markup'] = $markup;
                foreach ($r->payload['rows'] as &$row) {
                    $row['dropshipping_price'] = self::dropshippingPrice($row['distributor_price'], $markup);
                }
                unset($row);
            }
        }

        return $r;
    }

    public function title(object $book): string
    {
        return match ($book->kind) {
            'standard' => 'B2B 标准产品价表',
            'brand_share' => $book->identity_key === 'brand-share:BYL' ? 'BeYourLover' : 'MOMONII',
            'dealer' => (string) Company::query()->whereKey($book->company_id)->value('name'),
            'partner' => (string) OrderCollaborationPartner::query()->whereKey($book->partner_id)->value('name'),
            default => '',
        };
    }

    public function summary(object $book): array
    {
        $revision = $book->kind === 'dealer' ? $this->revision($book) : null;
        $policy = $revision?->payload['policy'] ?? null;

        return ['id' => (int) $book->id, 'kind' => $book->kind, 'entity_id' => $book->company_id ? (int) $book->company_id : ($book->partner_id ? (int) $book->partner_id : null), 'title' => $this->title($book),
            'published_revision_id' => $book->kind === 'brand_share' ? $this->revision($book)?->id : ($book->published_revision_id ? (int) $book->published_revision_id : null),
            'pending_revision_id' => $book->pending_revision_id ? (int) $book->pending_revision_id : null,
            'share_issued' => ! empty($book->share_digest),
            'share_active' => $this->shareActive($book),
            'share_expires_label' => $book->share_expires_at ? Carbon::parse($book->share_expires_at, 'UTC')->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s').' (北京时间)' : null,
            'share_recoverable' => ! empty($book->share_ciphertext),
            'share_expires_at' => $book->share_expires_at,
            'share_slug' => $book->share_slug ?? null,
            'share_password_required' => ! empty($book->share_password_hash),
            'selection_mode' => $policy['scope'] ?? ($revision ? 'snapshot' : 'all'),
            'price_mode' => $policy['price_mode'] ?? 'dealer',
            'override_count' => $policy ? count(array_filter($revision->payload['rows'], fn ($r) => isset($r['unit_price']) || isset($r['dropshipping_markup']))) : ($revision ? count($revision->payload['rows']) : 0),
            'inherit_terms' => $policy['inherit_terms'] ?? ! $revision];
    }

    public function references(array $ids): array
    {
        $standard = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
        $revision = $this->revision($standard);
        $rows = collect($revision?->payload['rows'] ?? [])->whereIn('product_id', $ids);

        return $rows->mapWithKeys(fn ($r) => [(string) $r['product_id'] => [
            'distributor_price' => $r['distributor_price'], 'dropshipping_price' => $r['dropshipping_price'], 'currency' => $revision->payload['currency'], 'revision_id' => (int) $revision->id,
        ]])->all();
    }

    /** All eligible approved standard products; never truncate to a search page. */
    public function approvedCatalogue(): array
    {
        $book = DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
        $revision = $this->revision($book);
        $rows = collect($revision?->payload['rows'] ?? []);
        $live = Product::query()->businessCatalog()->where('is_active', true)
            ->whereIn('id', $rows->pluck('product_id'))->get(['id', 'sku', 'name', 'brand'])->keyBy('id');

        return [
            'revision_id' => $revision ? (int) $revision->id : null,
            'terms' => $revision?->payload['terms'] ?? [],
            'products' => $rows->filter(fn ($row) => $live->get($row['product_id'])?->sku === $row['sku'])
                ->map(fn ($row) => [...$live->get($row['product_id'])->only(['id', 'sku', 'name', 'brand']),
                    'specifications' => $row['specifications'] ?? '', 'features' => $row['features'] ?? '', 'catalogue_brand' => self::catalogueBrand($row),
                    'reference' => ['msrp' => $row['msrp'], 'wholesale_price' => $row['wholesale_price'], 'distributor_price' => $row['distributor_price'], 'dropshipping_price' => $row['dropshipping_price'], 'currency' => 'USD', 'revision_id' => (int) $revision->id]])
                ->sortBy('sku')->values()->all(),
        ];
    }

    public function createBook(User $actor, string $kind, int $entityId): object
    {
        abort_unless(in_array($kind, ['dealer', 'partner'], true), 422);

        return DB::transaction(function () use ($actor, $kind, $entityId) {
            if ($kind === 'dealer') {
                abort_unless($actor->can('b2b.view') && $actor->can('b2b.operate'), 403);
                $entity = Company::query()->whereNull('archived_at')->lockForUpdate()->findOrFail($entityId);
                abort_unless($actor->can('b2b.approve') || (int) $entity->owner_id === (int) $actor->id, 403);
                $owner = $entity->owner_id;
            } else {
                abort_unless($actor->can('b2b.partner.view') && $actor->can('b2b.partner.operate'), 403);
                $entity = OrderCollaborationPartner::query()->where('is_active', true)->lockForUpdate()->findOrFail($entityId);
                abort_if(in_array($entity->code, ['CHUNYI', 'MTZN'], true), 422, '经销商报价统一在 B2B 经销商管理维护。');
                $owner = $actor->id;
            }
            $key = $kind.':'.$entityId;
            $book = DB::table('b2b_price_books')->where('identity_key', $key)->first();
            if ($book) {
                abort_unless($this->canEdit($actor, $book), 403);

                return $book;
            }
            $id = DB::table('b2b_price_books')->insertGetId([
                'kind' => $kind, 'identity_key' => $key, 'company_id' => $kind === 'dealer' ? $entityId : null,
                'partner_id' => $kind === 'partner' ? $entityId : null, 'owner_id' => $owner, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->record($actor, 'book_created', $id, null, ['kind' => $kind, 'entity_id' => $entityId]);

            return $this->book($id);
        });
    }

    private function validatePayload(object $book, array $input): array
    {
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D'];
        $rules = [
            'currency' => ['required', 'in:USD'],
            'rows' => ['present', 'array', 'max:500'],
            'rows.*.product_id' => ['required', 'integer', 'distinct', 'min:1'],
            'rows.*.reference_revision_id' => ['nullable', 'integer', 'min:1'],
            'rows.*.specifications' => ['nullable', 'string', 'max:4000'],
            'rows.*.features' => ['nullable', 'string', 'max:4000'],
            'warehouse_ids' => ['sometimes', 'array', 'max:30'],
            'warehouse_ids.*' => ['integer', 'distinct', 'min:1'],
        ];
        foreach ($book->kind === 'standard' ? ['msrp', 'wholesale_price', 'distributor_price'] : ['unit_price'] as $field) {
            $rules['rows.*.'.$field] = $money;
        }
        if ($book->kind === 'standard') {
            $rules['rows.*.catalogue_brand'] = ['sometimes', 'nullable', 'in:BYL,MOMONII'];
            $rules['rows.*.msrp_source'] = ['sometimes', 'in:manual,www'];
            $rules['rows.*.refresh_www'] = ['sometimes', 'boolean'];
            $rules['terms.dropshipping_markup'] = ['sometimes', 'string', 'regex:/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?$/D'];
        }
        if ($book->kind === 'partner') {
            $rules['fees'] = ['required', 'array'];
            foreach (['operation_cost', 'estimated_shipping', 'tier_1', 'tier_2', 'tier_3', 'tier_4', 'promotion_price'] as $field) {
                $rules['fees.'.$field] = $money;
            }
            $rules['fees.promotion_enabled'] = ['required', 'boolean'];
            $rules['fees.effective_month'] = ['required', 'date_format:Y-m'];
        }
        if (in_array($book->kind, ['standard', 'dealer'], true)) {
            $rules['terms'] = ['sometimes', 'array'];
            $rules['terms.show_standard_prices'] = ['sometimes', 'boolean'];
            foreach (['sample_moq', 'wholesale_moq', 'distributor_moq'] as $field) {
                $rules['terms.'.$field] = ['nullable', 'integer', 'min:1', 'max:1000000'];
            }
            foreach (['lead_time', 'payment', 'shipping', 'notes', 'msrp_description', 'wholesale_description', 'distributor_description', 'your_price_description'] as $field) {
                $rules['terms.'.$field] = ['nullable', 'string', 'max:1000'];
            }
            $rules['rows.*.moq'] = ['nullable', 'integer', 'min:1', 'max:1000000'];
        }
        $data = Validator::make($input, $rules)->validate();
        $ids = array_column($data['rows'], 'product_id');
        $products = Product::query()->businessCatalog()->whereIn('id', $ids)->get(['id', 'sku', 'name', 'brand', 'is_active'])->keyBy('id');
        $refs = $this->references($ids);
        $previous = collect($this->revision($book)?->payload['rows'] ?? [])->keyBy('product_id');
        $terms = in_array($book->kind, ['standard', 'dealer'], true) ? ($data['terms'] ?? $this->revision($book)?->payload['terms'] ?? []) : [];
        $standardBook = $book->kind === 'dealer'
            ? DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail() : null;
        $standardRevision = $standardBook ? $this->revision($standardBook) : null;
        $standardRows = collect($standardRevision?->payload['rows'] ?? [])->keyBy('product_id');
        if ($book->kind === 'dealer' && ! array_key_exists('terms', $data) && ! $book->published_revision_id) {
            $terms = $standardRevision?->payload['terms'] ?? [];
        }

        if ($book->kind === 'standard') {
            $refreshCount = collect($data['rows'])->filter(fn ($r) => ($r['msrp_source'] ?? $previous->get((int) $r['product_id'])['msrp_source'] ?? 'manual') === 'www' && (! empty($r['refresh_www']) || ($previous->get((int) $r['product_id'])['msrp_source'] ?? 'manual') !== 'www'))->count();
            if ($refreshCount > 1) {
                throw ValidationException::withMessages(['rows' => '每次提交最多核验一个官网商品，其他商品保留已审核快照。']);
            }
        }
        $rows = [];
        foreach ($data['rows'] as $index => $r) {
            $p = $products->get((int) $r['product_id']);
            if (! $p || ! $p->is_active || ! $p->sku) {
                throw ValidationException::withMessages(['rows' => '第 '.($index + 1).' 行 SKU 不存在、未启用或不属于有效商品库。']);
            }
            $row = ['product_id' => (int) $p->id, 'sku' => $p->sku, 'name' => $p->name, 'brand' => $p->brand,
                'specifications' => $r['specifications'] ?? '', 'features' => $r['features'] ?? ''];
            foreach ($book->kind === 'standard' ? ['msrp', 'wholesale_price', 'distributor_price'] : ['unit_price'] as $field) {
                $row[$field] = number_format((float) $r[$field], 2, '.', '');
            }
            if ($book->kind === 'standard') {
                $old = $previous->get((int) $p->id);
                $row['catalogue_brand'] = $r['catalogue_brand'] ?? $old['catalogue_brand'] ?? self::catalogueBrand($row);
                abort_if(isset($old['catalogue_brand']) && $old['catalogue_brand'] !== $row['catalogue_brand'], 422, '已归属另一品牌，请勿跨品牌覆盖同一 SKU。');
                $mode = $r['msrp_source'] ?? $old['msrp_source'] ?? 'manual';
                $row['msrp_source'] = $mode;
                if ($mode === 'www') {
                    if (! empty($r['refresh_www']) || ($old['msrp_source'] ?? 'manual') !== 'www') {
                        $evidence = app(WwwMsrpReader::class)->read($p);
                        $row['msrp'] = $evidence['msrp'];
                        $row['www_msrp_evidence'] = $evidence;
                    } else {
                        if ($row['msrp'] !== $old['msrp']) {
                            throw ValidationException::withMessages(['rows' => "SKU {$p->sku} 的 MSRP 跟随 WWW；请先同步官网原价，或改为独立维护。"]);
                        }
                        $row['www_msrp_evidence'] = $old['www_msrp_evidence'];
                    }
                }
            }
            if ($book->kind !== 'standard' && isset($r['reference_revision_id'])) {
                $ref = $refs[(string) $p->id] ?? null;
                if (! $ref || $ref['revision_id'] !== (int) $r['reference_revision_id']) {
                    $old = $previous->get((int) $p->id);
                    if (! $old || ($old['reference_revision_id'] ?? null) !== (int) $r['reference_revision_id'] || $old['unit_price'] !== $row['unit_price']) {
                        throw ValidationException::withMessages(['rows' => "SKU {$p->sku} 的参考价版本已变更，请重新读取。"]);
                    }
                    $row['reference_revision_id'] = $old['reference_revision_id'];
                    $row['reference_price'] = $old['reference_price'];
                } else {
                    $row['reference_revision_id'] = $ref['revision_id'];
                    $row['reference_price'] = $ref['distributor_price'];
                }
            }
            if ($book->kind === 'dealer') {
                $row['moq'] = isset($r['moq']) ? (int) $r['moq'] : null;
                $source = $standardRows->get((int) $p->id);
                if ($source && $source['sku'] === $p->sku) {
                    if ($row['specifications'] === '') {
                        $row['specifications'] = $source['specifications'] ?? '';
                    }
                    if ($row['features'] === '') {
                        $row['features'] = $source['features'] ?? '';
                    }
                }
                if (! empty($terms['show_standard_prices']) && $source && $source['sku'] === $p->sku) {
                    $row['public_tiers'] = array_intersect_key($source, array_flip(['msrp', 'wholesale_price', 'distributor_price']));
                    $row['tier_revision_id'] = (int) $standardRevision->id;
                }
            }
            $rows[] = $row;
        }
        $warehouses = array_map('intval', $data['warehouse_ids'] ?? []);
        if ($book->kind === 'standard') {
            $warehouses = [];
        }
        if ($warehouses) {
            $known = array_column(app(InventoryAvailabilityReader::class)->activeWarehouses(), 'id');
            if (array_diff($warehouses, $known)) {
                throw ValidationException::withMessages(['warehouse_ids' => '部分仓库未启用，请重新选择。']);
            }
        }
        $payload = ['currency' => 'USD', 'rows' => $rows, 'warehouse_ids' => $warehouses];
        if (in_array($book->kind, ['standard', 'dealer'], true)) {
            $payload['terms'] = ['show_standard_prices' => $book->kind === 'standard' || (bool) ($terms['show_standard_prices'] ?? false)];
            foreach (['sample_moq', 'wholesale_moq', 'distributor_moq'] as $field) {
                $payload['terms'][$field] = isset($terms[$field]) ? (int) $terms[$field] : null;
            }
            foreach (['lead_time', 'payment', 'shipping', 'notes', 'msrp_description', 'wholesale_description', 'distributor_description', 'your_price_description'] as $field) {
                $payload['terms'][$field] = $terms[$field] ?? null;
            }
        }
        if ($book->kind === 'standard') {
            $payload['terms']['dropshipping_markup'] = number_format((float) ($terms['dropshipping_markup'] ?? $this->revision($book)?->payload['terms']['dropshipping_markup'] ?? self::DEFAULT_DROPSHIPPING_MARKUP), 2, '.', '');
        }
        if ($book->kind === 'partner') {
            $fees = array_intersect_key($data['fees'], array_flip(['operation_cost', 'estimated_shipping', 'tier_1', 'tier_2', 'tier_3', 'tier_4', 'promotion_price', 'promotion_enabled', 'effective_month']));
            if ((float) $fees['tier_1'] < (float) $fees['tier_2'] || (float) $fees['tier_2'] < (float) $fees['tier_3'] || (float) $fees['tier_3'] < (float) $fees['tier_4']) {
                throw ValidationException::withMessages(['fees' => '标准代发档位价格应由高到低。']);
            }
            if ($fees['promotion_enabled'] && (float) $fees['promotion_price'] > (float) $fees['tier_4']) {
                throw ValidationException::withMessages(['fees' => '优惠实收不能高于最低标准档位。']);
            }
            if ($fees['effective_month'] < now('Asia/Shanghai')->format('Y-m') && $fees !== ($this->revision($book)?->payload['fees'] ?? null)) {
                throw ValidationException::withMessages(['fees' => '不能将新收费版本追溯应用到历史月份。']);
            }
            $payload['fees'] = $fees;
        }

        return $payload;
    }

    private function validateDealerPolicy(object $book, array $input): array
    {
        $d = Validator::make($input, [
            'policy' => 'required|array', 'policy.scope' => 'required|in:all,custom',
            'policy.selected_ids' => 'present|array|max:500', 'policy.selected_ids.*' => 'integer|distinct|min:1',
            'policy.excluded_ids' => 'present|array|max:500', 'policy.excluded_ids.*' => 'integer|distinct|min:1',
            'policy.inherit_terms' => 'required|boolean',
            'policy.price_mode' => 'sometimes|in:dealer,dropshipping',
            'policy.dropshipping_markup' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?$/D'],
            'policy.dropshipping_public_tiers' => 'sometimes|in:msrp,all,none',
            'policy.public_price_columns' => 'sometimes|array|min:1|max:5',
            'policy.public_price_columns.*' => 'required|string|distinct|in:msrp,wholesale_price,distributor_price,dropshipping_price,unit_price',
            'rows' => 'present|array|max:500', 'rows.*.product_id' => 'required|integer|distinct|min:1',
            'rows.*.sku' => 'required|string|max:255',
            'rows.*.unit_price' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D'],
            'rows.*.moq' => 'nullable|integer|min:1|max:1000000',
            'rows.*.dropshipping_markup' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?$/D'],
        ])->validate();
        $policy = array_intersect_key($d['policy'], array_flip(['scope', 'selected_ids', 'excluded_ids', 'inherit_terms', 'price_mode', 'dropshipping_markup', 'dropshipping_public_tiers', 'public_price_columns']));
        $dropshipping = ($policy['price_mode'] ?? 'dealer') === 'dropshipping';
        if (! $dropshipping) {
            unset($policy['dropshipping_markup'], $policy['dropshipping_public_tiers']);
        } else {
            $policy['dropshipping_public_tiers'] ??= 'all';
        }
        if (isset($policy['public_price_columns'])) {
            abort_if($dropshipping && in_array('unit_price', $policy['public_price_columns'], true), 422, '代发专属价请选择 Dropshipping 列。');
            unset($policy['dropshipping_public_tiers']);
        } elseif ($dropshipping && ! $book->published_revision_id && ! array_key_exists('dropshipping_public_tiers', $d['policy'])) {
            $policy['public_price_columns'] = $dropshipping ? self::PRICE_COLUMNS : [...self::PRICE_COLUMNS, 'unit_price'];
            unset($policy['dropshipping_public_tiers']);
        }
        $policy['selected_ids'] = array_map('intval', $policy['selected_ids']);
        $policy['excluded_ids'] = array_map('intval', $policy['excluded_ids']);
        $active = collect($this->approvedCatalogue()['products'])->keyBy('id');
        $selected = $active->keys()->filter(fn ($id) => $policy['scope'] === 'all' ? ! in_array($id, $policy['excluded_ids'], true) : in_array($id, $policy['selected_ids'], true));
        abort_if($selected->isEmpty(), 422, '至少选择一个已发布商品。');
        // Validate business terms and warehouses with the existing validator; only persist sparse overrides.
        $sample = $active->get($selected->first());
        $validated = $this->validatePayload($book, [...$input, 'rows' => [['product_id' => $sample['id'], 'unit_price' => $sample['reference']['distributor_price']]]]);
        $rows = [];
        foreach ($d['rows'] as $row) {
            $product = $active->get((int) $row['product_id']);
            abort_unless($product && $product['sku'] === $row['sku'], 422, '特殊价格只能设置给已发布且 SKU 一致的有效商品。');
            abort_if($dropshipping && isset($row['unit_price'], $row['dropshipping_markup']), 422, '单品固定价与加价只能选择一种。');
            abort_if(! $dropshipping && isset($row['dropshipping_markup']), 422, '仅代发报价支持单品加价。');
            if (isset($row['unit_price']) || isset($row['moq']) || isset($row['dropshipping_markup'])) {
                $rows[] = ['product_id' => (int) $product['id'], 'sku' => $product['sku'], 'unit_price' => isset($row['unit_price']) ? number_format((float) $row['unit_price'], 2, '.', '') : null, 'moq' => $row['moq'] ?? null];
                if ($dropshipping && isset($row['dropshipping_markup'])) {
                    $rows[array_key_last($rows)]['dropshipping_markup'] = number_format((float) $row['dropshipping_markup'], 2, '.', '');
                }
            }
        }
        $validated['rows'] = $rows;
        $validated['policy'] = $policy;

        return $validated;
    }

    public function submit(User $actor, int $id, array $data): int
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $book = DB::table('b2b_price_books')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            abort_unless($this->canEdit($actor, $book), 403);
            abort_if($book->pending_revision_id !== null, 409, '已有待审版本，请先审核或驳回。');
            $base = $data['base_revision_id'] ?? null;
            abort_unless(($book->published_revision_id === null ? null : (int) $book->published_revision_id) === ($base === null ? null : (int) $base), 409, '价表已更新，请重新加载。');
            abort_if($book->kind === 'brand_share', 422, '品牌分享使用标准价表维护。');
            if ($book->kind === 'dealer' && isset($data['policy'])) {
                DB::table('b2b_price_books')->where('identity_key', 'standard')->lockForUpdate()->firstOrFail();
            }
            $payload = $book->kind === 'dealer' && isset($data['policy']) ? $this->validateDealerPolicy($book, $data) : $this->validatePayload($book, $data);
            abort_if(empty($payload['rows']) && ! isset($payload['policy']), 422, '至少选择一个有效商品。');
            $direct = in_array($book->kind, ['standard', 'dealer'], true);
            $rev = DB::table('b2b_price_revisions')->insertGetId(['book_id' => $id, 'base_revision_id' => $book->published_revision_id,
                'state' => $direct ? 'published' : 'pending', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'submitted_by' => $actor->id,
                ...($direct ? ['reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => 'B2B 负责人直接确认发布'] : []),
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('b2b_price_books')->where('id', $id)->update(['pending_revision_id' => $direct ? null : $rev, ...($direct ? ['published_revision_id' => $rev] : []), 'updated_at' => now()]);
            $this->record($actor, $direct ? 'published' : 'submitted', $id, ['published_revision_id' => $book->published_revision_id], ['revision_id' => $rev, 'rows' => count($payload['rows'])]);

            return $rev;
        });
    }

    public function review(User $actor, int $id, int $revisionId, bool $approve, string $note): void
    {
        DB::transaction(function () use ($actor, $id, $revisionId, $approve, $note) {
            $book = DB::table('b2b_price_books')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            abort_unless($this->available($book), 404);
            $direct = in_array($book->kind, ['standard', 'dealer'], true);
            abort_unless($direct ? $this->canEdit($actor, $book) : $actor->can('b2b.approve'), 403);
            $rev = $this->revision($book, 'pending');
            abort_unless($rev && (int) $rev->id === $revisionId, 409, '待审核版本已变化。');
            abort_if(! $direct && (int) $rev->submitted_by === (int) $actor->id, 403, '提交人与审核人必须分离。');
            abort_unless((string) $rev->base_revision_id === (string) $book->published_revision_id, 409, '基础版本已变化。');
            if ($approve) {
                // Recheck active SKU identities, not reprice an already submitted snapshot.
                $productIds = array_column($rev->payload['rows'], 'product_id');
                $products = Product::query()->businessCatalog()->whereIn('id', $productIds)->where('is_active', true)->get(['id', 'sku'])->keyBy('id');
                foreach ($rev->payload['rows'] as $row) {
                    abort_unless($products->get($row['product_id'])?->sku === $row['sku'], 409, '商品身份已变化，请驳回后重新提交。');
                }
            }
            DB::table('b2b_price_revisions')->where('id', $revisionId)->update(['state' => $approve ? 'published' : 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note, 'updated_at' => now()]);
            DB::table('b2b_price_books')->where('id', $id)->update(['pending_revision_id' => null, ...($approve ? ['published_revision_id' => $revisionId] : []), 'updated_at' => now()]);
            $this->record($actor, $approve ? 'published' : 'rejected', $id, ['published_revision_id' => $book->published_revision_id], ['revision_id' => $revisionId, 'note' => $note]);
        });
    }

    private function shareActive(object $book): bool
    {
        return ! empty($book->share_digest) && ($book->share_expires_at === null || now()->lt($book->share_expires_at));
    }

    private function shareExpiry(array $settings): ?Carbon
    {
        $data = Validator::make($settings, [
            'period' => ['required', 'in:forever,7,30,90,365,custom'],
            'expires_on' => ['nullable', 'required_if:period,custom', 'prohibited_unless:period,custom', 'date_format:Y-m-d'],
        ])->validate();
        if ($data['period'] === 'forever') {
            return null;
        }
        if ($data['period'] !== 'custom') {
            return now()->addDays((int) $data['period']);
        }
        // The chosen date is inclusive in the ERP business timezone; store the exclusive boundary in UTC.
        // MySQL TIMESTAMP has a 2038 limit. Permanent links use NULL, never a sentinel date.
        $date = Carbon::createFromFormat('!Y-m-d', $data['expires_on'], 'Asia/Shanghai')->addDay()->utc();
        if ($date->lte(now()) || $data['expires_on'] > '2037-12-31') {
            throw ValidationException::withMessages(['expires_on' => '截止日期不能早于今天（北京时间），最晚为2037-12-31；更长期请选永久有效。']);
        }

        return $date;
    }

    public function share(User $actor, int $id, bool $revoke, array $settings = ['period' => 'forever']): ?string
    {
        return DB::transaction(function () use ($actor, $id, $revoke, $settings) {
            $book = DB::table('b2b_price_books')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            abort_unless($this->canEdit($actor, $book) || ($actor->can('b2b.approve') && $this->canView($actor, $book)), 403);
            abort_unless(in_array($book->kind, ['standard', 'brand_share', 'dealer', 'partner'], true), 422);
            abort_unless($revoke || $this->revision($book), 422, '请先审核并发布价表。');
            abort_if(! $revoke && $book->kind === 'standard' && ! $book->share_digest, 422, 'Please generate a brand-specific catalogue link.');
            if (! $revoke && ! empty($settings['reuse']) && $book->share_digest) {
                return $this->existingShare($actor, $id);
            }
            $expiry = $revoke ? null : $this->shareExpiry($settings);
            $token = $revoke ? null : bin2hex(random_bytes(32));
            DB::table('b2b_price_books')->where('id', $id)->update(['share_digest' => $token ? hash('sha256', $token) : null, 'share_ciphertext' => $token ? Crypt::encryptString($token) : null, 'share_expires_at' => $expiry, 'updated_at' => now()]);
            $this->record($actor, $revoke ? 'share_revoked' : 'share_issued', $id, ['share_expires_at' => $book->share_expires_at], ['share_expires_at' => $expiry?->toDateTimeString(), 'permanent' => ! $revoke && $expiry === null]);

            return $token;
        });
    }

    public function updateShareExpiry(User $actor, int $id, array $settings): array
    {
        return DB::transaction(function () use ($actor, $id, $settings) {
            $book = DB::table('b2b_price_books')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            abort_unless($this->canEdit($actor, $book) || ($actor->can('b2b.approve') && $this->canView($actor, $book)), 403);
            abort_unless(in_array($book->kind, ['standard', 'brand_share', 'dealer', 'partner'], true), 422);
            abort_unless($book->share_digest && $this->revision($book), 409, '链接尚未生成或已撤销，请重新生成。');
            $expiry = $this->shareExpiry($settings);
            DB::table('b2b_price_books')->where('id', $id)->update(['share_expires_at' => $expiry, 'updated_at' => now()]);
            $this->record($actor, 'share_expiry_changed', $id, ['share_expires_at' => $book->share_expires_at], ['share_expires_at' => $expiry?->toDateTimeString(), 'permanent' => $expiry === null]);

            return $this->summary($this->book($id));
        });
    }

    // Read the existing capability without rotating or extending its expiry.
    public function existingShare(User $actor, int $id): string
    {
        $book = $this->book($id);
        abort_unless($this->canEdit($actor, $book) || ($actor->can('b2b.approve') && $this->canView($actor, $book)), 403);
        abort_unless(in_array($book->kind, ['standard', 'brand_share', 'dealer', 'partner'], true), 422);
        abort_unless($this->shareActive($book) && $this->revision($book), 409, '共享链接尚未启用或已经过期。');
        abort_unless($book->share_ciphertext, 409, '历史链接仅保存摘要，无法取回原文。原链接仍有效；如需重新获取，请明确确认重新生成。');
        try {
            $token = Crypt::decryptString($book->share_ciphertext);
        } catch (DecryptException) {
            abort(409, '无法恢复共享链接，请联系管理员。原链接未被修改。');
        }
        abort_unless(preg_match('/^[0-9a-f]{64}$/D', $token) && hash_equals($book->share_digest, hash('sha256', $token)), 409, '共享凭证不一致，请联系管理员。');

        return $token;
    }

    public function sharePath(int $id, string $token): string
    {
        $book = $this->book($id);

        return $book->share_slug ? '/b2b/share/'.$book->share_slug : '/b2b/share/'.substr(hash('sha256', $token), 0, 24).'#'.$token;
    }

    public function configureShortShare(User $actor, int $id, array $input): array
    {
        $data = Validator::make($input, [
            'slug' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{0,47}$/D'],
            'password_action' => 'required|in:keep,set,remove',
            'password' => 'nullable|required_if:password_action,set|prohibited_unless:password_action,set|string|min:6|max:72',
        ])->validate();
        abort_if(in_array($data['slug'], ['global', 'm', 'admin', 'login', 'shared'], true) || preg_match('/^[0-9a-f]{24}$/D', $data['slug']), 422, 'Reserved alias.');
        if (isset($data['password'])) {
            abort_if(strlen($data['password']) > 72, 422, 'Password exceeds 72 bytes.');
        }
        try {
            return DB::transaction(function () use ($actor, $id, $data) {
                $book = DB::table('b2b_price_books')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
                abort_unless($book->kind === 'dealer' && $this->canEdit($actor, $book), 403);
                abort_if(DB::table('b2b_price_books')->where('share_slug', $data['slug'])->where('id', '!=', $id)->exists(), 422, 'Alias already in use.');
                $hash = match ($data['password_action']) {
                    'set' => Hash::make($data['password']),
                    'remove' => null,
                    default => $book->share_password_hash,
                };
                DB::table('b2b_price_books')->where('id', $id)->update(['share_slug' => $data['slug'], 'share_password_hash' => $hash, 'updated_at' => now()]);
                $this->record($actor, 'short_share_configured', $id, ['slug' => $book->share_slug, 'password_required' => ! empty($book->share_password_hash)], ['slug' => $data['slug'], 'password_required' => ! empty($hash)]);

                return $this->summary($this->book($id));
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'Alias already in use.']);
        }
    }

    public function publicShareBook(?string $slug, ?string $token, ?string $shareId): object
    {
        $q = DB::table('b2b_price_books');
        if ($slug !== null) {
            abort_unless(preg_match('/^[a-z][a-z0-9-]{0,47}$/D', $slug), 404);
            $q->where('share_slug', $slug);
        } else {
            abort_unless(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token), 404);
            $digest = hash('sha256', $token);
            abort_unless($shareId === null || hash_equals(substr($digest, 0, 24), $shareId), 404);
            $q->where('share_digest', $digest);
        }
        $book = $q->first();
        abort_unless($book && $this->shareActive($book) && $this->available($book) && $this->revision($book), 404);

        return $book;
    }

    public function publicShareToken(object $book, ?string $legacyToken): string
    {
        if ($legacyToken !== null) {
            abort_unless(hash_equals($book->share_digest, hash('sha256', $legacyToken)), 404);

            return $legacyToken;
        }
        abort_unless($book->share_ciphertext, 404);
        try {
            $token = Crypt::decryptString($book->share_ciphertext);
        } catch (DecryptException) {
            abort(404);
        }
        abort_unless(preg_match('/^[0-9a-f]{64}$/D', $token) && hash_equals($book->share_digest, hash('sha256', $token)), 404);

        return $token;
    }

    private function sharedRevision(string $token, ?string $shareId = null): array
    {
        abort_unless(preg_match('/^[0-9a-f]{64}$/D', $token), 404);
        $digest = hash('sha256', $token);
        abort_unless($shareId === null || hash_equals(substr($digest, 0, 24), $shareId), 404);
        $book = DB::table('b2b_price_books')->where('share_digest', $digest)->where(fn ($q) => $q->whereNull('share_expires_at')->orWhere('share_expires_at', '>', now()))->first();
        abort_unless($book && in_array($book->kind, ['standard', 'brand_share', 'dealer', 'partner'], true) && $this->available($book), 404);
        $revision = $this->revision($book);
        abort_unless($revision, 404);

        return [$book, $revision];
    }

    // Never expose storage paths or authenticated ERP image URLs.
    private function localImage(ProductMedia $media): bool
    {
        $path = (string) $media->storage_path;

        return in_array($media->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
            && str_starts_with($path, 'products/'.$media->product_id.'/')
            && ! str_contains($path, '..') && ! str_contains($path, chr(92))
            && Storage::disk('local')->exists($path)
            && Storage::disk('local')->size($path) <= 8 * 1024 * 1024;
    }

    private function publicImage(ProductMedia $media): ?string
    {
        $url = trim((string) $media->source_url);
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ! in_array(strtolower($parts['host'] ?? ''), ['beyourlover.com', 'www.beyourlover.com'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query'])
            || ! preg_match('~^/wp-content/uploads/[^?#]+\.(?:png|jpe?g|webp|gif)$~iD', $parts['path'] ?? '')) {
            return null;
        }

        return $url;
    }

    /**
     * Original workbook thumbnails are a private image fallback, not an additional price source.
     * Only exact identity/brand matches of rows already included in the authorized publication
     * are eligible. Never expose the archive, source workbook path or other source rows.
     */
    private function sourceImagePaths(iterable $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $brand = self::catalogueBrand($row);
            if ($brand !== null) {
                $wanted[$brand][(int) $row['product_id']] = $row['sku'];
            }
        }
        if (! $wanted) {
            return [];
        }
        $paths = [];
        $disk = Storage::disk('local');
        $sources = DB::table('b2b_source_workbooks')->whereIn('brand', array_keys($wanted))
            ->orderByDesc('id')->get(['id', 'brand', 'storage_path', 'preview']);
        $skus = collect($wanted)->flatMap(fn ($items) => array_values($items))->unique();
        $liveExact = Product::query()->businessCatalog()->where('is_active', true)->whereIn('sku', $skus)->get(['id', 'sku'])->groupBy('sku');
        $mappings = DB::table('b2b_source_mappings')->whereIn('source_version_id', $sources->pluck('id'))->get()->groupBy('source_version_id');
        foreach ($sources as $source) {
            if (! preg_match('~^b2b-source-workbooks/[0-9a-f-]{36}\.xlsx?$~D', $source->storage_path)) {
                continue;
            }
            $sourceRows = json_decode($source->preview, true, flags: JSON_THROW_ON_ERROR)['rows'];
            $counts = collect($sourceRows)->countBy('sku');
            $sourceMappings = $mappings->get($source->id, collect())->keyBy('row_index');
            foreach ($sourceRows as $index => $row) {
                $id = (int) ($row['product_id'] ?? 0);
                if (! $id && $counts->get($row['sku']) === 1) {
                    $matches = $liveExact->get($row['sku'], collect());
                    $mapping = $sourceMappings->get($index);
                    if ($matches->count() === 1 && (! $mapping || ($mapping->state === 'approved' && (int) $mapping->product_id === (int) $matches->first()->id && $mapping->product_sku === $row['sku']))) {
                        $id = (int) $matches->first()->id;
                    }
                }
                if (isset($paths[$id]) || ! isset($wanted[$source->brand][$id])
                    || $row['sku'] !== $wanted[$source->brand][$id]) {
                    continue;
                }
                foreach ($row['images'] ?? [] as $image) {
                    if (! preg_match('/^[0-9]{1,8}$/D', (string) ($image['id'] ?? ''))) {
                        continue;
                    }
                    $path = $source->storage_path.'.images/'.$image['id'].'.jpg';
                    if ($disk->exists($path) && $disk->size($path) <= 8 * 1024 * 1024
                        && (@getimagesize($disk->path($path))['mime'] ?? null) === 'image/jpeg') {
                        $paths[$id] = $path;
                        break;
                    }
                }
            }
        }

        return $paths;
    }

    public function sharedImage(string $token, string $sku, ?string $shareId = null): object
    {
        [$book, $revision] = $this->sharedRevision($token, $shareId);
        $row = collect($this->effectivePayload($book, $revision)['rows'])->first(fn ($r) => $r['sku'] === $sku);
        abort_unless($row, 404);
        abort_unless(Product::query()->businessCatalog()->whereKey($row['product_id'])->where('sku', $sku)->where('is_active', true)->exists(), 404);
        $media = ProductMedia::query()->where('product_id', $row['product_id'])->orderByDesc('is_primary')->orderBy('position')->get()->first(fn ($m) => $this->localImage($m));
        if ($media) {
            return $media;
        }
        $path = $book->kind === 'partner' ? null : ($this->sourceImagePaths([$row])[$row['product_id']] ?? null);
        abort_unless($path, 404);

        return (object) ['storage_path' => $path, 'mime_type' => 'image/jpeg'];
    }

    /** Only expose a published, exact SKU permalink on the configured production store. */
    private function publicProductLinks(iterable $rows): array
    {
        $wanted = collect($rows)->keyBy('product_id');
        $connection = (string) config('services.woocommerce.connection_key', 'beyourlover.com');
        $base = parse_url((string) config('services.woocommerce.url'));
        if (($base['scheme'] ?? '') !== 'https'
            || ! in_array(strtolower($base['host'] ?? ''), ['beyourlover.com', 'www.beyourlover.com'], true)) {
            return [];
        }

        $snapshots = DB::table('product_provider_snapshots')
            ->whereIn('product_id', $wanted->keys())
            ->where('provider', 'woocommerce')->where('connection_key', $connection)
            ->where('provider_status', 'publish')->whereNotNull('permalink')->get()->groupBy('product_id');
        $references = DB::table('product_external_references')
            ->whereIn('product_id', $wanted->keys())
            ->where('provider', 'woocommerce')->where('connection_key', $connection)
            ->get()->groupBy('product_id');

        $links = [];
        foreach ($snapshots as $id => $items) {
            $refs = $references->get($id, collect());
            if ($items->count() !== 1 || $refs->count() !== 1 || $refs->first()->reference_type !== 'product') {
                continue;
            }
            $snapshot = $items->first();
            if ((string) $snapshot->remote_product_id !== (string) $refs->first()->reference
                || ($snapshot->provider_sku !== null && $snapshot->provider_sku !== $wanted[$id]['sku'])) {
                continue;
            }
            $url = $snapshot->permalink;
            $parts = parse_url($url);
            if (! filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[[:cntrl:][:space:]]/', $url) || str_contains($url, chr(92))
                || ($parts['scheme'] ?? '') !== 'https'
                || ! in_array(strtolower($parts['host'] ?? ''), ['beyourlover.com', 'www.beyourlover.com'], true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
                || isset($parts['query']) || isset($parts['fragment'])
                || in_array($parts['path'] ?? '', ['', '/'], true)) {
                continue;
            }
            $links[$id] = $url;
        }

        return $links;
    }

    public function shared(string $token, ?string $shareId = null): array
    {
        [$book, $revision] = $this->sharedRevision($token, $shareId);
        $payload = $this->effectivePayload($book, $revision);
        $rows = collect($payload['rows']);
        // Published price snapshot; live inventory only for explicitly approved warehouses.
        $live = Product::query()->businessCatalog()->whereIn('id', $rows->pluck('product_id'))->where('is_active', true)->pluck('sku', 'id');
        $rows = $rows->filter(fn ($r) => $live->get($r['product_id']) === $r['sku'])->values();
        $warehouses = [];
        $stock = [];
        if (! in_array($book->kind, ['standard', 'brand_share'], true) && ! empty($payload['warehouse_ids'])) {
            $reader = app(InventoryAvailabilityReader::class);
            $warehouses = collect($reader->activeWarehouses())->whereIn('id', $payload['warehouse_ids'])->map(fn ($w) => ['id' => (int) $w['id'], 'name' => $w['name']])->values()->all();
            $stock = $reader->forProductIds($rows->pluck('product_id')->all());
        }
        $images = ProductMedia::query()->whereIn('product_id', $rows->pluck('product_id'))->orderByDesc('is_primary')->orderBy('position')->get()->groupBy('product_id');
        $terms = in_array($book->kind, ['standard', 'brand_share', 'dealer'], true) ? ($payload['terms'] ?? []) : [];
        if (in_array($book->kind, ['standard', 'brand_share'], true)) {
            $terms['show_standard_prices'] = true;
            unset($terms['your_price_description']);
        }
        unset($terms['dropshipping_markup']);
        $dropshipping = $book->kind === 'dealer' && ($payload['policy']['price_mode'] ?? 'dealer') === 'dropshipping';
        $visible = self::visiblePriceColumns($book, $payload);
        $showUnit = in_array($dropshipping ? 'dropshipping_price' : 'unit_price', $visible, true);
        $standardColumns = array_diff($visible, $dropshipping ? ['unit_price', 'dropshipping_price'] : ['unit_price']);
        if ($dropshipping) {
            $terms['show_standard_prices'] = count($standardColumns) > 0;
            $terms['dropshipping_shipping_note'] = 'Shipping costs are charged separately based on the destination and fulfillment warehouse.';
        }
        if ($book->kind === 'dealer') {
            $terms['show_standard_prices'] = count($standardColumns) > 0;
        }
        if (in_array($book->kind, ['standard', 'brand_share'], true)) {
            $terms['dropshipping_shipping_note'] = 'Dropshipping MOQ: 1 unit. Shipping costs are charged separately.';
        }
        $sourceImages = $book->kind === 'partner' ? [] : $this->sourceImagePaths($rows->filter(fn ($row) => ! $images->get($row['product_id'], collect())->contains(fn ($m) => $this->localImage($m))));
        $productLinks = $book->kind === 'partner' ? [] : $this->publicProductLinks($rows);
        $publicRows = $rows->map(function ($r) use ($warehouses, $stock, $images, $book, $sourceImages, $productLinks, $showUnit, $standardColumns) {
            $result = array_intersect_key($r, array_flip(['sku', 'name', 'brand', 'unit_price', 'specifications', 'features']));
            $catalogueBrand = self::catalogueBrand($r);
            if ($catalogueBrand && $book->kind !== 'partner') {
                $result['brand'] = $catalogueBrand === 'BYL' ? 'BeYourLover' : 'MOMONII';
            }
            $media = $images->get($r['product_id'], collect());
            $result['has_image'] = $media->contains(fn ($m) => $this->localImage($m)) || isset($sourceImages[$r['product_id']]);
            $result['image_url'] = $media->map(fn ($m) => $this->publicImage($m))->filter()->first();
            if (isset($productLinks[$r['product_id']])) {
                $result['product_url'] = $productLinks[$r['product_id']];
            }
            if (in_array($book->kind, ['standard', 'brand_share'], true)) {
                unset($result['unit_price']);
                if ($book->kind === 'brand_share') {
                    $result['brand'] = $this->title($book);
                }
                $result['tiers'] = array_intersect_key($r, array_flip(['msrp', 'wholesale_price', 'distributor_price', 'dropshipping_price']));
            }
            if ($book->kind === 'dealer') {
                $result['moq'] = $r['moq'] ?? null;
                if (! $showUnit) {
                    unset($result['unit_price']);
                }
                if ($standardColumns) {
                    $result['tiers'] = array_intersect_key($r['public_tiers'] ?? [], array_flip($standardColumns));
                }
            }
            $perWarehouse = collect($stock[$r['product_id']] ?? [])->keyBy('warehouse_id');
            $result['stock'] = collect($warehouses)->mapWithKeys(fn ($w) => [(string) $w['id'] => $perWarehouse->get($w['id'])['quantity_available'] ?? null])->all();

            return $result;
        })->all();
        $fees = $book->kind === 'partner' ? ($payload['fees'] ?? null) : null;
        if ($fees) {
            unset($fees['operation_cost']);
        }

        return ['title' => $book->kind === 'standard' ? 'B2B Product Catalogue' : $this->title($book), 'currency' => $payload['currency'], 'version' => (int) $revision->id,
            'published_at' => $revision->reviewed_at, 'terms' => $terms, 'kind' => $book->kind === 'brand_share' ? 'standard' : $book->kind, 'price_mode' => $dropshipping ? 'dropshipping' : 'dealer', 'show_unit_price' => $showUnit, 'rows' => $publicRows, 'warehouses' => $warehouses, 'fees' => $fees];
    }

    public function record(User $actor, string $event, int $bookId, ?array $before, ?array $after): void
    {
        $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'b2b.pricing.'.$event, 'b2b_price_book', $bookId, $before, $after);
    }
}
