<?php
namespace Tests\Feature\Identity;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
final class SupportMailTriageTest extends TestCase
{
    use RefreshDatabase {
        beginDatabaseTransaction as private startLaravelTestTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        // MySQL DDL auto-commits; create this test-only relation before any test transaction.
        if (DB::connection()->getDriverName() === 'mysql' && !Schema::hasTable('support_ticket_order_links')) {
            $this->createTicketOrderFixtureTable();
        }

        $this->startLaravelTestTransaction();
    }

    private function createTicketOrderFixtureTable(): void
    {
        Schema::create('support_ticket_order_links', function ($table) {
            $table->unsignedBigInteger('support_ticket_id');
            $table->unsignedBigInteger('order_id');
        });
    }

    public function test_explicit_manual_ticket_creation_is_atomic_and_never_repeats(): void
    {
        $this->withoutVite();
        $mailbox=str_repeat('b',32);
        $key=str_repeat('K',40);
        $vita=User::factory()->create(['name'=>'Vita','is_active'=>true,'permission_mode'=>'custom']);
        $other=User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        foreach (['customers.view','customers.operate','orders.view'] as $permission) {
            $vita->customPermissions()->attach(Permission::query()->firstOrCreate(['key'=>$permission],['label'=>$permission]));
            $other->customPermissions()->attach(Permission::query()->firstOrCreate(['key'=>$permission],['label'=>$permission]));
        }
        config(['support_triage.enabled'=>true,'support_triage.mailbox'=>$mailbox,'support_triage.push_key'=>$key,
            'support_triage.vita_actor_id'=>$vita->id,'support_triage.pilot_subject'=>'',
            'ticket_os.enabled'=>true,'ticket_os.support_mail_integration_enabled'=>true,'ticket_os.public_ticket_numbers_enabled'=>true]);
        DB::table('support_ticket_number_sequences')->where('scope','public')->update(['last_number'=>100]);
        $ids=[str_repeat('a',32),str_repeat('c',32),str_repeat('d',32),str_repeat('e',32),str_repeat('f',32)];
        $this->postJson('/integration/support-mail/index',['rows'=>array_map(fn ($id)=>['id'=>$id,'received_at'=>100,'direction'=>'inbox','subject'=>'Synthetic return'],$ids)],
            ['Authorization'=>'Bearer '.$key])->assertOk();
        $order=DB::table('orders')->insertGetId(['internal_order_number'=>'PRIVATE-DEMO-43631','external_order_number'=>'DEMO-43631',
            'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-15','order_status'=>'completed']);
        $otherOrder=DB::table('orders')->insertGetId(['internal_order_number'=>'PRIVATE-OTHER','external_order_number'=>'DEMO-OTHER',
            'source_type'=>'manual','order_kind'=>'kol_fulfillment','order_date'=>'2026-12-15','order_status'=>'completed']);
        $before=DB::table('support_tickets')->count();
        $url=fn($id)=>'/exmail/support-triage/'.$id.'/tickets';
        $input=['op'=>'create_ticket','revision'=>0,'order_id'=>$order,'order_number'=>'DEMO-43631',
            'subject'=>'Manual synthetic issue','issue'=>'return_refund','priority'=>'normal','note'=>'Synthetic internal note','allow_existing'=>false];
        $this->actingAs($other->fresh())->postJson($url($ids[0]),$input)->assertForbidden();
        $this->actingAs($vita->fresh())->postJson($url($ids[0]),['op'=>'list'])->assertOk()->assertJsonPath('manualCreateEnabled',true)->assertJsonCount(0,'boundOrders');
        DB::table('mail_business_links')->insert(['mailbox'=>$mailbox,'message'=>$ids[0],'object_type'=>'order','object_id'=>$order,'actor_id'=>$vita->id,'linked_at'=>now()]);
        $this->postJson($url($ids[0]),['op'=>'list'])->assertOk()->assertJsonCount(1,'boundOrders')
            ->assertJsonPath('boundOrders.0.id',$order)->assertJsonPath('boundOrders.0.openTickets',0);
        $this->assertSame($order,app(\App\Modules\Support\Application\SupportMailTicketPreview::class)->snapshot($vita->fresh(),$mailbox,$ids[0])['boundOrders'][0]['id']);
        $this->postJson($url($ids[0]),['op'=>'search_orders','query'=>'43631'])->assertOk()
            ->assertJsonCount(1,'orders')->assertJsonPath('orders.0.id',$order)->assertJsonPath('orders.0.openTickets',0);
        $this->assertDatabaseCount('support_tickets',$before);
        $this->postJson($url($ids[0]),array_diff_key($input,['order_id'=>true]))->assertUnprocessable();
        $this->postJson($url($ids[0]),array_replace($input,['order_id'=>$otherOrder,'order_number'=>'DEMO-OTHER']))->assertNotFound();
        $this->postJson($url($ids[0]),array_replace($input,['order_number'=>'WRONG']))->assertConflict();
        $response=$this->postJson($url($ids[0]),$input)->assertOk()->assertJsonPath('revision',1)->assertJsonCount(1,'tickets');
        $ticket=$response->json('tickets.0.id');
        $this->assertDatabaseHas('support_tickets',['id'=>$ticket,'public_ticket_number'=>101,'customer_id'=>null,'subject'=>'Manual synthetic issue']);
        $this->assertStringContainsString('退货 / 退款',DB::table('support_tickets')->where('id',$ticket)->value('description'));
        $this->assertDatabaseHas('support_ticket_order_links',['support_ticket_id'=>$ticket,'order_id'=>$order]);
        $this->assertDatabaseHas('mail_business_links',['mailbox'=>$mailbox,'message'=>$ids[0],'object_type'=>'support_ticket','object_id'=>$ticket]);
        $this->assertDatabaseHas('support_ticket_diagnoses',['support_ticket_id'=>$ticket,'category'=>'other','responsibility'=>'unconfirmed']);
        $preview=['op'=>'preview','ticket_id'=>$ticket];
        $this->postJson($url($ids[0]),$preview)->assertOk()->assertJsonPath('id',$ticket)
            ->assertJsonPath('number','#101')->assertJsonPath('orders.0.number','DEMO-43631')
            ->assertJsonPath('conversation.inboundTotal',1)->assertJsonMissingPath('customer')->assertJsonMissingPath('conversation.entries')
            ->assertHeaderContains('Cache-Control','no-store');
        $this->postJson($url($ids[1]),$preview)->assertForbidden();
        $this->actingAs($other->fresh())->postJson($url($ids[0]),$preview)->assertForbidden();
        $this->actingAs($vita->fresh());
        $snapshot=app(\App\Modules\Support\Application\SupportMailTicketPreview::class)->snapshot($vita->fresh(),$mailbox,$ids[0]);
        $this->assertSame(1,$snapshot['revision']);
        $this->assertSame($ticket,$snapshot['tickets'][0]['id']);
        DB::table('orders')->where('id',$order)->update(['archived_at'=>now()]);
        $this->postJson($url($ids[0]),$preview)->assertForbidden();
        DB::table('orders')->where('id',$order)->update(['archived_at'=>null]);
        $this->postJson($url($ids[1]),['op'=>'search','query'=>'#101'])->assertOk()->assertJsonCount(1,'tickets')
            ->assertJsonPath('tickets.0.id',$ticket)->assertJsonPath('tickets.0.orderNumber','DEMO-43631');
        $this->postJson($url($ids[0]),$input)->assertConflict();
        $this->postJson($url($ids[0]),array_replace($input,['revision'=>1]))->assertConflict();
        $this->assertDatabaseCount('support_tickets',$before+1);
        $this->postJson($url($ids[1]),['op'=>'search_orders','query'=>'43631'])->assertOk()->assertJsonPath('orders.0.openTickets',1);
        $this->postJson($url($ids[1]),$input)->assertConflict(); // warning requires explicit human decision
        $this->postJson($url($ids[1]),array_replace($input,['allow_existing'=>true,'subject'=>'Distinct human-confirmed issue']))->assertOk();
        $this->assertSame(102,(int)DB::table('support_ticket_number_sequences')->where('scope','public')->value('last_number'));
        $this->assertDatabaseCount('support_tickets',$before+2);

        // Simulate failure immediately after inserting the mail link, inside the existing transaction.
        $fail=true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$fail): void {
            if ($fail && str_starts_with(strtolower(ltrim($event->sql)),'insert') && str_contains($event->sql,'mail_business_links')) {
                $fail=false;
                throw new \RuntimeException('Synthetic link failure');
            }
        });
        $this->postJson($url($ids[2]),array_replace($input,['allow_existing'=>true,'subject'=>'Rollback fixture']))->assertServerError();
        $this->assertFalse($fail);
        $this->assertDatabaseMissing('support_tickets',['subject'=>'Rollback fixture']);
        $this->assertDatabaseMissing('mail_business_links',['message'=>$ids[2]]);
        $this->assertDatabaseHas('support_mail_index',['id'=>$ids[2],'revision'=>0]);
        $this->assertSame(102,(int)DB::table('support_ticket_number_sequences')->where('scope','public')->value('last_number'));
        $this->assertDatabaseCount('support_tickets',$before+2);
        $erpOnly=DB::table('orders')->insertGetId(['internal_order_number'=>'PRIVATE-ERP-ONLY','erp_order_id'=>'ERP-ONLY-43632','external_order_number'=>null,
            'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-15','order_status'=>'completed']);
        $this->postJson($url($ids[3]),['op'=>'search_orders','query'=>'43632'])->assertOk()->assertJsonPath('orders.0.number','ERP-ONLY-43632');
        $erpTicket=$this->postJson($url($ids[3]),array_replace($input,['order_id'=>$erpOnly,'order_number'=>'ERP-ONLY-43632','subject'=>'ERP only order']))
            ->assertOk()->json('tickets.0.id');
        $this->postJson($url($ids[4]),['op'=>'search','query'=>'43632'])->assertOk()->assertJsonPath('tickets.0.orderNumber','ERP-ONLY-43632');
        $this->postJson($url($ids[4]),['op'=>'add','revision'=>0,'query'=>'ERP-ONLY-43632','ids'=>[$erpTicket]])->assertOk()
            ->assertJsonPath('tickets.0.id',$erpTicket);
    }

    public function test_explicit_unbound_mail_ticket_has_mail_navigation_and_can_bind_later(): void
    {
        $this->withoutVite();
        $mailbox=str_repeat('b',32);$mid=str_repeat('a',32);
        $vita=User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        $other=User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        foreach(['customers.view','customers.operate','orders.view'] as $permission){
            $p=Permission::query()->firstOrCreate(['key'=>$permission],['label'=>$permission]);
            $vita->customPermissions()->attach($p);$other->customPermissions()->attach($p);
        }
        config(['support_triage.enabled'=>true,'support_triage.mailbox'=>$mailbox,'support_triage.vita_actor_id'=>$vita->id,
            'ticket_os.enabled'=>true,'ticket_os.support_mail_integration_enabled'=>true,'ticket_os.public_ticket_numbers_enabled'=>true]);
        DB::table('support_ticket_number_sequences')->where('scope','public')->update(['last_number'=>100]);
        DB::table('support_mail_index')->insert(['id'=>$mid,'received_at'=>100,'direction'=>'inbox','subject'=>'Synthetic no order']);
        $url='/exmail/support-triage/'.$mid.'/tickets';
        $input=['op'=>'create_ticket','revision'=>0,'without_order'=>true,'subject'=>'Unknown order','issue'=>'other','priority'=>'normal','allow_existing'=>false];
        $order=DB::table('orders')->insertGetId(['internal_order_number'=>'FIXTURE-123','external_order_number'=>'WEB-123','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-15','order_status'=>'completed']);
        DB::table('mail_business_links')->insert(['mailbox'=>$mailbox,'message'=>$mid,'object_type'=>'order','object_id'=>$order,'actor_id'=>$vita->id,'linked_at'=>now()]);
        $this->actingAs($vita->fresh())->postJson($url,$input)->assertConflict();
        DB::table('mail_business_links')->where('message',$mid)->update(['removed_at'=>now()]);
        $ticket=$this->postJson($url,$input)->assertOk()->assertJsonPath('tickets.0.subject','Unknown order')->json('tickets.0.id');
        $this->assertDatabaseCount('support_ticket_order_links',0);
        $this->get('/ticket-os/'.$ticket)->assertOk()->assertInertia(fn(Page $p)=>$p->has('orders',0)->where('mailTimeline.total',1)
            ->where('mailTimeline.entries.0.url', route('mail.workspace.show',['mailbox'=>$mailbox,'message'=>$mid])));
        $this->postJson($url,['op'=>'preview','ticket_id'=>$ticket])->assertOk()->assertJsonCount(0,'orders')->assertJsonPath('conversation.inboundTotal',1);
        $this->actingAs($other->fresh())->get('/ticket-os/'.$ticket)->assertOk()->assertInertia(fn(Page $p)=>$p->where('mailTimeline',null));
        $this->postJson($url,['op'=>'preview','ticket_id'=>$ticket])->assertForbidden();
        $this->actingAs($vita->fresh())->post('/ticket-os/'.$ticket.'/orders',['order_id'=>$order])->assertRedirect();
        $this->get('/ticket-os/'.$ticket)->assertOk()->assertInertia(fn(Page $p)=>$p->has('orders',1)->where('mailTimeline.total',1));
        $this->postJson($url,$input)->assertConflict();
        $this->assertDatabaseCount('support_tickets',1);
    }

    public function test_route_is_disabled_and_exact_binding_rejects_other_actors(): void
    {
        $this->withoutVite();
        $mailbox = str_repeat('b',32);
        $id = str_repeat('a',32);
        $key = str_repeat('K',40);
        $url = '/integration/support-mail/index';
        $row = ['id'=>$id,'received_at'=>100,'direction'=>'inbox','subject'=>'<script>fixture mail</script>'];
        $this->postJson($url, ['rows'=>[$row]], ['Authorization'=>'Bearer '.$key])->assertNotFound();
        $vita = User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        $other = User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        config(['support_triage.enabled'=>true,'support_triage.mailbox'=>$mailbox,
            'support_triage.push_key'=>$key,'support_triage.vita_actor_id'=>$vita->id]);
        $this->postJson($url,['rows'=>[$row]])->assertForbidden();
        $headers = ['Authorization'=>'Bearer '.$key];
        $this->postJson($url,['rows'=>[$row+['body'=>'must not store']]],$headers)->assertUnprocessable();
        config(['support_triage.pilot_subject'=>'Support ERP pilot TEST-ONLY']);
        $this->postJson($url,['rows'=>[$row]],$headers)->assertForbidden();
        $pilot = array_replace($row, ['subject'=>'Support ERP pilot TEST-ONLY']);
        $this->postJson($url,['rows'=>[$pilot, array_replace($pilot,['id'=>str_repeat('c',32)])]],$headers)->assertForbidden();
        $this->postJson($url,['rows'=>[array_replace($pilot,['direction'=>'sent'])]],$headers)->assertForbidden();
        $this->assertDatabaseCount('support_mail_index',0);
        config(['support_triage.pilot_subject'=>'']);
        $this->postJson($url,['rows'=>[array_replace($row,['direction'=>'sent'])]],$headers)->assertForbidden();
        $this->postJson($url,['rows'=>[$row, array_replace($row,['id'=>str_repeat('d',32),'direction'=>'sent'])]],$headers)->assertForbidden();
        $this->assertDatabaseCount('support_mail_index',0);

        $this->postJson($url,['rows'=>[$row]],$headers)->assertOk()->assertExactJson(['accepted'=>[$id]]);
        DB::table('support_mail_index')->where('id',$id)->update(['revision'=>4]);
        $this->postJson($url,['rows'=>[array_replace($row,['subject'=>'replay'])]],$headers)->assertOk();
        $this->assertDatabaseCount('support_mail_index',1);
        $this->assertDatabaseHas('support_mail_index',['id'=>$id,'subject'=>$row['subject'],'revision'=>4]);
        $this->actingAs($other)->get('/exmail/support-triage')->assertForbidden();
        $this->actingAs($other)->postJson('/exmail/support-triage/'.$id.'/orders',['op'=>'list'])->assertForbidden();
        $this->get('/mail?view=mailboxes')->assertForbidden();
        $admin = User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        $admin->customPermissions()->attach(Permission::query()->firstOrCreate(
            ['key'=>'system.permissions.manage'], ['label'=>'Manage permissions']
        ));
        $this->actingAs($admin)->get('/mail?view=mailboxes')->assertOk()
            ->assertInertia(fn (Page $p) => $p->component('Identity/Account/MailWorkspaceHome')
                ->where('canSwitch', true)->where('support', true)->where('mailboxes', []));
        $this->get('/exmail/support-triage')->assertOk()
            ->assertInertia(fn (Page $p) => $p->component('Identity/Account/SupportTriage')
                ->where('canSwitch', true)->where('canLink', false)->where('messages.data.0.subject', $row['subject']));
        $this->postJson('/exmail/support-triage/'.$id.'/orders',['op'=>'list'])->assertForbidden();
        $this->actingAs($vita)->get('/mail')->assertRedirect('/exmail/support-triage');
        $this->get('/mail?view=mailboxes')->assertForbidden();
        $this->get('/exmail/support-triage')->assertOk()
            ->assertInertia(fn (Page $p) => $p->component('Identity/Account/SupportTriage')
                ->where('canSwitch', false)->where('canLink', true)
                ->where('messages.data.0.subject', $row['subject'])->missing('messages.data.0.body'));

        $this->actingAs($vita)->postJson('/exmail/support-triage/'.$id.'/orders',['op'=>'list'])->assertForbidden();
        $vita->customPermissions()->attach(Permission::query()->firstOrCreate(['key'=>'orders.view'],['label'=>'Orders']));
        $link = '/exmail/support-triage/'.$id.'/orders';
        $this->actingAs($vita->fresh())->postJson($link,['op'=>'list'])->assertOk()->assertJsonPath('revision',4);
        $this->postJson($link,['op'=>'add','ids'=>[1],'revision'=>3])->assertConflict();
        $customer = DB::table('customers')->insertGetId(['name'=>'Synthetic buyer','email'=>'buyer.fixture@example.test']);
        $order = DB::table('orders')->insertGetId(['customer_id'=>$customer,'internal_order_number'=>'PRIVATE-1',
            'external_order_number'=>'STORE-1','source_type'=>'manual','order_kind'=>'customer',
            'order_date'=>'2026-12-15','order_status'=>'completed']);
        $kol = DB::table('orders')->insertGetId(['customer_id'=>$customer,'internal_order_number'=>'PRIVATE-2',
            'external_order_number'=>'STORE-2','source_type'=>'manual','order_kind'=>'kol_fulfillment',
            'order_date'=>'2026-12-15','order_status'=>'completed']);
        $preview = '/orders/'.$order.'?preview=1';
        $this->actingAs($other)->getJson($preview)->assertForbidden();
        $this->actingAs($vita->fresh())->getJson($preview)->assertOk()
            ->assertJsonPath('number','STORE-1')->assertJsonPath('status','completed')->assertJsonCount(0,'items')
            ->assertJsonMissingPath('customer')->assertDontSee('PRIVATE');
        $this->get('/orders/'.$order)->assertRedirect();
        $this->postJson($link,['op'=>'search','query'=>'Synthetic'])->assertOk()->assertJsonCount(1,'orders')
            ->assertJsonPath('orders.0.id',$order)->assertDontSee('PRIVATE');
        DB::table('order_addresses')->insert(['order_id'=>$order,'recipient_name'=>'Fixture recipient','phone'=>'000',
            'country'=>'US','province_state'=>'NY','city'=>'Fixture City','address_line_1'=>'Fixture address','email'=>'shipment.fixture@example.test']);
        DB::table('shipments')->insert(['order_id'=>$order,'shipment_status'=>'shipped','tracking_number'=>'DIRECT-TRACK-1234']);
        DB::table('shipment_attempts')->insert(['order_id'=>$order,'attempt_number'=>1,'shipment_status'=>'shipped',
            'tracking_number'=>'PREVIOUS-TRACK-5678','snapshotted_at'=>now()]);
        $child=DB::table('orders')->insertGetId(['customer_id'=>$customer,'internal_order_number'=>'PRIVATE-CHILD',
            'external_order_number'=>'STORE-1-A','source_type'=>'manual','order_kind'=>'customer',
            'fulfillment_parent_id'=>$order,'order_date'=>'2026-12-15','order_status'=>'completed']);
        DB::table('shipments')->insert(['order_id'=>$child,'shipment_status'=>'shipped','tracking_number'=>'CHILD-TRACK-9012']);
        DB::table('shipment_attempts')->insert(['order_id'=>$child,'attempt_number'=>1,'shipment_status'=>'shipped',
            'tracking_number'=>'CHILD-OLD-3456','snapshotted_at'=>now()]);
        DB::table('shipments')->insert(['order_id'=>$kol,'shipment_status'=>'shipped','tracking_number'=>'KOL-PRIVATE-9876']);
        foreach (['buyer.fixture@example.test','SHIPMENT.FIXTURE@example.test','#STORE-1','ore-1','TRACK-1234',
            'TRACK-5678','CHILD-TRACK-9012','CHILD-OLD-3456'] as $term) {
            $this->postJson($link,['op'=>'search','query'=>$term])->assertOk()->assertJsonCount(1,'orders')
                ->assertJsonPath('orders.0.id',$order)->assertJsonPath('orders.0.number','STORE-1')
                ->assertJsonMissingPath('orders.0.email')->assertDontSee('buyer.fixture@example.test');
        }
        foreach (['%_!','KOL-PRIVATE-9876','PRIVATE-CHILD'] as $term) {
            $this->postJson($link,['op'=>'search','query'=>$term])->assertOk()->assertJsonCount(0,'orders');
        }
        $this->assertDatabaseCount('mail_business_links',0);

        $this->postJson($link,['op'=>'add','ids'=>[$kol],'revision'=>4])->assertForbidden();
        $this->postJson($link,['op'=>'add','ids'=>[$order],'revision'=>4])->assertOk()->assertJsonPath('revision',5);
        $this->postJson($link,['op'=>'add','ids'=>[$order],'revision'=>5])->assertOk()->assertJsonCount(1,'orders');
        $this->postJson($link,['op'=>'remove','ids'=>[$order],'revision'=>6])->assertOk()->assertJsonCount(0,'orders');
        $this->postJson($link,['op'=>'add','ids'=>[$order],'revision'=>6])->assertConflict();
        $this->assertDatabaseCount('mail_business_links',1);
        $this->assertDatabaseHas('mail_business_links',['message'=>$id,'object_id'=>$order,'removed_by'=>$vita->id]);
        $this->assertDatabaseHas('orders',['id'=>$order,'order_status'=>'completed']);
        $tickets = '/exmail/support-triage/'.$id.'/tickets';
        $this->postJson($tickets,['op'=>'list'])->assertForbidden();
        $vita->customPermissions()->attach(Permission::query()->firstOrCreate(['key'=>'customers.view'],['label'=>'Customers']));
        $ticket = DB::table('support_tickets')->insertGetId(['customer_id'=>$customer,'subject'=>'Original ticket','status'=>'open','priority'=>'normal','source_type'=>'manual']);
        $this->actingAs($vita->fresh());
        if (!Schema::hasTable('support_ticket_order_links')) {
            $this->postJson($tickets,['op'=>'search','query'=>'STORE-1'])->assertStatus(503);
            $this->createTicketOrderFixtureTable();
        }
        $relation = ['support_ticket_id' => $ticket, 'order_id' => $order];
        if (Schema::hasColumn('support_ticket_order_links', 'linked_by')) {
            $relation += ['linked_by' => $vita->id, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('support_ticket_order_links')->insert($relation);
        // Core DDL alone must not expose the integration.
        $this->postJson($tickets,['op'=>'search','query'=>'STORE-1'])->assertStatus(503);
        config(['ticket_os.enabled'=>true]);
        $this->postJson($tickets,['op'=>'search','query'=>'STORE-1'])->assertStatus(503);
        config(['ticket_os.support_mail_integration_enabled'=>true]);
        $unrelated = DB::table('support_tickets')->insertGetId(['customer_id'=>$customer,'subject'=>'Other ticket','status'=>'open','priority'=>'normal','source_type'=>'manual']);
        $this->postJson($tickets,['op'=>'search','query'=>'Synthetic'])->assertOk()->assertJsonCount(0,'tickets');
        $this->postJson($tickets,['op'=>'search','query'=>'STORE'])->assertOk()->assertJsonCount(1,'tickets')
            ->assertJsonPath('tickets.0.id',$ticket)->assertJsonPath('tickets.0.orderNumber','STORE-1');
        $this->postJson($tickets,['op'=>'search','query'=>'ore-'])->assertOk()->assertJsonCount(1,'tickets');
        $this->postJson($tickets,['op'=>'search','query'=>'%_!'])->assertOk()->assertJsonCount(0,'tickets');
        $this->postJson($tickets,['op'=>'search','query'=>'STORE-2'])->assertOk()->assertJsonCount(0,'tickets');
        $this->postJson($tickets,['op'=>'search','query'=>'STORE-1'])->assertOk()
            ->assertJsonCount(1,'tickets')->assertJsonPath('tickets.0.id',$ticket);
        $this->postJson($tickets,['op'=>'list'])->assertOk()->assertJsonPath('manualLinksEnabled',false);
        $this->postJson($tickets,['op'=>'add','query'=>'STORE-1','ids'=>[$ticket],'revision'=>7])->assertForbidden();
        $vita->customPermissions()->attach(Permission::query()->firstOrCreate(['key'=>'customers.operate'],['label'=>'Operate customers']));
        $this->actingAs($vita->fresh())->postJson($tickets,['op'=>'list'])->assertOk()->assertJsonPath('manualLinksEnabled',true);
        $this->postJson($tickets,['op'=>'add','query'=>'STORE','ids'=>[$ticket],'revision'=>7])->assertNotFound();
        $this->postJson($tickets,['op'=>'add','query'=>'STORE-1','ids'=>[$unrelated],'revision'=>7])->assertNotFound();
        $this->postJson($tickets,['op'=>'add','query'=>'STORE-1','ids'=>[$ticket],'revision'=>7])->assertOk()->assertJsonCount(1,'tickets');
        config(['ticket_os.support_mail_integration_enabled'=>false]);
        $this->postJson($tickets,['op'=>'list'])->assertOk()->assertJsonCount(1,'tickets');
        $this->postJson($tickets,['op'=>'remove','ids'=>[$ticket],'revision'=>8])->assertOk()->assertJsonCount(0,'tickets');
        $this->postJson($tickets,['op'=>'add','query'=>'STORE-1','ids'=>[$ticket],'revision'=>9])->assertStatus(503);
        $this->postJson($tickets,['op'=>'add','ids'=>[$ticket],'revision'=>8])->assertConflict();
        $this->assertDatabaseHas('support_tickets',['id'=>$ticket,'subject'=>'Original ticket','status'=>'open','priority'=>'normal','source_type'=>'manual']);
        $this->assertDatabaseHas('mail_business_links',['object_type'=>'support_ticket','object_id'=>$ticket,'removed_by'=>$vita->id]);
        $guestOrder = DB::table('orders')->insertGetId(['internal_order_number'=>'PRIVATE-GUEST',
            'external_order_number'=>'43503-VA617A','source_type'=>'manual','order_kind'=>'customer',
            'order_date'=>'2026-12-15','order_status'=>'completed']);
        $before = DB::table('customers')->count();
        config(['ticket_os.support_mail_integration_enabled'=>true]);
        $this->post('/ticket-os',['subject'=>'Guest order issue','priority'=>'normal','order_id'=>$guestOrder])->assertRedirect();
        $guestTicket=DB::table('support_tickets')->where('subject','Guest order issue')->value('id');
        $this->assertDatabaseHas('support_tickets',['id'=>$guestTicket,'customer_id'=>null]);
        $this->postJson($tickets,['op'=>'search','query'=>'#43503-VA617A'])->assertOk()->assertJsonCount(1,'tickets')
            ->assertJsonPath('tickets.0.id',$guestTicket)
            ->assertJsonPath('tickets.0.customer',null)
            ->assertJsonPath('tickets.0.url',route('ticket-os.show',$guestTicket));
        foreach (['435', '43503'] as $fragment) {
            $this->postJson($tickets,['op'=>'search','query'=>$fragment])->assertOk()->assertJsonCount(1,'tickets')
                ->assertJsonPath('tickets.0.id',$guestTicket)->assertJsonPath('tickets.0.orderNumber','43503-VA617A');
        }
        $this->postJson($tickets,['op'=>'add','query'=>'43503-VA617A','ids'=>[$ticket],'revision'=>9])->assertNotFound();
        $this->postJson($tickets,['op'=>'add','query'=>'43503-VA617A','ids'=>[$guestTicket],'revision'=>9])->assertOk()->assertJsonCount(1,'tickets');
        $this->postJson($tickets,['op'=>'remove','ids'=>[$guestTicket],'revision'=>10])->assertOk()->assertJsonCount(0,'tickets');
        $this->assertDatabaseHas('mail_business_links',['message'=>$id,'object_type'=>'support_ticket','object_id'=>$guestTicket,'removed_by'=>$vita->id]);
        $this->assertDatabaseHas('orders',['id'=>$guestOrder,'customer_id'=>null,'order_status'=>'completed']);
        $this->assertDatabaseCount('customers',$before);

    }

    public function test_existing_support_links_feed_both_views_and_replace_atomically(): void
    {
        $this->withoutVite();
        $permissions = collect(['customers.view', 'customers.operate', 'orders.view'])
            ->map(fn ($permission) => Permission::query()->firstOrCreate(['key' => $permission], ['label' => $permission])->id);
        $vita = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $viewer = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        foreach ([$vita, $viewer] as $actor) $actor->customPermissions()->attach($permissions->all());
        $mailbox = str_repeat('e', 32);
        $message = str_repeat('f', 32);
        $older = str_repeat('a', 32);
        $key = str_repeat('K', 40);
        config(['ticket_os.enabled' => true, 'ticket_os.support_mail_integration_enabled' => true,
            'support_triage.enabled' => true, 'support_triage.mailbox' => $mailbox,
            'support_triage.vita_actor_id' => $vita->id, 'support_triage.push_key' => $key]);
        if (!Schema::hasTable('support_ticket_order_links')) $this->createTicketOrderFixtureTable();
        $order = DB::table('orders')->insertGetId(['internal_order_number' => 'PRIVATE-R1', 'external_order_number' => 'EXACT-R1',
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-12-15', 'order_status' => 'completed']);
        foreach (['Case A', 'Case B'] as $subject) {
            $ticket = DB::table('support_tickets')->insertGetId(['customer_id' => null,
                'subject' => $subject, 'status' => 'open', 'priority' => 'normal', 'source_type' => 'manual']);
            $ids[] = $ticket;
            $relation = ['order_id' => $order, 'support_ticket_id' => $ticket];
            if (Schema::hasColumn('support_ticket_order_links', 'linked_by')) {
                $relation += ['linked_by' => $vita->id, 'created_at' => now(), 'updated_at' => now()];
            }
            DB::table('support_ticket_order_links')->insert($relation);
        }
        [$first, $second] = $ids;
        DB::table('support_mail_index')->insert([
            ['id' => $message, 'subject' => 'New fixture', 'received_at' => 200, 'direction' => 'inbox'],
            ['id' => $older, 'subject' => 'Older fixture', 'received_at' => 100, 'direction' => 'inbox'],
        ]);
        $fixture = ['mailbox' => $mailbox, 'actor_id' => $vita->id, 'linked_at' => now()];
        DB::table('mail_business_links')->insert([
            $fixture + ['message' => $message, 'object_type' => 'order', 'object_id' => $order],
            $fixture + ['message' => $older, 'object_type' => 'support_ticket', 'object_id' => $first],
            $fixture + ['message' => $older, 'object_type' => 'support_ticket', 'object_id' => $first],
            array_replace($fixture, ['mailbox' => str_repeat('c', 32), 'message' => $message, 'object_type' => 'support_ticket', 'object_id' => $first]),
        ]);
        $triage = '/exmail/support-triage';
        $link = $triage.'/'.$message.'/tickets';
        $this->actingAs($vita->fresh())->get($triage)->assertOk()->assertInertia(fn (Page $p) => $p
            ->where('messages.total', 1)->where('messages.data.0.associationStage', 'order_only'));
        $this->postJson($link, ['op' => 'search', 'query' => 'EXACT-R1'])->assertOk()->assertJsonCount(2, 'tickets')
            ->assertJsonPath('tickets.0.mailCount', 0)->assertJsonPath('tickets.1.mailCount', 1);
        $this->postJson($link, ['op' => 'replace', 'query' => 'EXACT-R1', 'ids' => [$second], 'revision' => 0])->assertConflict();
        $this->postJson($link, ['op' => 'add', 'query' => 'EXACT-R1', 'ids' => [$first], 'revision' => 0])->assertOk()
            ->assertJsonPath('tickets.0.mailCount', 2)->assertJsonPath('revision', 1);
        $this->get($triage)->assertOk()->assertInertia(fn (Page $p) => $p->where('messages.total', 0));
        $this->get('/ticket-os/'.$first)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')->assertInertia(fn (Page $p) => $p
            ->where('mailTimeline.total', 2)->where('mailTimeline.entries.0.id', $message)->where('mailTimeline.entries.1.id', $older)
            ->where('mailTimeline.entries.0.url',route('mail.workspace.show',['mailbox'=>$mailbox,'message'=>$message]))
            ->missing('mailTimeline.entries.0.body'));
        $this->postJson($link, ['op' => 'replace', 'query' => 'EXACT-R1', 'ids' => [$second], 'revision' => 0])->assertConflict();
        $this->postJson($link, ['op' => 'replace', 'query' => 'EXACT', 'ids' => [$second], 'revision' => 1])->assertNotFound();
        $this->get('/ticket-os/'.$first)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline.total', 2));
        $this->postJson($link, ['op' => 'replace', 'query' => 'EXACT-R1', 'ids' => [$second], 'revision' => 1])->assertOk()
            ->assertJsonPath('tickets.0.id', $second)->assertJsonPath('tickets.0.mailCount', 1)->assertJsonPath('revision', 2);
        $this->get('/ticket-os/'.$first)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline.total', 1));
        $this->get('/ticket-os/'.$second)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline.total', 1));
        $this->actingAs($viewer->fresh())->get('/ticket-os/'.$second)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline', null));
        $this->actingAs($vita->fresh())->postJson($link, ['op' => 'remove', 'ids' => [$second], 'revision' => 2])->assertOk()->assertJsonCount(0, 'tickets');
        $this->postJson('/integration/support-mail/index', ['rows' => [['id' => $message, 'received_at' => 201,
            'direction' => 'inbox', 'subject' => 'Replay cannot move mail']]], ['Authorization' => 'Bearer '.$key])->assertOk();
        $this->get('/ticket-os/'.$second)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline.total', 0));
        $this->get($triage)->assertOk()->assertInertia(fn (Page $p) => $p->where('messages.data.0.associationStage', 'order_only'));
        config(['ticket_os.support_reply_receipts_enabled'=>true]);
        DB::table('support_reply_receipts')->insert([
            ['mailbox'=>$mailbox,'actor_id'=>$vita->id,'source_message_id'=>$older,'job_id'=>str_repeat('1',32),'accepted_at'=>300],
            ['mailbox'=>$mailbox,'actor_id'=>$vita->id,'source_message_id'=>$older,'job_id'=>str_repeat('2',32),'accepted_at'=>null],
            ['mailbox'=>$mailbox,'actor_id'=>$viewer->id,'source_message_id'=>$older,'job_id'=>str_repeat('3',32),'accepted_at'=>350],
            ['mailbox'=>str_repeat('c',32),'actor_id'=>$vita->id,'source_message_id'=>$older,'job_id'=>str_repeat('4',32),'accepted_at'=>350],
            ['mailbox'=>$mailbox,'actor_id'=>$vita->id,'source_message_id'=>$message,'job_id'=>str_repeat('5',32),'accepted_at'=>400],
            ['mailbox'=>$mailbox,'actor_id'=>$vita->id,'source_message_id'=>$older,'job_id'=>str_repeat('6',32),'accepted_at'=>99],
        ]);
        // Only linked inbox + its verified reply; duplicate inbox links do not duplicate replies.
        // Removed/replaced parents, other actors/mailboxes, absent time and retrograde time never leak.
        $this->get('/ticket-os/'.$first)->assertOk()->assertInertia(fn (Page $p) => $p
            ->where('mailTimeline.total',2)->where('mailTimeline.inboundTotal',1)
            ->where('mailTimeline.acceptedReplyTotal',1)->where('mailTimeline.waiting','customer_reply_unconfirmed')
            ->where('mailTimeline.entries.0.id','reply:'.str_repeat('1',32))
            ->where('mailTimeline.entries.0.sourceId',$older)->where('mailTimeline.entries.0.direction','sent')
            ->where('mailTimeline.entries.0.receivedAt',300)->missing('mailTimeline.entries.0.body'));
        $this->get('/ticket-os/'.$second)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline.total',0));
        $this->actingAs($viewer->fresh())->get('/ticket-os/'.$first)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline',null));
        $this->actingAs($vita->fresh())->postJson($triage.'/'.$older.'/tickets',['op'=>'remove','ids'=>[$first],'revision'=>0])->assertOk();
        $this->get('/ticket-os/'.$first)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline.total',0));
        // Restore original fixture for subsequent assertions and prove unlink does not erase evidence.
        $this->assertDatabaseHas('support_reply_receipts',['job_id'=>str_repeat('1',32),'accepted_at'=>300]);
        $this->postJson($triage.'/'.$older.'/tickets',['op'=>'add','query'=>'EXACT-R1','ids'=>[$first],'revision'=>1])->assertOk();
        $this->assertDatabaseCount('support_tickets', 2);
        config(['ticket_os.support_mail_integration_enabled' => false]);
        $this->get('/ticket-os/'.$first)->assertOk()->assertInertia(fn (Page $p) => $p->where('mailTimeline', null));
        $this->get($triage)->assertOk()->assertInertia(fn (Page $p) => $p->where('messages.total', 0));
    }


    public function test_thread_projection_is_idempotent_and_only_suggests_with_manual_veto(): void
    {
        $this->withoutVite();
        $actor = User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        foreach (['orders.view', 'customers.view'] as $key) {
            $actor->customPermissions()->attach(Permission::firstOrCreate(['key'=>$key], ['label'=>$key]));
        }
        if (!Schema::hasTable('support_ticket_order_links')) $this->createTicketOrderFixtureTable();
        $box=str_repeat('e',32); $parent=str_repeat('1',32); $child=str_repeat('2',32); $another=str_repeat('3',32); $missing=str_repeat('4',32);
        $key=str_repeat('z',40); $post='/integration/support-mail/threads';
        config(['support_triage.enabled'=>true,'support_triage.mailbox'=>$box,'support_triage.vita_actor_id'=>$actor->id,
            'support_triage.push_key'=>$key,'ticket_os.enabled'=>true,'ticket_os.support_mail_integration_enabled'=>true]);
        $order=DB::table('orders')->insertGetId(['internal_order_number'=>'OID-EVIDENCE','external_order_number'=>'FIXTURE-XYZ',
            'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-12-18','order_status'=>'completed']);
        $ticket=DB::table('support_tickets')->insertGetId(['customer_id'=>null,'subject'=>'Synthetic delivery','status'=>'open','priority'=>'normal','source_type'=>'manual']);
        $rel=['support_ticket_id'=>$ticket,'order_id'=>$order];
        if (Schema::hasColumn('support_ticket_order_links','linked_by')) $rel+=['linked_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()];
        DB::table('support_ticket_order_links')->insert($rel);
        $link=['mailbox'=>$box,'object_type'=>'support_ticket','object_id'=>$ticket,'actor_id'=>$actor->id,'linked_at'=>now()];
        DB::table('mail_business_links')->insert($link+['message'=>$parent]);
        foreach ([$parent=>70,$child=>90,$another=>80] as $id=>$time) {
            DB::table('support_mail_index')->insert(['id'=>$id,'received_at'=>$time,'direction'=>'inbox','subject'=>'Re: #FIXTURE-XYZ']);
        }
        $packet=['version'=>2,'rows'=>[['id'=>$child,'parent_id'=>$parent,'sender_verified'=>false]]];
        $auth=['Authorization'=>'Bearer '.$key];
        $this->postJson($post,$packet,$auth)->assertNotFound();
        config(['support_triage.thread_suggestions'=>true]);
        $this->postJson($post,$packet)->assertForbidden();
        $forged=$packet; $forged['rows'][0]['sender_verified']=true;
        $this->postJson($post,$forged,$auth)->assertUnprocessable();
        $raw=$packet; $raw['rows'][0]['body']='forbidden';
        $this->postJson($post,$raw,$auth)->assertUnprocessable();
        $partial=$packet; $partial['rows'][]=['id'=>$missing,'parent_id'=>$parent,'sender_verified'=>false];
        $this->postJson($post,$partial,$auth)->assertConflict();
        $this->assertDatabaseHas('support_mail_index',['id'=>$child,'thread_projected_at'=>null]);
        $this->postJson($post,$packet,$auth)->assertOk()->assertExactJson(['version'=>2,'accepted'=>[$child]]);
        $this->postJson($post,$packet,$auth)->assertOk()->assertExactJson(['version'=>2,'accepted'=>[$child]]);
        $svc=app(\App\Modules\Support\Application\SupportMailThreadProjection::class);
        $s=$svc->suggestionFor($actor->fresh(),$box,$child);
        $this->assertSame('/ticket-os/'.$ticket,$s['candidates'][0]['url']??null);
        $this->assertFalse($s['automatic']);
        $this->assertDatabaseCount('mail_business_links',1);
        DB::table('support_tickets')->where('id',$ticket)->update(['status'=>'closed']);
        $this->assertNull($svc->suggestionFor($actor->fresh(),$box,$child));
        DB::table('support_tickets')->where('id',$ticket)->update(['status'=>'open']);
        DB::table('support_mail_index')->where('id',$child)->update(['subject'=>'Reference #OTHER-1234']);
        $this->assertNull($svc->suggestionFor($actor->fresh(),$box,$child));
        DB::table('support_mail_index')->where('id',$child)->update(['subject'=>'Re: #FIXTURE-XYZ']);
        $path='/exmail/support-triage/'.$child.'/tickets';
        $confirm=['op'=>'confirm_candidate','query'=>'FIXTURE-XYZ','ids'=>[$ticket],'revision'=>0];
        $this->actingAs($actor->fresh())->postJson($path,['op'=>'list'])->assertOk()
            ->assertJsonPath('suggestion.basis','existing_reply_chain')
            ->assertJsonPath('suggestion.canConfirm',false);
        $this->postJson($path,$confirm)->assertForbidden();
        $actor->customPermissions()->attach(Permission::firstOrCreate(['key'=>'customers.operate'], ['label'=>'Operate']));
        $this->actingAs($actor->fresh())->postJson($path,$confirm)->assertOk()
            ->assertJsonPath('tickets.0.id',$ticket)->assertJsonPath('revision',1);
        $this->postJson($path,['op'=>'remove','ids'=>[$ticket],'revision'=>1])->assertOk()->assertJsonPath('revision',2);
        $this->postJson($path,array_replace($confirm,['revision'=>2]))->assertConflict();
        $this->postJson($post,$packet,$auth)->assertOk();
        $this->assertNull($svc->suggestionFor($actor->fresh(),$box,$child));
        $this->assertDatabaseMissing('mail_business_links',['message'=>$child,'removed_at'=>null]);
        $conflict=$packet; $conflict['rows'][0]['parent_id']=$another;
        $this->postJson($post,$conflict,$auth)->assertOk();
        $this->assertDatabaseHas('support_mail_index',['id'=>$child,'thread_conflicted'=>true,'thread_parent_id'=>$parent]);
        $this->assertNull($svc->suggestionsFor(User::factory()->create(),$box,$child));
        $this->assertDatabaseCount('support_tickets',1);
    }

    public function test_exact_subject_reference_is_advisory_and_ambiguous_tickets_require_a_choice(): void
    {
        $actor = User::factory()->create(['is_active'=>true, 'permission_mode'=>'custom']);
        foreach (['orders.view', 'customers.view', 'customers.operate'] as $key) {
            $actor->customPermissions()->attach(Permission::firstOrCreate(['key'=>$key], ['label'=>$key]));
        }
        if (!Schema::hasTable('support_ticket_order_links')) $this->createTicketOrderFixtureTable();
        $box = str_repeat('e', 32);
        $mail = str_repeat('7', 32);
        config(['support_triage.enabled'=>true, 'support_triage.mailbox'=>$box, 'support_triage.vita_actor_id'=>$actor->id,
            'support_triage.thread_suggestions'=>true, 'ticket_os.enabled'=>true, 'ticket_os.support_mail_integration_enabled'=>true]);
        $createOrder = fn ($id, $number) => DB::table('orders')->insertGetId([
            'internal_order_number'=>$id, 'external_order_number'=>$number, 'source_type'=>'manual',
            'order_kind'=>'customer', 'order_date'=>'2026-12-18', 'order_status'=>'completed',
        ]);
        $order = $createOrder('OID-EXACT', '43503-VA617A');
        $addTicket = function ($status) use ($order, $actor) {
            $ticket = DB::table('support_tickets')->insertGetId(['customer_id'=>null, 'subject'=>'Synthetic', 'status'=>$status, 'priority'=>'normal', 'source_type'=>'manual']);
            $relation = ['support_ticket_id'=>$ticket, 'order_id'=>$order];
            if (Schema::hasColumn('support_ticket_order_links', 'linked_by')) $relation += ['linked_by'=>$actor->id, 'created_at'=>now(), 'updated_at'=>now()];
            DB::table('support_ticket_order_links')->insert($relation);
            return $ticket;
        };
        $first = $addTicket('open');
        $addTicket('closed');
        DB::table('support_mail_index')->insert(['id'=>$mail, 'received_at'=>60, 'direction'=>'inbox', 'subject'=>'Order #43503-VA617A']);
        $svc = app(\App\Modules\Support\Application\SupportMailThreadProjection::class);
        $match = fn () => $svc->orderSuggestionsFor($actor->fresh(), $box, $mail);
        $this->assertFalse($match()['automatic']);
        $this->assertFalse($match()['requiresChoice']);
        $this->assertSame(['/ticket-os/'.$first], array_column($match()['candidates'], 'url'));
        $second = $addTicket('open');
        $this->assertTrue($match()['requiresChoice']);
        $this->assertSame(['/ticket-os/'.$second, '/ticket-os/'.$first], array_column($match()['candidates'], 'url'));
        $this->assertNull($svc->orderSuggestionsFor(User::factory()->create(), $box, $mail));
        $this->assertNull($svc->orderSuggestionsFor($actor->fresh(), str_repeat('b',32), $mail));

        foreach (['Order #43503', 'Order #43503-VA617A-EXTRA', 'Order #43503-VA617A #43504', 'Order #43503-VA617A_more'] as $subject) {
            DB::table('support_mail_index')->where('id',$mail)->update(['subject'=>$subject]);
            $this->assertNull($match());
        }
        DB::table('orders')->where('id',$order)->update(['erp_order_id'=>'C43503-007']);
        DB::table('support_mail_index')->where('id',$mail)->update(['subject'=>'Order #C43503-007']);
        $this->assertSame('43503-VA617A',$match()['orderNumber']);
        DB::table('support_mail_index')->where('id',$mail)->update(['subject'=>'Order #43503-VA617A']);
        $duplicate = $createOrder('OID-DUPLICATE', '43503-VA617A');
        $this->assertNull($match());
        DB::table('orders')->where('id',$duplicate)->update(['archived_at'=>now()]);
        $this->assertNotNull($match());
        $this->assertDatabaseCount('mail_business_links', 0);
        $path = '/exmail/support-triage/'.$mail.'/tickets';
        $confirm = ['op'=>'confirm_candidate', 'query'=>'43503-VA617A', 'ids'=>[$second], 'revision'=>0];
        $this->actingAs($actor->fresh())->postJson($path, array_replace($confirm, ['ids'=>[99999]]))->assertConflict();
        $this->postJson($path, $confirm)->assertOk()->assertJsonPath('tickets.0.id', $second)->assertJsonPath('revision', 1);
        $this->postJson($path, $confirm)->assertConflict();
        $this->postJson($path, ['op'=>'remove', 'ids'=>[$second], 'revision'=>1])->assertOk()->assertJsonPath('revision',2);
        $this->postJson($path, array_replace($confirm, ['revision'=>2]))->assertConflict();
        $this->assertDatabaseMissing('mail_business_links',['message'=>$mail, 'removed_at'=>null]);
        $this->assertNull($match());
        $this->assertDatabaseCount('mail_business_links', 1);
        $this->assertDatabaseCount('support_tickets', 3);
    }

}
