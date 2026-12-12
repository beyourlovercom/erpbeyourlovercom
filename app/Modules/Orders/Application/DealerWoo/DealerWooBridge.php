<?php

namespace App\Modules\Orders\Application\DealerWoo;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Application\DealerWorkspaceRegistry;
use App\Modules\Kol\Application\RecipientCustomsPolicy;
use App\Modules\Orders\Application\ChunyiWorkspaceAccess;
use App\Modules\Orders\Application\ChunyiWorkspaceIntake;
use App\Modules\Orders\Application\Inbound\WooCommerceOrderNormalizer;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DealerWooBridge
{
    public const PROVIDER = 'dealer_woocommerce';

    public function __construct(private readonly DealerWooHttp $http, private readonly WooCommerceOrderNormalizer $normalizer, private readonly ChunyiWorkspaceIntake $intake, private readonly AuditRecorder $audit) {}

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

    private function imported(object $c, array $ids): array
    {
        return DB::table('order_external_references')->where('provider', self::PROVIDER)->where('connection_key', $this->key($c))->whereIn('reference', array_map('strval', $ids))->pluck('reference')->map(fn ($v) => (int) $v)->all();
    }

    public function listing(int $page): array
    {
        $c = $this->enabledConnection();
        $items = $this->http->fetch($c, ['status' => 'processing', 'per_page' => 30, 'page' => $page, 'orderby' => 'date', 'order' => 'desc']);
        $items = array_values(array_filter($items, fn ($o) => is_array($o) && $this->eligible($o)));
        $done = $this->imported($c, array_column($items, 'id'));

        return ['orders' => array_map(fn ($o) => ['id' => (int) $o['id'], 'number' => mb_substr((string) ($o['number'] ?? $o['id']), 0, 128), 'date' => substr((string) ($o['date_created_gmt'] ?? ''), 0, 10), 'items' => count($o['line_items'] ?? []), 'imported' => in_array((int) $o['id'], $done, true)], $items), 'page' => $page];
    }

    public function run(array $ids, $actor, ?string $token = null): array
    {
        ChunyiWorkspaceAccess::authorize($actor);
        $c = $this->enabledConnection();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        if (! $ids || count($ids) > 10) {
            throw ValidationException::withMessages(['orders' => '每次请选择 1–10 笔订单。']);
        }
        if ($this->imported($c, $ids)) {
            throw ValidationException::withMessages(['orders' => '选中订单已经导入，请刷新列表。']);
        }
        $remote = $this->http->fetch($c, ['include' => implode(',', $ids), 'status' => 'processing', 'per_page' => 10]);
        $rows = [];
        $manifest = [];
        foreach ($remote as $o) {
            if (! is_array($o) || ! $this->eligible($o) || ! in_array((int) $o['id'], $ids, true) || isset($manifest[(int) $o['id']])) {
                throw ValidationException::withMessages(['orders' => '订单状态或来源不一致，请刷新后重试。']);
            }
            $shipping = $o['shipping'] ?? [];
            if (empty($shipping['address_1']) || empty($shipping['country']) || empty($shipping['city'])) {
                throw ValidationException::withMessages(['orders' => '订单缺少有效收货地址。']);
            }
            if (RecipientCustomsPolicy::showsRecipientId((string) $shipping['country'])) {
                throw ValidationException::withMessages(['orders' => '该国家需要独立清关资料核对，暂不支持 WooCommerce 自动导入。']);
            }
            foreach ($o['line_items'] ?? [] as $line) {
                if (! is_array($line) || ! filter_var($line['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) || ! filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) || empty($line['sku']) || str_contains((string) $line['sku'], '&')) {
                    throw ValidationException::withMessages(['orders' => '商品行编号、数量或 SKU 待核对；组合商品暂不自动拆分。']);
                }
            }
            try {
                $n = $this->normalizer->normalize($o, $this->key($c));
            } catch (\Throwable) {
                throw ValidationException::withMessages(['orders' => 'WooCommerce 订单格式待核对。']);
            }
            $source = $this->source($o);
            $partner = ChunyiWorkspaceAccess::partner();
            if (Order::withTrashed()->where('collaboration_partner_id', $partner->id)->whereIn('external_order_number', [$n->externalOrderNumber, $n->reference])->exists()) {
                throw ValidationException::withMessages(['orders' => '同一经销商已有相同原始订单号，请人工核对。']);
            }
            foreach ($n->items as $item) {
                $rows[] = ['external_order_number' => $source, 'order_date' => $n->orderDate, ...$n->address, 'order_note' => $n->orderNote ?? '', 'sku' => $item['sku'], 'quantity' => (string) $item['quantity']];
            }
            $manifest[(int) $o['id']] = ['source' => $source, 'number' => $n->externalOrderNumber, 'modified' => $n->providerModifiedAt, 'lines' => array_map(fn ($i) => ['id' => $i['woocommerce_line_item_id'], 'sku' => $i['sku'], 'quantity' => $i['quantity']], $n->items)];
        }
        ksort($manifest);
        if (array_keys($manifest) !== $ids) {
            throw ValidationException::withMessages(['orders' => '部分订单已取消、未付款或不再待发货。']);
        }
        usort($rows, fn ($a, $b) => strcmp($a['external_order_number'], $b['external_order_number']) ?: strcmp($a['sku'], $b['sku']) ?: strcmp($a['quantity'], $b['quantity']));

        return DB::transaction(function () use ($actor, $token, $rows, $manifest, $c, $ids) {
            $current = $this->connection(true);
            if (! $current || ! $current->enabled || $current->id !== $c->id || $current->updated_at !== $c->updated_at || $current->consumer_key_encrypted !== $c->consumer_key_encrypted || $current->consumer_secret_encrypted !== $c->consumer_secret_encrypted || $this->imported($c, $ids)) {
                throw ValidationException::withMessages(['connection' => '连接或订单已变化，请重新预检。']);
            }
            $r = $this->intake->run($rows, $actor, $token, ['provider' => self::PROVIDER, 'connection' => $this->key($c), 'configuration_revision' => hash('sha256', $c->consumer_key_encrypted.$c->consumer_secret_encrypted.$c->updated_at), 'orders' => $manifest]);
            if ($token === null) {
                return $r;
            }
            foreach ($r['orders'] as $entry) {
                $order = Order::findOrFail($entry['id']);
                $id = collect($manifest)->search(fn ($m) => $m['source'] === $order->external_order_number);
                if ($id === false) {
                    throw new \RuntimeException('Missing dealer source');
                }
                $order->externalReferences()->create(['provider' => self::PROVIDER, 'connection_key' => $this->key($c), 'reference' => (string) $id]);
                $this->audit->record(AuditActor::user($actor, AuditSource::InternalSystem), 'dealer.woo.order.imported', Order::class, $order->id, after: ['connection' => $this->key($c), 'reference' => (string) $id, 'source_order_number' => $manifest[$id]['number'], 'line_items' => $manifest[$id]['lines'], 'source_modified_at' => $manifest[$id]['modified']]);
            }

            return $r;
        }, 3);
    }
}
