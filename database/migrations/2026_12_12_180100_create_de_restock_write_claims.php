<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('de_restock_write_claims', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('independent_restock_orders')->restrictOnDelete();
            $t->string('kind', 16);
            $t->string('identity', 100);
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
        if (DB::table('de_restock_write_claims')->exists()) {
            throw new RuntimeException('DE write evidence must be retained');
        }
        Schema::dropIfExists('de_restock_write_claims');
    }
};
