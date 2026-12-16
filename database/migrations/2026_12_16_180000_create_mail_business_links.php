<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mail_business_links', function (Blueprint $table) {
            $table->id();
            $table->char('mailbox', 32);
            $table->char('message', 32);
            $table->string('object_type', 24);
            $table->unsignedBigInteger('object_id');
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('linked_at');
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->index(['mailbox', 'message', 'object_type']);
            $table->index(['object_type', 'object_id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('mail_business_links') && \Illuminate\Support\Facades\DB::table('mail_business_links')->exists()) {
            throw new RuntimeException('Preserve mail association history before rollback.');
        }
        Schema::dropIfExists('mail_business_links');
    }
};
