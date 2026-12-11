<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        Schema::create('ca_sku_registrations',function(Blueprint $t){
            $t->id();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->foreignId('order_id')->constrained('independent_restock_orders')->restrictOnDelete();
            $t->char('snapshot_hash',64);
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->string('customer',10);
            $t->string('sku',50);
            $t->string('status',24);
            $t->uuid('claim_token');
            $t->char('payload_hash',64);
            $t->json('request_payload');
            $t->unsignedBigInteger('operator_id');
            $t->string('remote_sku_id',40)->nullable();
            $t->timestamps();
            $t->unique(['warehouse_id','customer','sku'],'ca_sku_identity_unique');
        });
    }
    public function down():void {
        if(Schema::hasTable('ca_sku_registrations')&&\Illuminate\Support\Facades\DB::table('ca_sku_registrations')->exists())throw new \RuntimeException('CA_SKU_REGISTRATION_EVIDENCE_EXISTS');
        Schema::dropIfExists('ca_sku_registrations');
    }
};
