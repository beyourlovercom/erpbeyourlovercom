<?php

namespace Tests\Feature\Support;

use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class TicketLostParcelTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/ticket-os/lost-parcels';

    private function actor(array $keys, ?string $roleKey = null): User
    {
        $role = Role::query()->firstOrCreate(['key' => $roleKey ?? 't6-'.uniqid()], ['label' => 'Synthetic']);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        foreach ($keys as $key) $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['key' => $key], ['label' => $key])->id]);
        return $user;
    }

    private function fixture(User $actor, string $n, string $tracking, bool $guest = false): array
    {
        $c = $guest ? null : DB::table('customers')->insertGetId(['name' => 'Synthetic no-export '.$n]);
        $o = DB::table('orders')->insertGetId(['customer_id'=>$c,'internal_order_number'=>'DO-NOT-SEND-'.$n,
            'external_order_number'=>'=WEB-'.$n,'source_type'=>'manual','order_kind'=>'customer',
            'order_date'=>'2026-12-17','order_status'=>'shipped']);
        $t = DB::table('support_tickets')->insertGetId(['customer_id'=>$c,'subject'=>'Internal '.$n,'status'=>'open','priority'=>'normal','source_type'=>'manual']);
        DB::table('support_ticket_order_links')->insert(['support_ticket_id'=>$t,'order_id'=>$o,'linked_by'=>$actor->id]);
        $w = DB::table('warehouses')->insertGetId(['slug'=>'t6-'.$n,'code'=>'T6-'.$n,'name'=>'Synthetic warehouse '.$n]);
        $s = DB::table('shipments')->insertGetId(['order_id'=>$o,'warehouse_id'=>$w,'tracking_number'=>$tracking,'shipment_status'=>'shipped','shipped_at'=>now()]);
        return ['payload'=>['ticket_id'=>$t,'order_number'=>'=WEB-'.$n,'tracking_number'=>$tracking],
            'warehouse'=>$w,'order'=>$o,'shipment'=>$s];
    }

    public function test_ticket_context_returns_only_selectable_original_order_and_waybill_pairs(): void
    {
        $this->withoutVite();
        config(['ticket_os.enabled'=>true,'ticket_os.simple_operations_enabled'=>true]);
        $actor = $this->actor(['logistics.view','orders.view','customers.view','customers.operate']);
        $one = $this->fixture($actor,'A','00001');
        $two = $this->fixture($actor,'B','00002');
        $url = self::URL.'?ticket_id='.$one['payload']['ticket_id'];
        $this->actingAs($actor)->get(self::URL)->assertOk()->assertInertia(fn ($p) => $p->where('ticketContext', null));
        $this->get(self::URL.'?ticket_id=99999999')->assertNotFound();
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->has('ticketContext.pairs',1)
            ->where('ticketContext.pairs.0.order_number','=WEB-A')->where('ticketContext.pairs.0.tracking_number','00001')
            ->where('ticketContext.pairs.0.warehouse','Synthetic warehouse A'));
        DB::table('support_ticket_order_links')->insert([
            'support_ticket_id'=>$one['payload']['ticket_id'],'order_id'=>$two['order'],'linked_by'=>$actor->id,
        ]);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->has('ticketContext.pairs',1));
        $customer = DB::table('orders')->where('id',$one['order'])->value('customer_id');
        DB::table('orders')->where('id',$two['order'])->update(['customer_id'=>$customer]);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->has('ticketContext.pairs',2)
            ->where('ticketContext.pairs.1.order_number','=WEB-B')->where('ticketContext.pairs.1.tracking_number','00002'));
        DB::table('orders')->where('id',$two['order'])->update(['archived_at'=>now()]);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->has('ticketContext.pairs',1));
        DB::table('shipments')->where('id',$one['shipment'])->update(['shipped_at'=>null]);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->has('ticketContext.pairs',0));
        $this->actingAs($this->actor(['orders.view','customers.view','customers.operate']))->get($url)->assertForbidden();
    }

    public function test_guest_ticket_keeps_original_waybill_and_never_creates_a_customer(): void
    {
        $this->withoutVite();
        config(['ticket_os.enabled'=>true,'ticket_os.simple_operations_enabled'=>true]);
        $actor = $this->actor(['logistics.view','orders.view','customers.view','customers.operate']);
        $one = $this->fixture($actor,'guest','001',true);
        $wrong = $this->fixture($actor,'different','002',true);
        $ticket = $one['payload']['ticket_id'];
        $this->actingAs($actor)->get(self::URL.'?ticket_id='.$ticket)->assertOk()
            ->assertInertia(fn ($p) => $p->has('ticketContext.pairs',1)->where('ticketContext.pairs.0.order_number','=WEB-guest'));
        $this->postJson(self::URL,array_replace($wrong['payload'],['ticket_id'=>$ticket]))->assertUnprocessable();
        $this->post(self::URL,$one['payload'])->assertStatus(303);
        $this->get(self::URL.'/export?warehouse_id='.$one['warehouse'])->assertOk();
        $id=DB::table('ticket_os_lost_parcels')->where('order_id',$one['order'])->value('id');
        $this->patch(self::URL.'/'.$id.'/complete',['confirm_compensated'=>true])->assertStatus(303);
        $this->assertDatabaseHas('ticket_os_lost_parcels',['id'=>$id,'status'=>'completed']);
        $this->assertDatabaseHas('support_tickets',['id'=>$ticket,'customer_id'=>null]);
        $this->assertDatabaseHas('orders',['id'=>$one['order'],'customer_id'=>null,'order_status'=>'shipped']);
        $this->assertDatabaseCount('customers',0);
    }

    public function test_registration_export_and_manual_close_are_scoped_and_idempotent(): void
    {
        $this->withoutVite();
        config(['ticket_os.enabled'=>true]);
        $all = ['logistics.view','orders.view','customers.view','customers.operate'];
        $owner = $this->actor($all);
        $read = $this->actor(['logistics.view','orders.view','customers.view']);
        $denied = $this->actor(['orders.view','customers.view','customers.operate']);
        $external = $this->actor($all, 'dealer_external');
        $this->actingAs($owner)->get(self::URL)->assertNotFound();
        config(['ticket_os.simple_operations_enabled'=>true]);
        $this->actingAs($denied)->get(self::URL)->assertForbidden();
        $this->actingAs($external)->get(self::URL)->assertForbidden();
        $this->actingAs($denied)->get(self::URL.'/export?warehouse_id=1')->assertForbidden();
        $this->actingAs($owner)->get(self::URL)->assertOk();
        $one = $this->fixture($owner,'A','=001-TRACK');
        $two = $this->fixture($owner,'B','00002');
        $this->actingAs($read)->postJson(self::URL,$one['payload'])->assertForbidden();
        $this->actingAs($owner)->postJson(self::URL,array_replace($one['payload'],['order_number'=>'DO-NOT-SEND-A']))->assertUnprocessable();
        $this->postJson(self::URL,array_replace($one['payload'],['tracking_number'=>'00002']))->assertUnprocessable();
        $this->postJson(self::URL,array_replace($one['payload'],['ticket_id'=>$two['payload']['ticket_id']]))->assertUnprocessable();
        $this->post(self::URL,$one['payload'])->assertStatus(303);
        $this->post(self::URL,$one['payload'])->assertStatus(303);
        $this->post(self::URL,$two['payload'])->assertStatus(303);
        $this->assertDatabaseCount('ticket_os_lost_parcels',2);
        DB::table('support_tickets')->where('id',$two['payload']['ticket_id'])->update(['public_ticket_number'=>5101]);
        $this->get(self::URL)->assertOk()->assertInertia(fn ($p) => $p->where('records.data.0.ticket_number','#5101')
            ->where('records.data.0.support_ticket_id',$two['payload']['ticket_id']));
        $this->getJson(self::URL.'/export')->assertUnprocessable();
        $third = $this->fixture($owner,'C','=001 track');
        $this->postJson(self::URL,$third['payload'])->assertConflict();
        $this->assertDatabaseCount('ticket_os_lost_parcels',2);

        $response = $this->get(self::URL.'/export?warehouse_id='.$one['warehouse'])->assertOk()
            ->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tempnam(sys_get_temp_dir(),'lost-xlsx-');
        try {
            file_put_contents($file, $response->streamedContent());
            $book = IOFactory::createReader('Xlsx')->load($file);
            $sheet = $book->getActiveSheet();
            self::assertSame(2, $sheet->getHighestDataRow());
            self::assertSame('B', $sheet->getHighestDataColumn());
            self::assertSame('=WEB-A', $sheet->getCell('A2')->getValue());
            self::assertSame('=001-TRACK', $sheet->getCell('B2')->getValue());
            self::assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
            self::assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
            $book->disconnectWorksheets();
        } finally { unlink($file); }

        $id = DB::table('ticket_os_lost_parcels')->where('order_id',$one['order'])->value('id');
        $close = self::URL.'/'.$id.'/complete';
        $this->actingAs($read)->patchJson($close,['confirm_compensated'=>true])->assertForbidden();
        $this->actingAs($owner)->patchJson($close,['confirm_compensated'=>false])->assertUnprocessable();
        $this->patch($close,['confirm_compensated'=>true])->assertStatus(303);
        $this->assertDatabaseHas('ticket_os_lost_parcels',['id'=>$id,'status'=>'completed','completed_by'=>$owner->id]);
        $before = DB::table('ticket_os_lost_parcels')->where('id',$id)->first();
        $this->travel(1)->minute();
        $this->patch($close,['confirm_compensated'=>true])->assertStatus(303);
        self::assertEquals($before, DB::table('ticket_os_lost_parcels')->where('id',$id)->first());
        $this->get(self::URL.'/export?warehouse_id='.$one['warehouse'])->assertNotFound();
        $csv=$this->get(self::URL.'/export-csv')->assertOk()->streamedContent();
        self::assertStringStartsWith("\xEF\xBB\xBF",$csv);
        self::assertStringContainsString("'=WEB-A",$csv);
        self::assertStringContainsString("'=001-TRACK",$csv);
        self::assertStringContainsString('#5101',$csv);
        self::assertStringContainsString('已完结',$csv);
        self::assertStringContainsString('待赔偿',$csv);
        self::assertStringNotContainsString('DO-NOT-SEND',$csv);
        $completed=$this->get(self::URL.'/export-csv?status=completed')->assertOk()->streamedContent();
        self::assertStringContainsString("'=WEB-A",$completed);
        self::assertStringNotContainsString("'=WEB-B",$completed);
        $this->get(self::URL.'/export-csv?period=month&month='.\App\Modules\Support\Application\TicketOS\TicketOperationsReport::currentMonth())->assertForbidden();
        $this->actingAs($denied)->get(self::URL.'/export-csv')->assertForbidden();
        $this->actingAs($owner);
        $this->assertDatabaseHas('shipments',['id'=>$one['shipment'],'shipment_status'=>'shipped','tracking_number'=>'=001-TRACK']);
        $this->assertDatabaseHas('orders',['id'=>$one['order'],'order_status'=>'shipped']);
    }
}
