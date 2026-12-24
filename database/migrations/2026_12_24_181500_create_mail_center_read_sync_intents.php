<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_center_read_marks', fn (Blueprint $t) => $t->string('origin', 16)->default('erp'));
        Schema::create('mail_center_read_sync_intents', function (Blueprint $t) {
            $t->char('mailbox', 32);
            $t->char('message', 32);
            $t->uuid('operation_id')->unique();
            $t->unsignedBigInteger('generation');
            $t->unsignedBigInteger('actor_id');
            $t->boolean('desired');
            $t->boolean('historical')->default(false);
            $t->string('status', 16)->index();
            $t->uuid('lease_id')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->unsignedBigInteger('confirmed_generation')->nullable();
            $t->unsignedBigInteger('provider_epoch')->nullable();
            $t->unsignedBigInteger('provider_uid')->nullable();
            $t->boolean('provider_seen')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->string('failure_code', 32)->nullable();
            $t->timestamps();
            $t->primary(['mailbox', 'message']);
            $t->index(['mailbox', 'status', 'updated_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('mail_center_read_sync_intents')->exists()) {
            throw new RuntimeException('Preserve pending/confirmed mailbox read intent evidence.');
        }
        if (DB::table('mail_center_read_marks')->where('origin', 'provider')->exists()) {
            throw new RuntimeException('Preserve observed mailbox read state.');
        }
        Schema::dropIfExists('mail_center_read_sync_intents');
        Schema::table('mail_center_read_marks', fn (Blueprint $t) => $t->dropColumn('origin'));
    }
};
