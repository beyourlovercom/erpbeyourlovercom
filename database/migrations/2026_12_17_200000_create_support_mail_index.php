<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('support_mail_index', function (Blueprint $t) {
            $t->char('id',32)->primary();
            $t->unsignedBigInteger('received_at')->index();
            $t->string('direction',5);
            $t->string('subject',240);
            $t->unsignedBigInteger('revision')->default(0);
        });
    }
    public function down(): void {
        if (\Illuminate\Support\Facades\DB::table('support_mail_index')->exists()) throw new RuntimeException('Preserve Support mail link anchors before rollback.');
        Schema::dropIfExists('support_mail_index');
    }
};
