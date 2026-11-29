<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kol_email_settings', function (Blueprint $table) {
            $table->string('type', 32)->primary();
            $table->boolean('enabled');
            $table->unsignedSmallInteger('delay_minutes');
            $table->string('subject', 250);
            $table->text('body');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('kol_email_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 32);
            $table->unsignedBigInteger('kol_id');
            $table->string('connection_key', 191);
            $table->unsignedBigInteger('affiliate_id');
            $table->unsignedBigInteger('coupon_id');
            $table->string('coupon_code');
            $table->string('recipient');
            $table->string('subject', 250);
            $table->text('body');
            $table->string('status', 32);
            $table->string('result_code', 64)->nullable();
            $table->timestamp('due_at');
            $table->timestamp('expires_at');
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamps();
            $table->unique(['type', 'connection_key', 'affiliate_id'], 'kol_email_once');
            $table->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kol_email_tasks');
        Schema::dropIfExists('kol_email_settings');
    }
};
