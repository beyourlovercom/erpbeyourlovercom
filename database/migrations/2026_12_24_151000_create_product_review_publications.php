<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        Schema::table('product_review_records',function(Blueprint $t):void {
            $t->boolean('republish_consent')->default(false);
            $t->text('reviewer_email_private')->nullable();
        });
        Schema::create('product_review_publications',function(Blueprint $t):void {
            $t->id();$t->foreignId('product_review_record_id')->unique()->constrained()->restrictOnDelete();
            $t->string('connection_key',100);$t->unsignedBigInteger('remote_product_id');
            $t->date('publish_date');$t->timestamp('scheduled_at');
            $t->string('status',24)->default('planned');
            $t->unsignedBigInteger('remote_review_id')->nullable();
            $t->foreignId('scheduled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('completed_at')->nullable();$t->string('error_code',80)->nullable();
            $t->timestamps();$t->unique(['connection_key','remote_product_id','publish_date'],'review_publish_day_unique');$t->index(['status','scheduled_at']);
        });
    }
    public function down():void {if (DB::table('product_review_records')->exists()) throw new RuntimeException('Preserve review publication evidence; roll back code only.'); Schema::dropIfExists('product_review_publications');Schema::table('product_review_records',fn(Blueprint $t)=>$t->dropColumn(['republish_consent','reviewer_email_private']));}
};
