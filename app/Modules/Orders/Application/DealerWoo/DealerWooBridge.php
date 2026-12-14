<?php

namespace App\Modules\Orders\Application\DealerWoo;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Application\DealerWorkspaceRegistry;
use App\Modules\Kol\Application\RecipientCustomsPolicy;
use App\Modules\Orders\Application\ChunyiWorkspaceAccess;
use App\Modules\Orders\Application\ChunyiWorkspaceIntake;
use App\Modules\Orders\Application\ChunyiWorkspaceQuote;
use App\Modules\Orders\Application\Inbound\WooCommerceOrderNormalizer;
use App\Modules\Orders\Application\OrderWorkflowStatusService;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DealerWooBridge
{
    public const PROVIDER = 'dealer_woocommerce';

    public function __construct(private readonly DealerWooHttp $http, private readonly WooCommerceOrderNormalizer $normalizer, private readonly ChunyiWorkspaceIntake $intake, private readonly AuditRecorder $audit, private readonly ChunyiWorkspaceQuote $quotes, private readonly OrderWorkflowStatusService $workflow) {}

    private function workspace(): array
    {
        return DealerWorkspaceRegistry::get(DealerWorkspaceRegistry::requestKey());
    }

    private function connection(bool $lock = false): ?object
    {
        $w = $this->workspace();
        abort_unless(DB::table('companies')->where('id', $w['company_id'])->where('name', $w['name'])->whereNull('archived_at')->exists(), 403);

        return DB::table('dealer_woo_connections')->where('company_id', $w['company_id'])->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public function descriptor(): array
    {
        $c = $this->connection();

        return ['configured' => $c !== null, 'enabled' => (bool) ($c->enabled ?? false), 'url' => $c ? 'https://'.$c->host : null];
    }

    public static function canConfigure($actor): bool
    {
        return $actor && $actor->is_active && (ChunyiWorkspaceAccess::external($actor) || $actor->can('system.permissions.manage'));
    }

    private function validatedHost(string $url): string
    {
        $host = DealerWooHttp::host($url);
        $identity = preg_replace('/^www\./', '', $host);
        $primary = preg_replace('/^www\./', '', strtolower((string) parse_url((string) config('services.woocommerce.url'), PHP_URL_HOST)));
        foreach (array_filter([$primary, 'beyourlover.com']) as $reserved) {
            if ($host === $reserved || str_ends_with($host, '.'.$reserved)) {
                throw ValidationException::withMessages(['url' => '禁止将 BYL 主站或内部站点绑定为经销商网站。']);
            }
        }
        $c = $this->connection();
        if ($c && $c->host !== $host) {
            throw ValidationException::withMessages(['url' => '已绑定的网站不可直接更换；请联系管理员审核来源身份迁移。']);
        }
        if (DB::table('dealer_woo_connections')->where('host_identity', $identity)->where('company_id', '!=', $this->workspace()['company_id'])->exists()) {
            throw ValidationException::withMessages(['url' => '该网站已绑定，禁止跨经销商共用。']);
        }

        return $host;
    }

    public function testConnection(array $data, $actor): array
    {
        ChunyiWorkspaceAccess::authorize($actor);
        abort_unless(self::canConfigure($actor), 403);
        $host = $this->validatedHost($data['url']);
        $c = $this->connection();
        if ($c && $c->host !== $host) {
            throw ValidationException::withMessages(['url' => '已绑定的网站不可直接更换。']);
        }
        if (isset($data['consumer_key'], $data['consumer_secret'])) {
            $candidate = (object) [
                'host' => $host,
                'consumer_key_encrypted' => Crypt::encryptString($data['consumer_key']),
                'consumer_secret_encrypted' => Crypt::encryptString($data['consumer_secret']),
            ];
        } elseif ($c) {
            $candidate = $c;
        } else {
            throw ValidationException::withMessages(['connection' => '首次测试必须提供完整 API 密钥。']);
        }
        // Test even when disabled; do not persist configuration or return remote order data.
        $rows = $this->http->fetch($candidate, ['per_page' => 1, 'page' => 1, '_fields' => 'id']);
        if (count($rows) > 1 || ($rows && (! is_array($rows[0]) || ! filter_var($rows[0]['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])))) {
            throw ValidationException::withMessages(['connection' => '站点返回的 WooCommerce 订单格式不正确。']);
        }

        return ['ok' => true, 'message' => '连接成功，WooCommerce 订单读取权限可用。测试未保存设置、未导入订单。'];
    }

    public function configure(array $data, $actor): array
    {
        ChunyiWorkspaceAccess::authorize($actor);
        abort_unless(self::canConfigure($actor), 403);
        $host = $this->validatedHost($data['url']);
        $identity = preg_replace('/^www\./', '', $host);
        $w = $this->workspace();

        return DB::transaction(function () use ($data, $actor, $host, $w, $identity) {
            $c = $this->connection(true);
            if ($c && $c->host !== $host) {
                throw ValidationException::withMessages(['url' => '已绑定的网站不可直接更换；请先完成来源身份迁移。']);
            }
            if (DB::table('dealer_woo_connections')->where('host_identity', $identity)->where('company_id', '!=', $w['company_id'])->exists()) {
                throw ValidationException::withMessages(['url' => '该网站已绑定，禁止跨经销商共用。']);
            }
            $before = $this->descriptor();
            $values = ['host' => $host, 'host_identity' => $identity, 'enabled' => (bool) $data['enabled'], 'updated_at' => now()];
            if (isset($data['consumer_key'],$data['consumer_secret'])) {
                $values['consumer_key_encrypted'] = Crypt::encryptString($data['consumer_key']);
                $values['consumer_secret_encrypted'] = Crypt::encryptString($data['consumer_secret']);
            } elseif (! $c) {
                throw ValidationException::withMessages(['connection' => '首次配置必须提供完整 API 密钥。']);
            }
            if ($c) {
                DB::table('dealer_woo_connections')->where('id', $c->id)->update($values);
            } else {
                DB::table('dealer_woo_connections')->insert(['company_id' => $w['company_id'], 'created_at' => now(), ...$values]);
            }
            $after = $this->descriptor();
            $this->audit->record(AuditActor::user($actor, AuditSource::InternalSystem), 'dealer.woo.connection.updated', 'dealer_woo_connection', $w['company_id'], before: $before, after: $after);

            return $after;
        });
    }

    private function enabledConnection(): object
    {
        $c = $this->connection();
        if (! $c || ! $c->enabled) {
            throw ValidationException::withMessages(['connection' => '该经销商尚未启用 WooCommerce 连接。']);
        }

        return $c;
    }

    private function key(object $c): string
    {
        return 'dealer:'.$c->company_id.':'.$c->id;
    }

    private function source(array $o): string
    {
        return 'WC-'.$this->workspace()['prefix'].'-'.str_pad((string) $o['id'], 5, '0', STR_PAD_LEFT);
    }

    private function eligible(array $o): bool
    {
        return filter_var($o['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            && ($o['status'] ?? null) === 'processing' && ! empty($o['date_paid_gmt'] ?? $o['date_paid'] ?? null)
            && isset($o['line_items']) && is_array($o['line_items']) && count($o['line_items']) > 0 && count($o['line_items']) <= 2000
            && isset($o['refunds']) && is_array($o['refunds']) && $o['refunds'] === [];
    }

    private function reference(object $c, int $id): ?object
    {
        return DB::table('order_external_references')->where('provider', self::PROVIDER)->where('connection_key', $this->key($c))->where('reference', (string) $id)->first();
    }

    private function reviewQuery(object $c)
    {
        return DB::table('dealer_woo_review_orders')->where('connection_id', $c->id);
    }

    private function quoteLookup(array $quote)
    {
        return collect($quote['rows'])->groupBy(fn ($r) => mb_strtolower(trim($r['sku'])));
    }

    /** Only matched, unique, currently published SKU lines; never persist unrelated merchandise. */
    private function snapshot(array $o, array $quote): ?array
    {
        if (! $this->eligible($o) || ! $quote['revision']) {
            return null;
        }
        $lookup = $this->quoteLookup($quote);
        $lines = [];
        $selected = [];
        $seen = [];
        foreach ($o['line_items'] as $line) {
            if (! is_array($line) || ! is_string($line['sku'] ?? null)) {
                continue;
            }
            $match = $lookup->get(mb_strtolower(trim($line['sku'])));
            if (! $match || $match->count() !== 1) {
                continue;
            }
            $id = filter_var($line['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $qty = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! $id || ! $qty || isset($seen[$id]) || str_contains($line['sku'], '&')) {
                return null;
            }
            $seen[$id] = true;
            $p = $match->first();
            $lines[] = ['id' => $id, 'sku' => $p['sku'], 'quantity' => $qty, 'unit_price' => (string) $p['unit_price']];
            $selected[] = array_replace($line, ['sku' => $p['sku'], 'quantity' => $qty]);
        }
        if (! $lines) {
            return null;
        }
        usort($lines, fn ($a, $b) => $a['id'] <=> $b['id']);
        $number = mb_substr(trim((string) ($o['number'] ?? $o['id'])), 0, 128);
        $date = substr((string) ($o['date_created_gmt'] ?? $o['date_created'] ?? ''), 0, 10);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || $number === '') {
            return null;
        }
        $mixed = count($lines) !== count($o['line_items']);
        $hash = hash('sha256', json_encode([$number, $date, $o['date_modified_gmt'] ?? $o['date_modified'] ?? null, $quote['revision'], $lines, $mixed], JSON_THROW_ON_ERROR));

        return ['number' => $number, 'date' => $date, 'lines' => $lines, 'selected' => $selected, 'mixed' => $mixed, 'hash' => $hash];
    }

    private function assertSameConnection(object $c): object
    {
        $current = $this->connection(true);
        if (! $current || ! $current->enabled || $current->id !== $c->id || $current->updated_at !== $c->updated_at || $current->consumer_key_encrypted !== $c->consumer_key_encrypted || $current->consumer_secret_encrypted !== $c->consumer_secret_encrypted) {
            throw ValidationException::withMessages(['connection' => '连接已变化，请重新同步。']);
        }

        return $current;
    }

    public function listing(int $page, string $status = 'all'): array
    {
        $c = $this->connection();
        if (! $c) {
            return ['orders' => [], 'page' => 1, 'last_page' => 1, 'counts' => ['pending' => 0, 'approved' => 0, 'rejected' => 0]];
        }
        $query = $this->reviewQuery($c);
        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        foreach ((clone $query)->selectRaw('status,count(*) as n')->groupBy('status')->get() as $row) {
            $counts[$row->status] = (int) $row->n;
        }
        $list = $query->when($status !== 'all', fn ($q) => $q->where('status', $status))->orderByDesc('id')->paginate(30, ['*'], 'page', $page);

        return ['orders' => collect($list->items())->map(fn ($r) => ['id' => (int) $r->remote_order_id, 'number' => $r->remote_number, 'date' => $r->order_date, 'lines' => json_decode($r->cooperation_lines, true, 512, JSON_THROW_ON_ERROR), 'mixed' => (bool) $r->mixed, 'status' => $r->status, 'order_id' => $r->order_id ? (int) $r->order_id : null])->all(), 'page' => $list->currentPage(), 'last_page' => $list->lastPage(), 'counts' => $counts];
    }

    public function synchronize(int $page, $actor): array
    {
        ChunyiWorkspaceAccess::authorize($actor);
        $c = $this->enabledConnection();
        $q = $this->quotes->current();
        if (! $q['revision'] || ! $q['rows']) {
            throw ValidationException::withMessages(['quote' => '没有有效合作报价，无法同步。']);
        }
        // WooCommerce native API cannot filter an arbitrary list of SKU values.
        // Fetch one bounded page of minimal fields, filter before any persistence.
        $remote = $this->http->fetch($c, ['status' => 'processing', 'per_page' => 30, 'page' => $page, 'orderby' => 'date', 'order' => 'desc', '_fields' => 'id,number,status,date_paid_gmt,date_paid,date_created_gmt,date_created,date_modified_gmt,date_modified,refunds,line_items.id,line_items.sku,line_items.quantity']);

        return DB::transaction(function () use ($c, $remote, $page) {
            $this->assertSameConnection($c);
            $quote = $this->quotes->current(true);
            $matched = 0;
            $added = 0;
            foreach ($remote as $o) {
                if (! is_array($o)) {
                    continue;
                }
                $s = $this->snapshot($o, $quote);
                if (! $s) {
                    continue;
                }
                $id = (int) $o['id'];
                $matched++;
                $existing = $this->reviewQuery($c)->where('remote_order_id', $id)->lockForUpdate()->first();
                if ($existing && $existing->status === 'approved') {
                    continue;
                }
                $ref = $this->reference($c, $id);
                $data = ['remote_number' => $s['number'], 'order_date' => $s['date'], 'cooperation_lines' => json_encode($s['lines'], JSON_THROW_ON_ERROR), 'mixed' => $s['mixed'], 'snapshot_hash' => $s['hash'], 'updated_at' => now()];
                if ($ref) {
                    $data['status'] = 'approved';
                    $data['order_id'] = $ref->order_id;
                }
                if ($existing) {
                    $this->reviewQuery($c)->where('id', $existing->id)->update($data);
                } else {
                    DB::table('dealer_woo_review_orders')->insert(['connection_id' => $c->id, 'remote_order_id' => $id, 'created_at' => now(), ...$data]);
                    $added++;
                }
            }

            return ['matched' => $matched, 'added' => $added, 'source_page' => $page, 'has_more' => count($remote) === 30];
        }, 3);
    }

    public function decision(int $id, string $decision, $actor): array
    {
        ChunyiWorkspaceAccess::authorize($actor);
        abort_unless(ChunyiWorkspaceAccess::external($actor), 403, '仅经销商本人可以审核发货。');
        $c = $this->connection();
        abort_unless($c, 404);
        $staged = $this->reviewQuery($c)->where('remote_order_id', $id)->first();
        abort_unless($staged, 404);
        if ($staged->status === 'approved') {
            if ($decision === 'approve') {
                return ['status' => 'approved', 'order_id' => (int) $staged->order_id];
            }
            abort(409, '已通过审核，请联系 ERP 处理后续发货变更。');
        }
        if ($decision === 'reject') {
            return DB::transaction(function () use ($c, $id, $actor) {
                $row = $this->reviewQuery($c)->where('remote_order_id', $id)->lockForUpdate()->first();
                abort_unless($row, 404);
                abort_if($row->status === 'approved', 409, '已通过审核，不能拒绝发货。');
                if ($row->status !== 'rejected') {
                    $this->reviewQuery($c)->where('id', $row->id)->update(['status' => 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'updated_at' => now()]);
                    $this->audit->record(AuditActor::user($actor, AuditSource::InternalSystem), 'dealer.woo.review.rejected', 'dealer_woo_review_order', $row->id, before: ['status' => $row->status], after: ['status' => 'rejected']);
                }

                return ['status' => 'rejected', 'order_id' => null];
            }, 3);
        }
        $c = $this->enabledConnection();
        $remote = $this->http->fetch($c, ['include' => (string) $id, 'status' => 'processing', 'per_page' => 1]);
        if (count($remote) !== 1 || ! is_array($remote[0]) || (int) ($remote[0]['id'] ?? 0) !== $id) {
            throw ValidationException::withMessages(['orders' => '网站订单已变化、取消或无法读取；请重新同步。']);
        }
        $o = $remote[0];

        return DB::transaction(function () use ($c, $id, $actor, $o, $staged) {
            $this->assertSameConnection($c);
            $row = $this->reviewQuery($c)->where('remote_order_id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->status === 'approved') {
                return ['status' => 'approved', 'order_id' => (int) $row->order_id];
            }
            if ($row->status !== $staged->status || $row->snapshot_hash !== $staged->snapshot_hash) {
                abort(409, '审核状态已变化，请刷新后重试。');
            }
            $quote = $this->quotes->current(true);
            $s = $this->snapshot($o, $quote);
            if (! $s || ! hash_equals($row->snapshot_hash, $s['hash'])) {
                throw ValidationException::withMessages(['orders' => '网站订单或合作报价已变化，请重新同步后审核。']);
            }
            if ($this->reference($c, $id)) {
                abort(409, '来源订单已创建，请重新同步核对。');
            }
            $shipping = $o['shipping'] ?? [];
            if (empty($shipping['address_1']) || empty($shipping['country']) || empty($shipping['city'])) {
                throw ValidationException::withMessages(['orders' => '订单缺少有效收货地址。']);
            }
            if (RecipientCustomsPolicy::showsRecipientId((string) $shipping['country'])) {
                throw ValidationException::withMessages(['orders' => '该国家需要独立清关资料核对，暂不支持 WooCommerce 导入。']);
            }
            $o['line_items'] = $s['selected'];
            try {
                $n = $this->normalizer->normalize($o, $this->key($c));
            } catch (\Throwable) {
                throw ValidationException::withMessages(['orders' => 'WooCommerce 订单格式待核对。']);
            }
            $source = $this->source($o);
            $partner = ChunyiWorkspaceAccess::partner();
            if (Order::withTrashed()->where('collaboration_partner_id', $partner->id)->whereIn('external_order_number', [$n->externalOrderNumber, $n->reference, $source])->exists()) {
                throw ValidationException::withMessages(['orders' => '同一经销商已有相同原始订单号，请人工核对。']);
            }
            $rows = [];
            foreach ($n->items as $item) {
                $rows[] = ['external_order_number' => $source, 'order_date' => $n->orderDate, ...$n->address, 'order_note' => $n->orderNote ?? '', 'sku' => $item['sku'], 'quantity' => (string) $item['quantity']];
            }
            $context = ['provider' => self::PROVIDER, 'connection' => $this->key($c), 'review_id' => (int) $row->id, 'snapshot' => $s['hash']];
            $preview = $this->intake->run($rows, $actor, null, $context);
            if (empty($preview['token']) || ! empty($preview['errors'])) {
                throw ValidationException::withMessages(['orders' => '订单校验未通过，请核对地址、SKU 及重复订单。']);
            }
            $r = $this->intake->run($rows, $actor, $preview['token'], $context);
            if ($r['created'] !== 1) {
                throw new \RuntimeException('Expected exactly one dealer order');
            }
            $order = Order::findOrFail($r['orders'][0]['id']);
            $order->externalReferences()->create(['provider' => self::PROVIDER, 'connection_key' => $this->key($c), 'reference' => (string) $id]);
            $this->workflow->set($order, 'pending_allocation', (int) $order->workflow_revision, $actor, 'dealer_woo_review_approved');
            $this->reviewQuery($c)->where('id', $row->id)->update(['status' => 'approved', 'order_id' => $order->id, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'updated_at' => now()]);
            $this->audit->record(AuditActor::user($actor, AuditSource::InternalSystem), 'dealer.woo.review.approved', 'dealer_woo_review_order', $row->id, before: ['status' => $row->status], after: ['status' => 'approved', 'order_id' => $order->id, 'reference' => (string) $id, 'source_order_number' => $n->externalOrderNumber, 'line_items' => $s['lines'], 'mixed' => $s['mixed']]);

            return ['status' => 'approved', 'order_id' => (int) $order->id];
        }, 3);
    }
}
