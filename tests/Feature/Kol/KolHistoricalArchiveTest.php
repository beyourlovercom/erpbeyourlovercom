<?php
namespace Tests\Feature\Kol;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Kol\Application\KolHistoricalArchive;
use App\Modules\Kol\Infrastructure\Models\Kol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class KolHistoricalArchiveTest extends TestCase
{
    use RefreshDatabase;
    private function actor(): User {
        $role=Role::create(['key'=>'archive_test','label'=>'Archive test']);
        foreach(['kol.view','kol.operate','kol.views.manage','system.permissions.manage'] as $key) $role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $u=User::factory()->create(['is_active'=>true]);$u->roles()->attach($role);return $u;
    }
    public function test_archive_preserves_provenance_and_operational_tables(): void {
        $u=$this->actor();$k=Kol::create(['display_name'=>'Test','status'=>'active','owner_id'=>$u->id]);
        $k->socialAccounts()->create(['platform'=>'twitter','handle'=>'archive','profile_url'=>'https://twitter.com/archive','is_active'=>true]);
        $r=['source_key'=>hash('sha256','fixture'),'kol_id'=>$k->id,'profile_url'=>'https://x.com/archive','source_date'=>'2025-01-01','order_number'=>'old-01','tracking_number'=>'ABC','sku'=>'SKU','post_url'=>'https://x.com/archive/status/1','source_references'=>[['source'=>'test','row'=>2],['source'=>'second','row'=>4]],'media_references'=>[['sha256'=>hash('sha256','image')]]];
        $s=app(KolHistoricalArchive::class);$before=[Kol::count(),DB::table('orders')->count(),DB::table('kol_collaborations')->count(),DB::table('kol_contents')->count(),DB::table('kol_affiliate_accounts')->count()];
        self::assertSame(1,$s->archive([$r],$u,false)['new']);self::assertSame(0,DB::table('kol_historical_collaboration_archives')->count());
        self::assertSame(1,$s->archive([$r],$u,true)['new']);self::assertSame(1,$s->archive([$r],$u,true)['existing']);
        $history=$s->historyFor($k);self::assertCount(1,$history);self::assertCount(2,$history[0]['source_references']);self::assertSame(1,$history[0]['media_count']);
        self::assertSame($before,[Kol::count(),DB::table('orders')->count(),DB::table('kol_collaborations')->count(),DB::table('kol_contents')->count(),DB::table('kol_affiliate_accounts')->count()]);
        $r['tracking_number']='different';$this->expectException(RuntimeException::class);$s->archive([$r],$u,true);
    }
    public function test_missing_profile_cannot_attach_to_other_person(): void {
        $u=$this->actor();$k=Kol::create(['display_name'=>'Test','status'=>'active','owner_id'=>$u->id]);$this->expectException(RuntimeException::class);
        app(KolHistoricalArchive::class)->archive([['source_key'=>hash('sha256','fixture'),'kol_id'=>$k->id,'profile_url'=>'https://x.com/other','source_references'=>[['source'=>'test','row'=>2]]]],$u,true);
    }
}
