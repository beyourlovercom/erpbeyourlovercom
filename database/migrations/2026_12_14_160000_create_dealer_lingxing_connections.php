<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealer_lingxing_connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $t->text('app_id_encrypted');
            $t->text('app_secret_encrypted');
            $t->text('access_token_encrypted');
            $t->text('refresh_token_encrypted');
            $t->timestamp('expires_at');
            $t->timestamp('verified_at');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('dealer_lingxing_connections')->exists()) {
            throw new RuntimeException('Preserve dealer Lingxing credentials; forward repair only.');
        }
        Schema::dropIfExists('dealer_lingxing_connections');
    }
};
