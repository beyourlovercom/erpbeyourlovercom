<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::table('support_claim_events',function(Blueprint $t):void{
            $t->unsignedBigInteger('reverses_event_id')->nullable()->unique('tos_claim_reverse_unique');
            $t->foreign('reverses_event_id','tos_claim_reverse_fk')->references('id')->on('support_claim_events')->restrictOnDelete();
        });
    }
    public function down():void {
        if(DB::table('support_claim_events')->whereNotNull('reverses_event_id')->exists())throw new \RuntimeException('Preserve reversal evidence.');
        Schema::table('support_claim_events',function(Blueprint $t):void{
            $t->dropForeign('tos_claim_reverse_fk');$t->dropUnique('tos_claim_reverse_unique');$t->dropColumn('reverses_event_id');
        });
    }
};
