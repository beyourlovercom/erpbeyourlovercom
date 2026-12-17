<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ticket_os_lost_parcels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained('support_tickets')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('shipment_id')->unique()->constrained('shipments')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('order_number', 128);
            $table->string('tracking_number', 128);
            $table->string('tracking_key', 64)->unique();
            $table->string('status', 16)->default('open');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['warehouse_id', 'status', 'id'], 'ticket_os_lost_export_scope');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('ticket_os_lost_parcels') && DB::table('ticket_os_lost_parcels')->exists()) {
            throw new RuntimeException('Lost-parcel compensation history must be retained; use forward recovery.');
        }
        Schema::dropIfExists('ticket_os_lost_parcels');
    }
};
