<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('scm_warehouse_read_evidence',function(Blueprint $t){
   $t->id();$t->uuid('batch_id');$t->string('source',40);$t->string('reference',180);
   $t->string('fingerprint',64);$t->longText('payload');$t->timestamp('checked_at');
   $t->unique(['batch_id','source','reference','fingerprint'],'scm_warehouse_evidence_identity');
  });
 }
 public function down(): void {Schema::dropIfExists('scm_warehouse_read_evidence');}
};
