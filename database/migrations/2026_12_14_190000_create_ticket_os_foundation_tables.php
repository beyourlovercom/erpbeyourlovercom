<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('support_ticket_order_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained('support_tickets')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('linked_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['support_ticket_id', 'order_id'], 'ticket_os_order_unique');
        });
        Schema::create('support_ticket_diagnoses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained('support_tickets')->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->restrictOnDelete();
            $table->string('symptom', 255);
            $table->string('root_cause', 255)->nullable();
            $table->string('responsibility', 32)->default('unconfirmed');
            $table->text('evidence_reference')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['responsibility', 'created_at'], 'ticket_os_diagnosis_period');
        });
        Schema::create('support_ticket_mail_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained('support_tickets')->restrictOnDelete();
            $table->string('mailbox_ref', 128);
            $table->string('thread_ref', 128);
            $table->string('audience', 24);
            $table->foreignId('linked_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['support_ticket_id', 'mailbox_ref', 'thread_ref'], 'ticket_os_mail_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_mail_links');
        Schema::dropIfExists('support_ticket_diagnoses');
        Schema::dropIfExists('support_ticket_order_links');
    }
};
