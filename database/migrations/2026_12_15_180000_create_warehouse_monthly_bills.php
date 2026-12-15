<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    public function up():void {
        Schema::create('warehouse_monthly_bills',function(Blueprint $t){
            $t->id();$t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->date('settlement_month');$t->unsignedBigInteger('current_version_id')->nullable();$t->unsignedInteger('generation')->default(0);$t->timestamps();
            $t->unique(['warehouse_id','settlement_month']);
        });
        Schema::create('warehouse_monthly_bill_versions',function(Blueprint $t){
            $t->id();$t->foreignId('bill_id')->constrained('warehouse_monthly_bills')->restrictOnDelete();
            $t->unsignedInteger('version_no');$t->uuid('request_id');$t->string('sha256',64);$t->string('original_name',250);$t->string('storage_path',255);$t->unsignedBigInteger('size_bytes');$t->string('format',8);
            $t->string('currency',3);$t->decimal('declared_amount',18,4)->nullable();$t->unsignedBigInteger('uploaded_by');$t->timestamp('created_at');
            $t->string('restore_reason',500)->nullable();$t->boolean('cross_month_ack')->default(false);
            $t->unsignedBigInteger('approved_by')->nullable();$t->timestamp('approved_at')->nullable();
            $t->unique(['bill_id','version_no']);$t->unique(['bill_id','request_id']);$t->index('sha256');
        });
    }
    public function down():void {
        if(DB::table('warehouse_monthly_bills')->exists()||DB::table('warehouse_monthly_bill_versions')->exists())throw new RuntimeException('Preserve bill evidence before rollback.');
        Schema::dropIfExists('warehouse_monthly_bill_versions');Schema::dropIfExists('warehouse_monthly_bills');
    }
};
