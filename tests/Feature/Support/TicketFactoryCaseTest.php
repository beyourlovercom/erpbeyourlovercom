<?php

namespace Tests\Feature\Support;

use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Experience\Controllers\TicketFactoryCaseController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class TicketFactoryCaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        config(['ticket_os.enabled'=>true,'ticket_os.simple_operations_enabled'=>true]);
        // Allows this slice to run locally before the aggregate branch wires its production routes.
        if (!Route::has('ticket-os.factory-cases.index')) {
            Route::middleware(['web','auth'])->prefix('/ticket-os/{ticket}/factory-cases')->group(function () {
                Route::get('/',[TicketFactoryCaseController::class,'index'])->name('ticket-os.factory-cases.index');
                Route::post('/',[TicketFactoryCaseController::class,'store']);
                Route::get('/{case}/evidence',[TicketFactoryCaseController::class,'evidence'])->whereNumber('case');
                Route::post('/{case}/export',[TicketFactoryCaseController::class,'export'])->whereNumber('case');
            });
        }
    }

    private function actor(bool $write, bool $read = true): User
    {
        $roles = Role::query()->create(['key'=>'t5-fixture-'.uniqid(),'label'=>'T5 synthetic']);
        foreach (array_merge($read?['customers.view','orders.view']:[], $write?['customers.operate']:[]) as $key) {
            $roles->permissions()->attach(Permission::query()->firstOrCreate(['key'=>$key],['label'=>$key]));
        }
        $user = User::factory()->create(['is_active'=>true]);
        $user->roles()->attach($roles);
        return $user;
    }

    private function fixture(User $actor, bool $guest = false): array
    {
        $customer = $guest ? null : DB::table('customers')->insertGetId(['name'=>'T5 synthetic']);
        $order = DB::table('orders')->insertGetId(['customer_id'=>$customer,'internal_order_number'=>'PRIVATE-T5-'.uniqid(),
            'external_order_number'=>'BYL-FRONT-1','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-15','order_status'=>'completed']);
        $item = DB::table('order_items')->insertGetId(['order_id'=>$order,'sku'=>'T5-SKU','product_summary'=>'Fixture item','quantity'=>2,'unit_price'=>12,'line_revenue'=>24]);
        $ticket = DB::table('support_tickets')->insertGetId(['customer_id'=>$customer,'subject'=>'T5 fixture','status'=>'open','priority'=>'normal','source_type'=>'manual']);
        DB::table('support_ticket_order_links')->insert(['support_ticket_id'=>$ticket,'order_id'=>$order,'linked_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
        $diag = DB::table('support_ticket_diagnoses')->insertGetId(['support_ticket_id'=>$ticket,'order_item_id'=>$item,
            'category'=>'function','symptom'=>'不开机','root_cause'=>'开关损坏','responsibility'=>'factory','verified_defective_units'=>1,'recorded_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
        return [$ticket,$order,$diag,$customer];
    }

    private function upload(string $extra = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('issue.pdf',"%PDF-1.4\nProblem fixture\n".$extra);
    }

    public function test_factory_records_sku_and_reason_appends_once_and_protects_evidence(): void
    {
        $actor=$this->actor(true);
        [$ticket,$order,$diag,$customer]=$this->fixture($actor);
        $prior=DB::table('order_note_entries')->insertGetId(['order_id'=>$order,'author_name'=>'Previous agent','body'=>'Keep this note','created_at'=>now(),'updated_at'=>now()]);
        $url='/ticket-os/'.$ticket.'/factory-cases';
        $post=['diagnosis_id'=>$diag,'replacement_quantity'=>1];
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->actor(false))->getJson($url)->assertOk()->assertJsonCount(0,'choices');
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(1,'choices')
            ->assertJsonPath('choices.0.diagnosis_id',$diag)
            ->assertJsonPath('choices.0.external_order_number','BYL-FRONT-1')
            ->assertJsonPath('choices.0.sku','T5-SKU')->assertJsonPath('choices.0.issue_reason','开关损坏')
            ->assertJsonMissingPath('choices.0.internal_order_number');
        $this->actingAs($this->actor(false))->postJson($url,$post+['evidence'=>$this->upload()])->assertForbidden();
        $this->actingAs($actor)->postJson($url,$post+['evidence'=>$this->upload()])->assertCreated()->assertJsonPath('created',true);
        $case=DB::table('support_ticket_factory_cases')->first();
        $this->assertSame('BYL-FRONT-1',$case->external_order_number);
        $this->assertSame('T5-SKU',$case->sku);
        $this->assertSame('开关损坏',$case->issue_reason);
        Storage::disk('local')->assertExists($case->evidence_path);
        $this->assertDatabaseHas('order_note_entries',['id'=>$prior,'body'=>'Keep this note']);
        $this->assertStringContainsString('开关损坏',DB::table('order_note_entries')->where('id',$case->order_note_entry_id)->value('body'));
        $this->postJson($url,$post+['evidence'=>$this->upload()])->assertOk()->assertJsonPath('created',false);
        $this->postJson($url,$post+['evidence'=>$this->upload('different')])->assertConflict();
        $this->assertDatabaseCount('order_note_entries',2);
        $this->assertDatabaseCount('support_ticket_factory_cases',1);
        $download=$url.'/'.$case->id.'/evidence';
        $this->getJson($url)->assertOk()->assertJsonPath('cases.0.id',$case->id)->assertJsonCount(0,'choices')->assertJsonMissingPath('cases.0.evidence_path');
        $this->get($download)->assertOk()->assertDownload('issue.pdf')->assertHeader('X-Content-Type-Options','nosniff');
        $this->actingAs($this->actor(false,false))->get($download)->assertForbidden();
        $other=DB::table('support_tickets')->insertGetId(['customer_id'=>$customer,'subject'=>'Unlinked ticket','status'=>'open','priority'=>'normal','source_type'=>'manual']);
        $this->actingAs($actor)->get('/ticket-os/'.$other.'/factory-cases/'.$case->id.'/evidence')->assertNotFound();
        DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket)->delete();
        $this->getJson($url)->assertOk()->assertJsonCount(0,'cases');
        $this->get($download)->assertNotFound();
    }

    public function test_guest_ticket_factory_case_uses_only_original_order_and_keeps_customer_unset(): void
    {
        $actor=$this->actor(true);
        [$ticket,$order,$diagnosis]=$this->fixture($actor,true);
        $url='/ticket-os/'.$ticket.'/factory-cases';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(1,'choices');
        $this->postJson($url,['diagnosis_id'=>$diagnosis,'replacement_quantity'=>1,'evidence'=>$this->upload()])->assertCreated();
        $case=DB::table('support_ticket_factory_cases')->where('support_ticket_id',$ticket)->first();
        $this->getJson($url)->assertOk()->assertJsonPath('cases.0.id',$case->id);
        $this->get($url.'/'.$case->id.'/evidence')->assertOk();
        $this->postJson($url.'/'.$case->id.'/export')->assertOk();
        $this->assertDatabaseHas('support_tickets',['id'=>$ticket,'customer_id'=>null]);
        $this->assertDatabaseHas('orders',['id'=>$order,'customer_id'=>null,'order_status'=>'completed']);
        $this->assertDatabaseCount('customers',0);
        DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket)->delete();
        $this->postJson($url.'/'.$case->id.'/export')->assertNotFound();
    }

    public function test_factory_export_contains_only_scoped_external_cells_and_preserves_the_template(): void
    {
        $actor = $this->actor(true);
        [$ticket,$order,$diagnosis,$customer] = $this->fixture($actor);
        $url = '/ticket-os/'.$ticket.'/factory-cases';
        $productId = DB::table('products')->insertGetId(['sku'=>'0000123','name'=>'Fixture public catalog product','is_active'=>true]);
        DB::table('orders')->where('id',$order)->update(['source_type'=>'woocommerce','external_order_number'=>'000123456789']);
        DB::table('order_items')->where('order_id',$order)->update([
            'product_id'=>$productId,'sku'=>'0000123','product_summary'=>'private order personalization customer@example.invalid',
        ]);
        DB::table('support_ticket_diagnoses')->where('id',$diagnosis)->update(['root_cause'=>'private internal note customer@example.invalid']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-31T20:00:00Z'));
        $this->actingAs($actor)->postJson($url,['diagnosis_id'=>$diagnosis,'replacement_quantity'=>1,'evidence'=>$this->upload()])
            ->assertCreated();
        $case = DB::table('support_ticket_factory_cases')->first();
        $download = $url.'/'.$case->id.'/export';
        $this->getJson($download)->assertMethodNotAllowed();
        $this->actingAs($this->actor(false,false))->postJson($download)->assertForbidden();
        $another = DB::table('support_tickets')->insertGetId(['customer_id'=>$customer,'subject'=>'Other','status'=>'open','priority'=>'normal','source_type'=>'manual']);
        $this->actingAs($actor)->postJson('/ticket-os/'.$another.'/factory-cases/'.$case->id.'/export')->assertNotFound();
        config(['ticket_os.simple_operations_enabled'=>false]);
        $this->postJson($download)->assertNotFound();
        config(['ticket_os.simple_operations_enabled'=>true]);
        $this->postJson($download,['factory_details'=>'email my-client@example.invalid'])->assertUnprocessable()->assertJsonValidationErrors('factory_details');
        $this->postJson($download,['factory_details'=>'请联系 123-456-7890'])->assertUnprocessable()->assertJsonValidationErrors('factory_details');
        $this->postJson($download,['factory_details'=>str_repeat('字',241)])->assertUnprocessable()->assertJsonValidationErrors('factory_details');

        foreach ([''=>'功能失效','=坏掉'=>'=坏掉'] as $input=>$expected) {
            $response = $this->postJson($download,['factory_details'=>$input])->assertOk()->assertDownload('factory-after-sales.xlsx')
                ->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->assertHeader('X-Content-Type-Options','nosniff');
            $file = tempnam(sys_get_temp_dir(),'factory-xlsx-');
            try {
                file_put_contents($file,$response->streamedContent());
                $book = IOFactory::createReader('Xlsx')->load($file);
                $sheet = $book->getActiveSheet();
                self::assertSame(['2027年'],$book->getSheetNames());
                self::assertSame([
                    ['日期','平台','订单号','购买产品','SKU','补货数量','问题明细','处理方式','寄回单号','处理进度','处理结果'],
                    ['2027-01-01','WooCommerce','000123456789','Fixture public catalog product','0000123',1,$expected,'工厂补货',null,null,null],
                ],$sheet->rangeToArray('A1:K2',null,false,false));
                foreach (['C','E','G'] as $column) self::assertSame(DataType::TYPE_STRING,$sheet->getCell($column.'2')->getDataType());
                self::assertSame(DataType::TYPE_NUMERIC,$sheet->getCell('F2')->getDataType());
                self::assertSame('FBE5D6',$sheet->getStyle('A1')->getFill()->getStartColor()->getRGB());
                self::assertSame(30.75,$sheet->getRowDimension(1)->getRowHeight());
                self::assertSame('A1:K2',$sheet->getAutoFilter()->getRange());
                $book->disconnectWorksheets();
            } finally { unlink($file); }
        }

        $csv=$this->get($url.'/export-csv')->assertOk()->streamedContent();
        self::assertStringStartsWith("\xEF\xBB\xBF",$csv);
        self::assertStringContainsString("'000123456789",$csv);
        self::assertStringContainsString("'0000123",$csv);
        self::assertStringContainsString('功能失效',$csv);
        self::assertStringNotContainsString('customer@example.invalid',$csv);
        self::assertStringNotContainsString($case->evidence_path,$csv);
        $this->get('/ticket-os/factory-cases/export-csv?period=month&month=2027-01')->assertForbidden();
        $actor->roles()->first()->permissions()->attach(Permission::query()->firstOrCreate(['key'=>'analysis.view'],['label'=>'analysis.view']));
        $actor=$actor->fresh();
        $global=$this->actingAs($actor)->get('/ticket-os/factory-cases/export-csv?period=month&month=2027-01')->assertOk()->streamedContent();
        // Current cutoff is exclusive; advance after creation to include the newly registered case.
        $this->travel(1)->minute();
        $global=$this->get('/ticket-os/factory-cases/export-csv?period=month&month=2027-01')->assertOk()->streamedContent();
        self::assertStringContainsString("'0000123",$global);
        $historic=$this->get('/ticket-os/factory-cases/export-csv?period=month&month=2026-12')->assertOk()->streamedContent();
        self::assertStringNotContainsString("'0000123",$historic);
        $this->assertDatabaseCount('order_note_entries',1);
        self::assertEquals($case,DB::table('support_ticket_factory_cases')->first());
        DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket)->delete();
        $this->postJson($download)->assertNotFound();
    }

    public function test_feature_off_wrong_quantity_and_unlinked_item_fail_before_writes(): void
    {
        $actor=$this->actor(true);
        [$ticket,$order,$diag]=$this->fixture($actor);
        $url='/ticket-os/'.$ticket.'/factory-cases';
        $this->actingAs($actor);
        config(['ticket_os.simple_operations_enabled'=>false]);
        $this->getJson($url)->assertNotFound();
        config(['ticket_os.simple_operations_enabled'=>true]);
        DB::table('support_ticket_diagnoses')->where('id',$diag)->update(['root_cause'=>'   ']);
        $this->getJson($url)->assertOk()->assertJsonPath('choices.0.issue_reason','不开机');
        DB::table('orders')->where('id',$order)->update(['external_order_number'=>null]);
        $this->getJson($url)->assertOk()->assertJsonCount(0,'choices');
        DB::table('orders')->where('id',$order)->update(['external_order_number'=>'BYL-FRONT-1']);
        $this->postJson($url,['diagnosis_id'=>$diag,'replacement_quantity'=>2,'evidence'=>$this->upload()])->assertUnprocessable();
        DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket)->delete();
        $this->getJson($url)->assertOk()->assertJsonCount(0,'choices');
        $this->postJson($url,['diagnosis_id'=>$diag,'replacement_quantity'=>1,'evidence'=>$this->upload()])->assertNotFound();
        $this->assertDatabaseCount('order_note_entries',0);
        $this->assertDatabaseCount('support_ticket_factory_cases',0);
        $this->assertSame([],Storage::disk('local')->allFiles('ticket-os/factory-evidence'));
    }

    public function test_csv_aggregates_distinct_case_evidence_per_order_sku_without_creating_compensation(): void
    {
        $actor=$this->actor(true);
        [$ticket,$order,$diag]=$this->fixture($actor);
        $url='/ticket-os/'.$ticket.'/factory-cases';
        $this->actingAs($actor)->postJson($url,['diagnosis_id'=>$diag,'replacement_quantity'=>1,'evidence'=>$this->upload()])->assertCreated();
        $item=DB::table('support_ticket_diagnoses')->where('id',$diag)->value('order_item_id');
        $second=DB::table('support_ticket_diagnoses')->insertGetId(['support_ticket_id'=>$ticket,'order_item_id'=>$item,
            'category'=>'structure','symptom'=>'Other synthetic','responsibility'=>'factory','verified_defective_units'=>1,
            'recorded_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
        $this->postJson($url,['diagnosis_id'=>$second,'replacement_quantity'=>1,'evidence'=>$this->upload('second')])->assertCreated();
        $csv=$this->get($url.'/export-csv')->assertOk()->streamedContent();
        $fp=fopen('php://memory','r+');fwrite($fp,substr($csv,3));rewind($fp);
        $header=fgetcsv($fp,0,',','"','');$values=fgetcsv($fp,0,',','"','');$row=array_combine($header,$values);
        self::assertFalse(fgetcsv($fp,0,',','"',''));fclose($fp);
        self::assertSame('2',$row['故障数量（件）']);
        self::assertSame('',$row['已补偿数量（件）']);
        self::assertSame('',$row['待补偿数量（件）']);
        self::assertSame('',$row['赔偿进度']);
        self::assertSame(2,substr_count($row['证据文件'],'证据登记#'));
        self::assertStringContainsString('结构问题',$row['质量问题原因']);
        $this->assertDatabaseCount('support_ticket_factory_cases',2);
    }

}
