<?php
namespace Tests\Feature\Kol;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Kol\Application\KolHistoricalIdentityImport;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class KolHistoricalIdentityImportTest extends TestCase
{
    use RefreshDatabase;
    private function actor():User{
        $role=Role::create(['key'=>'identity_test','label'=>'Historical identity']);
        foreach(['kol.operate','kol.views.manage','system.permissions.manage'] as $key)$role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $u=User::factory()->create(['is_active'=>true]);$u->roles()->attach($role);return $u;
    }
    private function source(string $url):array{return ['url'=>$url,'source_references'=>[['source'=>'fixture','row'=>2]]];}
    public function test_import_groups_two_profiles_by_verified_website_email_without_affiliate_binding():void{
        $u=$this->actor();$account=KolAffiliateAccount::create(['connection_key'=>'beyourlover.com','affiliate_id'=>10,'wordpress_user_id'=>20,'wordpress_user_email'=>'verified@example.com','sync_status'=>'synced','reconciliation_status'=>'present']);
        $g=['email_sha256'=>hash('sha256','verified@example.com'),'wordpress_user_id'=>20,'existing_kol_id'=>null,'profiles'=>[$this->source('https://x.com/creator'),$this->source('https://instagram.com/creator')]];
        $s=app(KolHistoricalIdentityImport::class);self::assertSame(1,$s->run([$g],$u,false)['new_accounts']);self::assertSame(0,Kol::count());
        self::assertSame(1,$s->run([$g],$u,true)['new_accounts']);$k=Kol::firstOrFail();
        self::assertSame('pending',$k->approval_status);self::assertSame('verified@example.com',$k->contact_email);self::assertNull($k->owner_id);self::assertCount(2,$k->socialAccounts);
        self::assertNull($account->fresh()->kol_id);self::assertSame(1,KolAffiliateAccount::count());self::assertSame(2,DB::table('kol_historical_identity_links')->count());
        self::assertSame(1,$s->run([$g],$u,true)['already_imported']);self::assertSame(1,Kol::count());
    }
    public function test_no_website_record_creates_unassigned_pending_profile_and_no_login():void{
        $u=$this->actor();$s=app(KolHistoricalIdentityImport::class);$before=User::count();
        $r=['email_sha256'=>null,'wordpress_user_id'=>null,'profiles'=>[$this->source('https://instagram.com/onlyprofile')]];
        $s->run([$r],$u,true);self::assertNull(Kol::firstOrFail()->contact_email);self::assertSame($before,User::count());self::assertSame(0,KolAffiliateAccount::count());
        self::assertSame('no_verified_email',DB::table('kol_historical_identity_links')->value('website_identity_status'));
    }
    public function test_missing_verified_mirror_blocks_entire_batch():void{
        $u=$this->actor();$s=app(KolHistoricalIdentityImport::class);$a=['profiles'=>[$this->source('https://instagram.com/one')]];$b=['email_sha256'=>hash('sha256','x@example.com'),'wordpress_user_id'=>5,'profiles'=>[$this->source('https://instagram.com/two')]];
        try{$s->run([$a,$b],$u,true);self::fail('Expected conflict');}catch(RuntimeException $e){self::assertSame(0,Kol::count());}
    }
}
