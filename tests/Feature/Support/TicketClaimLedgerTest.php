<?php

namespace Tests\Feature\Support;

use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Customers\Infrastructure\Models\Customer;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TicketClaimLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['ticket_os.enabled'=>true]);
    }

    private function user(array $keys):User
    {
        $role=Role::query()->create(['key'=>'claim-test-'.uniqid(),'label'=>'Synthetic']);
        foreach($keys as $key)$role->permissions()->attach(Permission::query()->firstOrCreate(['key'=>$key],['label'=>$key]));
        $user=User::factory()->create(['is_active'=>true]);
        $user->roles()->attach($role);
        return $user;
    }

    private function order(Customer $customer,array $extra=[]):Order
    {
        return Order::query()->create(array_merge(['customer_id'=>$customer->id,'internal_order_number'=>'CL-'.uniqid(),'erp_order_id'=>'CL-'.uniqid(),
            'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-14','order_status'=>'shipped','currency'=>'USD'],$extra));
    }

    private function fixture(string $reason='lost'):array
    {
        $actor=$this->user(['customers.view','customers.operate','orders.view','analysis.view']);
        $customer=Customer::query()->create(['name'=>'Synthetic customer','source_type'=>'manual']);
        $root=$this->order($customer);
        $replacement=$this->order($customer,['order_kind'=>'fulfillment_derived','fulfillment_parent_id'=>$root->id,'fulfillment_role'=>'replacement','fulfillment_reason'=>$reason,'fulfillment_suffix'=>'R1']);
        $product=Product::query()->create(['sku'=>'CL-'.uniqid(),'name'=>'Synthetic product','product_type'=>'simple']);
        $line=['product_id'=>$product->id,'product_summary'=>'Synthetic product','sku'=>$product->sku,'quantity'=>1,'unit_price'=>'25.00','line_revenue'=>'25.00'];
        $item=$root->items()->create($line);$replacement->items()->create($line);
        $wh1=Warehouse::query()->create(['code'=>'CL-'.uniqid(),'slug'=>'cl-'.uniqid(),'name'=>'Synthetic Original','country_code'=>'US','is_active'=>true]);
        $wh2=Warehouse::query()->create(['code'=>'CL-'.uniqid(),'slug'=>'cl-'.uniqid(),'name'=>'Synthetic Replacement','country_code'=>'US','is_active'=>true]);
        $shipment=$root->shipment()->create(['warehouse_id'=>$wh1->id,'carrier'=>'USPS','tracking_number'=>'CL-'.uniqid(),'shipment_status'=>'shipped','shipped_at'=>now()]);
        $replacement->shipment()->create(['warehouse_id'=>$wh2->id,'carrier'=>'USPS','tracking_number'=>'CL-R-'.uniqid(),'shipment_status'=>'shipped','shipped_at'=>now()]);
        $this->actingAs($actor)->post('/ticket-os',['subject'=>'Synthetic complaint','priority'=>'normal','order_id'=>$root->id])->assertRedirect();
        $ticket=SupportTicket::query()->latest('id')->firstOrFail();
        $this->post('/ticket-os/'.$ticket->id.'/orders',['order_number'=>$replacement->erp_order_id])->assertRedirect();
        $a=$replacement->costEntries()->create(['cost_type'=>'product_cost','amount'=>'80.00','currency'=>'USD','status'=>'confirmed','provenance'=>'confirmed_manual']);
        $b=$replacement->costEntries()->create(['cost_type'=>'last_mile_cost','amount'=>'50.00','currency'=>'USD','status'=>'confirmed','provenance'=>'actual']);
        return compact('actor','customer','root','replacement','item','shipment','wh1','wh2','ticket','a','b');
    }

    private function createLogistics(array $f):int
    {
        $this->post('/ticket-os/'.$f['ticket']->id.'/claims',['kind'=>'logistics','replacement_order_id'=>$f['replacement']->id,
            'original_shipment_id'=>$f['shipment']->id,'evidence_reference'=>'Synthetic carrier loss confirmation','deadline'=>'2026-12-13'])->assertRedirect();
        return (int)DB::table('support_claims')->latest('id')->value('id');
    }

    private function event(int $id,string $action,array $extra=[]):array
    {
        return array_merge(['operation_id'=>(string)Str::uuid(),'action'=>$action,'evidence_reference'=>'Synthetic evidence','occurred_on'=>now()->toDateString()],$extra);
    }

    public function test_logistics_full_ledger_partial_payment_idempotency_and_original_warehouse():void
    {
        $f=$this->fixture();$id=$this->createLogistics($f);$url='/ticket-os/claims/'.$id;
        $this->assertDatabaseHas('support_claims',['id'=>$id,'warehouse_id'=>$f['wh1']->id,'original_shipment_id'=>$f['shipment']->id,'state'=>'draft']);
        $this->get($url)->assertOk()->assertInertia(fn($p)=>$p->component('Customers/Support/ClaimDetail')->has('candidates',2)->where('identity.original_warehouse_id',$f['wh1']->id));
        $this->get('/ticket-os/claims?kind=logistics&overdue=1')->assertOk()->assertInertia(fn($p)=>$p->has('claims.data',1));
        $this->postJson('/ticket-os/'.$f['ticket']->id.'/claims',['kind'=>'logistics','replacement_order_id'=>$f['replacement']->id,'original_shipment_id'=>$f['shipment']->id,'evidence_reference'=>'Duplicate'])->assertStatus(409);
        $this->post($url.'/events',$this->event($id,'prepare',['cost_ids'=>[$f['a']->id,$f['b']->id],'responsibility_bps'=>10000,'other_recovery'=>'0']))->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'state'=>'ready','net_minor'=>13000,'requested_minor'=>13000,'currency'=>'USD']);
        $this->post($url.'/events',$this->event($id,'submit'))->assertRedirect();
        $this->post($url.'/events',$this->event($id,'acknowledge'))->assertRedirect();
        $this->post($url.'/events',$this->event($id,'dispute'))->assertRedirect();
        $this->postJson($url.'/events',$this->event($id,'confirm',['amount'=>'130.01']))->assertStatus(422);
        $this->post($url.'/events',$this->event($id,'confirm',['amount'=>'100.00']))->assertRedirect();
        $receipt=$this->event($id,'receive',['amount'=>'40.00','receipt_reference'=>'SYN-R1','receipt_method'=>'cash']);
        $this->post($url.'/events',$receipt)->assertRedirect();
        $this->post($url.'/events',$receipt)->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'state'=>'partial','received_minor'=>4000,'confirmed_minor'=>10000]);
        $this->postJson($url.'/events',$this->event($id,'receive',['amount'=>'1','receipt_reference'=>'syn-r1','receipt_method'=>'cash']))->assertStatus(409);
        $this->postJson($url.'/events',$this->event($id,'receive',['amount'=>'60.01','receipt_reference'=>'SYN-R2','receipt_method'=>'cash']))->assertStatus(422);
        $this->post($url.'/events',$this->event($id,'receive',['amount'=>'60','receipt_reference'=>'SYN-R2','receipt_method'=>'purchase_offset']))->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'state'=>'settled','received_minor'=>10000]);
        self::assertSame(7,DB::table('support_claim_events')->count());
        self::assertSame(2,DB::table('support_claim_costs')->count());
        self::assertSame('open',$f['ticket']->fresh()->status);
        self::assertSame('80.00',$f['a']->fresh()->amount);
        $f['a']->update(['amount'=>'100.00']);
        $this->assertDatabaseHas('support_claim_costs',['claim_id'=>$id,'source_entry_id'=>$f['a']->id,'amount_minor'=>8000]);
    }

    public function test_unverified_cost_mixed_currency_and_cross_order_cost_fail_closed():void
    {
        $f=$this->fixture();$id=$this->createLogistics($f);$url='/ticket-os/claims/'.$id.'/events';
        $other=$f['root']->costEntries()->create(['cost_type'=>'product_cost','amount'=>'20','currency'=>'USD','status'=>'confirmed','provenance'=>'actual']);
        $payload=['responsibility_bps'=>5000,'other_recovery'=>'0'];
        $this->postJson($url,$this->event($id,'prepare',$payload+['cost_ids'=>[$other->id]]))->assertStatus(422);
        $f['b']->update(['provenance'=>'estimated_reference']);
        $this->postJson($url,$this->event($id,'prepare',$payload+['cost_ids'=>[$f['a']->id,$f['b']->id]]))->assertStatus(422);
        $f['b']->update(['provenance'=>'actual','currency'=>'CNY']);
        $this->postJson($url,$this->event($id,'prepare',$payload+['cost_ids'=>[$f['a']->id,$f['b']->id]]))->assertStatus(422);
        self::assertSame(0,DB::table('support_claim_costs')->count());
        $this->assertDatabaseHas('support_claims',['id'=>$id,'state'=>'draft']);
        $this->post($url,$this->event($id,'prepare',['responsibility_bps'=>5000,'other_recovery'=>'20','cost_ids'=>[$f['a']->id]]))->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'net_minor'=>6000,'requested_minor'=>3000]);
    }

    public function test_factory_requires_specific_diagnosis_and_operator_attested_company():void
    {
        $f=$this->fixture('damaged');
        $company=Company::query()->create(['name'=>'Synthetic Factory','legal_name'=>'Synthetic Factory Ltd','status'=>'active']);
        $url='/ticket-os/'.$f['ticket']->id;
        $this->postJson($url.'/claims',['kind'=>'factory','replacement_order_id'=>$f['replacement']->id,'company_id'=>$company->id,'evidence_reference'=>'Synthetic PO proof'])->assertStatus(422);
        $this->post($url.'/diagnoses',['category'=>'function','symptom'=>'Synthetic issue','root_cause'=>'Verified test defect','responsibility'=>'factory','evidence_reference'=>'TEST-DEFECT','order_item_id'=>$f['item']->id])->assertRedirect();
        $diagnosis=DB::table('support_ticket_diagnoses')->value('id');
        $input=['kind'=>'factory','replacement_order_id'=>$f['replacement']->id,'company_id'=>$company->id,'diagnosis_id'=>$diagnosis,'evidence_reference'=>'Synthetic PO proves production identity'];
        $this->post($url.'/claims',$input)->assertRedirect();
        $id=(int)DB::table('support_claims')->value('id');
        $this->assertDatabaseHas('support_claims',['id'=>$id,'kind'=>'factory','company_id'=>$company->id,'counterparty_name'=>'Synthetic Factory Ltd']);
        $this->postJson($url.'/claims',$input)->assertStatus(409);
        $this->get('/ticket-os/claims/'.$id)->assertOk()->assertInertia(fn($p)=>$p->where('identity.factory_identity_source','operator_attested')->where('identity.sku',$f['item']->sku));
        $this->post('/ticket-os/claims/'.$id.'/events',$this->event($id,'prepare',['cost_ids'=>[$f['a']->id],'responsibility_bps'=>7500,'other_recovery'=>'0']))->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'requested_minor'=>6000]);
    }

    public function test_duplicate_tracking_across_orders_and_changed_replacement_are_rejected():void
    {
        $first=$this->fixture();$id=$this->createLogistics($first);
        $second=$this->fixture();
        $second['shipment']->update(['tracking_number'=>strtolower($first['shipment']->tracking_number)]);
        $this->postJson('/ticket-os/'.$second['ticket']->id.'/claims',['kind'=>'logistics','replacement_order_id'=>$second['replacement']->id,
            'original_shipment_id'=>$second['shipment']->id,'evidence_reference'=>'Synthetic duplicate'])->assertStatus(409);
        $first['replacement']->update(['fulfillment_parent_id'=>$second['root']->id,'fulfillment_suffix'=>'R2']);
        $this->actingAs($first['actor'])->get('/ticket-os/claims/'.$id)->assertOk()->assertInertia(fn($p)=>$p->has('candidates',0));
        $this->postJson('/ticket-os/claims/'.$id.'/events',$this->event($id,'prepare',['cost_ids'=>[$first['a']->id],'responsibility_bps'=>10000,'other_recovery'=>'0']))->assertStatus(409);
        self::assertSame(1,DB::table('support_claims')->count());
        self::assertSame(0,DB::table('support_claim_costs')->count());
    }

    private function reportBook(string $url): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $response=$this->get($url)->assertOk();
        $bytes=$response->streamedContent();
        $path=tempnam(sys_get_temp_dir(),'ticket-report-');
        file_put_contents($path,$bytes);
        try{return (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx)->load($path);}finally{unlink($path);}
    }

    public function test_reports_month_cutoff_carry_currency_scope_snapshot_and_xlsx():void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-30 04:00:00','UTC'));
        $f=$this->fixture();$id=$this->createLogistics($f);$url='/ticket-os/claims/'.$id.'/events';
        $this->post($url,$this->event($id,'prepare',['cost_ids'=>[$f['a']->id,$f['b']->id],'responsibility_bps'=>10000,'other_recovery'=>'0']))->assertRedirect();
        $this->post($url,$this->event($id,'submit'))->assertRedirect();
        $this->post($url,$this->event($id,'confirm',['amount'=>'100']))->assertRedirect();
        $this->post($url,$this->event($id,'receive',['amount'=>'40','receipt_reference'=>'OCT-001','receipt_method'=>'cash']))->assertRedirect();
        $this->travelTo(\Carbon\Carbon::parse('2026-10-31 16:00:00','UTC')); // Nov 1 midnight Beijing
        $this->post($url,$this->event($id,'receive',['amount'=>'60','receipt_reference'=>'NOV-001','receipt_method'=>'purchase_offset']))->assertRedirect();
        $g=$this->fixture();$second=$this->createLogistics($g);
        $g['a']->update(['currency'=>'CNY']);
        $this->post('/ticket-os/claims/'.$second.'/events',$this->event($second,'prepare',['cost_ids'=>[$g['a']->id],'responsibility_bps'=>10000,'other_recovery'=>'0']))->assertRedirect();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-14 08:00:00','UTC'));
        $query='mode=month&from=2026-11-01';
        $this->actingAs($f['actor'])->get('/ticket-os/reports?'.$query)->assertOk()->assertInertia(fn($p)=>$p
            ->where('claims.row_count',2)->where('claims.rows.0.opening_confirmed_due',6000)->where('claims.rows.0.period_received',6000)
            ->where('claims.rows.0.ending_confirmed_due',0)->where('claims.rows.0.state','settled')->where('claims.totals.0.currency','CNY')->where('claims.totals.1.currency','USD'));
        $this->get('/ticket-os/reports?mode=month&from=2026-10-01')->assertOk()->assertInertia(fn($p)=>$p
            ->where('claims.rows.0.state','partial')->where('claims.rows.0.ending_confirmed_due',6000)->where('claims.rows.0.period_received',4000));
        $this->getJson('/ticket-os/reports/export?'.$query.'&report=external&kind=logistics')->assertStatus(422);
        $book=$this->reportBook('/ticket-os/reports/export?'.$query.'&report=external&kind=logistics&target_id='.$f['wh1']->id);
        self::assertSame(['对账说明','分币种汇总','追偿明细','对象与问题汇总','历史未结'],$book->getSheetNames());
        $sheet=$book->getSheetByName('追偿明细');
        self::assertSame('CLM-'.$id,$sheet->getCell('A2')->getValue());self::assertSame(2,$sheet->getHighestDataRow());
        self::assertSame(60.0,(float)$sheet->getCell('R2')->getValue());self::assertSame(0.0,(float)$sheet->getCell('S2')->getValue());
        self::assertStringNotContainsString('Synthetic carrier loss confirmation',json_encode($sheet->toArray()));
        self::assertStringNotContainsString($g['shipment']->tracking_number,json_encode($sheet->toArray()));
        $book->disconnectWorksheets();
        $this->postJson('/ticket-os/reports/freeze',['mode'=>'month','from'=>'2026-11-01'])->assertForbidden();
        $admin=$this->user(['customers.view','customers.operate','orders.view','analysis.view','system.permissions.manage']);
        $this->actingAs($admin)->post('/ticket-os/reports/freeze',['mode'=>'month','from'=>'2026-11-01'])->assertRedirect();
        $snap=DB::table('support_claim_monthly_snapshots')->first();
        self::assertSame(hash('sha256',$snap->payload),$snap->payload_sha256);
        $this->postJson('/ticket-os/reports/freeze',['mode'=>'month','from'=>'2026-11-01'])->assertStatus(409);
        $this->postJson('/ticket-os/reports/freeze',['mode'=>'month','from'=>'2026-12-01'])->assertStatus(422);
        $this->get('/ticket-os/reports?'.$query.'&snapshot_id='.$snap->id)->assertOk()->assertInertia(fn($p)=>$p->where('claims.snapshot_id',$snap->id)->where('claims.row_count',2));
        $this->actingAs($f['actor'])->get('/ticket-os/reports?'.$query.'&snapshot_id='.$snap->id)->assertForbidden();
        $this->travelBack();
    }

    public function test_factory_external_report_excludes_drafts_and_free_text():void
    {
        $f=$this->fixture('damaged');
        $url='/ticket-os/'.$f['ticket']->id;
        $company=Company::query()->create(['name'=>'Synthetic Factory','status'=>'active']);
        $this->post($url.'/diagnoses',['category'=>'function','symptom'=>'Synthetic defect','root_cause'=>'Private customer detail example@test.invalid','responsibility'=>'factory','evidence_reference'=>'PRIVATE-EVIDENCE','order_item_id'=>$f['item']->id])->assertRedirect();
        $d=DB::table('support_ticket_diagnoses')->value('id');
        $this->post($url.'/claims',['kind'=>'factory','replacement_order_id'=>$f['replacement']->id,'diagnosis_id'=>$d,'company_id'=>$company->id,'evidence_reference'=>'Private proof'])->assertRedirect();
        $id=(int)DB::table('support_claims')->value('id');
        $query='/ticket-os/reports/export?mode=month&from='.now('Asia/Shanghai')->toDateString().'&report=external&kind=factory&target_id='.$company->id;
        $book=$this->reportBook($query);
        self::assertSame(1,$book->getSheetByName('追偿明细')->getHighestDataRow());$book->disconnectWorksheets();
        $this->post('/ticket-os/claims/'.$id.'/events',$this->event($id,'prepare',['cost_ids'=>[$f['a']->id],'responsibility_bps'=>7500,'other_recovery'=>'0']))->assertRedirect();
        $book=$this->reportBook($query);$sheet=$book->getSheetByName('追偿明细');
        self::assertSame('待提交',$sheet->getCell('J2')->getValue());self::assertSame('功能故障',$sheet->getCell('F2')->getValue());
        self::assertSame(60.0,(float)$sheet->getCell('M2')->getValue());
        $raw=json_encode(array_map(fn($s)=>$s->toArray(),$book->getAllSheets()),JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('example@test.invalid',$raw);self::assertStringNotContainsString('PRIVATE-EVIDENCE',$raw);
        $book->disconnectWorksheets();
    }

    public function test_operations_report_uses_audit_actor_and_formula_safe_workbook():void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-02 04:00:00','UTC'));
        $f=$this->fixture('damaged');
        $url='/ticket-os/'.$f['ticket']->id;
        $operator=$this->user(['customers.view','customers.operate','orders.view']);
        $operator->update(['name'=>'=1+1']);
        $this->travelTo(\Carbon\Carbon::parse('2026-11-02 06:00:00','UTC'));
        $this->actingAs($operator)->patch($url,['subject'=>'Synthetic complaint','priority'=>'normal','status'=>'resolved'])->assertRedirect();
        $this->post($url.'/diagnoses',['category'=>'function','symptom'=>'Synthetic issue','responsibility'=>'unconfirmed','order_item_id'=>$f['item']->id])->assertRedirect();
        $this->post($url.'/diagnoses',['category'=>'function','symptom'=>'Synthetic issue again','responsibility'=>'unconfirmed','order_item_id'=>$f['item']->id])->assertRedirect();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-14 08:00:00','UTC'));
        $q='mode=week&from=2026-11-03';
        $this->get('/ticket-os/reports?'.$q)->assertOk()->assertInertia(fn($p)=>$p->where('operations.period.from','2026-11-02')->where('operations.period.to','2026-11-08')
            ->where('operations.summary.new',1)->where('operations.summary.resolved',1)->where('operations.quality.0.events',2)->where('operations.quality.0.tickets',1)
            ->where('operations.staff.1.name','=1+1')->where('operations.staff.1.avg_resolution_hours',2)->where('claims',null));
        $book=$this->reportBook('/ticket-os/reports/export?'.$q.'&report=operations');
        self::assertSame(4,$book->getSheetCount());
        $cell=$book->getSheetByName('员工处理')->getCell('A3');
        self::assertSame('=1+1',$cell->getValue());self::assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING,$cell->getDataType());
        $book->disconnectWorksheets();
        $this->get('/ticket-os/reports/export?'.$q.'&report=claims')->assertForbidden();
        $this->travelBack();
    }

    public function test_claim_finance_scope_and_default_off():void
    {
        $f=$this->fixture();$id=$this->createLogistics($f);
        $reader=$this->user(['customers.view','orders.view','customers.operate']);
        $this->actingAs($reader)->get('/ticket-os/claims')->assertForbidden();
        $this->get('/ticket-os/claims/'.$id)->assertForbidden();
        $this->postJson('/ticket-os/claims/'.$id.'/events',$this->event($id,'submit'))->assertForbidden();
        $this->get('/ticket-os/'.$f['ticket']->id)->assertOk()->assertInertia(fn($p)=>$p->where('canViewClaims',false)->has('claimLinks',0));
        config(['ticket_os.enabled'=>false]);
        $this->actingAs($f['actor'])->get('/ticket-os/claims')->assertNotFound();
    }
}
