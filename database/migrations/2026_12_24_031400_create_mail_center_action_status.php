<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        Schema::create('mail_center_action_receipts', function(Blueprint $t) {
            $t->char('mailbox',32); $t->unsignedBigInteger('actor_id'); $t->char('job_id',32);
            $t->char('source_message_id',32); $t->string('kind',12); $t->string('state',16);
            $t->unsignedBigInteger('accepted_at')->nullable(); $t->timestamp('created_at');
            $t->primary(['mailbox','actor_id','job_id']);
            $t->index(['mailbox','actor_id','source_message_id'],'mail_action_source');
        });
        Schema::create('mail_center_action_intents', function(Blueprint $t) {
            $t->char('mailbox',32); $t->unsignedBigInteger('actor_id'); $t->char('request_hash',64);
            $t->char('source_message_id',32)->nullable(); $t->string('kind',12); $t->timestamp('created_at');
            $t->primary(['mailbox','actor_id','request_hash']);
        });
        Schema::create('mail_center_stars', function(Blueprint $t) {
            $t->char('mailbox',32); $t->unsignedBigInteger('actor_id'); $t->char('message',32); $t->timestamp('created_at');
            $t->primary(['mailbox','actor_id','message']);
        });
    }
    public function down(): void {
        foreach(['mail_center_action_receipts','mail_center_stars','mail_center_action_intents'] as $table)
            if(Schema::hasTable($table)&&DB::table($table)->exists())throw new RuntimeException('Preserve explicit mail status evidence; roll back application code only.');
        Schema::dropIfExists('mail_center_action_intents'); Schema::dropIfExists('mail_center_stars'); Schema::dropIfExists('mail_center_action_receipts');
    }
};

