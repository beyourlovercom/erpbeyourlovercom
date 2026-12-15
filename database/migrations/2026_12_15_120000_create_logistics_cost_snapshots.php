<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('logistics_cost_snapshots',function(Blueprint $t):void{
            $t->id();$t->string('month',7);$t->string('source',20);$t->string('state',20);
            $t->string('checksum',64);$t->string('original_name')->nullable();$t->string('storage_path')->nullable();
            $t->longText('payload');$t->unsignedBigInteger('actor_id');$t->unsignedBigInteger('published_by')->nullable();
            $t->timestamp('published_at')->nullable();$t->timestamps();
            $t->unique(['month','source','checksum']);$t->index(['month','source','state','id']);
        });
    }
    public function down():void{
        if(Schema::hasTable('logistics_cost_snapshots') && \Illuminate\Support\Facades\DB::table('logistics_cost_snapshots')->exists())throw new \RuntimeException('Preserve logistics cost evidence before rollback.');
        Schema::dropIfExists('logistics_cost_snapshots');
    }
};
