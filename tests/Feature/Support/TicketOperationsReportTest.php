<?php

namespace Tests\Feature\Support;

use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Experience\Controllers\TicketOperationsReportController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class TicketOperationsReportTest extends TestCase
{
    use RefreshDatabase;

    private function actor(array $permissions): User
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        foreach ($permissions as $permission) {
            $actor->customPermissions()->attach(Permission::query()->firstOrCreate(['key' => $permission], ['label' => $permission]));
        }
        return $actor;
    }

    private function wire(): void
    {
        // Independently test the controllers without touching the shared route file.
        Route::middleware(['web','auth'])->group(function (): void {
            Route::get('/ticket-operations-report-test', [TicketOperationsReportController::class, 'index']);
            Route::get('/ticket-operations-report-test/export', [TicketOperationsReportController::class, 'export']);
        });
        $this->withoutVite();
    }

    private function ticket(int $customer, string $time): int
    {
        return DB::table('support_tickets')->insertGetId(['customer_id' => $customer, 'subject' => 'test ticket',
            'status' => 'open', 'priority' => 'normal', 'source_type' => 'manual', 'opened_at' => $time, 'created_at' => $time]);
    }

    private function order(int $customer, string $name, ?string $archive): int
    {
        return DB::table('orders')->insertGetId(['customer_id' => $customer, 'source_type' => 'manual', 'order_kind' => 'customer',
            'order_date' => '2026-12-01', 'order_status' => 'completed', 'internal_order_number' => $name, 'archived_at' => $archive]);
    }

    public function test_permission_gate_and_strict_month_validation(): void
    {
        $this->wire();
        $url = '/ticket-operations-report-test?month=2026-12';
        $full = $this->actor(['customers.view','orders.view','analysis.view']);
        $limited = $this->actor(['customers.view','orders.view']);
        $this->get($url)->assertRedirect();
        config(['ticket_os.enabled' => true, 'ticket_os.simple_operations_enabled' => false]);
        $this->actingAs($full)->get($url)->assertNotFound();
        config(['ticket_os.simple_operations_enabled' => true]);
        $this->actingAs($limited)->get($url)->assertForbidden();
        $this->get('/ticket-operations-report-test/export')->assertForbidden();
        $this->actingAs($full)->getJson('/ticket-operations-report-test?month=2026-13')->assertUnprocessable();
        $this->getJson('/ticket-operations-report-test?month=2099-01')->assertUnprocessable();
    }

    public function test_default_iso_week_crosses_year_and_caps_counts_at_beijing_now(): void
    {
        $this->wire();
        config(['ticket_os.enabled' => true, 'ticket_os.simple_operations_enabled' => true]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-01-01 08:30:00', 'UTC'));
        $actor = $this->actor(['customers.view','orders.view','analysis.view']);
        $customer = DB::table('customers')->insertGetId(['name' => 'SYNTHETIC']);
        foreach (['2025-12-28 15:59:59','2025-12-28 16:00:00','2026-01-01 08:29:59','2026-01-01 08:30:00','2026-01-01 08:31:00'] as $time) {
            $this->ticket($customer, $time);
        }
        try {
            $this->actingAs($actor)->get('/ticket-os')->assertOk()->assertInertia(fn ($p) => $p->where('canViewReports', true));
            $this->get('/ticket-os/reports')->assertOk()->assertInertia(fn ($p) => $p
                ->where('report.period','week')->where('report.week','2026-W01')->where('report.current_week','2026-W01')
                ->where('report.local_start','2025-12-29T00:00:00+08:00')->where('report.local_last_day','2026-01-04')
                ->where('report.local_cutoff','2026-01-01T16:30:00+08:00')->where('report.partial_period',true)->where('report.tickets_opened',2));
            $this->get('/ticket-os/reports?period=week&week=2025-W52')->assertOk()->assertInertia(fn ($p) => $p
                ->where('report.week','2025-W52')->where('report.local_cutoff','2025-12-29T00:00:00+08:00')
                ->where('report.partial_period',false)->where('report.tickets_opened',1));
            $this->getJson('/ticket-os/reports?period=week&week=2025-W53')->assertUnprocessable()->assertJsonValidationErrors('week');
            $this->getJson('/ticket-os/reports?period=week&week=2026-W02')->assertUnprocessable()->assertJsonValidationErrors('week');
            $this->getJson('/ticket-os/reports?period=week&week=2026-W00')->assertUnprocessable()->assertJsonValidationErrors('week');
            $this->getJson('/ticket-os/reports?period=month&month=2026-01&week=2026-W01')->assertUnprocessable()->assertJsonValidationErrors('month');
            $this->get('/ticket-os/reports/export?period=week&week=2026-W01')->assertOk()->assertDownload('ticket-operations-2026-W01.csv');
            $this->actingAs($this->actor(['customers.view','orders.view']))->get('/ticket-os')
                ->assertOk()->assertInertia(fn ($p) => $p->where('canViewReports', false));
        } finally {
            $this->travelBack();
        }
    }

    public function test_beijing_month_scope_carry_and_download(): void
    {
        $this->wire();
        config(['ticket_os.enabled' => true, 'ticket_os.simple_operations_enabled' => true]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23 08:30:00', 'UTC'));
        $actor = $this->actor(['customers.view','orders.view','analysis.view','logistics.view']);
        $customer = DB::table('customers')->insertGetId(['name' => 'SYNTHETIC']);
        $outsideMonth = $this->ticket($customer, '2026-11-30 15:59:59');
        $boundary = $this->ticket($customer, '2026-11-30 16:00:00');
        $archived = $this->ticket($customer, '2026-12-01 00:00:00');
        $normalOrder = $this->order($customer, 'SYN-ALLOW', null);
        $archivedOrder = $this->order($customer, 'SYN-ARCHIVED', '2026-12-12 04:00:00');
        foreach ([[$outsideMonth, $normalOrder], [$boundary, $normalOrder], [$archived, $archivedOrder]] as [$ticket, $order]) {
            DB::table('support_ticket_order_links')->insert(['support_ticket_id' => $ticket, 'order_id' => $order, 'linked_by' => $actor->id]);
            DB::table('support_ticket_diagnoses')->insert(['support_ticket_id' => $ticket, 'category' => 'lost',
                'symptom' => 'synthetic symptom', 'recorded_by' => $actor->id, 'created_at' => '2026-12-01 00:00:00']);
        }
        $withCases = Schema::hasTable('support_ticket_factory_cases') && Schema::hasTable('ticket_os_lost_parcels');
        try {
            if ($withCases) {
                foreach ([[$boundary,$normalOrder,2],[$archived,$archivedOrder,8]] as [$ticket,$order,$units]) {
                    $item = DB::table('order_items')->insertGetId(['order_id'=>$order,'product_summary'=>'Synthetic SKU',
                        'sku'=>'SYN-F','quantity'=>9,'unit_price'=>1,'line_revenue'=>9]);
                    $note = DB::table('order_note_entries')->insertGetId(['order_id'=>$order,'author_user_id'=>$actor->id,
                        'author_name'=>'Synthetic', 'body'=>'Synthetic issue']);
                    $diagnosis = DB::table('support_ticket_diagnoses')->where('support_ticket_id',$ticket)->value('id');
                    DB::table('support_ticket_factory_cases')->insert(['support_ticket_id'=>$ticket,'order_id'=>$order,
                        'order_item_id'=>$item,'diagnosis_id'=>$diagnosis,'external_order_number'=>'SYN-'.$order,'sku'=>'SYN-F',
                        'issue_reason'=>'Synthetic', 'replacement_quantity'=>$units,'evidence_path'=>'test-only/file',
                        'evidence_name'=>'test.png','evidence_sha256'=>str_repeat('1',64),
                        'order_note_entry_id'=>$note,'created_by'=>$actor->id,'created_at'=>'2026-12-01 00:00:00']);
                }
                // One original parcel was registered in November and completed in December;
                // another distinct original shipment remains open at the December cutoff.
                $openOrder = $this->order($customer, 'SYN-ALLOW-SECOND', null);
                DB::table('support_ticket_order_links')->insert(['support_ticket_id'=>$boundary,'order_id'=>$openOrder,'linked_by'=>$actor->id]);
                $warehouse = DB::table('warehouses')->insertGetId(['slug'=>'t7-test','code'=>'t7-test','name'=>'Synthetic warehouse']);
                foreach ([[$outsideMonth,$normalOrder,'completed','2026-12-02 10:00:00','2026-11-30 15:00:00'],
                    [$boundary,$openOrder,'open',null,'2026-12-01 01:00:00'],
                    [$archived,$archivedOrder,'open',null,'2026-12-01 01:00:00']] as [$ticket,$order,$status,$completed,$created]) {
                    $tracking = 'SYN-'.$order;
                    $shipment = DB::table('shipments')->insertGetId(['order_id'=>$order,'tracking_number'=>$tracking]);
                    DB::table('ticket_os_lost_parcels')->insert(['support_ticket_id'=>$ticket,'order_id'=>$order,
                        'shipment_id'=>$shipment,'warehouse_id'=>$warehouse,'order_number'=>'SYN-'.$order,
                        'tracking_number'=>$tracking,'tracking_key'=>hash('sha256',$tracking),'status'=>$status,
                        'recorded_by'=>$actor->id,'completed_by'=>$completed ? $actor->id : null,'completed_at'=>$completed,'created_at'=>$created]);
                }
            }
            $response = $this->actingAs($actor)->get('/ticket-operations-report-test?month=2026-12')->assertOk();
            $response->assertInertia(function ($page) use ($withCases): void {
                $page->component('Customers/Support/TicketOperationsReport')
                    ->where('report.month', '2026-12')->where('report.partial_month', true)
                    ->where('report.tickets_opened', 1)->where('report.diagnoses_recorded', 2);
                if ($withCases) $page->where('report.factory.records', 1)->where('report.factory.registered_units', 2)
                    ->where('report.loss.recorded', 1)->where('report.loss.completed', 1)->where('report.loss.remaining_at_cutoff', 1);
                else $page->where('report.factory', null)->where('report.loss', null);
            });
            $reportsOnly = $this->actor(['customers.view','orders.view','analysis.view']);
            $this->actingAs($reportsOnly)->get('/ticket-operations-report-test?month=2026-12')->assertOk()
                ->assertInertia(fn ($page) => $page->where('report.loss', null));
            $csv = $this->actingAs($actor)->get('/ticket-operations-report-test/export?month=2026-12')->assertOk()->assertDownload('ticket-operations-2026-12.csv');
            $content = $csv->streamedContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF",$content);
            $file = fopen('php://memory','r+');
            fwrite($file,substr($content,3)); rewind($file);
            $headers = fgetcsv($file,0,',','"','');
            $records = [];
            while (($line = fgetcsv($file,0,',','"','')) !== false) $records[] = array_combine($headers,$line);
            fclose($file);
            $this->assertCount(2,$records);
            $this->assertSame('2026-12',$records[0]['周期']);
            $this->assertSame('期初结转',$records[0]['期初结转或本期新增']);
            $this->assertSame('本期新增',$records[1]['期初结转或本期新增']);
            $this->assertStringNotContainsString('SYN-ARCHIVED',$content);
        } finally {
            $this->travelBack();
        }
    }

    public function test_reopen_actual_status_events_and_csv_formula_protection(): void
    {
        $this->wire();
        config(['ticket_os.enabled'=>true,'ticket_os.simple_operations_enabled'=>true]);
        $actor=$this->actor(['customers.view','orders.view','analysis.view']);
        $customer=DB::table('customers')->insertGetId(['name'=>'SYNTHETIC']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 15:00:00','UTC'));
        try {
            $service=app(\App\Modules\Support\Application\SupportTicketService::class);
            $ticket=$service->create(['customer_id'=>$customer,'subject'=>'=1+1'],$actor);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-01 01:00:00','UTC'));
            $ticket=$service->update($ticket,['status'=>'resolved'],$actor);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 01:00:00','UTC'));
            $ticket=$service->update($ticket,['status'=>'open'],$actor);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03 01:00:00','UTC'));
            $ticket=$service->update($ticket,['status'=>'closed'],$actor);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-04 01:00:00','UTC'));
            $this->actingAs($actor)->get('/ticket-operations-report-test?month=2026-12')->assertOk()
                ->assertInertia(fn($p)=>$p->where('report.tickets_carried',1)->where('report.tickets_opened',0)
                    ->where('report.tickets_reopened',1)->where('report.tickets_completed',2)->where('report.tickets_remaining',0)->where('report.tickets_history_unknown',0));
            $csv=$this->get('/ticket-operations-report-test/export?month=2026-12')->assertOk()->streamedContent();
            $this->assertStringContainsString("'=1+1",$csv);
            $this->assertStringContainsString('已关闭',$csv);
        } finally { $this->travelBack(); }
    }


    public function test_management_overview_filters_and_preview_share_strict_report_scope(): void
    {
        $this->withoutVite();
        config(['ticket_os.enabled'=>true,'ticket_os.simple_operations_enabled'=>true]);
        $actor=$this->actor(['customers.view','orders.view','analysis.view']);
        $limited=$this->actor(['customers.view','orders.view']);
        $nav=app(\App\Modules\Shell\Application\ErpShellNavigation::class);
        $allowed=collect(collect($nav->for($actor))->firstWhere('key','ticket-os')['children'])->pluck('path')->all();
        $denied=collect(collect($nav->for($limited))->firstWhere('key','ticket-os')['children'])->pluck('path')->all();
        $parent=collect($nav->for($actor))->firstWhere('key','ticket-os');
        self::assertSame('/ticket-os',$parent['path']);
        self::assertSame(['/ticket-os/overview','/ticket-os/quality','/ticket-os/reports'],$allowed);
        self::assertSame(['/ticket-os/quality'],$denied);
        // Old cached config must not revive the redundant submenu.
        config(['ticket_os.navigation.children'=>[
            ['key'=>'ticket-os-all','label'=>'全部工单','path'=>'/ticket-os','route'=>'ticket-os.index','permission'=>'customers.view','placeholder'=>false],
            ...config('ticket_os.navigation.children'),
        ]]);
        self::assertSame($allowed,collect(collect($nav->for($actor))->firstWhere('key','ticket-os')['children'])->pluck('path')->all());
        config(['ticket_os.simple_operations_enabled'=>false]);
        self::assertSame(['/ticket-os/quality'],collect(collect($nav->for($actor))->firstWhere('key','ticket-os')['children'])->pluck('path')->all());
        config(['ticket_os.simple_operations_enabled'=>true]);
        $customer=DB::table('customers')->insertGetId(['name'=>'Synthetic']);
        $visible=$this->ticket($customer,'2026-12-18 00:00:00');
        $hidden=$this->ticket($customer,'2026-12-18 00:00:01');
        $internal=$this->ticket($customer,'2026-12-18 00:00:02');
        DB::table('support_tickets')->where('id',$visible)->update(['subject'=>'Visible synthetic','assigned_user_id'=>$actor->id,'public_ticket_number'=>5101]);
        DB::table('support_tickets')->where('id',$hidden)->update(['subject'=>'Hidden synthetic']);
        DB::table('support_tickets')->where('id',$internal)->update(['subject'=>'Internal synthetic','source_provider'=>'erp-internal-bootstrap']);
        $order=$this->order($customer,'SYN-ALLOW-OV',null);
        $blocked=$this->order($customer,'SYN-BLOCK-OV','2026-12-18 01:00:00');
        DB::table('orders')->where('id',$order)->update(['external_order_number'=>'43503-SYN']);
        DB::table('orders')->where('id',$blocked)->update(['external_order_number'=>'43503-HIDDEN']);
        foreach([[$visible,$order],[$hidden,$blocked],[$visible,$blocked]] as [$t,$o])
            DB::table('support_ticket_order_links')->insert(['support_ticket_id'=>$t,'order_id'=>$o,'linked_by'=>$actor->id,'created_at'=>'2026-12-18 00:00:00']);
        DB::table('support_ticket_notes')->insert(['support_ticket_id'=>$visible,'recorded_by'=>$actor->id,'body'=>'DO-NOT-LEAK-PARTIAL','created_at'=>'2026-12-18 00:00:00']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23T00:00:00Z'));
        try{
            $this->actingAs($limited)->get('/ticket-os/overview')->assertForbidden();
            $this->getJson('/ticket-os/overview/tickets/'.$visible.'/preview')->assertForbidden();
            $this->actingAs($actor)->get('/ticket-os/reports')->assertOk()->assertInertia(fn($p)=>$p->component('Customers/Support/TicketOperationsReport')->missing('overview'));
            $this->get('/ticket-os/overview')->assertOk()->assertInertia(fn($page)=>$page
                ->component('Customers/Support/TicketOverviewPage')->where('overview.tickets.total',2)->where('overview.tickets.data.0.type','internal')
                ->where('overview.tickets.data.1.order_number','43503-SYN')->where('overview.tickets.data.1.number','#5101')
                ->where('overview.counts.open',2));
            $this->get('/ticket-os/overview?scope=all&order_q=43503')->assertOk()->assertInertia(fn($p)=>$p
                ->where('overview.tickets.total',1)->where('overview.tickets.data.0.id',$visible));
            $this->get('/ticket-os/overview?q=43503-HIDDEN')->assertOk()->assertInertia(fn($p)=>$p->where('overview.tickets.total',0));
            $this->get('/ticket-os/overview?type=internal')->assertOk()->assertInertia(fn($p)=>$p->where('overview.tickets.total',1));
            $this->get('/ticket-os/overview?status=closed')->assertOk()->assertInertia(fn($p)=>$p->where('overview.tickets.total',0));
            $this->get('/ticket-os/overview?scope=period&period=month&month=2026-12')->assertOk()->assertInertia(fn($p)=>$p
                ->where('overview.tickets.total',2)->missing('report.ticket_cohort'));
            $this->getJson('/ticket-os/overview/tickets/'.$hidden.'/preview')->assertNotFound();
            $this->getJson('/ticket-os/overview/tickets/'.$visible.'/preview')->assertOk()
                ->assertJsonPath('number','#5101')->assertJsonCount(1,'orders')->assertJsonPath('orders.0.number','43503-SYN')
                ->assertJsonCount(0,'notes')->assertJsonPath('conversation',null);
            $this->getJson('/ticket-os/overview/tickets/'.$internal.'/preview')->assertOk()->assertJsonCount(0,'orders');
        } finally { $this->travelBack(); }
    }

}
