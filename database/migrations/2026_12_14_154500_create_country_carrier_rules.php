<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $carrier = DB::table('logistics_carriers')->where('name', 'SF Express')->value('id');
        if ($carrier === null) {
            throw new \RuntimeException('SF Express carrier master is missing');
        }
        Schema::create('logistics_country_carrier_rules', function (Blueprint $table): void {
            $table->id();
            $table->char('country_code', 2)->unique();
            $table->foreignId('carrier_id')->constrained('logistics_carriers')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        foreach (['HK', 'MO'] as $code) {
            DB::table('logistics_country_carrier_rules')->insert([
                'country_code' => $code, 'carrier_id' => $carrier,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
    public function down(): void
    {
        if (DB::table('logistics_country_carrier_rules')->exists()) {
            throw new \RuntimeException('Preserve country carrier rules; use verified backup and forward repair.');
        }
        Schema::dropIfExists('logistics_country_carrier_rules');
    }
};
