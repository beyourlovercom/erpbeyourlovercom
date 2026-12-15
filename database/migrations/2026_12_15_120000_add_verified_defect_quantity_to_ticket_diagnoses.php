<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        Schema::table('support_ticket_diagnoses',fn(Blueprint $t)=>$t->unsignedInteger('verified_defective_units')->nullable());
    }
    public function down():void {
        if(DB::table('support_ticket_diagnoses')->whereNotNull('verified_defective_units')->exists())throw new \RuntimeException('Preserve verified defect quantities.');
        Schema::table('support_ticket_diagnoses',fn(Blueprint $t)=>$t->dropColumn('verified_defective_units'));
    }
};
