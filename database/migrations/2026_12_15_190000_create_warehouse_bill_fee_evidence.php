<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    public function up():void {
        Schema::create('warehouse_bill_fee_evidence',function(Blueprint $t){
            $t->id();$t->foreignId('version_id')->constrained('warehouse_monthly_bill_versions')->restrictOnDelete();
            $t->unsignedInteger('revision');$t->string('sha256',64);$t->string('currency',3);
            $t->bigInteger('customer_fen');$t->bigInteger('kol_fen');$t->bigInteger('independent_fen');
            $t->bigInteger('customer_head_fen')->nullable();$t->bigInteger('kol_head_fen')->nullable();
            $t->bigInteger('fourpx_fen')->nullable();$t->json('summary');$t->json('payload');$t->unsignedBigInteger('verified_by');$t->timestamp('created_at');
            $t->unique(['version_id','revision']);
        });
    }
    public function down():void {
        if(DB::table('warehouse_bill_fee_evidence')->exists())throw new RuntimeException('Preserve verified fee evidence before rollback.');
        Schema::dropIfExists('warehouse_bill_fee_evidence');
    }
};
