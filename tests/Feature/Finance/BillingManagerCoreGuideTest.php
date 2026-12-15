<?php
namespace Tests\Feature\Finance;
use App\Models\{Permission,Role,User};
use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BillingManagerCoreGuideTest extends TestCase
{
    use RefreshDatabase;
    public function test_guide_dry_run_publish_repeat_and_edited_protection():void{
        $role=Role::create(['key'=>'guide-test','label'=>'Guide']);
        $role->permissions()->attach(Permission::firstOrCreate(['key'=>'guides.manage'],['label'=>'Guides']));
        $u=User::factory()->create(['is_active'=>true]);$u->roles()->attach($role);
        $args=['--actor-id'=>(string)$u->id];
        $this->artisan('guides:import-billing-manager-core-manual',$args)->assertExitCode(0);
        self::assertSame(0,GuideArticle::where('slug','billing-manager-core-v13')->count());
        $this->artisan('guides:import-billing-manager-core-manual',$args+['--apply'=>true])->assertExitCode(0);
        $g=GuideArticle::where('slug','billing-manager-core-v13')->firstOrFail();
        self::assertSame('published',$g->status);
        $this->artisan('guides:import-billing-manager-core-manual',$args+['--apply'=>true])->assertExitCode(0);
        self::assertSame(1,GuideArticle::where('slug','billing-manager-core-v13')->count());
        $g->forceFill(['markdown_body'=>'manual human edit'])->save();
        $this->artisan('guides:import-billing-manager-core-manual',$args+['--apply'=>true])->assertExitCode(1);
        self::assertSame('manual human edit',$g->fresh()->markdown_body);
        $this->withoutVite();config(['billing_manager.enabled'=>true]);
        $this->actingAs($u)->getJson('/guides/help/billing-manager-core-v13')->assertForbidden();
        $operatorRole=Role::create(['key'=>'guide-bm-operator','label'=>'Operator']);
        $operatorRole->permissions()->attach(Permission::firstOrCreate(['key'=>'billing.domestic'],['label'=>'Domestic']));
        $operator=User::factory()->create(['is_active'=>true]);$operator->roles()->attach($operatorRole);
        $this->actingAs($operator)->get('/guides/help/billing-manager-core-v13')->assertOk();
        config(['billing_manager.enabled'=>false]);
        $this->getJson('/guides/help/billing-manager-core-v13')->assertNotFound();
    }
}
