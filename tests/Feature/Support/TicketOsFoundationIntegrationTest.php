<?php

namespace Tests\Feature\Support;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\Permission;
use App\Modules\Customers\Infrastructure\Models\Customer;
use App\Modules\Support\Application\TicketOS\TicketOrderLinkService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\TicketOS\LostParcelEvidence;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TicketOsFoundationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $extra = []): Order
    {
        return Order::query()->create(array_merge([
            'internal_order_number' => 'TOS-'.uniqid(), 'erp_order_id' => 'TOS-'.uniqid(),
            'source_type' => 'manual', 'order_kind' => 'customer',
            'order_date' => '2026-12-14', 'order_status' => 'shipped', 'currency' => 'USD',
        ], $extra));
    }

    private function warehouse(string $code): Warehouse
    {
        return Warehouse::query()->create(['slug' => strtolower($code), 'code' => $code, 'name' => $code, 'country_code' => 'US', 'is_active' => true]);
    }

    public function test_order_reference_uses_existing_ticket_and_rejects_duplicate(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $ticket = SupportTicket::query()->create(['subject' => 'Synthetic', 'status' => 'open', 'priority' => 'normal', 'source_type' => 'manual']);
        $order = $this->order();
        $row = ['support_ticket_id' => $ticket->id, 'order_id' => $order->id, 'linked_by' => $actor->id];
        DB::table('support_ticket_order_links')->insert($row);
        self::assertSame(1, DB::table('support_ticket_order_links')->count());
        $this->expectException(QueryException::class);
        DB::table('support_ticket_order_links')->insert($row);
    }

    private function operator(array $permissions): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['key' => 'tos-'.uniqid(), 'label' => 'Synthetic ticket operator']);
        foreach ($permissions as $key) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $actor->roles()->attach($role);
        return $actor;
    }

    public function test_explicit_order_link_is_idempotent_and_audited(): void
    {
        $actor = $this->operator(['customers.view', 'customers.operate', 'orders.view']);
        $customer = Customer::query()->create(['name' => 'Synthetic customer', 'source_type' => 'manual']);
        $ticket = SupportTicket::query()->create(['customer_id' => $customer->id, 'subject' => 'Synthetic', 'status' => 'open', 'priority' => 'normal', 'source_type' => 'manual']);
        $order = $this->order(['customer_id' => $customer->id]);
        $service = $this->app->make(TicketOrderLinkService::class);
        $id = $service->link($actor, $ticket, $order);
        self::assertSame($id, $service->link($actor, $ticket, $order));
        self::assertSame(1, DB::table('support_ticket_order_links')->count());
        self::assertSame(1, \App\Modules\Audit\Infrastructure\Models\AuditRecord::query()->where('action', 'support_ticket.order_linked')->count());
    }

    public function test_cross_customer_order_link_is_denied(): void
    {
        $actor = $this->operator(['customers.view', 'customers.operate', 'orders.view']);
        $customer = Customer::query()->create(['name' => 'Synthetic customer A', 'source_type' => 'manual']);
        $other = Customer::query()->create(['name' => 'Synthetic customer B', 'source_type' => 'manual']);
        $ticket = SupportTicket::query()->create(['customer_id' => $customer->id, 'subject' => 'Synthetic', 'status' => 'open', 'priority' => 'normal', 'source_type' => 'manual']);
        $order = $this->order(['customer_id' => $other->id]);
        try {
            $this->app->make(TicketOrderLinkService::class)->link($actor, $ticket, $order);
            self::fail('Expected cross-customer denial');
        } catch (HttpException $e) {
            self::assertSame(422, $e->getStatusCode());
        }
        self::assertSame(0, DB::table('support_ticket_order_links')->count());
    }

    public function test_order_link_requires_write_permission(): void
    {
        $actor = $this->operator(['customers.view', 'orders.view']);
        $ticket = SupportTicket::query()->create(['subject' => 'Synthetic', 'status' => 'open', 'priority' => 'normal', 'source_type' => 'manual']);
        try {
            $this->app->make(TicketOrderLinkService::class)->link($actor, $ticket, $this->order());
            self::fail('Expected permission denial');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame(0, DB::table('support_ticket_order_links')->count());
    }

    public function test_lost_original_warehouse_is_not_replacement_warehouse(): void
    {
        $root = $this->order();
        $first = $this->warehouse('TOS-ORIGINAL');
        $second = $this->warehouse('TOS-REPLACEMENT');
        $original = $root->shipment()->create(['warehouse_id' => $first->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'TOS-OLD', 'shipped_at' => now()]);
        $replacement = $this->order(['fulfillment_parent_id' => $root->id, 'fulfillment_role' => 'replacement', 'fulfillment_suffix' => 'R1', 'fulfillment_reason' => 'lost']);
        $replacement->shipment()->create(['warehouse_id' => $second->id, 'shipment_status' => 'pending']);
        $result = (new LostParcelEvidence)->resolve($replacement, $original, 'synthetic confirmed loss proof');
        self::assertSame($first->id, $result['original_warehouse_id']);
        self::assertSame('TOS-OLD', $result['original_tracking_number']);
        self::assertSame($replacement->id, $result['replacement_order_id']);
        self::assertSame('TOS-OLD', $original->fresh()->tracking_number);
    }

    public function test_replacement_reason_alone_is_not_loss_confirmation(): void
    {
        $root = $this->order();
        $original = $root->shipment()->create(['warehouse_id' => $this->warehouse('TOS-PROOF')->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'TOS-PROOF', 'shipped_at' => now()]);
        $replacement = $this->order(['fulfillment_parent_id' => $root->id, 'fulfillment_role' => 'replacement', 'fulfillment_reason' => 'lost']);
        $this->expectException(DomainException::class);
        (new LostParcelEvidence)->resolve($replacement, $original, '');
    }

    public function test_missing_origin_in_split_order_is_not_inferred(): void
    {
        $root = $this->order();
        $child = $this->order(['fulfillment_parent_id' => $root->id, 'fulfillment_role' => 'original', 'fulfillment_suffix' => 'A']);
        $original = $child->shipment()->create(['warehouse_id' => $this->warehouse('TOS-SPLIT')->id, 'shipment_status' => 'shipped', 'carrier' => 'USPS', 'tracking_number' => 'TOS-SPLIT', 'shipped_at' => now()]);
        $replacement = $this->order(['fulfillment_parent_id' => $root->id, 'fulfillment_role' => 'replacement', 'fulfillment_reason' => 'lost']);
        $this->expectException(DomainException::class);
        (new LostParcelEvidence)->resolve($replacement, $original, 'synthetic confirmation');
    }
}
