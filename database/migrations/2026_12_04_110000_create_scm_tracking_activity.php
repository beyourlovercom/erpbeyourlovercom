<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('scm_tracking_activity',function(Blueprint $t){
   $t->id();$t->uuid('batch_id');$t->string('action',32);$t->unsignedBigInteger('actor_id')->nullable();$t->string('actor');$t->text('note');$t->timestamp('created_at');$t->index(['batch_id','created_at']);
  });
 }
 public function down(): void {Schema::dropIfExists('scm_tracking_activity');}
};
