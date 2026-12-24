<?php
namespace Tests\Feature\Kol;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Kol\Application\KolHistoricalArchive;
use App\Modules\Kol\Application\KolHistoricalArchiveMedia;
use App\Modules\Kol\Infrastructure\Models\Kol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class KolHistoricalArchiveMediaTest extends TestCase
{
    use RefreshDatabase;
    public function test_original_bytes_are_hash_verified_and_private_to_the_linked_profile():void{
        Storage::fake('local');$role=Role::create(['key'=>'media_archive_test','label'=>'Test']);
        foreach(['kol.view','kol.operate','kol.views.manage','system.permissions.manage'] as $k)$role->permissions()->attach(Permission::firstOrCreate(['key'=>$k],['label'=>$k]));
        $u=User::factory()->create(['is_active'=>true]);$u->roles()->attach($role);
        $kol=Kol::create(['display_name'=>'archive','status'=>'active','owner_id'=>$u->id]);$kol->socialAccounts()->create(['platform'=>'twitter','profile_url'=>'https://x.com/archive','is_active'=>true]);
        $other=Kol::create(['display_name'=>'other','status'=>'active','owner_id'=>$u->id]);
        $bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aByQAAAAASUVORK5CYII=');$h=hash('sha256',$bytes);
        app(KolHistoricalArchive::class)->archive([['source_key'=>hash('sha256','row'),'kol_id'=>$kol->id,'profile_url'=>'https://x.com/archive','source_references'=>[['source'=>'test','row'=>2]],'media_references'=>[['sha256'=>$h]]]],$u,true);
        $p=tempnam(sys_get_temp_dir(),'kol-zip');$z=new ZipArchive();$z->open($p,ZipArchive::OVERWRITE);$z->addFromString($h.'.png',$bytes);$z->close();
        try{$s=app(KolHistoricalArchiveMedia::class);self::assertSame(1,$s->import($p,$u)['new']);self::assertSame(1,$s->import($p,$u)['existing']);self::assertSame($bytes,Storage::disk('local')->get(KolHistoricalArchiveMedia::path($h)));self::assertTrue($s->allowedFor($kol,$h));self::assertFalse($s->allowedFor($other,$h));self::assertTrue(app(KolHistoricalArchive::class)->historyFor($kol)[0]['media'][0]['available']);}finally{unlink($p);}
        $this->actingAs($u)->get('/kol/library/'.$other->id.'/historical-media/'.$h)->assertNotFound();
        $this->actingAs($u)->get('/kol/library/'.$kol->id.'/historical-media/'.$h)->assertOk();
    }
}
