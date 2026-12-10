<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 public function up():void {
  Schema::table('warehouse_restock_document_jobs',function(Blueprint $t){
   $t->unsignedBigInteger('restock_plan_id')->nullable()->change();
   $t->foreignId('independent_restock_order_id')->nullable();
   $t->foreign('independent_restock_order_id','restock_doc_independent_order_fk')->references('id')->on('independent_restock_orders')->restrictOnDelete();
   $t->unique(['independent_restock_order_id','document_kind'],'restock_doc_independent_kind_uq');
  });
 }
 public function down():void {
  if(DB::table('warehouse_restock_document_jobs')->whereNotNull('independent_restock_order_id')->exists())throw new RuntimeException('Preserve independent jobs before rollback');
  Schema::table('warehouse_restock_document_jobs',function(Blueprint $t){
   $t->dropUnique('restock_doc_independent_kind_uq');$t->dropForeign('restock_doc_independent_order_fk');$t->dropColumn('independent_restock_order_id');
   $t->unsignedBigInteger('restock_plan_id')->nullable(false)->change();
  });
 }
};
