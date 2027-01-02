<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Logistics\Application\Email\ShippingEmailCenter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$repo = realpath(dirname(__DIR__, 3));
$root = realpath((string) getenv('BYL_E2E_RUN_ROOT'));
$db = realpath((string) getenv('DB_DATABASE'));
if (! $repo || ! $root || ! $db || ! str_starts_with(basename($root), 'byl-erp-e2e-')
    || $root === $repo || str_starts_with($root, $repo.DIRECTORY_SEPARATOR)
    || is_link((string) getenv('BYL_E2E_RUN_ROOT')) || (fileperms($root) & 0077) !== 0
    || $db !== $root.'/database/e2e.sqlite' || is_link((string) getenv('DB_DATABASE'))
    || getenv('APP_ENV') !== 'testing' || getenv('BYL_E2E_DISPOSABLE') !== 'true'
    || getenv('DB_CONNECTION') !== 'sqlite' || getenv('ERP_LOCAL_ADMIN_BYPASS') !== 'false') {
    throw new RuntimeException('Disposable SQLite database required');
}
require $repo.'/vendor/autoload.php';
$app = require $repo.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || realpath((string) config('database.connections.sqlite.database')) !== $db
    || $app->configurationIsCached() || $app->routesAreCached()
    || ShippingEmailCenter::runtimeReady() || config('shipping_mail_transport.enabled')
    || config('mail.default') !== 'array'
    || ! empty($app->make(AffiliateWpGateway::class)->descriptor()['configured'])) {
    throw new RuntimeException('Effective runtime not isolated');
}
if (in_array('--verify', $argv, true)) {
    $settings = app(ShippingEmailCenter::class)->settings();
    if ($settings['sender'] !== 'andy@beyourlover.com' || $settings['enabled'] || $settings['runtime_ready'] || $settings['activated_at'] !== null
        || $settings['scope_rules']['customer'] !== ['wy', 'usps']
        || in_array('dhl', $settings['scope_rules']['kol_fulfillment'], true)
        || ! in_array('other', $settings['scope_rules']['kol_fulfillment'], true)
        || ! str_ends_with($settings['subject'], ' (UAT)')
        || DB::table('shipping_email_templates')->count() !== 1
        || DB::table('shipping_email_tasks')->count() !== 0) {
        throw new RuntimeException('Unexpected persistent settings/task result');
    }
    echo "SHIPPING_EMAIL_PERSISTED_ANDY_OFF_ONE_TEMPLATE_ZERO_TASKS_PASS\n";
    exit;
}
if (DB::table('shipping_email_settings')->exists() || DB::table('shipping_email_tasks')->exists()) {
    throw new RuntimeException('Fresh fixture required');
}
$runId = preg_replace('/[^a-z0-9]/i', '', (string) getenv('BYL_E2E_RUN_ID'));
$viewer = User::query()->where('email', 'unauthorized-'.$runId.'@byl-e2e.invalid')->firstOrFail();
$role = Role::query()->create(['key' => 'e2e_marketing_view_only', 'label' => 'Synthetic email viewer']);
foreach (['dashboard.view', 'marketing.emails.view'] as $key) {
    $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['key' => $key], ['label' => $key])->id]);
}
$viewer->roles()->attach($role);
echo "SHIPPING_EMAIL_ISOLATION_PASS\n";
