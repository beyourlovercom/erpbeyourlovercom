<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('b2b_wallet_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $t->string('currency', 3)->default('USD');
            $t->char('portal_digest', 64)->nullable()->unique();
            $t->timestamp('portal_expires_at')->nullable();
            $t->foreignId('portal_issued_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('portal_issued_at')->nullable();
            $t->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('b2b_wallet_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('b2b_wallet_accounts')->restrictOnDelete();
            $t->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $t->foreignId('book_revision_id')->constrained('b2b_price_revisions')->restrictOnDelete();
            $t->json('price_snapshot');
            $t->unsignedBigInteger('product_cents');
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('freight_cents');
            $t->string('freight_source', 32)->default('estimated');
            $t->json('freight_evidence')->nullable();
            $t->unsignedBigInteger('reserved_cents')->default(0);
            $t->string('state', 20)->default('waiting');
            $t->foreignId('shipment_id')->nullable()->unique()->constrained('shipments')->restrictOnDelete();
            $t->timestamps();
            $t->index(['account_id', 'state'], 'b2b_wo_account_state_idx');
        });
        Schema::create('b2b_wallet_packages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('wallet_order_id')->constrained('b2b_wallet_orders')->restrictOnDelete();
            $t->foreignId('shipment_id')->unique()->constrained('shipments')->restrictOnDelete();
            $t->foreignId('fulfillment_order_id')->unique()->constrained('orders')->restrictOnDelete();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('product_cents');
            $t->unsignedBigInteger('freight_cents');
            $t->string('freight_source', 32);
            $t->json('freight_evidence')->nullable();
            $t->char('items_hash', 64);
            $t->timestamps();
        });
        Schema::create('b2b_wallet_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('b2b_wallet_accounts')->restrictOnDelete();
            $t->foreignId('wallet_order_id')->nullable()->constrained('b2b_wallet_orders')->restrictOnDelete();
            $t->string('kind', 32);
            $t->bigInteger('amount_cents');
            $t->char('event_key', 64)->unique();
            $t->json('evidence');
            $t->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at');
            $t->index(['account_id', 'id'], 'b2b_we_account_id_idx');
        });
        DB::table('permissions')->insertOrIgnore(['key' => 'b2b.wallet.finance', 'label' => '代发预存款：财务确认与充值', 'created_at' => now(), 'updated_at' => now()]);
        // Only the existing named administrator and finance roles. No staff
        // assignment, no salesperson grant, no expansion of accounting scope.
        $permission = DB::table('permissions')->where('key', 'b2b.wallet.finance')->value('id');
        foreach (DB::table('roles')->whereIn('key', ['role_preset_administrator', 'role_preset_finance'])->pluck('id') as $role) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
        }
    }

    public function down(): void
    {
        if (DB::table('b2b_wallet_entries')->exists() || DB::table('b2b_wallet_orders')->exists() || DB::table('b2b_wallet_accounts')->exists()) {
            throw new RuntimeException('WALLET_NONEMPTY_ROLLBACK_FORBIDDEN');
        }
        Schema::dropIfExists('b2b_wallet_entries');
        Schema::dropIfExists('b2b_wallet_packages');
        Schema::dropIfExists('b2b_wallet_orders');
        Schema::dropIfExists('b2b_wallet_accounts');
    }
};
