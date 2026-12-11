<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        Schema::create('ca_restock_inbounds',function(Blueprint $t){
            $t->id();
            $t->foreignId('order_id')->unique()->constrained('independent_restock_orders')->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->string('reference',50)->unique();
            $t->string('consignment_no',32)->nullable()->unique();
            $t->string('status',24);
            $t->char('snapshot_hash',64);
            $t->char('payload_hash',64);
            $t->uuid('claim_token')->nullable();
            $t->json('request_payload');
            $t->json('verified_cartons')->nullable();
            $t->string('remote_status',8)->nullable();
            $t->unsignedBigInteger('operator_id');
            $t->timestamp('label_requested_at')->nullable();
            $t->text('label_url_encrypted')->nullable();
            $t->string('label_source',16)->nullable();
            $t->char('label_sha256',64)->nullable();
            $t->string('label_reason',80)->nullable();
            $t->mediumText('label_pdf_base64')->nullable();
            $t->timestamps();
        });
    }
    public function down():void {Schema::dropIfExists('ca_restock_inbounds');}
};
