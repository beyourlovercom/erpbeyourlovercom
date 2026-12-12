<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_blog_publications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('job_key')->unique();
            $table->uuid('attempt_key')->nullable();
            $table->unsignedBigInteger('submitted_by')->index();
            $table->string('source_url', 512);
            $table->string('target_host', 191);
            $table->string('provider', 24)->default('andy_core');
            $table->string('title', 255)->nullable();
            $table->string('slug', 180)->nullable();
            $table->string('status', 40)->index();
            $table->string('snapshot_hash', 64)->nullable();
            $table->string('review_hash', 64)->nullable();
            $table->json('matches')->nullable();
            $table->string('decision', 24)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('overwrite_post_id')->nullable();
            $table->string('scheduled_at_utc', 20)->nullable();
            $table->unsignedBigInteger('wordpress_post_id')->nullable();
            $table->string('wordpress_url', 1000)->nullable();
            $table->string('provider_status', 32)->nullable();
            $table->string('error_code', 100)->nullable();
            $table->timestamps();
            $table->index(['status', 'scheduled_at_utc'], 'marketing_blog_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_blog_publications');
    }
};
