<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Identity\Application\RolePreset;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Marketing\Infrastructure\Models\BlogPublication;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function failClosed(string $message): never
{
    fwrite(STDERR, "E2E provisioning safety gate failed: {$message}\n");
    exit(1);
}

function assertBootstrapCacheIsolation(Application $app, string $runRoot): void
{
    $cacheRoot = $runRoot.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache';
    $cachePaths = [
        $app->getCachedConfigPath() => $cacheRoot.DIRECTORY_SEPARATOR.'config.php',
        $app->getCachedRoutesPath() => $cacheRoot.DIRECTORY_SEPARATOR.'routes-v7.php',
        $app->getCachedEventsPath() => $cacheRoot.DIRECTORY_SEPARATOR.'events.php',
        $app->getCachedServicesPath() => $cacheRoot.DIRECTORY_SEPARATOR.'services.php',
        $app->getCachedPackagesPath() => $cacheRoot.DIRECTORY_SEPARATOR.'packages.php',
    ];

    foreach ($cachePaths as $actual => $expected) {
        if ($actual !== $expected) {
            failClosed('bootstrap cache path');
        }
    }

    foreach ([$app->getCachedConfigPath(), $app->getCachedRoutesPath(), $app->getCachedEventsPath()] as $activeCache) {
        if (is_file($activeCache) || is_link($activeCache)) {
            failClosed('active bootstrap cache');
        }
    }
}

function assertEffectiveLaravelRuntime(Application $app, string $database): PDO
{
    if (! $app->environment('testing')) {
        failClosed('effective environment');
    }
    if (config('database.default') !== 'sqlite') {
        failClosed('effective database connection');
    }

    $configuredDatabase = config('database.connections.sqlite.database');
    if (! is_string($configuredDatabase) || realpath($configuredDatabase) !== $database) {
        failClosed('effective database path');
    }
    if (config('erp_local.admin_bypass.enabled') !== false) {
        failClosed('effective local bypass');
    }
    if ($app->configurationIsCached() || $app->routesAreCached() || $app->eventsAreCached()) {
        failClosed('effective bootstrap cache');
    }

    $connection = DB::connection('sqlite');
    if ($connection->getDriverName() !== 'sqlite') {
        failClosed('effective PDO driver');
    }

    $pdo = $connection->getPdo();
    $mainDatabase = null;
    foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $attachedDatabase) {
        if (($attachedDatabase['name'] ?? null) === 'main') {
            $mainDatabase = $attachedDatabase['file'] ?? null;
            break;
        }
    }
    if (! is_string($mainDatabase) || realpath($mainDatabase) !== $database) {
        failClosed('effective PDO database path');
    }

    return $pdo;
}

$repositoryRoot = realpath(dirname(__DIR__, 3));
$requestedRunRoot = (string) getenv('BYL_E2E_RUN_ROOT');
$requestedDatabase = (string) getenv('DB_DATABASE');
$runRoot = realpath($requestedRunRoot);
$database = realpath($requestedDatabase);
$runtimePreflight = ($argv[1] ?? null) === '--runtime-preflight';

if (isset($argv[1]) && ! $runtimePreflight) {
    failClosed('unsupported mode');
}

if (getenv('APP_ENV') !== 'testing') {
    failClosed('APP_ENV');
}
if (getenv('BYL_E2E_DISPOSABLE') !== 'true') {
    failClosed('disposable marker');
}
if (getenv('ERP_LOCAL_ADMIN_BYPASS') !== 'false') {
    failClosed('local bypass');
}
if (getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_URL') !== false && getenv('DB_URL') !== '') {
    failClosed('connection');
}
if ($repositoryRoot === false || $runRoot === false || $database === false) {
    failClosed('real paths');
}
if (is_link($requestedRunRoot) || is_link($requestedDatabase)) {
    failClosed('symlink');
}
if ($runRoot === $repositoryRoot || str_starts_with($runRoot, $repositoryRoot.DIRECTORY_SEPARATOR)) {
    failClosed('repository-contained root');
}
if (dirname($database) !== $runRoot.DIRECTORY_SEPARATOR.'database') {
    failClosed('database path');
}
if (basename($database) !== 'e2e.sqlite' || ! is_file($database)) {
    failClosed('database file');
}
if ($runtimePreflight && filesize($database) !== 0) {
    failClosed('database is not fresh');
}

$runId = preg_replace('/[^a-z0-9]/i', '', (string) getenv('BYL_E2E_RUN_ID'));
$activePassword = (string) getenv('BYL_E2E_ACTIVE_PASSWORD');
$inactivePassword = (string) getenv('BYL_E2E_INACTIVE_PASSWORD');
if ($runId === '' || strlen($activePassword) < 24 || strlen($inactivePassword) < 24) {
    failClosed('synthetic credentials');
}

require $repositoryRoot.'/vendor/autoload.php';
$app = require $repositoryRoot.'/bootstrap/app.php';
assertBootstrapCacheIsolation($app, $runRoot);
$app->make(Kernel::class)->bootstrap();
$pdo = assertEffectiveLaravelRuntime($app, $database);

if ($runtimePreflight) {
    fwrite(STDOUT, json_encode(['runtime_preflight' => 'pass', 'database' => 'disposable-sqlite'], JSON_THROW_ON_ERROR)."\n");
    exit(0);
}

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['migrations', 'users', 'roles', 'permissions', 'role_user', 'products'] as $requiredTable) {
    if (! in_array($requiredTable, $tables, true)) {
        failClosed('schema not migrated');
    }
}
if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
    failClosed('database is not fresh');
}
unset($pdo);

DB::transaction(function () use ($runId, $activePassword, $inactivePassword): void {
    Product::query()->create([
        'sku' => 'E2E-SKU-0001',
        'name' => 'E2E Synthetic Product',
        'source_type' => 'manual',
        'is_active' => true,
    ]);

    if (getenv('BYL_E2E_SUITE') === 'product-tags') {
        Product::query()->create(['sku' => 'E2E-SKU-0002', 'name' => 'E2E Synthetic Second Product', 'source_type' => 'manual', 'is_active' => true]);
    }

    $role = Role::query()->create(['key' => 'super_admin', 'label' => 'E2E Super Admin']);
    $authorized = User::query()->create([
        'name' => 'E2E Authorized',
        'email' => "authorized-{$runId}@byl-e2e.invalid",
        'password' => Hash::make($activePassword),
        'is_active' => true,
    ]);
    $authorized->roles()->attach($role);

    if (getenv('BYL_E2E_SUITE') === 'ticket-os') {
        $quickOrder=Order::query()->create([
            'customer_id' => null, 'external_order_number' => 'TICKET-E2E-ORDER',
            'internal_order_number' => 'TICKET-E2E-PRIVATE', 'erp_order_id' => 'TICKET-E2E-ERP',
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-12-17',
            'order_status' => 'completed', 'currency' => 'USD',
        ]);
        $warehouse=\App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->create(['slug'=>'e2e-quick-view','code'=>'E2E-QV','name'=>'E2E Quick View Warehouse','country_code'=>'US','is_active'=>true]);
        $quickOrder->shipment()->create(['warehouse_id'=>$warehouse->id,'shipment_status'=>'shipped','carrier'=>'4PX','tracking_number'=>'WY 123456','service'=>'普通','shipped_at'=>'2026-12-17 05:00:00']);
        $quickOrder->address()->create(['recipient_name'=>'E2E Synthetic Recipient','country'=>'US','province_state'=>'CA','city'=>'Fixture City','address_line_1'=>'E2E Fixture Address','phone'=>'555-0100','email'=>'fixture@example.invalid']);
        $quickOrder->items()->create(['product_summary'=>'E2E Quick View Product','sku'=>'E2E-SKU-0001','quantity'=>2,'unit_price'=>'12.00','line_revenue'=>'24.00']);
        $quickOrder->financials()->create(['currency'=>'USD','merchandise_list_amount'=>'24.00','discount_amount'=>'4.00','shipping_revenue'=>'5.00','tax_collected'=>'0.00','amount_paid'=>'25.00','paid_at'=>'2026-12-17 12:00:00']);
    }

    if (getenv('BYL_E2E_SUITE') === 'ticket-os' && getenv('BYL_E2E_TICKET_MAIL') === '1') {
        if ((int)$authorized->id !== 1) failClosed('unexpected disposable Support actor');
        $box=str_repeat('a',32);
        $parent=str_repeat('1',32);
        $child=str_repeat('2',32);
        $projected=str_repeat('3',32);
        $order=Order::query()->create(['customer_id'=>null,'external_order_number'=>'SUPPORT-E2E-ORDER',
            'internal_order_number'=>'SUPPORT-E2E-PRIVATE','source_type'=>'manual','order_kind'=>'customer',
            'order_date'=>'2026-12-17','order_status'=>'completed','currency'=>'USD']);
        $service=app(\App\Modules\Support\Application\SupportTicketService::class);
        $links=app(\App\Modules\Support\Application\TicketOS\TicketOrderLinkService::class);
        $ticket=$service->create(['subject'=>'E2E Support thread ticket','priority'=>'normal'],$authorized);
        $alternate=$service->create(['subject'=>'E2E Support alternate ticket','priority'=>'normal'],$authorized);
        $links->link($authorized,$ticket,$order);
        $links->link($authorized,$alternate,$order);
        app(\App\Modules\Support\Application\TicketOS\TicketDiagnosisService::class)->note($authorized,$ticket,'E2E private note');
        DB::table('support_mail_index')->insert([
            ['id'=>$parent,'received_at'=>1797800000,'direction'=>'inbox','subject'=>'E2E parent #SUPPORT-E2E-ORDER',
                'thread_parent_id'=>null,'thread_projected_at'=>now()],
            ['id'=>$child,'received_at'=>1797800200,'direction'=>'inbox','subject'=>'E2E followup #SUPPORT-E2E-ORDER',
                'thread_parent_id'=>$parent,'thread_projected_at'=>now()],
            ['id'=>$projected,'received_at'=>1797800300,'direction'=>'inbox','subject'=>'E2E exact #SUPPORT-E2E-ORDER',
                'thread_parent_id'=>null,'thread_projected_at'=>now()],
        ]);
        DB::table('mail_business_links')->insert([
            ['mailbox'=>$box,'message'=>$parent,'object_type'=>'support_ticket','object_id'=>$ticket->id,'actor_id'=>$authorized->id,'linked_at'=>now()],
            ['mailbox'=>$box,'message'=>$parent,'object_type'=>'order','object_id'=>$order->id,'actor_id'=>$authorized->id,'linked_at'=>now()],
        ]);
        DB::table('support_reply_receipts')->insert(['mailbox'=>$box,'source_message_id'=>$parent,
            'job_id'=>str_repeat('4',32),'actor_id'=>$authorized->id,'accepted_at'=>1797800100]);
    }

    if (getenv('BYL_E2E_SUITE') === 'ticket-os-claims') {
        $client=\App\Modules\Customers\Infrastructure\Models\Customer::query()->create(['name'=>'E2E Claim Customer','source_type'=>'manual']);
        $old=\App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->create(['slug'=>'e2e-claim-old','code'=>'E2E-CLAIM-OLD','name'=>'E2E Original Warehouse','country_code'=>'US','is_active'=>true]);
        $new=\App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->create(['slug'=>'e2e-claim-new','code'=>'E2E-CLAIM-NEW','name'=>'E2E Replacement Warehouse','country_code'=>'US','is_active'=>true]);
        $base=['customer_id'=>$client->id,'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-14','order_status'=>'shipped','currency'=>'USD'];
        $root=Order::query()->create($base+['internal_order_number'=>'E2E-CLAIM-ROOT','erp_order_id'=>'E2E-CLAIM-ROOT']);
        $replacement=Order::query()->create(array_merge($base,['internal_order_number'=>'E2E-CLAIM-R1','erp_order_id'=>'E2E-CLAIM-R1','order_kind'=>'fulfillment_derived','fulfillment_parent_id'=>$root->id,'fulfillment_role'=>'replacement','fulfillment_reason'=>'lost','fulfillment_suffix'=>'R1']));
        $root->shipment()->create(['warehouse_id'=>$old->id,'shipment_status'=>'shipped','carrier'=>'USPS','tracking_number'=>'E2E-CLAIM-ORIGINAL','shipped_at'=>now()]);
        $replacement->shipment()->create(['warehouse_id'=>$new->id,'shipment_status'=>'shipped','carrier'=>'USPS','tracking_number'=>'E2E-CLAIM-REPLACEMENT','shipped_at'=>now()]);
        $replacement->costEntries()->create(['cost_type'=>'product_cost','amount'=>'80.00','currency'=>'USD','status'=>'confirmed','provenance'=>'confirmed_manual']);
        $replacement->costEntries()->create(['cost_type'=>'last_mile_cost','amount'=>'50.00','currency'=>'USD','status'=>'confirmed','provenance'=>'actual']);
        $ticket=app(\App\Modules\Support\Application\SupportTicketService::class)->create(['customer_id'=>$client->id,'subject'=>'E2E claim synthetic loss','priority'=>'normal'],$authorized);
        $links=app(\App\Modules\Support\Application\TicketOS\TicketOrderLinkService::class);
        $links->link($authorized,$ticket,$root);$links->link($authorized,$ticket,$replacement);
        $refundRoot=Order::query()->create(array_merge($base,['source_type'=>'woocommerce','internal_order_number'=>'E2E-CLAIM-REFUND','erp_order_id'=>'E2E-CLAIM-REFUND']));
        $refundProduct=\App\Modules\Products\Infrastructure\Models\Product::query()->create(['sku'=>'E2E-REFUND-SKU','name'=>'E2E Refund Product','product_type'=>'simple']);
        $refundRoot->items()->create(['product_id'=>$refundProduct->id,'sku'=>$refundProduct->sku,'product_summary'=>$refundProduct->name,'quantity'=>2,'unit_price'=>'25.00','line_revenue'=>'50.00']);
        $refundRoot->financials()->create(['currency'=>'USD','merchandise_list_amount'=>'50.00','discount_amount'=>'0.00','shipping_revenue'=>'0.00','refund_amount'=>'50.00','provider_order_total'=>'50.00','tax_collected'=>'0.00','refund_tax'=>'0.00','paid_at'=>now(),'provider'=>'woocommerce','provider_reference'=>'E2E-SYNTHETIC-REFUND','provider_order_status'=>'refunded','revenue_provenance'=>'provider_import','reconciliation_status'=>'matched']);
        $factory=new \App\Modules\Customers\Infrastructure\Models\Company;
        $factory->forceFill(['id'=>9001,'name'=>'E2E Verified Factory','status'=>'active'])->save();
        $refundTicket=app(\App\Modules\Support\Application\SupportTicketService::class)->create(['customer_id'=>$client->id,'subject'=>'E2E claim synthetic refund','priority'=>'normal'],$authorized);
        $links->link($authorized,$refundTicket,$refundRoot);

    }

    if (getenv('BYL_E2E_SUITE') === 'blog-publishing') {
        BlogPublication::create([
            'job_key' => (string) Str::uuid(),
            'submitted_by' => $authorized->id,
            'source_url' => 'https://docs.google.com/document/d/syntheticBlogDoc123/edit?tab=t.0',
            'target_host' => 'wp.test',
            'title' => 'Synthetic Blog Review',
            'slug' => 'synthetic-blog-review',
            'status' => 'needs_review',
            'snapshot_hash' => str_repeat('a', 64),
            'review_hash' => str_repeat('b', 64),
            'matches' => [[
                'post_id' => 90,
                'title' => 'Synthetic Blog Review',
                'slug' => 'synthetic-blog-review',
                'url' => 'https://wp.test/blog/synthetic-blog-review/',
                'status' => 'publish',
                'title_match' => true,
                'slug_match' => true,
                'revision' => str_repeat('c', 64),
            ]],
        ]);
    }

    if (getenv('BYL_E2E_SUITE') === 'blog-publishing') {
        BlogPublication::create([
            'job_key' => (string) Str::uuid(), 'submitted_by' => $authorized->id,
            'source_url' => 'https://docs.google.com/document/d/syntheticBlogDoc123/edit?tab=t.0',
            'target_host' => 'wp.test', 'provider' => 'native',
            'title' => 'Synthetic Scheduled Native Blog', 'slug' => 'synthetic-scheduled-blog',
            'status' => 'scheduled', 'decision' => 'new', 'review_hash' => str_repeat('d', 64),
            'wordpress_post_id' => 91, 'provider_status' => 'future',
            'scheduled_at_utc' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 86400),
            'wordpress_url' => 'https://wp.test/blog/synthetic-scheduled-blog/',
        ]);
    }

    // Only the module-RBAC suite provisions a migrated operations actor.
    if (getenv('BYL_E2E_SUITE') === 'module-rbac') {
        $operationsRole = Role::query()->create(['key' => RolePreset::Operations->roleKey(), 'label' => 'E2E Operations']);
        foreach (['dashboard.view', 'orders.view', 'orders.create', 'customers.view', 'products.view', 'logistics.view', 'inventory.view', 'marketing.view'] as $key) {
            $operationsRole->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $operations = User::query()->create([
            'name' => 'E2E Operations',
            'email' => "operations-{$runId}@byl-e2e.invalid",
            'password' => Hash::make($activePassword),
            'is_active' => true,
            'permission_mode' => 'role',
        ]);
        $operations->roles()->attach($operationsRole);
        (require database_path('migrations/2026_12_01_010000_grant_order_import_permission_to_business_roles.php'))->up();
        (require database_path('migrations/2026_12_01_020000_grant_erp1_business_module_permissions.php'))->up();
    }

    // A non-elevated synthetic logistics operator; super_admin remains
    // deliberately read-only in the existing logistics security policy.
    $operatorRole = Role::query()->create(['key' => 'e2e_logistics_operator', 'label' => 'E2E Logistics Operator']);
    foreach (['dashboard.view', 'logistics.view', 'logistics.operate', ...(getenv('BYL_E2E_PARENT_REALLOCATION') === '1' ? ['orders.view'] : [])] as $permissionKey) {
        $permission = Permission::query()->firstOrCreate(['key' => $permissionKey], ['label' => $permissionKey]);
        $operatorRole->permissions()->attach($permission);
    }
    $operator = User::query()->create([
        'name' => 'E2E Logistics Operator',
        'email' => 'logistics-operator-'.$runId.'@byl-e2e.invalid',
        'password' => Hash::make($activePassword),
        'is_active' => true,
    ]);
    $operator->roles()->attach($operatorRole);
    if(in_array(getenv('BYL_E2E_SUITE'),['billing-manager-core','billing-manager-finance'],true)){
        $operatorRole->permissions()->attach(Permission::firstOrCreate(['key'=>'billing.domestic'],['label'=>'Domestic originals']));
        foreach(config('billing_manager.codes') as $code){
            \App\Modules\Inventory\Infrastructure\Models\Warehouse::firstOrCreate(['code'=>$code],['name'=>$code,'slug'=>strtolower($code),'country_code'=>'US','type'=>'overseas','is_active'=>true]);
        }
        foreach(['billing-reviewer'=>'billing.review','billing-overseas'=>'billing.overseas'] as $name=>$key){
            $r=Role::create(['key'=>$name,'label'=>$name]);$r->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
            if(getenv('BYL_E2E_SUITE')==='billing-manager-finance'&&$name==='billing-reviewer'){foreach(['accounting.view','analysis.view'] as $extra)$r->permissions()->attach(Permission::firstOrCreate(['key'=>$extra],['label'=>$extra]));}
            $u=User::create(['name'=>$name,'email'=>$name.'-'.$runId.'@byl-e2e.invalid','password'=>Hash::make($activePassword),'is_active'=>true]);$u->roles()->attach($r);
        }
    }

    if(getenv('BYL_E2E_SUITE')==='billing-manager-finance') app(\App\Modules\Finance\Application\LogisticsCostSnapshots::class)->sales('2026-11',['known_sales_fen'=>25000000,'complete'=>true,'pagination_verified'=>true,'observed_at'=>now()->toIso8601String()],1);

    User::query()->create([
        'name' => 'E2E Unauthorized',
        'email' => "unauthorized-{$runId}@byl-e2e.invalid",
        'password' => Hash::make($activePassword),
        'is_active' => true,
    ]);
    // All records below are constrained by the fail-closed disposable SQLite
    // checks at the top of this file; they never touch a real ERP database.
    $specialistRole = Role::query()->create(['key' => RolePreset::KolSpecialist->roleKey(), 'label' => 'E2E KOL Specialist']);
    $managerRole = Role::query()->create(['key' => RolePreset::KolManager->roleKey(), 'label' => 'E2E KOL Manager']);
    foreach (['dashboard.view', 'kol.view', 'orders.view', 'orders.create', 'products.view'] as $key) {
        $permission = Permission::query()->firstOrCreate(['key' => $key], ['label' => $key]);
        $specialistRole->permissions()->attach($permission);
        $managerRole->permissions()->attach($permission);
    }
    if (getenv('BYL_E2E_SUITE') === 'kol-smart-local') {
        $specialistRole->permissions()->attach(Permission::query()->firstOrCreate(['key' => 'kol.operate'], ['label' => 'kol.operate']));
    }
    $managerRole->permissions()->attach(
        Permission::query()->firstOrCreate(['key' => 'kol.views.manage'], ['label' => 'kol.views.manage']),
    );
    $roleUsers = [];
    foreach ([
        ['emma', $specialistRole],
        ['other', $specialistRole],
        ['manager', $managerRole],
    ] as [$label, $role]) {
        $user = User::query()->create([
            'name' => 'E2E KOL '.ucfirst($label),
            'email' => "kol-{$label}-{$runId}@byl-e2e.invalid",
            'password' => Hash::make($activePassword),
            'is_active' => true,
        ]);
        $user->roles()->attach($role);
        $roleUsers[$label] = $user;
    }
    if (getenv('BYL_E2E_SUITE') === 'order-contact') {
        $specialistRole->permissions()->attach(Permission::firstOrCreate(['key' => 'orders.edit'], ['label' => 'orders.edit']));
        Kol::create([
            'display_name' => 'Synthetic Contact Creator', 'owner_id' => $roleUsers['emma']->id,
            'status' => 'active', 'relationship_stage' => 'cooperating', 'shipping_country' => 'US',
            'shipping_recipient_name' => 'Synthetic Recipient', 'shipping_address_line_1' => '10 Test Street',
            'shipping_province_state' => 'CA', 'shipping_city' => 'Test City', 'shipping_postal_code' => '90001',
            'contact_phone' => '0005550100', 'contact_email' => 'contact-creator@example.test',
        ]);
    }
    foreach (['emma', 'other', 'manager'] as $label) {
        $owner = $roleUsers[$label];
        $order = Order::query()->create([
            'internal_order_number' => 'E2E-KOL-'.strtoupper($label),
            'erp_order_id' => '007erp-1009-k9'.$owner->id,
            'source_type' => 'manual',
            'order_kind' => 'kol_fulfillment',
            'external_order_number' => 'E2E-KOL-'.strtoupper($label),
            'order_date' => '2026-10-09',
            'order_status' => 'pending_shipment',
            'currency' => 'USD',
            'owner_id' => $owner->id,
        ]);
        $order->shipment()->create([
            'shipment_status' => 'shipped',
            'carrier' => 'DHL',
            'tracking_number' => 'E2E-TRACK-'.strtoupper($label).'-123456789012345678901234567890',
        ]);
    }
    $customer = Order::query()->create([
        'internal_order_number' => 'E2E-CUSTOMER-PRIVATE',
        'erp_order_id' => '007erp-1009-c999',
        'source_type' => 'manual',
        'order_kind' => 'customer',
        'external_order_number' => 'E2E-CUSTOMER-PRIVATE',
        'order_date' => '2026-10-09',
        'order_status' => 'pending_shipment',
        'currency' => 'USD',
        'owner_id' => $roleUsers['manager']->id,
    ]);
    $customer->shipment()->create([
        'shipment_status' => 'shipped',
        'tracking_number' => 'E2E-CUSTOMER-PRIVATE-TRACK',
    ]);

    User::query()->create([
        'name' => 'E2E Inactive',
        'email' => "inactive-{$runId}@byl-e2e.invalid",
        'password' => Hash::make($inactivePassword),
        'is_active' => false,
    ]);
});

fwrite(STDOUT, json_encode(['synthetic_users' => 6, 'synthetic_products' => 1, 'synthetic_kol_orders' => 3, 'synthetic_customer_orders' => 1, 'database' => 'disposable-sqlite'], JSON_THROW_ON_ERROR)."\n");
