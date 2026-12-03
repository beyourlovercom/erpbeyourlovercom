<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$root=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
$database=realpath((string)getenv('DB_DATABASE'));
if(getenv('APP_ENV')!=='testing'||getenv('BYL_E2E_DISPOSABLE')!=='true'||getenv('ERP_LOCAL_ADMIN_BYPASS')!=='false'||getenv('DB_CONNECTION')!=='sqlite'||!$root||$database!==realpath($root.'/database/e2e.sqlite')||!$database)exit(90);
require dirname(__DIR__,3).'/vendor/autoload.php';
$app=require dirname(__DIR__,3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if(!$app->environment('testing')||config('database.default')!=='sqlite'||realpath(config('database.connections.sqlite.database'))!==$database||config('erp_local.admin_bypass.enabled')!==false||$app->configurationIsCached())exit(91);
if(DB::table('b2b_price_revisions')->count()!==0)exit(92);
$pw=(string)getenv('BYL_E2E_ACTIVE_PASSWORD');
if(strlen($pw)<24)exit(93);
DB::transaction(function()use($pw){
    $admin=User::query()->whereHas('roles',fn($q)=>$q->where('key','super_admin'))->sole();
    $admin->forceFill(['email'=>'admin@local.test','password'=>Hash::make('password')])->save();
    foreach(['b2b-sales@local.test'=>['module.b2b'],'b2b-ops@local.test'=>['dashboard.view','orders.view','b2b.partner.view','b2b.partner.operate']] as $email=>$keys){
        $role=Role::query()->create(['key'=>'e2e-'.str_replace('@local.test','',$email),'label'=>'Synthetic B2B role']);
        foreach($keys as $key)$role->permissions()->attach(Permission::query()->firstOrCreate(['key'=>$key],['label'=>$key]));
        $user=User::query()->create(['email'=>$email,'name'=>$email,'password'=>Hash::make($pw),'is_active'=>true]);
        $user->roles()->attach($role);
    }
    Product::query()->create(['sku'=>'UAT-B2B-SECOND','name'=>'Synthetic second B2B product','brand'=>'UAT only','is_active'=>true]);
    $product=Product::query()->create(['sku'=>'UAT-B2B-SF036C','name'=>'Synthetic B2B test product','brand'=>'UAT only','is_active'=>true]);
    $root=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
    if(realpath(storage_path())===realpath($root.'/storage') && is_dir($root.'/storage/app/private')){
        $image=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==');
        $path='products/'.$product->id.'/b2b-fixture.png';
        \Illuminate\Support\Facades\Storage::disk('local')->put($path,$image);
        \App\Modules\Products\Infrastructure\Models\ProductMedia::query()->create(['product_id'=>$product->id,'provider'=>'erp_manual','connection_key'=>'local','provider_media_key'=>'e2e-fixture','source_url'=>'local://fixture','storage_path'=>$path,'mime_type'=>'image/png','size_bytes'=>strlen($image),'sha256'=>hash('sha256',$image),'position'=>1,'is_primary'=>true]);
    }
});
echo "B2B_SYNTHETIC_PROVISION_PASS\n";
