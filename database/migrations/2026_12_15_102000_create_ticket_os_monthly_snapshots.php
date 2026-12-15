<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        Schema::create('support_claim_monthly_snapshots',function(Blueprint $t):void{
            $t->id();
            $t->char('month',7)->unique('tos_month_snapshot_unique');
            $t->longText('payload');
            $t->char('payload_sha256',64);
            $t->unsignedInteger('schema_version')->default(1);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
    }
    public function down():void
    {
        if(DB::table('support_claim_monthly_snapshots')->exists())throw new \RuntimeException('Preserve frozen monthly statements.');
        Schema::dropIfExists('support_claim_monthly_snapshots');
    }
};
