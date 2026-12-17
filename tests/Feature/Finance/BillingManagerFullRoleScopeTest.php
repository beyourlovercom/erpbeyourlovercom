<?php
namespace Tests\Feature\Finance;

use App\Models\{Permission,Role,User};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class BillingManagerFullRoleScopeTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $roleKey, bool $active=true, string $mode='role'):User
    {
        $role=Role::firstOrCreate(['key'=>$roleKey],['label'=>$roleKey]);
        $u=User::factory()->create(['is_active'=>$active,'permission_mode'=>$mode]);
        $u->roles()->attach($role);
        return $u;
    }
    private function site(string $code, bool $enabled=true):Warehouse
    {
        return Warehouse::firstOrCreate(['code'=>$code],['slug'=>strtolower($code),'name'=>$code,'type'=>'warehouse','is_active'=>$enabled,'country_code'=>'US']);
    }
    public function test_all_three_roles_can_act_on_factory_and_active_extra_warehouses_without_expanding_finance():void
    {
        $this->withoutVite();Storage::fake('billing_originals');
        config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $f=$this->site('FACTORY');$extra=$this->site('EXTRA-OPS');$retired=$this->site('RETIRED-OPS',false);
        foreach(['role_preset_logistics','role_preset_operations','role_preset_administrator'] as $i=>$role){
            $u=$this->staff($role,true,$i===1?'custom':'role');
            $month='2026-0'.($i+1);$root='/accounting/billing-manager';
            $this->actingAs($u)->get($root.'?month='.$month)->assertOk()->assertInertia(
                fn(Assert $p)=>$p->component('Finance/BillingManager')->where('warehouses',fn ($items)=>collect($items)->contains(fn($w)=>$w['code']==='FACTORY'&&$w['canUpload'])
                        && collect($items)->contains(fn($w)=>$w['code']==='EXTRA-OPS'&&$w['canOriginal']&&$w['canUpload'])
                        && !collect($items)->contains(fn($w)=>$w['code']==='RETIRED-OPS'))->where('canReview',true)->where('canTrends',false)
            );
            $this->get($root.'/'.$retired->id.'/'.$month)->assertNotFound();
            $this->get($root.'/warehouse-trends')->assertForbidden();
            foreach([$f,$extra] as $w){
                $url=$root.'/'.$w->id.'/'.$month;
                $this->get($url)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('canUpload',true)->where('canReview',true)->where('canVerifyFees',false));
                $post=['bill'=>UploadedFile::fake()->createWithContent('warehouse-fixture.csv',"fee,amount\nshipping,".(10+$i)."\n"),'generation'=>0,'request_id'=>(string)Str::uuid(),'currency'=>'USD'];
                $ver=$this->postJson($url.'/upload',$post)->assertOk()->assertJsonPath('generation',1)->json('id');
                $this->get($url.'/original/'.$ver)->assertOk()->assertDownload('warehouse-fixture.csv');
                $this->postJson($url.'/approve',['version_id'=>$ver,'generation'=>1])->assertOk();
                $this->postJson($url.'/verify-fees',[])->assertForbidden();
            }
        }
        $this->assertDatabaseCount('warehouse_monthly_bills',6);
        $this->assertDatabaseCount('shipment_carrier_billing',0);
        $this->assertDatabaseCount('logistics_cost_snapshots',0);
    }

    public function test_scope_does_not_grant_other_roles_external_users_or_disabled_accounts():void
    {
        $this->withoutVite();config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $this->site('FACTORY');$extra=$this->site('EXTRA-OPS');
        $readonly=$this->staff('test-existing-review');
        $role=$readonly->roles()->first();
        foreach(['billing.review','accounting.view','analysis.view'] as $permission)
            $role->permissions()->attach(Permission::firstOrCreate(['key'=>$permission],['label'=>$permission]));
        $url='/accounting/billing-manager/'.$extra->id.'/2026-01';
        $this->actingAs($readonly)->get($url)->assertNotFound();
        $this->getJson($url.'/fee-preview')->assertNotFound();
        $this->actingAs($this->staff('role_preset_kol_specialist'))->getJson('/accounting/billing-manager')->assertForbidden();
        $dual=$this->staff('role_preset_logistics');
        $ext=Role::firstOrCreate(['key'=>'dealer_external'],['label'=>'dealer_external']);
        $dual->roles()->attach($ext);
        $this->actingAs($dual)->getJson('/accounting/billing-manager')->assertForbidden();
        $this->actingAs($this->staff('role_preset_administrator',false))->getJson('/accounting/billing-manager')->assertStatus(302);
        config(['billing_manager.enabled'=>false]);
        $this->actingAs($this->staff('role_preset_operations'))->getJson('/accounting/billing-manager')->assertNotFound();
    }
}
