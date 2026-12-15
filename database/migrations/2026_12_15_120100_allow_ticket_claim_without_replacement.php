<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        Schema::table('support_claims',fn(Blueprint $t)=>$t->unsignedBigInteger('replacement_order_id')->nullable()->change());
    }
    public function down():void {
        if(DB::table('support_claims')->whereNull('replacement_order_id')->exists())throw new \RuntimeException('Preserve refund-only claims.');
        Schema::table('support_claims',fn(Blueprint $t)=>$t->unsignedBigInteger('replacement_order_id')->nullable(false)->change());
    }
};
