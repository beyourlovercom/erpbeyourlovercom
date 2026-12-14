<?php

namespace Tests\Feature\Guides;

use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class GuidesKnowledgeBaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // HTTP feature assertions do not require a frontend bundle; browser UAT verifies the real build.
        $this->withoutVite();
    }

    public function test_viewer_sees_only_published_guides_and_h2_toc_is_generated(): void
    {
        $viewer = $this->userWith(['guides.view']);
        $published = GuideArticle::create([
            'slug' => 'shipping-guide', 'content_type' => 'tutorial', 'title' => 'Shipping Guide',
            'summary' => 'Published', 'markdown_body' => "# Shipping\n\n## First Step\nText\n\n## First Step\nMore\n<script>alert(1)</script>",
            'status' => 'published', 'published_at' => now(), 'created_by' => $viewer->id, 'updated_by' => $viewer->id,
        ]);
        GuideArticle::create([
            'slug' => 'draft-guide', 'content_type' => 'manual', 'title' => 'Draft Guide',
            'markdown_body' => '# Draft', 'status' => 'draft', 'created_by' => $viewer->id, 'updated_by' => $viewer->id,
        ]);

        $this->actingAs($viewer)->get('/guides')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Guides/Index')->has('guides', 1)->where('guides.0.slug', 'shipping-guide')->where('canManage', false));
        $this->actingAs($viewer)->get('/guides/draft-guide')->assertNotFound();
        $this->actingAs($viewer)->get('/guides/'.$published->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Guides/Show')
            ->where('toc.0.id', 'first-step')->where('toc.0.label', 'First Step')
            ->where('toc.1.id', 'first-step-2')
            ->where('html', fn (string $html): bool => str_contains($html, '<h2 id="first-step">') && ! str_contains($html, '<script>')));
    }

    public function test_video_and_manual_routes_filter_canonical_guide_records(): void
    {
        $viewer = $this->userWith(['guides.view']);
        foreach ([['video-one','video'], ['manual-one','manual'], ['tutorial-one','tutorial']] as [$slug, $type]) {
            GuideArticle::create(['slug'=>$slug,'content_type'=>$type,'title'=>$slug,'markdown_body'=>'# Body','status'=>'published','published_at'=>now(),'created_by'=>$viewer->id,'updated_by'=>$viewer->id]);
        }
        $this->actingAs($viewer)->get('/guides/videos')->assertOk()->assertInertia(fn (Assert $p) => $p->has('guides', 1)->where('guides.0.content_type','video'));
        $this->actingAs($viewer)->get('/guides/manuals')->assertOk()->assertInertia(fn (Assert $p) => $p->has('guides', 1)->where('guides.0.content_type','manual'));
    }

    public function test_tracking_manual_is_audited_preview_first_idempotent_and_contextual(): void
    {
        $manager = $this->userWith(['guides.manage','guides.view']);
        $viewer = $this->userWith(['orders.view']);
        $args = ['--actor-id'=>$manager->id];
        $this->artisan('guides:import-tracking-manual', ['--actor-id'=>$viewer->id,'--apply'=>true])->assertFailed();
        $this->artisan('guides:import-tracking-manual', $args)->assertSuccessful();
        $this->assertDatabaseMissing('guide_articles', ['slug'=>'tracking-center-v1']);
        $this->artisan('guides:import-tracking-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseHas('audit_records', ['action'=>'guide.published']);
        $this->artisan('guides:import-tracking-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseCount('guide_articles', 1);
        $this->actingAs($viewer)->get('/guides/help/tracking-center-v1')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Guides/Show')->where('guide.status', 'published')
            ->where('html', fn (string $html): bool => str_contains($html, '复制完整号码')
                && str_contains($html, '/assets/guides/tracking-center-v1-detail.png')));
        $this->get('/guides/manuals')->assertForbidden();
        $this->actingAs($this->userWith(['inventory.view']))->get('/guides/help/tracking-center-v1')->assertForbidden();
        $guide = GuideArticle::where('slug','tracking-center-v1')->sole();
        $guide->update(['markdown_body'=>'Protected edit']);
        $this->artisan('guides:import-tracking-manual', $args+['--apply'=>true])->assertFailed();
        $this->assertSame('Protected edit',$guide->fresh()->markdown_body);
    }

    public function test_restock_gap_manual_is_audited_preview_first_idempotent_and_contextual(): void
    {
        $manager = $this->userWith(['guides.manage','guides.view']);
        $viewer = $this->userWith(['inventory.view']);
        $args = ['--actor-id'=>$manager->id];
        $this->artisan('guides:import-restock-gap-manual', ['--actor-id'=>$viewer->id,'--apply'=>true])->assertFailed();
        $this->artisan('guides:import-restock-gap-manual', $args)->assertSuccessful();
        $this->assertDatabaseMissing('guide_articles', ['slug'=>'restock-gap-v1']);
        $this->artisan('guides:import-restock-gap-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseHas('audit_records', ['action'=>'guide.published']);
        $this->artisan('guides:import-restock-gap-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseCount('guide_articles', 1);
        $this->actingAs($viewer)->get('/guides/help/restock-gap-v1')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Guides/Show')->where('guide.status', 'published')
            ->where('html', fn (string $html): bool => str_contains($html, '跟进中')
                && str_contains($html, '/assets/guides/restock-gap-v1/04-reopened.png')));
        $this->get('/guides/manuals')->assertForbidden();
        $this->actingAs($this->userWith(['orders.view']))->get('/guides/help/restock-gap-v1')->assertForbidden();
        $guide = GuideArticle::where('slug','restock-gap-v1')->sole();
        $guide->update(['markdown_body'=>'Protected edit']);
        $this->artisan('guides:import-restock-gap-manual', $args+['--apply'=>true])->assertFailed();
        $this->assertSame('Protected edit',$guide->fresh()->markdown_body);
    }

    public function test_restock_gap_settings_manual_is_audited_preview_first_idempotent_and_contextual(): void
    {
        $manager = $this->userWith(['guides.manage','guides.view']);
        $viewer = $this->userWith(['inventory.view']);
        $args = ['--actor-id'=>$manager->id];
        $this->artisan('guides:import-restock-gap-settings-manual', ['--actor-id'=>$viewer->id,'--apply'=>true])->assertFailed();
        $this->artisan('guides:import-restock-gap-settings-manual', $args)->assertSuccessful();
        $this->assertDatabaseMissing('guide_articles', ['slug'=>'restock-gap-settings-v11']);
        $this->artisan('guides:import-restock-gap-settings-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseHas('audit_records', ['action'=>'guide.published']);
        $this->artisan('guides:import-restock-gap-settings-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseCount('guide_articles', 1);
        $this->actingAs($viewer)->get('/guides/help/restock-gap-settings-v11')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Guides/Show')->where('guide.status', 'published')
            ->where('html', fn (string $html): bool => str_contains($html, '暂停监控')
                && str_contains($html, '/assets/guides/restock-gap-settings-v11/02-preview.png')));
        $this->get('/guides/manuals')->assertForbidden();
        $this->actingAs($this->userWith(['orders.view']))->get('/guides/help/restock-gap-settings-v11')->assertForbidden();
        $guide = GuideArticle::where('slug','restock-gap-settings-v11')->sole();
        $guide->update(['markdown_body'=>'Protected edit']);
        $this->artisan('guides:import-restock-gap-settings-manual', $args+['--apply'=>true])->assertFailed();
        $this->assertSame('Protected edit',$guide->fresh()->markdown_body);
    }

    public function test_country_carrier_rules_manual_is_audited_preview_first_idempotent_and_contextual(): void
    {
        $manager = $this->userWith(['guides.manage','guides.view']);
        $viewer = $this->userWith(['logistics.view']);
        $args = ['--actor-id'=>$manager->id];
        $this->artisan('guides:import-country-carrier-rules-manual', ['--actor-id'=>$viewer->id,'--apply'=>true])->assertFailed();
        $this->artisan('guides:import-country-carrier-rules-manual', $args)->assertSuccessful();
        $this->assertDatabaseMissing('guide_articles', ['slug'=>'country-carrier-rules-v1']);
        $this->artisan('guides:import-country-carrier-rules-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseHas('audit_records', ['action'=>'guide.published']);
        $this->artisan('guides:import-country-carrier-rules-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseCount('guide_articles', 1);
        $this->actingAs($viewer)->get('/guides/help/country-carrier-rules-v1')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Guides/Show')->where('guide.status', 'published')
            ->where('html', fn (string $html): bool => str_contains($html, '新增规则')
                && str_contains($html, '/assets/guides/help-center-v1/country-carrier-rules-v12.png')));
        $this->get('/guides/manuals')->assertForbidden();
        $this->actingAs($this->userWith(['orders.view']))->get('/guides/help/country-carrier-rules-v1')->assertForbidden();
        $guide = GuideArticle::where('slug','country-carrier-rules-v1')->sole();
        $id = $guide->id;
        $original = file_get_contents(base_path('tests/Fixtures/country-carrier-rules-v1-original.md'));
        $guide->update(['summary'=>'维护国内发货的国家/地区特殊承运商规则。','markdown_body'=>$original]);
        $this->artisan('guides:import-country-carrier-rules-manual', $args)->expectsOutput('DRY RUN: would update exact prior guide.')->assertSuccessful();
        $this->assertSame($original,$guide->fresh()->markdown_body);
        $this->artisan('guides:import-country-carrier-rules-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertSame($id,$guide->fresh()->id);
        $this->assertStringContainsString('V1.2',$guide->fresh()->markdown_body);
        $v11 = file_get_contents(base_path('tests/Fixtures/country-carrier-rules-v11-original.md'));
        $guide->update(['summary'=>'查看已有国内及海外仓规则，维护中国工厂的国家/地区特殊承运商规则。','markdown_body'=>$v11]);
        $this->artisan('guides:import-country-carrier-rules-manual', $args)->expectsOutput('DRY RUN: would update exact prior guide.')->assertSuccessful();
        $this->assertSame($v11,$guide->fresh()->markdown_body);
        $this->artisan('guides:import-country-carrier-rules-manual', $args+['--apply'=>true])->assertSuccessful();
        $this->assertSame($id,$guide->fresh()->id);
        $this->assertStringContainsString('V1.2',$guide->fresh()->markdown_body);
        $this->assertDatabaseHas('audit_records', ['action'=>'guide.updated']);
        $this->assertDatabaseCount('guide_articles', 1);
        $guide->update(['markdown_body'=>'Protected edit']);
        $this->artisan('guides:import-country-carrier-rules-manual', $args+['--apply'=>true])->assertFailed();
        $this->assertSame('Protected edit',$guide->fresh()->markdown_body);
    }

    public function test_manager_creates_updates_and_publishes_markdown_without_a_second_content_truth(): void
    {
        $manager = $this->userWith(['guides.view','guides.manage']);
        $this->actingAs($manager)->post('/guides', [
            'title'=>'Inventory SOP','slug'=>'','content_type'=>'manual','summary'=>'SOP','markdown_body'=>"# Inventory\n\n## Count\nDo it.",'video_url'=>null,
        ])->assertRedirect();
        $guide = GuideArticle::where('title','Inventory SOP')->firstOrFail();
        $this->assertSame('draft', $guide->status);
        $this->assertSame("# Inventory\n\n## Count\nDo it.", $guide->markdown_body);
        $this->actingAs($manager)->patch('/guides/'.$guide->slug, [
            'title'=>'Inventory SOP V2','slug'=>$guide->slug,'content_type'=>'manual','summary'=>'Updated','markdown_body'=>"# Inventory\n\n## Count\nUpdated.",'video_url'=>null,
        ])->assertRedirect();
        $this->actingAs($manager)->post('/guides/'.$guide->slug.'/publish')->assertRedirect();
        $this->assertDatabaseHas('guide_articles',['id'=>$guide->id,'status'=>'published','title'=>'Inventory SOP V2']);
        $this->assertDatabaseHas('audit_records',['action'=>'guide.created']);
        $this->assertDatabaseHas('audit_records',['action'=>'guide.updated']);
        $this->assertDatabaseHas('audit_records',['action'=>'guide.published']);
    }

    public function test_restock_manual_is_accessible_to_logistics_without_granting_other_guides(): void
    {
        $manager = $this->userWith(['guides.view', 'guides.manage']);
        $service = app(\App\Modules\Guides\Application\KnowledgeBaseService::class);
        $body = file_get_contents(resource_path('content/manuals/independent-restock-v1-v2.md'));
        $this->assertIsString($body);
        preg_match_all('~!\[[^\]]*\]\((/assets/guides/[^)]+)\)~', $body, $images);
        $this->assertCount(11, $images[1]);
        foreach ($images[1] as $path) {
            $this->assertFileExists(public_path(ltrim($path, '/')));
        }
        $guide = $service->createGuide(['slug'=>'independent-restock-v1-v2','title'=>'海外仓备货 V1 / V2 图文操作教程','content_type'=>'manual','markdown_body'=>$body], $manager);
        $logistics = $this->userWith(['logistics.view']);
        $this->actingAs($logistics)->get('/guides/independent-restock-v1-v2')->assertNotFound();
        $service->setGuidePublished($guide, true, $manager);
        $this->actingAs($logistics)->get('/guides/independent-restock-v1-v2')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Guides/Show')->where('guide.slug', 'independent-restock-v1-v2')->where('html', fn (string $html) => str_contains($html, '/assets/guides/restock-v1-v2/01-start.png'))->where('canManage', false));
        $this->get('/guides/manuals')->assertForbidden();
        $this->get('/guides/independent-restock-v1-v2/edit')->assertForbidden();
        $this->actingAs($this->userWith([]))->get('/guides/independent-restock-v1-v2')->assertForbidden();
        $this->actingAs($manager)->get('/guides/manuals')->assertOk()->assertInertia(fn (Assert $p) => $p->where('guides.0.slug', 'independent-restock-v1-v2'));
    }

    public function test_versioned_manual_import_is_preview_first_and_idempotent(): void
    {
        $manager = $this->userWith(['guides.view', 'guides.manage']);
        $args = ['--actor-id' => $manager->id];
        $this->artisan('guides:import-restock-manual', $args)->expectsOutput('DRY RUN: would create and publish one guide.')->assertSuccessful();
        $this->assertDatabaseCount('guide_articles', 0);
        $this->artisan('guides:import-restock-manual', $args + ['--apply' => true])->assertSuccessful();
        $guide = GuideArticle::query()->sole();
        $this->assertSame('independent-restock-v1-v2', $guide->slug);
        $this->assertSame('published', $guide->status);
        $this->assertSame($manager->id, $guide->created_by);
        $this->assertDatabaseHas('audit_records', ['action' => 'guide.created']);
        $this->assertDatabaseHas('audit_records', ['action' => 'guide.published']);
        $auditCount = \Illuminate\Support\Facades\DB::table('audit_records')->count();
        $this->artisan('guides:import-restock-manual', $args + ['--apply' => true])->expectsOutput('UNCHANGED: already published.')->assertSuccessful();
        $this->assertDatabaseCount('guide_articles', 1);
        $this->assertSame($auditCount, \Illuminate\Support\Facades\DB::table('audit_records')->count());
        $this->assertTrue($guide->fresh()->published_at->equalTo($guide->published_at));
    }

    public function test_versioned_import_refuses_manual_edits_unpublishing_duplicates_and_unauthorized_actors(): void
    {
        $manager = $this->userWith(['guides.manage']);
        $viewer = $this->userWith(['guides.view']);
        $inactive = $this->userWith(['guides.manage']);
        $inactive->update(['is_active' => false]);
        foreach ([$viewer, $inactive] as $actor) {
            $this->artisan('guides:import-restock-manual', ['--actor-id'=>$actor->id, '--apply'=>true])->assertFailed();
        }
        $this->assertDatabaseCount('guide_articles', 0);
        $args = ['--actor-id'=>$manager->id, '--apply'=>true];
        $this->artisan('guides:import-restock-manual', $args)->assertSuccessful();
        $guide = GuideArticle::query()->sole();
        $body = $guide->markdown_body;
        $guide->update(['markdown_body'=>'Manual edit']);
        $this->artisan('guides:import-restock-manual', $args)->assertFailed();
        $this->assertSame('Manual edit', $guide->fresh()->markdown_body);
        $guide->update(['markdown_body'=>$body, 'status'=>'draft', 'published_at'=>null]);
        $this->artisan('guides:import-restock-manual', $args)->assertFailed();
        $this->assertSame('draft', $guide->fresh()->status);
        $guide->update(['slug'=>'independent-restock-v1-v2-2']);
        $this->artisan('guides:import-restock-manual', $args)->assertFailed();
        $this->assertDatabaseCount('guide_articles', 1);
        $this->assertSame('independent-restock-v1-v2-2', $guide->fresh()->slug);
    }

    public function test_batch_import_is_atomic_preview_first_and_contextual_access_is_scoped(): void
    {
        $manager = $this->userWith(['guides.manage','guides.view']);
        $args = ['--actor-id'=>$manager->id];
        $this->artisan('guides:import-help-center',$args)->assertSuccessful();
        $this->assertDatabaseCount('guide_articles',0);
        $this->artisan('guides:import-help-center',$args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseCount('guide_articles',45);
        $auditCount = \Illuminate\Support\Facades\DB::table('audit_records')->count();
        $this->artisan('guides:import-help-center',$args+['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseCount('guide_articles',45);
        $this->assertSame($auditCount,\Illuminate\Support\Facades\DB::table('audit_records')->count());
        $logistics = $this->userWith(['logistics.view']);
        $this->actingAs($logistics)->get('/guides/help/logistics-domestic')->assertOk();
        $this->get('/guides/help/finance-order-costs')->assertForbidden();
        $this->get('/guides/manuals')->assertForbidden();
        $this->get('/guides/help/no-such-guide')->assertNotFound();
        $this->actingAs($this->userWith(['customers.import']))->get('/guides/help/customers-import')->assertForbidden();
        $this->actingAs($manager)->get('/guides/help/finance-order-costs')->assertOk();
        $edited = GuideArticle::where('slug','admin-roles')->firstOrFail();
        $edited->update(['markdown_body'=>'Protected edit']);
        GuideArticle::where('slug','start-dashboard')->delete();
        $this->artisan('guides:import-help-center',$args+['--apply'=>true])->assertFailed();
        $this->assertDatabaseCount('guide_articles',44);
        $this->assertSame('Protected edit',$edited->fresh()->markdown_body);
        $this->assertDatabaseMissing('guide_articles',['slug'=>'start-dashboard']);
    }

    public function test_batch_adopts_only_exact_existing_billing_version_without_duplicate(): void
    {
        $manager=$this->userWith(['guides.manage']);
        $service=app(\App\Modules\Guides\Application\KnowledgeBaseService::class);
        $original=file_get_contents(base_path('docs/finance/warehouse-billing-center-v1-manual.zh.md'));
        $guide=$service->createGuide(['slug'=>'warehouse-billing-center-v1','title'=>'仓库月度账单及自动对账 V1.0','summary'=>'MorePlus 月度费用查询、API 快照、原件归档、差异核对及 Excel 下载。','content_type'=>'manual','markdown_body'=>$original],$manager);
        $guide=$service->setGuidePublished($guide,true,$manager);
        $args=['--actor-id'=>$manager->id];
        $this->artisan('guides:import-help-center',$args)->expectsOutput('DRY RUN: batch new=44 updated=1 unchanged=0')->assertSuccessful();
        $this->assertSame($original,$guide->fresh()->markdown_body);
        $guide->update(['markdown_body'=>'Protected change']);
        $this->artisan('guides:import-help-center',$args+['--apply'=>true])->assertFailed();
        $this->assertDatabaseCount('guide_articles',1);
        $this->assertSame('Protected change',$guide->fresh()->markdown_body);
        $guide->update(['markdown_body'=>$original]);
        $this->artisan('guides:import-help-center',$args+['--apply'=>true])->expectsOutput('APPLY: batch new=44 updated=1 unchanged=0')->assertSuccessful();
        $this->assertDatabaseCount('guide_articles',45);
        $this->assertSame($guide->id,GuideArticle::where('slug','warehouse-billing-center-v1')->sole()->id);
        $this->assertTrue($guide->fresh()->published_at->equalTo($guide->published_at));
        $this->assertStringContainsString('warehouse-billing-center-v1.png',$guide->fresh()->markdown_body);
        $this->assertDatabaseMissing('guide_articles',['slug'=>'finance-warehouse-billing']);
        $this->artisan('guides:import-help-center',$args+['--apply'=>true])->expectsOutput('APPLY: batch new=0 updated=0 unchanged=45')->assertSuccessful();
    }

    public function test_view_only_user_cannot_open_or_mutate_editor_routes(): void
    {
        $viewer = $this->userWith(['guides.view']);
        $guide = GuideArticle::create(['slug'=>'locked','content_type'=>'tutorial','title'=>'Locked','markdown_body'=>'# Locked','status'=>'published','published_at'=>now(),'created_by'=>$viewer->id,'updated_by'=>$viewer->id]);
        $this->actingAs($viewer)->get('/guides/create')->assertForbidden();
        $this->actingAs($viewer)->get('/guides/'.$guide->slug.'/edit')->assertForbidden();
        $this->actingAs($viewer)->post('/guides/'.$guide->slug.'/unpublish')->assertForbidden();
    }

    public function test_changelog_is_read_only_and_comes_from_the_single_markdown_source(): void
    {
        $viewer = $this->userWith(['guides.view']);
        $manager = $this->userWith(['guides.view', 'guides.manage']);

        $this->actingAs($viewer)->get('/guides/changelog')->assertRedirect('/settings/changelog');
        $this->actingAs($viewer)->get('/settings/changelog?date=2026-09-07')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Guides/Releases/Index')
            ->where('initialDate', '2026-09-07')
            ->where('entries', fn ($entries): bool => collect($entries)->contains(fn ($entry): bool => $entry['date'] === '2026-09-08' && str_contains($entry['html'], 'Logistics / Carrier')) && collect($entries)->contains(fn ($entry): bool => $entry['date'] === '2026-09-07' && str_contains($entry['html'], 'Accounting / Order Profit'))));

        $json = $this->actingAs($viewer)->getJson('/settings/changelog?date=2026-11-26')->assertOk()->assertJsonPath('initialDate', '2026-11-26');
        self::assertStringContainsString('立即备份数据库', collect($json->json('entries'))->firstWhere('date', '2026-11-26')['html']);
        $this->actingAs($this->userWith([]))->getJson('/settings/changelog')->assertForbidden();

        $this->actingAs($manager)->get('/settings/changelog/create')->assertNotFound();
        $this->actingAs($manager)->post('/settings/changelog', [])->assertStatus(405);
    }

    public function test_settings_release_summary_uses_the_same_markdown_changelog(): void
    {
        $settingsAdmin = $this->userWith(['system.permissions.manage']);

        $this->actingAs($settingsAdmin)->get('/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Index')
            ->where('currentRelease.version', fn (string $date): bool => $date >= '2026-11-26')
            ->where('currentRelease.released_on', fn (string $date): bool => $date >= '2026-11-26')
            ->where('orderIdentity.prefix_token', '007erp')
            ->where('orderIdentity.example', '007erp-0901-c3721')
            ->has('recentReleases', 3));

        $this->actingAs($settingsAdmin)->put('/settings/order-identity', ['prefix_token' => ' 007 '])->assertRedirect();
        $this->assertDatabaseHas('order_identity_settings', ['id' => 1, 'prefix_token' => '007', 'updated_by' => $settingsAdmin->id]);
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create(['is_active'=>true]);
        $role = Role::create(['key'=>'guide-test-'.uniqid(),'label'=>'Guide Test']);
        foreach ($permissions as $key) {
            $permission = Permission::firstOrCreate(['key'=>$key],['label'=>$key]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $user->roles()->attach($role);
        return $user;
    }
}
