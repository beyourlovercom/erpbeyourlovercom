<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Modules\Identity\Application\MailNativeReadProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MailNativeRoleProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_does_not_inherit_mailboxes_and_vita_and_greta_are_canonical_scopes(): void
    {
        $vita = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $andy = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $greta = User::factory()->create(['is_active' => true, 'email' => 'greta@beyourlover.com', 'permission_mode' => 'custom']);
        $admin = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $admin->customPermissions()->attach(Permission::firstOrCreate(['key' => 'system.permissions.manage'], ['label' => 'Manage']));
        $support = str_repeat('b', 32);
        $owner = str_repeat('a', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'byl_mail_center.support_workspace' => true, 'support_triage.enabled' => true, 'support_triage.mailbox' => $support, 'support_triage.vita_actor_id' => $vita->id,
            'byl_mail_center.workspace_mailbox' => $owner, 'byl_mail_center.production_address' => 'andy@beyourlover.com',
            'byl_mail_center.greta_alias_enabled' => true, 'byl_mail_center.greta_alias_user_id' => (string) $greta->id, 'greta_andy_read.enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($vita, $andy, $support, $owner) {
            if (! str_ends_with($r->url(), '/settings')) {
                return Http::response([], 403);
            }
            $rows = [];
            if ($r->hasHeader('X-BYL-Actor', 'erp-'.$vita->id)) {
                $rows = [['id' => $support, 'address' => 'support@beyourlover.com', 'enabled' => true, 'read' => true, 'send' => true]];
            }
            if ($r->hasHeader('X-BYL-Actor', 'erp-'.$andy->id)) {
                $rows = [['id' => $owner, 'address' => 'andy@beyourlover.com', 'enabled' => true, 'read' => true, 'send' => true]];
            }

            return Http::response(['mailboxes' => $rows]);
        });
        $reader = app(MailNativeReadProjection::class);
        $this->assertSame([], $reader->accounts($admin));
        foreach ([[$vita, $support], [$andy, $owner], [$greta, $owner]] as [$actor,$expected]) {
            $rows = $reader->accounts($actor);
            $this->assertCount(1, $rows);
            $this->assertSame($expected, $rows[0]['id']);
            $this->assertTrue($rows[0]['access']['canRead']);
            $this->assertFalse($rows[0]['access']['canWrite']);
            $this->assertFalse($rows[0]['access']['canSend']);
        }
        config(['byl_mail_center.greta_alias_user_id' => (string) $admin->id]);
        $this->assertSame([], $reader->accounts($greta));
        $this->assertSame([], $reader->accounts($admin)); // same name/email never inferred; explicit canonical identity remains.
    }

    public function test_native_support_ticket_detail_requires_exact_linked_source_and_actor(): void
    {
        $this->withoutVite();
        $mailbox = str_repeat('b', 32);
        $message = str_repeat('a', 32);
        $key = str_repeat('K', 40);
        $vita = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $other = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        foreach (['customers.view', 'customers.operate', 'orders.view'] as $permission) {
            $vita->customPermissions()->attach(Permission::firstOrCreate(['key' => $permission], ['label' => $permission]));
            $other->customPermissions()->attach(Permission::firstOrCreate(['key' => $permission], ['label' => $permission]));
        }
        config(['support_triage.enabled' => true, 'support_triage.mailbox' => $mailbox, 'support_triage.push_key' => $key, 'support_triage.vita_actor_id' => $vita->id, 'support_triage.pilot_subject' => '',
            'ticket_os.enabled' => true, 'ticket_os.support_mail_integration_enabled' => true, 'ticket_os.public_ticket_numbers_enabled' => true,
            'byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.support_workspace' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32))]);
        DB::table('support_ticket_number_sequences')->where('scope', 'public')->update(['last_number' => 100]);
        $this->postJson('/integration/support-mail/index', ['rows' => [['id' => $message, 'received_at' => 100, 'direction' => 'inbox', 'subject' => 'Synthetic return']]], ['Authorization' => 'Bearer '.$key])->assertOk();
        $order = DB::table('orders')->insertGetId(['internal_order_number' => 'R2-PRIVATE', 'external_order_number' => 'R2-58241', 'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-12-23', 'order_status' => 'completed']);
        $response = $this->actingAs($vita->fresh())->postJson('/exmail/support-triage/'.$message.'/tickets', ['op' => 'create_ticket', 'revision' => 0, 'order_id' => $order, 'order_number' => 'R2-58241', 'subject' => 'Synthetic linked ticket', 'issue' => 'return_refund', 'priority' => 'normal', 'note' => 'Synthetic note', 'allow_existing' => false])->assertOk();
        $ticket = (int) $response->json('tickets.0.id');
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($vita, $mailbox, $message) {
            if (! $r->hasHeader('X-BYL-Actor', 'erp-'.$vita->id)) {
                return Http::response([], 403);
            }
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $mailbox, 'address' => 'support@beyourlover.com', 'enabled' => true, 'read' => true]]]);
            }
            if (str_ends_with($r->url(), '/messages/'.$message)) {
                return Http::response(['subject' => 'Synthetic return', 'from' => 'buyer@example.invalid', 'text' => 'Synthetic body']);
            }

            return Http::response([], 403);
        });
        $id = $mailbox.'~'.$message.'~inbox';
        $reader = app(MailNativeReadProjection::class);
        $email = $reader->detail($vita->fresh(), $id)['email'];
        $this->assertSame($ticket, (int) $email['bylTicket']['tickets'][0]['id']);
        $this->assertSame($ticket, (int) $reader->ticketDetail($vita->fresh(), $id, $ticket)['id']);
        try {
            $reader->ticketDetail($other->fresh(), $id, $ticket);
            $this->fail('Unauthorized ticket detail allowed');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
