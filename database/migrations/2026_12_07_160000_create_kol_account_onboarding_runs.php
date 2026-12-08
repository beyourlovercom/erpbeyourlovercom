<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kol_account_onboarding_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('kol_id')->unique()->constrained('kols')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('status', 32)->index();
            $table->string('result_code', 100)->nullable();
            $table->json('request_metadata');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kol_account_onboarding_runs');
    }
};
