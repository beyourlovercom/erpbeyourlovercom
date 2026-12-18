<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('support_mail_index', function (Blueprint $table): void {
            $table->char('thread_parent_id', 32)->nullable();
            $table->timestamp('thread_projected_at')->nullable();
            $table->boolean('thread_conflicted')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('support_mail_index')->whereNotNull('thread_projected_at')->exists()) {
            throw new RuntimeException('Preserve Support reply evidence; disable suggestions instead.');
        }
        Schema::table('support_mail_index', fn (Blueprint $table) => $table->dropColumn([
            'thread_parent_id', 'thread_projected_at', 'thread_conflicted',
        ]));
    }
};
