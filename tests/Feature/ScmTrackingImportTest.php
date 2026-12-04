<?php
namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Logistics\Application\Restock\TrackingWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ScmTrackingImportTest extends TestCase
{
    use RefreshDatabase;
    private function operator(bool $operate=true): User
    {
        $role=Role::create(['key'=>'scm-'.uniqid(),'label'=>'SCM']);
        foreach($operate?['logistics.view','logistics.operate']:['logistics.view'] as $key)$role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $user=User::factory()->create(['is_active'=>true]);$user->roles()->attach($role);return $user;
    }
    private function workbook(string $arrived='',string $remark='原始备注',int $qty=10,string $tracking="IBTEST-001\nTRACK-001"): UploadedFile
    {
        $book=new Spreadsheet();
        $book->getActiveSheet()->setTitle('时效参考')->setCellValue('A1','时效参考');
        $s=$book->createSheet()->setTitle('在途');
        $s->fromArray(['提货日期','国家','FBA号','站点','部门','中文品名','产品数量','箱数','总箱数','实际出货数量',"走货\n渠道",'追踪单号','实际到达时间','备注'],'','A1');
        $s->fromArray([['2026-11-20','美国','MOREPLUS','B站','007','SKU-A',$qty-2,1,1,$qty,'海运',$tracking,$arrived,$remark],[null,null,null,null,null,'SKU-B',2,null]],null,'A2');
        foreach(['A','B','C','D','E','I','J','K','L','M','N'] as $c)$s->mergeCells($c.'2:'.$c.'3');
        $file=tempnam(sys_get_temp_dir(),'scm-');
        (new Xlsx($book))->save($file);$book->disconnectWorksheets();
        $data=file_get_contents($file);unlink($file);
        return UploadedFile::fake()->createWithContent('tracking.xlsx',$data);
    }
    private function preview(UploadedFile $file): array
    {
        return $this->postJson('/logistics/restock/import/preview',['file'=>$file])->assertOk()->json();
    }
    public function test_preview_then_save_duplicate_update_and_conflict(): void
    {
        $user=$this->operator();$this->actingAs($user);$this->withoutVite();
        $file=$this->workbook();$content=file_get_contents($file->getRealPath());
        $p=$this->preview($file);
        $this->assertSame('new',$p['plan'][0]['action']);
        $this->assertNull($p['plan'][0]['batch']['items'][1]['boxes']);
        $this->assertDatabaseCount('scm_tracking_batches',0);
        $this->postJson('/logistics/restock/import/apply',['token'=>$p['token']])->assertOk()->assertJsonPath('result.count',1);
        $this->assertDatabaseCount('scm_tracking_imports',1);$this->assertDatabaseCount('scm_tracking_batches',1);
        $this->assertSame($content,base64_decode(DB::table('scm_tracking_imports')->value('original_base64')));
        $id=DB::table('scm_tracking_batches')->value('id');
        $duplicate=$this->preview(UploadedFile::fake()->createWithContent('renamed.xlsx',$content));
        $this->assertTrue($duplicate['duplicate']);
        $this->postJson('/logistics/restock/import/apply',['token'=>$duplicate['token']])->assertOk()->assertJsonPath('result.duplicate',true);
        $this->assertDatabaseCount('scm_tracking_imports',1);
        $update=$this->preview($this->workbook('2026-11-25','已送达'));
        $this->assertSame('update',$update['plan'][0]['action']);
        $this->postJson('/logistics/restock/import/apply',['token'=>$update['token']])->assertOk()->assertJsonPath('records.0.arrived','2026-11-25')->assertJsonPath('records.0.id',$id);
        $blank=$this->preview($this->workbook('','补充备注'));
        $this->postJson('/logistics/restock/import/apply',['token'=>$blank['token']])->assertOk()->assertJsonPath('records.0.arrived','2026-11-25');
        $conflict=$this->preview($this->workbook('2026-11-25','改数量',11));
        $this->assertSame('conflict',$conflict['plan'][0]['action']);
        $this->postJson('/logistics/restock/import/apply',['token'=>$conflict['token']])->assertUnprocessable();
        $this->assertDatabaseCount('scm_tracking_imports',3);$this->assertDatabaseCount('scm_tracking_batches',1);
        $this->get('/logistics/restock')->assertOk()->assertInertia(fn($page)=>$page->component('SCM/Restock')->has('importedBatches',1)->where('importedBatches.0.id',$id));
    }
    public function test_read_only_cannot_import_and_invalid_workbook_is_rejected(): void
    {
        $this->actingAs($this->operator(false));
        $this->postJson('/logistics/restock/import/preview',['file'=>$this->workbook()])->assertForbidden();
        $this->actingAs($this->operator());
        $this->postJson('/logistics/restock/import/preview',['file'=>UploadedFile::fake()->createWithContent('bad.xlsx','not xlsx')])->assertUnprocessable();
        $this->postJson('/logistics/restock/import/apply',['token'=>'11111111-1111-4111-8111-111111111111'])->assertUnprocessable();
        $this->assertDatabaseCount('scm_tracking_batches',0);
    }

    public function test_historical_completion_and_manual_milestone_are_independent_of_stock(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03 12:00:00'));
        $u=$this->operator();$this->actingAs($u);
        $p=$this->preview($this->workbook('2026-11-25'));
        $r=$this->postJson('/logistics/restock/import/apply',['token'=>$p['token']])->assertOk()->json('records.0');
        $id=$r['id'];$this->assertFalse($r['historicallyCompleted']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-25 12:00:00'));
        $svc=app(\App\Modules\Logistics\Application\Restock\TrackingImport::class);
        $this->assertFalse($svc->records()[0]['historicallyCompleted']);
        $this->travel(1)->days();
        $this->assertTrue($svc->records()[0]['historicallyCompleted']);
        $p=$this->preview($this->workbook('2026-11-25'));
        if(!$p['duplicate'])$this->postJson('/logistics/restock/import/apply',['token'=>$p['token']])->assertOk();
        $this->assertTrue($svc->records()[0]['historicallyCompleted']);
        $url='/logistics/restock/'.$id.'/milestone';
        $stock=DB::table('warehouse_inventory')->get()->toJson();
        $this->postJson($url,['node'=>'putaway','note'=>'不能人工确认上架','acknowledged'=>true])->assertUnprocessable();
        $this->postJson($url,['node'=>'customs','note'=>'历史记录','acknowledged'=>true])->assertUnprocessable();
        $this->postJson($url,['node'=>'closed','acknowledged'=>true])->assertUnprocessable();
        $this->assertDatabaseCount('scm_tracking_milestones',0);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03 12:00:00'));
        $this->postJson($url,['node'=>'customs','note'=>'已核对物流凭证','acknowledged'=>true])->assertOk()->assertJsonPath('records.0.manualEvents.customs.date','')->assertJsonPath('records.0.manualEvents.customs.source','人工确认');
        $this->postJson($url,['node'=>'customs','note'=>'重复请求','acknowledged'=>true])->assertOk();
        $this->assertDatabaseCount('scm_tracking_milestones',1);
        $this->postJson($url,['node'=>'closed','acknowledged'=>true])->assertUnprocessable();
        $this->assertSame($stock,DB::table('warehouse_inventory')->get()->toJson());
        $this->actingAs($this->operator(false))->postJson($url,['node'=>'pack','note'=>'已完成','acknowledged'=>true])->assertForbidden();
        $this->travelBack();
    }

    public function test_transport_notes_append_to_activity_without_mutating_source_or_status(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 10:00:00'));
        $u=$this->operator();$this->actingAs($u);
        $p=$this->preview($this->workbook('','原始物流备注'));
        $record=$this->postJson('/logistics/restock/import/apply',['token'=>$p['token']])->assertOk()->json('records.0');
        $id=$record['id'];$url='/logistics/restock/'.$id.'/note';
        $raw=DB::table('scm_tracking_batches')->where('id',$id)->value('evidence');
        $this->postJson($url,['note'=>'   '])->assertUnprocessable();
        $this->postJson($url,['note'=>str_repeat('a',2001)])->assertUnprocessable();
        $this->actingAs($this->operator(false))->postJson($url,['note'=>'无权限'])->assertForbidden();
        $this->actingAs($u);
        $this->postJson($url,['note'=>'要求修改仓库地址'])->assertOk()->assertJsonPath('record.activityLog.0.note','要求修改仓库地址')->assertJsonPath('record.activityLog.0.actor',$u->name);
        $this->travel(1)->seconds();
        $this->postJson($url,['note'=>"要求加钱送货\n已经实际到货"])->assertOk()->assertJsonPath('record.activityLog.0.note',"要求加钱送货\n已经实际到货")->assertJsonPath('record.activityLog.0.createdAt','2026-12-04T10:00:01+00:00')->assertJsonPath('record.arrived','')->assertJsonPath('record.remark','原始物流备注')->assertJsonPath('record.historicallyCompleted',false);
        $this->assertSame($raw,DB::table('scm_tracking_batches')->where('id',$id)->value('evidence'));
        $this->assertDatabaseCount('scm_tracking_milestones',0);
        $this->assertDatabaseCount('warehouse_inventory',0);
        $this->assertDatabaseCount('scm_tracking_activity',3);
        $this->travel(1)->seconds();
        $p=$this->preview($this->workbook('','更新原表备注'));
        $updated=$this->postJson('/logistics/restock/import/apply',['token'=>$p['token']])->assertOk()->json('records.0');
        $this->assertSame($id,$updated['id']);
        $this->assertCount(4,$updated['activityLog']);
        $this->assertSame('更新备货运单',$updated['activityLog'][0]['action']);
        $this->assertSame('要求修改仓库地址',$updated['activityLog'][2]['note']);
        $this->travelBack();
    }
}
