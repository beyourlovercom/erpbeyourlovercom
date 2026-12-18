<?php

namespace Tests\Feature\Support;

use App\Modules\Support\Application\SupportTicketService;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PublicSupportTicketNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_sequence_does_not_change_legacy_ids_and_rollback_does_not_consume_numbers(): void
    {
        $service = app(SupportTicketService::class);
        $legacy = $service->create(['subject' => 'Historical ticket'], null);
        $legacyLabel = $legacy->ticket_number;
        config(['ticket_os.public_ticket_numbers_enabled' => true]);
        try {
            $service->create(['subject' => 'Competing request'], null);
            $this->fail('Regular creates must not take reserved #100.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('reserved', $exception->getMessage());
        }

        $vita = User::factory()->create(['name'=>'Vita','is_active'=>true]);
        $andy = User::factory()->create(['name'=>'Andy','is_active'=>true]);
        $options = ['--vita-id'=>$vita->id,'--andy-id'=>$andy->id,'--commit'=>true];
        $this->artisan('ticket-os:bootstrap-internal-100', array_replace($options, ['--vita-id'=>$andy->id]))->assertFailed();
        $this->assertDatabaseMissing('support_tickets', ['public_ticket_number'=>100]);
        $this->artisan('ticket-os:bootstrap-internal-100', $options)->assertSuccessful();
        $this->artisan('ticket-os:bootstrap-internal-100', $options)->assertSuccessful();
        $first = SupportTicket::query()->where('public_ticket_number', 100)->sole();
        $this->assertSame('resolved', $first->status);
        $this->assertNull($first->customer_id);
        $this->assertSame('Vita', $first->requester_name);
        $this->assertSame($andy->id, $first->assigned_user_id);
        $this->assertDatabaseMissing('support_ticket_order_links', ['support_ticket_id'=>$first->id]);

        DB::beginTransaction();
        try {
            $rolledBack = $service->create(['subject' => 'Rolled back'], null);
            $this->assertSame('#101', $rolledBack->ticket_number);
        } finally {
            DB::rollBack();
        }
        $second = $service->create(['subject' => 'Synthetic second ticket'], null);
        $third = $service->create(['subject' => 'Synthetic third ticket'], null);
        $this->assertSame(['#100', '#101', '#102'], [$first->ticket_number, $second->ticket_number, $third->ticket_number]);
        $this->assertSame($legacyLabel, $legacy->fresh()->ticket_number);
        $this->assertNull($legacy->fresh()->public_ticket_number);
        $this->assertNotSame(100, $first->id);
        $this->assertSame(102, (int) DB::table('support_ticket_number_sequences')->where('scope', 'public')->value('last_number'));
        $this->assertDatabaseMissing('support_tickets', ['subject' => 'Rolled back']);
        $service->update($first, ['subject' => 'Updated', 'public_ticket_number' => 700], null);
        $this->assertSame('#100', $first->fresh()->ticket_number);
        $this->assertDatabaseHas('support_tickets', ['id' => $third->id, 'public_ticket_number' => 102]);
    }
}
