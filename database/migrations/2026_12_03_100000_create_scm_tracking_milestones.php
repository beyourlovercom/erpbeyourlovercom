<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('scm_tracking_milestones',function(Blueprint $t){
            $t->id();$t->uuid('batch_id');$t->string('node',40);$t->date('actual_on')->nullable();
            $t->unsignedBigInteger('confirmed_by');$t->string('actor');$t->text('note');$t->timestamps();
            $t->unique(['batch_id','node']);
        });
    }
    public function down(): void {Schema::dropIfExists('scm_tracking_milestones');}
};
