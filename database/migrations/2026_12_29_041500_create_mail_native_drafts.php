<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_native_drafts', function (Blueprint $table): void {
            $table->string('id', 32)->primary();
            $table->unsignedBigInteger('actor_id')->index();
            $table->string('mailbox', 32);
            $table->string('source_id', 32)->nullable();
            $table->string('active_scope', 64)->nullable()->unique();
            $table->unsignedInteger('revision')->default(0);
            $table->string('state', 24);
            $table->string('operation_key', 64)->nullable()->unique();
            // Only encrypted user-owned draft content, no second outbox or delivery jobs.
            $table->longText('sealed');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('mail_native_drafts') && DB::table('mail_native_drafts')->exists()) {
            throw new RuntimeException('Refusing to drop populated native mail drafts and unresolved receipts.');
        }
        Schema::dropIfExists('mail_native_drafts');
    }
};
