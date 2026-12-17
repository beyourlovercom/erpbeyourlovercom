<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('support_claims', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('support_ticket_id')->constrained('support_tickets')->restrictOnDelete();
            $t->foreignId('root_order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('replacement_order_id')->constrained('orders')->restrictOnDelete();
            $t->string('kind',16);
            $t->char('identity_key',64)->unique('tos_claim_identity_unique');
            $t->unsignedBigInteger('original_shipment_id')->nullable()->unique('tos_claim_shipment_unique');
            $t->foreignId('warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $t->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();
            $t->unsignedBigInteger('diagnosis_id')->nullable();
            $t->string('counterparty_name',255);
            $t->json('identity_snapshot');
            $t->string('evidence_reference',1000);
            $t->date('deadline')->nullable();
            $t->string('state',24)->default('draft');
            $t->char('currency',3)->nullable();
            foreach (['net_minor','requested_minor','confirmed_minor','received_minor','other_recovery_minor'] as $name) {
                $t->unsignedBigInteger($name)->default(0);
            }
            $t->unsignedInteger('responsibility_bps')->default(10000);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['kind','state','deadline'],'tos_claim_due_idx');
            $t->index(['warehouse_id','created_at'],'tos_claim_wh_period');
        });
        Schema::create('support_claim_costs', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('claim_id')->constrained('support_claims')->restrictOnDelete();
            $t->unsignedBigInteger('source_entry_id');
            $t->char('source_key',64)->unique('tos_claim_cost_unique');
            $t->json('source_snapshot');
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency',3);
            $t->timestamps();
        });
        Schema::create('support_claim_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('claim_id')->constrained('support_claims')->restrictOnDelete();
            $t->uuid('operation_id')->unique('tos_claim_op_unique');
            $t->char('payload_hash',64);
            $t->string('event_type',24);
            $t->string('from_state',24);
            $t->string('to_state',24);
            $t->unsignedBigInteger('amount_minor')->nullable();
            $t->char('receipt_key',64)->nullable()->unique('tos_claim_receipt_unique');
            $t->string('receipt_reference',200)->nullable();
            $t->string('receipt_method',24)->nullable();
            $t->date('occurred_on');
            $t->string('evidence_reference',1000);
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['claim_id','created_at'],'tos_claim_event_period');
        });
    }

    public function down(): void
    {
        foreach (['support_claim_events','support_claim_costs','support_claims'] as $name) {
            if (DB::table($name)->exists()) throw new \RuntimeException('Preserve claim evidence; use forward recovery.');
        }
        Schema::dropIfExists('support_claim_events');
        Schema::dropIfExists('support_claim_costs');
        Schema::dropIfExists('support_claims');
    }
};
