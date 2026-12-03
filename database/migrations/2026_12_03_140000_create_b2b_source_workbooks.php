<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('b2b_source_workbooks', function (Blueprint $table) {
            $table->id();
            $table->string('brand', 20);
            $table->string('filename', 255);
            $table->string('extension', 5);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->string('storage_path');
            $table->json('preview');
            $table->foreignId('uploaded_by')->constrained('users');
            $table->timestamps();
            $table->unique(['brand', 'sha256']);
            $table->index(['brand', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('b2b_source_workbooks');
    }
};
