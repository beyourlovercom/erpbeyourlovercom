<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Modules\Orders\Application\MailOrderLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MailOrderRecommendationUnionTest extends TestCase
{
    use RefreshDatabase;

    public function test_internal_title_and_external_sender_are_independent_ranked_bounded_and_never_mutate(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $actor->customPermissions()->attach(Permission::firstOrCreate(['key' => 'orders.view'], ['label' => 'Orders']));
        $outsider = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $make = function ($suffix, $number, $email, $more = []) {
            $customer = DB::table('customers')->where('email', $email)->value('id') ?? DB::table('customers')->insertGetId(['name' => 'Synthetic', 'email' => $email]);

            return DB::table('orders')->insertGetId(array_replace(['customer_id' => $customer, 'internal_order_number' => 'FIXTURE-'.$suffix,
                'external_order_number' => $number, 'source_type' => 'manual', 'order_kind' => 'customer',
                'order_date' => '2026-12-23', 'order_status' => 'pending_shipment'], $more));
        };
        $exact = $make('exact', '43875-TW05C', 'buyer@example.invalid');
        $prefix = $make('prefix', 'C43875-007', 'other@example.invalid');
        $sameEmail = $make('email', '43999-ABC', 'buyer@example.invalid');
        $wrongNumeric = $make('false-number', '143875-TW05C', 'other@example.invalid');
        $internalEmail = $make('internal', '44000-ABC', 'support@beyourlover.com');
        $archived = $make('archived', '43875-OLD', 'buyer@example.invalid', ['archived_at' => now()]);
        $child = $make('child', '43875-CHILD', 'buyer@example.invalid', ['fulfillment_parent_id' => $exact]);
        $mailbox = str_repeat('a', 32);
        $message = str_repeat('b', 32);
        $run = fn ($mail) => app(MailOrderLinks::class)->run($actor->fresh(), $mailbox, $message, ['op' => 'recommend'], true, $mail, true);
        $self = $run(['from' => 'Support <support@beyourlover.com>', 'subject' => '[BeYourLover] New order #43875-TW05C', 'text' => 'Unrelated body #44000']);
        $this->assertSame([$exact, $prefix], array_column($self, 'id'));
        $this->assertSame(['exact_order_number', 'exact_order_number'], array_column($self, 'match'));
        $external = $run(['from' => 'Buyer <BUYER@example.invalid>', 'subject' => 'Order #43875-TW05C']);
        $this->assertSame([$exact, $prefix, $sameEmail], array_column($external, 'id'));
        $this->assertSame(['exact_order_and_sender', 'exact_order_number', 'exact_sender_email'], array_column($external, 'match'));
        $onlyEmail = $run(['from' => 'buyer@example.invalid', 'subject' => 'Hello']);
        $this->assertEqualsCanonicalizing([$exact, $sameEmail], array_column($onlyEmail, 'id'));
        $this->assertSame(['exact_sender_email', 'exact_sender_email'], array_column($onlyEmail, 'match'));
        $this->assertSame([$exact, $prefix], array_column($run(['from' => 'ambiguous-not-address', 'subject' => 'Order #43875-TW05C']), 'id'));
        $this->assertSame([], $run(['from' => 'support@beyourlover.com', 'subject' => 'Notification']));
        $this->assertSame([], $run(['from' => 'robot@sub.beyourlover.com', 'subject' => 'Notification']));
        $this->assertDatabaseCount('mail_business_links', 0);
        DB::table('mail_business_links')->insert(['mailbox' => $mailbox, 'message' => $message, 'object_type' => 'order', 'object_id' => $exact, 'actor_id' => $actor->id, 'linked_at' => now()]);
        $this->assertSame([$prefix, $sameEmail], array_column($run(['from' => 'buyer@example.invalid', 'subject' => 'Order #43875-TW05C']), 'id'));
        try {
            app(MailOrderLinks::class)->run($outsider, $mailbox, $message, ['op' => 'recommend'], true, ['from' => 'buyer@example.invalid', 'subject' => 'Order #43875'], true);
            $this->fail('missing order view');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertDatabaseCount('mail_business_links', 1);
    }
}
