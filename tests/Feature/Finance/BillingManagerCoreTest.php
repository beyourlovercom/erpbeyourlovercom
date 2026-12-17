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

final class BillingManagerCoreTest extends TestCase
{
    use RefreshDatabase;
    private function employee(array $permissions):User{
        $role=Role::create(['key'=>'bm-'.uniqid(),'label'=>'Billing UAT']);
        foreach($permissions as $key)$role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $user=User::factory()->create(['is_active'=>true]);$user->roles()->attach($role);return $user;
    }
    private function warehouse(string $code):Warehouse{
        return Warehouse::firstOrCreate(['code'=>$code],['name'=>$code,'slug'=>strtolower($code),'country_code'=>'US','type'=>'overseas','is_active'=>true]);
    }
    private function input(int $generation,string $contents='fee,amount\nshipping,10',?string $token=null):array{
        return ['bill'=>UploadedFile::fake()->createWithContent('bill.csv',str_replace('\\n',"\n",$contents)),'generation'=>$generation,'currency'=>'USD','declared_amount'=>'10.00','request_id'=>$token??(string)Str::uuid()];
    }
    public function test_default_off_and_explicit_scope():void{
        $this->withoutVite();
        $user=$this->employee(['billing.domestic']);
        $this->actingAs($user)->getJson('/accounting/billing-manager')->assertNotFound();
        config(['billing_manager.enabled'=>true]);
        foreach(config('billing_manager.codes') as $code)$this->warehouse($code);
        $this->get('/accounting/billing-manager?month=2026-11')->assertOk()->assertInertia(fn(Assert $p)=>$p->component('Finance/BillingManager')->where('canViewRates',false)->has('warehouses',1)->where('warehouses.0.code','FACTORY')->has('warehouses.0.cells',12));
        $both=$this->employee(['billing.domestic','logistics.view']);
        $this->actingAs($both)->get('/accounting/billing-manager')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('canViewRates',true)->has('warehouses',1));
        $over=$this->employee(['billing.overseas']);
        $this->actingAs($over)->get('/accounting/billing-manager?month=2026-11')->assertOk()->assertInertia(fn(Assert $p)=>$p->has('warehouses',5));
        $review=$this->employee(['billing.review']);
        $this->actingAs($review)->get('/accounting/billing-manager?month=2026-11')->assertOk()->assertInertia(fn(Assert $p)=>$p->has('warehouses',6)->where('canReview',true));
        $generic=$this->employee(['module.accounting','module.logistics']);
        $this->actingAs($generic)->getJson('/accounting/billing-manager')->assertForbidden();
    }
    public function test_current_version_replace_review_and_download():void{
        $this->withoutVite();Storage::fake('billing_originals');config(['billing_manager.enabled'=>true]);
        $w=$this->warehouse('FACTORY');$other=$this->warehouse('US-LA');
        $liang=$this->employee(['billing.domestic']);$dede=$this->employee(['billing.overseas']);$finance=$this->employee(['billing.review']);$monitor=$this->employee(['billing.monitor']);
        $base='/accounting/billing-manager/'.$w->id.'/2026-11';
        $token=(string)Str::uuid();
        $this->actingAs($liang)->postJson('/accounting/billing-manager/'.$other->id.'/2026-11/upload',$this->input(0))->assertNotFound();
        $a=$this->postJson($base.'/upload',$this->input(0,token:$token))->assertOk()->assertJsonPath('generation',1)->json('id');
        $this->postJson($base.'/upload',$this->input(0,token:$token))->assertOk()->assertJsonPath('id',$a)->assertJsonPath('replayed',true);
        $this->postJson($base.'/upload',$this->input(0,'fee,amount\nshipping,20'))->assertConflict();
        $this->postJson($base.'/approve',['version_id'=>$a,'generation'=>1])->assertForbidden();
        $this->actingAs($dede)->getJson($base.'/original/'.$a)->assertNotFound();
        $this->actingAs($monitor)->getJson($base.'/original/'.$a)->assertForbidden();
        $this->actingAs($finance)->postJson($base.'/approve',['version_id'=>$a,'generation'=>1])->assertOk();
        $this->get($base.'/original/'.$a)->assertOk()->assertDownload('bill.csv');
        $b=$this->actingAs($liang)->postJson($base.'/upload',$this->input(1,'fee,amount\nshipping,20'))->assertOk()->assertJsonPath('generation',2)->json('id');
        $this->assertDatabaseCount('warehouse_monthly_bills',1);
        $this->assertDatabaseCount('warehouse_monthly_bill_versions',2);
        $this->assertDatabaseHas('warehouse_monthly_bills',['current_version_id'=>$b,'generation'=>2]);
        $this->assertDatabaseHas('warehouse_monthly_bill_versions',['id'=>$b,'approved_at'=>null]);
        $this->actingAs($finance)->postJson($base.'/approve',['version_id'=>$a,'generation'=>1])->assertConflict();
        $this->get($base)->assertOk()->assertInertia(fn(Assert $p)=>$p->component('Finance/BillingManagerReview')->where('current.id',$b)->where('current.approved_at',null)->has('history',2));
        $this->postJson($base.'/approve',['version_id'=>$b,'generation'=>2])->assertOk();
        $this->assertDatabaseCount('shipment_carrier_billing',0);
        $this->assertDatabaseCount('warehouse_bill_import_batches',0);
        $this->assertDatabaseCount('logistics_cost_snapshots',0);
        $v=DB::table('warehouse_monthly_bill_versions')->where('id',$b)->first();
        Storage::disk('billing_originals')->put($v->storage_path,'corrupt');
        $this->getJson($base.'/original/'.$b)->assertConflict();
    }
    public function test_manual_original_with_external_workbook_references_is_archived_but_never_parsed():void
    {
        Storage::fake('billing_originals');
        config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $w=$this->warehouse('FACTORY');
        $operator=$this->employee(['billing.domestic']);
        $finance=$this->employee(['billing.review','accounting.view','analysis.view']);
        $base='/accounting/billing-manager/'.$w->id.'/2026-11';
        $path=tempnam(sys_get_temp_dir(),'bill-external-reference-');
        try {
            $book=new \PhpOffice\PhpSpreadsheet\Spreadsheet;
            $book->getActiveSheet()->setCellValue('A1','Monthly warehouse bill');
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $zip=new \ZipArchive;
            self::assertTrue($zip->open($path));
            $zip->addFromString('xl/externalLinks/externalLink1.xml','<externalLink/>');
            $zip->close();
            $upload=static fn()=>new UploadedFile($path,'monthly-fixture.xlsx',null,null,true);
            $sha=hash_file('sha256',$path);
            try{
                app(\App\Modules\Finance\Application\BillingOriginalValidator::class)->inspect($upload());
                self::fail('Automated inspection accepted workbook references');
            }catch(\Illuminate\Validation\ValidationException $e){
                self::assertArrayHasKey('bill',$e->errors());
            }
            $id=$this->actingAs($operator)->postJson($base.'/upload',array_replace($this->input(0),['bill'=>$upload()]))->assertOk()->assertJsonPath('generation',1)->json('id');
            $version=DB::table('warehouse_monthly_bill_versions')->where('id',$id)->sole();
            self::assertSame($sha,$version->sha256);
            self::assertSame(file_get_contents($path),Storage::disk('billing_originals')->get($version->storage_path));
            self::assertNull($version->approved_at);
            $this->actingAs($finance)->getJson($base.'/fee-preview')->assertOk()
                ->assertJsonPath('preview.status','manual')->assertJsonPath('preview.reason','WORKBOOK_REQUIRES_MANUAL_REVIEW');
            $this->assertDatabaseCount('warehouse_bill_import_batches',0);
            $this->assertDatabaseCount('shipment_carrier_billing',0);
        } finally {
            unlink($path);
        }
    }
    public function test_invalid_file_and_cross_month_do_not_replace():void{
        Storage::fake('billing_originals');config(['billing_manager.enabled'=>true]);
        $w=$this->warehouse('FACTORY');$u=$this->employee(['billing.domestic']);$base='/accounting/billing-manager/'.$w->id;
        $this->actingAs($u)->postJson($base.'/2026-11/upload',$this->input(0))->assertOk();
        $this->postJson($base.'/2026-12/upload',$this->input(0))->assertConflict();
        $this->postJson($base.'/2026-12/upload',$this->input(0)+['ack_cross_month'=>true])->assertOk();
        $bad=$this->input(1);$bad['bill']=UploadedFile::fake()->createWithContent('bad.xlsx','not a workbook');
        $this->postJson($base.'/2026-11/upload',$bad)->assertUnprocessable();
        $this->assertDatabaseCount('warehouse_monthly_bill_versions',2);
        $this->assertDatabaseHas('warehouse_monthly_bills',['warehouse_id'=>$w->id,'generation'=>1]);
    }
    public function test_legacy_domestic_writes_fail_closed_when_core_enabled():void{
        config(['billing_manager.enabled'=>true]);$u=$this->employee(['logistics.operate','analysis.view','accounting.view']);
        $this->actingAs($u)->postJson('/logistics/cost-bill-upload',['month'=>'2026-11'])->assertConflict();
        $this->postJson('/accounting/logistics-cost/publish/1',['month'=>'2026-11'])->assertConflict();
        $this->postJson('/accounting/warehouse-billing/upload',[])->assertConflict();
    }
    public function test_restore_previous_bytes_and_monitor_redaction():void{
        $this->withoutVite();Storage::fake('billing_originals');config(['billing_manager.enabled'=>true]);
        $w=$this->warehouse('FACTORY');$u=$this->employee(['billing.domestic']);$f=$this->employee(['billing.review']);$m=$this->employee(['billing.monitor']);
        $base='/accounting/billing-manager/'.$w->id.'/2026-11';
        $this->actingAs($u)->postJson($base.'/upload',$this->input(0))->assertOk();
        $this->postJson($base.'/upload',$this->input(1))->assertConflict();
        $this->assertCount(1,Storage::disk('billing_originals')->allFiles());
        $this->postJson($base.'/upload',$this->input(1,'fee,amount\nshipping,20'))->assertOk();
        $this->postJson($base.'/upload',$this->input(2))->assertConflict();
        $this->assertCount(2,Storage::disk('billing_originals')->allFiles());
        $v=$this->postJson($base.'/upload',$this->input(2)+['restore_reason'=>'财务复核原件'])->assertOk()->json('id');
        $this->actingAs($f)->postJson($base.'/approve',['version_id'=>$v,'generation'=>3])->assertOk();
        $this->actingAs($m)->get('/accounting/billing-manager?month=2026-11')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('warehouses.0.cells.10.state','approved')->missing('warehouses.0.cells.10.original_name')->missing('warehouses.0.cells.10.declared_amount')->missing('warehouses.0.cells.10.version_id'));
        $this->getJson($base)->assertForbidden();
        $this->postJson($base.'/approve',['version_id'=>$v,'generation'=>3])->assertForbidden();
        $this->assertDatabaseCount('warehouse_monthly_bill_versions',3);
        $this->assertDatabaseCount('warehouse_monthly_bills',1);
    }
    public function test_old_warehouse_http_writers_and_cost_visibility():void{
        $this->withoutVite();config(['billing_manager.enabled'=>true]);$w=$this->warehouse('US-LA');
        $u=$this->employee(['inventory.view','inventory.warehouses.manage','analysis.view','accounting.view']);
        $this->actingAs($u)->get('/inventory/us-la')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('billingManagerCore',true)->where('costCenter.months',[])->where('billReconciliationHistory',[]));
        $this->postJson('/inventory/us-la/costs/batch-import/preview',[])->assertForbidden();
        $this->postJson('/inventory/us-la/costs/batch-import/apply',[])->assertConflict();
        $this->postJson('/inventory/us-la/costs/import/apply',[])->assertConflict();
        $this->postJson('/inventory/us-la/costs/reconciliation/1/apply',[])->assertConflict();
        $this->postJson('/inventory/us-la/costs/historical-review/apply',[])->assertConflict();
        $this->postJson('/inventory/us-la/costs/historical-review/shipments/apply',[])->assertConflict();
        $this->postJson('/inventory/us-la/costs',[])->assertForbidden();
        $this->getJson('/accounting/warehouse-billing/original/1')->assertForbidden();
    }
    public function test_legacy_service_entry_points_reject_writes():void{
        config(['billing_manager.enabled'=>true]);$w=$this->warehouse('FACTORY');
        $calls=[
          fn()=>app(\App\Modules\Finance\Application\LogisticsCostSnapshots::class)->publish('2026-11',1,1),
          fn()=>app(\App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService::class)->apply('/nonexistent',$w,null,'domestic-b007'),
          fn()=>app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalBillBatchReviewService::class)->apply($w,[],$this->employee(['billing.review'])),
          fn()=>app(\App\Modules\Finance\Application\WarehouseBillingCenter::class)->archive(UploadedFile::fake()->createWithContent('bill.csv','fake'),1),
        ];
        foreach($calls as $call){try{$call();$this->fail('legacy write accepted');}catch(\RuntimeException $e){$this->assertSame('billing_manager_legacy_write_disabled',$e->getMessage());}}
        $this->assertDatabaseCount('warehouse_bill_import_batches',0);
        $this->assertDatabaseCount('logistics_cost_snapshots',0);
    }
}
