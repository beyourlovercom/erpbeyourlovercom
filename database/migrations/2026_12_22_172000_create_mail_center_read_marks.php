<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_center_read_marks', function (Blueprint $table) {
            $table->char('mailbox', 32);
            $table->char('message', 32);
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('read_at');
            $table->primary(['mailbox','message']);
        });
    }

    public function down(): void
    {
        if (DB::table('mail_center_read_marks')->exists()) {
            throw new RuntimeException('Preserve explicit mail read evidence; roll back application code only.');
        }
        Schema::dropIfExists('mail_center_read_marks');
    }
};
