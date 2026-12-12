<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealer_woo_review_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('connection_id')->constrained('dealer_woo_connections')->restrictOnDelete();
            $t->unsignedBigInteger('remote_order_id');
            $t->string('remote_number', 128);
            $t->string('order_date', 10);
            $t->json('cooperation_lines');
            $t->boolean('mixed')->default(false);
            $t->string('snapshot_hash', 64);
            $t->string('status', 16)->default('pending');
            $t->foreignId('order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->unique(['connection_id', 'remote_order_id']);
            $t->index(['connection_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('dealer_woo_review_orders')->exists()) {
            throw new RuntimeException('Preserve dealer Woo review history; forward repair only.');
        }
        Schema::dropIfExists('dealer_woo_review_orders');
    }
};
