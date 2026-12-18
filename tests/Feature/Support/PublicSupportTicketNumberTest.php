<?php

namespace Tests\Feature\Support;

use App\Modules\Support\Application\SupportTicketService;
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
        $first = $service->create(['subject' => 'Synthetic first ticket', 'public_ticket_number' => 400], null);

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
