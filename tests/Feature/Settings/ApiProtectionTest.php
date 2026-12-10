<?php

namespace Tests\Feature\Settings;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ApiProtectionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role=Role::firstOrCreate(['key'=>'api-protection-test'],['label'=>'API protection test']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key'=>'system.permissions.manage'],['label'=>'Manage'])->id,Permission::firstOrCreate(['key'=>'sync.operate'],['label'=>'Sync'])->id]);
        $user=User::factory()->create(['password'=>Hash::make('test-login-password')]);
        $user->roles()->sync([$role->id]);
        return $user->fresh();
    }

    private function seedConnection(): WarehouseOpenApiConnection
    {
        return WarehouseOpenApiConnection::create(['warehouse_id'=>Warehouse::where('code','US-SM')->firstOrFail()->id,'provider'=>'xlwms','app_key_encrypted'=>'SYNTHETIC_OLD_KEY','app_secret_encrypted'=>'SYNTHETIC_OLD_SECRET','oms_warehouse_code'=>'US-SM']);
    }

    public function test_locked_inventory_does_not_disclose_secrets_and_legacy_save_is_denied(): void
    {
        $owner=$this->admin();
        $this->seedConnection();
        config(['api_protection.test_enforce'=>true,'services.woocommerce.consumer_secret'=>'TEST_NEVER_RENDER_SECRET']);
        $this->actingAs($owner)->get('/setting/api')->assertOk()->assertDontSee('TEST_NEVER_RENDER_SECRET')->assertDontSee('SYNTHETIC_OLD_SECRET')->assertInertia(fn(Assert $p)=>$p->component('Settings/ApiProtection')->where('owner',false)->where('provisioned',false));
        $this->put('/sync/wpapi/connection',['site_url'=>'https://example.test'])->assertForbidden();
        $this->postJson('/setting/api/unlock',['scope'=>'andy-core','password'=>'test-login-password','unlock_password'=>'fake-unlock','confirm'=>true])->assertForbidden();
    }

    public function test_exact_owner_double_reauth_and_one_use_grant(): void
    {
        $owner=$this->admin();$other=$this->admin();$row=$this->seedConnection();
        config(['api_protection.test_enforce'=>true,'api_protection.owner_id'=>$owner->id,'api_protection.owner_email_sha256'=>hash('sha256',strtolower($owner->email)),'api_protection.unlock_hash'=>Hash::make('test-unlock-password')]);
        $path='/setting/api/warehouse/'.$row->id;
        $unlock=['scope'=>'warehouse-'.$row->id,'password'=>'test-login-password','unlock_password'=>'test-unlock-password','confirm'=>true];
        $update=['app_key'=>'SYNTHETIC_NEW_KEY','app_secret'=>'SYNTHETIC_NEW_SECRET','confirm'=>true];
        $this->actingAs($other)->postJson('/setting/api/unlock',$unlock)->assertForbidden();
        $this->actingAs($owner)->putJson($path,$update)->assertForbidden();
        $this->postJson('/setting/api/unlock',[...$unlock,'unlock_password'=>'incorrect'])->assertForbidden();
        $this->postJson('/setting/api/unlock',$unlock)->assertOk()->assertJson(['unlocked'=>true]);
        $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
        $this->putJson('/setting/api/andy-core',$update)->assertForbidden();
        $this->putJson($path,$update)->assertOk()->assertJson(['locked'=>true]);
        self::assertSame('SYNTHETIC_NEW_SECRET',$row->fresh()->app_secret_encrypted);
        self::assertNotSame('SYNTHETIC_NEW_SECRET',DB::table('warehouse_openapi_connections')->where('id',$row->id)->value('app_secret_encrypted'));
        $this->putJson($path,$update)->assertForbidden();
    }

    public function test_owner_initializes_and_rotates_sealed_woo_credentials_once(): void
    {
        $owner=$this->admin();
        $dir=sys_get_temp_dir().'/api-owner-vault-'.bin2hex(random_bytes(6));mkdir($dir,0700);
        $path=$dir.'/api-protection.enc';
        try{
            config(['api_protection.test_enforce'=>true,'api_protection.owner_id'=>$owner->id,'api_protection.owner_email_sha256'=>hash('sha256',strtolower($owner->email)),
                'services.woocommerce.url'=>'https://shop.test','services.woocommerce.consumer_key'=>'SYNTHETIC_OLD_KEY','services.woocommerce.consumer_secret'=>'SYNTHETIC_OLD_SECRET']);
            $v=app(\App\Modules\Shell\Application\ApiConfigVault::class);$v->seal($path);
            config(['api_protection.vault_path'=>$path]);$v->apply();
            $this->actingAs($owner)->postJson('/setting/api/initialize',['password'=>'test-login-password','unlock_password'=>'test-unlock-password','unlock_password_confirmation'=>'test-unlock-password','confirm'=>true])->assertOk();
            $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
            $this->postJson('/setting/api/unlock',['scope'=>'woo','password'=>'test-login-password','unlock_password'=>'test-unlock-password','confirm'=>true])->assertOk();
            $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
            $update=['values'=>['services.woocommerce.consumer_key'=>'SYNTHETIC_ROTATED_KEY','services.woocommerce.consumer_secret'=>'SYNTHETIC_ROTATED_SECRET'],'confirm'=>true];
            $this->putJson('/setting/api/environment/woo',['values'=>['services.woocommerce.url'=>'https://wrong.test'],'confirm'=>true])->assertStatus(409);
            $this->putJson('/setting/api/environment/woo',$update)->assertOk()->assertJson(['locked'=>true]);
            self::assertSame('https://shop.test',config('services.woocommerce.url'));
            self::assertSame('SYNTHETIC_ROTATED_SECRET',config('services.woocommerce.consumer_secret'));
            $this->putJson('/setting/api/environment/woo',$update)->assertForbidden();
        }finally{@unlink($path);@unlink($path.'.lock');@rmdir($dir);}
    }

    public function test_model_configuration_changes_are_denied_but_health_metadata_can_update(): void
    {
        $row=$this->seedConnection();
        config(['api_protection.test_enforce'=>true]);
        $row->update(['last_verified_at'=>now()]);
        self::assertNotNull($row->fresh()->last_verified_at);
        $this->expectException(\DomainException::class);
        $row->update(['app_secret_encrypted'=>'SYNTHETIC_FORBIDDEN']);
    }
}
