<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('scm_tracking_sku_matches',function(Blueprint $t){
   $t->string('name_key',64)->primary();$t->text('source_name');$t->unsignedBigInteger('product_id')->nullable();
   $t->string('status',24);$t->string('method',80);$t->text('candidates');$t->text('note')->nullable();
   $t->unsignedBigInteger('confirmed_by')->nullable();$t->timestamps();
  });
 }
 public function down(): void {Schema::dropIfExists('scm_tracking_sku_matches');}
};
