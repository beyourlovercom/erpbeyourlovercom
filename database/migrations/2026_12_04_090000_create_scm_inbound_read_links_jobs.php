<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('scm_inbound_read_links',function(Blueprint $t){
   $t->uuid('batch_id')->primary();$t->string('warehouse_code',12);$t->string('reference',80);
   $t->string('source',24);$t->text('note');$t->unsignedBigInteger('confirmed_by')->nullable();$t->timestamps();
   $t->unique(['warehouse_code','reference']);
  });
  Schema::create('scm_inbound_read_jobs',function(Blueprint $t){
   $t->uuid('id')->primary();$t->uuid('batch_id');$t->string('warehouse_code',12);$t->string('reference',80);
   $t->string('status',20);$t->unsignedBigInteger('requested_by');$t->string('claim_hash',64)->nullable();
   $t->text('message')->nullable();$t->timestamp('claimed_at')->nullable();$t->timestamp('finished_at')->nullable();$t->timestamps();
   $t->index(['status','created_at']);$t->index(['batch_id','status']);
  });
 }
 public function down(): void {Schema::dropIfExists('scm_inbound_read_jobs');Schema::dropIfExists('scm_inbound_read_links');}
};
