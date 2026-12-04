<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('scm_tracking_imports',function(Blueprint $t){
            $t->id();$t->string('sha256',64)->unique();$t->string('filename');$t->unsignedBigInteger('uploaded_by');
            $t->longText('original_base64');$t->longText('snapshot');$t->timestamps();
        });
        Schema::create('scm_tracking_batches',function(Blueprint $t){
            $t->uuid('id')->primary();$t->longText('evidence');$t->unsignedBigInteger('import_id');$t->timestamps();
        });
    }
    public function down(): void {Schema::dropIfExists('scm_tracking_batches');Schema::dropIfExists('scm_tracking_imports');}
};
