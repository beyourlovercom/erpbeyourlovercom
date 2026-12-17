<?php
namespace Tests\Feature\Finance;
use App\Models\{Permission,Role,User};
use App\Modules\Finance\Application\{BillingManagerTrends,LogisticsCostSnapshots,LogisticsCostWebsiteReader};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage,Http};
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class BillingManagerFinanceTest extends TestCase
{
    use RefreshDatabase;
    private function employee(array $permissions):User{
        $r=Role::create(['key'=>'bm-fin-'.uniqid(),'label'=>'Billing finance fixture']);
        foreach($permissions as $key)$r->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $u=User::factory()->create(['is_active'=>true]);$u->roles()->attach($r);return $u;
    }
    private function warehouse(string $code):Warehouse{
        return Warehouse::firstOrCreate(['code'=>$code],['name'=>$code,'slug'=>strtolower($code),'country_code'=>'US','type'=>'overseas','is_active'=>true]);
    }
    private function upload(string $base,int $gen,string $text):int{
        return $this->postJson($base.'/upload',['bill'=>UploadedFile::fake()->createWithContent('bill.csv',$text),'generation'=>$gen,'request_id'=>(string)Str::uuid(),'currency'=>'CNY'])->assertOk()->json('id');
    }
    private function evidence(int $id,int $generation,string $customer,string $kol,string $total,int $rev=0):array{
        return ['version_id'=>$id,'generation'=>$generation,'expected_revision'=>$rev,'original_total'=>$total,'amounts'=>['customer'=>$customer,'kol'=>$kol,'storage'=>'0','inbound'=>'0','sea'=>'0','air'=>'0','other'=>'0'],'reference'=>'Synthetic original rows and owner classification reviewed.','confirmed'=>true];
    }
    private function sales(string $month,int $fen,bool $complete=true,bool $strict=true):void{
        app(LogisticsCostSnapshots::class)->sales($month,['known_sales_fen'=>$fen,'complete'=>$complete,'pagination_verified'=>$strict,'observed_at'=>now()->toIso8601String()],1);
    }
    public function test_current_evidence_replacement_and_same_source():void{
        $this->withoutVite();Storage::fake('billing_originals');config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        foreach(config('billing_manager.codes') as $code)$this->warehouse($code);
        $w=$this->warehouse('US-SM');$u=$this->employee(['billing.overseas']);$f=$this->employee(['billing.review','accounting.view','analysis.view']);$m=$this->employee(['billing.monitor']);
        $base='/accounting/billing-manager/'.$w->id.'/2026-11';$trend='/accounting/billing-manager/warehouse-trends?warehouse='.$w->id.'&year=2026&mode=actual';
        $this->actingAs($u);$a=$this->upload($base,0,"fee,amount\nshipping,21900");
        $this->getJson($base.'/fee-preview')->assertForbidden();
        $this->getJson($trend)->assertForbidden();
        $this->postJson($base.'/verify-fees',$this->evidence($a,1,'19800','2100','21900'))->assertForbidden();
        $this->actingAs($m)->getJson($trend)->assertForbidden();
        $this->actingAs($f)->getJson($base.'/fee-preview')->assertOk()->assertJsonPath('preview.status','manual');
        $this->postJson($base.'/verify-fees',$this->evidence($a,1,'19800','2100','21900'))->assertConflict();
        $this->postJson($base.'/approve',['version_id'=>$a,'generation'=>1])->assertOk();
        $this->postJson($base.'/verify-fees',$this->evidence($a,1,'19800','2000','21900'))->assertUnprocessable();
        $this->postJson($base.'/verify-fees',$this->evidence($a,1,'19800','2100','21900'))->assertOk()->assertJsonPath('head_pending',true);
        $this->postJson($base.'/verify-fees',$this->evidence($a,1,'19800','2100','21900'))->assertConflict();
        $this->sales('2026-11',25000000);
        $this->get($trend)->assertOk()->assertInertia(fn(Assert $p)=>$p->component('Finance/BillingManagerTrends')->where('report.rows.10.fee_fen',2190000)->where('report.rows.10.ratio_percent',8.76)->where('report.summary.fee_months',1)->where('report.rows.10.delta_fen',null));
        $this->get('/accounting/billing-manager/warehouse-trends/export?warehouse='.$w->id.'&year=2026&mode=actual')->assertOk()->assertDownload('warehouse-trends-US-SM-2026-actual.csv');
        $company=app(BillingManagerTrends::class)->company('2026-11','2026-11')['2026-11'];
        self::assertSame(1980000,$company['summary']['customer']['fee_fen']);self::assertNull($company['summary']['ratio_percent']);
        $assessment=app(BillingManagerTrends::class)->year($w->id,2026,'assessment');self::assertNull($assessment['rows'][10]['fee_fen']);
        $this->actingAs($u);$b=$this->upload($base,1,"fee,amount\nshipping,20900");
        $this->actingAs($f)->get($trend)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('report.rows.10.state','pending')->where('report.rows.10.fee_fen',null)->where('report.rows.10.ratio_percent',null));
        $this->postJson($base.'/verify-fees',$this->evidence($a,1,'19800','2100','21900'))->assertConflict();
        $this->postJson($base.'/approve',['version_id'=>$b,'generation'=>2])->assertOk();
        $this->postJson($base.'/verify-fees',$this->evidence($b,2,'18800','2100','20900'))->assertOk();
        $this->get($trend)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('report.rows.10.fee_fen',2090000)->where('report.rows.10.ratio_percent',8.36));
        $this->assertDatabaseCount('warehouse_bill_fee_evidence',2);
        $this->assertDatabaseCount('warehouse_bill_import_batches',0);
        $this->assertDatabaseCount('shipment_carrier_billing',0);
        $this->assertDatabaseCount('warehouse_cost_entries',0);
        $this->sales('2026-11',25000001,false,false);
        $this->get($trend)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('report.rows.10.fee_fen',2090000)->where('report.rows.10.ratio_percent',null));
    }
    public function test_cross_year_signed_amounts_and_weighted_ratio():void{
        $this->withoutVite();Storage::fake('billing_originals');config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $w=$this->warehouse('CA');$u=$this->employee(['billing.overseas']);$f=$this->employee(['billing.review','accounting.view','analysis.view']);
        foreach([['2025-12','100'],['2026-01','200'],['2026-02','-20'],['2026-04','500']] as [$m,$amount]){
            $base='/accounting/billing-manager/'.$w->id.'/'.$m;$this->actingAs($u);$id=$this->upload($base,0,"fee,amount\nshipping,".$amount);
            $this->actingAs($f)->postJson($base.'/approve',['version_id'=>$id,'generation'=>1])->assertOk();
            $this->postJson($base.'/verify-fees',$this->evidence($id,1,$amount,'0',$amount))->assertOk();
        }
        foreach([['2025-12',100000],['2026-01',100000],['2026-02',200000],['2026-04',0]] as [$m,$fen])$this->sales($m,$fen);
        $service=app(BillingManagerTrends::class);DB::enableQueryLog();DB::flushQueryLog();
        $r=$service->year($w->id,2026,'actual');$queries=count(DB::getQueryLog());DB::disableQueryLog();
        self::assertLessThanOrEqual(12,$queries);self::assertSame(10000,$r['rows'][0]['delta_fen']);self::assertSame(100.0,$r['rows'][0]['delta_percent']);self::assertSame(10.0,$r['rows'][0]['delta_pp']);
        self::assertSame(-2000,$r['rows'][1]['fee_fen']);self::assertSame(-1.0,$r['rows'][1]['ratio_percent']);self::assertNull($r['rows'][2]['fee_fen']);self::assertNull($r['rows'][3]['delta_fen']);self::assertNull($r['rows'][3]['ratio_percent']);
        self::assertSame(3,$r['summary']['fee_months']);self::assertSame(2,$r['summary']['ratio_months']);self::assertSame(6.0,$r['summary']['weighted_ratio']);
    }
    public function test_strict_website_pagination_headers_and_refund_observation():void{
        config(['services.woocommerce.url'=>'https://woo-fixture.invalid','services.woocommerce.consumer_key'=>'synthetic','services.woocommerce.consumer_secret'=>'synthetic']);
        Http::preventStrayRequests();
        $order=['id'=>123,'parent_id'=>0,'status'=>'completed','currency'=>'CNY','date_created_gmt'=>'2026-11-02T00:00:00','date_modified_gmt'=>'2026-11-05T00:00:00','date_paid_gmt'=>'2026-11-03T00:00:00','total'=>'110','total_tax'=>'10','refunds'=>[]];
        Http::fake(['https://woo-fixture.invalid/*'=>Http::sequence()->push([$order],200,[])->push([$order],200,['X-WP-Total'=>'1','X-WP-TotalPages'=>'1'])]);
        $r=app(LogisticsCostWebsiteReader::class)->month('2026-11');self::assertFalse($r['complete']);self::assertFalse($r['pagination_verified']);self::assertSame(10000,$r['known_sales_fen']);
        $r=app(LogisticsCostWebsiteReader::class)->month('2026-11');self::assertTrue($r['complete']);self::assertSame(10000,$r['known_sales_fen']);self::assertSame('fixed',$r['fx_evidence']['CNY']['source']);
    }
    public function test_domestic_observation_is_current_version_bound_and_not_certified():void
    {
        $this->withoutVite();Storage::fake('billing_originals');config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $w=$this->warehouse('FACTORY');$u=$this->employee(['billing.domestic']);$f=$this->employee(['billing.review','accounting.view','analysis.view']);
        $base='/accounting/billing-manager/'.$w->id.'/2026-11';
        $book=new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $book->getActiveSheet()->setTitle('速达')->fromArray([['发货日期','追踪单号','订单号','部门','金额'],['2026-11-02','4PXTEST01','C123-007','B站007',100],['2026-11-03','4PXTEST02','KOL123-007','B站007',40],['2026-11-04','4PXTEST03','UNKNOWN','B站007',10]]);
        $path=tempnam(sys_get_temp_dir(),'bm-domestic-');
        try{
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $this->actingAs($u);$id=$this->postJson($base.'/upload',['bill'=>new UploadedFile($path,'bill.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true),'generation'=>0,'request_id'=>(string)Str::uuid(),'currency'=>'CNY'])->assertOk()->json('id');
            $refresh='/accounting/billing-manager/warehouse-trends/refresh-domestic';
            $this->postJson($refresh,['year'=>2026])->assertForbidden();
            $this->actingAs($f)->postJson($base.'/approve',['version_id'=>$id,'generation'=>1])->assertOk();
            $this->sales('2026-11',1000000);
            $this->postJson($refresh,['year'=>2026])->assertOk()->assertJsonPath('months',1);
            // Simulate MySQL's JSON object reordering without changing the observation.
            $audit=DB::table('audit_records')->where('action','billing.domestic_classification.observed')->sole();
            $reordered=json_decode($audit->after,true,512,JSON_THROW_ON_ERROR);
            $reordered=array_reverse($reordered,true);$reordered['independent']=array_reverse($reordered['independent'],true);
            DB::table('audit_records')->where('id',$audit->id)->update(['after'=>json_encode($reordered,JSON_THROW_ON_ERROR)]);

            $this->postJson($refresh,['year'=>2026])->assertOk();
            self::assertSame(1,DB::table('audit_records')->where('action','billing.domestic_classification.observed')->count());
            $r=app(BillingManagerTrends::class)->year($w->id,2026,'actual')['rows'][10];
            self::assertSame(15000,$r['domestic_observation']['total_fen']);self::assertSame(10000,$r['domestic_observation']['customer_fen']);self::assertSame(4000,$r['domestic_observation']['kol_fen']);self::assertSame(1000,$r['domestic_observation']['unassigned_fen']);self::assertSame(1.0,$r['domestic_observation']['observed_customer_ratio']);self::assertNull($r['ratio_percent']);self::assertNull($r['fee_fen']);
            $this->assertDatabaseCount('warehouse_bill_fee_evidence',0);$this->assertDatabaseCount('order_cost_entries',0);
            $this->actingAs($u);$this->upload($base,1,'fee,amount'.PHP_EOL.'shipping,100');
            $r=app(BillingManagerTrends::class)->year($w->id,2026,'actual')['rows'][10];self::assertNull($r['domestic_observation']);
        }finally{if(is_file($path))unlink($path);$book->disconnectWorksheets();}
    }
    public function test_new_york_historical_chart_does_not_certify_or_mutate_bills():void
    {
        $this->withoutVite();Storage::fake('billing_originals');config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $w=$this->warehouse('US-NY');$u=$this->employee(['billing.overseas']);$f=$this->employee(['billing.review','accounting.view','analysis.view']);
        $archive=app(\App\Modules\Finance\Application\BillingManagerArchive::class);
        $obs=app(\App\Modules\Finance\Application\HistoricalBillManagementObservation::class);
        $rows=[];
        foreach(range(2,10) as $i){
            $month=sprintf('2026-%02d',$i);
            $id=$archive->upload($w,$month,UploadedFile::fake()->createWithContent('invoice.csv',"fee,amount\nshipping,$i"),['generation'=>0,'request_id'=>(string)Str::uuid(),'currency'=>'USD'],$u)['id'];
            $version=$archive->version($archive->slot($w->id,$month),$id);
            $rows[$month]=['version_id'=>(int)$id,'sha256'=>$version->sha256,'period_from'=>$i===2?'2026-01-01':$month.'-01',
                'period_to'=>$month.'-28','customer_shipping'=>350000,'customer_operation'=>25000,'kol_shipping'=>50000,
                'kol_operation'=>5000,'storage'=>15000,'other'=>5000,'invoice_total'=>450000,'default_rows'=>1,'default_usd'=>12000];
        }
        self::assertTrue($obs->recordOwnerApprovedBatch($w,2026,$rows,'TEST-NY-APPROVAL-001'));
        self::assertFalse($obs->recordOwnerApprovedBatch($w,2026,$rows,'TEST-NY-APPROVAL-001'));
        $link='/accounting/billing-manager/warehouse-trends?warehouse='.$w->id.'&year=2026&mode=actual';
        $this->actingAs($u)->get($link)->assertForbidden();
        $this->actingAs($f)->get($link)->assertOk()->assertInertia(fn(Assert $p)=>$p
            ->where('historicalObservation.covered',9)->where('historicalObservation.months.0.period_from','2026-01-01')
            ->where('historicalObservation.months.0.original_approved',false)->where('historicalObservation.months.0.customer_operation',25000)
            ->where('report.rows.1.fee_fen',null)->where('report.rows.1.ratio_percent',null));
        self::assertNull($obs->year($this->warehouse('US-LA'),2026));
        self::assertNull($obs->year($w,2025));
        $this->assertDatabaseCount('warehouse_bill_fee_evidence',0);
        $this->assertDatabaseCount('order_cost_entries',0);
        $this->assertDatabaseCount('shipment_carrier_billing',0);
        self::assertSame(0,DB::table('warehouse_monthly_bill_versions')->whereNotNull('approved_at')->count());
        $archive->upload($w,'2026-02',UploadedFile::fake()->createWithContent('changed.csv',"fee,amount\nshipping,99"),['generation'=>1,'request_id'=>(string)Str::uuid(),'currency'=>'USD'],$u);
        $this->get($link)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('historicalObservation.covered',8)
            ->where('historicalObservation.expected',9)->where('historicalObservation.months.0.month','2026-03'));
        $this->assertDatabaseHas('audit_records',['action'=>\App\Modules\Finance\Application\HistoricalBillManagementObservation::ACTION,'actor_id'=>null,'source'=>'system']);
    }
    public function test_moreplus_historical_chart_preserves_original_and_observation_boundaries():void
    {
        $this->withoutVite();
        Storage::fake('billing_originals');
        config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $w=$this->warehouse('US-LA'); $other=$this->warehouse('US-NY');
        $u=$this->employee(['billing.overseas']);
        $f=$this->employee(['billing.review','accounting.view','analysis.view']);
        $archive=app(\App\Modules\Finance\Application\BillingManagerArchive::class);
        $obs=app(\App\Modules\Finance\Application\HistoricalBillManagementObservation::class);
        $rows=[];
        foreach(range(1,10) as $i) {
            $month=sprintf('2026-%02d',$i);
            $id=$archive->upload($w,$month,UploadedFile::fake()->createWithContent('invoice.csv',"fee,amount\nshipping,$i"),
                ['generation'=>0,'request_id'=>(string)Str::uuid(),'currency'=>'USD'],$u)['id'];
            $v=$archive->version($archive->slot($w->id,$month),$id);
            $rows[$month]=['version_id'=>(int)$id,'sha256'=>$v->sha256,'period_from'=>$month.'-01',
                'period_to'=>$month.'-28','customer_shipping'=>350000,'customer_operation'=>25000,'kol_shipping'=>50000,
                'kol_operation'=>5000,'storage'=>15000,'other'=>-5000,'invoice_total'=>440000,'default_rows'=>2,'default_usd'=>12000];
            if ($i===2) $archive->approve($w,$month,(int)$id,1,$f);
        }

        try {
            $obs->recordOwnerApprovedBatch($w,2026,array_slice($rows,1,null,true),'TEST-LA-WRONG-SCOPE');
            self::fail('Missing January did not fail closed');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Unexpected historical billing periods',$e->getMessage());
        }
        self::assertTrue($obs->recordOwnerApprovedBatch($w,2026,$rows,'TEST-LA-APPROVAL-001'));
        self::assertFalse($obs->recordOwnerApprovedBatch($w,2026,$rows,'TEST-LA-APPROVAL-001'));
        self::assertNull($obs->year($other,2026));
        self::assertNull($obs->year($w,2025));
        $link='/accounting/billing-manager/warehouse-trends?warehouse='.$w->id.'&year=2026&mode=actual';
        $this->actingAs($u)->get($link)->assertForbidden();
        $this->actingAs($f)->get($link)->assertOk()->assertInertia(fn(Assert $p)=>$p
            ->where('warehouse.code','US-LA')->where('historicalObservation.covered',10)->where('historicalObservation.expected',10)
            ->where('historicalObservation.months.0.month','2026-01')->where('historicalObservation.months.0.original_approved',false)
            ->where('historicalObservation.months.1.original_approved',true)->where('historicalObservation.months.0.other',-5000)
            ->where('report.rows.10.fee_fen',null)->where('report.rows.11.fee_fen',null)->where('report.summary.fee_months',0));
        $this->assertDatabaseCount('warehouse_bill_fee_evidence',0);
        $this->assertDatabaseCount('order_cost_entries',0);
        $this->assertDatabaseCount('shipment_carrier_billing',0);
        self::assertSame(1,DB::table('warehouse_monthly_bill_versions')->whereNotNull('approved_at')->count());
        $archive->upload($w,'2026-01',UploadedFile::fake()->createWithContent('revision.csv',"fee,amount\nshipping,99"),
            ['generation'=>1,'request_id'=>(string)Str::uuid(),'currency'=>'USD'],$u);
        $this->get($link)->assertOk()->assertInertia(fn(Assert $p)=>$p
            ->where('historicalObservation.covered',9)->where('historicalObservation.months.0.month','2026-02'));
    }

}
