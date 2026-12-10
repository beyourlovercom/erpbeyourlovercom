<?php
namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Logistics\Application\Restock\TrackingWorkbook;
use App\Modules\Inventory\Application\IndependentRestock\Supply;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Products\Infrastructure\Models\Product;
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
    private function workbook(string $arrived='',string $remark='原始备注',int $qty=10,string $tracking="IBTEST-001\nTRACK-001",string $ship="2026-11-20",string $warehouse="MOREPLUS",bool $twoBatches=false): UploadedFile
    {
        $book=new Spreadsheet();
        $book->getActiveSheet()->setTitle('时效参考')->setCellValue('A1','时效参考');
        $s=$book->createSheet()->setTitle('在途');
        $s->fromArray(['提货日期','国家','FBA号','站点','部门','中文品名','产品数量','箱数','总箱数','实际出货数量',"走货\n渠道",'追踪单号','实际到达时间','备注'],'','A1');
        $s->fromArray([[$ship,'美国',$warehouse,'B站','007','SKU-A',$qty-2,1,1,$qty,'海运',$tracking,$arrived,$remark],[null,null,null,null,null,'SKU-B',2,null]],null,'A2');
        foreach(['A','B','C','D','E','I','J','K','L','M','N'] as $c)$s->mergeCells($c.'2:'.$c.'3');
        if($twoBatches){
            $s->fromArray([['2026-11-21','美国',$warehouse,'B站','007','SKU-A',$qty-2,1,1,$qty,'海运','TRACK-PART-SECOND','',''],[null,null,null,null,null,'SKU-B',2,null]],null,'A4');
            foreach(['A','B','C','D','E','I','J','K','L','M','N'] as $c)$s->mergeCells($c.'4:'.$c.'5');
        }
        $file=tempnam(sys_get_temp_dir(),'scm-');
        (new Xlsx($book))->save($file);$book->disconnectWorksheets();
        $data=file_get_contents($file);unlink($file);
        return UploadedFile::fake()->createWithContent('tracking.xlsx',$data);
    }
    private function preview(UploadedFile $file): array
    {
        return $this->postJson('/logistics/restock/import/preview',['file'=>$file])->assertOk()->json();
    }
    private function finalRestock(Warehouse $warehouse,array $products,string $reference,array $qty,int $boxCount=1): int
    {
        $url='/logistics/independent-restock';
        $lines=[];$entries=[];
        foreach($products as $i=>$p){
            $lines[]=['product_id'=>$p->id,'requested_qty'=>$qty[$i],'actual_qty'=>$qty[$i],'rounding'=>'exact'];
            $entries[]=['product_id'=>$p->id,'qty'=>$qty[$i]];
        }
        $cartons=[];
        for($box=1;$box<=$boxCount;$box++)$cartons[]=['carton_no'=>$box,'lines'=>array_map(fn($e)=>['product_id'=>$e['product_id'],'qty'=>intdiv($e['qty'],$boxCount)],$entries)];
        $input=['reference'=>$reference,'warehouse_id'=>$warehouse->id,'transport_mode'=>'sea','lines'=>$lines,'cartons'=>$cartons];
        $id=$this->postJson($url,$input)->assertCreated()->json('id');
        $this->putJson($url.'/'.$id,$input+['revision'=>0,'action'=>'arrange'])->assertOk();
        $token=$this->postJson($url.'/'.$id.'/reconciliation',$input+['revision'=>1])->assertOk()->json('token');
        $this->putJson($url.'/'.$id,$input+['revision'=>1,'action'=>'finalize','differences_confirmed'=>true,'reconciliation_token'=>$token])->assertOk();
        return $id;
    }
    private function restockFixture(string $code='US-LA'): array
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-19 12:00:00'));
        $u=$this->operator();$this->actingAs($u);
        $w=Warehouse::query()->where('code',$code)->first()??Warehouse::create(['slug'=>'match-'.strtolower($code),'code'=>$code,'name'=>'Fixture']);
        $a=Product::create(['sku'=>'SKU-A','name'=>'Fixture A','is_active'=>true]);
        $b=Product::create(['sku'=>'SKU-B','name'=>'Fixture B','is_active'=>true]);
        return [$w,[$a,$b]];
    }
    private function importWorkbook(UploadedFile $file): array
    {
        $p=$this->preview($file);
        return $this->postJson('/logistics/restock/import/apply',['token'=>$p['token']])->assertOk()->json();
    }
    public function test_uploaded_workbook_automatically_links_unique_final_restock_and_preserves_supply(): void
    {
        [$w,$products]=$this->restockFixture('CA');
        $id=$this->finalRestock($w,$products,'AUTO-1',[8,2]);
        $v2=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->value('payload');
        $this->travel(2)->days();
        $file=$this->workbook('','原备注',10,'TRACK-CA-001','2026-11-20','速达加拿大海外仓');
        $bytes=file_get_contents($file->getRealPath());
        $result=$this->importWorkbook($file);
        self::assertSame(1,$result['result']['auto_linked']);
        self::assertSame(0,$result['result']['pending_link']);
        self::assertSame('AUTO-1',$result['records'][0]['restockLink']['reference']);
        $this->assertDatabaseCount('independent_restock_scm_links',1);
        $projection=app(Supply::class)->forWarehouse($w);
        self::assertSame(8,$projection[$products[0]->id]['transit']);
        self::assertSame(0,$projection[$products[0]->id]['preparing']);
        self::assertSame(2,$projection[$products[1]->id]['transit']);
        $this->assertSame($v2,DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->value('payload'));
        $p=$this->preview(UploadedFile::fake()->createWithContent('same.xlsx',$bytes));
        self::assertTrue($p['duplicate']);
        $this->postJson('/logistics/restock/import/apply',['token'=>$p['token']])->assertOk()->assertJsonPath('result.duplicate',true);
        $update=$this->importWorkbook($this->workbook('','新备注',10,'TRACK-CA-001','2026-11-20','速达加拿大海外仓'));
        self::assertSame(1,$update['result']['already_linked']);
        $this->assertDatabaseCount('independent_restock_scm_links',1);
        $this->assertDatabaseCount('warehouse_inventory',0);
    }
    public function test_ambiguous_orders_are_not_guessed_but_explicit_reference_resolves(): void
    {
        [$w,$products]=$this->restockFixture();
        $id=$this->finalRestock($w,$products,'AUTO-2',[8,2]);
        $this->finalRestock($w,$products,'AUTO-3',[8,2]);
        $this->travel(2)->days();
        $result=$this->importWorkbook($this->workbook());
        self::assertSame(0,$result['result']['auto_linked']);
        self::assertSame(1,$result['result']['pending_link']);
        $this->assertDatabaseCount('scm_tracking_batches',1);
        $this->assertDatabaseCount('independent_restock_scm_links',0);
        $result=$this->importWorkbook($this->workbook('','ERP备货单号：AUTO-2'));
        self::assertSame(1,$result['result']['auto_linked']);
        $this->assertDatabaseHas('independent_restock_scm_links',['order_id'=>$id,'batch_id'=>$result['records'][0]['id']]);
        $this->assertDatabaseCount('independent_restock_scm_links',1);
    }
    public function test_unique_split_group_matches_only_when_all_batches_exhaust_v2(): void
    {
        [$w,$products]=$this->restockFixture();
        $id=$this->finalRestock($w,$products,'AUTO-GROUP',[16,4],2);
        $this->travel(3)->days();
        $result=$this->importWorkbook($this->workbook('','原备注',10,'TRACK-PART-FIRST','2026-11-20','MOREPLUS',true));
        self::assertSame(2,$result['result']['auto_linked']);
        self::assertSame(0,$result['result']['pending_link']);
        $this->assertDatabaseCount('independent_restock_scm_links',2);
        self::assertSame(2,DB::table('independent_restock_scm_links')->where('order_id',$id)->count());
        $projection=app(Supply::class)->forWarehouse($w);
        self::assertSame(16,$projection[$products[0]->id]['transit']);
        self::assertSame(0,$projection[$products[0]->id]['preparing']);
    }
    public function test_competing_shipments_for_one_order_are_not_guessed(): void
    {
        [$w,$products]=$this->restockFixture();
        $this->finalRestock($w,$products,'AUTO-ONE',[8,2]);
        $this->travel(3)->days();
        $result=$this->importWorkbook($this->workbook('','原备注',10,'TRACK-ONE','2026-11-20','MOREPLUS',true));
        self::assertSame(0,$result['result']['auto_linked']);
        self::assertSame(2,$result['result']['pending_link']);
        $this->assertDatabaseCount('scm_tracking_batches',2);
        $this->assertDatabaseCount('independent_restock_scm_links',0);
    }

    public function test_explicit_split_batches_and_older_unmatched_history_do_not_double_count(): void
    {
        [$w,$products]=$this->restockFixture();
        $id=$this->finalRestock($w,$products,'AUTO-SPLIT',[16,4]);
        $this->travel(4)->days();
        $old=$this->importWorkbook($this->workbook('','ERP备货单号：AUTO-SPLIT',10,'TRACK-OLD','2026-11-18'));
        self::assertSame(1,$old['result']['pending_link']);
        $first=$this->importWorkbook($this->workbook('','ERP备货单号：AUTO-SPLIT',10,'TRACK-PART1','2026-11-20'));
        self::assertSame(1,$first['result']['auto_linked']);
        $second=$this->importWorkbook($this->workbook('','ERP备货单号：AUTO-SPLIT',10,'TRACK-PART2','2026-11-21'));
        self::assertSame(1,$second['result']['auto_linked']);
        $extra=$this->importWorkbook($this->workbook('','ERP备货单号：AUTO-SPLIT',10,'TRACK-EXTRA','2026-11-22'));
        self::assertSame(1,$extra['result']['pending_link']);
        $this->assertDatabaseCount('scm_tracking_batches',4);
        $this->assertDatabaseCount('independent_restock_scm_links',2);
        $projection=app(Supply::class)->forWarehouse($w);
        self::assertSame(16,$projection[$products[0]->id]['transit']);
        self::assertSame(0,$projection[$products[0]->id]['preparing']);
        self::assertSame(16,$projection[$products[0]->id]['unlinked']);
        $this->assertDatabaseCount('warehouse_inventory',0);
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
