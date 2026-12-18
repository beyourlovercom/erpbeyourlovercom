<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_ticket_number_sequences', function (Blueprint $table): void {
            $table->string('scope', 32)->primary();
            $table->unsignedBigInteger('last_number');
        });
        DB::table('support_ticket_number_sequences')->insert(['scope' => 'public', 'last_number' => 99]);
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->unsignedBigInteger('public_ticket_number')->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (DB::table('support_tickets')->whereNotNull('public_ticket_number')->exists()) {
            throw new RuntimeException('Public ticket numbers exist; roll back application code without dropping their data.');
        }
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropUnique(['public_ticket_number']);
            $table->dropColumn('public_ticket_number');
        });
        Schema::drop('support_ticket_number_sequences');
    }
};
