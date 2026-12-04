<?php
namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Logistics\Application\Restock\TrackingSkuMatcher;
use App\Modules\Logistics\Application\Restock\TrackingImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScmSkuMatchingTest extends TestCase
{
 use RefreshDatabase;
 private function product(string $sku,string $material='',bool $active=true): int {
  return DB::table('products')->insertGetId(['sku'=>$sku,'name'=>$sku.' product','material_full_name'=>$material,'is_active'=>$active]);
 }
 private function material(string $code,string $name,?int $id,?string $source): void {
  DB::table('product_material_versions')->insert(['material_code'=>$code,'code_key'=>$code,'material_name'=>$name,'product_id'=>$id,'binding_source'=>$source,'verified_at'=>$source?now():null]);
 }
 private function userWith(bool $operate): User {
  $u=User::factory()->create(['is_active'=>true]);$r=Role::create(['key'=>Str::random(12),'label'=>'SCM']);
  foreach($operate?['logistics.view','logistics.operate']:['logistics.view'] as $k)$r->permissions()->attach(Permission::firstOrCreate(['key'=>$k],['label'=>$k]));
  $u->roles()->attach($r);return $u;
 }
 public function test_real_identity_rules_persist_manual_confirmation_and_preserve_evidence(): void {
  $a=$this->product('TESTA','TESTA 正常品名');
  $b=$this->product('TESTB','TESTC 确认物料');
  $c=$this->product('TESTC');
  $old=$this->product('OLD123','',false);
  $this->material('M1','TESTC 确认物料',$b,'manual_verified');
  $this->material('M2','TESTA 已排除版本',null,'manual_excluded');
  DB::table('product_sku_aliases')->insert(['product_id'=>$a,'alias_sku'=>'ALIAS1','match_key'=>'ALIAS1','is_active'=>true]);
  $names=['TESTA 正常品名','ALIAS1 历史品名','TESTC 确认物料','TESTA 已排除版本','OLD123 旧品名','UNKNOWN1 无匹配'];
  $items=array_map(fn($n,$i)=>['row'=>$i+2,'name'=>$n,'qty'=>1,'boxes'=>null],$names,array_keys($names));
  $batch=(string)Str::uuid();
  $version=DB::table('scm_tracking_imports')->insertGetId(['sha256'=>str_repeat('a',64),'filename'=>'fixture.xlsx','uploaded_by'=>1,'original_base64'=>'','snapshot'=>'[]','created_at'=>now(),'updated_at'=>now()]);
  $raw=['row'=>2,'ship'=>'2026-11-20','warehouse'=>'test','channelRaw'=>'海运','tracking'=>'TEST-TRACK','arrived'=>'','remark'=>'','items'=>$items,'qty'=>6,'boxes'=>0,'country'=>'','site'=>'','department'=>''];
  $rawJson=json_encode($raw,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
  DB::table('scm_tracking_batches')->insert(['id'=>$batch,'import_id'=>$version,'evidence'=>$rawJson,'created_at'=>now(),'updated_at'=>now()]);
  $svc=app(TrackingSkuMatcher::class);$svc->refresh();
  $matches=array_column(app(TrackingImport::class)->records()[0]['items'],'skuMatch');
  $this->assertSame(['matched','matched','review','review','review','unmatched'],array_column($matches,'status'));
  $this->assertSame('TESTA',$matches[0]['sku']);$this->assertSame('TESTA',$matches[1]['sku']);
  $this->assertNull($matches[2]['sku']);$this->assertSame(['TESTB','TESTC'],array_column($matches[2]['candidates'],'sku'));
  $this->assertSame('物料版本已明确排除，须人工复核',$matches[3]['method']);
  $key=TrackingSkuMatcher::key($names[2]);
  $url='/logistics/restock/sku/confirm';
  $this->actingAs($this->userWith(false))->postJson($url,['key'=>$key,'product_id'=>$b,'note'=>'核对','acknowledged'=>true])->assertForbidden();
  $u=$this->userWith(true);$this->actingAs($u);
  $this->postJson($url,['key'=>$key,'product_id'=>999999,'note'=>'核对','acknowledged'=>true])->assertUnprocessable();
  $this->postJson($url,['key'=>$key,'product_id'=>$b,'note'=>'已核对工厂物料','acknowledged'=>true])->assertOk()->assertJsonPath('records.0.items.2.skuMatch.sku','TESTB')->assertJsonPath('records.0.items.2.skuMatch.status','manual');
  $svc->refresh();$this->assertSame('TESTB',$svc->projections()[$key]['sku']);
  $this->assertDatabaseCount('scm_tracking_sku_match_audits',1);
  $this->assertSame($rawJson,DB::table('scm_tracking_batches')->where('id',$batch)->value('evidence'));
  $this->assertDatabaseCount('warehouse_inventory',0);
 }
}
