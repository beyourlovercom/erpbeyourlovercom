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
        if($action==='prepare'&&!isset($extra['cost_revisions'])){
            $claim=DB::table('support_claims')->where('id',$id)->first();
            $reader=app(\App\Modules\Support\Application\TicketOS\ClaimLedger::class);
            // Invalid source rows still carry a placeholder so backend checks actual scope/provenance first.
            $extra['cost_revisions']=array_fill_keys($extra['cost_ids']??[],str_repeat('0',64));
            foreach($reader->candidates(auth()->user(),$claim) as $candidate)if(in_array($candidate['id'],$extra['cost_ids']??[]))$extra['cost_revisions'][$candidate['id']]=$candidate['revision'];
        }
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
        $this->postJson($url.'/claims',['kind'=>'factory','factory_proof_type'=>'purchase_order','factory_proof_reference'=>'SYN-PO-001','replacement_order_id'=>$f['replacement']->id,'company_id'=>$company->id,'evidence_reference'=>'Synthetic PO proof'])->assertStatus(422);
        $this->post($url.'/diagnoses',['category'=>'function','symptom'=>'Synthetic issue','root_cause'=>'Verified test defect','responsibility'=>'factory','evidence_reference'=>'TEST-DEFECT','order_item_id'=>$f['item']->id])->assertRedirect();
        $diagnosis=DB::table('support_ticket_diagnoses')->value('id');
        $input=['kind'=>'factory','factory_proof_type'=>'purchase_order','factory_proof_reference'=>'SYN-PO-001','replacement_order_id'=>$f['replacement']->id,'company_id'=>$company->id,'diagnosis_id'=>$diagnosis,'evidence_reference'=>'Synthetic PO proves production identity'];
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
        $this->post($url.'/claims',['kind'=>'factory','factory_proof_type'=>'purchase_order','factory_proof_reference'=>'SYN-PO-001','replacement_order_id'=>$f['replacement']->id,'diagnosis_id'=>$d,'company_id'=>$company->id,'evidence_reference'=>'Private proof'])->assertRedirect();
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

    public function test_reversal_requires_authority_preserves_original_and_moves_balance_in_current_month():void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-20 04:00:00','UTC'));
        $f=$this->fixture();$id=$this->createLogistics($f);$url='/ticket-os/claims/'.$id.'/events';
        $this->post($url,$this->event($id,'prepare',['cost_ids'=>[$f['a']->id],'responsibility_bps'=>10000,'other_recovery'=>'0']))->assertRedirect();
        $this->post($url,$this->event($id,'submit'))->assertRedirect();
        $this->post($url,$this->event($id,'confirm',['amount'=>'80']))->assertRedirect();
        $this->post($url,$this->event($id,'receive',['amount'=>'80','receipt_reference'=>'REV-ORIGINAL','receipt_method'=>'cash']))->assertRedirect();
        $original=DB::table('support_claim_events')->where('event_type','receive')->first();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-10 04:00:00','UTC'));
        $payload=$this->event($id,'reverse_receipt',['reverses_event_id'=>$original->id,'receipt_reference'=>'REV-CORRECTION']);
        $this->postJson($url,$payload)->assertForbidden();
        $admin=$this->user(['customers.view','customers.operate','orders.view','analysis.view','system.permissions.manage']);
        $this->actingAs($admin)->post($url,$payload)->assertRedirect();
        $this->post($url,$payload)->assertRedirect();
        $this->postJson($url,$this->event($id,'reverse_receipt',['reverses_event_id'=>$original->id,'receipt_reference'=>'REV-AGAIN']))->assertStatus(409);
        $this->assertDatabaseHas('support_claims',['id'=>$id,'received_minor'=>0,'confirmed_minor'=>8000,'state'=>'confirmed']);
        $this->assertDatabaseHas('support_claim_events',['id'=>$original->id,'event_type'=>'receive','amount_minor'=>8000]);
        $this->assertDatabaseHas('support_claim_events',['reverses_event_id'=>$original->id,'event_type'=>'reverse_receipt','amount_minor'=>8000]);
        $this->get('/ticket-os/reports?mode=month&from=2026-11-01')->assertOk()->assertInertia(fn($p)=>$p->where('claims.rows.0.state','settled')->where('claims.rows.0.ending_confirmed_due',0));
        $this->get('/ticket-os/reports?mode=month&from=2026-12-01')->assertOk()->assertInertia(fn($p)=>$p->where('claims.rows.0.period_received',-8000)->where('claims.rows.0.ending_confirmed_due',8000));
        $this->travelBack();
    }

    public function test_paid_cohort_counts_root_paid_units_and_distinct_latest_factory_lines():void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-10 04:00:00','UTC'));
        $f=$this->fixture('damaged');
        $f['root']->update(['source_type'=>'woocommerce']);
        $f['root']->financials()->create(['currency'=>'USD','provider_order_status'=>'processing','paid_at'=>now(),'provider_order_total'=>'25.00','amount_paid'=>'25.00']);
        $f['item']->update(['quantity'=>3]);
        $url='/ticket-os/'.$f['ticket']->id.'/diagnoses';
        $data=['category'=>'function','symptom'=>'Synthetic defect','root_cause'=>'Verified synthetic cause','responsibility'=>'factory','evidence_reference'=>'EVIDENCE','order_item_id'=>$f['item']->id];
        $this->post($url,$data)->assertRedirect();$this->post($url,$data)->assertRedirect();
        $this->get('/ticket-os/reports?mode=month&from=2026-11-01')->assertOk()->assertInertia(fn($p)=>$p->has('operations.sales_cohort',1)->where('operations.sales_cohort.0.paid_units',3)->where('operations.sales_cohort.0.paid_lines',1)->where('operations.sales_cohort.0.factory_issue_lines',1)->where('operations.sales_cohort.0.affected_line_pct',100));
        $f['root']->financials()->update(['provider_order_status'=>'refunded']);
        $this->get('/ticket-os/reports?mode=month&from=2026-11-01')->assertOk()->assertInertia(fn($p)=>$p->has('operations.sales_cohort',0));
        $this->travelBack();
    }

    public function test_mail_reference_offline_denies_write_and_mock_reauthorizes_each_read():void
    {
        $f=$this->fixture();
        $actor=$f['actor'];$ticket=$f['ticket'];
        $input=['mailbox_ref'=>'box-1','thread_ref'=>'thread-1','audience'=>'customer'];
        $offline=app(\App\Modules\Support\Application\TicketOS\MailReferenceService::class);
        try{$offline->link($actor,$ticket,$input);self::fail('Offline must not write');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){self::assertSame(503,$e->getStatusCode());}
        $this->app->instance(\App\Modules\Support\Application\TicketOS\MailThreadReader::class,new \App\Modules\Support\Application\TicketOS\MockMailThreadReader([[$actor->id,'box-1','thread-1']]));
        $service=app(\App\Modules\Support\Application\TicketOS\MailReferenceService::class);
        $id=$service->link($actor,$ticket,$input);self::assertSame($id,$service->link($actor,$ticket,$input));
        self::assertCount(1,$service->visible($actor,$ticket)['links']);
        $other=$this->user(['customers.view','orders.view','customers.operate']);
        self::assertCount(0,$service->visible($other,$ticket)['links']);
        self::assertSame(['available'=>false,'links'=>[]],$offline->visible($actor,$ticket));
        self::assertSame(1,DB::table('support_ticket_mail_links')->count());
        try{$service->link($actor,$ticket,array_merge($input,['audience'=>'factory']));self::fail('Audience mismatch');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){self::assertSame(409,$e->getStatusCode());}
    }

    public function test_native_ticket_mail_real_loopback_reference_and_scope():void
    {
        $python=getenv('BYL_MAIL_TEST_PYTHON');
        if(!$python)$this->markTestSkipped('Explicit isolated Python required.');
        $f=$this->fixture();$actor=$f['actor'];$url='/ticket-os/'.$f['ticket']->id.'/mail';
        $other=$this->user(['customers.view','customers.operate','orders.view']);
        $reader=$this->user(['customers.view','orders.view']);
        $admin=$this->user(['system.permissions.manage']);
        $root=sys_get_temp_dir().'/byl-ticket-mail-fixture-'.bin2hex(random_bytes(12));
        mkdir($root,0700);$root=realpath($root);$key=random_bytes(32);
        $keyFile=$root.'/signing.key';file_put_contents($keyFile,$key);chmod($keyFile,0600);
        $process=new \Symfony\Component\Process\Process([$python,base_path('apps/byl-mail-center/tests/serve_ticket_fixture.py')],base_path(),['BYL_FIXTURE_ROOT'=>$root,'BYL_FIXTURE_ACTOR'=>'erp-'.$actor->id,'BYL_FIXTURE_ADMIN'=>'erp-'.$admin->id,'BYL_FIXTURE_SIGNING_KEY'=>base64_encode($key),'PYTHONDONTWRITEBYTECODE'=>'1']);
        $process->setTimeout(40);
        try{
            $process->start();self::assertTrue($process->waitUntil(fn($type,$out)=>$type===\Symfony\Component\Process\Process::OUT&&preg_match('/^\d+\s*$/D',$out)));
            config(['byl_mail_center.pilot'=>true,'byl_mail_center.transport'=>'loopback','byl_mail_center.endpoint'=>'http://127.0.0.1:'.trim($process->getOutput()),'byl_mail_center.signing_key'=>'','byl_mail_center.signing_key_file'=>$keyFile,'ticket_os.mail_integration'=>true]);
            $inbox='/ticket-os/mail/inbox';
            $this->getJson($inbox)->assertOk()->assertJsonCount(2,'mailboxes');
            $thread=$this->getJson($inbox.'?mailbox_ref=customer')->assertOk()->json('threads.0');
            $factory=$this->getJson($inbox.'?mailbox_ref=factory')->assertOk()->json('threads.0');
            $input=['mailbox_ref'=>'customer','thread_ref'=>$thread,'audience'=>'customer'];
            $id=$this->postJson($url,$input)->assertOk()->json('id');
            $this->postJson($url,$input)->assertOk()->assertJsonPath('id',$id);
            $this->postJson($url,array_merge($input,['audience'=>'factory']))->assertStatus(409);
            $this->postJson($url,array_merge($input,['thread_ref'=>$factory]))->assertForbidden();
            $this->getJson($url)->assertOk()->assertJsonCount(1,'links');
            $msg=$this->getJson($url.'/'.$id)->assertOk()->json('messages.0.id');
            $this->getJson($url.'/'.$id.'?message_ref='.$msg)->assertOk()->assertHeader('Cache-Control','no-store, private')->assertJsonPath('subject','Synthetic customer')->assertJsonPath('text','fixture-customer')->assertDontSee('fixture-factory');
            $this->getJson($url.'/'.$id.'?message_ref='.$factory)->assertForbidden();
            $this->actingAs($other)->getJson($url)->assertOk()->assertJsonCount(0,'links');
            $this->getJson($url.'/'.$id)->assertForbidden();
            $this->postJson($url,$input)->assertForbidden();
            $this->actingAs($actor);
            $this->post('/ticket-os',['subject'=>'Synthetic second ticket','priority'=>'normal'])->assertRedirect();
            $second=SupportTicket::query()->latest('id')->firstOrFail();
            $this->getJson('/ticket-os/'.$second->id.'/mail/'.$id)->assertNotFound();
            $gateway=app(\App\Modules\Identity\Application\MailCenterSettingsGateway::class);
            $grant=fn($user,$read)=>$gateway->call($admin,'POST','/v1/mailboxes/customer/grants',['actor'=>'erp-'.$user->id,'read'=>$read,'send'=>false,'manage'=>false]);
            self::assertSame(200,$grant($reader,true)['status']);
            $this->actingAs($reader)->getJson($url.'/'.$id.'?message_ref='.$msg)->assertOk()->assertJsonPath('text','fixture-customer');
            $this->postJson($url,$input)->assertForbidden();
            self::assertSame(200,$grant($actor,false)['status']);
            $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(0,'links');
            $this->getJson($url.'/'.$id.'?message_ref='.$msg)->assertForbidden();
            $this->postJson($url,$input)->assertForbidden();
            self::assertSame(200,$grant($actor,true)['status']);
            $this->getJson($url.'/'.$id.'?message_ref='.$msg)->assertOk();
            config(['ticket_os.mail_integration'=>false]);
            $this->getJson($url)->assertStatus(503);
            $this->postJson($url,$input)->assertStatus(503);
            config(['ticket_os.mail_integration'=>true]);
            config(['ticket_os.enabled'=>false]);
            $this->getJson($url)->assertNotFound();
            config(['ticket_os.enabled'=>true]);
            $process->stop(1);
            $this->getJson($url)->assertOk()->assertJsonPath('available',false)->assertJsonCount(0,'links');
            $this->postJson($url,$input)->assertStatus(503);
            $this->get('/ticket-os/'.$f['ticket']->id)->assertOk();
            $this->post('/ticket-os/'.$f['ticket']->id.'/notes',['body'=>'Synthetic offline support continues'])->assertRedirect();
            self::assertSame(1,DB::table('support_ticket_mail_links')->count());
        }finally{$process->stop(1);\Illuminate\Support\Facades\File::deleteDirectory($root);}
    }

    public function test_changed_cost_preview_cannot_be_submitted():void
    {
        $f=$this->fixture();$id=$this->createLogistics($f);$url='/ticket-os/claims/'.$id.'/events';
        $payload=$this->event($id,'prepare',['cost_ids'=>[$f['a']->id],'responsibility_bps'=>10000,'other_recovery'=>'0']);
        $f['a']->update(['amount'=>'81.00']);
        $this->postJson($url,$payload)->assertStatus(409);
        self::assertSame(0,DB::table('support_claim_costs')->count());
        $this->post($url,$this->event($id,'prepare',['cost_ids'=>[$f['a']->id],'responsibility_bps'=>10000,'other_recovery'=>'0']))->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'requested_minor'=>8100]);
    }

    public function test_synthetic_thousand_claim_report_and_xlsx_volume():void
    {
        $f=$this->fixture();$actor=$f['actor'];
        $now=now();$stamp=$now->toDateTimeString();$day=$now->toDateString();
        $count=getenv('BYL_TICKET_VOLUME')==='3000'?3000:1000;
        $rows=[];
        for($i=0;$i<$count;$i++)$rows[]=[
            'support_ticket_id'=>$f['ticket']->id,'root_order_id'=>$f['root']->id,'replacement_order_id'=>$f['replacement']->id,
            'kind'=>'logistics','identity_key'=>hash('sha256','scale-'.$i),'warehouse_id'=>$f['wh1']->id,'counterparty_name'=>'Synthetic Scale Warehouse',
            'identity_snapshot'=>json_encode(['root_number'=>'SCALE-'.$i,'replacement_number'=>'SCALE-R-'.$i,'original_carrier'=>'USPS','original_tracking_number'=>'SCALE-TRACK-'.$i]),
            'evidence_reference'=>'Synthetic volume only','state'=>'partial','currency'=>'USD','net_minor'=>13000,'requested_minor'=>13000,'confirmed_minor'=>10000,'received_minor'=>4000,'created_by'=>$actor->id,'created_at'=>$stamp,'updated_at'=>$stamp,
        ];
        foreach(array_chunk($rows,100) as $chunk)DB::table('support_claims')->insert($chunk);
        $events=[];
        foreach(DB::table('support_claims')->pluck('id') as $id){
            foreach([['prepare','draft','ready',null],['submit','ready','submitted',null],['confirm','submitted','confirmed',10000],['receive','confirmed','partial',4000]] as [$kind,$from,$to,$amount]){
                $events[]=['claim_id'=>$id,'operation_id'=>(string)Str::uuid(),'payload_hash'=>hash('sha256',$id.'-'.$kind),'event_type'=>$kind,'from_state'=>$from,'to_state'=>$to,'amount_minor'=>$amount,'receipt_method'=>$kind==='receive'?'cash':null,'evidence_reference'=>'Synthetic scale','actor_id'=>$actor->id,'occurred_on'=>$day,'created_at'=>$stamp,'updated_at'=>$stamp];
            }
            if(count($events)>=400){DB::table('support_claim_events')->insert($events);$events=[];}
        }
        if($events)DB::table('support_claim_events')->insert($events);
        $p=\App\Modules\Support\Application\TicketOS\TicketReportPeriod::from(['mode'=>'month']);
        $start=microtime(true);
        $data=app(\App\Modules\Support\Application\TicketOS\TicketReportService::class)->claims($actor,$p,'logistics',$f['wh1']->id);
        self::assertCount($count,$data['rows']);self::assertSame($count*6000,$data['totals'][0]['ending_confirmed_due']);
        $book=app(\App\Modules\Support\Application\TicketOS\TicketReportWorkbook::class)->claims($data);
        $path=tempnam(sys_get_temp_dir(),'ticket-volume-');
        try{(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);self::assertGreaterThan(10000,filesize($path));}
        finally{unlink($path);$book->disconnectWorksheets();}
        fwrite(STDOUT,sprintf("SYNTHETIC_%d_CLAIMS_%d_EVENTS_XLSX_SECONDS=%.3f PEAK_MB=%.1f\n",$count,$count*4,microtime(true)-$start,memory_get_peak_usage(true)/1048576));
    }

    public function test_verified_mixed_costs_use_explicit_existing_usd_snapshot_and_freeze_source():void
    {
        $f=$this->fixture();$id=$this->createLogistics($f);$url='/ticket-os/claims/'.$id.'/events';
        $f['b']->update(['currency'=>'CNY','amount'=>'350.00','source_reference'=>'synthetic-finance-bill','exchange_rate'=>'0.14000000','exchange_rate_date'=>now()->toDateString(),'exchange_rate_source'=>'synthetic-approved','base_currency'=>'USD','base_amount'=>'48.99']);
        $inputs=['cost_ids'=>[$f['a']->id,$f['b']->id],'responsibility_bps'=>10000,'other_recovery'=>'0','settlement_currency'=>'USD'];
        $this->postJson($url,$this->event($id,'prepare',$inputs))->assertStatus(422);
        self::assertSame(0,DB::table('support_claim_costs')->count());
        $f['b']->update(['base_amount'=>'49.00']);
        $this->post($url,$this->event($id,'prepare',$inputs))->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'currency'=>'USD','requested_minor'=>12900]);
        $row=DB::table('support_claim_costs')->where('source_entry_id',$f['b']->id)->first();
        self::assertSame('USD',$row->currency);self::assertSame(4900,(int)$row->amount_minor);
        $snap=json_decode($row->source_snapshot,true);
        self::assertSame('CNY',$snap['currency']);self::assertSame('350.00',$snap['amount']);self::assertSame('0.14000000',$snap['exchange_rate']);
        $f['b']->update(['base_amount'=>'48.00']);self::assertSame('49.00',$snap['base_amount']);
        self::assertSame('48.00',$f['b']->fresh()->base_amount);
    }

    public function test_refund_only_uses_matched_provider_revenue_and_refuses_duplicate_or_stale_source():void
    {
        $actor=$this->user(['customers.view','customers.operate','orders.view','analysis.view']);
        $customer=Customer::query()->create(['name'=>'Synthetic refund','source_type'=>'manual']);
        $root=$this->order($customer,['source_type'=>'woocommerce']);
        $product=Product::query()->create(['sku'=>'REFUND-SKU','name'=>'Synthetic product','product_type'=>'simple']);
        $item=$root->items()->create(['product_id'=>$product->id,'sku'=>$product->sku,'product_summary'=>'Synthetic product','quantity'=>1,'unit_price'=>'25.00','line_revenue'=>'25.00']);
        $financial=$root->financials()->create(['currency'=>'USD','merchandise_list_amount'=>'25.00','discount_amount'=>'0.00','shipping_revenue'=>'0.00','refund_amount'=>'25.00','provider_order_total'=>'25.00','tax_collected'=>'0.00','refund_tax'=>'0.00','paid_at'=>now(),'provider'=>'woocommerce','provider_reference'=>'SYN-REFUND-ORDER','provider_order_status'=>'refunded','revenue_provenance'=>'provider_import','reconciliation_status'=>'matched']);
        $company=Company::query()->create(['name'=>'Synthetic Refund Factory','status'=>'active']);
        $this->actingAs($actor)->post('/ticket-os',['subject'=>'Synthetic refund','priority'=>'normal','order_id'=>$root->id])->assertRedirect();
        $ticket=SupportTicket::query()->latest('id')->firstOrFail();$url='/ticket-os/'.$ticket->id;
        $this->post($url.'/diagnoses',['category'=>'function','symptom'=>'Synthetic defect','root_cause'=>'Verified fault','responsibility'=>'factory','evidence_reference'=>'TEST-EVIDENCE','order_item_id'=>$item->id,'verified_defective_units'=>1])->assertRedirect();
        $d=DB::table('support_ticket_diagnoses')->value('id');
        $input=['kind'=>'factory','loss_basis'=>'refund_only','diagnosis_id'=>$d,'company_id'=>$company->id,'evidence_reference'=>'Synthetic factory claim','factory_proof_type'=>'production_batch','factory_proof_reference'=>'SYN-BATCH'];
        $financial->update(['reconciliation_status'=>'unmatched']);
        $this->postJson($url.'/claims',$input)->assertStatus(422);
        $financial->update(['reconciliation_status'=>'matched']);
        $this->post($url.'/claims',$input)->assertRedirect();
        $this->postJson($url.'/claims',$input)->assertStatus(409);
        $id=(int)DB::table('support_claims')->value('id');$events='/ticket-os/claims/'.$id.'/events';
        $this->assertDatabaseHas('support_claims',['id'=>$id,'replacement_order_id'=>null]);
        $payload=$this->event($id,'prepare',['cost_ids'=>[$financial->id],'responsibility_bps'=>8000,'other_recovery'=>'0']);
        $financial->update(['refund_amount'=>'20.00']);
        $this->postJson($events,$payload)->assertStatus(409);
        $this->post($events,$this->event($id,'prepare',['cost_ids'=>[$financial->id],'responsibility_bps'=>8000,'other_recovery'=>'0']))->assertRedirect();
        $this->assertDatabaseHas('support_claims',['id'=>$id,'requested_minor'=>1600]);
        $source=json_decode(DB::table('support_claim_costs')->value('source_snapshot'),true);
        self::assertSame('order_financials',$source['source_kind']);self::assertSame('20.00',$source['amount']);
        self::assertSame('20.00',$financial->fresh()->refund_amount);
    }

    public function test_defect_quantity_requires_original_factory_line_and_deduplicates_latest_cumulative_observation():void
    {
        $f=$this->fixture('damaged');$f['root']->update(['source_type'=>'woocommerce']);
        $f['root']->financials()->create(['currency'=>'USD','provider_order_status'=>'processing','paid_at'=>now(),'provider_order_total'=>'75.00','amount_paid'=>'75.00']);
        $f['item']->update(['quantity'=>3]);
        $url='/ticket-os/'.$f['ticket']->id.'/diagnoses';
        $input=['category'=>'function','symptom'=>'Synthetic defect','root_cause'=>'Verified cause','responsibility'=>'factory','evidence_reference'=>'SYN-QA','order_item_id'=>$f['item']->id];
        $this->postJson($url,$input+['verified_defective_units'=>4])->assertStatus(422);
        $this->postJson($url,array_merge($input,['responsibility'=>'carrier','verified_defective_units'=>1]))->assertStatus(422);
        $this->postJson($url,array_merge($input,['order_item_id'=>$f['replacement']->items()->first()->id,'verified_defective_units'=>1]))->assertStatus(422);
        $this->post($url,$input+['verified_defective_units'=>1])->assertRedirect();
        $this->post($url,$input+['verified_defective_units'=>2])->assertRedirect();
        $query='/ticket-os/reports?mode=month&from='.now('Asia/Shanghai')->toDateString();
        $this->get($query)->assertOk()->assertInertia(fn($p)=>$p->where('operations.sales_cohort.0.verified_defective_units',2)->where('operations.sales_cohort.0.unknown_defect_lines',0)->where('operations.sales_cohort.0.verified_defect_pct',66.67));
        $this->post($url,$input)->assertRedirect();
        $this->get($query)->assertOk()->assertInertia(fn($p)=>$p->where('operations.sales_cohort.0.verified_defective_units',0)->where('operations.sales_cohort.0.unknown_defect_lines',1));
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
