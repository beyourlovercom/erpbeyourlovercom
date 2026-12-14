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
        $this->postJson('/setting/api/unlock',['scope'=>'andy-core','confirm'=>true])->assertForbidden();
    }

    public function test_exact_owner_click_and_one_use_grant(): void
    {
        $owner=$this->admin();$other=$this->admin();$row=$this->seedConnection();
        config(['api_protection.test_enforce'=>true,'api_protection.owner_id'=>$owner->id,'api_protection.owner_email_sha256'=>hash('sha256',strtolower($owner->email))]);
        $path='/setting/api/warehouse/'.$row->id;
        $unlock=['scope'=>'warehouse-'.$row->id,'confirm'=>true];
        $update=['app_key'=>'SYNTHETIC_NEW_KEY','app_secret'=>'SYNTHETIC_NEW_SECRET','confirm'=>true];
        $this->actingAs($other)->postJson('/setting/api/unlock',$unlock)->assertForbidden();
        $this->actingAs($owner)->putJson($path,$update)->assertForbidden();
        $this->postJson('/setting/api/unlock',[...$unlock,'confirm'=>false])->assertStatus(422);
        $this->postJson('/setting/api/unlock',$unlock)->assertOk()->assertJson(['unlocked'=>true]);
        $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
        $this->putJson('/setting/api/andy-core',$update)->assertForbidden();
        $this->putJson($path,$update)->assertOk()->assertJson(['locked'=>true]);
        self::assertSame('SYNTHETIC_NEW_SECRET',$row->fresh()->app_secret_encrypted);
        self::assertNotSame('SYNTHETIC_NEW_SECRET',DB::table('warehouse_openapi_connections')->where('id',$row->id)->value('app_secret_encrypted'));
        $this->putJson($path,$update)->assertForbidden();
    }

    public function test_owner_click_rotates_sealed_woo_credentials_once_without_legacy_password(): void
    {
        $owner=$this->admin();
        $dir=sys_get_temp_dir().'/api-owner-vault-'.bin2hex(random_bytes(6));mkdir($dir,0700);
        $path=$dir.'/api-protection.enc';
        try{
            config(['api_protection.test_enforce'=>true,'api_protection.owner_id'=>$owner->id,'api_protection.owner_email_sha256'=>hash('sha256',strtolower($owner->email)),
                'services.woocommerce.url'=>'https://shop.test','services.woocommerce.consumer_key'=>'SYNTHETIC_OLD_KEY','services.woocommerce.consumer_secret'=>'SYNTHETIC_OLD_SECRET']);
            $v=app(\App\Modules\Shell\Application\ApiConfigVault::class);$v->seal($path);
            config(['api_protection.vault_path'=>$path]);$v->apply();
            $this->actingAs($owner);
            $this->postJson('/setting/api/unlock',['scope'=>'woo','confirm'=>true])->assertOk();
            $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
            $update=['values'=>['services.woocommerce.consumer_key'=>'SYNTHETIC_ROTATED_KEY','services.woocommerce.consumer_secret'=>'SYNTHETIC_ROTATED_SECRET'],'confirm'=>true];
            $this->putJson('/setting/api/environment/woo',['values'=>['services.woocommerce.url'=>'https://wrong.test'],'confirm'=>true])->assertStatus(409);
            $this->putJson('/setting/api/environment/woo',$update)->assertOk()->assertJson(['locked'=>true]);
            self::assertSame('https://shop.test',config('services.woocommerce.url'));
            self::assertSame('SYNTHETIC_ROTATED_SECRET',config('services.woocommerce.consumer_secret'));
            $this->putJson('/setting/api/environment/woo',$update)->assertForbidden();
        }finally{@unlink($path);@unlink($path.'.lock');@rmdir($dir);}
    }

    public function test_wordpress_rest_uses_owner_vault_and_fixed_author_and_only_read_test(): void
    {
        $owner=$this->admin();$other=$this->admin();
        $dir=sys_get_temp_dir().'/api-wp-rest-vault-'.bin2hex(random_bytes(6));mkdir($dir,0700);
        $path=$dir.'/api-protection.enc';
        try{
            config(['api_protection.test_enforce'=>true,'api_protection.owner_id'=>$owner->id,'api_protection.owner_email_sha256'=>hash('sha256',strtolower($owner->email)),
                'blog_publishing.enabled'=>false,'services.woocommerce.consumer_secret'=>'SYNTHETIC_KEEP_WOO']);
            $v=app(\App\Modules\Shell\Application\ApiConfigVault::class);$v->seal($path);
            config(['api_protection.vault_path'=>$path]);$v->apply();
            $this->actingAs($owner);
            $secret='SyntheticOnly12345678901';
            self::assertSame(24,strlen($secret));
            $update=['values'=>['blog_publishing.native_username'=>'Andy','blog_publishing.native_application_password'=>$secret],'confirm'=>true,'allow_admin'=>true];
            $endpoint='/setting/api/environment/wordpress-rest';
            $this->putJson($endpoint,$update)->assertForbidden();
            $unlock=['scope'=>'wordpress-rest','confirm'=>true];
            $this->postJson('/setting/api/unlock',$unlock)->assertOk();
            $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
            $this->putJson($endpoint,['values'=>[...$update['values'],'blog_publishing.native_url'=>'https://wrong.test'],'confirm'=>true])->assertStatus(422);
            $this->putJson($endpoint,$update)->assertOk()->assertJson(['saved'=>true,'locked'=>true])->assertDontSee($secret);
            self::assertStringNotContainsString($secret,file_get_contents($path));
            // Legacy releases reject unknown keys in config, but preserve other top-level sections.
            $sealed=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(file_get_contents($path)),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame([],array_filter(array_keys($sealed['config']),fn($key)=>str_starts_with($key,'blog_publishing.')));
            self::assertSame($secret,$sealed['wordpress_rest']['blog_publishing.native_application_password']);
            $v->apply();
            self::assertSame('ready',config('api_protection.vault_status'));

            self::assertSame('https://www.beyourlover.com',config('blog_publishing.native_url'));
            self::assertSame(7,(int)config('blog_publishing.author_id'));
            self::assertSame('native',config('blog_publishing.driver'));
            self::assertSame('1',config('blog_publishing.native_allow_admin'));
            self::assertFalse(config('blog_publishing.enabled'));
            self::assertSame('SYNTHETIC_KEEP_WOO',config('services.woocommerce.consumer_secret'));
            $this->putJson($endpoint,$update)->assertForbidden();
            $this->get('/setting/api')->assertOk()->assertSee('WordPress REST API')->assertDontSee($secret);
            \Illuminate\Support\Facades\Http::preventStrayRequests();
            \Illuminate\Support\Facades\Http::fake(function(\Illuminate\Http\Client\Request $r) {
                self::assertSame('www.beyourlover.com',parse_url($r->url(),PHP_URL_HOST));
                self::assertContains($r->method(),['GET','OPTIONS']);
                $p=parse_url($r->url(),PHP_URL_PATH);
                return match($p){
                    '/wp-json/wp/v2/users/me'=>\Illuminate\Support\Facades\Http::response(['id'=>7,'capabilities'=>array_fill_keys(['edit_posts','edit_others_posts','read_private_posts','publish_posts','upload_files','rank_math_onpage_general','manage_options'],true)]),
                    '/wp-json/wp/v2/posts'=>\Illuminate\Support\Facades\Http::response([['id'=>1,'author'=>7]]),
                    '/wp-json/rankmath/v1/updateMeta'=>\Illuminate\Support\Facades\Http::response(['methods'=>['POST']]),
                    '/wp-json/wp-abilities/v1/abilities/rank-math/get-post-seo-meta'=>\Illuminate\Support\Facades\Http::response(['name'=>'rank-math/get-post-seo-meta']),
                    default=>throw new \RuntimeException('Unexpected fixture request'),
                };
            });
            $this->postJson('/setting/api/wordpress-rest/test')->assertOk()->assertJson(['authenticated'=>true,'actor_id'=>7,'author_id'=>7,'seo_ready'=>true,'write_performed'=>false])->assertDontSee($secret);
            $this->actingAs($other)->postJson('/setting/api/wordpress-rest/test')->assertForbidden();
            \Illuminate\Support\Facades\Http::assertSentCount(4);
        }finally{@unlink($path);@unlink($path.'.lock');@rmdir($dir);}
    }

    public function test_click_grant_expires_and_is_bound_to_session_and_owner_pin(): void
    {
        $owner=$this->admin();$row=$this->seedConnection();
        config(['api_protection.test_enforce'=>true,'api_protection.owner_id'=>$owner->id,'api_protection.owner_email_sha256'=>hash('sha256',strtolower($owner->email))]);
        $path='/setting/api/warehouse/'.$row->id;
        $unlock=['scope'=>'warehouse-'.$row->id,'confirm'=>true];
        $update=['app_key'=>'SYNTHETIC_NEW_KEY','app_secret'=>'SYNTHETIC_NEW_SECRET','confirm'=>true];
        $this->actingAs($owner)->postJson('/setting/api/unlock',$unlock)->assertOk();
        $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
        $this->travel(11)->minutes();
        $this->putJson($path,$update)->assertForbidden();
        $this->travelBack();
        $this->postJson('/setting/api/unlock',$unlock)->assertOk();
        // A newly authenticated session cannot consume a grant from a different session.
        $this->withCookie(config('session.cookie'),str_repeat('x',40));
        $this->putJson($path,$update)->assertForbidden();
        config(['api_protection.owner_email_sha256'=>str_repeat('a',64)]);
        $this->postJson('/setting/api/unlock',$unlock)->assertForbidden();
        self::assertSame('SYNTHETIC_OLD_SECRET',$row->fresh()->app_secret_encrypted);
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
