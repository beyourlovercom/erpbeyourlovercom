<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $legacy = DB::table('roles')->where('key', 'chunyi_external')->firstOrFail();
        $ids = DB::table('role_user')->where('role_id', $legacy->id)->pluck('user_id');
        $companyId = (int) config('chunyi_workspace.company_id', 1);
        if (DB::table('roles')->where('key', 'dealer_external')->exists() || DB::table('permission_role')->where('role_id', $legacy->id)->exists()) {
            throw new RuntimeException('Unexpected dealer role state; reconcile before migrating');
        }
        if ($ids->isNotEmpty() && (! DB::table('companies')->where('id', $companyId)->where('name', '春意')->whereNull('archived_at')->exists() || ! DB::table('b2b_price_books')->where('kind', 'dealer')->where('company_id', $companyId)->exists())) {
            throw new RuntimeException('Existing CY accounts require verified company binding');
        }
        Schema::create('dealer_account_bindings', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $t->string('landing_key', 40);
            $t->timestamps();
        });
        DB::transaction(function () use ($ids, $legacy, $companyId) {
            foreach ($ids as $id) {
                DB::table('dealer_account_bindings')->insert(['user_id' => $id, 'company_id' => $companyId, 'landing_key' => 'cy.import', 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('roles')->where('id', $legacy->id)->update(['key' => 'dealer_external', 'label' => '经销商', 'updated_at' => now()]);
        });
    }

    public function down(): void
    {
        if (DB::table('dealer_account_bindings')->exists()) {
            throw new RuntimeException('Refuse to remove assigned dealer account bindings');
        }
        $role = DB::table('roles')->where('key', 'dealer_external')->firstOrFail();
        if (DB::table('role_user')->where('role_id', $role->id)->exists()) {
            throw new RuntimeException('Refuse to remove assigned dealer role');
        }
        DB::table('roles')->where('id', $role->id)->update(['key' => 'chunyi_external', 'label' => '春意负责人（CY 专属）', 'updated_at' => now()]);
        Schema::dropIfExists('dealer_account_bindings');
    }
};
