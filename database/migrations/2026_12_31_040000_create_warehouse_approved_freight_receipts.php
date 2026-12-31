<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {Schema::create('warehouse_approved_freight_receipts',function(Blueprint $t){$t->id();$t->unsignedBigInteger('version_id');$t->unsignedBigInteger('batch_id');$t->unsignedBigInteger('source_row_id')->unique();$t->string('row_hash',64)->unique();$t->unsignedBigInteger('order_id');$t->unsignedBigInteger('shipment_id')->nullable();$t->unsignedBigInteger('archive_row_id')->nullable();$t->decimal('native_amount',14,4);$t->string('currency',3);$t->unsignedBigInteger('shipment_billing_id')->nullable();$t->unsignedBigInteger('order_cost_id')->nullable();$t->json('previous_cost')->nullable();$t->timestamps();});}
 public function down():void {if(\Illuminate\Support\Facades\DB::table('warehouse_approved_freight_receipts')->exists())throw new RuntimeException('Approved freight receipts cannot be discarded');Schema::dropIfExists('warehouse_approved_freight_receipts');}
};
