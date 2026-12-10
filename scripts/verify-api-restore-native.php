<?php

// Synthetic-only native integration test. Refuses any non-disposable database.
use Illuminate\Foundation\Application;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use App\Modules\Backup\Application\DatabaseDumpAdapter;
use App\Modules\Backup\Infrastructure\MysqlDatabaseRestorer;

$root = realpath((string) getenv('API_RESTORE_TEST_ROOT'));
$code = realpath((string) getenv('API_RESTORE_TEST_CODE'));
$vendor = realpath((string) getenv('API_RESTORE_TEST_VENDOR'));
$port = (int) getenv('API_RESTORE_TEST_PORT');
$password = (string) getenv('API_RESTORE_TEST_PASSWORD');
$bin = realpath((string) getenv('API_RESTORE_TEST_MYSQL_BIN'));
function check(bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); }
function norm(string $path): string { return strtolower(rtrim(str_replace(chr(92), '/', $path), '/')); }

check($root !== false && str_starts_with(basename($root), 'api-restore-test-') && is_file($root.'/synthetic-only'), 'test_root');
check($code !== false && $vendor !== false && $bin !== false && $port >= 40000 && $port <= 59999 && strlen($password) >= 24, 'test_parameters');
require $vendor.'/autoload.php';
foreach ([
    'app/Modules/Backup/Application/RestoreFailure.php',
    'app/Modules/Shell/Application/ApiProtection.php',
    'app/Modules/Backup/Application/ApiCredentialRestoreProtection.php',
    'app/Modules/Backup/Application/DatabaseDumpAdapter.php',
    'app/Modules/Backup/Infrastructure/MysqlDatabaseRestorer.php',
] as $path) require_once $code.'/'.$path;

$pdo = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$identity = $pdo->query('SELECT @@datadir AS data_dir, @@port AS port, @@bind_address AS bind_address')->fetch(PDO::FETCH_ASSOC);
check(norm((string) realpath($identity['data_dir'])) === norm((string) realpath($root.'/mysql-data')) && (int) $identity['port'] === $port && $identity['bind_address'] === '127.0.0.1', 'test_server_identity');
$names = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
check(array_diff($names,['information_schema','mysql','performance_schema','sys']) === [], 'test_database_not_empty');

$app = new Application($root);
$app->instance('env','testing');
$app->instance('config',new Repository(['api_protection'=>['test_enforce'=>true], 'database'=>['default'=>'mysql'], 'backup'=>['tooling'=>[
    'mysql'=>$bin.'/mysql'.(PHP_OS_FAMILY==='Windows'?'.exe':''),
    'mysqldump'=>$bin.'/mysqldump'.(PHP_OS_FAMILY==='Windows'?'.exe':''),
]]]));
Facade::setFacadeApplication($app);
$capsule = new Manager($app);
$capsule->setAsGlobal();
$app->instance('db',$capsule->getDatabaseManager());
$app->bind('db.schema',fn($a)=>$a['db']->connection()->getSchemaBuilder());
foreach (['api_source','api_existing','api_empty'] as $name) {
    $pdo->exec('CREATE DATABASE '.$name);
    $capsule->addConnection(['driver'=>'mysql','host'=>'127.0.0.1','port'=>$port,'database'=>$name,'username'=>'root','password'=>$password,'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>''],$name);
}
function selectDb(string $name): void {
    config(['database.default'=>$name]);
    DB::setDefaultConnection($name);
    Facade::clearResolvedInstance('db.schema');
}
function fixture(string $name,int $warehouseId,string $tag): void {
    selectDb($name);
    DB::statement('CREATE TABLE warehouses (id BIGINT UNSIGNED PRIMARY KEY, code VARCHAR(32) NOT NULL UNIQUE)');
    DB::statement('CREATE TABLE wordpress_connector_settings (id BIGINT UNSIGNED PRIMARY KEY, shared_secret TEXT NOT NULL)');
    DB::statement('CREATE TABLE warehouse_openapi_connections (id BIGINT UNSIGNED PRIMARY KEY, warehouse_id BIGINT UNSIGNED NOT NULL, provider VARCHAR(32), app_key_encrypted TEXT, app_secret_encrypted TEXT, FOREIGN KEY (warehouse_id) REFERENCES warehouses(id))');
    DB::statement('CREATE TABLE orders (id BIGINT UNSIGNED PRIMARY KEY, note VARCHAR(255))');
    DB::table('warehouses')->insert(['id'=>$warehouseId,'code'=>'US-SM']);
    DB::table('wordpress_connector_settings')->insert(['id'=>1,'shared_secret'=>$tag.'_WP_CIPHERTEXT']);
    DB::table('warehouse_openapi_connections')->insert(['id'=>4,'warehouse_id'=>$warehouseId,'provider'=>'xlwms','app_key_encrypted'=>$tag.'_KEY_CIPHERTEXT','app_secret_encrypted'=>$tag.'_SECRET_CIPHERTEXT']);
    DB::table('orders')->insert(['id'=>1,'note'=>$tag.'_BUSINESS']);
}
fixture('api_source',11,'SOURCE');
(new DatabaseDumpAdapter)->dump($root.'/source.sql.gz');
fixture('api_existing',22,'TARGET');
(new DatabaseDumpAdapter)->dump($root.'/target-snapshot.sql.gz');
$restorer = new MysqlDatabaseRestorer;
$restorer->restore($root.'/source.sql.gz');
check(DB::table('orders')->value('note')==='SOURCE_BUSINESS','business_data');
check(DB::table('wordpress_connector_settings')->value('shared_secret')==='TARGET_WP_CIPHERTEXT','target_wordpress');
check(DB::table('warehouse_openapi_connections')->value('app_secret_encrypted')==='TARGET_SECRET_CIPHERTEXT','target_warehouse');
check((int) DB::table('warehouse_openapi_connections')->value('warehouse_id')===11,'warehouse_id_remapped');
$restorer->restoreVerifiedRollback($root.'/target-snapshot.sql.gz');
check(DB::table('orders')->value('note')==='TARGET_BUSINESS' && (int) DB::table('warehouse_openapi_connections')->value('warehouse_id')===22,'verified_same_target_rollback');
selectDb('api_empty');
$restorer->restore($root.'/source.sql.gz');
check(DB::table('orders')->value('note')==='SOURCE_BUSINESS','first_import_business_data');
check(DB::table('wordpress_connector_settings')->count()===0 && DB::table('warehouse_openapi_connections')->count()===0,'first_import_credentials_absent');
check(glob($root.'/database-api-isolated-*.sql.gz')===[],'temporary_sql_cleanup');
echo json_encode(['platform'=>PHP_OS_FAMILY,'native_mysql'=>true,'existing_target_preserved'=>true,'warehouse_identity_remapped'=>true,'first_import_isolated'=>true,'verified_rollback'=>true,'business_data_preserved'=>true,'temporary_sql_cleanup'=>true],JSON_THROW_ON_ERROR).PHP_EOL;
