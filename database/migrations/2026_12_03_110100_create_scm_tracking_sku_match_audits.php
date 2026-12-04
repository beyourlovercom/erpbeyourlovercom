<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('scm_tracking_sku_match_audits',function(Blueprint $t){
   $t->id();$t->string('name_key',64);$t->unsignedBigInteger('before_product_id')->nullable();$t->string('before_status',24);
   $t->unsignedBigInteger('product_id');$t->text('note');$t->unsignedBigInteger('confirmed_by');$t->timestamp('created_at');
  });
 }
 public function down(): void {Schema::dropIfExists('scm_tracking_sku_match_audits');}
};
