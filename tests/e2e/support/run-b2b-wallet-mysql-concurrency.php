<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use App\Modules\B2b\Application\PriceBookService;
use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

// Deliberately refuse any production, shared or differently named database.
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DB_DATABASE') !== 'erp_b2b_wallet_concurrency' || getenv('BYL_E2E_DISPOSABLE') !== 'true'
    || getenv('ERP_LOCAL_ADMIN_BYPASS') !== 'false' || (string) getenv('DB_URL') !== '') {
    exit(90);
}
$socket = (string) getenv('DB_SOCKET');
if ($socket !== '') {
    if (! preg_match('~^/(?:private/)?tmp/b2b-wallet-mysql\.[A-Za-z0-9]+/mysql\.sock$~D', $socket)) {
        exit(91);
    }
} elseif (getenv('GITHUB_ACTIONS') !== 'true' || getenv('DB_HOST') !== '127.0.0.1') {
    exit(91);
}
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || $app->configurationIsCached() || DB::selectOne('SELECT DATABASE() AS db')->db !== 'erp_b2b_wallet_concurrency') {
    exit(92);
}
config(['b2b_wallet.enabled' => true, 'b2b_wallet.dispatch_enabled' => true]);
Http::preventStrayRequests();
function must(bool $ok, string $label): void
{
    if (! $ok) {
        throw new RuntimeException($label);
    }
}
function address(): array
{
    return ['recipient_name' => 'Fixture', 'phone' => '5550000000', 'country' => 'US', 'province_state' => 'CA', 'city' => 'Los Angeles', 'address_line_1' => 'Fixture 1', 'postal_code' => '90001'];
}
function user(array $keys): User
{
    $u = User::factory()->create(['is_active' => true]);
    $r = Role::create(['key' => 'wallet-race-'.bin2hex(random_bytes(6)), 'label' => 'Wallet concurrency fixture']);
    foreach ($keys as $k) {
        $r->permissions()->attach(Permission::firstOrCreate(['key' => $k], ['label' => $k]));
    }
    $u->roles()->attach($r);

    return User::findOrFail($u->id);
}
$wallet = app(DropshippingWallet::class);
if (($argv[1] ?? '') === 'worker') {
    [$script,$mode,$action,$barrier,$slot,$actor,$id,$extra] = $argv;
    must(is_dir($barrier) && str_starts_with(basename($barrier), 'wallet-race-'), 'BAD_BARRIER');
    file_put_contents($barrier.'/ready-'.$slot, '1');
    $deadline = microtime(true) + 20;
    while (! file_exists($barrier.'/go')) {
        must(microtime(true) < $deadline, 'BARRIER_TIMEOUT');
        usleep(10000);
    }
    if ($action === 'create') {
        $r = $wallet->createOrder(User::findOrFail((int) $actor), (int) $id, address(), [['product_id' => (int) $extra, 'quantity' => 2]], 'RACE-'.$slot);
        echo json_encode(['id' => $r->id, 'state' => $r->state], JSON_THROW_ON_ERROR);
    } elseif ($action === 'recharge') {
        echo json_encode(['entry' => $wallet->recharge(User::findOrFail((int) $actor), (int) $id, '100', 'RACE-BANK', 'RACE-SECOND', '2026-01-01', 'Fixture')], JSON_THROW_ON_ERROR);
    } elseif ($action === 'settle') {
        echo json_encode($wallet->settle((int) $id), JSON_THROW_ON_ERROR);
    } else {
        exit(93);
    }
    exit(0);
}
function race(string $action, int $actor, int $id, int $extra = 0): array
{
    $dir = sys_get_temp_dir().'/wallet-race-'.bin2hex(random_bytes(12));
    must(mkdir($dir, 0700), 'BARRIER_CREATE_FAILED');
    $jobs = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $job = new Process([PHP_BINARY, __FILE__, 'worker', $action, $dir, (string) $i, (string) $actor, (string) $id, (string) $extra], dirname(__DIR__, 3));
            $job->setTimeout(45);
            $job->start();
            $jobs[] = $job;
        }
        $deadline = microtime(true) + 20;
        while (! file_exists($dir.'/ready-0') || ! file_exists($dir.'/ready-1')) {
            must(microtime(true) < $deadline, 'WORKER_NOT_READY');
            foreach ($jobs as $job) {
                must($job->isRunning(), 'WORKER_EARLY_EXIT');
            }
            usleep(10000);
        }
        file_put_contents($dir.'/go', '1');
        $out = [];
        foreach ($jobs as $job) {
            $job->wait();
            must($job->isSuccessful(), 'WORKER_FAILED '.$action.': '.substr($job->getErrorOutput(), 0, 500));
            $out[] = json_decode($job->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $out;
    } finally {
        foreach ($jobs as $job) {
            if ($job->isRunning()) {
                $job->stop(1);
            }
        }
        foreach (['ready-0', 'ready-1', 'go'] as $name) {
            if (is_file($dir.'/'.$name)) {
                unlink($dir.'/'.$name);
            }
        }
        rmdir($dir);
    }
}
must((int) DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE()')->n === 0, 'TEST_DATABASE_NOT_EMPTY');
must(Artisan::call('migrate', ['--force' => true, '--quiet' => true]) === 0, 'MIGRATION_FAILED');
$sales = user(['module.b2b']);
$finance = user(['accounting.view', 'b2b.wallet.finance']);
$p = Product::create(['sku' => 'WALLET-MYSQL-RACE', 'name' => 'Fixture', 'brand' => 'MOMONII', 'is_active' => true]);
$prices = app(PriceBookService::class);
$standard = (int) DB::table('b2b_price_books')->where('kind', 'standard')->value('id');
$prices->submit($sales, $standard, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [['product_id' => $p->id, 'catalogue_brand' => 'MOMONII', 'msrp' => '69', 'wholesale_price' => '37', 'distributor_price' => '30']], 'warehouse_ids' => []]);
$c = Company::create(['name' => 'Wallet MySQL race fixture', 'owner_id' => $sales->id, 'status' => 'prospect']);
$b = $prices->createBook($sales, 'dealer', $c->id);
$prices->submit($sales, $b->id, ['base_revision_id' => null, 'currency' => 'USD', 'rows' => [], 'warehouse_ids' => [], 'policy' => ['scope' => 'all', 'selected_ids' => [], 'excluded_ids' => [], 'inherit_terms' => true, 'price_mode' => 'dropshipping']]);
$a = $wallet->open($finance, $b->id);
$wallet->recharge($finance, $a, '100', 'RACE-BANK', 'RACE-FIRST', '2026-01-01', 'Fixture');
$result = race('create', (int) $sales->id, (int) $b->id, (int) $p->id);
$states = array_column($result, 'state');
sort($states);
must($states === ['reserved', 'waiting'], 'OVER_RESERVATION');
must($wallet->summary($sales, $b->id)['balances'] === ['posted_cents' => 10000, 'reserved_cents' => 10000, 'available_cents' => 0], 'RESERVATION_TOTAL_MISMATCH');
echo "MYSQL_CONCURRENT_RESERVATION_PASS\n";
$deposits = race('recharge', (int) $finance->id, $a);
must($deposits[0]['entry'] === $deposits[1]['entry'], 'DOUBLE_RECHARGE');
must(DB::table('b2b_wallet_entries')->where('kind', 'recharge')->count() === 2, 'DOUBLE_RECHARGE_ROWS');
must($wallet->summary($sales, $b->id)['balances'] === ['posted_cents' => 20000, 'reserved_cents' => 20000, 'available_cents' => 0], 'RECHARGE_TOTAL_MISMATCH');
echo "MYSQL_CONCURRENT_RECHARGE_PASS\n";
$id = (int) $result[0]['id'];
$row = DB::table('b2b_wallet_orders')->where('id', $id)->first();
$o = Order::findOrFail($row->order_id);
$wh = Warehouse::where('code', 'US-LA')->firstOrFail();
$s = $o->shipment()->create(['warehouse_id' => $wh->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'FIXTURE-MYSQL-RACE', 'shipped_at' => now()]);
$s->billingEvidence()->create(['actual_cost' => '19.67', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus', 'billed_at' => now()]);
$settlements = race('settle', 0, $id);
$expected = ['posted_cents' => 10433, 'reserved_cents' => 10000, 'available_cents' => 433];
must($settlements[0] === $expected && $settlements[1] === $expected,'SETTLEMENT_MISMATCH');
must(DB::table('b2b_wallet_entries')->where('kind','shipment_charge')->count() === 1,'DOUBLE_DEBIT');
must(DB::table('b2b_wallet_packages')->count() === 1,'DUPLICATE_PACKAGE');
echo "MYSQL_CONCURRENT_SETTLEMENT_PASS\n";
