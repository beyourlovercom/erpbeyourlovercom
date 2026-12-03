<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('b2b_price_books', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->string('identity_key', 100)->unique();
            $table->foreignId('company_id')->nullable()->unique()->constrained('companies')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->unique()->constrained('order_collaboration_partners')->restrictOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('published_revision_id')->nullable();
            $table->unsignedBigInteger('pending_revision_id')->nullable();
            $table->char('share_digest', 64)->nullable()->unique();
            $table->timestamp('share_expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('b2b_price_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_id')->constrained('b2b_price_books')->restrictOnDelete();
            $table->unsignedBigInteger('base_revision_id')->nullable();
            $table->string('state', 20);
            $table->json('payload');
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->index(['book_id', 'state']);
        });
        DB::table('b2b_price_books')->insert(['kind' => 'standard', 'identity_key' => 'standard', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([
            'module.b2b' => 'B2B 完整业务授权',
            'b2b.view' => '查看 B2B 价表和经销商',
            'b2b.operate' => '维护 B2B 标准价和本人报价',
            'b2b.approve' => '审核及发布 B2B / 合作价表',
            'b2b.partner.view' => '查看合作商价表',
            'b2b.partner.operate' => '维护合作商商品及报价',
        ] as $key => $label) {
            DB::table('permissions')->insertOrIgnore(['key' => $key, 'label' => $label, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['role_preset_administrator' => ['module.b2b', 'b2b.approve', 'b2b.partner.view', 'b2b.partner.operate'],
            'role_preset_operations' => ['b2b.partner.view', 'b2b.partner.operate']] as $role => $keys) {
            $id = DB::table('roles')->where('key', $role)->value('id');
            if ($id) {
                foreach (DB::table('permissions')->whereIn('key', $keys)->pluck('id') as $permission) {
                    DB::table('permission_role')->insertOrIgnore(['role_id' => $id, 'permission_id' => $permission]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('b2b_price_revisions');
        Schema::dropIfExists('b2b_price_books');
        // Never remove pre-existing account grants on rollback.
    }
};
