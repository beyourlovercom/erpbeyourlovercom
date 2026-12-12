<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moreplus_restock_inbounds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->unique()->constrained('independent_restock_orders')->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->string('reference', 50)->unique();
            $t->string('inbound_id', 30)->unique();
            $t->string('inbound_no', 80)->unique();
            $t->char('snapshot_hash', 64);
            $t->char('payload_hash', 64);
            $t->longText('request_payload');
            $t->longText('proof');
            $t->char('label_sha256', 64);
            $t->mediumText('label_pdf_base64');
            $t->unsignedBigInteger('operator_id');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('moreplus_restock_inbounds')->exists()) {
            throw new RuntimeException('MorePlus inbound evidence must be retained');
        }
        Schema::dropIfExists('moreplus_restock_inbounds');
    }
};
