<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Owner approved making the existing common contacts shared. Keep the legacy rows
        // untouched for rollback; only explicitly saved contacts are imported.
        $contacts = [];
        foreach (DB::table('user_ui_preferences')->where('namespace', 'mail.contacts.v1')->orderBy('user_id')->get() as $legacy) {
            $value = json_decode($legacy->value, true, 512, JSON_THROW_ON_ERROR);
            $list = json_decode(Crypt::decryptString($value['sealed']), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($list) || !array_is_list($list)) throw new RuntimeException('Invalid legacy contacts');
            foreach ($list as $contact) {
                if (!is_string($contact['email'] ?? null) || !is_string($contact['name'] ?? null)) throw new RuntimeException('Invalid legacy contact');
                $key = mb_strtolower(trim($contact['email']));
                // Prefer the first nonempty label deterministically when merging duplicates.
                if (!isset($contacts[$key]) || $contacts[$key]['name'] === '') {
                    $contacts[$key] = ['email'=>trim($contact['email']), 'name'=>trim($contact['name'])];
                }
            }
        }
        if (count($contacts) > 200) throw new RuntimeException('Too many legacy contacts for shared directory');
        $sealed = $contacts ? Crypt::encryptString(json_encode(array_values($contacts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) : null;
        Schema::create('mail_shared_contacts', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->longText('sealed')->nullable();
            $table->string('revision', 64);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::table('mail_shared_contacts')->insert([
            'id'=>1, 'sealed'=>$sealed, 'revision'=>bin2hex(random_bytes(32)),
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('mail_shared_contacts') && DB::table('mail_shared_contacts')->whereNotNull('sealed')->exists()) {
            throw new RuntimeException('Preserve populated shared contacts; rollback application code only');
        }
        Schema::dropIfExists('mail_shared_contacts');
    }
};
