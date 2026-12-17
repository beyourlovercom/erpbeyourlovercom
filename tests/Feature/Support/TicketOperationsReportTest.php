<?php

namespace Tests\Feature\Support;

use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Experience\Controllers\TicketOperationsReportController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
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

    public function test_beijing_month_scope_carry_and_download(): void
    {
        $this->wire();
        config(['ticket_os.enabled' => true, 'ticket_os.simple_operations_enabled' => true]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23 08:30:00', 'UTC'));
        $actor = $this->actor(['customers.view','orders.view','analysis.view']);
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
        $withTempTables = DB::getDriverName() === 'sqlite'
            && !Schema::hasTable('support_ticket_factory_cases') && !Schema::hasTable('ticket_os_lost_parcels');
        if ($withTempTables) {
            DB::statement('CREATE TABLE support_ticket_factory_cases (support_ticket_id INTEGER, order_id INTEGER, replacement_quantity INTEGER, created_at DATETIME)');
            DB::statement('CREATE TABLE ticket_os_lost_parcels (support_ticket_id INTEGER, order_id INTEGER, status TEXT, completed_at DATETIME, created_at DATETIME)');
        }
        try {
            if ($withTempTables) {
                DB::table('support_ticket_factory_cases')->insert([
                    ['support_ticket_id'=>$boundary,'order_id'=>$normalOrder,'replacement_quantity'=>2,'created_at'=>'2026-12-01 00:00:00'],
                    ['support_ticket_id'=>$archived,'order_id'=>$archivedOrder,'replacement_quantity'=>8,'created_at'=>'2026-12-01 00:00:00'],
                ]);
                DB::table('ticket_os_lost_parcels')->insert([
                    ['support_ticket_id'=>$outsideMonth,'order_id'=>$normalOrder,'status'=>'completed','completed_at'=>'2026-12-02 10:00:00','created_at'=>'2026-11-30 15:00:00'],
                    ['support_ticket_id'=>$boundary,'order_id'=>$normalOrder,'status'=>'open','completed_at'=>null,'created_at'=>'2026-12-01 01:00:00'],
                    ['support_ticket_id'=>$archived,'order_id'=>$archivedOrder,'status'=>'open','completed_at'=>null,'created_at'=>'2026-12-01 01:00:00'],
                ]);
            }
            $response = $this->actingAs($actor)->get('/ticket-operations-report-test?month=2026-12')->assertOk();
            $response->assertInertia(function ($page) use ($withTempTables): void {
                $page->component('Customers/Support/TicketOperationsReport')
                    ->where('report.month', '2026-12')->where('report.partial_month', true)
                    ->where('report.tickets_opened', 1)->where('report.diagnoses_recorded', 2);
                if ($withTempTables) $page->where('report.factory.records', 1)->where('report.factory.registered_units', 2)
                    ->where('report.loss.recorded', 1)->where('report.loss.completed', 1)->where('report.loss.remaining_at_cutoff', 1);
            });
            $xlsx = $this->get('/ticket-operations-report-test/export?month=2026-12')->assertOk()->assertDownload('ticket-operations-2026-12.xlsx');
            $file = tempnam(sys_get_temp_dir(), 'ticket-stats-');
            try {
                file_put_contents($file, $xlsx->streamedContent());
                $book = IOFactory::load($file);
                $this->assertSame('2026-12', $book->getActiveSheet()->getCell('B1')->getValue());
                $this->assertSame(1, $book->getActiveSheet()->getCell('B4')->getValue());
                $book->disconnectWorksheets();
            } finally {
                unlink($file);
            }
        } finally {
            if ($withTempTables) {
                DB::statement('DROP TABLE support_ticket_factory_cases');
                DB::statement('DROP TABLE ticket_os_lost_parcels');
            }
            $this->travelBack();
        }
    }
}
