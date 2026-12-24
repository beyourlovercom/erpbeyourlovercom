<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        Schema::create('product_review_operations',function(Blueprint $t):void {
            $t->uuid('id')->primary();
            $t->foreignId('product_review_record_id')->constrained()->restrictOnDelete();
            $t->foreignId('publication_id')->nullable()->constrained('product_review_publications')->restrictOnDelete();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('kind',16);
            $t->string('status',20)->default('inflight');
            $t->string('review_version',64);
            $t->string('request_sha256',64);
            $t->string('semantic_sha256',64);
            $t->unique(['product_review_record_id','kind','semantic_sha256'],'review_operation_semantic');
            $t->json('facts');
            $t->json('receipt')->nullable();
            $t->timestamps();
            $t->index(['product_review_record_id','status'],'review_operation_active');
            $t->index(['status','updated_at']);
        });
    }
    public function down():void {
        if(DB::table('product_review_operations')->exists())throw new RuntimeException('Preserve product review operation receipts; rollback code only.');
        Schema::dropIfExists('product_review_operations');
    }
};
