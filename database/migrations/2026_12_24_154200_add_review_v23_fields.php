<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        Schema::table('product_review_records',function(Blueprint $t):void {
            $t->string('original_title',500)->nullable();
            $t->text('source_product_url')->nullable();
            $t->json('source_picture_urls')->nullable();
            $t->timestamp('actual_published_at')->nullable();
            $t->string('deletion_status',24)->default('active')->index();
            $t->timestamp('deleted_at')->nullable();
            $t->string('deletion_reason',40)->nullable();
        });
    }
    public function down():void {
        if (DB::table('product_review_records')->exists()) throw new RuntimeException('Preserve review lifecycle evidence; roll back code only.');
        Schema::table('product_review_records',fn(Blueprint $t)=>$t->dropIndex(['deletion_status']));
        Schema::table('product_review_records',fn(Blueprint $t)=>$t->dropColumn(['original_title','source_product_url','source_picture_urls','actual_published_at','deletion_status','deleted_at','deletion_reason']));
    }
};
