<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealer_woo_connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $t->string('host', 253)->unique();
            $t->string('host_identity', 253)->unique();
            $t->text('consumer_key_encrypted');
            $t->text('consumer_secret_encrypted');
            $t->boolean('enabled')->default(false);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('dealer_woo_connections')->exists() || DB::table('order_external_references')->where('provider', 'dealer_woocommerce')->exists()) {
            throw new RuntimeException('Dealer Woo connections or references exist; preserve identity');
        }
        Schema::dropIfExists('dealer_woo_connections');
    }
};
