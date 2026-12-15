<?php
namespace Tests\Feature\Finance;
use App\Models\{Permission,Role,User};
use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class LogisticsCostGuideTest extends TestCase
{
    use RefreshDatabase;
    public function test_guide_dry_run_publish_repeat_and_edited_protection():void{
        $role=Role::create(['key'=>'guide-test','label'=>'Guide']);
        $role->permissions()->attach(Permission::firstOrCreate(['key'=>'guides.manage'],['label'=>'Guides']));
        $u=User::factory()->create(['is_active'=>true]);$u->roles()->attach($role);
        $args=['--actor-id'=>(string)$u->id];
        $this->artisan('guides:import-logistics-cost-control-manual',$args)->assertExitCode(0);
        self::assertSame(0,GuideArticle::where('slug','logistics-cost-control-v12')->count());
        $this->artisan('guides:import-logistics-cost-control-manual',$args+['--apply'=>true])->assertExitCode(0);
        $g=GuideArticle::where('slug','logistics-cost-control-v12')->firstOrFail();
        self::assertSame('published',$g->status);
        $this->artisan('guides:import-logistics-cost-control-manual',$args+['--apply'=>true])->assertExitCode(0);
        self::assertSame(1,GuideArticle::where('slug','logistics-cost-control-v12')->count());
        $g->forceFill(['markdown_body'=>'manual human edit'])->save();
        $this->artisan('guides:import-logistics-cost-control-manual',$args+['--apply'=>true])->assertExitCode(1);
        self::assertSame('manual human edit',$g->fresh()->markdown_body);
    }
}
