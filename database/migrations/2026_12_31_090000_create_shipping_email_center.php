<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_email_templates', function (Blueprint $t): void {
            $t->id();
            $t->string('subject', 250);
            $t->text('html');
            $t->text('plain');
            $t->string('revision', 64)->unique();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('shipping_email_settings', function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();
            $t->boolean('enabled')->default(false);
            $t->uuid('activation_id')->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->unsignedBigInteger('template_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('shipping_email_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('audit_id')->unique();
            $t->uuid('activation_id')->index();
            $t->unsignedBigInteger('template_id');
            $t->unsignedBigInteger('root_order_id');
            $t->unsignedBigInteger('fulfillment_order_id');
            $t->unsignedBigInteger('shipment_id');
            $t->string('package_key', 64)->index();
            $t->string('package_instance', 64)->index();
            $t->string('dispatch_key', 64)->nullable()->unique();
            $t->string('fingerprint', 64);
            $t->string('status', 32)->index();
            $t->string('result_code', 64)->nullable();
            $t->string('request_hash', 64)->nullable();
            $t->timestamp('claimed_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['shipping_email_tasks', 'shipping_email_settings', 'shipping_email_templates'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Tracking-ready mail evidence is populated; roll back code while retaining tables.');
            }
        }
        Schema::dropIfExists('shipping_email_tasks');
        Schema::dropIfExists('shipping_email_settings');
        Schema::dropIfExists('shipping_email_templates');
    }
};
