<?php

namespace Tests\Unit\Support;

use App\Modules\Support\Application\TicketOS\ClaimAmount;
use App\Modules\Support\Application\TicketOS\MockMailThreadReader;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TicketOsFoundationTest extends TestCase
{
    private function costs(): array
    {
        return ['refund_loss' => 0, 'replacement_goods' => 8500, 'replacement_freight' => 4000, 'return_freight' => 1500, 'other_direct' => 0];
    }

    public function test_confirmed_balance_excludes_unconfirmed_amount(): void
    {
        self::assertSame(['net_loss' => 14000, 'requested' => 14000, 'confirmed' => 12000, 'received' => 5000, 'outstanding_confirmed' => 7000, 'awaiting_confirmation' => 2000], ClaimAmount::calculate($this->costs(), 0, 10000, 12000, 5000));
    }

    public function test_partial_responsibility_and_recovery(): void
    {
        self::assertSame(6000, ClaimAmount::calculate($this->costs(), 2000, 5000)['requested']);
    }

    public function test_recovery_cannot_create_negative_claim(): void
    {
        self::assertSame(0, ClaimAmount::calculate($this->costs(), 15000, 10000)['requested']);
    }

    public function test_missing_cost_is_not_assumed_zero(): void
    {
        $costs = $this->costs();
        unset($costs['replacement_freight']);
        $this->expectException(InvalidArgumentException::class);
        ClaimAmount::calculate($costs, 0, 10000);
    }

    public function test_overpayment_cannot_be_recorded_as_settlement(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ClaimAmount::calculate($this->costs(), 0, 10000, 12000, 12001);
    }

    public function test_mock_mail_reference_requires_exact_actor_mailbox_thread(): void
    {
        $reader = new MockMailThreadReader([[7, 'mailbox-a', 'thread-a']]);
        self::assertTrue($reader->canReference(7, 'mailbox-a', 'thread-a'));
        self::assertFalse($reader->canReference(8, 'mailbox-a', 'thread-a'));
        self::assertFalse($reader->canReference(7, 'mailbox-b', 'thread-a'));
        self::assertFalse($reader->canReference(7, 'mailbox-a', 'thread-b'));
    }
}
