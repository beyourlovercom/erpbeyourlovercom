<?php

use App\Modules\Logistics\Application\AfterShipCarrierCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('logistics_carriers', function (Blueprint $table): void {
            $table->string('aftership_slug', 100)->nullable();
        });
        foreach (DB::table('logistics_carriers')->select(['id', 'name'])->get() as $row) {
            DB::table('logistics_carriers')->where('id', $row->id)->update([
                'aftership_slug' => AfterShipCarrierCatalog::seedSlug($row->name),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('logistics_carriers', fn (Blueprint $table) => $table->dropColumn('aftership_slug'));
    }
};
