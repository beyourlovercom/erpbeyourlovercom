<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('support_ticket_factory_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained('support_tickets')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->foreignId('diagnosis_id')->unique()->constrained('support_ticket_diagnoses')->restrictOnDelete();
            $table->string('external_order_number', 255);
            $table->string('sku', 255);
            $table->string('issue_reason', 255);
            $table->unsignedInteger('replacement_quantity');
            $table->string('evidence_path', 255);
            $table->string('evidence_name', 255);
            $table->char('evidence_sha256', 64);
            $table->foreignId('order_note_entry_id')->unique()->constrained('order_note_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('support_ticket_factory_cases')->exists()) {
            throw new RuntimeException('Factory compensation evidence exists; use forward recovery.');
        }
        Schema::dropIfExists('support_ticket_factory_cases');
    }
};
