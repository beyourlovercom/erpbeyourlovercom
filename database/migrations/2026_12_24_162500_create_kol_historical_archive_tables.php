<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('kol_historical_identity_links', function (Blueprint $table) {
            $table->id(); $table->char('profile_sha256',64)->unique();
            $table->foreignId('kol_id')->constrained('kols');
            $table->string('profile_url',512);
            $table->char('source_email_sha256',64)->nullable();
            $table->unsignedBigInteger('wordpress_user_id')->nullable()->index();
            $table->string('website_identity_status',32);
            $table->json('source_references'); $table->char('payload_sha256',64);
            $table->timestamps();
        });
        Schema::create('kol_historical_collaboration_archives', function (Blueprint $table) {
            $table->id(); $table->char('source_key',64)->unique();
            $table->foreignId('kol_id')->constrained('kols');
            $table->string('source_date',64)->nullable(); $table->string('order_number',128)->nullable()->index();
            $table->string('tracking_number',128)->nullable()->index(); $table->string('sku',128)->nullable();
            $table->text('post_url')->nullable(); $table->json('source_references'); $table->json('media_references');
            $table->char('payload_sha256',64); $table->timestamps();
        });
    }
    public function down(): void {
        if (DB::table('kol_historical_identity_links')->exists() || DB::table('kol_historical_collaboration_archives')->exists()) {
            throw new RuntimeException('Retain populated historical evidence; rollback application instead.');
        }
        Schema::dropIfExists('kol_historical_collaboration_archives');
        Schema::dropIfExists('kol_historical_identity_links');
    }
};
