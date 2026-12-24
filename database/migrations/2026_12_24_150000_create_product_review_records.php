<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        Schema::create('product_review_records', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->string('connection_key', 100);
            $t->unsignedBigInteger('remote_product_id');
            $t->unsignedBigInteger('remote_review_id')->nullable();
            $t->string('source_key',64)->unique();
            $t->string('canonical_source_key',64)->nullable()->unique();
            $t->string('source_system',64)->nullable();
            $t->string('source_account',150)->nullable();
            $t->string('review_timezone',64)->nullable();
            $t->string('source_reference',500);
            $t->string('source_type',32);
            $t->string('reviewer_alias',20);
            $t->string('reviewer_email_digest',64)->nullable();
            $t->longText('original_content');
            $t->unsignedTinyInteger('rating')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('original_hash',64);
            $t->string('observed_hash',64);
            $t->string('remote_status',32)->nullable();
            $t->string('audit_status',32)->default('pending');
            $t->text('audit_note')->nullable();
            $t->foreignId('audited_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('audited_at')->nullable();
            $t->foreignId('verified_order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $t->timestamp('last_observed_at')->nullable();
            $t->timestamp('evidence_synced_at')->nullable();
            $t->timestamps();
            $t->unique(['connection_key','remote_review_id']);
            $t->index(['product_id','audit_status']);
        });
        Schema::create('product_review_audit_events', function(Blueprint $t): void {
            $t->id(); $t->foreignId('product_review_record_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('event',48); $t->json('facts'); $t->timestamp('created_at');
        });
    }
    public function down(): void { if (DB::table('product_review_records')->exists()) throw new RuntimeException('Preserve product review evidence; roll back code only.'); Schema::dropIfExists('product_review_audit_events'); Schema::dropIfExists('product_review_records'); }
};
