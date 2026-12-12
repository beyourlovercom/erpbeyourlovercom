<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moreplus_restock_write_claims', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('independent_restock_orders')->restrictOnDelete();
            $t->string('kind', 16);
            $t->string('identity', 80);
            $t->unique(['kind', 'identity']);
            $t->char('snapshot_hash', 64);
            $t->char('payload_hash', 64);
            $t->longText('payload');
            $t->uuid('claim_token')->unique();
            $t->string('status', 20);
            $t->longText('acknowledgement')->nullable();
            $t->unsignedBigInteger('operator_id');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('moreplus_restock_write_claims')->exists()) {
            throw new RuntimeException('MorePlus write evidence must be retained');
        }
        Schema::dropIfExists('moreplus_restock_write_claims');
    }
};
