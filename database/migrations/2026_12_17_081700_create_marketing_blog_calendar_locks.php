<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_blog_calendar_locks', function (Blueprint $table): void {
            $table->string('target_host', 191)->primary();
        });

        Schema::table('marketing_blog_publications', function (Blueprint $table): void {
            $table->index(['target_host', 'scheduled_at_utc'], 'marketing_blog_host_calendar');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_blog_publications', function (Blueprint $table): void {
            $table->dropIndex('marketing_blog_host_calendar');
        });
        Schema::dropIfExists('marketing_blog_calendar_locks');
    }
};
