<?php

namespace App\Modules\Shell\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ApiInventory
{
    private const DEFINITIONS = [
        ['woo', 'WooCommerce REST API', '网站', 'services.woocommerce.url', ['services.woocommerce.consumer_key', 'services.woocommerce.consumer_secret']],
        ['wordpress-rest', 'WordPress REST API', '网站', 'blog_publishing.native_url', ['blog_publishing.native_username', 'blog_publishing.native_application_password']],
        ['andy-core', 'Andy Core / AffiliateWP / 邮件连接', '网站', 'services.andy_core.url', ['services.andy_core.key_id', 'services.andy_core.shared_secret']],
        ['shipout-production', 'MorePlus ShipOut 正式', '仓库', null, ['shipout.production_app_key', 'shipout.production_app_secret', 'shipout.production_bearer']],
        ['shipout-sandbox', 'ShipOut Sandbox', '仓库', null, ['shipout.sandbox_app_key', 'shipout.sandbox_app_secret', 'shipout.sandbox_bearer']],
        ['xlwms-web', 'XLWMS OMS Web', '仓库', 'xlwms.oms_web_base_url', ['xlwms.oms_web_token', 'xlwms.oms_web_hmac_key']],
        ['aftership', 'AfterShip Tracking', '物流', 'services.aftership_tracking.base_url', ['services.aftership_tracking.api_key']],
        ['aftership-page', 'AfterShip 品牌查询页', '物流', 'services.aftership_branded_page.base_url', []],
        ['google-ads', 'Google Ads', '第三方', 'services.google_ads.base_url', ['services.google_ads.client_id', 'services.google_ads.client_secret', 'services.google_ads.refresh_token', 'services.google_ads.developer_token']],
        ['github-backup', 'GitHub 备份', '第三方', 'backup.github.api_base', ['backup.github.token']],
        ['postmark', 'Postmark', '邮件', null, ['services.postmark.key']],
        ['resend', 'Resend', '邮件', null, ['services.resend.key']],
        ['ses', 'AWS SES', '邮件', null, ['services.ses.key', 'services.ses.secret']],
        ['smtp', 'SMTP', '邮件', null, ['mail.mailers.smtp.username', 'mail.mailers.smtp.password', 'mail.mailers.smtp.url']],
        ['slack', 'Slack', '第三方', null, ['services.slack.notifications.bot_user_oauth_token']],
        ['blue-label', 'Blue Label Worker', '物流', null, ['services.blue_label_worker.token']],
        ['scm-worker', 'SCM Read Worker', '物流', null, ['scm.read_worker_token_hash']],
    ];

    /** Exact allowlist of host-local runtime fields, not arbitrary config paths. */
    public static function environmentFields(string $scope): array
    {
        if ($scope === 'wordpress-rest') {
            return ['blog_publishing.native_username', 'blog_publishing.native_application_password', 'blog_publishing.native_url', 'blog_publishing.author_id', 'blog_publishing.driver', 'blog_publishing.native_allow_admin'];
        }
        foreach (self::DEFINITIONS as [$id,$name,$category,$url,$fields]) {
            if ($id === $scope && $id !== 'andy-core') {
                return array_values(array_filter($fields, fn ($field) => ! in_array($field, ['mail.mailers.smtp.url', 'scm.read_worker_token_hash'], true)));
            }
        }

        return [];
    }

    public static function sealedPaths(): array
    {
        $paths = [];
        foreach (self::DEFINITIONS as [$id,$name,$category,$url,$fields]) {
            // Keep the legacy config map byte-schema compatible with rollback releases.
            if ($id === 'wordpress-rest') {
                continue;
            }
            $paths = [...$paths, ...$fields];
            if ($url) {
                $paths[] = $url;
            }
        }
        $paths = [...$paths, 'services.woocommerce.connection_key', 'services.andy_core.connection_key', 'services.andy_core.verify_tls', 'services.google_ads.oauth_url',
            'services.google_ads.login_customer_id', 'services.google_ads.api_version',
            'services.aftership_tracking.version', 'xlwms.base_url', 'xlwms.ca_bundle', 'wlwy.ca_customer_code',
            'shipout.production_warehouse_id', 'shipout.production_client_org_id',
            'shipout.sandbox_warehouse_id', 'shipout.sandbox_client_org_id',
            'backup.github.repository', 'services.ses.region', 'services.slack.notifications.channel',
            'mail.mailers.smtp.host', 'mail.mailers.smtp.port', 'mail.mailers.smtp.scheme'];
        sort($paths, SORT_STRING);

        return array_values(array_unique($paths));
    }

    public function rows(): array
    {
        $rows = [];
        foreach (self::DEFINITIONS as [$id,$name,$category,$url,$fields]) {
            $host = $url ? parse_url((string) config($url), PHP_URL_HOST) : null;
            $presence = array_map(fn ($field) => filled(config($field)), $fields);
            $rows[] = [
                'id' => $id, 'name' => $name, 'category' => $category, 'host' => is_string($host) ? $host : null,
                'configured' => count($fields) === 0 ? filled($host) : (str_starts_with($id, 'shipout-') ? (($presence[0] && $presence[1]) || $presence[2]) : ! in_array(false, $presence, true)),
                'partial' => in_array(true, $presence, true) && in_array(false, $presence, true),
                'credential_count' => count($fields), 'storage' => $id === 'andy-core' ? '数据库 / 环境配置' : '环境配置',
                'editable' => $id === 'andy-core' || (config('api_protection.vault_status') === 'ready' && self::environmentFields($id) !== []),
                'fields' => array_map(fn ($field) => ['key' => $field, 'label' => str_replace('_', ' ', substr($field, strrpos($field, '.') + 1))], self::environmentFields($id)),
                'locked' => true, 'last_verified' => null,
            ];
        }
        foreach ($rows as &$asset) {
            if ($asset['id'] === 'wordpress-rest') {
                $asset['host'] = 'www.beyourlover.com';
                $asset['storage'] = '环境专用加密凭据库';
                $asset['fields'] = [
                    ['key' => 'blog_publishing.native_username', 'label' => 'WordPress 用户名'],
                    ['key' => 'blog_publishing.native_application_password', 'label' => 'Application Password'],
                ];
                $asset['configured'] = $asset['configured'] && config('blog_publishing.native_url') === 'https://www.beyourlover.com'
                    && (int) config('blog_publishing.author_id') === 7 && config('blog_publishing.driver') === 'native';
            }
            if ($asset['id'] === 'woo') {
                $c = app(WooApiCircuit::class)->state();
                $asset['health'] = $c['read_paused'] || $c['write_paused'] ? '认证保护中' : ($c['last_read_success'] ? '读连接正常' : '待核验');
                $asset['last_verified'] = $c['last_read_success'];
                $asset['write_health'] = $c['write_paused'] ? '写入已暂停' : ($c['last_write_success'] ? '已有真实成功写入' : '未核验');
            }
        }
        unset($asset);
        if (Schema::hasTable('wordpress_connector_settings')) {
            $wp = DB::table('wordpress_connector_settings')->where('id', 1)->first(['last_health_checked_at', 'last_health_status']);
            foreach ($rows as &$row) {
                if ($row['id'] === 'andy-core') {
                    $row['last_verified'] = $wp?->last_health_checked_at;
                    $row['health'] = $wp?->last_health_status;
                }
            }
            unset($row);
        }
        if (Schema::hasTable('warehouse_openapi_connections')) {
            foreach (DB::table('warehouse_openapi_connections as c')->leftJoin('warehouses as w', 'w.id', '=', 'c.warehouse_id')
                ->select('c.id', 'c.provider', 'w.code', 'c.last_verified_at')
                ->selectRaw('CASE WHEN c.app_key_encrypted IS NOT NULL AND c.app_secret_encrypted IS NOT NULL THEN 1 ELSE 0 END AS present')->get() as $c) {
                $rows[] = ['id' => 'warehouse-'.$c->id, 'name' => $c->provider.' / '.$c->code, 'category' => '仓库', 'host' => null,
                    'configured' => (bool) $c->present, 'credential_count' => 2, 'storage' => '加密数据库', 'editable' => true, 'locked' => true, 'last_verified' => $c->last_verified_at];
            }
        }

        return $rows;
    }
}
