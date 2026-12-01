<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipout_retry_preparations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('prior_attempt_id')->unique();
            $table->string('prior_provider_order_id', 128);
            $table->string('provider_order_no', 60)->unique();
            $table->unsignedBigInteger('operator_id');
            $table->unsignedBigInteger('workflow_revision');
            $table->unsignedBigInteger('routing_revision');
            $table->timestamp('verified_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipout_retry_preparations');
    }
};
