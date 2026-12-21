<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('support_reply_receipts', function (Blueprint $table): void {
            $table->char('mailbox', 32);
            $table->char('job_id', 32);
            $table->unsignedBigInteger('actor_id');
            $table->char('source_message_id', 32);
            $table->unsignedBigInteger('accepted_at')->nullable();
            $table->primary(['mailbox', 'job_id']);
            $table->index(['mailbox', 'source_message_id', 'actor_id'], 'support_reply_source_actor');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('support_reply_receipts') && DB::table('support_reply_receipts')->exists()) {
            throw new RuntimeException('Preserve observed Support reply evidence; disable the feature instead.');
        }
        Schema::dropIfExists('support_reply_receipts');
    }
};
